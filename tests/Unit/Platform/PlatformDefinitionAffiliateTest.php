<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Platform;

use Affilicard\Platform\PlatformDefinition;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * プラットフォームの「アフィリエイトなし」設定（#198）。
 */
final class PlatformDefinitionAffiliateTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_既定はアフィリエイトあり(): void {
		$definition = new PlatformDefinition( 'hulu', 'Hulu', 'manual', 1, true, array( 'vod' ), '見る', '#1ce783', '#000000' );

		$this->assertTrue( $definition->affiliate );
		$this->assertTrue( $definition->toArray()['affiliate'] );
	}

	public function test_fromArrayでキーが無ければアフィリエイトあり(): void {
		// この設定より前に保存したプラットフォームは、すべて提携ありの前提。
		$this->assertTrue( PlatformDefinition::fromArray( array( 'code' => 'hulu' ) )->affiliate );
	}

	/**
	 * @dataProvider falseValues
	 */
	public function test_fromArrayでfalse相当の値ならアフィリエイトなし( mixed $value ): void {
		$definition = PlatformDefinition::fromArray(
			array(
				'code'      => 'netflix',
				'affiliate' => $value,
			)
		);

		$this->assertFalse( $definition->affiliate );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function falseValues(): array {
		return array(
			'bool'         => array( false ),
			'string false' => array( 'false' ),
			'string 0'     => array( '0' ),
			'int 0'        => array( 0 ),
			'empty'        => array( '' ),
		);
	}

	public function test_toArrayとfromArrayで往復しても保たれる(): void {
		$definition = new PlatformDefinition( 'netflix', 'Netflix', 'manual', 1, true, array( 'vod' ), '見る', '#e50914', '#ffffff', affiliate: false );

		$this->assertFalse( PlatformDefinition::fromArray( $definition->toArray() )->affiliate );
	}

	public function test_生存確認の方法は既定でnone(): void {
		$this->assertSame( 'none', PlatformDefinition::fromArray( array( 'code' => 'hulu' ) )->linkCheck );
	}

	public function test_生存確認の方法は往復で保たれ知らない値はnoneになる(): void {
		$definition = new PlatformDefinition( 'disney-plus', 'Disney+', 'manual', 1, true, array( 'vod' ), '見る', '#000000', '#ffffff', linkCheck: 'http_status' );

		$this->assertSame( 'http_status', PlatformDefinition::fromArray( $definition->toArray() )->linkCheck );
		$this->assertSame(
			'none',
			PlatformDefinition::fromArray(
				array(
					'code'      => 'x',
					'linkCheck' => 'crawl',
				)
			)->linkCheck
		);
	}
}
