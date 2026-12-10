<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Platform;

use Affilicard\Platform\PlatformConfig;
use Affilicard\Platform\PlatformDefinition;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class PlatformConfigTest extends TestCase {

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		WP_Mock::userFunction( '__' )
			->andReturnUsing(
				static function ( $text ) {
					return $text;
				}
			);
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		parent::tearDown();
	}

	public function test_all_returns_empty_when_option_missing(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'affilicard_platforms', array() )
			->andReturn( array() );

		$this->assertSame( array(), PlatformConfig::all() );
	}

	public function test_all_returns_sorted_platform_definitions(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'affilicard_platforms', array() )
			->andReturn(
				array(
					array(
						'code'            => 'b-platform',
						'name'            => 'B',
						'provider'        => 'manual',
						'displayOrder'    => 5,
						'enabled'         => true,
						'applicableTypes' => array( 'generic' ),
						'buttonLabel'     => 'Bを買う',
						'brandColor'      => '#000000',
						'buttonTextColor' => '#ffffff',
					),
					array(
						'code'            => 'a-platform',
						'name'            => 'A',
						'provider'        => 'manual',
						'displayOrder'    => 1,
						'enabled'         => true,
						'applicableTypes' => array( 'generic' ),
						'buttonLabel'     => 'Aを買う',
						'brandColor'      => '#111111',
						'buttonTextColor' => '#ffffff',
					),
				)
			);

		$result = PlatformConfig::all();

		$this->assertCount( 2, $result );
		$this->assertSame( 'a-platform', $result[0]->code );
		$this->assertSame( 'b-platform', $result[1]->code );
		$this->assertInstanceOf( PlatformDefinition::class, $result[0] );
	}

	public function test_find_returns_match_or_null(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'affilicard_platforms', array() )
			->andReturn(
				array(
					array(
						'code'            => 'dmm-books',
						'name'            => 'DMMブックス',
						'provider'        => 'dmm-ebook',
						'displayOrder'    => 1,
						'enabled'         => true,
						'applicableTypes' => array( 'ebook' ),
						'buttonLabel'     => 'この値段で読む →',
						'brandColor'      => '#d72d65',
						'buttonTextColor' => '#ffffff',
					),
				)
			);

		$found = PlatformConfig::find( 'dmm-books' );
		$this->assertNotNull( $found );
		$this->assertSame( 'dmm-books', $found->code );

		$missing = PlatformConfig::find( 'nope' );
		$this->assertNull( $missing );
	}

	public function test_save_deduplicates_by_code_and_sorts_by_display_order(): void {
		$first  = new PlatformDefinition(
			'dup',
			'first',
			'manual',
			5,
			true,
			array( 'generic' ),
			'first-label',
			'#000000',
			'#ffffff'
		);
		$second = new PlatformDefinition(
			'dup',
			'second',
			'manual',
			3,
			true,
			array( 'generic' ),
			'second-label',
			'#222222',
			'#ffffff'
		);
		$other  = new PlatformDefinition(
			'other',
			'other',
			'manual',
			1,
			true,
			array( 'generic' ),
			'other-label',
			'#333333',
			'#ffffff'
		);

		WP_Mock::userFunction( 'update_option' )
			->once()
			->andReturnUsing(
				function ( $key, $value, $autoload ) {
					$this->assertSame( 'affilicard_platforms', $key );
					$this->assertFalse( $autoload );
					$this->assertIsArray( $value );
					$this->assertCount( 2, $value );
					// dedupe: last write wins → 'dup' は second（displayOrder=3, label=second-label）
					// sort: other (1) → dup (3)
					$this->assertSame( 'other', $value[0]['code'] );
					$this->assertSame( 'dup', $value[1]['code'] );
					$this->assertSame( 'second-label', $value[1]['buttonLabel'] );
					return true;
				}
			);

		PlatformConfig::save( array( $first, $other, $second ) );
	}

	public function test_defaults_returns_twelve_entries_with_expected_codes(): void {
		$defaults = PlatformConfig::defaults();

		$this->assertCount( 12, $defaults );
		$codes = array_map(
			static function ( PlatformDefinition $d ): string {
				return $d->code;
			},
			$defaults
		);
		$this->assertSame(
			array(
				'dmm-books',
				'amazon-kindle',
				'rakuten-kobo',
				'u-next',
				'hulu',
				'prime-video',
				'dmm-tv',
				'disney-plus',
				'abema',
				'd-anime-store',
				'wowow-ondemand',
				'netflix',
			),
			$codes
		);
		$this->assertSame( 'dmm-ebook', $defaults[0]->provider );
		$this->assertSame( 'manual', $defaults[1]->provider );
		$this->assertSame( 1, $defaults[0]->displayOrder );
		$this->assertSame( 3, $defaults[2]->displayOrder );
	}

	/**
	 * VOD は配信を確かめられたサービスをアフィリエイトの有無に関係なく置く（#198）。
	 * 並びは 作品単位のリンクを作れる → 入会ページ型 → アフィリエイトなし。
	 */
	public function test_defaults_include_vod_platforms(): void {
		$defaults = PlatformConfig::defaults();

		$by_code = array();
		foreach ( $defaults as $def ) {
			$by_code[ $def->code ] = $def;
		}

		$expected = array(
			'u-next'         => array( 5, array( 'video.unext.jp' ) ),
			'hulu'           => array( 6, array( 'hulu.jp' ) ),
			'prime-video'    => array( 7, array( 'amazon.co.jp' ) ),
			'dmm-tv'         => array( 8, array( 'tv.dmm.com' ) ),
			'disney-plus'    => array( 9, array( 'disneyplus.com' ) ),
			'abema'          => array( 10, array( 'abema.tv' ) ),
			'd-anime-store'  => array( 11, array( 'animestore.docomo.ne.jp' ) ),
			'wowow-ondemand' => array( 12, array( 'wod.wowow.co.jp' ) ),
			'netflix'        => array( 13, array( 'netflix.com' ) ),
		);
		foreach ( $expected as $code => list( $order, $hosts ) ) {
			$this->assertArrayHasKey( $code, $by_code, "VOD platform {$code} が defaults に存在する" );
			$this->assertSame( 'manual', $by_code[ $code ]->provider );
			$this->assertSame( array( 'vod' ), $by_code[ $code ]->applicableTypes );
			$this->assertTrue( $by_code[ $code ]->enabled );
			$this->assertSame( $order, $by_code[ $code ]->displayOrder, "{$code} の displayOrder" );
			$this->assertSame( $hosts, $by_code[ $code ]->linkHosts, "{$code} の linkHosts" );
			// トラッキング ID はサイトごとに違うため、汎用プラグインの既定には入れない。
			$this->assertSame( '', $by_code[ $code ]->linkTemplate, "{$code} の linkTemplate は空" );
		}
		// アフィリエイトの無いサービスは Netflix だけ。ほかは作品単位か入会ページのアフィリエイトがある。
		foreach ( $by_code as $code => $def ) {
			$this->assertSame( 'netflix' !== $code, $def->affiliate, "{$code} の affiliate" );
		}

		// Prime Video は Amazon Creators API で自動取得に切り替えられる（v4.6.0）。手動のまま始める。
		$this->assertSame( 'amazon-creators', $by_code['prime-video']->eligibleProvider );
		$this->assertSame( '', $by_code['u-next']->eligibleProvider );

		// 作品ページの生存確認は、どのサービスも既定で確認しない（確かめた範囲の配信サービスは、
		// robots.txt で検索エンジンなど以外のアクセスを断っている）。
		foreach ( $by_code as $code => $def ) {
			$this->assertSame( 'none', $def->linkCheck, "{$code} の linkCheck" );
		}
	}

	public function test_defaults_電子書籍にはリンクテンプレートを持たせない(): void {
		foreach ( PlatformConfig::defaults() as $d ) {
			if ( in_array( 'ebook', $d->applicableTypes, true ) ) {
				$this->assertSame( '', $d->linkTemplate, $d->code );
				$this->assertSame( array(), $d->linkHosts, $d->code );
			}
		}
	}

	public function test_defaults_dmm_books_is_auto_provider(): void {
		$defaults = PlatformConfig::defaults();
		$dmm      = array_values( array_filter( $defaults, static fn( $d ) => 'dmm-books' === $d->code ) )[0];
		$this->assertSame( 'dmm-ebook', $dmm->provider );
		$this->assertSame( 'dmm-ebook', $dmm->eligibleProvider );
	}

	public function test_defaults_楽天Koboは自動ProviderかつeligibleProvider付き(): void {
		$byCode = array();
		foreach ( PlatformConfig::defaults() as $d ) {
			$byCode[ $d->code ] = $d;
		}
		$kobo = $byCode['rakuten-kobo'];
		$this->assertSame( 'rakuten-kobo', $kobo->provider );
		$this->assertSame( 'rakuten-kobo', $kobo->eligibleProvider );
	}

	public function test_defaults_全PFのTTLは24h(): void {
		foreach ( PlatformConfig::defaults() as $d ) {
			$this->assertSame( 24, $d->priceTtlHours, "priceTtlHours must be 24 for {$d->code}" );
		}
	}
}
