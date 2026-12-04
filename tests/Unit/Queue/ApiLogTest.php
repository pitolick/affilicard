<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Queue;

use Affilicard\Queue\AccountPause;
use Affilicard\Queue\ApiLog;
use Affilicard\Queue\ApiUsage;
use Affilicard\Queue\FreshnessTally;
use Affilicard\Queue\PauseHistory;
use Affilicard\Queue\PriceFreshnessLog;
use Affilicard\Settings\GeneralSettings;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class ApiLogTest extends TestCase {

	use InMemoryOptions;

	private const DAY = 86400;

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$this->stubOptions();
		$this->stubStoredAccounts();
		WP_Mock::userFunction( '__' )->andReturnUsing( static fn( $text ) => $text );
		WP_Mock::userFunction( 'wp_mail' )->andReturn( true );
	}

	public function tearDown(): void {
		$this->tearDownStoredAccounts();
		WP_Mock::tearDown();
		Mockery::close();
		parent::tearDown();
	}

	public function test_registerは設定の最初の保存とその後の保存の両方にフックする(): void {
		WP_Mock::expectActionAdded( 'add_option_' . GeneralSettings::OPTION_KEY, Mockery::type( 'Closure' ), 10, 2 );
		WP_Mock::expectActionAdded( 'update_option_' . GeneralSettings::OPTION_KEY, Mockery::type( 'Closure' ), 10, 2 );

		ApiLog::register();

		$this->assertConditionsMet();
	}

	public function test_残す日数を短くしたら_登録から外れたaccountも含めて古い記録をその場で捨てる(): void {
		$this->seed( 'amazon' );
		$this->seed( 'retired' );
		$this->setApiLogSettings( true, 1 );

		ApiLog::onSettingsUpdated( array( 'api_log_retention_days' => 7 ), array( 'api_log_retention_days' => 1 ), 5 * self::DAY );

		foreach ( array( 'amazon', 'retired' ) as $account ) {
			$this->assertSame( array( '1970-01-06' ), array_keys( $this->options[ ApiUsage::OPTION_PREFIX . $account ] ) );
			$this->assertSame( array(), $this->options[ PauseHistory::OPTION_PREFIX . $account ] );
			$this->assertSame( array( '1970-01-06' ), array_keys( $this->options[ PriceFreshnessLog::OPTION_PREFIX . $account ] ) );
			// 周回ごとの記録も、終わった日で同じように切り詰める。
			$this->assertSame( array( 5 * self::DAY ), array_column( $this->options[ PriceFreshnessLog::PASSES_OPTION_PREFIX . $account ], 1 ) );
		}
	}

	public function test_初めての保存で既定より短くしても古い記録を捨てる(): void {
		$this->seed( 'amazon' );
		$this->setApiLogSettings( true, 1 );

		ApiLog::onSettingsUpdated( null, array( 'api_log_retention_days' => 1 ), 5 * self::DAY );

		$this->assertSame( array( '1970-01-06' ), array_keys( $this->options[ ApiUsage::OPTION_PREFIX . 'amazon' ] ) );
	}

	/**
	 * @dataProvider notShortened
	 *
	 * @param mixed $oldValue
	 * @param mixed $newValue
	 */
	public function test_残す日数を短くしていなければ何もしない( $oldValue, $newValue ): void {
		$this->seed( 'amazon' );
		$this->setApiLogSettings( true, 1 );
		$before = $this->options;

		ApiLog::onSettingsUpdated( $oldValue, $newValue, 5 * self::DAY );

		$this->assertSame( $before, $this->options );
	}

	/**
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public function notShortened(): array {
		return array(
			'同じ'        => array( array( 'api_log_retention_days' => 7 ), array( 'api_log_retention_days' => 7 ) ),
			'延ばした'      => array( array( 'api_log_retention_days' => 7 ), array( 'api_log_retention_days' => 30 ) ),
			'未保存から既定値'  => array( null, array( 'api_log_retention_days' => 7 ) ),
			'別の項目だけ変えた' => array( array( 'cron_enabled' => true ), array( 'cron_enabled' => false ) ),
		);
	}

	public function test_deleteAllは登録から外れたaccountも含めて記録を消し_今の停止は残す(): void {
		$this->seed( 'amazon' );
		$this->seed( 'retired' );

		ApiLog::deleteAll();

		foreach ( array( 'amazon', 'retired' ) as $account ) {
			$this->assertArrayNotHasKey( ApiUsage::OPTION_PREFIX . $account, $this->options );
			$this->assertArrayNotHasKey( PauseHistory::OPTION_PREFIX . $account, $this->options );
			$this->assertArrayNotHasKey( PriceFreshnessLog::OPTION_PREFIX . $account, $this->options );
			$this->assertArrayNotHasKey( PriceFreshnessLog::PASSES_OPTION_PREFIX . $account, $this->options );
			$this->assertArrayHasKey( AccountPause::OPTION_PREFIX . $account, $this->options, '今の停止（価格更新を止める記録）は消さない' );
		}
	}

	public function test_deleteAllは掃引の途中の集計も消し_消す前の件数を次の周回の記録に戻さない(): void {
		// 周回の途中（続きは 5 から）で「記録を消す」を押した。
		$tally = new FreshnessTally();
		$tally->begin( 0, 0 );
		$tally->addProduct(
			5,
			array(
				'amazon' => array(
					'offers'    => 9,
					'stale'     => 9,
					'unfetched' => 0,
				),
			)
		);
		$tally->finish( false, 0, 5 );

		ApiLog::deleteAll();
		$this->assertArrayNotHasKey( FreshnessTally::OPTION_KEY, $this->options );

		// 続きを読んで周回を終えても、消す前の件数は書かない（先頭から数えていないので記録しない）。
		$tally = new FreshnessTally();
		$tally->begin( 5, self::DAY );
		$tally->finish( true, self::DAY, 0 );
		$this->assertSame( array(), PriceFreshnessLog::days( 'amazon', self::DAY ) );
	}

	public function test_storedAccountsは記録を保存しているaccountを重複なく返す(): void {
		$this->seed( 'amazon' );
		$this->options[ PauseHistory::OPTION_PREFIX . 'history-only' ]            = array();
		$this->options[ PriceFreshnessLog::OPTION_PREFIX . 'freshness-only' ]     = array();
		$this->options[ PriceFreshnessLog::PASSES_OPTION_PREFIX . 'passes-only' ] = array();

		$this->assertSame( array( 'amazon', 'history-only', 'freshness-only', 'passes-only' ), ApiLog::storedAccounts() );
	}

	/**
	 * 1 日目と 6 日目の日次集計・価格の鮮度、1 日目に終わった停止の履歴、今の停止の記録を置く。
	 */
	private function seed( string $account ): void {
		ApiUsage::record( $account, ApiUsage::KIND_CALLS, 0 );
		ApiUsage::record( $account, ApiUsage::KIND_CALLS, 5 * self::DAY );
		$counts = array(
			'offers'    => 1,
			'stale'     => 0,
			'unfetched' => 0,
		);
		PriceFreshnessLog::recordPass( $account, $counts, 0, 0, null );
		PriceFreshnessLog::recordPass( $account, $counts, 5 * self::DAY, 5 * self::DAY, 0 );
		AccountPause::recordRateLimited( $account, 0 );
		AccountPause::recordSuccess( $account, 10, 10 );
		$this->options[ AccountPause::OPTION_PREFIX . $account ] = array(
			'until'   => 5 * self::DAY + 60,
			'reason'  => AccountPause::REASON_RATE_LIMITED,
			'since'   => 5 * self::DAY,
			'streak'  => 1,
			'updated' => 5 * self::DAY,
		);
		$this->cachedOptions                                     = array();
		$this->notoptions                                        = array();
	}
}
