/**
 * Tests for src/Admin/components/PlatformEditor.jsx
 */

jest.mock( '../../../src/Admin/api/refresh', () => ( {
	triggerRefresh: jest.fn(),
} ) );

// 実物の providers.js は window.affilicardProviders をモジュール読込時に
// 一度だけスナップショットする（WP が localize したデータを起動時に固定で
// 読む想定のため）。テストごとに window.affilicardProviders を差し替えたい
// ので、ここでは呼び出し時に都度参照する軽量モックに置き換える。
// PlatformEditor は useState (@wordpress/element) を使うため、
// jest.resetModules() + フレッシュ require で本物を都度読み直す手法は
// react インスタンスの二重化（Invalid hook call）を招き使えない。
jest.mock( '../../../src/Admin/providers', () => ( {
	providerLabel: ( code ) =>
		( globalThis.affilicardProviders || [] ).find(
			( p ) => p.code === code
		)?.label ?? code,
} ) );

import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import {
	PlatformEditor,
	parseLinkHosts,
} from '../../../src/Admin/components/PlatformEditor';
import { triggerRefresh } from '../../../src/Admin/api/refresh';

const basePlatform = {
	code: 'dmm',
	name: 'DMM',
	provider: 'manual',
	enabled: true,
	displayOrder: 1,
	applicableTypes: [ 'ebook' ],
	buttonLabel: '購入',
	brandColor: '#444444',
	buttonTextColor: '#ffffff',
};

describe( 'PlatformEditor', () => {
	afterEach( () => {
		delete window.affilicardProviders;
	} );

	test( 'eligibleProvider ありのとき自動取得トグルが provider ラベル付きで表示される', () => {
		window.affilicardProviders = [
			{
				code: 'manual',
				label: '手動入力',
				isAutomatic: false,
				accountCode: null,
			},
			{
				code: 'rakuten-kobo',
				label: '楽天Kobo API',
				isAutomatic: true,
				accountCode: 'rakuten',
			},
		];
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'manual',
					eligibleProvider: 'rakuten-kobo',
				} }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.getByLabelText( '自動取得（楽天Kobo API）' )
		).toBeInTheDocument();
	} );

	test( 'eligibleProvider ありで provider=manual のときトグルは OFF', () => {
		window.affilicardProviders = [
			{
				code: 'manual',
				label: '手動入力',
				isAutomatic: false,
				accountCode: null,
			},
			{
				code: 'rakuten-kobo',
				label: '楽天Kobo API',
				isAutomatic: true,
				accountCode: 'rakuten',
			},
		];
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'manual',
					eligibleProvider: 'rakuten-kobo',
				} }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.getByLabelText( '自動取得（楽天Kobo API）' )
		).not.toBeChecked();
	} );

	test( 'eligibleProvider ありで provider=eligibleProvider のときトグルは ON', () => {
		window.affilicardProviders = [
			{
				code: 'manual',
				label: '手動入力',
				isAutomatic: false,
				accountCode: null,
			},
			{
				code: 'rakuten-kobo',
				label: '楽天Kobo API',
				isAutomatic: true,
				accountCode: 'rakuten',
			},
		];
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'rakuten-kobo',
					eligibleProvider: 'rakuten-kobo',
				} }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.getByLabelText( '自動取得（楽天Kobo API）' )
		).toBeChecked();
	} );

	test( '自動取得トグルを ON にすると provider に eligibleProvider を設定する', () => {
		window.affilicardProviders = [
			{
				code: 'manual',
				label: '手動入力',
				isAutomatic: false,
				accountCode: null,
			},
			{
				code: 'rakuten-kobo',
				label: '楽天Kobo API',
				isAutomatic: true,
				accountCode: 'rakuten',
			},
		];
		const onChange = jest.fn();
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'manual',
					eligibleProvider: 'rakuten-kobo',
				} }
				onChange={ onChange }
			/>
		);
		fireEvent.click(
			screen.getByLabelText( '自動取得（楽天Kobo API）' )
		);
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { provider: 'rakuten-kobo' } )
		);
	} );

	test( '自動取得トグルを OFF にすると provider を manual に戻す', () => {
		window.affilicardProviders = [
			{
				code: 'manual',
				label: '手動入力',
				isAutomatic: false,
				accountCode: null,
			},
			{
				code: 'rakuten-kobo',
				label: '楽天Kobo API',
				isAutomatic: true,
				accountCode: 'rakuten',
			},
		];
		const onChange = jest.fn();
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'rakuten-kobo',
					eligibleProvider: 'rakuten-kobo',
				} }
				onChange={ onChange }
			/>
		);
		fireEvent.click(
			screen.getByLabelText( '自動取得（楽天Kobo API）' )
		);
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { provider: 'manual' } )
		);
	} );

	test( 'provider=manual かつ eligibleProvider ありのとき手動→自動への切替を促すヒントが表示される', () => {
		window.affilicardProviders = [
			{
				code: 'manual',
				label: '手動入力',
				isAutomatic: false,
				accountCode: null,
			},
			{
				code: 'rakuten-kobo',
				label: '楽天Kobo API',
				isAutomatic: true,
				accountCode: 'rakuten',
			},
		];
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'manual',
					eligibleProvider: 'rakuten-kobo',
				} }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /自動取得（楽天Kobo API）に対応していますが/ )
		).toBeInTheDocument();
	} );

	test( 'provider が自動のときはヒントを表示しない', () => {
		window.affilicardProviders = [
			{
				code: 'manual',
				label: '手動入力',
				isAutomatic: false,
				accountCode: null,
			},
			{
				code: 'rakuten-kobo',
				label: '楽天Kobo API',
				isAutomatic: true,
				accountCode: 'rakuten',
			},
		];
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'rakuten-kobo',
					eligibleProvider: 'rakuten-kobo',
				} }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.queryByText( /に対応していますが、現在は『手動入力』です/ )
		).not.toBeInTheDocument();
	} );

	test( 'eligibleProvider が無い（自動非対応）ときは手動でもヒントを表示しない', () => {
		render(
			<PlatformEditor
				platform={ {
					...basePlatform,
					provider: 'manual',
					eligibleProvider: '',
				} }
				onChange={ jest.fn() }
			/>
		);
		expect(
			screen.queryByText( /に対応していますが、現在は『手動入力』です/ )
		).not.toBeInTheDocument();
		// 切替ヒントは出ないが、自動非対応の手動入力である旨の注記は残る
		// （注記まで消えていないことを担保する）。
		expect(
			screen.getByText(
				'このプラットフォームは手動入力です（対応APIがありません）。'
			)
		).toBeInTheDocument();
	} );

	test( 'eligibleProvider が空のときトグルは出ず手動入力の注記のみ表示する', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor
				platform={ { ...basePlatform, eligibleProvider: '' } }
				onChange={ onChange }
			/>
		);
		expect(
			screen.queryByText( /自動取得（/ )
		).not.toBeInTheDocument();
		expect(
			screen.getByText(
				'このプラットフォームは手動入力です（対応APIがありません）。'
			)
		).toBeInTheDocument();
	} );

	test( 'renders all editor controls with platform values', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor platform={ basePlatform } onChange={ onChange } />
		);
		expect( screen.getByLabelText( '有効' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( '表示名' ) ).toBeInTheDocument();
		expect(
			screen.getByLabelText( 'ボタンラベル' )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'ブランド色' ) ).toBeInTheDocument();
		expect(
			screen.getByLabelText( 'ボタン文字色' )
		).toBeInTheDocument();
		// 表示順は PlatformsPanel の ↑ / ↓ に一本化したため、ここには無い
		expect( screen.queryByLabelText( '表示順' ) ).not.toBeInTheDocument();
		// 画像優先度は撤去し、書影も表示順（↑ / ↓）に従うようにした
		expect(
			screen.queryByLabelText( '画像優先度（小さいほど優先）' )
		).not.toBeInTheDocument();
	} );

	test( 'onChange propagates patch to parent', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor platform={ basePlatform } onChange={ onChange } />
		);
		fireEvent.change( screen.getByLabelText( '表示名' ), {
			target: { value: 'DMM Books' },
		} );
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { name: 'DMM Books' } )
		);
	} );

	describe( 'アフィリエイトリンクの組み立て', () => {
		test( 'リンクテンプレートと対象ドメインを現在値で表示する', () => {
			render(
				<PlatformEditor
					platform={ {
						...basePlatform,
						linkTemplate: 'https://h.example.test/?url={url_enc}',
						linkHosts: [ 'hulu.jp', 'video.unext.jp' ],
					} }
					onChange={ jest.fn() }
				/>
			);
			expect( screen.getByLabelText( 'リンクテンプレート' ) ).toHaveValue(
				'https://h.example.test/?url={url_enc}'
			);
			expect( screen.getByLabelText( '対象ドメイン' ) ).toHaveValue(
				'hulu.jp, video.unext.jp'
			);
		} );

		test( '項目が無い既存の設定でも空欄で表示する', () => {
			render(
				<PlatformEditor platform={ basePlatform } onChange={ jest.fn() } />
			);
			expect( screen.getByLabelText( 'リンクテンプレート' ) ).toHaveValue(
				''
			);
			expect( screen.getByLabelText( '対象ドメイン' ) ).toHaveValue( '' );
		} );

		test( 'リンクテンプレートの入力を親へ渡す', () => {
			const onChange = jest.fn();
			render(
				<PlatformEditor platform={ basePlatform } onChange={ onChange } />
			);
			fireEvent.change( screen.getByLabelText( 'リンクテンプレート' ), {
				target: { value: '{url}{sep}tag=example-22' },
			} );
			expect( onChange ).toHaveBeenCalledWith(
				expect.objectContaining( {
					linkTemplate: '{url}{sep}tag=example-22',
				} )
			);
		} );

		test( '対象ドメインはカンマ区切りを配列にして親へ渡し、入力中の文字列は保つ', () => {
			const onChange = jest.fn();
			render(
				<PlatformEditor platform={ basePlatform } onChange={ onChange } />
			);
			const input = screen.getByLabelText( '対象ドメイン' );
			fireEvent.change( input, { target: { value: 'hulu.jp, ' } } );
			expect( onChange ).toHaveBeenLastCalledWith(
				expect.objectContaining( { linkHosts: [ 'hulu.jp' ] } )
			);
			// 末尾のカンマが消えると 2 つ目のドメインを打てない
			expect( input ).toHaveValue( 'hulu.jp, ' );

			fireEvent.change( input, {
				target: { value: 'hulu.jp, video.unext.jp' },
			} );
			expect( onChange ).toHaveBeenLastCalledWith(
				expect.objectContaining( {
					linkHosts: [ 'hulu.jp', 'video.unext.jp' ],
				} )
			);
		} );

		test( '保存後にサーバが正規化した対象ドメインを入力欄へ反映する', () => {
			const { rerender } = render(
				<PlatformEditor
					platform={ { ...basePlatform, linkHosts: [ 'Hulu.JP' ] } }
					onChange={ jest.fn() }
				/>
			);
			rerender(
				<PlatformEditor
					platform={ { ...basePlatform, linkHosts: [ 'hulu.jp' ] } }
					onChange={ jest.fn() }
				/>
			);
			expect( screen.getByLabelText( '対象ドメイン' ) ).toHaveValue(
				'hulu.jp'
			);
		} );

		test( 'parseLinkHosts は空要素と前後の空白を除く', () => {
			expect( parseLinkHosts( ' a.jp ,, b.jp ,' ) ).toEqual( [
				'a.jp',
				'b.jp',
			] );
			expect( parseLinkHosts( '' ) ).toEqual( [] );
			expect( parseLinkHosts( undefined ) ).toEqual( [] );
		} );
	} );

	test( 'does not render the credential editor inline', () => {
		const onChange = jest.fn();
		const platform = { ...basePlatform, provider: 'dmm-ebook' };
		render(
			<PlatformEditor platform={ platform } onChange={ onChange } />
		);
		expect( screen.queryByText( '認証情報' ) ).not.toBeInTheDocument();
		expect( screen.queryByLabelText( 'API ID' ) ).not.toBeInTheDocument();
	} );

	test( 'renders platform name and code as panel title', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor platform={ basePlatform } onChange={ onChange } />
		);
		expect( screen.getByText( 'DMM (dmm)' ) ).toBeInTheDocument();
	} );

	test( 'shows 無効 suffix in title when platform disabled', () => {
		const onChange = jest.fn();
		const disabled = { ...basePlatform, enabled: false };
		render(
			<PlatformEditor platform={ disabled } onChange={ onChange } />
		);
		expect( screen.getByText( 'DMM (dmm) — 無効' ) ).toBeInTheDocument();
	} );

	test( 'groups auto-fetch fields under an API section heading', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor
				platform={ { ...basePlatform, eligibleProvider: '' } }
				onChange={ onChange }
			/>
		);
		expect(
			screen.getByText( '価格の取得方法' )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'このプラットフォームは手動入力です（対応APIがありません）。'
			)
		).toBeInTheDocument();
	} );

	test( 'keeps the refresh button inside the API section', () => {
		const onChange = jest.fn();
		const { container } = render(
			<PlatformEditor platform={ basePlatform } onChange={ onChange } />
		);
		const apiSection = container.querySelector(
			'.affilicard-platform-editor__section--api'
		);
		expect( apiSection ).toBeInTheDocument();
		const refreshButton = apiSection?.querySelector( 'button' );
		expect( refreshButton ).toBeInTheDocument();
		expect( refreshButton ).toHaveTextContent(
			'今すぐこのプラットフォームを更新'
		);
	} );

	describe( '個別更新ボタンの feedback', () => {
		beforeEach( () => {
			triggerRefresh.mockReset();
			triggerRefresh.mockResolvedValue( { ok: true } );
		} );

		test( 'クリックで triggerRefresh(platform.code) を呼び、実行中は disabled かつ「更新中…」になり、完了後に成功通知が出る', async () => {
			let resolveRefresh;
			triggerRefresh.mockImplementation(
				() =>
					new Promise( ( resolve ) => {
						resolveRefresh = resolve;
					} )
			);
			const onChange = jest.fn();
			render(
				<PlatformEditor
					platform={ basePlatform }
					onChange={ onChange }
				/>
			);

			const button = screen.getByText(
				'今すぐこのプラットフォームを更新'
			);
			fireEvent.click( button );
			expect( triggerRefresh ).toHaveBeenCalledWith( 'dmm' );

			const updatingBtn = await screen.findByText( '更新中…' );
			expect( updatingBtn ).toBeDisabled();

			resolveRefresh( { ok: true } );

			expect(
				await screen.findByText(
					'価格更新を実行しました。反映結果はカードの価格・「最終同期」でご確認ください。'
				)
			).toBeInTheDocument();
			await waitFor( () =>
				expect(
					screen.getByText( '今すぐこのプラットフォームを更新' )
				).not.toBeDisabled()
			);
		} );

		test( '失敗時はエラー通知を表示し、ボタンの disabled が解除される', async () => {
			triggerRefresh.mockRejectedValueOnce( new Error( 'network error' ) );
			const onChange = jest.fn();
			render(
				<PlatformEditor
					platform={ basePlatform }
					onChange={ onChange }
				/>
			);

			fireEvent.click(
				screen.getByText( '今すぐこのプラットフォームを更新' )
			);

			expect(
				await screen.findByText( '価格更新の実行に失敗しました。' )
			).toBeInTheDocument();
			expect(
				screen.getByText( '今すぐこのプラットフォームを更新' )
			).not.toBeDisabled();
		} );
	} );

	test( '「アフィリエイトなし」をオンにすると affiliate: false を渡す', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor
				platform={ basePlatform }
				onChange={ onChange }
				initialOpen
			/>
		);
		const toggle = screen.getByLabelText(
			'アフィリエイトなし（提携していないサービス）'
		);
		expect( toggle ).not.toBeChecked();
		fireEvent.click( toggle );
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { code: 'dmm', affiliate: false } )
		);
	} );

	test( 'affiliate: false のプラットフォームはトグルがオンで、オフにすると affiliate: true を渡す', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor
				platform={ { ...basePlatform, affiliate: false } }
				onChange={ onChange }
				initialOpen
			/>
		);
		const toggle = screen.getByLabelText(
			'アフィリエイトなし（提携していないサービス）'
		);
		expect( toggle ).toBeChecked();
		fireEvent.click( toggle );
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { affiliate: true } )
		);
	} );

	test( 'カードの注意文を入力すると cardNote を送る', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor platform={ basePlatform } onChange={ onChange } />
		);
		const input = screen.getByLabelText( '注意文' );
		expect( input.value ).toBe( '' );

		fireEvent.change( input, {
			target: { value: '本ページの情報は{date}時点のものです。' },
		} );
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( {
				cardNote: '本ページの情報は{date}時点のものです。',
			} )
		);
	} );

	test( '作品ページの生存確認の方法は既定で「確認しない」、選ぶと linkCheck を送る', () => {
		const onChange = jest.fn();
		render(
			<PlatformEditor platform={ basePlatform } onChange={ onChange } />
		);
		const select = screen.getByLabelText( '確認の方法' );
		expect( select.value ).toBe( 'none' );

		fireEvent.change( select, { target: { value: 'http_status' } } );
		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { linkCheck: 'http_status' } )
		);
	} );
} );
