/**
 * Tests for src/Admin/components/QueuePanel.jsx
 *
 * @wordpress/components is mocked globally via jest.config.js moduleNameMapper
 * (see tests/js/__mocks__/wordpress-components.js).
 *
 * v2.4.0: the queue summary is keyed by account code ('rakuten'/'dmm') rather than
 * provider code, and each row carries its own `label` (from the REST payload via
 * AccountRegistry) so the component never needs a client-side code→label map.
 */

jest.mock('../../../src/Admin/api/queue');
jest.mock('../../../src/Admin/api/settings');
jest.mock('../../../src/Admin/api/apiStatus');

import { render, screen, waitFor, fireEvent } from '@testing-library/react';
import {
	QueuePanel,
	apiPauseText,
	apiUsageText,
	parseApiLogRetentionDays,
} from '../../../src/Admin/components/QueuePanel';
import {
	fetchQueueStats,
	setPaused,
	clearQueue,
	deleteFailed,
	retryFailed,
	cancelPending,
} from '../../../src/Admin/api/queue';
import { fetchSettings, updateSettings } from '../../../src/Admin/api/settings';
import { fetchApiStatus } from '../../../src/Admin/api/apiStatus';

const baseStats = {
	summary: {
		rakuten: {
			code: 'rakuten',
			label: '楽天',
			pending: 3,
			in_progress: 1,
			failed: 2,
			complete: 42,
		},
		dmm: {
			code: 'dmm',
			label: 'DMM',
			pending: 0,
			in_progress: 0,
			failed: 0,
			complete: 0,
		},
	},
	depth: 4,
	paused: false,
	// 掃引が直近に完走した想定（Task 12）。個別テストで上書きして未実行/超過ケースを検証する。
	last_sweep_completed_at: new Date(
		Date.now() - 30 * 60 * 1000
	).toISOString(),
};

const baseSettings = {
	queue_paused: false,
	refresh_interval_hours: 3,
	throttle_overrides: { rakuten: 1500 },
	retention_done_hours: 24,
	retention_failed_days: 7,
	api_log_enabled: true,
	api_log_retention_days: 30,
};

beforeEach(() => {
	fetchQueueStats.mockReset();
	setPaused.mockReset();
	clearQueue.mockReset();
	deleteFailed.mockReset();
	retryFailed.mockReset();
	cancelPending.mockReset();
	fetchSettings.mockReset();
	updateSettings.mockReset();

	fetchQueueStats.mockResolvedValue(baseStats);
	fetchSettings.mockResolvedValue(baseSettings);
	setPaused.mockResolvedValue({ ok: true, paused: true });
	clearQueue.mockResolvedValue({ ok: true, cleared: 3 });
	deleteFailed.mockResolvedValue({ ok: true, deleted: 2 });
	retryFailed.mockResolvedValue({ ok: true, retried: 2 });
	cancelPending.mockResolvedValue({ ok: true, cancelled: 3 });
	updateSettings.mockResolvedValue(baseSettings);
	fetchApiStatus.mockReset();
	fetchApiStatus.mockResolvedValue({
		logging: { enabled: true, retention_days: 30 },
		timezone: 'Asia/Tokyo',
		accounts: [],
	});
});

afterEach(() => {
	jest.restoreAllMocks();
});

describe('QueuePanel', () => {
	test('shows loading state before fetch resolves', () => {
		fetchQueueStats.mockReturnValue(new Promise(() => {}));
		fetchSettings.mockReturnValue(new Promise(() => {}));
		render(<QueuePanel />);
		expect(screen.getByText('読み込み中…')).toBeInTheDocument();
	});

	test('renders account-wise summary counts and the queue depth', async () => {
		render(<QueuePanel />);
		await waitFor(() =>
			expect(screen.getByText('楽天')).toBeInTheDocument()
		);
		expect(screen.getByText('DMM')).toBeInTheDocument();
		// exact-string matches (not substring regex) so the assertion targets
		// only the leaf <span>, not an ancestor whose aggregated textContent
		// happens to contain the same substring (which would make
		// getByText() throw for finding multiple matches).
		expect(screen.getByText('未処理: 3')).toBeInTheDocument();
		expect(screen.getByText('処理中: 1')).toBeInTheDocument();
		expect(screen.getByText('失敗: 2')).toBeInTheDocument();
		// 完了件数（症状4 の可視化ギャップ対応）も account 行に表示する。
		expect(screen.getByText('完了: 42')).toBeInTheDocument();
		expect(screen.getByText('キューの深さ: 4')).toBeInTheDocument();
	});

	// cron 健全性の可視化（Task 12）: 最後の掃引からの経過時間と、想定間隔（3倍）を
	// 超えた場合の警告表示を検証する。「now」を固定せず Date.now() 起点で相対時刻を
	// 組み立てることで、実行タイミングに依存しないテストにする。
	test('shows how many hours ago the last sweep completed', async () => {
		const fiveHoursAgo = new Date(
			Date.now() - 5 * 60 * 60 * 1000
		).toISOString();
		fetchQueueStats.mockResolvedValue({
			...baseStats,
			last_sweep_completed_at: fiveHoursAgo,
		});
		fetchSettings.mockResolvedValue({
			...baseSettings,
			refresh_interval_hours: 3,
		});

		render(<QueuePanel />);

		await waitFor(() =>
			expect(screen.getByText(/最後の掃引/)).toBeInTheDocument()
		);
		expect(screen.getByText(/5時間前/)).toBeInTheDocument();
	});

	test('shows "未実行" when the sweep has never completed', async () => {
		fetchQueueStats.mockResolvedValue({
			...baseStats,
			last_sweep_completed_at: '',
		});

		render(<QueuePanel />);

		await waitFor(() =>
			expect(screen.getByText(/最後の掃引/)).toBeInTheDocument()
		);
		expect(screen.getByText(/未実行/)).toBeInTheDocument();
		expect(
			screen.queryByRole('link', { name: /運用ドキュメント/ })
		).not.toBeInTheDocument();
	});

	test('warns with a link to the operations doc when the sweep is far overdue', async () => {
		// refresh_interval_hours=3 の3倍=9h。10h経過は超過している。
		const tenHoursAgo = new Date(
			Date.now() - 10 * 60 * 60 * 1000
		).toISOString();
		fetchQueueStats.mockResolvedValue({
			...baseStats,
			last_sweep_completed_at: tenHoursAgo,
		});
		fetchSettings.mockResolvedValue({
			...baseSettings,
			refresh_interval_hours: 3,
		});

		render(<QueuePanel />);

		await waitFor(() =>
			expect(screen.getByText(/運用ドキュメント/)).toBeInTheDocument()
		);
		const link = screen.getByRole('link', { name: /運用ドキュメント/ });
		expect(link.getAttribute('href')).toEqual(
			expect.stringContaining('operations-refresh-queue.md')
		);
	});

	test('does not warn when the sweep is within the expected interval', async () => {
		const oneHourAgo = new Date(
			Date.now() - 1 * 60 * 60 * 1000
		).toISOString();
		fetchQueueStats.mockResolvedValue({
			...baseStats,
			last_sweep_completed_at: oneHourAgo,
		});
		fetchSettings.mockResolvedValue({
			...baseSettings,
			refresh_interval_hours: 3,
		});

		render(<QueuePanel />);

		await waitFor(() =>
			expect(screen.getByText(/最後の掃引/)).toBeInTheDocument()
		);
		expect(
			screen.queryByRole('link', { name: /運用ドキュメント/ })
		).not.toBeInTheDocument();
	});

	test('toggling the pause switch calls setPaused with the new value', async () => {
		render(<QueuePanel />);
		const toggle = await screen.findByLabelText(/一時停止/);
		fireEvent.click(toggle);
		await waitFor(() => expect(setPaused).toHaveBeenCalledWith(true));
	});

	test('"キューを全て削除" calls both clearQueue and deleteFailed', async () => {
		render(<QueuePanel />);
		const button = await screen.findByRole('button', {
			name: '未処理と失敗を削除',
		});
		fireEvent.click(button);
		await waitFor(() => expect(clearQueue).toHaveBeenCalled());
		await waitFor(() => expect(deleteFailed).toHaveBeenCalled());
	});

	test('"キューを全て削除" shows an accurate success message that excludes in-progress jobs', async () => {
		render(<QueuePanel />);
		const button = await screen.findByRole('button', {
			name: '未処理と失敗を削除',
		});
		fireEvent.click(button);
		// 実行中のジョブは止められないため、成功通知は「全て削除」ではなく
		// 未処理と失敗のみを削除した旨・実行中は残る旨を明示する（CodeRabbit 指摘）。
		await waitFor(() =>
			expect(
				screen.getByText(
					'未処理と失敗のジョブを削除しました（実行中のジョブは完了まで動きます）'
				)
			).toBeInTheDocument()
		);
	});

	test('when the post-action stats reload fails, it shows an error (not a false success)', async () => {
		// 初回ロードは成功、操作後の再取得だけ失敗させる。
		fetchQueueStats
			.mockResolvedValueOnce(baseStats)
			.mockRejectedValueOnce(new Error('stats reload failed'));

		render(<QueuePanel />);
		const button = await screen.findByRole('button', {
			name: '失敗分を削除',
		});
		fireEvent.click(button);

		await waitFor(() => expect(deleteFailed).toHaveBeenCalled());
		// 操作自体は走っても、統計の再取得に失敗したら成功と言い切らない。
		await waitFor(() =>
			expect(
				screen.getByText(
					'操作は実行しましたが、最新のキュー状態の取得に失敗しました。画面を再読み込みしてください。'
				)
			).toBeInTheDocument()
		);
		expect(
			screen.queryByText('失敗分を削除しました')
		).not.toBeInTheDocument();
	});

	test('initial stats load failure surfaces an error notice instead of a silent empty queue', async () => {
		fetchQueueStats.mockReset();
		fetchQueueStats.mockRejectedValue(new Error('boom'));

		render(<QueuePanel />);

		// 空 stats へ黙って差し替えて「成功／空」に見せず、取得失敗の Notice を出す。
		await waitFor(() =>
			expect(
				screen.getByText(
					'キュー状態の取得に失敗しました。表示が最新でない可能性があります。'
				)
			).toBeInTheDocument()
		);
	});

	test('"失敗分を削除" calls only deleteFailed', async () => {
		render(<QueuePanel />);
		const button = await screen.findByRole('button', {
			name: '失敗分を削除',
		});
		fireEvent.click(button);
		await waitFor(() => expect(deleteFailed).toHaveBeenCalled());
		expect(clearQueue).not.toHaveBeenCalled();
	});

	test('"失敗分を再試行" calls retryFailed', async () => {
		render(<QueuePanel />);
		const button = await screen.findByRole('button', {
			name: '失敗分を再試行',
		});
		fireEvent.click(button);
		await waitFor(() => expect(retryFailed).toHaveBeenCalled());
	});

	test('"未処理をキャンセル" calls cancelPending', async () => {
		render(<QueuePanel />);
		const button = await screen.findByRole('button', {
			name: '未処理をキャンセル',
		});
		fireEvent.click(button);
		await waitFor(() => expect(cancelPending).toHaveBeenCalled());
	});

	test('saving settings calls updateSettings with edited retention/throttle values', async () => {
		render(<QueuePanel />);
		const retentionInput = await screen.findByLabelText(/失敗保持日数/);
		fireEvent.change(retentionInput, { target: { value: '14' } });

		const saveButton = screen.getByRole('button', { name: '保存' });
		fireEvent.click(saveButton);

		await waitFor(() =>
			expect(updateSettings).toHaveBeenCalledWith(
				expect.objectContaining({ retention_failed_days: 14 })
			)
		);
	});

	test('saving settings after toggling pause does not send queue_paused (pause stays server-owned)', async () => {
		render(<QueuePanel />);

		const toggle = await screen.findByLabelText(/一時停止/);
		fireEvent.click(toggle);
		await waitFor(() => expect(setPaused).toHaveBeenCalledWith(true));

		const saveButton = screen.getByRole('button', { name: '保存' });
		fireEvent.click(saveButton);

		await waitFor(() => expect(updateSettings).toHaveBeenCalled());
		const payload = updateSettings.mock.calls[0][0];
		expect(payload).not.toHaveProperty('queue_paused');

		// pause の切り替え結果（stats.paused）は保存後も維持される
		// （loadStats は onSaveSettings から呼ばれないため revert されない）。
		expect(screen.getByLabelText(/一時停止/)).toBeChecked();
	});

	test('API の利用記録を残すかどうかを保存できる', async () => {
		render(<QueuePanel />);
		const toggle = await screen.findByLabelText('API の利用記録を残す');
		expect(toggle).toBeChecked();
		fireEvent.click(toggle);

		fireEvent.click(screen.getByRole('button', { name: '保存' }));

		await waitFor(() =>
			expect(updateSettings).toHaveBeenCalledWith(
				expect.objectContaining({
					api_log_enabled: false,
					api_log_retention_days: 30,
				})
			)
		);
	});

	test('残す日数を延ばすときは確かめずに保存し、利用記録を読み直す', async () => {
		const confirm = jest.spyOn(window, 'confirm');
		render(<QueuePanel />);
		const input = await screen.findByLabelText(/API の利用記録を残す日数/);
		await waitFor(() => expect(fetchApiStatus).toHaveBeenCalledTimes(1));
		fireEvent.change(input, { target: { value: '90' } });

		fireEvent.click(screen.getByRole('button', { name: '保存' }));

		await waitFor(() =>
			expect(updateSettings).toHaveBeenCalledWith(
				expect.objectContaining({ api_log_retention_days: 90 })
			)
		);
		expect(confirm).not.toHaveBeenCalled();
		await waitFor(() => expect(fetchApiStatus).toHaveBeenCalledTimes(2));
	});

	test('残す日数を短くするときは確かめ、やめたら保存しない', async () => {
		const confirm = jest.spyOn(window, 'confirm').mockReturnValue(false);
		render(<QueuePanel />);
		const input = await screen.findByLabelText(/API の利用記録を残す日数/);
		fireEvent.change(input, { target: { value: '7' } });

		fireEvent.click(screen.getByRole('button', { name: '保存' }));

		await waitFor(() => expect(confirm).toHaveBeenCalledTimes(1));
		await waitFor(() =>
			expect(screen.getByRole('button', { name: '保存' })).toBeEnabled()
		);
		expect(updateSettings).not.toHaveBeenCalled();

		confirm.mockReturnValue(true);
		fireEvent.click(screen.getByRole('button', { name: '保存' }));
		await waitFor(() =>
			expect(updateSettings).toHaveBeenCalledWith(
				expect.objectContaining({ api_log_retention_days: 7 })
			)
		);
	});

	test('保存されている日数が画面を開いた後に変わっていたら、その値と比べて確かめる', async () => {
		const confirm = jest.spyOn(window, 'confirm').mockReturnValue(false);
		render(<QueuePanel />);
		const input = await screen.findByLabelText(/API の利用記録を残す日数/);
		// 別の画面で 90 日に延ばされた。この画面で 60 日にすると短くなる。
		fetchSettings.mockResolvedValue({
			...baseSettings,
			api_log_retention_days: 90,
		});
		fireEvent.change(input, { target: { value: '60' } });

		fireEvent.click(screen.getByRole('button', { name: '保存' }));

		await waitFor(() => expect(confirm).toHaveBeenCalledTimes(1));
		expect(updateSettings).not.toHaveBeenCalled();
	});

	test('設定を読めなかった画面で保存しても、残す日数と記録の ON/OFF は送らない', async () => {
		fetchSettings.mockRejectedValue(new Error('500'));
		render(<QueuePanel />);
		const save = await screen.findByRole('button', { name: '保存' });

		fireEvent.click(save);

		await waitFor(() => expect(updateSettings).toHaveBeenCalledTimes(1));
		const payload = updateSettings.mock.calls[0][0];
		expect(payload).not.toHaveProperty('api_log_retention_days');
		expect(payload).not.toHaveProperty('api_log_enabled');
	});

	test('記録をオフにして保存すると、account 行は回数の代わりにオフと出す', async () => {
		fetchQueueStats.mockResolvedValue({
			...baseStats,
			summary: {
				...baseStats.summary,
				amazon: {
					code: 'amazon',
					label: 'Amazon',
					pending: 0,
					in_progress: 0,
					failed: 0,
					complete: 0,
					api_usage_today: {
						calls: 12,
						rate_limited: 0,
						not_eligible: 0,
					},
					api_pause: null,
				},
			},
		});
		updateSettings.mockResolvedValue({
			...baseSettings,
			api_log_enabled: false,
		});
		render(<QueuePanel />);
		expect(
			await screen.findByText('今日の API 呼び出し: 12')
		).toBeInTheDocument();

		fireEvent.click(screen.getByLabelText('API の利用記録を残す'));
		fireEvent.click(screen.getByRole('button', { name: '保存' }));

		expect(
			await screen.findByText(
				'API の利用記録はオフです（今日の呼び出し回数は数えていません）'
			)
		).toBeInTheDocument();
	});

	test.each(['', '0', '366', '1.5', 'abc'])(
		'残す日数が 1〜365 の整数でない（%p）ときは保存しない',
		async (value) => {
			render(<QueuePanel />);
			const input =
				await screen.findByLabelText(/API の利用記録を残す日数/);
			fireEvent.change(input, { target: { value } });

			fireEvent.click(screen.getByRole('button', { name: '保存' }));

			expect(
				await screen.findByText(
					'API の利用記録を残す日数は 1〜365 の整数で入力してください'
				)
			).toBeInTheDocument();
			expect(updateSettings).not.toHaveBeenCalled();
		}
	);

	test('links to the affilicard queue jobs page', async () => {
		render(<QueuePanel />);
		const link = await screen.findByRole('link', {
			name: /更新キュー（ジョブ一覧）を開く/,
		});
		expect(link).toHaveAttribute(
			'href',
			'edit.php?post_type=affilicard_product&page=affilicard-queue-jobs'
		);
	});

	test("shows the API pause and today's API usage for a paused account", async () => {
		fetchQueueStats.mockResolvedValue({
			...baseStats,
			summary: {
				...baseStats.summary,
				amazon: {
					code: 'amazon',
					label: 'Amazon',
					pending: 0,
					in_progress: 0,
					failed: 0,
					complete: 5,
					api_usage_today: {
						calls: 120,
						rate_limited: 2,
						not_eligible: 0,
					},
					api_pause: {
						until: '2026-11-26T03:00:00+00:00',
						reason: 'rate_limited',
						since: '2026-11-26T02:50:00+00:00',
					},
				},
			},
		});
		render(<QueuePanel />);
		await waitFor(() =>
			expect(screen.getByText('Amazon')).toBeInTheDocument()
		);
		expect(
			screen.getByText('今日の API 呼び出し: 120 / 上限 (429): 2')
		).toBeInTheDocument();
		expect(
			screen.getByText(
				/一時停止中（API の呼び出し回数の上限に達しました。/
			)
		).toBeInTheDocument();
		// 呼び出しも停止も無い account には出さない。
		expect(screen.queryAllByText(/今日の API 呼び出し/)).toHaveLength(1);
	});
});

describe('apiPauseText / apiUsageText', () => {
	test('returns empty text when the account is not paused or has no calls', () => {
		expect(apiPauseText(null)).toBe('');
		expect(
			apiUsageText({ calls: 0, rate_limited: 0, not_eligible: 0 }, null)
		).toBe('');
		expect(apiUsageText(undefined, null)).toBe('');
	});

	test('describes the 403 not-eligible pause', () => {
		expect(
			apiPauseText({
				until: '2026-11-26T09:00:00+00:00',
				reason: 'not_eligible',
			})
		).toMatch(
			/^一時停止中（API の利用条件（直近 30 日の適格販売）を満たしていません。.+ごろ再開）$/
		);
		expect(
			apiUsageText({ calls: 3, rate_limited: 0, not_eligible: 1 }, {})
		).toBe('今日の API 呼び出し: 3 / 利用条件 (403): 1');
	});
});

describe('parseApiLogRetentionDays', () => {
	test('1〜365 の整数だけを日数として受け付ける', () => {
		expect(parseApiLogRetentionDays('1')).toBe(1);
		expect(parseApiLogRetentionDays(' 365 ')).toBe(365);
		expect(parseApiLogRetentionDays(30)).toBe(30);
		expect(parseApiLogRetentionDays('0')).toBeNull();
		expect(parseApiLogRetentionDays('366')).toBeNull();
		expect(parseApiLogRetentionDays('-1')).toBeNull();
		expect(parseApiLogRetentionDays('')).toBeNull();
		expect(parseApiLogRetentionDays(undefined)).toBeNull();
	});
});
