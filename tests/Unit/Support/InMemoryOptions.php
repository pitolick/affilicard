<?php
declare(strict_types=1);

namespace Affilicard\Tests\Unit\Support;

use WP_Mock;

/**
 * option をテストの中だけのメモリに読み書きする（get/update/delete_option・WP のリクエスト内キャッシュ）。
 *
 * get_option はキャッシュ（$cachedOptions）にあればそれを返し、無ければ保存先（$options）から読んで覚える。
 * 別のワーカーが書いたことを再現するときは $options だけを書き換える。
 */
trait InMemoryOptions {

	/** @var array<string, mixed> 保存先（DB にあたる）。 */
	private array $options = array();

	/** @var array<string, mixed> リクエスト内キャッシュ。 */
	private array $cachedOptions = array();

	private function stubOptions(): void {
		$this->options       = array();
		$this->cachedOptions = array();
		WP_Mock::userFunction( 'get_option' )->andReturnUsing(
			function ( $key, $default = false ) {
				if ( array_key_exists( $key, $this->cachedOptions ) ) {
					return $this->cachedOptions[ $key ];
				}
				if ( ! array_key_exists( $key, $this->options ) ) {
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
		WP_Mock::userFunction( 'wp_cache_get' )->andReturn( false );
		WP_Mock::userFunction( 'wp_cache_set' )->andReturn( true );
		WP_Mock::userFunction( 'wp_date' )->andReturnUsing( static fn( $format, $ts ) => gmdate( $format, $ts ) );
	}

	/**
	 * 設定（affilicard_general）の API の利用記録の項目を保存する。
	 */
	private function setApiLogSettings( bool $enabled, int $retentionDays ): void {
		$this->options[ \Affilicard\Settings\GeneralSettings::OPTION_KEY ] = array(
			'api_log_enabled'        => $enabled,
			'api_log_retention_days' => $retentionDays,
		);
		unset( $this->cachedOptions[ \Affilicard\Settings\GeneralSettings::OPTION_KEY ] );
	}
}
