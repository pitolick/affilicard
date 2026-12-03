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
		$this->tearDownStoredAccounts();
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

	/**
	 * OFF の間に停止が解け、同じ理由の次の停止が始まった。ON に戻した後の失敗を、前の停止の続きにしない。
	 */
	public function test_記録がOFFの間に解けて同じ理由の次の停止が始まっても_別の停止として残す(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$this->setApiLogSettings( false, 7 );
		AccountPause::recordSuccess( 'amazon', 1500, 1500 );
		AccountPause::recordRateLimited( 'amazon', 5000 );
		$this->setApiLogSettings( true, 7 );
		AccountPause::recordRateLimited( 'amazon', 5100 );

		$entries = PauseHistory::entries( 'amazon', 5200 );
		$this->assertCount( 2, $entries );
		$this->assertSame( 1000, $entries[0]['started'] );
		$this->assertSame( 1000, $entries[0]['last_failed_at'] );
		$this->assertSame( PauseHistory::END_SUPERSEDED, $entries[0]['end'] );
		$this->assertNull( $entries[0]['ended'] );
		$this->assertSame( 5000, $entries[1]['started'] );
		$this->assertSame( 2, $entries[1]['failures'], 'OFF の間の失敗も停止の記録（streak）から数える' );
		$this->assertTrue( PauseHistory::isCurrent( $entries[1], AccountPause::get( 'amazon' ) ) );
	}

	/**
	 * 成功（ワーカー A）が停止の記録を消してから履歴に終わりを付けるまでの間に、ワーカー B が 429 を受けて
	 * 新しい停止を書いた。A の終わりは消した停止にだけ付き、B の停止は続いたまま 1 件にまとまる。
	 */
	public function test_成功と並行して受けた429の停止は_解けた扱いにならず重複もしない(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$removed = AccountPause::get( 'amazon' );
		// A: 記録を消す。
		delete_option( AccountPause::OPTION_PREFIX . 'amazon' );
		// B: 新しい停止として 429 を記録する。
		AccountPause::recordRateLimited( 'amazon', 2000 );
		// A: 履歴に終わりを付ける。
		PauseHistory::recovered( 'amazon', $removed, 1990 );
		// B: 同じ停止の続き。
		AccountPause::recordRateLimited( 'amazon', 2100 );

		$entries = PauseHistory::entries( 'amazon', 2200 );
		$this->assertCount( 2, $entries );
		$this->assertSame( PauseHistory::END_RECOVERED, $entries[0]['end'] );
		$this->assertSame( 1990, $entries[0]['ended'] );
		$this->assertSame( 2000, $entries[1]['started'] );
		$this->assertNull( $entries[1]['end'] );
		$this->assertSame( 2, $entries[1]['failures'] );
	}

	/**
	 * ほぼ同時の 429 が 2 つ。A が停止の記録を書いた後、A が履歴を書く前に、B が続きとして記録と履歴を書いた。
	 */
	public function test_ほぼ同時の429で履歴の書き込みが前後しても1件にまとまる(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$first = AccountPause::get( 'amazon' );
		delete_option( PauseHistory::OPTION_PREFIX . 'amazon' );
		// B の続き（A の履歴より先に書かれた）。
		AccountPause::recordRateLimited( 'amazon', 1001 );
		// 遅れて A の履歴。
		PauseHistory::failed( 'amazon', $first );

		$entries = PauseHistory::entries( 'amazon', 1100 );
		$this->assertCount( 1, $entries );
		$this->assertSame( 1000, $entries[0]['started'] );
		$this->assertSame( 1001, $entries[0]['last_failed_at'] );
		$this->assertSame( 2, $entries[0]['failures'] );
		$this->assertNull( $entries[0]['end'] );
	}

	public function test_新しい停止より遅れて届いた古い停止の書き込みは_新しい停止を替わった扱いにしない(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$old = AccountPause::get( 'amazon' );
		AccountPause::recordNotEligible( 'amazon', 2000 );

		PauseHistory::failed( 'amazon', array_merge( $old, array( 'updated' => 1500 ) ) );

		$entries = PauseHistory::entries( 'amazon', 2100 );
		$this->assertSame( PauseHistory::END_SUPERSEDED, $entries[0]['end'] );
		$this->assertNull( $entries[1]['end'] );
	}

	public function test_同じ秒に理由が変わったら_前の停止を替わった扱いにし今の停止は続いている(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		AccountPause::recordNotEligible( 'amazon', 1000 );
		AccountPause::recordNotEligible( 'amazon', 1000 + 21600 );

		$entries = PauseHistory::entries( 'amazon', 30000 );
		$this->assertCount( 2, $entries );
		$byReason = array_column( $entries, null, 'reason' );
		$this->assertSame( PauseHistory::END_SUPERSEDED, $byReason[ AccountPause::REASON_RATE_LIMITED ]['end'] );
		$this->assertNull( $byReason[ AccountPause::REASON_NOT_ELIGIBLE ]['end'] );
		$this->assertTrue( PauseHistory::isCurrent( $byReason[ AccountPause::REASON_NOT_ELIGIBLE ], AccountPause::get( 'amazon' ) ) );
	}

	/**
	 * A の成功が記録を消して終わりを付けた後、同じ秒に 429 を受けた B が同じ停止の続きを書き戻した。
	 */
	public function test_解けた後に同じ秒で同じ停止の続きが書き戻されたら_続いている扱いに戻す(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$record = AccountPause::get( 'amazon' );
		delete_option( AccountPause::OPTION_PREFIX . 'amazon' );
		PauseHistory::recovered( 'amazon', $record, 1200 );
		$this->assertSame( PauseHistory::END_RECOVERED, PauseHistory::entries( 'amazon', 1200 )[0]['end'] );

		$continued = array_merge(
			$record,
			array(
				'streak'  => 2,
				'updated' => 1200,
			)
		);
		update_option( AccountPause::OPTION_PREFIX . 'amazon', $continued, false );
		PauseHistory::failed( 'amazon', $continued );

		$entry = PauseHistory::entries( 'amazon', 1200 )[0];
		$this->assertNull( $entry['end'] );
		$this->assertNull( $entry['ended'] );
	}

	public function test_成功の後に同じ停止の続きが書き戻されていれば_終わりを付けない(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$record = AccountPause::get( 'amazon' );
		delete_option( AccountPause::OPTION_PREFIX . 'amazon' );
		// A が履歴に終わりを付ける前に、B が続きを書き戻した（このリクエストのキャッシュには残らない）。
		$this->options[ AccountPause::OPTION_PREFIX . 'amazon' ] = array_merge( $record, array( 'updated' => 1200 ) );

		PauseHistory::recovered( 'amazon', $record, 1200 );

		$this->assertNull( PauseHistory::entries( 'amazon', 1200 )[0]['end'] );
	}

	public function test_停止の記録が消えた後に遅れて届いた続きの書き込みは_解けた扱いを変えない(): void {
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$late = array_merge(
			AccountPause::get( 'amazon' ),
			array(
				'streak'  => 2,
				'updated' => 1100,
			)
		);
		AccountPause::recordSuccess( 'amazon', 1150, 1200 );

		PauseHistory::failed( 'amazon', $late );

		$entry = PauseHistory::entries( 'amazon', 1300 )[0];
		$this->assertSame( PauseHistory::END_RECOVERED, $entry['end'] );
		$this->assertSame( 1200, $entry['ended'] );
		$this->assertSame( 2, $entry['failures'] );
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

		PauseHistory::recovered(
			'amazon',
			array(
				'until'   => 1300 + 21600,
				'reason'  => AccountPause::REASON_NOT_ELIGIBLE,
				'since'   => 1300,
				'streak'  => 1,
				'updated' => 1300,
			),
			1400
		);

		$entries = PauseHistory::entries( 'amazon', 1400 );
		$this->assertCount( 2, $entries );
		$this->assertSame( 1200, $entries[0]['ended'] );
		$this->assertSame( 1400, $entries[1]['ended'] );
	}

	public function test_残す日数は今日を1日目に暦の日で数え_今の停止は日数に関係なく残す(): void {
		$this->setApiLogSettings( true, 3 );
		// 1 日目（1970-01-01）に解けた停止と、1 日目に始まって続いている停止。
		AccountPause::recordRateLimited( 'amazon', 0 );
		AccountPause::recordSuccess( 'amazon', 100, 100 );
		AccountPause::recordNotEligible( 'amazon', 200 );

		// 3 日目の終わりまでは、1 日目に解けた停止も日数の内側。
		$this->assertCount( 2, PauseHistory::entries( 'amazon', 3 * self::DAY - 1 ) );
		// 4 日目に入ると捨てる。今の停止は残す。
		$entries = PauseHistory::entries( 'amazon', 3 * self::DAY );
		$this->assertCount( 1, $entries );
		$this->assertSame( AccountPause::REASON_NOT_ELIGIBLE, $entries[0]['reason'] );
	}

	public function test_終わりを記録していない停止も_今の停止でなければ日数を過ぎたら捨てる(): void {
		$this->setApiLogSettings( true, 1 );
		AccountPause::recordRateLimited( 'amazon', 1000 );
		$this->setApiLogSettings( false, 1 );
		AccountPause::recordSuccess( 'amazon', 1500, 1500 );

		$this->assertCount( 1, PauseHistory::entries( 'amazon', 1600 ) );
		$this->assertSame( array(), PauseHistory::entries( 'amazon', self::DAY ) );
	}

	public function test_pruneは日数より古い履歴を保存から捨てる(): void {
		AccountPause::recordRateLimited( 'amazon', 0 );
		AccountPause::recordSuccess( 'amazon', 100, 100 );
		$this->setApiLogSettings( true, 1 );

		PauseHistory::prune( 'amazon', 2 * self::DAY );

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
