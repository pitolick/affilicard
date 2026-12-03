jest.mock('../../../src/Admin/api/platforms');

import { render, screen, waitFor, fireEvent } from '@testing-library/react';
import { TextLinkSettings } from '../../../src/Admin/components/TextLinkSettings';
import { fetchPlatforms } from '../../../src/Admin/api/platforms';

beforeEach(() => {
	fetchPlatforms.mockReset();
	fetchPlatforms.mockResolvedValue([
		{ code: 'amazon', name: 'Amazon', enabled: true },
		{ code: 'unext', name: 'U-NEXT', enabled: true },
		{ code: 'off', name: '無効', enabled: false },
	]);
});

describe('TextLinkSettings', () => {
	test('初期値は指定なしで、切り替えのトグルは使えない', async () => {
		render(<TextLinkSettings settings={{}} update={jest.fn()} />);
		const select = screen.getByLabelText(/テキストリンクで優先するストア/);
		await waitFor(() => expect(screen.getByText('U-NEXT')).toBeInTheDocument());
		expect(select.value).toBe('');
		expect(screen.queryByText('無効')).not.toBeInTheDocument();
		expect(screen.getByLabelText(/次のストアにする/)).toBeDisabled();
	});

	test('ストアを選ぶと text_link_prefer を更新し、切り替えのトグルが使える', async () => {
		const update = jest.fn();
		const { rerender } = render(<TextLinkSettings settings={{}} update={update} />);
		await waitFor(() => expect(screen.getByText('U-NEXT')).toBeInTheDocument());
		fireEvent.change(screen.getByLabelText(/テキストリンクで優先するストア/), {
			target: { value: 'unext' },
		});
		expect(update).toHaveBeenCalledWith({ text_link_prefer: 'unext' });

		rerender(
			<TextLinkSettings settings={{ text_link_prefer: 'unext', text_link_fallback: true }} update={update} />
		);
		const toggle = screen.getByLabelText(/次のストアにする/);
		expect(toggle).not.toBeDisabled();
		expect(toggle).toBeChecked();
		fireEvent.click(toggle);
		expect(update).toHaveBeenCalledWith({ text_link_fallback: false });
	});
});
