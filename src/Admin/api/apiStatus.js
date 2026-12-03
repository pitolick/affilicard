import apiFetch from '@wordpress/api-fetch';

const BASE = '/affilicard/v1/api-status';

/**
 * account ごとの API の利用記録（日次集計）・停止の履歴・今の停止。
 */
export function fetchApiStatus() {
	return apiFetch({ path: BASE });
}

/**
 * API の利用記録（日次集計・停止の履歴）をすべて消す。今の停止は消さない。
 */
export function deleteApiLog() {
	return apiFetch({ path: BASE, method: 'DELETE' });
}
