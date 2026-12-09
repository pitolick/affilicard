<?php
declare(strict_types=1);

namespace Affilicard\LinkCheck;

use Affilicard\Platform\PlatformDefinition;

/**
 * 作品ページ（regular_url）が今もあるかを HTTP で確かめる（#199）。
 *
 * **アフィリエイトのリンクは開かない。** 開くのは作品ページだけで、そのホストがプラットフォームの
 * `linkHosts`（サービスのドメイン）に一致するときに限る。ASP の中継 URL（クリックの計測）を開くと
 * 自己クリックになり、ASP の規約に触れる。転送の先も同じドメインの中だけ追う。
 *
 * 判定（{@see LinkCheckMethod::HTTP_STATUS}）:
 * - 2xx                         → ALIVE
 * - 404・410                    → GONE
 * - それ以外（403・429・5xx・通信の失敗・ほかのドメインへの転送・転送が多すぎる）→ UNKNOWN（何も変えない）
 */
final class LinkProbe {

	public const ALIVE   = 'alive';
	public const GONE    = 'gone';
	public const UNKNOWN = 'unknown';

	/** 追う転送の回数の上限。 */
	private const MAX_REDIRECTS = 3;

	/** 1 回の読み込みの待ち時間（秒）。 */
	private const TIMEOUT = 10;

	/**
	 * @param list<string> $allowedHosts サービスのドメイン（{@see \Affilicard\Platform\PlatformDefinition::$linkHosts}）。
	 */
	public static function probe( string $url, array $allowedHosts, string $method = LinkCheckMethod::HTTP_STATUS ): string {
		if ( LinkCheckMethod::HTTP_STATUS !== $method || ! self::isCheckable( $url, $allowedHosts ) ) {
			return self::UNKNOWN;
		}

		$current = $url;
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$response = wp_remote_get(
				$current,
				array(
					'timeout'             => self::TIMEOUT,
					// 転送は自分で追う（ほかのドメインへ行かないことを確かめるため）。
					'redirection'         => 0,
					'user-agent'          => self::userAgent(),
					// 本文は判定に使わない。大きなページを丸ごと読まない。
					'limit_response_size' => 65536,
				)
			);
			if ( is_wp_error( $response ) ) {
				return self::UNKNOWN;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 300 ) {
				return self::ALIVE;
			}
			if ( 404 === $code || 410 === $code ) {
				return self::GONE;
			}
			if ( $code >= 300 && $code < 400 ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				$next     = is_string( $location ) ? self::resolve( $current, $location ) : '';
				if ( '' === $next || ! self::isCheckable( $next, $allowedHosts ) ) {
					return self::UNKNOWN;
				}
				$current = $next;
				continue;
			}
			return self::UNKNOWN;
		}
		return self::UNKNOWN;
	}

	/**
	 * 確かめてよい URL か（http(s) で、ホストがサービスのドメインに一致する）。
	 *
	 * @param list<string> $allowedHosts
	 */
	public static function isCheckable( string $url, array $allowedHosts ): bool {
		if ( array() === $allowedHosts ) {
			return false;
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) || ! is_string( $host ) ) {
			return false;
		}
		// テンプレートの適用（OfferUrl）と同じ一致の規則を使う。
		return PlatformDefinition::hostMatches( strtolower( $host ), $allowedHosts );
	}

	/**
	 * 転送先（相対パスもある）を絶対 URL にする。読めなければ空文字。
	 */
	private static function resolve( string $base, string $location ): string {
		$location = trim( $location );
		if ( '' === $location ) {
			return '';
		}
		if ( 1 === preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$scheme = wp_parse_url( $base, PHP_URL_SCHEME );
		$host   = wp_parse_url( $base, PHP_URL_HOST );
		if ( ! is_string( $scheme ) || ! is_string( $host ) ) {
			return '';
		}
		if ( str_starts_with( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}
		if ( str_starts_with( $location, '/' ) ) {
			return $scheme . '://' . $host . $location;
		}
		// 相対パス（まれ）は扱わない（確認できなかった扱い）。
		return '';
	}

	/**
	 * 誰が確かめに来たか分かる User-Agent。
	 */
	private static function userAgent(): string {
		$version = defined( 'AFFILICARD_VERSION' ) ? (string) AFFILICARD_VERSION : 'dev';
		return 'affilicard-link-check/' . $version . ' (+' . home_url( '/' ) . ')';
	}
}
