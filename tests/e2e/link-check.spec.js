/**
 * E2E spec: 作品ページが無くなった購入リンクを外す（リンクの生存確認・#199）
 *
 * 1. 一般設定で「リンクの生存確認」をオンにして保存すると、間隔と一緒に保存される
 * 2. 作品ページが 2 回続けて 404 を返すと、その購入リンクがカードから外れる
 *    （1 回目のあとはまだ出る。2 回目は 1 日後）
 * 3. 作品ページが戻れば次の確認で自動で戻る。商品編集画面で「表示に戻す」を押して保存しても戻る
 * 4. 確認が開くのは作品ページだけで、アフィリエイト URL は開かない
 * 5. robots.txt で禁止された作品ページは開かず、カードもそのまま
 *
 * 外部へは出ない: 確認は wp-cli の中で LinkCheckRunner を呼び、HTTP は pre_http_request で
 * 差し替える（作品ページは 404、ほかは 200。robots.txt は既定で 404＝制限なし。開いた URL はオプションに残して確かめる）。
 * プラットフォーム設定と一般設定は全 spec が共有するので、各テストの後で元へ戻す。
 * URL・ID は架空。
 */

'use strict';

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');

const SETTINGS_URL =
	'/wp-admin/edit.php?post_type=affilicard_product&page=affilicard-settings';
const WORK_URL = 'https://www.linkcheck.example.test/title/e2e-1';
const AFFILIATE_URL = 'https://asp.example.test/click?pid=E2E-LINKCHECK';
const PROBED_OPTION = 'affilicard_e2e_link_check_probed';
const ROBOTS_URL = 'https://www.linkcheck.example.test/robots.txt';

function wp(args) {
	return execFileSync('npx', ['wp-env', 'run', 'tests-cli', 'wp', ...args], {
		encoding: 'utf8',
	});
}

/**
 * 作品ページが code を返す状態で、確認を 1 回ぶん走らせる（$days 日後の時刻で）。
 * 開いた URL は PROBED_OPTION に足していく。
 *
 * @param {number}      days   今からの日数（確かめ直しの間隔を越えるため）
 * @param {number}      code   作品ページが返すステータス
 * @param {string|null} robots robots.txt の本文（null なら robots.txt は 404＝制限なし）
 */
function runLinkCheck(days, code = 404, robots = null) {
	wp([
		'eval',
		[
			"add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {",
			`  $probed = get_option( '${PROBED_OPTION}', array() );`,
			'  $probed[] = $url;',
			`  update_option( '${PROBED_OPTION}', $probed, false );`,
			`  $robots = ${robots === null ? 'null' : `base64_decode( '${Buffer.from(robots).toString('base64')}' )`};`,
			`  if ( '${ROBOTS_URL}' === $url ) {`,
			"    return array( 'headers' => array(), 'body' => (string) $robots, 'response' => array( 'code' => null === $robots ? 404 : 200, 'message' => '' ), 'cookies' => array(), 'filename' => null );",
			'  }',
			`  $code = str_starts_with( $url, 'https://www.linkcheck.example.test/' ) ? ${code} : 200;`,
			"  return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );",
			'}, 10, 3 );',
			"delete_option( 'affilicard_link_check_cursor' );",
			// robots.txt は 1 日キャッシュされる。実行ごとに読み直させる。
			"delete_transient( \\Affilicard\\LinkCheck\\RobotsPolicy::TRANSIENT_PREFIX . md5( 'https://www.linkcheck.example.test' ) );",
			'$runner = new \\Affilicard\\LinkCheck\\LinkCheckRunner( new \\Affilicard\\Repository\\ProductRepository(), \\Affilicard\\Plugin::buildProviderRegistry() );',
			// 対象はこの spec の商品だけ（ほかのプラットフォームは確認しない設定にしてある）。
			`$runner->run( time() + ${days} * DAY_IN_SECONDS + 60 );`,
		].join('\n'),
	]);
}

function probedUrls() {
	const out = wp(['option', 'get', PROBED_OPTION, '--format=json']);
	return JSON.parse(out.trim() || '[]');
}

async function restClient(page) {
	await page.goto('/wp-admin/');
	const nonce = (
		await (
			await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')
		).text()
	).trim();
	return async (method, route, data) => {
		// クエリは rest_route の外に付ける（中に入れると経路の一部として扱われる）。
		const [path, query] = route.split('?');
		const res = await page.request.fetch(
			`/?rest_route=${encodeURIComponent(path)}${query ? `&${query}` : ''}`,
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

test.describe('リンクの生存確認', () => {
	let api;
	let originalPlatforms;
	let originalGeneral;
	// この spec が作った商品・記事。同じ DB で再実行しても残らないよう、後で消す。
	let createdIds;

	test.beforeEach(async ({ page }) => {
		originalPlatforms = undefined;
		originalGeneral = undefined;
		createdIds = [];
		api = await restClient(page);
		originalPlatforms = await api('GET', '/affilicard/v1/platforms');
		originalGeneral = await api('GET', '/affilicard/v1/settings');
		wp(['eval', `delete_option( '${PROBED_OPTION}' );`]);
	});

	test.afterEach(async () => {
		// 途中で失敗しても消す（残ると次の実行で古い商品の作品ページまで確かめる）。
		if (createdIds.length > 0) {
			wp(['post', 'delete', ...createdIds.map(String), '--force']);
		}
		// 読めなかった値は戻さない（platforms 無しで PUT すると一覧が空になる）。
		if (originalPlatforms) {
			await api('PUT', '/affilicard/v1/platforms', {
				platforms: originalPlatforms,
			});
		}
		wp(['eval', `delete_option( '${PROBED_OPTION}' );`]);
		if (originalGeneral) {
			await api('PUT', '/affilicard/v1/settings', {
				link_check_enabled: Boolean(originalGeneral.link_check_enabled),
				link_check_interval_days:
					originalGeneral.link_check_interval_days ?? 7,
			});
		}
	});

	test('2 回続けて 404 の購入リンクはカードから外れ、「表示に戻す」で戻る', async ({
		page,
	}) => {
		// この spec のプラットフォームだけを確かめる（ほかの商品の購入リンクを開かない）。
		await api('PUT', '/affilicard/v1/platforms', {
			platforms: [
				...originalPlatforms
					.filter((p) => p.code !== 'e2e-linkcheck')
					.map((p) => ({ ...p, linkCheck: 'none' })),
				{
					code: 'e2e-linkcheck',
					name: 'E2E 生存確認',
					provider: 'manual',
					enabled: true,
					displayOrder: 95,
					applicableTypes: ['vod'],
					buttonLabel: '生存確認で見る',
					brandColor: '#444444',
					buttonTextColor: '#ffffff',
					linkTemplate: '',
					linkHosts: ['linkcheck.example.test'],
					linkCheck: 'http_status',
				},
			],
		});

		// 1. 一般設定でオンにする（既定はオフ）。
		await page.goto(SETTINGS_URL);
		const toggle = page.getByLabel(
			'作品ページが無くなった購入リンクを確かめる（リンクの生存確認）'
		);
		await toggle.uncheck();
		await toggle.check();
		await page.getByLabel('確認の間隔').selectOption('14');
		await page.getByRole('button', { name: '保存', exact: true }).click();
		await expect(
			page
				.locator('.components-notice__content')
				.getByText('保存しました')
		).toBeVisible();
		const general = await api('GET', '/affilicard/v1/settings');
		expect(general.link_check_enabled).toBe(true);
		expect(general.link_check_interval_days).toBe(14);

		const product = await api('POST', '/wp/v2/affilicard_product', {
			title: 'E2E 生存確認の商品',
			status: 'publish',
			meta: {
				affilicard_product_type: 'vod',
				affilicard_listings: [
					{
						platform: 'e2e-linkcheck',
						enabled: true,
						offers: [
							{
								regular_url: WORK_URL,
								affiliate_url: AFFILIATE_URL,
								// 新規作成で送った結果は使われない（書くのは確認だけ）。
								link_status: 'gone',
								link_gone_count: '2',
							},
						],
					},
				],
			},
		});
		createdIds.push(product.id);
		const post = await api('POST', '/wp/v2/posts', {
			title: 'E2E 生存確認の記事',
			status: 'publish',
			content: `<!-- wp:affilicard/product-card {"productId":${product.id}} /-->`,
		});
		createdIds.push(post.id);
		const cta = page.locator(
			`.affilicard-card a.affilicard-card__cta[href="${AFFILIATE_URL}"]`
		);

		await page.goto(`/?p=${post.id}`);
		await expect(cta).toHaveCount(1);

		// 2. 1 回目の 404 ではまだ出す。1 日後の 2 回目で外す。
		runLinkCheck(0);
		await page.goto(`/?p=${post.id}`);
		await expect(cta).toHaveCount(1);

		runLinkCheck(1);
		await page.goto(`/?p=${post.id}`);
		await expect(cta).toHaveCount(0);

		// 作品ページが戻れば、次の確認（間隔 14 日のあと）で自動でカードに戻る。
		runLinkCheck(16, 200);
		await page.goto(`/?p=${post.id}`);
		await expect(cta).toHaveCount(1);

		// もう一度 2 回続けて 404 にして外す（このあと「表示に戻す」を確かめる）。
		runLinkCheck(31);
		runLinkCheck(32);
		await page.goto(`/?p=${post.id}`);
		await expect(cta).toHaveCount(0);

		// 4. 開いたのは robots.txt と作品ページだけ。
		const probed = probedUrls();
		expect(probed).toEqual(Array(5).fill([ROBOTS_URL, WORK_URL]).flat());
		expect(probed).not.toContain(AFFILIATE_URL);

		// 3. 商品編集画面で「表示に戻す」→ 保存。
		await page.goto(`/wp-admin/post.php?post=${product.id}&action=edit`);
		await page.waitForFunction(
			() =>
				window.wp &&
				window.wp.data &&
				window.wp.data.dispatch('core/preferences')
		);
		await page.evaluate(() => {
			window.wp.data
				.dispatch('core/preferences')
				.set('core/edit-post', 'welcomeGuide', false);
		});
		for (const name of [
			'Affilicard 商品設定',
			'プラットフォーム listing',
		]) {
			const panel = page.getByRole('button', { name });
			await expect(panel).toBeVisible({ timeout: 15_000 });
			if ((await panel.getAttribute('aria-expanded')) === 'false') {
				await panel.click();
			}
		}
		await expect(
			page.getByText('作品ページが見つかりません（カードに表示しません）')
		).toBeVisible();
		await page.getByRole('button', { name: '表示に戻す' }).click();
		await page
			.getByRole('button', { name: /^(Save|Update|保存|更新)$/ })
			.first()
			.click();
		await page.waitForFunction(() => {
			const editor = window.wp?.data?.select('core/editor');
			return (
				!!editor &&
				!editor.isSavingPost() &&
				!editor.isEditedPostDirty()
			);
		});

		const saved = await api(
			'GET',
			`/wp/v2/affilicard_product/${product.id}?context=edit`
		);
		const offer = saved.meta.affilicard_listings[0].offers[0];
		expect(offer.link_status).toBe('');
		expect(offer.link_gone_count).toBe('0');
		expect(offer).not.toHaveProperty('link_reset');

		await page.goto(`/?p=${post.id}`);
		await expect(cta).toHaveCount(1);
	});

	test('robots.txt で禁止された作品ページは開かず、カードもそのまま', async ({
		page,
	}) => {
		await api('PUT', '/affilicard/v1/platforms', {
			platforms: [
				...originalPlatforms
					.filter((p) => p.code !== 'e2e-linkcheck')
					.map((p) => ({ ...p, linkCheck: 'none' })),
				{
					code: 'e2e-linkcheck',
					name: 'E2E 生存確認',
					provider: 'manual',
					enabled: true,
					displayOrder: 95,
					applicableTypes: ['vod'],
					buttonLabel: '生存確認で見る',
					brandColor: '#444444',
					buttonTextColor: '#ffffff',
					linkTemplate: '',
					linkHosts: ['linkcheck.example.test'],
					linkCheck: 'http_status',
				},
			],
		});
		await api('PUT', '/affilicard/v1/settings', {
			link_check_enabled: true,
			link_check_interval_days: 7,
		});

		const product = await api('POST', '/wp/v2/affilicard_product', {
			title: 'E2E robots.txt の商品',
			status: 'publish',
			meta: {
				affilicard_product_type: 'vod',
				affilicard_listings: [
					{
						platform: 'e2e-linkcheck',
						enabled: true,
						offers: [
							{
								regular_url: WORK_URL,
								affiliate_url: AFFILIATE_URL,
							},
						],
					},
				],
			},
		});
		createdIds.push(product.id);
		const post = await api('POST', '/wp/v2/posts', {
			title: 'E2E robots.txt の記事',
			status: 'publish',
			content: `<!-- wp:affilicard/product-card {"productId":${product.id}} /-->`,
		});
		createdIds.push(post.id);

		// 検索エンジンだけを許し、ほかのボットを断るサイト（配信サービスでよくある形）。
		const robots =
			'User-agent: *\nDisallow: /\n\nUser-agent: googlebot\nAllow: /\n';
		runLinkCheck(0, 404, robots);
		// 確かめられなかった（禁止）ときも時刻は進むので、次は間隔（7 日）のあと。
		runLinkCheck(8, 404, robots);

		// 作品ページは 404 を返す状態だが、開いていないので外れない。
		await page.goto(`/?p=${post.id}`);
		await expect(
			page.locator(
				`.affilicard-card a.affilicard-card__cta[href="${AFFILIATE_URL}"]`
			)
		).toHaveCount(1);
		expect(probedUrls()).toEqual([ROBOTS_URL, ROBOTS_URL]);
	});
});
