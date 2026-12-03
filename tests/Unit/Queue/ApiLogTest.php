<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Queue;

use Affilicard\Account\AccountInterface;
use Affilicard\Account\AccountRegistry;
use Affilicard\Queue\AccountPause;
use Affilicard\Queue\ApiLog;
use Affilicard\Queue\ApiUsage;
use Affilicard\Queue\PauseHistory;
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
		WP_Mock::userFunction( '__' )->andReturnUsing( static fn( $text ) => $text );
		WP_Mock::userFunction( 'wp_mail' )->andReturn( true );
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		Mockery::close();
		parent::tearDown();
	}

	public function test_registerは設定の保存にフックする(): void {
		WP_Mock::expectActionAdded( 'update_option_' . GeneralSettings::OPTION_KEY, Mockery::type( 'Closure' ), 10, 2 );

		ApiLog::register( array( 'amazon' ) );

		$this->assertConditionsMet();
	}

	public function test_残す日数を短くしたら古い記録をその場で捨てる(): void {
		$this->seed();
		$this->setApiLogSettings( true, 1 );

		ApiLog::onSettingsUpdated( array( 'amazon' ), array( 'api_log_retention_days' => 7 ), array( 'api_log_retention_days' => 1 ), 5 * self::DAY );

		$this->assertSame( array( '1970-01-06' ), array_keys( $this->options[ ApiUsage::OPTION_PREFIX . 'amazon' ] ) );
		$this->assertSame( array(), $this->options[ PauseHistory::OPTION_PREFIX . 'amazon' ] );
	}

	/**
	 * @dataProvider notShortened
	 *
	 * @param mixed $oldValue
	 * @param mixed $newValue
	 */
	public function test_残す日数を短くしていなければ何もしない( $oldValue, $newValue ): void {
		$this->seed();
		$before = $this->options;
		$this->setApiLogSettings( true, 1 );
		$before[ GeneralSettings::OPTION_KEY ] = $this->options[ GeneralSettings::OPTION_KEY ];

		ApiLog::onSettingsUpdated( array( 'amazon' ), $oldValue, $newValue, 5 * self::DAY );

		$this->assertSame( $before, $this->options );
	}

	/**
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public function notShortened(): array {
		return array(
			'同じ'        => array( array( 'api_log_retention_days' => 7 ), array( 'api_log_retention_days' => 7 ) ),
			'延ばした'      => array( array( 'api_log_retention_days' => 7 ), array( 'api_log_retention_days' => 30 ) ),
			'未保存から既定値'  => array( false, array( 'api_log_retention_days' => 7 ) ),
			'別の項目だけ変えた' => array( array( 'cron_enabled' => true ), array( 'cron_enabled' => false ) ),
		);
	}

	public function test_accountCodesは自動更新の対象と登録済みのaccountを重複なく返す(): void {
		$registry = new AccountRegistry();
		foreach ( array( 'amazon', 'legacy' ) as $code ) {
			$account = Mockery::mock( AccountInterface::class );
			$account->shouldReceive( 'code' )->andReturn( $code );
			$registry->register( $account );
		}

		$this->assertSame( array( 'amazon', 'dmm', 'legacy' ), ApiLog::accountCodes( array( 'amazon', 'dmm' ), $registry ) );
	}

	public function test_deleteは日次集計と停止の履歴を消す(): void {
		$this->seed();

		ApiLog::delete( array( 'amazon', 'dmm' ) );

		$this->assertArrayNotHasKey( ApiUsage::OPTION_PREFIX . 'amazon', $this->options );
		$this->assertArrayNotHasKey( PauseHistory::OPTION_PREFIX . 'amazon', $this->options );
		$this->assertArrayHasKey( AccountPause::OPTION_PREFIX . 'amazon', $this->options, '今の停止（価格更新を止める記録）は消さない' );
	}

	/**
	 * 1 日目と 6 日目の日次集計、1 日目に終わった停止の履歴、今の停止の記録を置く。
	 */
	private function seed(): void {
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 0 );
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, 5 * self::DAY );
		AccountPause::recordRateLimited( 'amazon', 0 );
		AccountPause::recordSuccess( 'amazon', 10, 10 );
		$this->options[ AccountPause::OPTION_PREFIX . 'amazon' ] = array(
			'until'   => 5 * self::DAY + 60,
			'reason'  => AccountPause::REASON_RATE_LIMITED,
			'since'   => 5 * self::DAY,
			'streak'  => 1,
			'updated' => 5 * self::DAY,
		);
		$this->cachedOptions                                     = array();
	}
}
