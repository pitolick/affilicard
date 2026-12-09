<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\LinkCheck;

use Affilicard\LinkCheck\LinkCheckScheduler;
use Affilicard\Settings\GeneralSettings;
use WP_Mock;
use WP_Mock\Tools\TestCase;

final class LinkCheckSchedulerTest extends TestCase {

	public function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
	}

	public function tearDown(): void {
		WP_Mock::tearDown();
		\Mockery::close();
		parent::tearDown();
	}

	private function stubEnabled( bool $enabled ): void {
		WP_Mock::userFunction( 'get_option' )
			->with( GeneralSettings::OPTION_KEY, array() )
			->andReturn( array( 'link_check_enabled' => $enabled ) );
	}

	public function test_ONで未登録なら1時間ごとに登録する(): void {
		$this->stubEnabled( true );
		WP_Mock::userFunction( 'wp_next_scheduled' )->with( LinkCheckScheduler::HOOK )->andReturn( false );
		WP_Mock::userFunction( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'hourly', LinkCheckScheduler::HOOK )->andReturn( true );

		LinkCheckScheduler::reconcile();

		$this->assertConditionsMet();
	}

	public function test_ONで登録済みなら何もしない(): void {
		$this->stubEnabled( true );
		WP_Mock::userFunction( 'wp_next_scheduled' )->with( LinkCheckScheduler::HOOK )->andReturn( 1_800_000_000 );
		WP_Mock::userFunction( 'wp_schedule_event' )->never();

		LinkCheckScheduler::reconcile();

		$this->assertConditionsMet();
	}

	public function test_OFFなら登録を外す(): void {
		$this->stubEnabled( false );
		WP_Mock::userFunction( 'wp_next_scheduled' )->with( LinkCheckScheduler::HOOK )->andReturn( 1_800_000_000 );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook' )->once()->with( LinkCheckScheduler::HOOK )->andReturn( 1 );

		LinkCheckScheduler::reconcile();

		$this->assertConditionsMet();
	}

	public function test_clearはフックの予定をすべて外す(): void {
		WP_Mock::userFunction( 'wp_unschedule_hook' )->once()->with( LinkCheckScheduler::HOOK )->andReturn( 1 );

		LinkCheckScheduler::clear();

		$this->assertConditionsMet();
	}
}
