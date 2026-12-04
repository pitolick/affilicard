<?php
declare(strict_types=1);

namespace Affilicard\Queue;

use Affilicard\Settings\GeneralSettings;

/**
 * API の利用記録（ApiUsage の日次集計・PauseHistory の停止の履歴・PriceFreshnessLog の価格の鮮度）をまとめて扱う。
 *
 * - 設定「記録を残す日数」を短くして保存したら、その場で古い記録を捨てる（次に記録されるまで待たない。
 *   記録を OFF にしている間や呼び出しの無い account では書き込みが起きず、古い記録が残り続けるため）。
 * - 更新キューの画面の「記録を消す」で記録を消す。
 *
 * どちらも、保存されている option の前方一致で account を探す（登録から外れた account の記録も
 * 取り残さない。アンインストールと同じ範囲）。
 *
 * 記録を OFF にしても今ある記録は消さない（消すのは利用者が「記録を消す」を押したときだけ）。
 */
final class ApiLog {

	public static function register(): void {
		// 一度も保存していないサイトの最初の保存は update_option ではなく add_option になる。
		add_action(
			'add_option_' . GeneralSettings::OPTION_KEY,
			static function ( $option, $value ): void {
				self::onSettingsUpdated( null, $value, time() );
			},
			10,
			2
		);
		add_action(
			'update_option_' . GeneralSettings::OPTION_KEY,
			static function ( $oldValue, $newValue ): void {
				self::onSettingsUpdated( $oldValue, $newValue, time() );
			},
			10,
			2
		);
	}

	/**
	 * 設定の保存後に呼ぶ。残す日数が短くなったときだけ古い記録を捨てる。
	 *
	 * @param mixed $oldValue 保存前の affilicard_general（初めての保存なら null＝既定値）。
	 * @param mixed $newValue 保存後の affilicard_general。
	 */
	public static function onSettingsUpdated( $oldValue, $newValue, int $now ): void {
		if ( GeneralSettings::retentionDaysFrom( $newValue ) >= GeneralSettings::retentionDaysFrom( $oldValue ) ) {
			return;
		}
		foreach ( self::storedAccounts() as $account ) {
			ApiUsage::prune( $account, $now );
			PauseHistory::prune( $account, $now );
			PriceFreshnessLog::prune( $account, $now );
		}
	}

	/**
	 * すべての account の記録を消す（今の停止＝AccountPause の記録は消さない）。
	 *
	 * 掃引の途中の集計（FreshnessTally）も消す。残すと、消す前に数えた件数が次に終わった周回の記録に
	 * 戻ってくる。消した後の周回は続きの位置が分からないので記録せず、次の先頭からの周回から記録し直す。
	 */
	public static function deleteAll(): void {
		foreach ( self::storedAccounts() as $account ) {
			ApiUsage::delete( $account );
			PauseHistory::delete( $account );
			PriceFreshnessLog::delete( $account );
		}
		delete_option( FreshnessTally::OPTION_KEY );
	}

	/**
	 * 記録を保存している account コード。
	 *
	 * @return list<string>
	 */
	public static function storedAccounts(): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$accounts = array();
		foreach ( array( ApiUsage::OPTION_PREFIX, PauseHistory::OPTION_PREFIX, PriceFreshnessLog::OPTION_PREFIX, PriceFreshnessLog::PASSES_OPTION_PREFIX ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- option 名の前方一致の一覧は API が無い。値は delete_option / get_option で扱う。
			$names = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( $prefix ) . '%'
				)
			);
			foreach ( (array) $names as $name ) {
				$account = substr( (string) $name, strlen( $prefix ) );
				if ( '' !== $account ) {
					$accounts[ $account ] = true;
				}
			}
		}
		return array_keys( $accounts );
	}
}
