import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	Notice,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import {
	fetchQueueStats,
	setPaused,
	clearQueue,
	deleteFailed,
	retryFailed,
	cancelPending,
} from '../api/queue';
import { fetchSettings, updateSettings } from '../api/settings';
import { ApiLogPanel } from './ApiLogPanel';

// affilicard 自身のサブメニュー（更新キュー・ジョブ一覧。QueueJobsPage が
// Action Scheduler の一覧を affilicard-{account} スコープ・日本語で埋め込む）。
// v2.4.0 Phase2 §11-3 で Tools > Scheduled Actions への直リンクから置き換えた。
const QUEUE_JOBS_URL =
	'edit.php?post_type=affilicard_product&page=affilicard-queue-jobs';

// cron 健全性の警告（掃引が想定間隔の何倍を超えたら警告するか）と、警告に添える
// 運用ドキュメントへのリンク（Task 12）。
const SWEEP_STALE_MULTIPLIER = 3;
const OPERATIONS_DOC_URL =
	'https://github.com/pitolick/affilicard/blob/main/docs/operations-refresh-queue.md';

/**
 * QueueController::stats() が返す ISO8601（UTC）の掃引完走時刻から、現在までの
 * 経過時間（時間単位・小数）を計算する。空文字列・不正な日時は null（未実行）。
 */
function hoursSinceSweep(lastCompletedAt, now = Date.now()) {
	if (!lastCompletedAt) {
		return null;
	}
	const then = Date.parse(lastCompletedAt);
	if (Number.isNaN(then)) {
		return null;
	}
	return Math.max(0, (now - then) / (1000 * 60 * 60));
}

/**
 * API の上限（429）・利用条件（403）で account を止めているときの表示文言。
 * until は ISO8601（UTC）。表示はブラウザのローカル時刻。
 *
 * @param {{until: string, reason: string}|null|undefined} pause
 * @return {string} 止めていなければ空文字。
 */
export function apiPauseText(pause) {
	if (!pause || !pause.until) {
		return '';
	}
	const until = new Date(pause.until);
	const time = Number.isNaN(until.getTime())
		? pause.until
		: until.toLocaleString('ja-JP', {
				month: 'numeric',
				day: 'numeric',
				hour: '2-digit',
				minute: '2-digit',
		  });
	const reason =
		pause.reason === 'not_eligible'
			? __(
					'API の利用条件（直近 30 日の適格販売）を満たしていません',
					'affilicard'
			  )
			: __('API の呼び出し回数の上限に達しました', 'affilicard');
	return `${__('一時停止中', 'affilicard')}（${reason}。${time} ${__(
		'ごろ再開',
		'affilicard'
	)}）`;
}

/**
 * 今日の API 呼び出しの表示文言。呼び出しも停止も無い account（API を使っていない等）は空文字。
 * API の利用記録がオフの間は数えていないので、回数の代わりにそう書く。
 *
 * @param {{calls: number, rate_limited: number, not_eligible: number}|undefined} usage
 * @param {object|null|undefined}                                                 pause
 * @param {boolean}                                                               [loggingEnabled] 利用記録を数えているか。
 * @return {string} 表示しないときは空文字。
 */
export function apiUsageText(usage, pause, loggingEnabled = true) {
	const calls = usage?.calls ?? 0;
	if (calls === 0 && !pause) {
		return '';
	}
	if (!loggingEnabled) {
		return __(
			'API の利用記録はオフです（今日の呼び出し回数は数えていません）',
			'affilicard'
		);
	}
	const parts = [`${__('今日の API 呼び出し', 'affilicard')}: ${calls}`];
	if ((usage?.rate_limited ?? 0) > 0) {
		parts.push(`${__('上限 (429)', 'affilicard')}: ${usage.rate_limited}`);
	}
	if ((usage?.not_eligible ?? 0) > 0) {
		parts.push(
			`${__('利用条件 (403)', 'affilicard')}: ${usage.not_eligible}`
		);
	}
	return parts.join(' / ');
}

/**
 * 「API の利用記録を残す日数」の入力を 1〜365 の整数にする。そうでなければ null。
 *
 * @param {string|number|undefined} value
 * @return {number|null} 日数。
 */
export function parseApiLogRetentionDays(value) {
	const text = String(value ?? '').trim();
	if (!/^\d+$/.test(text)) {
		return null;
	}
	const days = Number(text);
	return days >= 1 && days <= 365 ? days : null;
}

export function QueuePanel() {
	const [stats, setStats] = useState(null);
	const [settings, setSettings] = useState(null);
	const [saving, setSaving] = useState(false);
	const [busy, setBusy] = useState(false);
	const [notice, setNotice] = useState(null);
	const [statsError, setStatsError] = useState(false);
	// 設定を保存したら API の利用記録を読み直す（残す日数を短くすると古い記録が消えるため）。
	const [apiLogReloadKey, setApiLogReloadKey] = useState(0);
	// 操作ボタン（未処理をキャンセル／失敗分を再試行 等）はパネル下部にあるが、結果通知は
	// パネル上部に表示される。下部のボタンを押すとスクロールしないと通知が見えない、という
	// 目視レビュー指摘に対応するため、通知が更新されたら通知要素をビューへスクロールする。
	const noticeRef = useRef(null);

	// loadStats は失敗を握り潰さない。以前は catch で空 stats（summary:{},depth:0）へ
	// 差し替えていたため、統計の再取得に失敗しても「成功／空キュー」に見え、runAction が
	// 誤って成功通知を出していた（CodeRabbit 指摘）。ここでは statsError を立てて再 throw し、
	// 呼び出し側（runAction / 初回 useEffect）が失敗を検知できるようにする。
	// 初回に stats が未取得のまま throw すると画面が「読み込み中…」で固まるため、
	// 既存 stats が無い場合のみ空 stats を暫定描画するが、statsError の Notice で失敗を明示する。
	const loadStats = useCallback(
		() =>
			fetchQueueStats()
				.then((data) => {
					setStats(data);
					setStatsError(false);
				})
				.catch((error) => {
					setStats(
						(prev) =>
							prev ?? { summary: {}, depth: 0, paused: false }
					);
					setStatsError(true);
					throw error;
				}),
		[]
	);

	useEffect(() => {
		loadStats().catch(() => {
			// 初回ロード失敗は statsError の Notice で表示するため、ここでは
			// unhandled rejection を防ぐためだけに握る。
		});
		fetchSettings()
			.then(setSettings)
			.catch(() => setSettings({}));
	}, [loadStats]);

	// 通知が出たら、その要素をビューへスクロールして必ず視認できるようにする
	// （下部の操作ボタンを押したときに上部通知を見逃す問題への対応）。
	useEffect(() => {
		if (notice && noticeRef.current) {
			// jsdom（テスト環境）等では scrollIntoView 未実装なので optional call。
			noticeRef.current.scrollIntoView?.({
				behavior: 'smooth',
				block: 'center',
			});
		}
	}, [notice]);

	if (stats === null || settings === null) {
		return <p>{__('読み込み中…', 'affilicard')}</p>;
	}

	// v2.4.0: サマリは account コード（'rakuten'/'dmm' 等）単位で REST から返る。
	// 各 account の表示ラベルも REST payload（summary[code].label）に含まれるため、
	// JS 側で account コード→ラベルの対応表をハードコードする必要はない。
	const accountCodes = Object.keys(stats.summary ?? {});

	// cron 健全性の可視化（Task 12）: 最後に掃引が完走した時刻からの経過時間。
	// 想定間隔（refresh_interval_hours）の SWEEP_STALE_MULTIPLIER 倍を超えて経過して
	// いれば、サーバー cron が止まっている可能性が高いため警告を出す。
	const sweepHoursAgo = hoursSinceSweep(stats.last_sweep_completed_at);
	const refreshIntervalHours = Number(settings.refresh_interval_hours) || 0;
	const sweepIsStale =
		sweepHoursAgo !== null &&
		refreshIntervalHours > 0 &&
		sweepHoursAgo > refreshIntervalHours * SWEEP_STALE_MULTIPLIER;

	const runAction = async (action, successMessage) => {
		setBusy(true);
		setNotice(null);
		try {
			await action();
		} catch {
			setNotice({
				type: 'error',
				message: __('操作に失敗しました', 'affilicard'),
			});
			setBusy(false);
			return;
		}

		// 操作自体は成功したので、続けて統計を再取得する。ここが失敗した場合は
		// 「成功」と言い切らず（キュー状態が最新かどうか担保できない）、再取得失敗を通知する。
		try {
			await loadStats();
			setNotice({ type: 'success', message: successMessage });
		} catch {
			setNotice({
				type: 'error',
				message: __(
					'操作は実行しましたが、最新のキュー状態の取得に失敗しました。画面を再読み込みしてください。',
					'affilicard'
				),
			});
		} finally {
			setBusy(false);
		}
	};

	const onTogglePause = async (checked) => {
		setBusy(true);
		setNotice(null);
		try {
			const result = await setPaused(checked);
			setStats({ ...stats, paused: Boolean(result?.paused) });
		} catch {
			setNotice({
				type: 'error',
				message: __('一時停止の切り替えに失敗しました', 'affilicard'),
			});
		} finally {
			setBusy(false);
		}
	};

	const onClearAll = () =>
		runAction(
			async () => {
				// REST の DELETE /refresh-queue は pending action のみを取り消すため、
				// 「全削除」を成立させるには failed action も別途 deleteFailed() で削除する。
				await clearQueue();
				await deleteFailed();
			},
			// clearQueue()=pending の取消 + deleteFailed()=失敗の削除のみ。実行中（in-progress）の
			// ジョブは Action Scheduler の性質上クリーンに停止できないため残る。以前の
			// 「キューを全て削除しました」は実態と不一致（CodeRabbit 指摘）なので正確な文言にする。
			__(
				'未処理と失敗のジョブを削除しました（実行中のジョブは完了まで動きます）',
				'affilicard'
			)
		);

	const onDeleteFailed = () =>
		runAction(deleteFailed, __('失敗分を削除しました', 'affilicard'));

	const onRetryFailed = () =>
		runAction(retryFailed, __('失敗分を再試行しました', 'affilicard'));

	const onCancelPending = () =>
		runAction(
			cancelPending,
			__('未処理分をキャンセルしました', 'affilicard')
		);

	const updateSetting = (patch) => setSettings({ ...settings, ...patch });

	const updateThrottleOverride = (code, value) => {
		updateSetting({
			throttle_overrides: {
				...(settings.throttle_overrides ?? {}),
				[code]: parseInt(value, 10) || 0,
			},
		});
	};

	/**
	 * 「API の利用記録を残す日数」を短くして保存してよいか確かめる。比べるのは保存されている今の値
	 * （画面を開いた後に別の画面で変わっていても、それと比べる）。今の値が読めなければ、念のため確かめる。
	 *
	 * @param {number} retentionDays 保存しようとしている日数。
	 * @return {Promise<boolean>} 保存してよいか。
	 */
	const confirmRetentionChange = async (retentionDays) => {
		const current = await fetchSettings().catch(() => null);
		const savedDays = parseApiLogRetentionDays(
			current?.api_log_retention_days
		);
		if (savedDays !== null && retentionDays >= savedDays) {
			return true;
		}
		// eslint-disable-next-line no-alert
		return window.confirm(
			__(
				'API の利用記録を残す日数を短くすると、それより古い記録をすぐに消します。保存しますか？',
				'affilicard'
			)
		);
	};

	const onSaveSettings = async () => {
		setNotice(null);
		// queue_paused は /pause 専用エンドポイント（setPaused）が単独で所有する。
		// settings フォームの保存に含めると、mount 時に取得した古い
		// queue_paused がサーバー側の array_merge で勝ってしまい、
		// pause 状態を意図せず revert させてしまうため除外する。
		const { queue_paused, ...payload } = settings;

		// 残す日数は、画面に値があるとき（読み込めた・利用者が入力した）だけ送る。設定を読めなかった
		// 画面で既定値を送ると、保存済みの日数が縮んで記録を消してしまう。
		if (settings.api_log_retention_days !== undefined) {
			const retentionDays = parseApiLogRetentionDays(
				settings.api_log_retention_days
			);
			if (retentionDays === null) {
				// 空のまま保存すると記録を消しかねないので保存しない（サーバーも 400 で弾く）。
				setNotice({
					type: 'error',
					message: __(
						'API の利用記録を残す日数は 1〜365 の整数で入力してください',
						'affilicard'
					),
				});
				return;
			}
			setSaving(true);
			const ok = await confirmRetentionChange(retentionDays);
			if (!ok) {
				setSaving(false);
				return;
			}
			payload.api_log_retention_days = retentionDays;
		}

		setSaving(true);
		try {
			const next = await updateSettings(payload);
			setSettings(next);
			setApiLogReloadKey((key) => key + 1);
			setNotice({
				type: 'success',
				message: __('保存しました', 'affilicard'),
			});
			// 記録の ON/OFF を account 行の表示（今日の API 呼び出し）に反映する。統計の再取得は
			// しない（mount 時の古い queue_paused で一時停止の表示を戻さないため）。
			setStats((prev) => ({
				...prev,
				api_log_enabled: next?.api_log_enabled !== false,
			}));
		} catch {
			setNotice({
				type: 'error',
				message: __('保存に失敗しました', 'affilicard'),
			});
		} finally {
			setSaving(false);
		}
	};

	return (
		<div className="affilicard-queue-panel">
			<h2>{__('更新キュー管理', 'affilicard')}</h2>
			{statsError && (
				<Notice status="error" isDismissible={false}>
					{__(
						'キュー状態の取得に失敗しました。表示が最新でない可能性があります。',
						'affilicard'
					)}
				</Notice>
			)}
			{notice && (
				<div ref={noticeRef}>
					<Notice
						status={notice.type}
						onRemove={() => setNotice(null)}
					>
						{notice.message}
					</Notice>
				</div>
			)}

			<div className="affilicard-queue-panel__section">
				<ToggleControl
					label={__('キューを一時停止する', 'affilicard')}
					help={__(
						'オンにすると価格更新の処理（ワーカー）を止めます。新規ジョブはキューに積まれ続け、解除すると溜まった分から処理を再開します。API 障害・レート制限の一時回避に使います。',
						'affilicard'
					)}
					checked={Boolean(stats.paused)}
					disabled={busy}
					onChange={onTogglePause}
				/>
				<p>
					{__('キューの深さ', 'affilicard')}: {stats.depth ?? 0}
				</p>
				<p className="description">
					{__(
						'キューに溜まっている未処理（pending）ジョブの総数です。実処理はサーバの cron / Action Scheduler ランナーが順次進めます。',
						'affilicard'
					)}
				</p>
				<p>
					{__('最後の掃引', 'affilicard')}:{' '}
					{sweepHoursAgo === null
						? __('未実行', 'affilicard')
						: `${Math.floor(sweepHoursAgo)}時間前`}
				</p>
				{sweepIsStale && (
					<Notice status="warning" isDismissible={false}>
						{__(
							'掃引が想定間隔（更新間隔の3倍）を超えて実行されていません。サーバー cron が正しく動作しているか確認してください。',
							'affilicard'
						)}{' '}
						<a
							href={OPERATIONS_DOC_URL}
							target="_blank"
							rel="noreferrer"
						>
							{__('運用ドキュメントを見る', 'affilicard')}
						</a>
					</Notice>
				)}

				{accountCodes.length === 0 && (
					<p className="description">
						{__(
							'自動更新中のプラットフォームはありません。',
							'affilicard'
						)}
					</p>
				)}

				{accountCodes.map((code) => {
					const row = stats.summary[code] ?? {};
					const label = row.label ?? code;
					return (
						<div
							className="affilicard-queue-panel__provider-row"
							key={code}
						>
							<strong>{label}</strong>
							<span>
								{__('未処理', 'affilicard')}: {row.pending ?? 0}
							</span>
							<span>
								{__('処理中', 'affilicard')}:{' '}
								{row.in_progress ?? 0}
							</span>
							<span>
								{__('失敗', 'affilicard')}: {row.failed ?? 0}
							</span>
							<span>
								{__('完了', 'affilicard')}: {row.complete ?? 0}
							</span>
							{apiUsageText(
								row.api_usage_today,
								row.api_pause,
								stats.api_log_enabled !== false
							) && (
								<span className="affilicard-queue-panel__api-usage">
									{apiUsageText(
										row.api_usage_today,
										row.api_pause,
										stats.api_log_enabled !== false
									)}
								</span>
							)}
							{row.api_pause && (
								<Notice
									status="warning"
									isDismissible={false}
									className="affilicard-queue-panel__api-pause"
								>
									{apiPauseText(row.api_pause)}
								</Notice>
							)}
							<TextControl
								label={`${label} ${__(
									'throttle上書き (ms)',
									'affilicard'
								)}`}
								help={__(
									'このアカウントの API への最小リクエスト間隔（ミリ秒）。0 で既定値。429（レート制限）が出る場合に大きくすると失敗が減りますが、全体の更新は遅くなります。',
									'affilicard'
								)}
								type="number"
								value={String(
									(settings.throttle_overrides ?? {})[code] ??
										0
								)}
								onChange={(v) =>
									updateThrottleOverride(code, v)
								}
							/>
						</div>
					);
				})}
			</div>

			<div className="affilicard-queue-panel__section">
				<TextControl
					label={__('完了保持時間 (時間)', 'affilicard')}
					help={__(
						'完了したジョブ履歴を Action Scheduler に残す時間。超過分は自動削除されます（既定 24 時間）。',
						'affilicard'
					)}
					type="number"
					value={String(settings.retention_done_hours ?? 24)}
					onChange={(v) =>
						updateSetting({
							retention_done_hours: parseInt(v, 10) || 0,
						})
					}
				/>
				<TextControl
					label={__('失敗保持日数 (日)', 'affilicard')}
					help={__(
						'失敗したジョブ履歴を残す日数。超過分は自動削除されます（既定 7 日）。原因調査のため完了より長めに保持します。',
						'affilicard'
					)}
					type="number"
					value={String(settings.retention_failed_days ?? 7)}
					onChange={(v) =>
						updateSetting({
							retention_failed_days: parseInt(v, 10) || 0,
						})
					}
				/>
				<ToggleControl
					label={__('API の利用記録を残す', 'affilicard')}
					help={__(
						'日ごとの API 呼び出しの回数と、API の上限（429）・利用条件（403）で価格更新を止めた履歴を残します。オフにすると新しく記録しません（今ある記録は残ります）。',
						'affilicard'
					)}
					checked={settings.api_log_enabled ?? true}
					onChange={(checked) =>
						updateSetting({ api_log_enabled: checked })
					}
				/>
				<TextControl
					label={__('API の利用記録を残す日数 (日)', 'affilicard')}
					help={__(
						'今日を 1 日目に数えて、これより古い記録は表示せず、新しく記録するときに消します（1〜365 日・既定 7 日）。短くして保存すると、その場で古い記録を消します。',
						'affilicard'
					)}
					type="number"
					min={1}
					max={365}
					value={String(settings.api_log_retention_days ?? 7)}
					onChange={(v) =>
						// 入力途中（空など）もそのまま持ち、保存するときに確かめる。
						updateSetting({ api_log_retention_days: v })
					}
				/>
				<Button
					variant="primary"
					onClick={onSaveSettings}
					disabled={saving}
				>
					{saving
						? __('保存中…', 'affilicard')
						: __('保存', 'affilicard')}
				</Button>
			</div>

			<ApiLogPanel reloadKey={apiLogReloadKey} />

			<div className="affilicard-queue-panel__actions">
				<Button
					variant="secondary"
					disabled={busy}
					onClick={onCancelPending}
				>
					{__('未処理をキャンセル', 'affilicard')}
				</Button>
				<Button
					variant="secondary"
					disabled={busy}
					onClick={onRetryFailed}
				>
					{__('失敗分を再試行', 'affilicard')}
				</Button>
				<Button
					variant="secondary"
					isDestructive
					disabled={busy}
					onClick={onDeleteFailed}
				>
					{__('失敗分を削除', 'affilicard')}
				</Button>
				<Button
					variant="secondary"
					isDestructive
					disabled={busy}
					onClick={onClearAll}
				>
					{__('未処理と失敗を削除', 'affilicard')}
				</Button>
			</div>

			<p>
				<a href={QUEUE_JOBS_URL}>
					{__('更新キュー（ジョブ一覧）を開く', 'affilicard')}
				</a>
			</p>
		</div>
	);
}
