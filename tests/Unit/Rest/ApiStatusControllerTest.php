<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Rest;

use Affilicard\Account\AccountRegistry;
use Affilicard\Account\AmazonAccount;
use Affilicard\Account\DmmAccount;
use Affilicard\Queue\AccountPause;
use Affilicard\Queue\ApiUsage;
use Affilicard\Queue\PriceFreshnessLog;
use Affilicard\Queue\PauseHistory;
use Affilicard\Rest\ApiStatusController;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;
use WP_REST_Request;

final class ApiStatusControllerTest extends TestCase {

	use InMemoryOptions;

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
		$this->stubOptions();
		$this->stubStoredAccounts();
		WP_Mock::userFunction( '__' )->andReturnUsing( static fn( $text ) => $text );
		WP_Mock::userFunction( 'wp_mail' )->andReturn( true );
		WP_Mock::userFunction( 'wp_timezone_string' )->andReturn( 'Asia/Tokyo' );
	}

	public function tearDown(): void {
		$this->tearDownStoredAccounts();
		WP_Mock::tearDown();
		Mockery::close();
		parent::tearDown();
	}

	public function test_GETとDELETEのルートを登録する(): void {
		$controller = $this->controller();
		WP_Mock::userFunction( 'register_rest_route' )
			->once()
			->with(
				'affilicard/v1',
				'/api-status',
				Mockery::on(
					static fn( array $routes ): bool => 'GET' === $routes[0]['methods']
						&& array( $controller, 'canRead' ) === $routes[0]['permission_callback']
						&& 'DELETE' === $routes[1]['methods']
						&& array( $controller, 'canManageOptions' ) === $routes[1]['permission_callback']
				)
			);

		$controller->registerRoutes( 'affilicard/v1' );

		$this->assertConditionsMet();
	}

	public function test_読むのは既定でedit_posts(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'edit_posts' )->andReturn( true, false );

		$this->assertTrue( $this->controller()->canRead() );
		$this->assertFalse( $this->controller()->canRead() );
	}

	public function test_読むのに要る権限はフィルタで変えられる(): void {
		WP_Mock::onFilter( ApiStatusController::CAPABILITY_FILTER )->with( 'edit_posts' )->reply( 'manage_options' );
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->once()->andReturn( false );

		$this->assertFalse( $this->controller()->canRead() );
	}

	public function test_フィルタが空や文字列以外を返したら誰にも読ませない(): void {
		WP_Mock::onFilter( ApiStatusController::CAPABILITY_FILTER )->with( 'edit_posts' )->reply( '' );
		WP_Mock::userFunction( 'current_user_can' )->never();

		$this->assertFalse( $this->controller()->canRead() );
	}

	public function test_消すのはmanage_options(): void {
		WP_Mock::userFunction( 'current_user_can' )->with( 'manage_options' )->once()->andReturn( true );

		$this->assertTrue( $this->controller()->canManageOptions() );
	}

	public function test_GETは設定_日次集計_停止の履歴_今の停止を返す(): void {
		$now = time();
		$this->setApiLogSettings( true, 30 );
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, $now, 3 );
		ApiUsage::record( 'amazon', ApiUsage::KIND_RATE_LIMITED, $now );
		ApiUsage::record( 'amazon', ApiUsage::KIND_SUCCEEDED, $now );
		ApiUsage::record( 'amazon', ApiUsage::KIND_FAILED, $now );
		PriceFreshnessLog::recordPass(
			'amazon',
			array(
				'offers'    => 12,
				'stale'     => 2,
				'unfetched' => 1,
			),
			$now - 60,
			$now - 60,
			$now - 60 - 10800
		);
		AccountPause::recordRateLimited( 'amazon', $now - 7200 );
		AccountPause::recordSuccess( 'amazon', $now - 3600, $now - 3500 );
		AccountPause::recordNotEligible( 'amazon', $now - 100 );

		$before = time();
		$data   = $this->controller()->show( new WP_REST_Request() )->data;
		$after  = time();

		$this->assertSame(
			array(
				'enabled'        => true,
				'retention_days' => 30,
			),
			$data['logging']
		);
		$this->assertSame( 'Asia/Tokyo', $data['timezone'] );
		// show() の中の time() と秒がずれても通るよう、呼び出しの前後の範囲で確かめる。
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $data['generated_at'] );
		$generatedAt = strtotime( $data['generated_at'] );
		$this->assertGreaterThanOrEqual( $before, $generatedAt );
		$this->assertLessThanOrEqual( $after, $generatedAt );
		$this->assertSame( array( 'amazon', 'dmm' ), array_column( $data['accounts'], 'code' ) );

		$amazon = $data['accounts'][0];
		$this->assertSame( 'Amazon', $amazon['label'] );
		$this->assertSame(
			array(
				array(
					'date'         => gmdate( 'Y-m-d', $now ),
					'calls'        => 3,
					'rate_limited' => 1,
					'not_eligible' => 0,
					'succeeded'    => 1,
					'failed'       => 1,
				),
			),
			$amazon['usage']
		);
		$this->assertSame(
			array(
				array(
					'date'            => wp_date( 'Y-m-d', $now - 60 ),
					'passes'          => 1,
					'offers_max'      => 12,
					'stale_max'       => 2,
					'unfetched_max'   => 1,
					'max_gap_seconds' => 10800,
					'last_pass_at'    => gmdate( 'c', $now - 60 ),
				),
			),
			$amazon['freshness']
		);
		$this->assertSame(
			array(
				array(
					'started_at' => gmdate( 'c', $now - 60 ),
					'ended_at'   => gmdate( 'c', $now - 60 ),
					'offers'     => 12,
					'stale'      => 2,
					'unfetched'  => 1,
				),
			),
			$amazon['freshness_passes']
		);
		$this->assertSame(
			array(
				array(
					'reason'         => AccountPause::REASON_RATE_LIMITED,
					'status'         => 'recovered',
					'started'        => gmdate( 'c', $now - 7200 ),
					'last_failed_at' => gmdate( 'c', $now - 7200 ),
					'failures'       => 1,
					'ended'          => gmdate( 'c', $now - 3500 ),
				),
				array(
					'reason'         => AccountPause::REASON_NOT_ELIGIBLE,
					'status'         => 'ongoing',
					'started'        => gmdate( 'c', $now - 100 ),
					'last_failed_at' => gmdate( 'c', $now - 100 ),
					'failures'       => 1,
					'ended'          => null,
				),
			),
			$amazon['pauses']
		);
		$this->assertSame(
			array(
				'reason'  => AccountPause::REASON_NOT_ELIGIBLE,
				'since'   => gmdate( 'c', $now - 100 ),
				'until'   => gmdate( 'c', $now - 100 + 21600 ),
				'updated' => gmdate( 'c', $now - 100 ),
				'active'  => true,
			),
			$amazon['current_pause']
		);

		$dmm = $data['accounts'][1];
		$this->assertSame( array(), $dmm['usage'] );
		$this->assertSame( array(), $dmm['freshness'] );
		$this->assertSame( array(), $dmm['pauses'] );
		$this->assertNull( $dmm['current_pause'] );
	}

	public function test_今の停止が無いのに終わりを記録していない停止はunknown(): void {
		$now = time();
		AccountPause::recordRateLimited( 'amazon', $now - 600 );
		// 記録を OFF にしている間に解けた。
		$this->setApiLogSettings( false, 7 );
		AccountPause::recordSuccess( 'amazon', $now - 300, $now - 300 );

		$data = $this->controller()->show( new WP_REST_Request() )->data;

		$this->assertFalse( $data['logging']['enabled'] );
		$this->assertSame( 'unknown', $data['accounts'][0]['pauses'][0]['status'] );
		$this->assertNull( $data['accounts'][0]['current_pause'] );
	}

	public function test_再開してよい時刻を過ぎた停止はactiveがfalse(): void {
		$now = time();
		AccountPause::recordRateLimited( 'amazon', $now - 3600 );

		$amazon = $this->controller()->show( new WP_REST_Request() )->data['accounts'][0];

		$this->assertFalse( $amazon['current_pause']['active'] );
		// 成功するまでは同じ停止が続いている。
		$this->assertSame( 'ongoing', $amazon['pauses'][0]['status'] );
	}

	public function test_DELETEは登録から外れたaccountも含めて記録を消し_今の停止は残す(): void {
		$now = time();
		foreach ( array( 'amazon', 'retired' ) as $code ) {
			ApiUsage::record( $code, ApiUsage::KIND_CALLS, $now );
			AccountPause::recordRateLimited( $code, $now );
		}

		$response = $this->controller()->destroy( new WP_REST_Request() );

		$this->assertSame( array( 'ok' => true ), $response->data );
		foreach ( array( 'amazon', 'retired' ) as $code ) {
			$this->assertArrayNotHasKey( ApiUsage::OPTION_PREFIX . $code, $this->options );
			$this->assertArrayNotHasKey( PauseHistory::OPTION_PREFIX . $code, $this->options );
			$this->assertArrayHasKey( AccountPause::OPTION_PREFIX . $code, $this->options );
		}
	}

	/**
	 * ongoing は今の停止（AccountPause の記録）と同じ停止にだけ付ける。
	 */
	public function test_今の停止と別の停止はongoingにしない(): void {
		$now = time();
		AccountPause::recordRateLimited( 'amazon', $now - 600 );
		$this->setApiLogSettings( false, 7 );
		AccountPause::recordSuccess( 'amazon', $now - 500, $now - 500 );
		// 記録 OFF の間に始まった、同じ理由の別の停止。
		AccountPause::recordRateLimited( 'amazon', $now - 100 );

		$pauses = $this->controller()->show( new WP_REST_Request() )->data['accounts'][0]['pauses'];

		$this->assertCount( 1, $pauses );
		$this->assertSame( 'unknown', $pauses[0]['status'] );
	}

	public function test_今の停止と同じ停止は_終わり方が入っていてもongoingにする(): void {
		$now = time();
		AccountPause::recordRateLimited( 'amazon', $now - 60 );
		// 何らかの前後で終わり方が入ってしまった履歴（今の停止の記録と同じ停止）。
		$history           = $this->options[ PauseHistory::OPTION_PREFIX . 'amazon' ];
		$history[0]['end'] = PauseHistory::END_SUPERSEDED;
		$this->options[ PauseHistory::OPTION_PREFIX . 'amazon' ] = $history;
		$this->cachedOptions                                     = array();

		$pauses = $this->controller()->show( new WP_REST_Request() )->data['accounts'][0]['pauses'];

		$this->assertSame( 'ongoing', $pauses[0]['status'] );
	}

	public function test_前の版が書いた日ごとの行だけがあるときは_周回ごとの記録は空で返す(): void {
		$now = time();
		// 前の版が書いた日ごとの行（周回ごとの記録はまだ無い）。
		$this->options[ PriceFreshnessLog::OPTION_PREFIX . 'amazon' ] = array(
			wp_date( 'Y-m-d', $now ) => array(
				'passes'          => 1,
				'offers_max'      => 3,
				'stale_max'       => 1,
				'unfetched_max'   => 0,
				'max_gap_seconds' => 10800,
				'last_pass_at'    => $now - 60,
			),
		);
		$this->cachedOptions = array();

		$amazon = $this->controller()->show( new WP_REST_Request() )->data['accounts'][0];

		$this->assertSame( gmdate( 'c', $now - 60 ), $amazon['freshness'][0]['last_pass_at'] );
		$this->assertSame( array(), $amazon['freshness_passes'] );
	}

	public function test_応答のキーは決まったものだけ(): void {
		AccountPause::recordRateLimited( 'amazon', time() - 60 );
		ApiUsage::record( 'amazon', ApiUsage::KIND_CALLS, time() );
		PriceFreshnessLog::recordPass(
			'amazon',
			array(
				'offers'    => 1,
				'stale'     => 0,
				'unfetched' => 0,
			),
			time(),
			time(),
			null
		);

		$data   = $this->controller()->show( new WP_REST_Request() )->data;
		$amazon = $data['accounts'][0];

		$this->assertSame( array( 'logging', 'timezone', 'generated_at', 'accounts' ), array_keys( $data ) );
		$this->assertSame( array( 'code', 'label', 'usage', 'freshness', 'freshness_passes', 'pauses', 'current_pause' ), array_keys( $amazon ) );
		$this->assertSame( array( 'date', 'calls', 'rate_limited', 'not_eligible', 'succeeded', 'failed' ), array_keys( $amazon['usage'][0] ) );
		$this->assertSame( array( 'date', 'passes', 'offers_max', 'stale_max', 'unfetched_max', 'max_gap_seconds', 'last_pass_at' ), array_keys( $amazon['freshness'][0] ) );
		$this->assertSame( array( 'started_at', 'ended_at', 'offers', 'stale', 'unfetched' ), array_keys( $amazon['freshness_passes'][0] ) );
		$this->assertSame( array( 'reason', 'status', 'started', 'last_failed_at', 'failures', 'ended' ), array_keys( $amazon['pauses'][0] ) );
		$this->assertSame( array( 'reason', 'since', 'until', 'updated', 'active' ), array_keys( $amazon['current_pause'] ) );
	}

	private function controller(): ApiStatusController {
		$registry = new AccountRegistry();
		$registry->register( new AmazonAccount() );
		$registry->register( new DmmAccount() );
		return new ApiStatusController( array( 'amazon', 'dmm' ), $registry );
	}
}
