<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Content;

use Affilicard\Content\TextLink;
use Affilicard\Platform\PlatformConfig;
use Affilicard\Platform\PlatformDefinition;
use Affilicard\Repository\ProductRepositoryInterface;
use Affilicard\Settings\GeneralSettings;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * 本文のテキストリンク（affilicard リンク）を表示するときに差し替える（#228）。
 */
final class TextLinkTest extends TestCase {

	use InMemoryOptions;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->stubOptions();
		WP_Mock::passthruFunction( 'esc_url' );
		WP_Mock::passthruFunction( 'esc_url_raw' );
		WP_Mock::userFunction( 'esc_attr' )->andReturnUsing(
			static fn( $value ): string => htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8', false )
		);

		// カードの並び：amazon（1）→ unext（2）
		$this->options[ PlatformConfig::OPTION_KEY ] = array(
			$this->platform( 'unext', 'U-NEXT', 2 )->toArray(),
			$this->platform( 'amazon', 'Amazon', 1 )->toArray(),
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function platform( string $code, string $name, int $order ): PlatformDefinition {
		return new PlatformDefinition( $code, $name, 'manual', $order, true, array( 'generic' ), '見る', '#2563eb', '#ffffff' );
	}

	/**
	 * @param array<string, string> $urls platform code => affiliate_url（無いストアは listing ごと無し）
	 * @param array<string, mixed>  $overrides
	 * @return array<string, mixed>
	 */
	private function product( array $urls, array $overrides = array() ): array {
		$listings = array();
		foreach ( $urls as $code => $url ) {
			$listings[] = array(
				'platform' => $code,
				'enabled'  => true,
				'offers'   => array( array( 'affiliate_url' => $url ) ),
			);
		}
		return array_merge(
			array(
				'id'           => 123,
				'slug'         => 'sample-movie',
				'title'        => 'サンプル作品',
				'status'       => 'publish',
				'stock_status' => 'available',
				'listings'     => $listings,
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed>|null $product
	 */
	private function textLink( ?array $product ): TextLink {
		$repo = $this->createMock( ProductRepositoryInterface::class );
		$repo->method( 'find' )->willReturn( $product );
		return new TextLink( $repo );
	}

	private const LINK = '<p>前の文 <a class="affilicard-link" data-affilicard-product-id="123" href="https://fallback.example/">作品名</a> 後の文</p>';

	public function test_default_uses_the_first_store_in_card_order_with_tracking_attributes(): void {
		$html = $this->textLink(
			$this->product(
				array(
					'unext'  => 'https://unext.example/a',
					'amazon' => 'https://amazon.example/a',
				)
			)
		)->filter( self::LINK );

		$this->assertStringContainsString( 'href="https://amazon.example/a"', $html );
		$this->assertStringContainsString( 'data-affilicard-platform="amazon"', $html );
		$this->assertStringContainsString( 'data-affilicard-product-id="123"', $html );
		$this->assertStringContainsString( 'data-affilicard-product-slug="sample-movie"', $html );
		$this->assertStringContainsString( 'data-affilicard-product-title="サンプル作品"', $html );
		$this->assertStringContainsString( 'rel="nofollow sponsored noopener"', $html );
		$this->assertStringContainsString( 'target="_blank"', $html );
		$this->assertStringContainsString( 'class="affilicard-link"', $html );
		$this->assertStringContainsString( '>作品名</a> 後の文</p>', $html );
		$this->assertStringStartsWith( '<p>前の文 <a ', $html );
	}

	public function test_quoted_greater_than_in_an_attribute_does_not_end_the_tag(): void {
		$link = $this->textLink( $this->product( array( 'amazon' => 'https://amazon.example/a' ) ) );

		$html = $link->filter( '<p><a class="affilicard-link" title="1 > 0" data-affilicard-product-id="123" href="https://fallback.example/">作品名</a></p>' );
		$this->assertStringContainsString( 'href="https://amazon.example/a"', $html );
		$this->assertStringContainsString( 'title="1 &gt; 0"', $html );
		$this->assertMatchesRegularExpression( '#^<p><a [^<]*>作品名</a></p>$#', $html );

		// 引用符の無いふつうのリンクも同じように本文を残す
		$html = $link->filter( '<p><a class=affilicard-link data-affilicard-product-id=123 href=https://fallback.example/>作品名</a></p>' );
		$this->assertStringContainsString( 'href="https://amazon.example/a"', $html );
		$this->assertMatchesRegularExpression( '#^<p><a [^<]*>作品名</a></p>$#', $html );
	}

	public function test_site_setting_prefers_a_store_and_falls_back_in_card_order(): void {
		GeneralSettings::update(
			array(
				'text_link_prefer'   => 'unext',
				'text_link_fallback' => true,
			)
		);

		$both = $this->textLink(
			$this->product(
				array(
					'amazon' => 'https://amazon.example/a',
					'unext'  => 'https://unext.example/a',
				)
			)
		)->filter( self::LINK );
		$this->assertStringContainsString( 'href="https://unext.example/a"', $both );

		$amazon_only = $this->textLink( $this->product( array( 'amazon' => 'https://amazon.example/a' ) ) )->filter( self::LINK );
		$this->assertStringContainsString( 'href="https://amazon.example/a"', $amazon_only );
	}

	public function test_preferred_store_without_fallback_unwraps_when_missing(): void {
		GeneralSettings::update(
			array(
				'text_link_prefer'   => 'unext',
				'text_link_fallback' => false,
			)
		);

		$html = $this->textLink( $this->product( array( 'amazon' => 'https://amazon.example/a' ) ) )->filter( self::LINK );

		$this->assertSame( '<p>前の文 作品名 後の文</p>', $html );
	}

	public function test_per_link_override_wins_over_the_site_setting(): void {
		GeneralSettings::update(
			array(
				'text_link_prefer'   => 'amazon',
				'text_link_fallback' => true,
			)
		);
		$product = $this->product(
			array(
				'amazon' => 'https://amazon.example/a',
				'unext'  => 'https://unext.example/a',
			)
		);

		$prefer_unext = '<a class="affilicard-link" data-affilicard-product-id="123" data-affilicard-prefer="unext" href="#">作品名</a>';
		$this->assertStringContainsString( 'href="https://unext.example/a"', $this->textLink( $product )->filter( $prefer_unext ) );

		// 上書きで fallback が無ければ切り替えない
		$no_unext = $this->product( array( 'amazon' => 'https://amazon.example/a' ) );
		$this->assertSame( '作品名', $this->textLink( $no_unext )->filter( $prefer_unext ) );

		$with_fallback = '<a class="affilicard-link" data-affilicard-product-id="123" data-affilicard-prefer="unext" data-affilicard-fallback="order" href="#">作品名</a>';
		$this->assertStringContainsString( 'href="https://amazon.example/a"', $this->textLink( $no_unext )->filter( $with_fallback ) );
	}

	public function test_unwraps_when_the_product_cannot_be_shown(): void {
		$this->assertSame( '<p>前の文 作品名 後の文</p>', $this->textLink( null )->filter( self::LINK ) );

		$discontinued = $this->product( array( 'amazon' => 'https://amazon.example/a' ), array( 'stock_status' => 'discontinued' ) );
		$this->assertSame( '<p>前の文 作品名 後の文</p>', $this->textLink( $discontinued )->filter( self::LINK ) );

		$draft = $this->product( array( 'amazon' => 'https://amazon.example/a' ), array( 'status' => 'draft' ) );
		$this->assertSame( '<p>前の文 作品名 後の文</p>', $this->textLink( $draft )->filter( self::LINK ) );

		$no_url = $this->product( array( 'amazon' => '' ) );
		$this->assertSame( '<p>前の文 作品名 後の文</p>', $this->textLink( $no_url )->filter( self::LINK ) );
	}

	public function test_leaves_other_links_and_content_without_affilicard_links_alone(): void {
		$link    = $this->textLink( $this->product( array( 'amazon' => 'https://amazon.example/a' ) ) );
		$plain   = '<p><a href="https://example.com/">ふつうのリンク</a></p>';
		$similar = '<p><a class="affilicard-link-x" href="https://example.com/">似た名前</a></p>';

		$this->assertSame( $plain, $link->filter( $plain ) );
		// クラス名が似ているだけのリンクは触らない（同じ本文の affilicard リンクは差し替える）
		$html = $link->filter( $similar . self::LINK );
		$this->assertStringStartsWith( $similar, $html );
		$this->assertStringContainsString( 'href="https://amazon.example/a"', $html );
		$this->assertSame( 123, $link->filter( 123 ) );
	}

	public function test_attributes_are_parsed_and_rebuilt_safely(): void {
		$attrs = TextLink::parseAttributes( '<a class="affilicard-link x" data-affilicard-product-id=\'7\' title="A &amp; B" download href=https://a.example/>' );
		$this->assertSame( 'affilicard-link x', $attrs['class'] );
		$this->assertSame( '7', $attrs['data-affilicard-product-id'] );
		$this->assertSame( 'A & B', $attrs['title'] );
		$this->assertSame( '', $attrs['download'] );
		$this->assertSame( 'https://a.example/', $attrs['href'] );

		$this->assertSame(
			'<a title="&quot;引用&quot; &amp; &lt;タグ&gt;" href="https://a.example/?x=1">',
			TextLink::buildOpenTag(
				array(
					'title'       => '"引用" & <タグ>',
					'href'        => 'https://a.example/?x=1',
					'onclick"bad' => 'x',
				)
			)
		);
	}

	public function test_choose(): void {
		$amazon  = array(
			'platform' => $this->platform( 'amazon', 'Amazon', 1 ),
			'offer'    => array(),
		);
		$unext   = array(
			'platform' => $this->platform( 'unext', 'U-NEXT', 2 ),
			'offer'    => array(),
		);
		$entries = array( $amazon, $unext );

		$this->assertSame( $amazon, TextLink::choose( $entries, '', false ) );
		$this->assertSame( $unext, TextLink::choose( $entries, 'unext', false ) );
		$this->assertSame( $amazon, TextLink::choose( $entries, 'hulu', true ) );
		$this->assertNull( TextLink::choose( $entries, 'hulu', false ) );
		$this->assertNull( TextLink::choose( array(), '', true ) );
	}

	public function test_アフィリエイトリンクにはlink属性affiliateとsponsoredを付ける(): void {
		$html = $this->textLink( $this->product( array( 'amazon' => 'https://amazon.example/a' ) ) )->filter( self::LINK );

		$this->assertStringContainsString( 'data-affilicard-link="affiliate"', $html );
		$this->assertStringContainsString( 'rel="nofollow sponsored noopener"', $html );
	}

	public function test_アフィリエイトの無いサービスの作品ページはsponsoredを付けずlink属性directを付ける(): void {
		$this->options[ PlatformConfig::OPTION_KEY ] = array(
			( new PlatformDefinition( 'netflix', 'Netflix', 'manual', 1, true, array( 'generic' ), '見る', '#e50914', '#ffffff', affiliate: false ) )->toArray(),
		);
		$product                                     = $this->product(
			array(),
			array(
				'listings' => array(
					array(
						'platform' => 'netflix',
						'enabled'  => true,
						'offers'   => array( array( 'regular_url' => 'https://netflix.example/title/1' ) ),
					),
				),
			)
		);

		$html = $this->textLink( $product )->filter( self::LINK );

		$this->assertStringContainsString( 'href="https://netflix.example/title/1"', $html );
		$this->assertStringContainsString( 'data-affilicard-link="direct"', $html );
		$this->assertStringContainsString( 'rel="nofollow noopener"', $html );
		$this->assertStringNotContainsString( 'sponsored', $html );
	}
}
