<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Pricing;

use Affilicard\Pricing\OfferConfirmedDate;
use PHPUnit\Framework\TestCase;

/**
 * 購入リンクの確認日（confirmed_on）。
 */
final class OfferConfirmedDateTest extends TestCase {

	private const TODAY = '2026-12-10';

	/**
	 * @param array<string, mixed> $offer
	 * @return array<string, mixed>
	 */
	private static function listing( array $offer, string $platform = 'u-next' ): array {
		return array(
			'platform' => $platform,
			'offers'   => array( $offer ),
		);
	}

	public function test_実在する日付だけを受け付ける(): void {
		$this->assertSame( '2026-12-10', OfferConfirmedDate::normalise( ' 2026-12-10 ' ) );
		$this->assertSame( '', OfferConfirmedDate::normalise( '2026-02-30' ) );
		$this->assertSame( '', OfferConfirmedDate::normalise( '2026/12/10' ) );
		$this->assertSame( '', OfferConfirmedDate::normalise( array( '2026-12-10' ) ) );
		$this->assertSame( '', OfferConfirmedDate::normalise( null ) );
	}

	public function test_新しい購入リンクには今日を入れる(): void {
		$got = OfferConfirmedDate::stamp(
			array(),
			array( self::listing( array( 'regular_url' => 'https://video.unext.jp/title/SID1' ) ) ),
			self::TODAY
		);

		$this->assertSame( self::TODAY, $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_送られた確認日はそのまま使う(): void {
		$got = OfferConfirmedDate::stamp(
			array(),
			array(
				self::listing(
					array(
						'regular_url'  => 'https://video.unext.jp/title/SID1',
						'confirmed_on' => '2026-11-01',
					)
				),
			),
			self::TODAY
		);

		$this->assertSame( '2026-11-01', $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_URLが同じなら保存前の確認日を引き継ぐ(): void {
		$stored = array(
			self::listing(
				array(
					'external_id'   => 'SID1',
					'regular_url'   => 'https://video.unext.jp/title/SID1',
					'affiliate_url' => 'https://aff.example/1',
					'confirmed_on'  => '2026-11-01',
				)
			),
		);
		$got    = OfferConfirmedDate::stamp(
			$stored,
			array(
				self::listing(
					array(
						'external_id'   => 'SID1',
						'regular_url'   => 'https://video.unext.jp/title/SID1',
						'affiliate_url' => 'https://aff.example/1',
					)
				),
			),
			self::TODAY
		);

		$this->assertSame( '2026-11-01', $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_前後の空白だけ違う身元とURLは同じ購入リンクとして確認日を引き継ぐ(): void {
		$stored = array(
			self::listing(
				array(
					'external_id'  => 'SID1',
					'regular_url'  => 'https://video.unext.jp/title/SID1',
					'confirmed_on' => '2026-10-03',
				)
			),
		);
		$got    = OfferConfirmedDate::stamp(
			$stored,
			array(
				self::listing(
					array(
						'external_id' => ' SID1 ',
						'regular_url' => ' https://video.unext.jp/title/SID1 ',
					)
				),
			),
			self::TODAY
		);

		$this->assertSame( '2026-10-03', $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_アフィリエイトURLを変えたら今日にする(): void {
		$stored = array(
			self::listing(
				array(
					'external_id'   => 'SID1',
					'regular_url'   => 'https://video.unext.jp/title/SID1',
					'affiliate_url' => 'https://aff.example/1',
					'confirmed_on'  => '2026-11-01',
				)
			),
		);
		$got    = OfferConfirmedDate::stamp(
			$stored,
			array(
				self::listing(
					array(
						'external_id'   => 'SID1',
						'regular_url'   => 'https://video.unext.jp/title/SID1',
						'affiliate_url' => 'https://aff.example/2',
					)
				),
			),
			self::TODAY
		);

		$this->assertSame( self::TODAY, $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_保存前と同じ確認日のままURLだけ変えたら今日にする(): void {
		// 編集画面は読み込んだ確認日をそのまま送り返すので、URL を直しただけでも確認日が届く。
		$stored = array(
			self::listing(
				array(
					'external_id'   => 'SID1',
					'regular_url'   => 'https://video.unext.jp/title/SID1',
					'affiliate_url' => 'https://aff.example/1',
					'confirmed_on'  => '2026-11-01',
				)
			),
		);
		$got    = OfferConfirmedDate::stamp(
			$stored,
			array(
				self::listing(
					array(
						'external_id'   => 'SID1',
						'regular_url'   => 'https://video.unext.jp/title/SID1',
						'affiliate_url' => 'https://aff.example/2',
						'confirmed_on'  => '2026-11-01',
					)
				),
			),
			self::TODAY
		);

		$this->assertSame( self::TODAY, $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_URLを変えても確認日を書き換えて送ったらその日を使う(): void {
		$stored = array(
			self::listing(
				array(
					'external_id'   => 'SID1',
					'affiliate_url' => 'https://aff.example/1',
					'confirmed_on'  => '2026-11-01',
				)
			),
		);
		$got    = OfferConfirmedDate::stamp(
			$stored,
			array(
				self::listing(
					array(
						'external_id'   => 'SID1',
						'affiliate_url' => 'https://aff.example/2',
						'confirmed_on'  => '2026-11-20',
					)
				),
			),
			self::TODAY
		);

		$this->assertSame( '2026-11-20', $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_URLが同じなら送られた保存前の確認日をそのまま使う(): void {
		$offer = array(
			'external_id'   => 'SID1',
			'affiliate_url' => 'https://aff.example/1',
			'confirmed_on'  => '2026-11-01',
		);
		$got   = OfferConfirmedDate::stamp( array( self::listing( $offer ) ), array( self::listing( $offer ) ), self::TODAY );

		$this->assertSame( '2026-11-01', $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_確認日の無い既存の購入リンクは触らなければ空のまま(): void {
		$offer = array( 'regular_url' => 'https://video.unext.jp/title/SID1' );
		$got   = OfferConfirmedDate::stamp( array( self::listing( $offer ) ), array( self::listing( $offer ) ), self::TODAY );

		$this->assertArrayNotHasKey( 'confirmed_on', $got[0]['offers'][0] );
	}

	public function test_同じ身元でも別のプラットフォームなら新しい購入リンクとして扱う(): void {
		$offer = array(
			'regular_url'  => 'https://example.com/1',
			'confirmed_on' => '2026-11-01',
		);
		$got   = OfferConfirmedDate::stamp(
			array( self::listing( $offer, 'hulu' ) ),
			array( self::listing( array( 'regular_url' => 'https://example.com/1' ), 'u-next' ) ),
			self::TODAY
		);

		$this->assertSame( self::TODAY, $got[0]['offers'][0]['confirmed_on'] );
	}

	public function test_リンクの無い行とflatなlistingには手を出さない(): void {
		$flat = array(
			'platform'    => 'u-next',
			'regular_url' => 'https://video.unext.jp/title/SID1',
		);
		$got  = OfferConfirmedDate::stamp( array(), array( self::listing( array( 'badge' => 'x' ) ), $flat ), self::TODAY );

		$this->assertArrayNotHasKey( 'confirmed_on', $got[0]['offers'][0] );
		$this->assertSame( $flat, $got[1] );
	}

	public function test_今日が日付でなければ何もしない(): void {
		$incoming = array( self::listing( array( 'regular_url' => 'https://video.unext.jp/title/SID1' ) ) );

		$this->assertSame( $incoming, OfferConfirmedDate::stamp( array(), $incoming, '' ) );
	}
}
