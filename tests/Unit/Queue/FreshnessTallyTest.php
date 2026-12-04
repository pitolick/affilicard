<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Queue;

use Affilicard\Queue\FreshnessTally;
use Affilicard\Queue\PriceFreshnessLog;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class FreshnessTallyTest extends TestCase {

	use InMemoryOptions;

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
	 * @return array<string, array{offers: int, stale: int, unfetched: int}>
	 */
	private static function counts( string $account, int $offers, int $stale, int $unfetched = 0 ): array {
		return array(
			$account => array(
				'offers'    => $offers,
				'stale'     => $stale,
				'unfetched' => $unfetched,
			),
		);
	}

	public function test_分けて走った掃引の数を持ち越し_周回が終わったらaccountごとに記録する(): void {
		$now = 100 * self::HOUR;

		$first = new FreshnessTally();
		$first->begin( 0, $now );
		$first->addProduct( 3, self::counts( 'amazon', 2, 1, 1 ) );
		$first->addProduct( 5, self::counts( 'rakuten', 1, 0 ) );
		$first->finish( false, $now, 5 );

		// 次の呼び出しは別のインスタンス（別のリクエスト）で、カーソルの続きから。
		$second = new FreshnessTally();
		$second->begin( 5, $now );
		$second->addProduct( 8, self::counts( 'amazon', 3, 0, 1 ) );
		$second->finish( true, $now, 0 );

		$amazon = PriceFreshnessLog::days( 'amazon', $now );
		$this->assertSame( 5, $amazon[0]['offers_max'] );
		$this->assertSame( 1, $amazon[0]['stale_max'] );
		$this->assertSame( 2, $amazon[0]['unfetched_max'] );
		// 初めての周回なので、前の周回からの間隔は分からない。
		$this->assertNull( $amazon[0]['max_gap_seconds'] );
		$this->assertSame( 1, PriceFreshnessLog::days( 'rakuten', $now )[0]['offers_max'] );
	}

	public function test_周回の間隔はaccountごとに_そのaccountを前に記録した周回から測る(): void {
		$run  = function ( int $at, array $perAccount ): void {
			$tally = new FreshnessTally();
			$tally->begin( 0, $at );
			$tally->addProduct( 1, $perAccount );
			$tally->finish( true, $at, 0 );
		};
		$both = array_merge( self::counts( 'amazon', 1, 0 ), self::counts( 'rakuten', 1, 0 ) );

		// 初めての周回（前の周回が分からない）は前の日に置き、翌日の行の間隔を見る。
		$run( 22 * self::HOUR, $both );
		// Amazon を数えなかった周回（プラットフォームを無効にした間など）。
		$run( 25 * self::HOUR, self::counts( 'rakuten', 1, 0 ) );
		$run( 28 * self::HOUR, $both );

		// Amazon は 22 時から翌 4 時まで見ていないので、1 時の周回からの 3 時間ではなく 6 時間。
		$this->assertSame( 6 * self::HOUR, PriceFreshnessLog::days( 'amazon', 28 * self::HOUR )[1]['max_gap_seconds'] );
		$this->assertSame( 3 * self::HOUR, PriceFreshnessLog::days( 'rakuten', 28 * self::HOUR )[1]['max_gap_seconds'] );
	}

	public function test_前の版が残したaccount共通の前の周回の時刻は使わない(): void {
		// 前の版は、どの account を数えたかに関わらず前の周回の時刻を 1 つだけ残していた。
		$this->options[ FreshnessTally::OPTION_KEY ] = array(
			'counted_through' => 0,
			'accounts'        => array(),
			'last_pass_at'    => 10 * self::HOUR,
			'next_cursor'     => null,
			'partial'         => false,
		);

		$tally = new FreshnessTally();
		$tally->begin( 0, 13 * self::HOUR );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 13 * self::HOUR, 0 );

		$this->assertNull( PriceFreshnessLog::days( 'amazon', 13 * self::HOUR )[0]['max_gap_seconds'] );
		$this->assertArrayNotHasKey( 'last_pass_at', $this->options[ FreshnessTally::OPTION_KEY ] );
	}

	public function test_間隔は前の周回が始まった時刻から測り_周回が長引いても短く出ない(): void {
		// 1 周目は 0 時に始まり、キューが詰まって 22 時に終わった（先頭の商品は 0 時に読んだ）。
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( false, self::HOUR, 1 );
		$tally = new FreshnessTally();
		$tally->begin( 1, 21 * self::HOUR );
		$tally->addProduct( 2, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 22 * self::HOUR, 0 );

		// 2 周目は翌日の 1 時に始まり、1 時 10 分に終わった。先頭の商品は 25 時間読んでいない。
		$tally = new FreshnessTally();
		$tally->begin( 0, 25 * self::HOUR );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 25 * self::HOUR + 600, 0 );

		$day = PriceFreshnessLog::days( 'amazon', 25 * self::HOUR + 600 )[1];
		// 終わりどうし（22 時 → 翌 1 時 10 分）の 3 時間 10 分ではなく、1 周目の始まりからの 25 時間 10 分。
		$this->assertSame( 25 * self::HOUR + 600, $day['max_gap_seconds'] );
		// 周回ごとの記録には、それぞれの周回の始まりと終わりを残す。
		$this->assertSame(
			array( array( 0, 22 * self::HOUR ), array( 25 * self::HOUR, 25 * self::HOUR + 600 ) ),
			array_map(
				static fn( array $pass ): array => array( $pass['started_at'], $pass['ended_at'] ),
				PriceFreshnessLog::passes( 'amazon', 25 * self::HOUR + 600 )
			)
		);
	}

	public function test_カーソルが0に戻ったら周回の始まりの時刻も作り直す(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, self::HOUR );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( false, self::HOUR, 3 );

		// 巻き戻しでカーソルが 0 に戻り、2 時から先頭を読み直した。
		$tally = new FreshnessTally();
		$tally->begin( 0, 2 * self::HOUR );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 2 * self::HOUR, 0 );

		$this->assertSame( 2 * self::HOUR, PriceFreshnessLog::passes( 'amazon', 2 * self::HOUR )[0]['started_at'] );
		$this->assertSame( array( 'amazon' => 2 * self::HOUR ), $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_start_by_account'] );
	}

	public function test_前の版が始めた周回は始まりの時刻が分からないので記録しない(): void {
		// 前の版が周回の途中まで数えた集計（周回が始まった時刻を持たない）。
		$this->options[ FreshnessTally::OPTION_KEY ] = array(
			'counted_through' => 3,
			'accounts'        => self::counts( 'amazon', 2, 0 ),
			'last_pass_at'    => self::HOUR,
			'next_cursor'     => 3,
			'partial'         => false,
		);

		$tally = new FreshnessTally();
		$tally->begin( 3, 2 * self::HOUR );
		$tally->addProduct( 5, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 3 * self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 3 * self::HOUR ) );
		$this->assertSame( array(), $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_start_by_account'] );
	}

	public function test_後の周回で初めて出てきたaccountは_そのaccountだけ前の周回が分からない(): void {
		$run = function ( int $at, array $perAccount ): void {
			$tally = new FreshnessTally();
			$tally->begin( 0, $at );
			$tally->addProduct( 1, $perAccount );
			$tally->finish( true, $at, 0 );
		};
		$run( 22 * self::HOUR, self::counts( 'amazon', 1, 0 ) );
		$run( 25 * self::HOUR, array_merge( self::counts( 'amazon', 1, 0 ), self::counts( 'rakuten', 1, 0 ) ) );

		$this->assertSame( 3 * self::HOUR, PriceFreshnessLog::days( 'amazon', 25 * self::HOUR )[1]['max_gap_seconds'] );
		$this->assertNull( PriceFreshnessLog::days( 'rakuten', 25 * self::HOUR )[0]['max_gap_seconds'] );
	}

	public function test_巻き戻して読み直した商品は二重に数えない(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 1 ) );
		$tally->addProduct( 5, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 2 );

		// 投入に失敗してカーソルを 2 まで巻き戻した。3・5 はもう数えてある。
		$tally = new FreshnessTally();
		$tally->begin( 2, self::HOUR );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 1 ) );
		$tally->addProduct( 5, self::counts( 'amazon', 1, 1 ) );
		$tally->addProduct( 7, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, self::HOUR, 0 );

		$day = PriceFreshnessLog::days( 'amazon', self::HOUR )[0];
		$this->assertSame( 3, $day['offers_max'] );
		$this->assertSame( 2, $day['stale_max'] );
	}

	public function test_カーソルが0なら途中の集計を捨てて数え直し_前の周回の時刻は残す(): void {
		$this->options[ FreshnessTally::OPTION_KEY ] = array(
			'counted_through'            => 9,
			'accounts'                   => self::counts( 'amazon', 4, 4 ),
			'last_pass_start_by_account' => array( 'amazon' => 10 * self::HOUR ),
		);

		$tally = new FreshnessTally();
		$tally->begin( 0, 13 * self::HOUR );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 13 * self::HOUR, 0 );

		$day = PriceFreshnessLog::days( 'amazon', 13 * self::HOUR )[0];
		$this->assertSame( 1, $day['offers_max'] );
		$this->assertSame( 0, $day['stale_max'] );
		$this->assertSame( 3 * self::HOUR, $day['max_gap_seconds'] );
		$this->assertSame(
			array(
				'counted_through'            => 0,
				'accounts'                   => array(),
				'pass_started_at'            => null,
				'last_pass_start_by_account' => array( 'amazon' => 13 * self::HOUR ),
				'next_cursor'                => null,
				'partial'                    => false,
			),
			$this->options[ FreshnessTally::OPTION_KEY ]
		);
	}

	public function test_記録がOFFの間に終わった周回の時刻は使わず_ONに戻した後の間隔はOFFの期間をまたぐ(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, 7 * self::HOUR );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 7 * self::HOUR, 0 );

		$this->setApiLogSettings( false, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 0, 26 * self::HOUR );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 26 * self::HOUR, 0 );
		$this->assertSame( array( 'amazon' => 7 * self::HOUR ), $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_start_by_account'] );

		$this->setApiLogSettings( true, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 0, 29 * self::HOUR );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 29 * self::HOUR, 0 );

		// 翌日の記録。OFF の間の周回（26 時）からの 3 時間ではなく、前に記録した周回（7 時）からの 22 時間。
		$days = PriceFreshnessLog::days( 'amazon', 29 * self::HOUR );
		$this->assertSame( '1970-01-02', $days[1]['date'] );
		$this->assertSame( 22 * self::HOUR, $days[1]['max_gap_seconds'] );
	}

	public function test_周回が終わったときに記録がOFFなら記録せず時刻も進めない(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 1 );

		// 続きの呼び出しは ON で始まったが、周回が終わる前に OFF にした。
		$tally = new FreshnessTally();
		$tally->begin( 1, self::HOUR );
		$this->setApiLogSettings( false, 7 );
		$tally->finish( true, self::HOUR, 0 );
		$this->setApiLogSettings( true, 7 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', self::HOUR ) );
		$this->assertSame( array(), $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_start_by_account'] );
	}

	public function test_保存の形が崩れていたら空から始める(): void {
		$this->options[ FreshnessTally::OPTION_KEY ] = array(
			'counted_through'            => 'x',
			'accounts'                   => array(
				''     => array( 'offers' => 1 ),
				'dmm'  => 'bad',
				'amzn' => array(
					'offers' => '2',
					'stale'  => -3,
				),
			),
			'last_pass_start_by_account' => array(
				'amzn' => 'never',
				''     => self::HOUR,
				'dmm'  => -5,
			),
			'pass_started_at'            => '1800',
			'next_cursor'                => '4',
			'partial'                    => 'yes',
		);

		$tally = new FreshnessTally();
		$tally->begin( 4, self::HOUR );
		$tally->finish( true, self::HOUR, 0 );

		$this->assertSame( 2, PriceFreshnessLog::days( 'amzn', self::HOUR )[0]['offers_max'] );
		$this->assertSame( 0, PriceFreshnessLog::days( 'amzn', self::HOUR )[0]['stale_max'] );
		$this->assertNull( PriceFreshnessLog::days( 'amzn', self::HOUR )[0]['max_gap_seconds'] );
		$this->assertSame( array(), PriceFreshnessLog::days( 'dmm', self::HOUR ) );
	}

	public function test_前回の続きでない位置から始めた周回は記録せず_次の周回の間隔は分からないとする(): void {
		// 周回の途中（カーソル 7）でこのクラスを入れた更新。7 より手前の鮮度切れは数えていない。
		$tally = new FreshnessTally();
		$tally->begin( 7, 10 * self::HOUR );
		$tally->addProduct( 9, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 10 * self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 10 * self::HOUR ) );

		// 次の周回は先頭から数えるので記録する。
		$tally = new FreshnessTally();
		$tally->begin( 0, 13 * self::HOUR );
		$tally->addProduct( 3, self::counts( 'amazon', 2, 1 ) );
		$tally->finish( true, 13 * self::HOUR, 0 );

		$day = PriceFreshnessLog::days( 'amazon', 13 * self::HOUR )[0];
		$this->assertSame( 1, $day['stale_max'] );
		// 途中から数えた周回は記録していないので、その前の周回は分からない。
		$this->assertNull( $day['max_gap_seconds'] );
	}

	public function test_保存した続きの位置とカーソルが食い違ったら_その周回は記録しない(): void {
		// 古い版へ戻している間に掃引が進み、カーソルは集計の続きの位置（5）から 40 へ動いていた。
		$this->options[ FreshnessTally::OPTION_KEY ] = array(
			'counted_through'            => 5,
			'accounts'                   => self::counts( 'amazon', 2, 0 ),
			'last_pass_start_by_account' => array( 'amazon' => self::HOUR ),
			'next_cursor'                => 5,
			'partial'                    => false,
		);

		$tally = new FreshnessTally();
		$tally->begin( 40, 2 * self::HOUR );
		$tally->addProduct( 41, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 2 * self::HOUR, 41 );

		// 別のリクエストで続きを読み、周回を終える。途中の印は持ち越す。
		$tally = new FreshnessTally();
		$tally->begin( 41, 3 * self::HOUR );
		$tally->finish( true, 3 * self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 3 * self::HOUR ) );
		// 古い版へ戻していた間のことは分からないので、前の周回の時刻（1 時）も使わない。
		$this->assertSame( array(), $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_start_by_account'] );
	}

	public function test_別のワーカーが書いた集計を読み直す(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 3 );

		// このリクエストのキャッシュには上の値が残っている。別のワーカーが続きを数えて保存した。
		$this->options[ FreshnessTally::OPTION_KEY ] = array_merge(
			$this->options[ FreshnessTally::OPTION_KEY ],
			array(
				'counted_through' => 8,
				'accounts'        => self::counts( 'amazon', 4, 2 ),
				'next_cursor'     => 8,
			)
		);

		$tally = new FreshnessTally();
		$tally->begin( 8, self::HOUR );
		$tally->finish( true, self::HOUR, 0 );

		$this->assertSame( 2, PriceFreshnessLog::days( 'amazon', self::HOUR )[0]['stale_max'] );
	}

	public function test_記録がOFFの間に始まった呼び出しを含む周回は記録しない(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 3 );

		// 周回の途中で OFF にした。この間に数えた件数を、ON に戻した後の記録に入れない。
		$this->setApiLogSettings( false, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 3, self::HOUR );
		$tally->addProduct( 7, self::counts( 'amazon', 5, 5 ) );
		$tally->finish( false, self::HOUR, 7 );

		$this->setApiLogSettings( true, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 7, 2 * self::HOUR );
		$tally->finish( true, 2 * self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 2 * self::HOUR ) );

		// 次の先頭からの周回は記録する。前に記録した周回は無いので、間隔は分からない。
		$tally = new FreshnessTally();
		$tally->begin( 0, 5 * self::HOUR );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 5 * self::HOUR, 0 );
		$day = PriceFreshnessLog::days( 'amazon', 5 * self::HOUR )[0];
		$this->assertSame( 1, $day['offers_max'] );
		$this->assertNull( $day['max_gap_seconds'] );
	}

	public function test_別のリクエストで周回の途中にOFFにしたら_読み直して記録しない(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 1 );

		// このワーカーは ON を読んで覚えている。別のリクエストで OFF にした後に周回が終わる。
		$tally = new FreshnessTally();
		$tally->begin( 1, self::HOUR );
		$this->setApiLogSettingsFromAnotherWorker( false, 7 );
		$tally->finish( true, self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', self::HOUR ) );
		$this->assertSame( array(), $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_start_by_account'] );
	}

	public function test_別のリクエストでOFFにした後に始まった呼び出しを含む周回は_読み直して記録しない(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 1 );

		// 別のリクエストで OFF にし、この呼び出しの間に ON に戻した（どちらもこのワーカーのキャッシュには入らない）。
		$this->setApiLogSettingsFromAnotherWorker( false, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 1, self::HOUR );
		$this->setApiLogSettingsFromAnotherWorker( true, 7 );
		$tally->finish( true, self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', self::HOUR ) );
	}
}
