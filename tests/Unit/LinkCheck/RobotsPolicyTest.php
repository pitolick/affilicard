<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\LinkCheck;

use Affilicard\LinkCheck\RobotsPolicy;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class RobotsPolicyTest extends TestCase {

	private const UA = 'affilicard-link-check/0.0.0-test (+https://blog.example.test/)';

	/** @var list<array{0: string, 1: array<string, mixed>}> */
	private array $requests = array();

	/** @var array<string, mixed>|\WP_Error|null */
	private mixed $response = null;

	/** @var list<array<string, mixed>|\WP_Error> 順に返す応答（空なら $response）。 */
	private array $queue = array();

	/** @var array<string, array{0: mixed, 1: int}> */
	private array $transients = array();

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$this->requests   = array();
		$this->response   = null;
		$this->transients = array();
		WP_Mock::userFunction( 'wp_remote_get' )->andReturnUsing(
			function ( string $url, array $args ) {
				$this->requests[] = array( $url, $args );
				return array() === $this->queue ? $this->response : array_shift( $this->queue );
			}
		);
		WP_Mock::userFunction( 'wp_parse_url' )->andReturnUsing(
			static function ( $url, $part = -1 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() のテストダブル
				return parse_url( (string) $url, $part );
			}
		);
		WP_Mock::userFunction( 'is_wp_error' )->andReturnUsing( static fn( $v ) => $v instanceof \WP_Error );
		WP_Mock::userFunction( 'wp_remote_retrieve_response_code' )->andReturnUsing( static fn( $r ) => $r['code'] );
		WP_Mock::userFunction( 'wp_remote_retrieve_header' )->andReturnUsing( static fn( $r, $h ) => $r['headers'][ $h ] ?? '' );
		WP_Mock::userFunction( 'wp_remote_retrieve_body' )->andReturnUsing( static fn( $r ) => $r['body'] ?? '' );
		WP_Mock::userFunction( 'get_transient' )->andReturnUsing( fn( string $key ) => $this->transients[ $key ][0] ?? false );
		WP_Mock::userFunction( 'set_transient' )->andReturnUsing(
			function ( string $key, $value, int $ttl ) {
				$this->transients[ $key ] = array( $value, $ttl );
				return true;
			}
		);
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		\Mockery::close();
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed>|\WP_Error $response
	 */
	private function robots( array|\WP_Error $response ): void {
		$this->response = $response;
	}

	public function test_すべてのボットを断るサイトでは開かない(): void {
		// 実際の配信サービスの robots.txt と同じ形（検索エンジンだけ許可）。
		$this->robots(
			array(
				'code' => 200,
				'body' => "User-agent: *\nDisallow: /\n\nUser-agent: googlebot\nUser-agent: bingbot\nAllow: /\nDisallow: /search\n",
			)
		);
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/some-title', self::UA ) );
		$this->assertSame( 'https://www.example.test/robots.txt', $this->requests[0][0] );
		$this->assertSame( self::UA, $this->requests[0][1]['user-agent'] );
	}

	public function test_robotstxtは1日キャッシュし、同じホストでは読み直さない(): void {
		$this->robots(
			array(
				'code' => 200,
				'body' => "User-agent: *\nDisallow: /private\n",
			)
		);
		$this->assertTrue( RobotsPolicy::isAllowed( 'https://www.example.test/a', self::UA ) );
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/private/b', self::UA ) );
		$this->assertCount( 1, $this->requests );
		$cached = array_values( $this->transients )[0];
		$this->assertSame( 86400, $cached[1] );
		$this->assertStringStartsWith( RobotsPolicy::TRANSIENT_PREFIX, array_keys( $this->transients )[0] );

		// ホスト（ポート違いを含む）が違えば別に読む。
		RobotsPolicy::isAllowed( 'https://www.example.test:8443/a', self::UA );
		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'https://www.example.test:8443/robots.txt', $this->requests[1][0] );
	}

	public function test_robotstxtが無ければ開いてよい(): void {
		foreach ( array( 404, 410, 403 ) as $code ) {
			$this->transients = array();
			$this->robots( array( 'code' => $code ) );
			$this->assertTrue( RobotsPolicy::isAllowed( 'https://www.example.test/a', self::UA ), (string) $code );
		}
	}

	public function test_robotstxtを読めなければ開かず、1時間で読み直す(): void {
		foreach ( array( array( 'code' => 500 ), array( 'code' => 503 ), array( 'code' => 429 ), new \WP_Error( 'http', 'timeout' ) ) as $response ) {
			$this->transients = array();
			$this->robots( $response );
			$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/a', self::UA ) );
			$this->assertSame( 3600, array_values( $this->transients )[0][1] );
		}
	}

	public function test_httpとhttps以外は開かない(): void {
		$this->assertFalse( RobotsPolicy::isAllowed( 'ftp://www.example.test/a', self::UA ) );
		$this->assertFalse( RobotsPolicy::isAllowed( 'not a url', self::UA ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_affilicard宛てのグループがあればそれを使い、無ければアスタリスク宛て(): void {
		$body = "User-agent: *\nDisallow: /\n\nUser-agent: Affilicard-Link-Check/2.0\nAllow: /\nDisallow: /private\n";
		$this->assertSame( array( array( true, '/' ), array( false, '/private' ) ), RobotsPolicy::rulesFor( $body ) );
		$this->assertSame( array( array( false, '/' ) ), RobotsPolicy::rulesFor( "User-agent: *\nDisallow: /\n\nUser-agent: googlebot\nAllow: /\n" ) );
		$this->assertSame( array(), RobotsPolicy::rulesFor( "User-agent: googlebot\nDisallow: /\n" ) );
	}

	public function test_同じ相手宛てのグループはまとめ、続くUserAgent行は同じグループ(): void {
		$body = "User-agent: googlebot\nUser-agent: *\nDisallow: /a\n# コメント\nSitemap: https://www.example.test/s.xml\nDisallow: /b # 行末のコメント\n\nUser-agent: *\nDisallow: /c\n";
		$this->assertSame(
			array( array( false, '/a' ), array( false, '/b' ), array( false, '/c' ) ),
			RobotsPolicy::rulesFor( $body )
		);
	}

	public function test_空のDisallowは規則にならない(): void {
		$this->assertSame( array(), RobotsPolicy::rulesFor( "User-agent: *\nDisallow:\n" ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( RobotsPolicy::rulesFor( "User-agent: *\nDisallow:\n" ), '/a' ) );
	}

	public function test_最も長く一致した規則に従い、同じ長さならAllow(): void {
		$rules = array( array( false, '/' ), array( true, '/title/' ), array( false, '/title/private' ) );
		$this->assertFalse( RobotsPolicy::allowedByRules( $rules, '/home' ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( $rules, '/title/abc' ) );
		$this->assertFalse( RobotsPolicy::allowedByRules( $rules, '/title/private/x' ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( array( array( false, '/a' ), array( true, '/a' ) ), '/a' ) );
		// robots.txt 自身はいつでも読める。
		$this->assertTrue( RobotsPolicy::allowedByRules( array( array( false, '/' ) ), '/robots.txt' ) );
	}

	public function test_アスタリスクと末尾のドルを解釈する(): void {
		$rules = array( array( false, '/*.pdf$' ), array( false, '/search*q=' ) );
		$this->assertFalse( RobotsPolicy::allowedByRules( $rules, '/docs/a.pdf' ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( $rules, '/docs/a.pdf?x=1' ) );
		$this->assertFalse( RobotsPolicy::allowedByRules( $rules, '/search/?q=abc' ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( $rules, '/title/q=abc' ) );
		// 正規表現の記号はそのままの文字として扱う。
		$this->assertTrue( RobotsPolicy::allowedByRules( array( array( false, '/a.b' ) ), '/axb' ) );
	}

	public function test_クエリも照らし合わせる(): void {
		$this->robots(
			array(
				'code' => 200,
				'body' => "User-agent: *\nDisallow: /title?preview=\n",
			)
		);
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/title?preview=1', self::UA ) );
		$this->assertTrue( RobotsPolicy::isAllowed( 'https://www.example.test/title', self::UA ) );
		$this->assertTrue( RobotsPolicy::isAllowed( 'https://www.example.test', self::UA ) );
	}

	public function test_affilicard宛てのグループがDisallowだけでも、そのグループに従う(): void {
		$body = "User-agent: *\nDisallow: /\n\nUser-agent: affilicard-link-check\nDisallow:\n";
		$this->assertSame( array(), RobotsPolicy::rulesFor( $body ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( RobotsPolicy::rulesFor( $body ), '/a' ) );
	}

	public function test_先頭のBOMを読み飛ばす(): void {
		$this->assertSame( array( array( false, '/' ) ), RobotsPolicy::rulesFor( "\xEF\xBB\xBFUser-agent: *\nDisallow: /\n" ) );
	}

	public function test_パーセントエンコードの書き方をそろえて比べる(): void {
		$this->robots(
			array(
				'code' => 200,
				'body' => "User-agent: *\nDisallow: /%e4%bd%9c%E5%93%81/\nDisallow: /漢字/\n",
			)
		);
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/作品/1', self::UA ) );
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/%E6%BC%A2%E5%AD%97/1', self::UA ) );
		$this->assertTrue( RobotsPolicy::isAllowed( 'https://www.example.test/title/1', self::UA ) );
	}

	public function test_形の違うキャッシュは使わず読み直す(): void {
		$key                      = RobotsPolicy::TRANSIENT_PREFIX . md5( 'https://www.example.test' );
		$this->transients[ $key ] = array(
			array(
				'mode'  => 'rules',
				'rules' => array( array( true, null ) ),
			),
			86400,
		);
		$this->robots( array( 'code' => 404 ) );
		$this->assertTrue( RobotsPolicy::isAllowed( 'https://www.example.test/a', self::UA ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_robotstxtの転送は同じホストの中だけ追う(): void {
		$this->queue = array(
			array(
				'code'    => 301,
				'headers' => array( 'location' => '/robots-ja.txt' ),
			),
			array(
				'code' => 200,
				'body' => "User-agent: *\nDisallow: /\n",
			),
		);
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/a', self::UA ) );
		$this->assertSame( 'https://www.example.test/robots-ja.txt', $this->requests[1][0] );
		$this->assertSame( 0, $this->requests[0][1]['redirection'] );
	}

	public function test_robotstxtがほかのホストへ転送されたら読みに行かず、開かない(): void {
		$this->queue = array(
			array(
				'code'    => 302,
				'headers' => array( 'location' => 'https://tracker.example.net/robots.txt' ),
			),
		);
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/a', self::UA ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 3600, array_values( $this->transients )[0][1] );
	}

	public function test_robotstxtの転送が多すぎれば開かない(): void {
		$loop        = array(
			'code'    => 302,
			'headers' => array( 'location' => '/robots.txt' ),
		);
		$this->queue = array_fill( 0, 10, $loop );
		$this->assertFalse( RobotsPolicy::isAllowed( 'https://www.example.test/a', self::UA ) );
		$this->assertCount( 6, $this->requests );
	}

	public function test_規則の無い最後のグループも在るものとして扱う(): void {
		$body = "User-agent: *\nDisallow: /\nUser-agent: affilicard-link-check\n";
		$this->assertSame( array(), RobotsPolicy::rulesFor( $body ) );
	}

	public function test_UserAgent行が多くても規則を複製しない(): void {
		$body  = str_repeat( "User-agent: affilicard-link-check\n", 800 );
		$body .= str_repeat( "Disallow: /a\n", 1000 );
		$this->assertCount( 1000, RobotsPolicy::rulesFor( $body ) );
	}

	public function test_unreservedなASCIIのエスケープは戻して比べ、予約文字は戻さない(): void {
		$this->assertSame( '/private', RobotsPolicy::normalisePath( '/%70rivate' ) );
		$this->assertSame( '/a%2Fb', RobotsPolicy::normalisePath( '/a%2fb' ) );
		$this->assertSame( '/a~b', RobotsPolicy::normalisePath( '/a%7Eb' ) );
		$this->assertFalse( RobotsPolicy::allowedByRules( array( array( false, '/private' ) ), RobotsPolicy::normalisePath( '/%70rivate/x' ) ) );
	}

	public function test_アスタリスクの多いパターンも取りこぼさない(): void {
		$pattern = '/' . str_repeat( '*a', 100 ) . '*b$';
		$this->assertFalse( RobotsPolicy::allowedByRules( array( array( false, $pattern ) ), '/' . str_repeat( 'a', 200 ) . 'b' ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( array( array( false, $pattern ) ), '/' . str_repeat( 'a', 200 ) . 'c' ) );
		$this->assertFalse( RobotsPolicy::allowedByRules( array( array( false, '/a*' ) ), '/a' ) );
		$this->assertFalse( RobotsPolicy::allowedByRules( array( array( false, '/' ) ), '/' ) );
		$this->assertTrue( RobotsPolicy::allowedByRules( array( array( false, '/a$' ) ), '/ab' ) );
	}

	public function test_一致しない長いパスでも照合は速い(): void {
		$rules = array_fill( 0, 500, array( false, '/*' . str_repeat( 'a', 1024 ) . 'b$' ) );
		$path  = '/' . str_repeat( 'a', 2048 ) . 'c';
		$start = microtime( true );
		$this->assertTrue( RobotsPolicy::allowedByRules( $rules, $path ) );
		$this->assertLessThan( 1.0, microtime( true ) - $start );
	}

	public function test_ワイルドカードの照合の細かい場合(): void {
		$cases = array(
			array( '/a*b', '/axxb', true ),
			array( '/a*b', '/axxbyy', true ),
			array( '/a*b$', '/axxbyy', false ),
			array( '/a*b$', '/ab', true ),
			array( '/a*b*c$', '/abc', true ),
			array( '/a*b*c$', '/acb', false ),
			array( '/ab*b$', '/ab', false ),
			array( '/*', '/', true ),
			array( '*', '/x', true ),
			array( '/x$', '/x', true ),
			array( '/x$', '/xy', false ),
			array( '/a**b', '/ab', true ),
		);
		foreach ( $cases as list( $pattern, $path, $disallowed ) ) {
			$this->assertSame( ! $disallowed, RobotsPolicy::allowedByRules( array( array( false, $pattern ) ), $path ), "{$pattern} / {$path}" );
		}
	}
}
