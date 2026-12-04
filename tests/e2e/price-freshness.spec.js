/**
 * E2E spec: 掃引の 1 周ごとに価格を出せない購入リンクを数え、`GET /affilicard/v1/api-status` の
 * `freshness` で返す（実 WP の掃引ハンドラ `affilicard_sweep` を通す）。
 *
 * - Amazon（Kindle）を自動取得にし、確かめてから 1 時間の購入リンクと 30 時間の購入リンクを持つ商品を置く
 * - account を止めておく（掃引は止めている account の購入リンクも数えるが、積みはしないので外部 API を呼ばない）
 * - 掃引を 1 回走らせ、その日の記録に周回・購入リンクの数・鮮度切れの数が入ることを確かめる
 *
 * 数え方の細部（恒久失敗を数えない・巻き戻しで二重に数えない等）は PHPUnit で網羅済み。ほかの spec が
 * 残した商品も数えに入りうるので、数は「少なくとも」で確かめる。
 *
 * 掃引は Action Scheduler を通さずに呼ぶので、AS の unique 制御は効かない。web 側のランナーが同時に
 * 掃引を走らせると周回が 2 つ記録されうるが、どちらの周回もこの商品を数えるので確かめる内容は変わらない。
 * 掃引が積んだバッチ（ほかの spec が残した商品のぶんも含む）と掃引の続きは、後片付けで取り消す。
 */

'use strict';

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');

/**
 * `wp-env run tests-cli wp eval <code>` をシェルを介さずに実行する（global-setup.js と同じ流儀）。
 *
 * @param {string} code
 * @return {string} 標準出力。
 */
function wpEval(code) {
	return execFileSync(
		'npx',
		['wp-env', 'run', 'tests-cli', 'wp', 'eval', code],
		{
			encoding: 'utf8',
		}
	);
}

async function restClient(page) {
	await page.goto('/wp-admin/');
	const nonce = (
		await (
			await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')
		).text()
	).trim();
	return async (method, route, data) => {
		const res = await page.request.fetch(
			`/?rest_route=${encodeURIComponent(route)}`,
			{
				method,
				headers: { 'X-WP-Nonce': nonce },
				data,
			}
		);
		if (!res.ok()) {
			throw new Error(
				`${method} ${route} failed: ${res.status()} ${await res.text()}`
			);
		}
		return res.json();
	};
}

function hoursAgo(hours) {
	return new Date(Date.now() - hours * 3600 * 1000).toISOString();
}

test.describe('価格の鮮度の記録', () => {
	let api;
	let originalPlatforms;
	let productId;

	test.beforeEach(async ({ page }) => {
		api = await restClient(page);
		originalPlatforms = await api('GET', '/affilicard/v1/platforms');
		await api('PUT', '/affilicard/v1/platforms', {
			platforms: originalPlatforms.map((p) =>
				p.code === 'amazon-kindle'
					? { ...p, provider: 'amazon-creators' }
					: p
			),
		});
		wpEval(
			[
				"delete_option( 'affilicard_price_freshness_amazon' );",
				"delete_option( 'affilicard_freshness_tally' );",
				"delete_option( 'affilicard_sweep_cursor' );",
				"update_option( 'affilicard_account_pause_amazon', array( 'until' => time() + 3600, 'reason' => 'not_eligible', 'since' => time() - 600, 'streak' => 1, 'updated' => time() - 600 ), false );",
			].join(' ')
		);
	});

	test.afterEach(async () => {
		if (productId) {
			await api('DELETE', `/wp/v2/affilicard_product/${productId}`, {
				force: true,
			});
		}
		if (originalPlatforms) {
			await api('PUT', '/affilicard/v1/platforms', {
				platforms: originalPlatforms,
			});
		}
		wpEval(
			[
				"delete_option( 'affilicard_price_freshness_amazon' );",
				"delete_option( 'affilicard_freshness_tally' );",
				"delete_option( 'affilicard_sweep_cursor' );",
				"delete_option( 'affilicard_account_pause_amazon' );",
				"as_unschedule_all_actions( 'affilicard_refresh_batch' );",
				"as_unschedule_all_actions( 'affilicard_sweep' );",
			].join(' ')
		);
	});

	test('掃引の 1 周で鮮度切れの購入リンクを数え、api-status で返す', async () => {
		const product = await api('POST', '/wp/v2/affilicard_product', {
			title: 'E2E 価格の鮮度',
			status: 'publish',
			meta: {
				affilicard_product_type: 'ebook',
				affilicard_listings: [
					{
						platform: 'amazon-kindle',
						enabled: true,
						update_mode: 'auto',
						auto_update: true,
						offers: [
							{
								external_id: 'B0E2EFR001',
								regular_url:
									'https://www.amazon.co.jp/dp/B0E2EFR001',
								variant_label: '通常版',
								price: '500',
								last_fetched_at: hoursAgo(1),
								last_verified_at: hoursAgo(1),
							},
							{
								external_id: 'B0E2EFR002',
								regular_url:
									'https://www.amazon.co.jp/dp/B0E2EFR002',
								variant_label: '特装版',
								price: '900',
								last_fetched_at: hoursAgo(1),
								last_verified_at: hoursAgo(30),
							},
						],
					},
				],
			},
		});
		productId = product.id;

		// 実際の掃引ハンドラを走らせる（Plugin が配線した FreshnessTally を通す）。1 回で周回が終わらない
		// （公開中の商品が多い）ときに備え、周回が終わった時刻が入るまで呼ぶ（キューの一時停止や上限で
		// 掃引しなかった回を「終わった」と取り違えないよう、カーソルではなく完了の時刻で見る）。
		const sweepUntilComplete = [
			"delete_option( 'affilicard_last_sweep_completed_at' );",
			'for ( $i = 0; $i < 20; $i++ ) {',
			"do_action( 'affilicard_sweep' );",
			"if ( false !== get_option( 'affilicard_last_sweep_completed_at', false ) ) { echo 'complete'; break; }",
			'}',
		].join(' ');
		expect(wpEval(sweepUntilComplete)).toContain('complete');

		const status = await api('GET', '/affilicard/v1/api-status');
		const amazon = status.accounts.find((a) => a.code === 'amazon');
		expect(amazon).toBeTruthy();
		expect(amazon.freshness.length).toBeGreaterThanOrEqual(1);
		const today = amazon.freshness[amazon.freshness.length - 1];
		expect(Object.keys(today)).toEqual([
			'date',
			'passes',
			'offers_max',
			'stale_max',
			'unfetched_max',
			'max_gap_seconds',
			'last_pass_at',
		]);
		expect(today.passes).toBeGreaterThanOrEqual(1);
		expect(today.offers_max).toBeGreaterThanOrEqual(2);
		expect(today.stale_max).toBeGreaterThanOrEqual(1);
		// ほかの spec が残した、一度も取得していない購入リンクも数えに入りうるので、数の形だけ確かめる。
		expect(Number.isInteger(today.unfetched_max)).toBe(true);
		expect(today.last_pass_at).toMatch(
			/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/
		);

		// 周回ごとの記録: 終わった順に並び、最後の周回は鮮度切れを数えている。
		expect(amazon.freshness_passes.length).toBeGreaterThanOrEqual(1);
		const last = amazon.freshness_passes[amazon.freshness_passes.length - 1];
		expect(Object.keys(last)).toEqual([
			'started_at',
			'ended_at',
			'offers',
			'stale',
			'unfetched',
		]);
		expect(last.stale).toBeGreaterThanOrEqual(1);
		expect(Date.parse(last.started_at)).toBeLessThanOrEqual(
			Date.parse(last.ended_at)
		);
	});
});
