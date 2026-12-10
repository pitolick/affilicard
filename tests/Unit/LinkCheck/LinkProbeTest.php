<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\LinkCheck;

use Affilicard\LinkCheck\LinkCheckMethod;
use Affilicard\LinkCheck\LinkProbe;
use Affilicard\LinkCheck\RobotsPolicy;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class LinkProbeTest extends TestCase {

	private const HOSTS = array( 'disneyplus.com' );

	/** @var list<array{0: string, 1: array<string, mixed>}> */
	private array $requests = array();

	/** @var list<array<string, mixed>|\WP_Error> */
	private array $responses = array();

	/** @var array<string, mixed> robots.txt のキャッシュ（transient の代わり）。 */
	private array $transients = array();

	/** @var mixed robots.txt のキャッシュが無いホストに返す値（false なら robots.txt を読みに行く）。 */
	private mixed $robotsDefault = null;

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$this->requests      = array();
		$this->responses     = array();
		$this->transients    = array();
		$this->robotsDefault = array(
			'mode'  => 'allow_all',
			'rules' => array(),
		);
		// 既定では robots.txt を読み済みで「制限なし」とする（robots.txt の取得をリクエストに数えない）。
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing(
			fn( string $key ) => $this->transients[ $key ] ?? $this->robotsDefault
		);
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( string $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		WP_Mock::userFunction( 'wp_remote_retrieve_body' )->andReturnUsing( static fn( $r ) => $r['body'] ?? '' );
		WP_Mock::userFunction( 'wp_remote_get' )->andReturnUsing(
			function ( string $url, array $args ) {
				$this->requests[] = array( $url, $args );
				return array_shift( $this->responses );
			}
		);
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing(
			static function ( $url, $part = -1 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() のテストダブル
				return parse_url( (string) $url, $part );
			}
		);
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://blog.example.test/' );
		WP_Mock::userFunction( 'is_wp_error' )->andReturnUsing( static fn( $v ) => $v instanceof \WP_Error );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturnUsing( static fn( $r ) => $r['code'] );
		WP_Mock::userFunction( 'wp_remote_retrieve_header' )->andReturnUsing( static fn( $r, $h ) => $r['headers'][ $h ] ?? '' );
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		\Mockery::close();
		parent::tearDown();
	}

	/**
	 * @param list<array<string, mixed>|\WP_Error> $responses 順に返す応答。
	 */
	private function respond( array $responses ): void {
		$this->responses = $responses;
	}

	public function test_200は生きている(): void {
		$this->respond( array( array( 'code' => 200 ) ) );
		$this->assertSame( LinkProbe::ALIVE, LinkProbe::probe( 'https://www.disneyplus.com/ja-jp/browse/entity-1', self::HOSTS ) );
		$args = $this->requests[0][1];
		$this->assertSame( 0, $args['redirection'] );
		$this->assertStringStartsWith( 'affilicard-link-check/', $args['user-agent'] );
	}

	public function test_robotstxtで禁止されたページは開かない(): void {
		$this->transients[ RobotsPolicy::TRANSIENT_PREFIX . md5( 'https://www.disneyplus.com' ) ] = array(
			'mode'  => 'rules',
			'rules' => array( array( false, '/' ) ),
		);
		$this->respond( array() );
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_robotstxtを読んでから作品ページを開く(): void {
		$this->robotsDefault = false;
		$this->respond(
			array(
				array(
					'code' => 200,
					'body' => "User-agent: *\nDisallow: /private\n",
				),
				array( 'code' => 404 ),
			)
		);
		$this->assertSame( LinkProbe::GONE, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		$this->assertSame( 'https://www.disneyplus.com/robots.txt', $this->requests[0][0] );
		$this->assertStringStartsWith( 'affilicard-link-check/', $this->requests[0][1]['user-agent'] );
		$this->assertSame( 'https://www.disneyplus.com/a', $this->requests[1][0] );
	}

	public function test_転送の先がrobotstxtで禁止なら開かない(): void {
		$this->transients[ RobotsPolicy::TRANSIENT_PREFIX . md5( 'https://www.disneyplus.com' ) ] = array(
			'mode'  => 'rules',
			'rules' => array( array( false, '/ja-jp/' ) ),
		);
		$this->respond(
			array(
				array(
					'code'    => 301,
					'headers' => array( 'location' => '/ja-jp/browse/entity-2' ),
				),
			)
		);
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_404と410は無い(): void {
		$this->respond( array( array( 'code' => 404 ) ) );
		$this->assertSame( LinkProbe::GONE, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		$this->respond( array( array( 'code' => 410 ) ) );
		$this->assertSame( LinkProbe::GONE, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
	}

	public function test_403や5xxや通信の失敗は分からない(): void {
		foreach ( array( array( 'code' => 403 ), array( 'code' => 429 ), array( 'code' => 503 ), new \WP_Error( 'http', 'timeout' ) ) as $response ) {
			$this->respond( array( $response ) );
			$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		}
	}

	public function test_同じドメインの中の転送は追う(): void {
		$this->respond(
			array(
				array(
					'code'    => 301,
					'headers' => array( 'location' => '/ja-jp/browse/entity-2' ),
				),
				array( 'code' => 404 ),
			)
		);
		$this->assertSame( LinkProbe::GONE, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		$this->assertSame( 'https://www.disneyplus.com/ja-jp/browse/entity-2', $this->requests[1][0] );
	}

	public function test_ほかのドメインへの転送は追わない(): void {
		$this->respond(
			array(
				array(
					'code'    => 302,
					'headers' => array( 'location' => 'https://t.example.test/visit.php?a=1' ),
				),
			)
		);
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_転送が多すぎれば分からない(): void {
		$loop = array(
			'code'    => 302,
			'headers' => array( 'location' => 'https://www.disneyplus.com/loop' ),
		);
		$this->respond( array( $loop, $loop, $loop, $loop, $loop ) );
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
		$this->assertCount( 4, $this->requests );
	}

	public function test_サービスのドメインでないURLは開かない(): void {
		$this->respond( array() );
		// アフィリエイトの中継 URL（自己クリックになる）は開かない。
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://t.example.test/visit.php?a=1', self::HOSTS ) );
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://evil-disneyplus.com/a', self::HOSTS ) );
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'ftp://www.disneyplus.com/a', self::HOSTS ) );
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', array() ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_確認の方法がnoneなら開かない(): void {
		$this->respond( array() );
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS, LinkCheckMethod::NONE ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_対象ドメインに別のサービスが並んでいても、そちらへの転送は追わない(): void {
		$this->respond(
			array(
				array(
					'code'    => 302,
					'headers' => array( 'location' => 'https://www.other.example.test/a' ),
				),
			)
		);
		$this->assertSame( LinkProbe::UNKNOWN, LinkProbe::probe( 'https://www.disneyplus.com/a', array( 'disneyplus.com', 'other.example.test' ) ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_同じ対象ドメインのサブドメインどうしの転送は追う(): void {
		$this->respond(
			array(
				array(
					'code'    => 301,
					'headers' => array( 'location' => 'https://apps.disneyplus.com/b' ),
				),
				array( 'code' => 200 ),
			)
		);
		$this->assertSame( LinkProbe::ALIVE, LinkProbe::probe( 'https://www.disneyplus.com/a', self::HOSTS ) );
	}

	/**
	 * @dataProvider relativeLocations
	 */
	public function test_resolve_相対の転送先を解決する( string $base, string $location, string $expected ): void {
		$this->assertSame( $expected, LinkProbe::resolve( $base, $location ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	public static function relativeLocations(): array {
		return array(
			'ルート相対はポートを保つ' => array( 'https://example.test:8443/a', '/b', 'https://example.test:8443/b' ),
			'パス相対'         => array( 'https://example.test/catalog/a', '../works/b', 'https://example.test/works/b' ),
			'同じ階層'         => array( 'https://example.test/catalog/a', 'b?x=1', 'https://example.test/catalog/b?x=1' ),
			'クエリだけ'        => array( 'https://example.test/catalog/a?y=2', '?x=1', 'https://example.test/catalog/a?x=1' ),
			'スキーム相対'       => array( 'https://example.test/a', '//www.example.test/b', 'https://www.example.test/b' ),
			'絶対 URL はそのまま' => array( 'https://example.test/a', 'https://www.example.test/b#top', 'https://www.example.test/b' ),
			'上がりすぎは根で止める'  => array( 'https://example.test/a', '../../b', 'https://example.test/b' ),
		);
	}
}
