/**
 * Tests for src/Admin/api/apiStatus.js
 */

jest.mock('@wordpress/api-fetch');

import apiFetch from '@wordpress/api-fetch';
import { fetchApiStatus, deleteApiLog } from '../../../src/Admin/api/apiStatus';

beforeEach(() => {
	apiFetch.mockClear();
	apiFetch.mockResolvedValue({});
});

describe('api/apiStatus', () => {
	test('fetchApiStatus は GET /affilicard/v1/api-status を呼ぶ', async () => {
		await fetchApiStatus();
		expect(apiFetch).toHaveBeenCalledWith({
			path: '/affilicard/v1/api-status',
		});
	});

	test('deleteApiLog は DELETE /affilicard/v1/api-status を呼ぶ', async () => {
		await deleteApiLog();
		expect(apiFetch).toHaveBeenCalledWith({
			path: '/affilicard/v1/api-status',
			method: 'DELETE',
		});
	});
});
