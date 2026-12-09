<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\LinkCheck;

use Affilicard\LinkCheck\LinkProbe;
use Affilicard\LinkCheck\LinkStatus;
use PHPUnit\Framework\TestCase;

final class LinkStatusTest extends TestCase {

	private const AT = '2026-12-09T00:00:00Z';

	public function test_isGone_goneだけtrue(): void {
		$this->assertTrue( LinkStatus::isGone( array( 'link_status' => 'gone' ) ) );
		$this->assertFalse( LinkStatus::isGone( array( 'link_status' => '' ) ) );
		$this->assertFalse( LinkStatus::isGone( array() ) );
		$this->assertFalse( LinkStatus::isGone( array( 'link_status' => array( 'gone' ) ) ) );
	}

	public function test_normaliseStatus_知らない値は生きている側(): void {
		$this->assertSame( 'gone', LinkStatus::normaliseStatus( ' gone ' ) );
		$this->assertSame( '', LinkStatus::normaliseStatus( 'dead' ) );
		$this->assertSame( '', LinkStatus::normaliseStatus( null ) );
		$this->assertSame( '', LinkStatus::normaliseStatus( 1 ) );
	}

	public function test_normaliseCount_0以上の整数の文字列にする(): void {
		$this->assertSame( '3', LinkStatus::normaliseCount( 3 ) );
		$this->assertSame( '0', LinkStatus::normaliseCount( -1 ) );
		$this->assertSame( '12', LinkStatus::normaliseCount( '012' ) );
		$this->assertSame( '0', LinkStatus::normaliseCount( 'abc' ) );
		$this->assertSame( '0', LinkStatus::normaliseCount( '-2' ) );
		$this->assertSame( '0', LinkStatus::normaliseCount( null ) );
	}

	public function test_patchFor_生きていれば回数と状態を戻す(): void {
		$patch = LinkStatus::patchFor(
			array(
				'link_status'     => 'gone',
				'link_gone_count' => '5',
			),
			LinkProbe::ALIVE,
			self::AT
		);
		$this->assertSame(
			array(
				'link_status'     => '',
				'link_gone_count' => '0',
				'link_checked_at' => self::AT,
			),
			$patch
		);
	}

	public function test_patchFor_1回目の無いはまだ隠さない(): void {
		$patch = LinkStatus::patchFor( array(), LinkProbe::GONE, self::AT );
		$this->assertSame( '', $patch['link_status'] );
		$this->assertSame( '1', $patch['link_gone_count'] );
	}

	public function test_patchFor_2回続けて無いなら隠す(): void {
		$patch = LinkStatus::patchFor( array( 'link_gone_count' => '1' ), LinkProbe::GONE, self::AT );
		$this->assertSame( 'gone', $patch['link_status'] );
		$this->assertSame( '2', $patch['link_gone_count'] );
	}

	public function test_patchFor_確認できなければ結果は変えず時刻だけ進める(): void {
		// 時刻を進めないと、403・429 を返すサービスを毎時開き続ける。
		$this->assertSame(
			array( 'link_checked_at' => self::AT ),
			LinkStatus::patchFor( array( 'link_gone_count' => '1' ), LinkProbe::UNKNOWN, self::AT )
		);
	}

	public function test_isResetRequested_1かtrueだけ(): void {
		$this->assertTrue( LinkStatus::isResetRequested( array( 'link_reset' => '1' ) ) );
		$this->assertTrue( LinkStatus::isResetRequested( array( 'link_reset' => true ) ) );
		$this->assertFalse( LinkStatus::isResetRequested( array( 'link_reset' => '0' ) ) );
		$this->assertFalse( LinkStatus::isResetRequested( array() ) );
	}
}
