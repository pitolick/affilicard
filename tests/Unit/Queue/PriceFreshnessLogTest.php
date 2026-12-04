<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Queue;

use Affilicard\Queue\PriceFreshnessLog;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class PriceFreshnessLogTest extends TestCase {

	use InMemoryOptions;

	private const DAY  = 86400;
	private const HOUR = 3600;

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$this->stubOptions();
	}

	public function tearDown(): void {
		$this->tearDownStoredAccounts();
		WP_Mock::tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * @return array{offers: int, stale: int, unfetched: int}
	 */
	private static function counts( int $offers, int $stale, int $unfetched = 0 ): array {
		return array(
			'offers'    => $offers,
			'stale'     => $stale,
			'unfetched' => $unfetched,
		);
	}

	public function test_同じ日の周回は回数を足し_数と間隔は最大を残す(): void {
		$base = 10 * self::DAY;
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 10, 0, 2 ), $base + self::HOUR, $base - 2 * self::HOUR );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 12, 3 ), $base + 5 * self::HOUR, $base + self::HOUR );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 11, 1, 1 ), $base + 6 * self::HOUR, $base + 5 * self::HOUR );

		$this->assertSame(
			array(
				array(
					'date'            => '1970-01-11',
					'passes'          => 3,
					'offers_max'      => 12,
					'stale_max'       => 3,
					'unfetched_max'   => 2,
					// 割合が最も高いのは 2 周目（3 / 12）。1 周目は 0 / 8、3 周目は 1 / 10。
					'worst_stale'     => 3,
					'worst_attempted' => 12,
					'max_gap_seconds' => 4 * self::HOUR,
					'last_pass_at'    => $base + 6 * self::HOUR,
				),
			),
			PriceFreshnessLog::days( 'amazon', $base + 6 * self::HOUR )
		);
	}

	public function test_鮮度切れの割合は周回ごとに出し_最も高い周回の数を残す(): void {
		$base = 10 * self::DAY;
		// 最大どうし（28 / 2800 = 1%）ではなく、同じ周回の数（28 / 2790）で比べる。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2790, 28 ), $base + self::HOUR, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2800, 0 ), $base + 4 * self::HOUR, $base + self::HOUR );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2800, 20, 100 ), $base + 7 * self::HOUR, $base + 4 * self::HOUR );

		$day = PriceFreshnessLog::days( 'amazon', $base + 7 * self::HOUR )[0];
		$this->assertSame( 2800, $day['offers_max'] );
		$this->assertSame( 28, $day['stale_max'] );
		$this->assertSame( 28, $day['worst_stale'] );
		$this->assertSame( 2790, $day['worst_attempted'] );
	}

	public function test_一度も取得を試していない購入リンクは割合の分母に入れない(): void {
		$base = 10 * self::DAY;
		// 取得を試した 100 件のうち 2 件が鮮度切れ（2%）。未取得の 100 件で薄めない。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 200, 2, 100 ), $base, null );
		// 同じ割合の周回が後から来ても、先に残した周回のまま。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 50, 1 ), $base + self::HOUR, $base );

		$day = PriceFreshnessLog::days( 'amazon', $base + self::HOUR )[0];
		$this->assertSame( 2, $day['worst_stale'] );
		$this->assertSame( 100, $day['worst_attempted'] );
	}

	public function test_取得を試した購入リンクが無い周回は割合が無く_有る周回が来たらそちらを残す(): void {
		$base = 10 * self::DAY;
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 5, 0, 5 ), $base, null );
		$this->assertSame( 0, PriceFreshnessLog::days( 'amazon', $base )[0]['worst_attempted'] );
		$this->assertSame( 0, PriceFreshnessLog::days( 'amazon', $base )[0]['worst_stale'] );

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 5, 0, 1 ), $base + self::HOUR, $base );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 0, 0 ), $base + 2 * self::HOUR, $base + self::HOUR );

		$day = PriceFreshnessLog::days( 'amazon', $base + 2 * self::HOUR )[0];
		$this->assertSame( 0, $day['worst_stale'] );
		$this->assertSame( 4, $day['worst_attempted'] );
	}

	public function test_割合の数を持たない前の版の行に足した日は_その日の割合を分からないとする(): void {
		$base = 10 * self::DAY;
		// 前の版が同じ日に書いた行（割合の数が無い）。その周回の割合は分からない。
		$this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] = array(
			'1970-01-11' => array(
				'passes'          => 1,
				'offers_max'      => 10,
				'stale_max'       => 5,
				'unfetched_max'   => 0,
				'max_gap_seconds' => null,
				'last_pass_at'    => $base,
			),
		);

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 10, 0 ), $base + self::HOUR, $base );

		$day = PriceFreshnessLog::days( 'amazon', $base + self::HOUR )[0];
		$this->assertSame( 2, $day['passes'] );
		$this->assertNull( $day['worst_stale'] );
		$this->assertNull( $day['worst_attempted'] );
	}

	public function test_前の周回が分からない周回があった日は間隔をnullにする(): void {
		$base = 10 * self::DAY;
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + self::HOUR, $base );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + 2 * self::HOUR, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + 3 * self::HOUR, $base + 2 * self::HOUR );
		// 翌日は前の周回が分かるので、その日の間隔を出す。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + self::DAY + self::HOUR, $base + 3 * self::HOUR );

		$days = PriceFreshnessLog::days( 'amazon', $base + self::DAY + self::HOUR );
		$this->assertNull( $days[0]['max_gap_seconds'] );
		$this->assertSame( 22 * self::HOUR, $days[1]['max_gap_seconds'] );
	}

	public function test_日付はサイトのタイムゾーンで区切る(): void {
		$this->setSiteTimezone( 'Asia/Tokyo' );
		// UTC の 1970-01-10 16:00 は、東京の 1970-01-11 01:00。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 9 * self::DAY + 16 * self::HOUR, null );

		$this->assertSame( '1970-01-11', PriceFreshnessLog::days( 'amazon', 9 * self::DAY + 16 * self::HOUR )[0]['date'] );
	}

	public function test_記録がOFFなら書かず_今ある記録は消さない(): void {
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 0, null );
		$this->setApiLogSettings( false, 7 );

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 5, 5 ), self::DAY, 0 );

		$this->assertCount( 1, PriceFreshnessLog::days( 'amazon', self::DAY ) );
		$this->assertSame( 0, PriceFreshnessLog::days( 'amazon', self::DAY )[0]['stale_max'] );
	}

	public function test_残す日数より古い日は書くときと読むときに外し_pruneとdeleteで保存からも消す(): void {
		$this->setApiLogSettings( true, 3 );
		foreach ( array( 0, 1, 2, 3 ) as $day ) {
			PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $day * self::DAY, null );
		}
		$this->assertSame( array( '1970-01-02', '1970-01-03', '1970-01-04' ), array_column( PriceFreshnessLog::days( 'amazon', 3 * self::DAY ), 'date' ) );

		$this->setApiLogSettings( true, 1 );
		$this->assertSame( array( '1970-01-04' ), array_column( PriceFreshnessLog::days( 'amazon', 3 * self::DAY ), 'date' ) );
		PriceFreshnessLog::prune( 'amazon', 3 * self::DAY );
		$this->assertSame( array( '1970-01-04' ), array_keys( $this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] ) );

		PriceFreshnessLog::delete( 'amazon' );
		$this->assertArrayNotHasKey( PriceFreshnessLog::OPTION_PREFIX . 'amazon', $this->options );
	}

	public function test_保存の形が崩れた日は読み飛ばす(): void {
		$this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] = array(
			'1970-01-02' => array(
				'passes'          => 2,
				'offers_max'      => '7',
				'stale_max'       => -1,
				'max_gap_seconds' => 'abc',
				'last_pass_at'    => 90000,
			),
			'1970-01-03' => array( 'passes' => 0 ),
			'bad-date'   => array( 'passes' => 1 ),
			'1970-01-04' => 'not-an-array',
		);

		$this->assertSame(
			array(
				array(
					'date'            => '1970-01-02',
					'passes'          => 2,
					'offers_max'      => 7,
					'stale_max'       => 0,
					'unfetched_max'   => 0,
					// 割合の数を持たない行（前の版で書いた行など）は分からないとする。
					'worst_stale'     => null,
					'worst_attempted' => null,
					'max_gap_seconds' => null,
					'last_pass_at'    => 90000,
				),
			),
			PriceFreshnessLog::days( 'amazon', 3 * self::DAY )
		);
	}

	public function test_書く前に読み直し_別のプロセスで消した記録を書き戻さない(): void {
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 3, 1 ), self::DAY, null );

		// 別のプロセスで「記録を消す」を押した。このプロセスのキャッシュには消す前の記録が残っている。
		unset( $this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] );

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2, 0 ), 3 * self::DAY, null );

		$this->assertSame( array( '1970-01-04' ), array_keys( $this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] ) );
	}
}
