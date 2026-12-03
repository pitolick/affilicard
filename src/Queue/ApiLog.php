<?php
declare(strict_types=1);

namespace Affilicard\Queue;

use Affilicard\Account\AccountRegistry;
use Affilicard\Settings\GeneralSettings;

/**
 * API の利用記録（ApiUsage の日次集計・PauseHistory の停止の履歴）をまとめて扱う。
 *
 * - 設定「記録を残す日数」を短くしたら、その場で古い記録を捨てる（次に記録されるまで待たない。
 *   記録を OFF にしている間は書き込みが起きず、古い記録が残り続けるため）。
 * - 更新キューの画面の「記録を消す」で、すべての account の記録を消す。
 *
 * 記録を OFF にしても今ある記録は消さない（消すのは利用者が「記録を消す」を押したときだけ）。
 */
final class ApiLog {

	/**
	 * 記録を持ちうる account コード（自動更新の対象と、登録されている account）。
	 *
	 * @param list<string> $automaticAccountCodes
	 * @return list<string>
	 */
	public static function accountCodes( array $automaticAccountCodes, AccountRegistry $registry ): array {
		return array_values( array_unique( array_merge( $automaticAccountCodes, $registry->codes() ) ) );
	}

	/**
	 * @param list<string> $accounts 記録を持ちうる account コード（accountCodes()）。
	 */
	public static function register( array $accounts ): void {
		add_action(
			'update_option_' . GeneralSettings::OPTION_KEY,
			static function ( $oldValue, $newValue ) use ( $accounts ): void {
				self::onSettingsUpdated( $accounts, $oldValue, $newValue, time() );
			},
			10,
			2
		);
	}

	/**
	 * 設定の保存後に呼ぶ。残す日数が短くなったときだけ古い記録を捨てる。
	 *
	 * @param list<string> $accounts
	 * @param mixed        $oldValue 保存前の affilicard_general。
	 * @param mixed        $newValue 保存後の affilicard_general。
	 */
	public static function onSettingsUpdated( array $accounts, $oldValue, $newValue, int $now ): void {
		if ( GeneralSettings::retentionDaysFrom( $newValue ) >= GeneralSettings::retentionDaysFrom( $oldValue ) ) {
			return;
		}
		self::prune( $accounts, $now );
	}

	/**
	 * @param list<string> $accounts
	 */
	public static function prune( array $accounts, int $now ): void {
		foreach ( $accounts as $account ) {
			ApiUsage::prune( $account, $now );
			PauseHistory::prune( $account, $now );
		}
	}

	/**
	 * @param list<string> $accounts
	 */
	public static function delete( array $accounts ): void {
		foreach ( $accounts as $account ) {
			ApiUsage::delete( $account );
			PauseHistory::delete( $account );
		}
	}
}
