/**
 * 書式「affilicard リンク」の Edit：商品を取り直している間に本文が変わったときの扱い（#228）。
 *
 * ref（今の値）の更新と取り直しの完了の順番を確かめる回帰テスト。
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

let resolveFetch;
jest.mock('../../../src/Admin/api/products', () => ({
	getProduct: jest.fn(
		() =>
			new Promise((resolve) => {
				resolveFetch = resolve;
			})
	),
	searchProducts: jest.fn(() => Promise.resolve([])),
}));

// 商品の選択は、テストから直接呼べるボタンにする
jest.mock('../../../src/Format/ProductPicker', () => ({
	ProductPicker: ({ onSelect }) => (
		<button type="button" onClick={() => onSelect({ id: 7, title: 'A' })}>
			pick
		</button>
	),
}));

jest.mock('@wordpress/block-editor', () => ({
	RichTextToolbarButton: ({ title, onClick }) => (
		<button type="button" onClick={onClick}>
			{title}
		</button>
	),
}));

jest.mock('@wordpress/components', () => ({
	Popover: ({ children }) => <div>{children}</div>,
}));

jest.mock('@wordpress/rich-text', () => ({
	...jest.requireActual('@wordpress/rich-text'),
	useAnchor: () => null,
	registerFormatType: jest.fn(),
}));

const richText = jest.requireActual('@wordpress/rich-text');
const { settings } = require('../../../src/Format/format');

beforeAll(() => {
	richText.registerFormatType('core/bold', {
		title: 'Bold',
		tagName: 'strong',
		className: null,
		edit: () => null,
	});
	richText.registerFormatType('affilicard/link', {
		...settings,
		edit: () => null,
	});
});

const Edit = settings.edit;
const product = {
	id: 7,
	listings: [{ offers: [{ affiliate_url: 'https://aff.example/7' }] }],
};

function valueOf(html, start, end) {
	return { ...richText.create({ html }), start, end };
}

async function openAndPick(onChange, value) {
	const contentRef = { current: null };
	const view = render(
		<Edit
			isActive={false}
			value={value}
			onChange={onChange}
			contentRef={contentRef}
		/>
	);
	fireEvent.click(screen.getByText('affilicard リンク'));
	fireEvent.click(screen.getByText('pick'));
	return { ...view, contentRef };
}

describe('format.js Edit', () => {
	it('取り直しが終わる前に本文が変わってコミットされたら、付けない', async () => {
		const onChange = jest.fn();
		const before = valueOf('作品名です', 0, 3);
		const { rerender, contentRef } = await openAndPick(onChange, before);

		// 取り直している間に文字を書き足し、そのまま取り直しが終わる
		rerender(
			<Edit
				isActive={false}
				value={valueOf('作品名です。追記', 0, 3)}
				onChange={onChange}
				contentRef={contentRef}
			/>
		);
		await act(async () => {
			resolveFetch(product);
		});

		expect(onChange).not.toHaveBeenCalled();
	});

	it('取り直しの間に足した太字は残したまま、今の値に付ける', async () => {
		const onChange = jest.fn();
		const { rerender, contentRef } = await openAndPick(
			onChange,
			valueOf('作品名です', 0, 3)
		);

		rerender(
			<Edit
				isActive={false}
				value={valueOf('<strong>作品名</strong>です', 0, 3)}
				onChange={onChange}
				contentRef={contentRef}
			/>
		);
		await act(async () => {
			resolveFetch(product);
		});

		expect(onChange).toHaveBeenCalledTimes(1);
		const html = richText.toHTMLString({ value: onChange.mock.calls[0][0] });
		expect(html).toContain('class="affilicard-link"');
		expect(html).toContain('href="https://aff.example/7"');
		expect(html).toMatch(/<strong>.*作品名.*<\/strong>/);
	});

	it('本文が変わらなければ、取り直したあとに付ける', async () => {
		const onChange = jest.fn();
		await openAndPick(onChange, valueOf('作品名です', 0, 3));
		await act(async () => {
			resolveFetch(product);
		});

		expect(onChange).toHaveBeenCalledTimes(1);
		const html = richText.toHTMLString({ value: onChange.mock.calls[0][0] });
		expect(html).toMatch(/^<a [^>]*>作品名<\/a>です$/);
	});
});
