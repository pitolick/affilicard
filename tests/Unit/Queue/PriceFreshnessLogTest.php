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
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 10, 0, 2 ), $base + self::HOUR, $base + self::HOUR, $base - 2 * self::HOUR );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 12, 3 ), $base + 5 * self::HOUR, $base + 5 * self::HOUR, $base + self::HOUR );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 11, 1, 1 ), $base + 6 * self::HOUR, $base + 6 * self::HOUR, $base + 5 * self::HOUR );

		$this->assertSame(
			array(
				array(
					'date'            => '1970-01-11',
					'passes'          => 3,
					'offers_max'      => 12,
					'stale_max'       => 3,
					'unfetched_max'   => 2,
					'max_gap_seconds' => 4 * self::HOUR,
					'last_pass_at'    => $base + 6 * self::HOUR,
				),
			),
			PriceFreshnessLog::days( 'amazon', $base + 6 * self::HOUR )
		);
	}

	public function test_間隔は前の周回が始まった時刻から_この周回が終わるまでで測る(): void {
		$base = 10 * self::DAY;
		// 4 時に始まった前の周回から、9 時に始まり 10 時に終わったこの周回まで。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + 10 * self::HOUR, $base + 9 * self::HOUR, $base + 4 * self::HOUR );

		$this->assertSame( 6 * self::HOUR, PriceFreshnessLog::days( 'amazon', $base + 10 * self::HOUR )[0]['max_gap_seconds'] );
	}

	public function test_周回ごとに始まり_終わり_数を終わった順に残す(): void {
		$base = 10 * self::DAY;
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2800, 28, 10 ), $base + 2 * self::HOUR, $base + self::HOUR, null );
		// 終わった時刻が前後して届いても、終わった順に並べる。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2800, 0 ), $base + 5 * self::HOUR, $base + 4 * self::HOUR, $base + self::HOUR );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2790, 1 ), $base + 3 * self::HOUR, $base + 2 * self::HOUR + 1800, $base + self::HOUR );

		$this->assertSame(
			array(
				array(
					'started_at' => $base + self::HOUR,
					'ended_at'   => $base + 2 * self::HOUR,
					'offers'     => 2800,
					'stale'      => 28,
					'unfetched'  => 10,
				),
				array(
					'started_at' => $base + 2 * self::HOUR + 1800,
					'ended_at'   => $base + 3 * self::HOUR,
					'offers'     => 2790,
					'stale'      => 1,
					'unfetched'  => 0,
				),
				array(
					'started_at' => $base + 4 * self::HOUR,
					'ended_at'   => $base + 5 * self::HOUR,
					'offers'     => 2800,
					'stale'      => 0,
					'unfetched'  => 0,
				),
			),
			PriceFreshnessLog::passes( 'amazon', $base + 5 * self::HOUR )
		);
	}

	public function test_同じ周回をもう一度記録したら後の方で置き換える(): void {
		$base = 10 * self::DAY;
		// 記録した後、集計を保存する前にプロセスが止まり、次の呼び出しが同じ周回（始まりが同じ）を終えた。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 10, 1 ), $base + self::HOUR, $base, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 10, 2 ), $base + self::HOUR + 60, $base, null );

		$passes = PriceFreshnessLog::passes( 'amazon', $base + self::HOUR + 60 );
		$this->assertCount( 1, $passes );
		$this->assertSame( 2, $passes[0]['stale'] );
		$this->assertSame( $base + self::HOUR + 60, $passes[0]['ended_at'] );
	}

	public function test_終わった時刻が前後して届いた周回を記録し直しても_末尾でなくても置き換える(): void {
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 7200, 3600, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 18000, 14400, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 10800, 9000, null );
		// 9000 に始まった周回をもう一度記録した。並べ替えた後は末尾ではない。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 1 ), 10860, 9000, null );

		$passes = PriceFreshnessLog::passes( 'amazon', 18000 );
		$this->assertSame( array( 3600, 9000, 14400 ), array_column( $passes, 'started_at' ) );
		$this->assertSame( 10860, $passes[1]['ended_at'] );
		$this->assertSame( 1, $passes[1]['stale'] );
	}

	public function test_崩れた数は_未取得は購入リンク以下_鮮度切れは未取得を除いた購入リンク以下にそろえる(): void {
		$base = 10 * self::DAY;
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 5, 9, 2 ), $base, $base, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 3, 1, 9 ), $base + self::HOUR, $base + self::HOUR, $base );

		$passes = PriceFreshnessLog::passes( 'amazon', $base + self::HOUR );
		$this->assertSame( array( 5, 3, 2 ), array( $passes[0]['offers'], $passes[0]['stale'], $passes[0]['unfetched'] ) );
		$this->assertSame( array( 3, 0, 3 ), array( $passes[1]['offers'], $passes[1]['stale'], $passes[1]['unfetched'] ) );
	}

	public function test_残す日数より古い周回は捨て_上限を超えたら古い順に捨てる(): void {
		$this->setApiLogSettings( true, 2 );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 0, 0, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), self::DAY, self::DAY, 0 );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 2 * self::DAY, 2 * self::DAY, self::DAY );
		// 2 日ぶん（今日と前日）だけ残す。
		$this->assertSame( array( self::DAY, 2 * self::DAY ), array_column( PriceFreshnessLog::passes( 'amazon', 2 * self::DAY ), 'ended_at' ) );

		// 上限ちょうどの周回が残っているところへ 1 周足した。古い方から捨て、残りは途中が抜けずに連続する。
		$start = 3 * self::DAY;
		$this->options[ PriceFreshnessLog::PASSES_OPTION_PREFIX . 'cap' ] = array_map(
			static fn( int $i ): array => array( $start + $i, $start + $i + 1, 1, 0, 0 ),
			range( 0, PriceFreshnessLog::MAX_PASSES - 1 )
		);
		PriceFreshnessLog::recordPass( 'cap', self::counts( 1, 0 ), $start + PriceFreshnessLog::MAX_PASSES + 1, $start + PriceFreshnessLog::MAX_PASSES, null );
		$ended = array_column( PriceFreshnessLog::passes( 'cap', $start + PriceFreshnessLog::MAX_PASSES + 1 ), 'ended_at' );
		$this->assertCount( PriceFreshnessLog::MAX_PASSES, $ended );
		$this->assertSame( $start + 2, $ended[0] );
		$this->assertSame( $start + PriceFreshnessLog::MAX_PASSES + 1, $ended[ PriceFreshnessLog::MAX_PASSES - 1 ] );
	}

	public function test_形の崩れた周回は読み飛ばす(): void {
		$this->options[ PriceFreshnessLog::PASSES_OPTION_PREFIX . 'amazon' ] = array(
			array( 100, 200, 10, 1, 0 ),
			array( 300, 250, 10, 1, 0 ),
			array( 'x', 400, 10, 1, 0 ),
			array( 500, 600, 10 ),
			'not-an-array',
			array( 700, 800, '7', -1, 0 ),
			// 整数でない数（小数・小数の文字列）は、整数に丸めずに読み飛ばす。
			array( 900, 1000, 1.5, 0, 0 ),
			array( 900, 1000, 10, '0.5', 0 ),
		);

		$this->assertSame(
			array(
				array(
					'started_at' => 100,
					'ended_at'   => 200,
					'offers'     => 10,
					'stale'      => 1,
					'unfetched'  => 0,
				),
				array(
					'started_at' => 700,
					'ended_at'   => 800,
					'offers'     => 7,
					'stale'      => 0,
					'unfetched'  => 0,
				),
			),
			PriceFreshnessLog::passes( 'amazon', 800 )
		);
	}

	public function test_記録がOFFなら周回ごとの記録も書かず_pruneとdeleteは両方を扱う(): void {
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 0, 0, null );
		$this->setApiLogSettings( false, 7 );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), self::DAY, self::DAY, 0 );
		$this->assertCount( 1, PriceFreshnessLog::passes( 'amazon', self::DAY ) );

		$this->setApiLogSettings( true, 1 );
		PriceFreshnessLog::prune( 'amazon', 3 * self::DAY );
		$this->assertSame( array(), $this->options[ PriceFreshnessLog::PASSES_OPTION_PREFIX . 'amazon' ] );

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 3 * self::DAY, 3 * self::DAY, null );
		PriceFreshnessLog::delete( 'amazon' );
		$this->assertArrayNotHasKey( PriceFreshnessLog::PASSES_OPTION_PREFIX . 'amazon', $this->options );
		$this->assertArrayNotHasKey( PriceFreshnessLog::OPTION_PREFIX . 'amazon', $this->options );
	}

	public function test_周回ごとの記録も書く前に読み直し_別のプロセスで消した周回を書き戻さない(): void {
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 3, 1 ), self::DAY, self::DAY, null );

		// 別のプロセスで「記録を消す」を押した。このプロセスのキャッシュには消す前の記録が残っている。
		unset( $this->options[ PriceFreshnessLog::PASSES_OPTION_PREFIX . 'amazon' ] );

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2, 0 ), 3 * self::DAY, 3 * self::DAY, null );

		$this->assertSame( array( 3 * self::DAY ), array_column( PriceFreshnessLog::passes( 'amazon', 3 * self::DAY ), 'ended_at' ) );
	}

	public function test_前の周回が分からない周回があった日は間隔をnullにする(): void {
		$base = 10 * self::DAY;
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + self::HOUR, $base + self::HOUR, $base );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + 2 * self::HOUR, $base + 2 * self::HOUR, null );
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + 3 * self::HOUR, $base + 3 * self::HOUR, $base + 2 * self::HOUR );
		// 翌日は前の周回が分かるので、その日の間隔を出す。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $base + self::DAY + self::HOUR, $base + self::DAY + self::HOUR, $base + 3 * self::HOUR );

		$days = PriceFreshnessLog::days( 'amazon', $base + self::DAY + self::HOUR );
		$this->assertNull( $days[0]['max_gap_seconds'] );
		$this->assertSame( 22 * self::HOUR, $days[1]['max_gap_seconds'] );
	}

	public function test_日付はサイトのタイムゾーンで区切る(): void {
		$this->setSiteTimezone( 'Asia/Tokyo' );
		// UTC の 1970-01-10 16:00 は、東京の 1970-01-11 01:00。
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 9 * self::DAY + 16 * self::HOUR, 9 * self::DAY + 16 * self::HOUR, null );

		$this->assertSame( '1970-01-11', PriceFreshnessLog::days( 'amazon', 9 * self::DAY + 16 * self::HOUR )[0]['date'] );
	}

	public function test_記録がOFFなら書かず_今ある記録は消さない(): void {
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), 0, 0, null );
		$this->setApiLogSettings( false, 7 );

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 5, 5 ), self::DAY, self::DAY, 0 );

		$this->assertCount( 1, PriceFreshnessLog::days( 'amazon', self::DAY ) );
		$this->assertSame( 0, PriceFreshnessLog::days( 'amazon', self::DAY )[0]['stale_max'] );
	}

	public function test_残す日数より古い日は書くときと読むときに外し_pruneとdeleteで保存からも消す(): void {
		$this->setApiLogSettings( true, 3 );
		foreach ( array( 0, 1, 2, 3 ) as $day ) {
			PriceFreshnessLog::recordPass( 'amazon', self::counts( 1, 0 ), $day * self::DAY, $day * self::DAY, null );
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
					'max_gap_seconds' => null,
					'last_pass_at'    => 90000,
				),
			),
			PriceFreshnessLog::days( 'amazon', 3 * self::DAY )
		);
	}

	public function test_書く前に読み直し_別のプロセスで消した記録を書き戻さない(): void {
		PriceFreshnessLog::recordPass( 'amazon', self::counts( 3, 1 ), self::DAY, self::DAY, null );

		// 別のプロセスで「記録を消す」を押した。このプロセスのキャッシュには消す前の記録が残っている。
		unset( $this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] );

		PriceFreshnessLog::recordPass( 'amazon', self::counts( 2, 0 ), 3 * self::DAY, 3 * self::DAY, null );

		$this->assertSame( array( '1970-01-04' ), array_keys( $this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] ) );
	}
}
