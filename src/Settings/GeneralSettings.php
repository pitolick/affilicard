<?php
declare(strict_types=1);

namespace Affilicard\Settings;

/**
 * `affilicard_general` オプションを読み書きする。
 *
 * オプションが未設定の場合は DEFAULTS を返す。update() は部分更新（merge）として動作する。
 */
final class GeneralSettings {

	public const OPTION_KEY = 'affilicard_general';

	public const DEFAULTS = array(
		'cache_ttl_seconds'        => 86400,
		'default_product_type'     => 'generic',
		// 既定 ON: 自動更新は本プラグインの中核（価格を規約準拠の 24h 以内に保つ）。新規 install で
		// 自動取得プロバイダ未設定なら掃引は何も積まず無害（空回りの WP-Cron イベントのみ）。既に
		// cron_enabled を保存済みのサイトはこの既定変更の影響を受けない（保存値が優先）。
		'cron_enabled'             => true,
		'refresh_interval_hours'   => 3,
		'schema_version'           => 2,
		'queue_paused'             => false,
		'queue_depth_cap'          => 500,
		'throttle_overrides'       => array(),
		'retention_done_hours'     => 24,
		'retention_failed_days'    => 7,
		// すべてのカードで商品画像を描画しない。
		'hide_product_images'      => false,
		'stocktake_enabled'        => true,
		'stocktake_days'           => 180,
		'fallback_on_terminal'     => false,
		// ストアが成人向けと判定した商品のカードを R18 表示（18+ バッジ＋ぼかし）にする。
		// R18 向けのサイトで使うときは OFF にすれば、商品ごとに外して回らずに済む。
		'store_adult_r18'          => true,
		// API の利用記録（日ごとの呼び出し・429・403 の回数と、上限・利用条件での停止の履歴）を残すか。
		// OFF にしても今ある記録は消さない（新しく足さないだけ）。消すのは更新キュー画面のボタン。
		'api_log_enabled'          => true,
		// API の利用記録を残す日数（1〜365）。
		'api_log_retention_days'   => 7,
		// 本文のテキストリンク（affilicard リンク）でどのストアを出すか（#228）。
		// 空＝カードの並び順で、表示できる最初のストア。platform code を入れるとそのストアを優先する。
		'text_link_prefer'         => '',
		// 優先するストアで出せないとき、カードの並び順で次のストアに切り替えるか（優先が空なら使わない）。
		'text_link_fallback'       => true,
		// 手入力の購入リンクの作品ページが今もあるかを定期的に確かめる（#199）。新しく入れたサイトでは OFF。
		// 確かめる方法はプラットフォームごと（linkCheck）。無くなった購入リンクはカードに出さない。
		'link_check_enabled'       => false,
		// 同じ購入リンクを確かめ直す間隔（日。1〜90）。
		'link_check_interval_days' => 7,
	);

	private const MIN_TTL = 60;
	private const MAX_TTL = 2592000;

	/** リンクの生存確認の間隔（日）の範囲。 */
	public const LINK_CHECK_INTERVAL_MIN = 1;
	public const LINK_CHECK_INTERVAL_MAX = 90;

	/** API の利用記録を残す日数の範囲。 */
	public const API_LOG_RETENTION_MIN = 1;
	public const API_LOG_RETENTION_MAX = 365;

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return self::merge( $stored );
	}

	public static function isCronEnabled(): bool {
		$settings = self::get();
		return ! empty( $settings['cron_enabled'] );
	}

	/** リンクの生存確認（#199）が ON か。 */
	public static function isLinkCheckEnabled(): bool {
		$settings = self::get();
		return ! empty( $settings['link_check_enabled'] );
	}

	/** リンクの生存確認の間隔（日）。 */
	public static function linkCheckIntervalDays(): int {
		$settings = self::get();
		return (int) $settings['link_check_interval_days'];
	}

	public static function refreshIntervalHours(): int {
		$settings = self::get();
		return (int) $settings['refresh_interval_hours'];
	}

	/**
	 * 新しい商品の既定のタイプ（設定「既定の商品タイプ」）。
	 *
	 * 使い方は {@see \Affilicard\Types\DefaultProductType}（編集画面で作る商品・自動で作る商品）。
	 */
	public static function defaultProductType(): string {
		return (string) self::get()['default_product_type'];
	}

	/**
	 * すべてのカードで商品画像を描画しないか（既定 false）。
	 *
	 * ブロック属性 `hideMedia` が明示されていればそちらが優先される。
	 */
	public static function hidesProductImages(): bool {
		return ! empty( self::get()['hide_product_images'] );
	}

	/**
	 * ストアの成人向け判定で R18 表示にするか（サイト全体の既定。ブロックごとに上書きできる）。
	 */
	public static function followsStoreAdultFlag(): bool {
		return ! empty( self::get()['store_adult_r18'] );
	}

	/**
	 * API の利用記録を残すか（既定 true）。
	 *
	 * API を呼ぶたびに読むので、get() を通さず保存値だけを見る（get() は商品タイプの一覧まで組み立てる）。
	 * 長く動くワーカー（WP-CLI の Action Scheduler 実行など）では、設定の変更が届くのは
	 * 次のプロセスからになることがある（option をリクエスト内でキャッシュしているため）。
	 */
	public static function isApiLogEnabled(): bool {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) || ! array_key_exists( 'api_log_enabled', $stored ) ) {
			return (bool) self::DEFAULTS['api_log_enabled'];
		}
		// wp-cli 等で文字列の "false" が入っても OFF と読む（get() と同じ正規化）。
		return (bool) rest_sanitize_boolean( $stored['api_log_enabled'] );
	}

	/**
	 * API の利用記録を残す日数（1〜365・既定 7）。isApiLogEnabled() と同じく保存値だけを見る。
	 */
	public static function apiLogRetentionDays(): int {
		return self::retentionDaysFrom( get_option( self::OPTION_KEY, array() ) );
	}

	/**
	 * 「API の利用記録を残す日数」として受け付ける値か（1〜365 の整数。数字だけの文字列も可）。
	 *
	 * @param mixed $value
	 */
	public static function isValidApiLogRetentionDays( $value ): bool {
		if ( is_int( $value ) ) {
			$days = $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^\d+$/', trim( $value ) ) ) {
			$days = (int) trim( $value );
		} else {
			return false;
		}
		return $days >= self::API_LOG_RETENTION_MIN && $days <= self::API_LOG_RETENTION_MAX;
	}

	/**
	 * 設定の値（affilicard_general の配列）から、API の利用記録を残す日数を取り出す。
	 * 数でない・未設定なら既定値、範囲の外なら 1〜365 に収める。
	 *
	 * @param mixed $settings
	 */
	public static function retentionDaysFrom( $settings ): int {
		$days = is_array( $settings ) ? ( $settings['api_log_retention_days'] ?? null ) : null;
		if ( ! is_numeric( $days ) ) {
			return (int) self::DEFAULTS['api_log_retention_days'];
		}
		return max( self::API_LOG_RETENTION_MIN, min( self::API_LOG_RETENTION_MAX, (int) $days ) );
	}

	public static function isQueuePaused(): bool {
		return ! empty( self::get()['queue_paused'] );
	}

	public static function queueDepthCap(): int {
		return (int) self::get()['queue_depth_cap'];
	}

	/**
	 * v2.4.0: throttle_overrides は account コード（例: 'rakuten', 'dmm'）で引く
	 * （レート制限は provider ではなく共有 API＝account 単位でかかるため）。
	 */
	public static function throttleOverrideMs( string $account ): int {
		$ov = self::get()['throttle_overrides'];
		return is_array( $ov ) && isset( $ov[ $account ] ) ? max( 0, (int) $ov[ $account ] ) : 0;
	}

	public static function retentionDoneHours(): int {
		return (int) self::get()['retention_done_hours'];
	}

	public static function retentionFailedDays(): int {
		return (int) self::get()['retention_failed_days'];
	}

	public static function isStocktakeEnabled(): bool {
		return (bool) self::get()['stocktake_enabled'];
	}

	public static function stocktakeDays(): int {
		return max( 1, (int) self::get()['stocktake_days'] );
	}

	/**
	 * 恒久エラー（商品が見つからない）の購入リンクを飛ばして次を表示するか。
	 *
	 * 既定 OFF。ON にしない限り、v3 以前と同じく常に先頭の購入リンクを使う。
	 */
	public static function fallbackOnTerminal(): bool {
		$settings = self::get();
		return ! empty( $settings['fallback_on_terminal'] );
	}

	/**
	 * 本文のテキストリンクで優先するストアの platform code。空ならカードの並び順（#228）。
	 */
	public static function textLinkPrefer(): string {
		$settings = self::get();
		return (string) $settings['text_link_prefer'];
	}

	/**
	 * 本文のテキストリンクで、優先するストアが出せないときに並び順で切り替えるか（#228）。
	 */
	public static function textLinkFallback(): bool {
		$settings = self::get();
		return ! empty( $settings['text_link_fallback'] );
	}

	/**
	 * platform code の形（英小文字・数字・_・-）にそろえる。sanitize_key と同じ規則（option を読むたびに
	 * 通るので、WP の関数に頼らない）。
	 *
	 * @param mixed $value
	 */
	public static function platformCode( $value ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( is_scalar( $value ) ? (string) $value : '' ) );
	}

	/**
	 * 部分更新する。値ごとに sanitize した上で current と merge し、update_option で保存する。
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public static function update( array $values ): array {
		$current = self::get();

		// 数でない「残す日数」は捨てて今の値を残す（既定値や最短の日数に倒すと、短くしたとみなされて
		// 記録をその場で消してしまう）。範囲の外の数は sanitize() で 1〜365 に収める。
		if ( array_key_exists( 'api_log_retention_days', $values ) && ! is_numeric( $values['api_log_retention_days'] ) ) {
			unset( $values['api_log_retention_days'] );
		}

		// 確認の間隔も同じ。数でない値で既定の 7 日へ戻すと、長くしていた間隔が黙って短くなる。
		if ( array_key_exists( 'link_check_interval_days', $values ) && ! is_numeric( $values['link_check_interval_days'] ) ) {
			unset( $values['link_check_interval_days'] );
		}

		$sanitized = self::sanitize( array_merge( $current, $values ) );

		update_option( self::OPTION_KEY, $sanitized, false );

		return $sanitized;
	}

	/**
	 * @param array<string, mixed> $stored
	 * @return array<string, mixed>
	 */
	private static function merge( array $stored ): array {
		$merged = self::DEFAULTS;
		foreach ( self::DEFAULTS as $key => $_default ) {
			if ( array_key_exists( $key, $stored ) ) {
				$merged[ $key ] = $stored[ $key ];
			}
		}
		return self::sanitize( $merged );
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private static function sanitize( array $values ): array {
		$ttl = isset( $values['cache_ttl_seconds'] ) ? (int) $values['cache_ttl_seconds'] : self::DEFAULTS['cache_ttl_seconds'];
		if ( $ttl < self::MIN_TTL ) {
			$ttl = self::MIN_TTL;
		}
		if ( $ttl > self::MAX_TTL ) {
			$ttl = self::MAX_TTL;
		}

		$type = isset( $values['default_product_type'] ) ? (string) $values['default_product_type'] : self::DEFAULTS['default_product_type'];
		// 選べるのは登録済みの商品タイプ（4.4.0 までは generic / ebook の直書きで、動画配信を捨てていた）。
		if ( ! in_array( $type, \Affilicard\Plugin::buildProductTypeRegistry()->codes(), true ) ) {
			$type = self::DEFAULTS['default_product_type'];
		}

		$cron_enabled = isset( $values['cron_enabled'] ) ? (bool) $values['cron_enabled'] : (bool) self::DEFAULTS['cron_enabled'];

		$refresh_interval_hours = isset( $values['refresh_interval_hours'] ) ? (int) $values['refresh_interval_hours'] : (int) self::DEFAULTS['refresh_interval_hours'];
		if ( $refresh_interval_hours < 1 ) {
			$refresh_interval_hours = (int) self::DEFAULTS['refresh_interval_hours'];
		}

		$schema_version = isset( $values['schema_version'] ) ? (int) $values['schema_version'] : (int) self::DEFAULTS['schema_version'];

		$queue_paused    = ! empty( $values['queue_paused'] );
		$queue_depth_cap = isset( $values['queue_depth_cap'] ) ? max( 1, (int) $values['queue_depth_cap'] ) : self::DEFAULTS['queue_depth_cap'];

		$overrides_raw      = isset( $values['throttle_overrides'] ) && is_array( $values['throttle_overrides'] ) ? $values['throttle_overrides'] : array();
		$throttle_overrides = array();
		foreach ( $overrides_raw as $account => $ms ) {
			$throttle_overrides[ (string) $account ] = max( 0, (int) $ms );
		}

		$hide_product_images = ! empty( $values['hide_product_images'] );

		$retention_done_hours  = isset( $values['retention_done_hours'] ) ? max( 1, (int) $values['retention_done_hours'] ) : self::DEFAULTS['retention_done_hours'];
		$retention_failed_days = isset( $values['retention_failed_days'] ) ? max( 1, (int) $values['retention_failed_days'] ) : self::DEFAULTS['retention_failed_days'];

		$stocktake_enabled = isset( $values['stocktake_enabled'] ) ? (bool) $values['stocktake_enabled'] : (bool) self::DEFAULTS['stocktake_enabled'];
		// 0 や負数を許すと基準日との比較が常に真になり、全商品が即座に棚卸しされて
		// 価格が一斉に消える。無効化は stocktake_enabled が担うため 0 に意味を持たせない。
		$stocktake_days = isset( $values['stocktake_days'] ) ? max( 1, (int) $values['stocktake_days'] ) : (int) self::DEFAULTS['stocktake_days'];

		// PUT /affilicard/v1/settings は args/sanitize_callback を持たないため、REST body の
		// 文字列 "false" がそのまま届く。`! empty()` は非空文字列を truthy とみなすため
		// "false" が ON として保存されてしまう。rest_sanitize_boolean() で正規化する
		// ことで、REST 経由・GeneralSettings::update() 直接呼び出しの両方を一箇所で正しくする。
		$fallback_on_terminal = isset( $values['fallback_on_terminal'] )
			? rest_sanitize_boolean( $values['fallback_on_terminal'] )
			: (bool) self::DEFAULTS['fallback_on_terminal'];

		$store_adult_r18 = isset( $values['store_adult_r18'] )
			? rest_sanitize_boolean( $values['store_adult_r18'] )
			: (bool) self::DEFAULTS['store_adult_r18'];

		$api_log_enabled = isset( $values['api_log_enabled'] )
			? rest_sanitize_boolean( $values['api_log_enabled'] )
			: (bool) self::DEFAULTS['api_log_enabled'];

		$api_log_retention_days = self::retentionDaysFrom( $values );

		$text_link_prefer   = isset( $values['text_link_prefer'] ) ? self::platformCode( $values['text_link_prefer'] ) : '';
		$text_link_fallback = isset( $values['text_link_fallback'] )
			? rest_sanitize_boolean( $values['text_link_fallback'] )
			: (bool) self::DEFAULTS['text_link_fallback'];

		$link_check_enabled = isset( $values['link_check_enabled'] )
			? rest_sanitize_boolean( $values['link_check_enabled'] )
			: (bool) self::DEFAULTS['link_check_enabled'];

		$link_check_interval_days = isset( $values['link_check_interval_days'] ) && is_numeric( $values['link_check_interval_days'] )
			? (int) $values['link_check_interval_days']
			: (int) self::DEFAULTS['link_check_interval_days'];
		$link_check_interval_days = max( self::LINK_CHECK_INTERVAL_MIN, min( self::LINK_CHECK_INTERVAL_MAX, $link_check_interval_days ) );

		return array(
			'cache_ttl_seconds'        => $ttl,
			'default_product_type'     => $type,
			'cron_enabled'             => $cron_enabled,
			'refresh_interval_hours'   => $refresh_interval_hours,
			'schema_version'           => $schema_version,
			'queue_paused'             => $queue_paused,
			'queue_depth_cap'          => $queue_depth_cap,
			'throttle_overrides'       => $throttle_overrides,
			'retention_done_hours'     => $retention_done_hours,
			'retention_failed_days'    => $retention_failed_days,
			'hide_product_images'      => $hide_product_images,
			'stocktake_enabled'        => $stocktake_enabled,
			'stocktake_days'           => $stocktake_days,
			'fallback_on_terminal'     => $fallback_on_terminal,
			'store_adult_r18'          => $store_adult_r18,
			'api_log_enabled'          => $api_log_enabled,
			'api_log_retention_days'   => $api_log_retention_days,
			'text_link_prefer'         => $text_link_prefer,
			'text_link_fallback'       => $text_link_fallback,
			'link_check_enabled'       => $link_check_enabled,
			'link_check_interval_days' => $link_check_interval_days,
		);
	}
}
