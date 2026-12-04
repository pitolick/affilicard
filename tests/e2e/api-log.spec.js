/**
 * E2E spec: API の利用記録（日次集計・停止の履歴）と `GET /affilicard/v1/api-status`
 *
 * 1. 更新キューの画面に、日ごとの呼び出し回数と停止の履歴が出る
 * 2. REST は edit_posts を持つ投稿者なら読め、購読者・未ログインは読めない
 * 3. 記録を OFF にして保存すると画面がその旨に変わる（今ある記録は残る）
 * 4. 残す日数を短くして保存すると、確認のうえ古い記録をその場で消す
 * 5. 「記録を消す」で記録を消す（今の停止は残す）
 *
 * 実 API を叩いて 429 は起こせない（外部 API はモックする方針）ので、ApiUsage / PauseHistory が
 * 書く option を wp-cli で直接置く。記録・切り詰めの判定そのものは PHPUnit で網羅済み。
 */

'use strict';

const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const { newApiContext } = require('./helpers/rest-offers');

const SETTINGS_URL =
	'/wp-admin/edit.php?post_type=affilicard_product&page=affilicard-settings';

/**
 * `wp-env run tests-cli wp <args...>` をシェルを介さずに実行し、出力を返す。
 *
 * @param {string[]} args
 * @param {Object}   [options]
 * @param {boolean}  [options.allowFailure]
 * @return {string} 標準出力。
 */
function wp(args, { allowFailure = false } = {}) {
	try {
		return execFileSync(
			'npx',
			['wp-env', 'run', 'tests-cli', 'wp', ...args],
			{ encoding: 'utf8' }
		);
	} catch (error) {
		if (allowFailure) {
			return '';
		}
		throw error;
	}
}

function wpEval(code) {
	return wp(['eval', code]);
}

/**
 * 今日・1 日前・5 日前の日次集計と、5 日前に解けた停止・今続いている停止を置く。設定は既定に戻す。
 *
 * 日付は、テストの途中で 0 時をまたいでも期待値が変わらない位置に置く（既定の 7 日でも 3 日に縮めても、
 * 残る・消えるが 1 日ずれても入れ替わらない）。
 */
function seedLog() {
	wpEval(
		[
			'$day = DAY_IN_SECONDS; $now = time();',
			"$general = get_option( 'affilicard_general', array() ); $general = is_array( $general ) ? $general : array();",
			"unset( $general['api_log_enabled'], $general['api_log_retention_days'] );",
			"update_option( 'affilicard_general', $general, false );",
			"update_option( 'affilicard_api_usage_amazon', array(",
			"  wp_date( 'Y-m-d', $now ) => array( 'calls' => 101, 'rate_limited' => 2, 'not_eligible' => 0 ),",
			"  wp_date( 'Y-m-d', $now - 1 * $day ) => array( 'calls' => 202, 'rate_limited' => 0, 'not_eligible' => 0 ),",
			"  wp_date( 'Y-m-d', $now - 5 * $day ) => array( 'calls' => 505, 'rate_limited' => 0, 'not_eligible' => 3 ),",
			'), false );',
			"update_option( 'affilicard_pause_history_amazon', array(",
			"  array( 'reason' => 'not_eligible', 'started' => $now - 5 * $day - 3600, 'last_failed_at' => $now - 5 * $day - 600, 'failures' => 4, 'ended' => $now - 5 * $day, 'end' => 'recovered' ),",
			"  array( 'reason' => 'rate_limited', 'started' => $now - 120, 'last_failed_at' => $now - 60, 'failures' => 2, 'ended' => null, 'end' => null ),",
			'), false );',
			"update_option( 'affilicard_account_pause_amazon', array( 'until' => $now + 3600, 'reason' => 'rate_limited', 'since' => $now - 120, 'streak' => 2, 'updated' => $now - 60 ), false );",
		].join(' ')
	);
}

function clearLog() {
	wpEval(
		"delete_option( 'affilicard_api_usage_amazon' ); delete_option( 'affilicard_pause_history_amazon' ); delete_option( 'affilicard_account_pause_amazon' );" +
			" $general = get_option( 'affilicard_general', array() ); if ( is_array( $general ) ) { unset( $general['api_log_enabled'], $general['api_log_retention_days'] ); update_option( 'affilicard_general', $general, false ); }"
	);
}

function optionJson(key) {
	const out = wpEval(
		`echo 'JSON:' . wp_json_encode( get_option( '${key}', null ) );`
	);
	const line = out.split('\n').find((l) => l.includes('JSON:'));
	return JSON.parse(line.slice(line.indexOf('JSON:') + 5));
}

/**
 * 指定ロールの E2E 用ユーザーを作り直し、Application Password の Basic 認証ヘッダを返す。
 *
 * @param {string} role
 * @return {{Authorization: string}} ヘッダ。
 */
function userWithAppPassword(role) {
	const login = `affilicard-e2e-${role}`;
	wp(['user', 'delete', login, '--yes'], { allowFailure: true });
	wp([
		'user',
		'create',
		login,
		`${login}@example.test`,
		`--role=${role}`,
		'--porcelain',
	]);
	const password = wp([
		'user',
		'application-password',
		'create',
		login,
		'affilicard-e2e',
		'--porcelain',
	])
		.split('\n')
		.map((l) => l.trim())
		.find((l) => /^[A-Za-z0-9]{20,}$/.test(l));
	if (!password) {
		throw new Error(`application password for ${role} was not created`);
	}
	return {
		Authorization:
			'Basic ' + Buffer.from(`${login}:${password}`).toString('base64'),
	};
}

async function openQueueTab(page) {
	await page.goto(SETTINGS_URL);
	await page.getByRole('tab', { name: '更新キュー' }).click();
	await expect(
		page.getByRole('heading', { name: 'API の利用記録' })
	).toBeVisible({ timeout: 15_000 });
}

test.describe.configure({ mode: 'serial' });

test.describe('API の利用記録', () => {
	test.beforeEach(() => {
		seedLog();
	});

	test.afterAll(() => {
		clearLog();
		for (const role of ['author', 'subscriber']) {
			wp(['user', 'delete', `affilicard-e2e-${role}`, '--yes'], {
				allowFailure: true,
			});
		}
	});

	test('更新キューの画面に日ごとの呼び出し回数と停止の履歴が出る', async ({
		page,
	}) => {
		await openQueueTab(page);
		const log = page.locator('.affilicard-api-log');

		await expect(log).toContainText('残す日数: 7日');
		const usage = log.locator('.affilicard-api-log__usage tbody tr');
		await expect(usage).toHaveCount(3);
		// 新しい日から並ぶ。
		await expect(usage.nth(0)).toContainText('101');
		await expect(usage.nth(2)).toContainText('505');

		const pauses = log.locator('.affilicard-api-log__pauses tbody tr');
		await expect(pauses).toHaveCount(2);
		await expect(pauses.nth(0)).toContainText('上限 (429)');
		await expect(pauses.nth(0)).toContainText('停止中');
		await expect(pauses.nth(1)).toContainText('利用条件 (403)');
	});

	test('REST は投稿者なら読め、購読者・未ログインは読めない', async () => {
		const author = userWithAppPassword('author');
		const subscriber = userWithAppPassword('subscriber');
		const api = await newApiContext();
		try {
			const ok = await api.get('/wp-json/affilicard/v1/api-status', {
				headers: author,
			});
			expect(ok.status()).toBe(200);
			const body = await ok.json();
			expect(body.logging).toEqual({ enabled: true, retention_days: 7 });
			const amazon = body.accounts.find((a) => a.code === 'amazon');
			expect(amazon.usage.map((d) => d.calls)).toEqual([505, 202, 101]);
			expect(amazon.pauses.map((p) => p.status)).toEqual([
				'recovered',
				'ongoing',
			]);
			expect(amazon.current_pause).toMatchObject({
				reason: 'rate_limited',
				active: true,
			});
			// 決まったキーだけを返す（認証情報や価格を含めない）。
			expect(Object.keys(body)).toEqual([
				'logging',
				'timezone',
				'generated_at',
				'accounts',
			]);
			expect(Object.keys(amazon)).toEqual([
				'code',
				'label',
				'usage',
				'freshness',
				'freshness_passes',
				'pauses',
				'current_pause',
			]);

			// 投稿者は記録を消せない。
			const del = await api.delete('/wp-json/affilicard/v1/api-status', {
				headers: author,
			});
			expect(del.status()).toBe(403);

			const denied = await api.get('/wp-json/affilicard/v1/api-status', {
				headers: subscriber,
			});
			expect(denied.status()).toBe(403);

			const anon = await api.get('/wp-json/affilicard/v1/api-status');
			expect(anon.status()).toBe(401);
		} finally {
			await api.dispose();
		}
	});

	test('記録を OFF にして保存すると、今ある記録は残したまま新しく記録しない', async ({
		page,
	}) => {
		await openQueueTab(page);
		await page.getByLabel('API の利用記録を残す', { exact: true }).click();
		await page.getByRole('button', { name: '保存', exact: true }).click();

		await expect(page.locator('.affilicard-api-log')).toContainText(
			'記録を残す設定がオフです',
			{ timeout: 15_000 }
		);
		await expect(
			page.locator('.affilicard-api-log__usage tbody tr')
		).toHaveCount(3);
		expect(optionJson('affilicard_general').api_log_enabled).toBe(false);

		// OFF の間は記録しない（ApiUsage::record を直接呼んで確かめる）。
		wpEval(
			"\\Affilicard\\Queue\\ApiUsage::record( 'amazon', 'calls', time() );"
		);
		const today = optionJson('affilicard_api_usage_amazon');
		expect(Object.values(today).map((d) => d.calls)).toContain(101);
		expect(Object.values(today).map((d) => d.calls)).not.toContain(102);
	});

	test('残す日数を短くして保存すると、確認のうえ古い記録をその場で消す', async ({
		page,
	}) => {
		await openQueueTab(page);
		page.once('dialog', (dialog) => dialog.accept());
		await page.getByLabel('API の利用記録を残す日数 (日)').fill('3');
		await page.getByRole('button', { name: '保存', exact: true }).click();

		const usage = page.locator('.affilicard-api-log__usage tbody tr');
		await expect(usage).toHaveCount(2, { timeout: 15_000 });
		await expect(
			page.locator('.affilicard-api-log__pauses tbody tr')
		).toHaveCount(1);
		// 保存からも消えている（読むときに隠しているだけではない）。
		expect(
			Object.keys(optionJson('affilicard_api_usage_amazon'))
		).toHaveLength(2);
		expect(optionJson('affilicard_pause_history_amazon')).toHaveLength(1);
	});

	test('「記録を消す」で記録を消し、今の停止は残す', async ({ page }) => {
		await openQueueTab(page);
		page.once('dialog', (dialog) => dialog.accept());
		await page.getByRole('button', { name: '記録を消す' }).click();

		await expect(page.locator('.affilicard-api-log')).toContainText(
			'記録はまだありません。',
			{ timeout: 15_000 }
		);
		// 今の停止（価格更新を止める記録）は残る。
		await expect(
			page.locator('.affilicard-queue-panel__api-pause')
		).toContainText('一時停止中');
		expect(optionJson('affilicard_api_usage_amazon')).toBeNull();
		expect(optionJson('affilicard_pause_history_amazon')).toBeNull();
		expect(optionJson('affilicard_account_pause_amazon')).not.toBeNull();
	});
});
