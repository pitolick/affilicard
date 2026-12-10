<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Renderer;

use Affilicard\Platform\PlatformDefinition;
use Affilicard\Renderer\CardRenderer;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * プラットフォームの注意文（cardNote）をカードの注記に出す。
 */
final class CardRendererPlatformNoteTest extends TestCase {

	private const NOTE = '本ページの情報は{date}時点のものです。最新の配信状況はU-NEXTサイトにてご確認ください。';

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction( 'esc_html' )->andReturnUsing( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		WP_Mock::passthruFunction( 'esc_attr' );
		WP_Mock::passthruFunction( 'esc_url' );
		WP_Mock::passthruFunction( 'esc_url_raw' );
		WP_Mock::passthruFunction( 'esc_html__' );
		WP_Mock::passthruFunction( 'wp_kses_post' );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_hex_color', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_date' )->andReturnUsing(
			static fn( $format, $timestamp = null ) => gmdate( (string) $format, (int) ( $timestamp ?? time() ) )
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** @return list<PlatformDefinition> */
	private static function platforms( string $note = self::NOTE ): array {
		return array(
			new PlatformDefinition( 'u-next', 'U-NEXT', 'manual', 1, true, array( 'vod' ), 'U-NEXTで見る', '#000000', '#ffffff', cardNote: $note ),
			new PlatformDefinition( 'hulu', 'Hulu', 'manual', 2, true, array( 'vod' ), 'Huluで見る', '#1ce783', '#000000' ),
		);
	}

	/**
	 * @param array<string, list<array<string, mixed>>> $offersByPlatform
	 * @return array<string, mixed>
	 */
	private static function product( array $offersByPlatform, string $modified = '2026-12-01 10:00:00', string $stock = 'available', bool $enabled = true ): array {
		$listings = array();
		foreach ( $offersByPlatform as $platform => $offers ) {
			$listings[] = array(
				'platform' => $platform,
				'enabled'  => $enabled,
				'offers'   => $offers,
			);
		}
		return array(
			'id'           => 1,
			'title'        => '作品',
			'content'      => '',
			'stock_status' => $stock,
			'extras'       => array(),
			'modified'     => $modified,
			'listings'     => $listings,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function offer( string $id, string $confirmed = '', string $variant = '' ): array {
		return array(
			'external_id'   => $id,
			'regular_url'   => 'https://video.unext.jp/title/' . $id,
			'affiliate_url' => 'https://aff.example/' . $id,
			'variant_label' => $variant,
			'confirmed_on'  => $confirmed,
		);
	}

	public function test_U_NEXTを出すカードに確認日の年月で注意文を出す(): void {
		$html = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1', '2026-12-10' ) ) ) ),
			self::platforms()
		);

		$this->assertStringContainsString(
			'<li class="affilicard-card__note affilicard-card__platform-note">本ページの情報は2026年12月時点のものです。最新の配信状況はU-NEXTサイトにてご確認ください。</li>',
			$html
		);
		$this->assertStringContainsString( 'affilicard-card__notes', $html );
	}

	public function test_複数の購入リンクではいちばん古い確認日を使い_注意文は1回だけ出す(): void {
		$html = ( new CardRenderer() )->render(
			self::product(
				array(
					'u-next' => array(
						self::offer( 'SID1', '2026-12-10', '字幕版' ),
						self::offer( 'SID2', '2026-10-03', '吹替版' ),
					),
				)
			),
			self::platforms()
		);

		$this->assertStringContainsString( '2026年10月時点', $html );
		$this->assertStringNotContainsString( '2026年12月時点', $html );
		$this->assertSame( 1, substr_count( $html, 'affilicard-card__platform-note' ) );
	}

	public function test_確認日が無ければ商品の更新日を使う(): void {
		$html = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1' ) ) ), '2026-09-30 23:00:00' ),
			self::platforms()
		);

		$this->assertStringContainsString( '2026年9月時点', $html );
	}

	public function test_確認日の無い購入リンクが混ざれば商品の更新日も比べて古い方を使う(): void {
		$html = ( new CardRenderer() )->render(
			self::product(
				array(
					'u-next' => array(
						self::offer( 'SID1', '2026-12-10', '字幕版' ),
						self::offer( 'SID2', '', '吹替版' ),
					),
				),
				'2026-08-15 09:00:00'
			),
			self::platforms()
		);

		$this->assertStringContainsString( '2026年8月時点', $html );
	}

	public function test_時点の分からない購入リンクが混ざればdateを含む注意文は出さない(): void {
		$html = ( new CardRenderer() )->render(
			self::product(
				array(
					'u-next' => array(
						self::offer( 'SID1', '2026-12-10', '字幕版' ),
						self::offer( 'SID2', 'not-a-date', '吹替版' ),
					),
				),
				''
			),
			self::platforms()
		);

		$this->assertStringNotContainsString( 'affilicard-card__platform-note', $html );
	}

	public function test_注意文はエスケープして出す(): void {
		$html = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1', '2026-12-10' ) ) ) ),
			self::platforms( 'A & B "<x>" {date}' )
		);

		$this->assertStringContainsString( '>A &amp; B &quot;&lt;x&gt;&quot; 2026年12月</li>', $html );
	}

	public function test_日付がどこにも無ければdateを含む注意文は出さない(): void {
		$html = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1' ) ) ), '' ),
			self::platforms()
		);

		$this->assertStringNotContainsString( 'affilicard-card__platform-note', $html );
	}

	public function test_dateを含まない注意文は日付が無くても出す(): void {
		$html = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1' ) ) ), '' ),
			self::platforms( '配信状況はU-NEXTでご確認ください。' )
		);

		$this->assertStringContainsString( '>配信状況はU-NEXTでご確認ください。</li>', $html );
	}

	public function test_注意文の無いプラットフォームだけのカードには出さない(): void {
		$html = ( new CardRenderer() )->render(
			self::product( array( 'hulu' => array( self::offer( 'h1', '2026-12-10' ) ) ) ),
			self::platforms()
		);

		$this->assertStringNotContainsString( 'affilicard-card__platform-note', $html );
		$this->assertStringNotContainsString( 'affilicard-card__notes', $html );
	}

	public function test_購入リンクを出さないカードには出さない(): void {
		$disabled = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1', '2026-12-10' ) ) ), enabled: false ),
			self::platforms()
		);
		$hidden   = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1', '2026-12-10' ) ) ) ),
			self::platforms(),
			array( 'hide_platforms' => array( 'u-next' ) )
		);
		$soldOut  = ( new CardRenderer() )->render(
			self::product( array( 'u-next' => array( self::offer( 'SID1', '2026-12-10' ) ) ), stock: 'discontinued' ),
			self::platforms()
		);

		$this->assertStringNotContainsString( 'affilicard-card__platform-note', $disabled );
		$this->assertStringNotContainsString( 'affilicard-card__platform-note', $hidden );
		$this->assertStringNotContainsString( 'affilicard-card__platform-note', $soldOut );
	}
}
