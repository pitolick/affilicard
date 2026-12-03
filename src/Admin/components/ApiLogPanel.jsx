import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { fetchApiStatus, deleteApiLog } from '../api/apiStatus';

/** 停止の履歴は新しいものからこの件数まで表示する（すべては REST で読める）。 */
const RECENT_PAUSES = 5;

/**
 * ISO8601（UTC）をブラウザのローカル時刻で短く表示する。読めなければそのまま返す。
 *
 * @param {string|null|undefined} iso
 * @return {string} 表示用の時刻。
 */
export function formatTime(iso) {
	if (!iso) {
		return '';
	}
	const date = new Date(iso);
	if (Number.isNaN(date.getTime())) {
		return iso;
	}
	return date.toLocaleString('ja-JP', {
		year: 'numeric',
		month: 'numeric',
		day: 'numeric',
		hour: '2-digit',
		minute: '2-digit',
	});
}

/**
 * 停止の理由の表示名。
 *
 * @param {string} reason
 * @return {string} 表示名。
 */
export function pauseReasonText(reason) {
	return reason === 'not_eligible'
		? __('利用条件 (403)', 'affilicard')
		: __('上限 (429)', 'affilicard');
}

/**
 * 停止の終わりの表示。
 *
 * @param {{status: string, ended: string|null}} pause
 * @return {string} 表示用の文言。
 */
export function pauseEndText(pause) {
	switch (pause.status) {
		case 'recovered':
			return formatTime(pause.ended);
		case 'ongoing':
			return __('停止中', 'affilicard');
		case 'superseded':
			return __('別の理由の停止に切り替わった', 'affilicard');
		default:
			return __('不明（記録していない間に終わった）', 'affilicard');
	}
}

/**
 * 記録のある account だけを返す（API の上限を持たない account は記録が付かない）。
 *
 * @param {Array<object>|undefined} accounts
 * @return {Array<object>} 記録のある account。
 */
function accountsWithLog(accounts) {
	return (accounts ?? []).filter(
		(account) =>
			(account.usage ?? []).length > 0 ||
			(account.pauses ?? []).length > 0 ||
			account.current_pause
	);
}

/**
 * 更新キューの画面に出す「API の利用記録」。日次集計と停止の履歴を表示し、記録を消せる。
 * 記録する・しない、残す日数は更新キューの画面の設定で変える（保存したら reloadKey を変えて読み直す）。
 *
 * @param {{reloadKey?: number}} props
 */
export function ApiLogPanel({ reloadKey = 0 }) {
	const [status, setStatus] = useState(null);
	const [loadError, setLoadError] = useState(false);
	const [busy, setBusy] = useState(false);
	const [notice, setNotice] = useState(null);

	const load = useCallback(
		() =>
			fetchApiStatus()
				.then((data) => {
					setStatus(data);
					setLoadError(false);
				})
				.catch((error) => {
					setLoadError(true);
					throw error;
				}),
		[]
	);

	useEffect(() => {
		load().catch(() => {
			// 読めなかったことは loadError の Notice で出す。
		});
	}, [load, reloadKey]);

	const onDelete = async () => {
		// eslint-disable-next-line no-alert
		const ok = window.confirm(
			__(
				'API の利用記録（日ごとの呼び出し回数と停止の履歴）をすべて消します。今の一時停止は解除しません。よろしいですか？',
				'affilicard'
			)
		);
		if (!ok) {
			return;
		}
		setBusy(true);
		setNotice(null);
		try {
			await deleteApiLog();
		} catch {
			setNotice({
				type: 'error',
				message: __('記録を消せませんでした', 'affilicard'),
			});
			setBusy(false);
			return;
		}
		try {
			await load();
			setNotice({
				type: 'success',
				message: __('API の利用記録を消しました', 'affilicard'),
			});
		} catch {
			setNotice({
				type: 'error',
				message: __(
					'記録は消しましたが、最新の状態を読めませんでした。画面を再読み込みしてください。',
					'affilicard'
				),
			});
		} finally {
			setBusy(false);
		}
	};

	const accounts = accountsWithLog(status?.accounts);

	return (
		<div className="affilicard-queue-panel__section affilicard-api-log">
			<h3>{__('API の利用記録', 'affilicard')}</h3>
			{loadError && (
				<Notice status="error" isDismissible={false}>
					{__('API の利用記録を読めませんでした。', 'affilicard')}
				</Notice>
			)}
			{notice && (
				<Notice status={notice.type} onRemove={() => setNotice(null)}>
					{notice.message}
				</Notice>
			)}
			{status && (
				<p className="description">
					{status.logging?.enabled
						? `${__(
								'日ごとの API 呼び出しの回数と、上限・利用条件で止めた履歴を残しています。残す日数',
								'affilicard'
						  )}: ${status.logging.retention_days}${__(
								'日',
								'affilicard'
						  )}`
						: __(
								'記録を残す設定がオフです。今ある記録は残しています（不要なら下の「記録を消す」で消せます）。',
								'affilicard'
						  )}
				</p>
			)}
			{status && accounts.length === 0 && (
				<p>{__('記録はまだありません。', 'affilicard')}</p>
			)}
			{accounts.map((account) => {
				const usage = [...(account.usage ?? [])].reverse();
				const pauses = [...(account.pauses ?? [])]
					.reverse()
					.slice(0, RECENT_PAUSES);
				return (
					<div
						className="affilicard-api-log__account"
						key={account.code}
					>
						<h4>{account.label ?? account.code}</h4>
						{usage.length > 0 && (
							<div className="affilicard-api-log__scroll">
								<table className="widefat striped affilicard-api-log__usage">
									<thead>
										<tr>
											<th>{__('日付', 'affilicard')}</th>
											<th>
												{__('呼び出し', 'affilicard')}
											</th>
											<th>
												{__('上限 (429)', 'affilicard')}
											</th>
											<th>
												{__(
													'利用条件 (403)',
													'affilicard'
												)}
											</th>
										</tr>
									</thead>
									<tbody>
										{usage.map((day) => (
											<tr key={day.date}>
												<td>{day.date}</td>
												<td>{day.calls}</td>
												<td>{day.rate_limited}</td>
												<td>{day.not_eligible}</td>
											</tr>
										))}
									</tbody>
								</table>
							</div>
						)}
						{pauses.length > 0 && (
							<table className="widefat striped affilicard-api-log__pauses">
								<thead>
									<tr>
										<th>{__('理由', 'affilicard')}</th>
										<th>{__('止めた', 'affilicard')}</th>
										<th>{__('解けた', 'affilicard')}</th>
										<th>
											{__('失敗した回数', 'affilicard')}
										</th>
									</tr>
								</thead>
								<tbody>
									{pauses.map((pause) => (
										<tr
											key={`${pause.started}-${pause.reason}`}
										>
											<td>
												{pauseReasonText(pause.reason)}
											</td>
											<td>{formatTime(pause.started)}</td>
											<td>{pauseEndText(pause)}</td>
											<td>{pause.failures}</td>
										</tr>
									))}
								</tbody>
							</table>
						)}
					</div>
				);
			})}
			<Button
				variant="secondary"
				isDestructive
				disabled={busy || status === null}
				onClick={onDelete}
			>
				{__('記録を消す', 'affilicard')}
			</Button>
		</div>
	);
}
