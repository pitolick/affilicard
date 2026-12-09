<?php
declare(strict_types=1);

namespace Affilicard\LinkCheck;

use Affilicard\Settings\GeneralSettings;

/**
 * リンクの生存確認（#199）の WP-Cron イベントを、設定に合わせて登録・解除する。
 *
 * 1 時間ごとに {@see LinkCheckRunner::run()} を呼ぶ。1 回で確かめるのは少しだけなので、
 * 対象が多いサイトでも負荷が一度に集中しない。設定が OFF のあいだはイベントを置かない。
 */
final class LinkCheckScheduler {

	public const HOOK = 'affilicard_link_check';

	public static function register( callable $handler ): void {
		add_action( self::HOOK, $handler );
	}

	public static function reconcile(): void {
		$current = wp_next_scheduled( self::HOOK );
		if ( ! GeneralSettings::isLinkCheckEnabled() ) {
			if ( false !== $current ) {
				wp_clear_scheduled_hook( self::HOOK );
			}
			return;
		}
		if ( false === $current ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		}
	}

	public static function clear(): void {
		wp_unschedule_hook( self::HOOK );
	}
}
