<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Support;

use Mockery;
use WP_Mock;

/**
 * option をテストの中だけのメモリに読み書きする（get/update/delete_option・WP のリクエスト内キャッシュ）。
 *
 * get_option はキャッシュ（$cachedOptions）にあればそれを返し、無ければ保存先（$options）から読んで覚える
 * （無い option は notoptions に覚える）。別のワーカーが書いたことを再現するときは $options だけを書き換える。
 * 日付はサイトのタイムゾーン（wp_timezone()・既定 UTC。setSiteTimezone() で変える）で区切る。
 */
trait InMemoryOptions {

	/** @var array<string, mixed> 保存先（DB にあたる）。 */
	private array $options = array();

	/** @var array<string, mixed> リクエスト内キャッシュ。 */
	private array $cachedOptions = array();

	/** @var array<string, bool> 「無い」と覚えている option（WP の notoptions）。 */
	private array $notoptions = array();


	private function stubOptions(): void {
		$this->options       = array();
		$this->cachedOptions = array();
		$this->notoptions    = array();
		unset( $GLOBALS['affilicard_test_timezone'] );
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $key, $default = false ) {
				if ( isset( $this->notoptions[ $key ] ) ) {
					return $default;
				}
				if ( array_key_exists( $key, $this->cachedOptions ) ) {
					return $this->cachedOptions[ $key ];
				}
				if ( ! array_key_exists( $key, $this->options ) ) {
					$this->notoptions[ $key ] = true;
					return $default;
				}
				$this->cachedOptions[ $key ] = $this->options[ $key ];
				return $this->options[ $key ];
			}
		);
		WP_Mock::userFunction( 'update_option' )->andReturnUsing(
			function ( $key, $value ) {
				$this->options[ $key ]       = $value;
				$this->cachedOptions[ $key ] = $value;
				unset( $this->notoptions[ $key ] );
				return true;
			}
		);
		WP_Mock::userFunction( 'delete_option' )->andReturnUsing(
			function ( $key ) {
				unset( $this->options[ $key ], $this->cachedOptions[ $key ] );
				return true;
			}
		);
		WP_Mock::userFunction( 'wp_cache_delete' )->andReturnUsing(
			function ( $key, $group ) {
				if ( 'options' === $group ) {
					unset( $this->cachedOptions[ $key ] );
				}
				return true;
			}
		);
		WP_Mock::userFunction( 'wp_cache_get' )->andReturnUsing(
			fn( $key, $group ) => ( 'notoptions' === $key && 'options' === $group ) ? $this->notoptions : false
		);
		WP_Mock::userFunction( 'wp_cache_set' )->andReturnUsing(
			function ( $key, $value, $group ) {
				if ( 'notoptions' === $key && 'options' === $group ) {
					$this->notoptions = $value;
				}
				return true;
			}
		);
		WP_Mock::userFunction( 'wp_date' )->andReturnUsing(
			static fn( $format, $ts ) => ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() )->format( $format )
		);
	}

	/**
	 * option 名の前方一致の一覧（ApiLog::storedAccounts が $wpdb で読む）を、保存先（$options）から返す。
	 * 使ったテストは tearDown で tearDownStoredAccounts() を呼ぶ（$wpdb のモックを残さない）。
	 */
	private function stubStoredAccounts(): void {
		$wpdb          = Mockery::mock();
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( string $text ): string => $text );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $query, $arg ): string => (string) $arg );
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			fn( string $like ): array => array_values(
				array_filter(
					array_keys( $this->options ),
					static fn( string $name ): bool => str_starts_with( $name, rtrim( $like, '%' ) )
				)
			)
		);
		$GLOBALS['wpdb'] = $wpdb;
	}

	private function tearDownStoredAccounts(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['affilicard_test_timezone'] );
	}

	/**
	 * サイトのタイムゾーンを変える（テストの終わりに tearDownStoredAccounts() か stubOptions() で戻る）。
	 */
	private function setSiteTimezone( string $timezone ): void {
		$GLOBALS['affilicard_test_timezone'] = $timezone;
	}

	/**
	 * 設定（affilicard_general）の API の利用記録の項目を、別のリクエストが保存したものとして保存先だけに書く
	 * （このワーカーのリクエスト内キャッシュは古いまま残す）。
	 */
	private function setApiLogSettingsFromAnotherWorker( bool $enabled, int $retentionDays ): void {
		$this->options[ \Affilicard\Settings\GeneralSettings::OPTION_KEY ] = array(
			'api_log_enabled'        => $enabled,
			'api_log_retention_days' => $retentionDays,
		);
	}

	/**
	 * 設定（affilicard_general）の API の利用記録の項目を保存する。
	 */
	private function setApiLogSettings( bool $enabled, int $retentionDays ): void {
		$this->options[ \Affilicard\Settings\GeneralSettings::OPTION_KEY ] = array(
			'api_log_enabled'        => $enabled,
			'api_log_retention_days' => $retentionDays,
		);
		unset( $this->cachedOptions[ \Affilicard\Settings\GeneralSettings::OPTION_KEY ], $this->notoptions[ \Affilicard\Settings\GeneralSettings::OPTION_KEY ] );
	}
}
