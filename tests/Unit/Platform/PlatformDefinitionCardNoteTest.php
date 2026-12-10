<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Platform;

use Affilicard\Platform\PlatformConfig;
use Affilicard\Platform\PlatformDefinition;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * プラットフォームの「カードの注意文」（cardNote）。
 */
final class PlatformDefinitionCardNoteTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_既定は注意文なし(): void {
		$this->assertSame( '', PlatformDefinition::fromArray( array( 'code' => 'hulu' ) )->cardNote );
	}

	public function test_往復で保たれる(): void {
		$definition = new PlatformDefinition( 'u-next', 'U-NEXT', 'manual', 1, true, array( 'vod' ), '見る', '#000000', '#ffffff', cardNote: '本ページの情報は{date}時点のものです。' );

		$this->assertSame( '本ページの情報は{date}時点のものです。', PlatformDefinition::fromArray( $definition->toArray() )->cardNote );
	}

	public function test_改行を詰めて長さを切り_山かっこは残す(): void {
		$definition = PlatformDefinition::fromArray(
			array(
				'code'     => 'u-next',
				'cardNote' => " 初回<2回目\n\t文 ",
			)
		);
		$this->assertSame( '初回<2回目 文', $definition->cardNote );

		$long = PlatformDefinition::fromArray(
			array(
				'code'     => 'u-next',
				'cardNote' => str_repeat( 'あ', 400 ),
			)
		);
		$this->assertSame( PlatformDefinition::CARD_NOTE_MAX_LENGTH, mb_strlen( $long->cardNote ) );
	}

	public function test_文字列以外は空(): void {
		$this->assertSame(
			'',
			PlatformDefinition::fromArray(
				array(
					'code'     => 'u-next',
					'cardNote' => array( 'x' ),
				)
			)->cardNote
		);
	}

	public function test_既定のU_NEXTには規約の注意文が入る(): void {
		$unext = null;
		foreach ( PlatformConfig::defaults() as $definition ) {
			if ( 'u-next' === $definition->code ) {
				$unext = $definition;
			}
		}

		$this->assertNotNull( $unext );
		$this->assertSame( '本ページの情報は{date}時点のものです。最新の配信状況はU-NEXTサイトにてご確認ください。', $unext->cardNote );
	}
}
