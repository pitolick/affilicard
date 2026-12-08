/**
 * E2E spec: アフィリエイトの無いサービス（#198）
 *
 * 1. 設定画面（動画配信タブ）で「アフィリエイトなし」をオンにして保存すると、
 *    REST（/affilicard/v1/platforms）に affiliate: false で保存される
 * 2. カードの CTA の rel と計測用の data-affilicard-link が、実際のリンク先の種類で決まる
 *    - アフィリエイトなしのサービスの作品ページ → direct・sponsored なし
 *    - アフィリエイトなしのサービスでも入会ページのアフィリエイト URL → affiliate・sponsored あり
 *    - アフィリエイトのあるサービスの作品ページ（入れ忘れ） → fallback・sponsored なし
 * 3. 商品一覧の Fallback 列は、アフィリエイトなしのサービスの作品ページを警告しない
 *
 * `affilicard_platforms` は全 spec が共有するオプションのため、各テストの後で必ず元へ戻す。
 * URL・ID は架空。
 */

'use strict';

const { test, expect } = require( '@playwright/test' );

const SETTINGS_URL =
	'/wp-admin/edit.php?post_type=affilicard_product&page=affilicard-settings';
const LIST_URL = '/wp-admin/edit.php?post_type=affilicard_product';
const FALLBACK_TITLE = 'アフィリエイト URL 未設定、通常 URL にフォールバック中';

async function restClient( page ) {
	await page.goto( '/wp-admin/' );
	const nonce = (
		await (
			await page.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' )
		).text()
	).trim();
	return async ( method, route, data ) => {
		const res = await page.request.fetch(
			`/?rest_route=${ encodeURIComponent( route ) }`,
			{
				method,
				headers: { 'X-WP-Nonce': nonce },
				data,
			}
		);
		if ( ! res.ok() ) {
			throw new Error(
				`${ method } ${ route } failed: ${ res.status() } ${ await res.text() }`
			);
		}
		return res.json();
	};
}

/**
 * E2E 用の 2 つの VOD プラットフォーム（アフィリエイトなし・あり）を足した一覧を返す。
 *
 * @param {Array<Object>} platforms   現在の一覧
 * @param {boolean}       noAffiliate e2e-noaff を「アフィリエイトなし」にするか
 * @return {Array<Object>} 新しい一覧
 */
function withE2ePlatforms( platforms, noAffiliate ) {
	const base = {
		provider: 'manual',
		enabled: true,
		applicableTypes: [ 'vod' ],
		brandColor: '#444444',
		buttonTextColor: '#ffffff',
		linkTemplate: '',
		linkHosts: [],
	};
	const others = platforms.filter(
		( p ) => p.code !== 'e2e-noaff' && p.code !== 'e2e-aff'
	);
	return [
		...others,
		{
			...base,
			code: 'e2e-noaff',
			name: 'E2E 提携なし',
			displayOrder: 90,
			buttonLabel: '提携なしで見る',
			affiliate: ! noAffiliate,
		},
		{
			...base,
			code: 'e2e-aff',
			name: 'E2E 提携あり',
			displayOrder: 91,
			buttonLabel: '提携ありで見る',
			affiliate: true,
		},
	];
}

test.describe( 'アフィリエイトの無いサービス', () => {
	let api;
	let originalPlatforms;

	test.beforeEach( async ( { page } ) => {
		originalPlatforms = undefined;
		api = await restClient( page );
		originalPlatforms = await api( 'GET', '/affilicard/v1/platforms' );
	} );

	test.afterEach( async () => {
		// 元の一覧を読めなかったとき（テスト本体も走っていない）は戻さない。
		// platforms 無しで PUT すると、保存済みのプラットフォームが空になる。
		if ( ! originalPlatforms ) {
			return;
		}
		await api( 'PUT', '/affilicard/v1/platforms', {
			platforms: originalPlatforms,
		} );
	} );

	test( '設定画面で「アフィリエイトなし」をオンにすると affiliate: false で保存される', async ( {
		page,
	} ) => {
		await api( 'PUT', '/affilicard/v1/platforms', {
			platforms: withE2ePlatforms( originalPlatforms, false ),
		} );

		await page.goto( SETTINGS_URL );
		await page.getByRole( 'tab', { name: 'プラットフォーム' } ).click();
		await page.getByRole( 'tab', { name: '動画配信' } ).click();
		await page
			.getByRole( 'button', { name: /^E2E 提携なし \(e2e-noaff\)/ } )
			.click();

		const toggle = page.getByLabel(
			'アフィリエイトなし（提携していないサービス）'
		);
		await expect( toggle ).not.toBeChecked();
		await toggle.check();
		await page.getByRole( 'button', { name: '保存' } ).click();
		await expect(
			page
				.locator( '.components-notice__content' )
				.getByText( '保存しました' )
		).toBeVisible();

		const saved = await api( 'GET', '/affilicard/v1/platforms' );
		expect( saved.find( ( p ) => p.code === 'e2e-noaff' ).affiliate ).toBe(
			false
		);
		expect( saved.find( ( p ) => p.code === 'e2e-aff' ).affiliate ).toBe(
			true
		);
	} );

	test( 'CTA の rel と data-affilicard-link がリンク先の種類で決まり、提携なしのサービスは警告しない', async ( {
		page,
	} ) => {
		await api( 'PUT', '/affilicard/v1/platforms', {
			platforms: withE2ePlatforms( originalPlatforms, true ),
		} );

		const createProduct = ( title, platform, offer ) =>
			api( 'POST', '/wp/v2/affilicard_product', {
				title,
				status: 'publish',
				meta: {
					affilicard_product_type: 'vod',
					affilicard_listings: [
						{
							platform,
							enabled: true,
							offers: [ { affiliate_url: '', ...offer } ],
						},
					],
				},
			} );

		const direct = await createProduct(
			'E2E 提携なし（作品ページ）',
			'e2e-noaff',
			{
				external_id: 'no-affiliate-e2e-1',
				regular_url: 'https://noaff.example.test/title/1',
			}
		);
		const signup = await createProduct(
			'E2E 提携なし（入会ページのアフィリエイト）',
			'e2e-noaff',
			{
				external_id: 'no-affiliate-e2e-2',
				regular_url: 'https://noaff.example.test/title/2',
				affiliate_url: 'https://asp.example.test/click?pid=E2E',
			}
		);
		const fallback = await createProduct(
			'E2E 提携あり（入れ忘れ）',
			'e2e-aff',
			{
				external_id: 'no-affiliate-e2e-3',
				regular_url: 'https://aff.example.test/title/3',
			}
		);
		const post = await api( 'POST', '/wp/v2/posts', {
			title: 'E2E アフィリエイトの無いサービスの記事',
			status: 'publish',
			content: [ direct, signup, fallback ]
				.map(
					( p ) =>
						`<!-- wp:affilicard/product-card {"productId":${ p.id }} /-->`
				)
				.join( '' ),
		} );

		await page.goto( `/?p=${ post.id }` );
		const ctas = page.locator( '.affilicard-card a.affilicard-card__cta' );
		await expect( ctas ).toHaveCount( 3 );

		await expect( ctas.nth( 0 ) ).toHaveAttribute(
			'href',
			'https://noaff.example.test/title/1'
		);
		await expect( ctas.nth( 0 ) ).toHaveAttribute(
			'data-affilicard-link',
			'direct'
		);
		await expect( ctas.nth( 0 ) ).toHaveAttribute(
			'rel',
			'nofollow noopener'
		);

		await expect( ctas.nth( 1 ) ).toHaveAttribute(
			'href',
			'https://asp.example.test/click?pid=E2E'
		);
		await expect( ctas.nth( 1 ) ).toHaveAttribute(
			'data-affilicard-link',
			'affiliate'
		);
		await expect( ctas.nth( 1 ) ).toHaveAttribute(
			'rel',
			'nofollow sponsored noopener'
		);

		await expect( ctas.nth( 2 ) ).toHaveAttribute(
			'data-affilicard-link',
			'fallback'
		);
		await expect( ctas.nth( 2 ) ).toHaveAttribute(
			'rel',
			'nofollow noopener'
		);

		// 商品一覧の Fallback 列: 提携なしの作品ページは警告せず、提携ありの入れ忘れは警告する。
		await page.goto( LIST_URL );
		const column = ( id ) =>
			page.locator( `#post-${ id } td.column-affilicard_fallback` );
		await expect(
			column( direct.id ).locator( `[title^="${ FALLBACK_TITLE }"]` )
		).toHaveCount( 0 );
		await expect(
			column( fallback.id ).locator( `[title^="${ FALLBACK_TITLE }"]` )
		).toHaveCount( 1 );
	} );
} );
