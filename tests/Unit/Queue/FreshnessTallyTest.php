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
		$first->begin( 0 );
		$first->addProduct( 3, self::counts( 'amazon', 2, 1, 1 ) );
		$first->addProduct( 5, self::counts( 'rakuten', 1, 0 ) );
		$first->finish( false, $now, 5 );

		// 次の呼び出しは別のインスタンス（別のリクエスト）で、カーソルの続きから。
		$second = new FreshnessTally();
		$second->begin( 5 );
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

	public function test_巻き戻して読み直した商品は二重に数えない(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 1 ) );
		$tally->addProduct( 5, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 2 );

		// 投入に失敗してカーソルを 2 まで巻き戻した。3・5 はもう数えてある。
		$tally = new FreshnessTally();
		$tally->begin( 2 );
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
			'counted_through' => 9,
			'accounts'        => self::counts( 'amazon', 4, 4 ),
			'last_pass_at'    => 10 * self::HOUR,
		);

		$tally = new FreshnessTally();
		$tally->begin( 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 13 * self::HOUR, 0 );

		$day = PriceFreshnessLog::days( 'amazon', 13 * self::HOUR )[0];
		$this->assertSame( 1, $day['offers_max'] );
		$this->assertSame( 0, $day['stale_max'] );
		$this->assertSame( 3 * self::HOUR, $day['max_gap_seconds'] );
		$this->assertSame(
			array(
				'counted_through' => 0,
				'accounts'        => array(),
				'last_pass_at'    => 13 * self::HOUR,
				'next_cursor'     => null,
				'partial'         => false,
			),
			$this->options[ FreshnessTally::OPTION_KEY ]
		);
	}

	public function test_記録がOFFでも周回の時刻は進め_ONに戻した後の間隔を小さく見せない(): void {
		$this->setApiLogSettings( false, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 0 );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 10 * self::HOUR, 0 );
		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 10 * self::HOUR ) );

		$this->setApiLogSettings( true, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 0 );
		$tally->addProduct( 1, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 13 * self::HOUR, 0 );

		$this->assertSame( 3 * self::HOUR, PriceFreshnessLog::days( 'amazon', 13 * self::HOUR )[0]['max_gap_seconds'] );
	}

	public function test_保存の形が崩れていたら空から始める(): void {
		$this->options[ FreshnessTally::OPTION_KEY ] = array(
			'counted_through' => 'x',
			'accounts'        => array(
				''     => array( 'offers' => 1 ),
				'dmm'  => 'bad',
				'amzn' => array(
					'offers' => '2',
					'stale'  => -3,
				),
			),
			'last_pass_at'    => 'never',
			'next_cursor'     => '4',
			'partial'         => 'yes',
		);

		$tally = new FreshnessTally();
		$tally->begin( 4 );
		$tally->finish( true, self::HOUR, 0 );

		$this->assertSame( 2, PriceFreshnessLog::days( 'amzn', self::HOUR )[0]['offers_max'] );
		$this->assertSame( 0, PriceFreshnessLog::days( 'amzn', self::HOUR )[0]['stale_max'] );
		$this->assertNull( PriceFreshnessLog::days( 'amzn', self::HOUR )[0]['max_gap_seconds'] );
		$this->assertSame( array(), PriceFreshnessLog::days( 'dmm', self::HOUR ) );
	}

	public function test_前回の続きでない位置から始めた周回は記録せず_終わった時刻だけ残す(): void {
		// 周回の途中（カーソル 7）でこのクラスを入れた更新。7 より手前の鮮度切れは数えていない。
		$tally = new FreshnessTally();
		$tally->begin( 7 );
		$tally->addProduct( 9, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 10 * self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 10 * self::HOUR ) );

		// 次の周回は先頭から数えるので記録し、間隔は途中から数えた周回が終わった時刻から測る。
		$tally = new FreshnessTally();
		$tally->begin( 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 2, 1 ) );
		$tally->finish( true, 13 * self::HOUR, 0 );

		$day = PriceFreshnessLog::days( 'amazon', 13 * self::HOUR )[0];
		$this->assertSame( 1, $day['stale_max'] );
		$this->assertSame( 3 * self::HOUR, $day['max_gap_seconds'] );
	}

	public function test_保存した続きの位置とカーソルが食い違ったら_その周回は記録しない(): void {
		// 古い版へ戻している間に掃引が進み、カーソルは集計の続きの位置（5）から 40 へ動いていた。
		$this->options[ FreshnessTally::OPTION_KEY ] = array(
			'counted_through' => 5,
			'accounts'        => self::counts( 'amazon', 2, 0 ),
			'last_pass_at'    => self::HOUR,
			'next_cursor'     => 5,
			'partial'         => false,
		);

		$tally = new FreshnessTally();
		$tally->begin( 40 );
		$tally->addProduct( 41, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 2 * self::HOUR, 41 );

		// 別のリクエストで続きを読み、周回を終える。途中の印は持ち越す。
		$tally = new FreshnessTally();
		$tally->begin( 41 );
		$tally->finish( true, 3 * self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 3 * self::HOUR ) );
		$this->assertSame( 3 * self::HOUR, $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_at'] );
	}

	public function test_別のワーカーが書いた集計を読み直す(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0 );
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
		$tally->begin( 8 );
		$tally->finish( true, self::HOUR, 0 );

		$this->assertSame( 2, PriceFreshnessLog::days( 'amazon', self::HOUR )[0]['stale_max'] );
	}

	public function test_記録がOFFの間に始まった呼び出しを含む周回は記録しない(): void {
		$tally = new FreshnessTally();
		$tally->begin( 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 1 ) );
		$tally->finish( false, 0, 3 );

		// 周回の途中で OFF にした。この間に数えた件数を、ON に戻した後の記録に入れない。
		$this->setApiLogSettings( false, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 3 );
		$tally->addProduct( 7, self::counts( 'amazon', 5, 5 ) );
		$tally->finish( false, self::HOUR, 7 );

		$this->setApiLogSettings( true, 7 );
		$tally = new FreshnessTally();
		$tally->begin( 7 );
		$tally->finish( true, 2 * self::HOUR, 0 );

		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', 2 * self::HOUR ) );
		$this->assertSame( 2 * self::HOUR, $this->options[ FreshnessTally::OPTION_KEY ]['last_pass_at'] );

		// 次の先頭からの周回は記録する。
		$tally = new FreshnessTally();
		$tally->begin( 0 );
		$tally->addProduct( 3, self::counts( 'amazon', 1, 0 ) );
		$tally->finish( true, 5 * self::HOUR, 0 );
		$this->assertSame( 3 * self::HOUR, PriceFreshnessLog::days( 'amazon', 5 * self::HOUR )[0]['max_gap_seconds'] );
	}
}
