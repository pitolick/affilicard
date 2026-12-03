/**
 * Tests for src/Admin/components/ApiLogPanel.jsx
 */

jest.mock('../../../src/Admin/api/apiStatus');

import { render, screen, waitFor, fireEvent } from '@testing-library/react';
import {
	ApiLogPanel,
	formatTime,
	pauseEndText,
	pauseReasonText,
} from '../../../src/Admin/components/ApiLogPanel';
import { fetchApiStatus, deleteApiLog } from '../../../src/Admin/api/apiStatus';

const pause = (overrides = {}) => ({
	reason: 'rate_limited',
	status: 'recovered',
	started: '2026-12-01T00:00:00+00:00',
	last_failed_at: '2026-12-01T00:05:00+00:00',
	failures: 3,
	ended: '2026-12-01T01:00:00+00:00',
	...overrides,
});

const status = {
	logging: { enabled: true, retention_days: 7 },
	timezone: 'Asia/Tokyo',
	generated_at: '2026-12-03T00:00:00+00:00',
	accounts: [
		{
			code: 'amazon',
			label: 'Amazon',
			usage: [
				{
					date: '2026-12-01',
					calls: 120,
					rate_limited: 4,
					not_eligible: 0,
				},
				{
					date: '2026-12-02',
					calls: 80,
					rate_limited: 0,
					not_eligible: 2,
				},
			],
			pauses: [
				pause(),
				pause({
					reason: 'not_eligible',
					status: 'ongoing',
					started: '2026-12-02T03:00:00+00:00',
					failures: 2,
					ended: null,
				}),
			],
			// ongoing の停止と同じ停止（サーバーは今の停止と同じ停止にだけ ongoing を付ける）。
			current_pause: {
				reason: 'not_eligible',
				since: '2026-12-02T03:00:00+00:00',
				until: '2026-12-02T09:00:00+00:00',
				updated: '2026-12-02T03:00:00+00:00',
				active: true,
			},
		},
		{
			code: 'rakuten',
			label: '楽天',
			usage: [],
			pauses: [],
			current_pause: null,
		},
	],
};

beforeEach(() => {
	fetchApiStatus.mockReset();
	deleteApiLog.mockReset();
	fetchApiStatus.mockResolvedValue(status);
	deleteApiLog.mockResolvedValue({ ok: true });
});

afterEach(() => {
	jest.restoreAllMocks();
});

describe('ApiLogPanel', () => {
	test('記録のある account だけを、新しい日から表示する', async () => {
		render(<ApiLogPanel />);

		expect(await screen.findByText('Amazon')).toBeInTheDocument();
		expect(screen.queryByText('楽天')).not.toBeInTheDocument();
		expect(screen.getByText(/残す日数: 7日/)).toBeInTheDocument();

		const dates = screen
			.getAllByText(/^2026-12-0\d$/)
			.map((cell) => cell.textContent);
		expect(dates).toEqual(['2026-12-02', '2026-12-01']);
		expect(screen.getByText('120')).toBeInTheDocument();
	});

	test('停止の履歴を新しいものから表示する', async () => {
		render(<ApiLogPanel />);

		await screen.findByText('Amazon');
		const rows = screen
			.getAllByRole('row')
			.map((row) => row.textContent)
			.filter((text) => text.includes('(429)') || text.includes('(403)'))
			.filter((text) => !text.includes('日付'));
		expect(rows[0]).toContain('利用条件 (403)');
		expect(rows[0]).toContain('停止中');
		expect(rows[1]).toContain('上限 (429)');
	});

	test('記録がオフなら、今ある記録は残していることを伝える', async () => {
		fetchApiStatus.mockResolvedValue({
			...status,
			logging: { enabled: false, retention_days: 7 },
		});
		render(<ApiLogPanel />);

		expect(
			await screen.findByText(/記録を残す設定がオフです/)
		).toBeInTheDocument();
	});

	test('記録が無ければその旨を表示する', async () => {
		fetchApiStatus.mockResolvedValue({ ...status, accounts: [] });
		render(<ApiLogPanel />);

		expect(
			await screen.findByText('記録はまだありません。')
		).toBeInTheDocument();
	});

	test('読めなかったらエラーを表示する', async () => {
		fetchApiStatus.mockRejectedValue(new Error('403'));
		render(<ApiLogPanel />);

		expect(
			await screen.findByText('API の利用記録を読めませんでした。')
		).toBeInTheDocument();
	});

	test('記録を消すときは確かめてから消し、読み直す', async () => {
		const confirm = jest.spyOn(window, 'confirm').mockReturnValue(true);
		render(<ApiLogPanel />);
		await screen.findByText('Amazon');
		fetchApiStatus.mockResolvedValue({ ...status, accounts: [] });

		fireEvent.click(screen.getByRole('button', { name: '記録を消す' }));

		expect(confirm).toHaveBeenCalledTimes(1);
		await waitFor(() => expect(deleteApiLog).toHaveBeenCalledTimes(1));
		expect(
			await screen.findByText('API の利用記録を消しました')
		).toBeInTheDocument();
		expect(screen.getByText('記録はまだありません。')).toBeInTheDocument();
	});

	test('確かめてやめたら消さない', async () => {
		jest.spyOn(window, 'confirm').mockReturnValue(false);
		render(<ApiLogPanel />);
		await screen.findByText('Amazon');

		fireEvent.click(screen.getByRole('button', { name: '記録を消す' }));

		expect(deleteApiLog).not.toHaveBeenCalled();
	});

	test('消せなかったらエラーを表示する', async () => {
		jest.spyOn(window, 'confirm').mockReturnValue(true);
		deleteApiLog.mockRejectedValue(new Error('500'));
		render(<ApiLogPanel />);
		await screen.findByText('Amazon');

		fireEvent.click(screen.getByRole('button', { name: '記録を消す' }));

		expect(
			await screen.findByText('記録を消せませんでした')
		).toBeInTheDocument();
	});

	test('今の停止だけが残っている account は記録なしとして扱う', async () => {
		fetchApiStatus.mockResolvedValue({
			...status,
			accounts: [
				{
					...status.accounts[0],
					usage: [],
					pauses: [],
				},
			],
		});
		render(<ApiLogPanel />);

		expect(
			await screen.findByText('記録はまだありません。')
		).toBeInTheDocument();
		expect(screen.queryByText('Amazon')).not.toBeInTheDocument();
	});

	test('記録を消した後も今の停止が残る応答なら、記録なしと表示する', async () => {
		jest.spyOn(window, 'confirm').mockReturnValue(true);
		render(<ApiLogPanel />);
		await screen.findByText('Amazon');
		fetchApiStatus.mockResolvedValue({
			...status,
			accounts: status.accounts.map((account) => ({
				...account,
				usage: [],
				pauses: [],
			})),
		});

		fireEvent.click(screen.getByRole('button', { name: '記録を消す' }));

		expect(
			await screen.findByText('記録はまだありません。')
		).toBeInTheDocument();
	});

	test('読めなかったときも記録を消せる', async () => {
		jest.spyOn(window, 'confirm').mockReturnValue(true);
		fetchApiStatus.mockRejectedValueOnce(new Error('500'));
		render(<ApiLogPanel />);
		await screen.findByText('API の利用記録を読めませんでした。');

		fireEvent.click(screen.getByRole('button', { name: '記録を消す' }));

		await waitFor(() => expect(deleteApiLog).toHaveBeenCalledTimes(1));
		expect(
			await screen.findByText('API の利用記録を消しました')
		).toBeInTheDocument();
		expect(
			screen.queryByText('API の利用記録を読めませんでした。')
		).not.toBeInTheDocument();
	});

	test('消した後の読み直しに失敗したら、通知は 1 つだけ出す', async () => {
		jest.spyOn(window, 'confirm').mockReturnValue(true);
		render(<ApiLogPanel />);
		await screen.findByText('Amazon');
		fetchApiStatus.mockRejectedValue(new Error('500'));

		fireEvent.click(screen.getByRole('button', { name: '記録を消す' }));

		expect(
			await screen.findByText(/記録は消しましたが/)
		).toBeInTheDocument();
		expect(
			screen.queryByText('API の利用記録を読めませんでした。')
		).not.toBeInTheDocument();
	});

	test('続けて読み直したとき、遅れて届いた古い応答で上書きしない', async () => {
		let resolveFirst;
		fetchApiStatus.mockReset();
		fetchApiStatus
			.mockReturnValueOnce(
				new Promise((resolve) => {
					resolveFirst = resolve;
				})
			)
			.mockResolvedValueOnce({ ...status, accounts: [] });
		const { rerender } = render(<ApiLogPanel reloadKey={0} />);
		rerender(<ApiLogPanel reloadKey={1} />);
		expect(
			await screen.findByText('記録はまだありません。')
		).toBeInTheDocument();

		resolveFirst(status);
		await new Promise((resolve) => setTimeout(resolve, 0));

		expect(screen.queryByText('Amazon')).not.toBeInTheDocument();
	});

	test('reloadKey が変わったら読み直す', async () => {
		const { rerender } = render(<ApiLogPanel reloadKey={0} />);
		await waitFor(() => expect(fetchApiStatus).toHaveBeenCalledTimes(1));

		rerender(<ApiLogPanel reloadKey={1} />);

		await waitFor(() => expect(fetchApiStatus).toHaveBeenCalledTimes(2));
	});
});

describe('pauseReasonText / pauseEndText', () => {
	test('理由と終わり方を表示用の文言にする', () => {
		expect(pauseReasonText('rate_limited')).toBe('上限 (429)');
		expect(pauseReasonText('not_eligible')).toBe('利用条件 (403)');
		expect(pauseEndText(pause({ status: 'ongoing' }))).toBe('停止中');
		expect(pauseEndText(pause({ status: 'superseded' }))).toBe(
			'不明（終わりを記録しないまま次の停止が始まった）'
		);
		expect(pauseEndText(pause({ status: 'unknown' }))).toBe(
			'不明（終わりを記録していない）'
		);
		expect(pauseEndText(pause())).not.toBe('');
	});
});

describe('formatTime', () => {
	test('サイトのタイムゾーンで表示する', () => {
		const iso = '2026-12-01T15:30:00+00:00';
		expect(formatTime(iso, 'Asia/Tokyo')).not.toBe(
			formatTime(iso, 'America/New_York')
		);
		expect(formatTime(iso, 'Asia/Tokyo')).toMatch(/0?0:30|12:30\s?AM/);
	});

	test('ブラウザが知らないタイムゾーン名や空なら、ブラウザの時刻で出す', () => {
		const iso = '2026-12-01T15:30:00+00:00';
		expect(formatTime(iso, 'UTC+9')).toBe(formatTime(iso));
		expect(formatTime(iso, '')).toBe(formatTime(iso));
	});

	test('読めない値はそのまま返す', () => {
		expect(formatTime('not-a-date', 'Asia/Tokyo')).toBe('not-a-date');
		expect(formatTime(null)).toBe('');
	});
});
