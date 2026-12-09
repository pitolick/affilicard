<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\LinkCheck;

use Affilicard\LinkCheck\LinkCheckMethod;
use Affilicard\LinkCheck\LinkCheckRunner;
use Affilicard\LinkCheck\LinkProbe;
use Affilicard\Platform\PlatformConfig;
use Affilicard\Platform\PlatformDefinition;
use Affilicard\PostType\ProductPostType;
use Affilicard\Provider\ManualProvider;
use Affilicard\Provider\ProviderInterface;
use Affilicard\Provider\ProviderRegistry;
use Affilicard\Repository\ProductRepositoryInterface;
use Affilicard\Settings\GeneralSettings;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class LinkCheckRunnerTest extends TestCase {

	private const NOW = 1_800_000_000;

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<int, list<array<string, mixed>>> */
	private array $listings = array();

	/** @var list<string> 開いた URL。 */
	private array $probed = array();

	/** @var list<array{0: int, 1: string, 2: array<string, string>, 3: string}> */
	private array $writes = array();

	/** @var array<string, string> URL ごとの判定。無ければ ALIVE。 */
	private array $results = array();

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$this->options  = array(
			GeneralSettings::OPTION_KEY => array(
				'link_check_enabled'       => true,
				'link_check_interval_days' => 7,
			),
			PlatformConfig::OPTION_KEY  => array(
				$this->platform( 'disney-plus', 'manual', LinkCheckMethod::HTTP_STATUS )->toArray(),
				$this->platform( 'hulu', 'manual', LinkCheckMethod::NONE, array( 'hulu.jp' ) )->toArray(),
				$this->platform( 'auto-store', 'auto', LinkCheckMethod::HTTP_STATUS, array( 'store.example.test' ) )->toArray(),
			),
		);
		$this->listings = array();
		$this->probed   = array();
		$this->writes   = array();
		$this->results  = array();

		WP_Mock::userFunction( '__' )->andReturnUsing( static fn( $t ) => $t );
		WP_Mock::userFunction( 'get_option' )->andReturnUsing( fn( $key, $default = false ) => $this->options[ $key ] ?? $default );
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'get_posts' )->andReturnUsing( fn() => array_keys( $this->listings ) );
		WP_Mock::userFunction( 'get_post_meta' )->andReturnUsing(
			fn( $id, $key ) => ProductPostType::META_LISTINGS === $key ? ( $this->listings[ $id ] ?? array() ) : ''
		);
		WP_Mock::userFunction( 'sanitize_hex_color' )->andReturnUsing( static fn( $c ) => $c );
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing(
			static function ( $url, $part = -1 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() のテストダブル
				return parse_url( (string) $url, $part );
			}
		);
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * @param list<string> $hosts
	 */
	private function platform( string $code, string $provider, string $method, array $hosts = array( 'disneyplus.com' ) ): PlatformDefinition {
		return new PlatformDefinition(
			code: $code,
			name: $code,
			provider: $provider,
			displayOrder: 10,
			enabled: true,
			applicableTypes: array( 'vod' ),
			buttonLabel: '見る',
			brandColor: '#000000',
			buttonTextColor: '#ffffff',
			linkHosts: $hosts,
			linkCheck: $method
		);
	}

	private function runner(): LinkCheckRunner {
		$registry = new ProviderRegistry();
		$registry->register( new ManualProvider() );
		$auto = Mockery::mock( ProviderInterface::class );
		$auto->shouldReceive( 'code' )->andReturn( 'auto' );
		$auto->shouldReceive( 'isAutomatic' )->andReturn( true );
		$registry->register( $auto );

		$repo = Mockery::mock( ProductRepositoryInterface::class );
		$repo->shouldReceive( 'updateListingOffer' )->andReturnUsing(
			function ( int $postId, string $platform, array $patch, string $identity, array $expect = array() ): bool {
				$this->writes[] = array( $postId, $platform, $patch, $identity, $expect );
				return true;
			}
		);

		return new LinkCheckRunner(
			$repo,
			$registry,
			function ( string $url, array $hosts, string $method ): string {
				$this->probed[] = $url;
				return $this->results[ $url ] ?? LinkProbe::ALIVE;
			}
		);
	}

	/**
	 * @param array<string, mixed> $offer
	 * @param array<string, mixed> $listing
	 * @return array<string, mixed>
	 */
	private function listing( string $platform, array $offer, array $listing = array() ): array {
		return array_merge(
			array(
				'platform'    => $platform,
				'update_mode' => 'auto',
				'offers'      => array(
					array_merge(
						array(
							'regular_url'   => 'https://www.disneyplus.com/ja-jp/browse/x',
							'affiliate_url' => 'https://t.example.test/visit.php?a=1',
						),
						$offer
					),
				),
			),
			$listing
		);
	}

	public function test_設定がOFFなら何もしない(): void {
		$this->options[ GeneralSettings::OPTION_KEY ]['link_check_enabled'] = false;
		$this->listings[1] = array( $this->listing( 'disney-plus', array() ) );

		$this->assertSame( 0, $this->runner()->run( self::NOW ) );
		$this->assertSame( array(), $this->probed );
	}

	public function test_作品ページだけを開きアフィリエイトURLは開かない(): void {
		$this->listings[1] = array( $this->listing( 'disney-plus', array() ) );

		$this->assertSame( 1, $this->runner()->run( self::NOW ) );
		$this->assertSame( array( 'https://www.disneyplus.com/ja-jp/browse/x' ), $this->probed );
		$this->assertSame( 'disney-plus', $this->writes[0][1] );
		$this->assertSame( '', $this->writes[0][2]['link_status'] );
		$this->assertSame( 'regular_url:https://www.disneyplus.com/ja-jp/browse/x', $this->writes[0][3] );
	}

	public function test_確認の方法がnone_APIで取るもの_自動更新OFFは対象外(): void {
		$this->listings[1] = array(
			$this->listing( 'hulu', array( 'regular_url' => 'https://www.hulu.jp/x' ) ),
			$this->listing( 'auto-store', array( 'regular_url' => 'https://store.example.test/x' ) ),
			$this->listing( 'disney-plus', array(), array( 'auto_update' => false ) ),
			$this->listing( 'unknown', array() ),
		);

		$this->assertSame( 0, $this->runner()->run( self::NOW ) );
		$this->assertSame( array(), $this->probed );
	}

	public function test_サービスのドメインでない作品ページは開かない(): void {
		$this->listings[1] = array( $this->listing( 'disney-plus', array( 'regular_url' => 'https://example.test/x' ) ) );

		$this->assertSame( 0, $this->runner()->run( self::NOW ) );
	}

	public function test_間隔が過ぎていなければ開かない(): void {
		$this->listings[1] = array(
			$this->listing( 'disney-plus', array( 'link_checked_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 6 * 86400 ) ) ),
		);
		$this->assertSame( 0, $this->runner()->run( self::NOW ) );

		$this->listings[1] = array(
			$this->listing( 'disney-plus', array( 'link_checked_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 7 * 86400 ) ) ),
		);
		$this->assertSame( 1, $this->runner()->run( self::NOW ) );
	}

	public function test_1回無いと出たものは1日で確かめ直す(): void {
		$this->listings[1] = array(
			$this->listing(
				'disney-plus',
				array(
					'link_gone_count' => '1',
					'link_checked_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 86400 ),
				)
			),
		);
		$this->results['https://www.disneyplus.com/ja-jp/browse/x'] = LinkProbe::GONE;

		$this->assertSame( 1, $this->runner()->run( self::NOW ) );
		$this->assertSame( 'gone', $this->writes[0][2]['link_status'] );
	}

	public function test_確認を始めたときのURLと結果を書く前に確かめさせる(): void {
		$this->listings[1] = array(
			$this->listing(
				'disney-plus',
				array(
					'external_id'     => 'X',
					'link_gone_count' => '1',
					'link_checked_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 86400 ),
				)
			),
		);

		$this->runner()->run( self::NOW );

		$this->assertSame( 'external_id:X', $this->writes[0][3] );
		$this->assertSame(
			array(
				'regular_url'     => 'https://www.disneyplus.com/ja-jp/browse/x',
				'link_status'     => '',
				'link_gone_count' => '1',
				'link_checked_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 86400 ),
			),
			$this->writes[0][4]
		);
	}

	public function test_確認できなければ時刻だけ書く(): void {
		$this->listings[1] = array( $this->listing( 'disney-plus', array() ) );
		$this->results['https://www.disneyplus.com/ja-jp/browse/x'] = LinkProbe::UNKNOWN;

		$this->assertSame( 1, $this->runner()->run( self::NOW ) );
		$this->assertSame( array( 'link_checked_at' => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW ) ), $this->writes[0][2] );
	}

	public function test_上限に届いたら次の実行で続きから確かめる(): void {
		$max = LinkCheckRunner::MAX_PROBES_PER_RUN;
		for ( $id = 1; $id <= $max + 5; $id++ ) {
			$this->listings[ $id ] = array( $this->listing( 'disney-plus', array( 'regular_url' => 'https://www.disneyplus.com/x' . $id ) ) );
		}

		$this->assertSame( $max, $this->runner()->run( self::NOW ) );
		$this->assertSame(
			array(
				'post'   => $max + 1,
				'offset' => 0,
			),
			$this->options[ LinkCheckRunner::CURSOR_OPTION ]
		);

		$this->probed = array();
		$this->assertSame( 5, $this->runner()->run( self::NOW ) );
		$this->assertSame( 'https://www.disneyplus.com/x' . ( $max + 1 ), $this->probed[0] );
		// 最後まで回ったので先頭へ戻る。
		$this->assertSame(
			array(
				'post'   => 0,
				'offset' => 0,
			),
			$this->options[ LinkCheckRunner::CURSOR_OPTION ]
		);
	}

	public function test_商品の途中で上限に届いたらその商品から続ける(): void {
		$max    = LinkCheckRunner::MAX_PROBES_PER_RUN;
		$offers = array();
		for ( $i = 1; $i <= $max + 2; $i++ ) {
			$offers[] = array( 'regular_url' => 'https://www.disneyplus.com/y' . $i );
		}
		$this->listings[7] = array(
			array(
				'platform' => 'disney-plus',
				'offers'   => $offers,
			),
		);

		$this->assertSame( $max, $this->runner()->run( self::NOW ) );
		$this->assertSame(
			array(
				'post'   => 7,
				'offset' => $max,
			),
			$this->options[ LinkCheckRunner::CURSOR_OPTION ]
		);

		// 次は確かめていない残りの 2 件から。確かめ済みの先頭の期限が来ていても（結果を書いていない
		// このテストでは毎回期限が来ている）、先頭へ戻らない。
		$this->probed = array();
		$this->assertSame( 2, $this->runner()->run( self::NOW ) );
		$this->assertSame(
			array( 'https://www.disneyplus.com/y' . ( $max + 1 ), 'https://www.disneyplus.com/y' . ( $max + 2 ) ),
			$this->probed
		);
	}
}
