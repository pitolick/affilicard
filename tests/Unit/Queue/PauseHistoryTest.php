<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Queue;

use Affilicard\Queue\AccountPause;
use Affilicard\Queue\PauseHistory;
use Affilicard\Tests\Unit\Support\InMemoryOptions;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class PauseHistoryTest extends TestCase {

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

	public function test_停止の始まり_続き_終わりを1件にまとめて残す(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		AccountPause::recordRateLimited( 'amazon', 1100 );
		AccountPause::recordRateLimited( 'amazon', 1300 );
		AccountPause::recordSuccess( 'amazon', 1500, 1520 );

		$this->assertSame(
			array(
				array(
					'reason'         => AccountPause::REASON_RATE_LIMITED,
					'started'        => 1000,
					'last_failed_at' => 1300,
					'failures'       => 3,
					'ended'          => 1520,
					'end'            => PauseHistory::END_RECOVERED,
				),
			),
			PauseHistory::entries( 'amazon', 2000 )
		);
	}

	public function test_理由が変わったら前の停止は終わりを見ないまま替わったとして残す(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		AccountPause::recordNotEligible( 'amazon', 1100 );

		$entries = PauseHistory::entries( 'amazon', 1200 );
		$this->assertCount( 2, $entries );
		$this->assertSame( PauseHistory::END_SUPERSEDED, $entries[0]['end'] );
		$this->assertNull( $entries[0]['ended'], '終わりを見ていない停止に時刻を付けない' );
		$this->assertSame( AccountPause::REASON_NOT_ELIGIBLE, $entries[1]['reason'] );
		$this->assertSame( 1100, $entries[1]['started'] );
		$this->assertNull( $entries[1]['end'] );
	}

	public function test_記録より前に始まったリクエストの成功では終わりにしない(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		AccountPause::recordSuccess( 'amazon', 999, 1005 );

		$this->assertNull( PauseHistory::entries( 'amazon', 1100 )[0]['end'] );
	}

	public function test_停止が無いときの成功では履歴を読み書きしない(): void {
		AccountPause::recordSuccess( 'amazon', 1000, 1000 );

		$this->assertArrayNotHasKey( PauseHistory::OPTION_PREFIX . 'amazon', $this->options );
	}

	public function test_記録がOFFなら書かず_今ある履歴は消さない(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$this->setApiLogSettings( false, 7 );

		AccountPause::recordSuccess( 'amazon', 1500, 1500 );
		AccountPause::recordNotEligible( 'amazon', 1600 );

		$entries = PauseHistory::entries( 'amazon', 1700 );
		$this->assertCount( 1, $entries );
		$this->assertNull( $entries[0]['end'], 'OFF の間に解けた停止の終わりは分からない' );
	}

	public function test_記録がOFFの間に始まった停止の続きは_それまでの失敗の回数から数える(): void {
		$this->setApiLogSettings( false, 7 );
		AccountPause::recordRateLimited( 'amazon', 1000 );
		AccountPause::recordRateLimited( 'amazon', 1100 );
		$this->setApiLogSettings( true, 7 );
		AccountPause::recordRateLimited( 'amazon', 1300 );

		$entries = PauseHistory::entries( 'amazon', 1400 );
		$this->assertCount( 1, $entries );
		$this->assertSame( 1000, $entries[0]['started'] );
		$this->assertSame( 3, $entries[0]['failures'] );
	}

	public function test_別のワーカーが書いた履歴を落とさない(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		PauseHistory::entries( 'amazon', 1000 );
		// 別のワーカーがこの停止を終わらせ、新しい停止を書いた（このリクエストのキャッシュは古いまま）。
		$this->options[ PauseHistory::OPTION_PREFIX . 'amazon' ] = array(
			array(
				'reason'         => AccountPause::REASON_RATE_LIMITED,
				'started'        => 1000,
				'last_failed_at' => 1000,
				'failures'       => 1,
				'ended'          => 1200,
				'end'            => PauseHistory::END_RECOVERED,
			),
			array(
				'reason'         => AccountPause::REASON_NOT_ELIGIBLE,
				'started'        => 1300,
				'last_failed_at' => 1300,
				'failures'       => 1,
				'ended'          => null,
				'end'            => null,
			),
		);

		PauseHistory::recovered( 'amazon', 1400 );

		$entries = PauseHistory::entries( 'amazon', 1400 );
		$this->assertCount( 2, $entries );
		$this->assertSame( 1200, $entries[0]['ended'] );
		$this->assertSame( 1400, $entries[1]['ended'] );
	}

	public function test_終わった停止は残す日数を過ぎたら捨て_続いている停止は残す(): void {
		$this->setApiLogSettings( true, 3 );
		AccountPause::recordRateLimited( 'amazon', 0 );
		AccountPause::recordSuccess( 'amazon', 100, 100 );
		AccountPause::recordNotEligible( 'amazon', 200 );

		// 3 日後の時点では、終わった停止（100 に終わり）は日数の内側（3 日ちょうどまで）。
		$this->assertCount( 2, PauseHistory::entries( 'amazon', 100 + 3 * self::DAY ) );
		// それを過ぎると終わった停止は捨て、続いている停止は残す。
		$entries = PauseHistory::entries( 'amazon', 101 + 3 * self::DAY );
		$this->assertCount( 1, $entries );
		$this->assertSame( AccountPause::REASON_NOT_ELIGIBLE, $entries[0]['reason'] );
	}

	public function test_pruneは日数より古い履歴を保存から捨てる(): void {
		AccountPause::recordRateLimited( 'amazon', 0 );
		AccountPause::recordSuccess( 'amazon', 100, 100 );
		$this->setApiLogSettings( true, 1 );

		PauseHistory::prune( 'amazon', 100 + 2 * self::DAY );

		$this->assertSame( array(), $this->options[ PauseHistory::OPTION_PREFIX . 'amazon' ] );
	}

	public function test_deleteは履歴を消す(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );

		PauseHistory::delete( 'amazon' );

		$this->assertSame( array(), PauseHistory::entries( 'amazon', 1000 ) );
	}

	public function test_壊れた保存値は読み飛ばす(): void {
		$this->options[ PauseHistory::OPTION_PREFIX . 'amazon' ] = array(
			'broken',
			array( 'reason' => 'rate_limited' ),
			array(
				'reason'  => 'unexpected',
				'started' => '1000',
				'end'     => 'weird',
				'ended'   => 5,
			),
		);

		$this->assertSame(
			array(
				array(
					'reason'         => AccountPause::REASON_RATE_LIMITED,
					'started'        => 1000,
					'last_failed_at' => 1000,
					'failures'       => 1,
					'ended'          => null,
					'end'            => null,
				),
			),
			PauseHistory::entries( 'amazon', 1000 )
		);
	}
}
