import { create, toHTMLString } from '@wordpress/rich-text';
import { applyProductLink, isSameRecord } from '../../../src/Format/applyLink';

// toHTMLString が書式の tagName / 属性名を引けるよう、使う書式を登録しておく
import { registerFormatType } from '@wordpress/rich-text';

beforeAll(() => {
	registerFormatType('core/link', {
		title: 'Link',
		tagName: 'a',
		className: null,
		attributes: { url: 'href' },
		edit: () => null,
	});
	registerFormatType('core/bold', {
		title: 'Bold',
		tagName: 'strong',
		className: null,
		edit: () => null,
	});
	registerFormatType('affilicard/link', {
		title: 'affilicard リンク',
		tagName: 'a',
		className: 'affilicard-link',
		attributes: { productId: 'data-affilicard-product-id', url: 'href' },
		edit: () => null,
	});
});

const attributes = { productId: '7', url: 'https://aff.example/7' };

describe('applyProductLink', () => {
	it('選んだ範囲に affilicard リンクを付ける', () => {
		const value = { ...create({ html: '作品名です' }), start: 0, end: 3 };
		const html = toHTMLString({
			value: applyProductLink(value, attributes),
		});
		expect(html).toMatch(/^<a [^>]*>作品名<\/a>です$/);
		expect(html).toContain('class="affilicard-link"');
		expect(html).toContain('data-affilicard-product-id="7"');
		expect(html).toContain('href="https://aff.example/7"');
	});

	it('範囲の普通のリンクは外してから付け、<a> を入れ子にしない（太字は残す）', () => {
		const value = {
			...create({
				html: '<a href="https://other.example/"><strong>作品名</strong></a>',
			}),
			start: 0,
			end: 3,
		};
		const html = toHTMLString({
			value: applyProductLink(value, attributes),
		});
		expect(html.match(/<a /g)).toHaveLength(1);
		expect(html).not.toContain('other.example');
		expect(html).toContain('class="affilicard-link"');
		expect(html).toMatch(/<strong>.*作品名.*<\/strong>/);
	});
});

describe('isSameRecord', () => {
	it('本文と選択が同じなら true、変わっていたら false', () => {
		const a = { text: 'abc', start: 0, end: 2 };
		expect(isSameRecord(a, a)).toBe(true);
		expect(isSameRecord(a, { text: 'abc', start: 0, end: 2 })).toBe(true);
		expect(isSameRecord(a, { text: 'abcd', start: 0, end: 2 })).toBe(false);
		expect(isSameRecord(a, { text: 'abc', start: 1, end: 2 })).toBe(false);
		expect(isSameRecord(a, null)).toBe(false);
	});
});
