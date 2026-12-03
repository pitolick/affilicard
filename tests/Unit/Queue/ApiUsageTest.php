<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Queue;

use Affilicard\Queue\ApiUsage;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class ApiUsageTest extends TestCase {

	use InMemoryOptions;

	private const DAY = 86400;

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$this->stubOptions();
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Mockery::close();
		parent::tearDown();
	}

	public function test_daysは残す日数の内側を日付の古い順に返す(): void {
		$this->setApiLogSettings( true, 3 );
		foreach ( array( 0, 1, 2, 3, 3 ) as $day ) {
			ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, $day * self::DAY );
		}
		ApiUsage::record( 'amazon', ApiUsage::KIND_NOT_ELIGIBLE, 3 * self::DAY );

		$this->assertSame(
			array(
				array(
					'date'         => '1970-01-02',
					'calls'        => 1,
					'rate_limited' => 0,
					'not_eligible' => 0,
				),
				array(
					'date'         => '1970-01-03',
					'calls'        => 1,
					'rate_limited' => 0,
					'not_eligible' => 0,
				),
				array(
					'date'         => '1970-01-04',
					'calls'        => 2,
					'rate_limited' => 0,
					'not_eligible' => 1,
				),
			),
			ApiUsage::days( 'amazon', 3 * self::DAY )
		);
	}

	public function test_記録がOFFなら数えず_今ある記録は消さない(): void {
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 0 );
		$this->setApiLogSettings( false, 7 );

		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 0 );
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, self::DAY );

		$this->assertSame( 1, ApiUsage::forDay( 'amazon', 0 )['calls'] );
		$this->assertCount( 1, ApiUsage::days( 'amazon', self::DAY ) );
	}

	public function test_読むときも残す日数の内側だけを返す(): void {
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 0 );
		// 日数を短くしたが、OFF のまま記録が書かれず保存値は切り詰められていない。
		$this->setApiLogSettings( false, 1 );

		$this->assertSame( array(), ApiUsage::days( 'amazon', self::DAY ) );
	}

	public function test_別のワーカーが足した回数を落とさない(): void {
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 0 );
		// 別のワーカーが足した（このリクエストのキャッシュは古いまま）。
		$this->options[ ApiUsage::OPTION_PREFIX . 'amazon' ] = array(
			'1970-01-01' => array(
				'calls'        => 5,
				'rate_limited' => 0,
				'not_eligible' => 0,
			),
		);

		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 0 );

		$this->assertSame( 6, ApiUsage::forDay( 'amazon', 0 )['calls'] );
	}

	public function test_pruneは日数より古い日を保存から捨て_deleteは消す(): void {
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 0 );
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 5 * self::DAY );
		$this->setApiLogSettings( true, 2 );

		ApiUsage::prune( 'amazon', 5 * self::DAY );
		$this->assertSame( array( '1970-01-06' ), array_keys( $this->options[ ApiUsage::OPTION_PREFIX . 'amazon' ] ) );

		ApiUsage::delete( 'amazon' );
		$this->assertArrayNotHasKey( ApiUsage::OPTION_PREFIX . 'amazon', $this->options );
	}
}
