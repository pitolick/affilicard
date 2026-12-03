import {
	fallbackUrl,
	linkAttributes,
} from '../../../src/Format/linkAttributes';

describe('fallbackUrl', () => {
	it('有効な購入リンクの先頭で、アフィリエイト URL か商品 URL を持つものを使う', () => {
		const product = {
			listings: [
				{
					enabled: false,
					offers: [{ affiliate_url: 'https://off.example/' }],
				},
				{ offers: [{ affiliate_url: '', regular_url: '' }] },
				{ offers: [{ regular_url: 'https://store.example/item' }] },
			],
		};
		expect(fallbackUrl(product)).toBe('https://store.example/item');
		expect(
			fallbackUrl({
				listings: [
					{
						offers: [
							{
								affiliate_url: 'https://aff.example/x',
								regular_url: 'https://r.example/',
							},
						],
					},
				],
			})
		).toBe('https://aff.example/x');
	});

	it('http(s) 以外や、購入リンクが無いときは空文字', () => {
		expect(
			fallbackUrl({
				listings: [
					{ offers: [{ affiliate_url: 'javascript:alert(1)' }] },
				],
			})
		).toBe('');
		expect(fallbackUrl({})).toBe('');
		expect(fallbackUrl(null)).toBe('');
	});
});

describe('linkAttributes', () => {
	it('商品 ID と予備の URL を入れ、予備の URL が無ければ href を書かない', () => {
		expect(
			linkAttributes({
				id: 12,
				listings: [
					{ offers: [{ affiliate_url: 'https://aff.example/x' }] },
				],
			})
		).toEqual({ productId: '12', url: 'https://aff.example/x' });
		expect(linkAttributes({ id: 12, listings: [] })).toEqual({
			productId: '12',
		});
	});
});
