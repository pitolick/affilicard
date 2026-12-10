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
 * **robots.txt で禁止されたページも開かない**（{@see RobotsPolicy}）。転送の先も 1 回ごとに確かめる。
 *
 * 判定（{@see LinkCheckMethod::HTTP_STATUS}）:
 * - 2xx                         → ALIVE
 * - 404・410                    → GONE
 * - それ以外（403・429・5xx・通信の失敗・ほかのドメインへの転送・転送が多すぎる・robots.txt で禁止）→ UNKNOWN（何も変えない）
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
		$domain = self::matchedDomain( $url, $allowedHosts );
		if ( LinkCheckMethod::HTTP_STATUS !== $method || null === $domain ) {
			return self::UNKNOWN;
		}

		$current   = $url;
		$userAgent = self::userAgent();
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			if ( ! RobotsPolicy::isAllowed( $current, $userAgent ) ) {
				return self::UNKNOWN;
			}
			$response = wp_remote_get(
				$current,
				array(
					'timeout'             => self::TIMEOUT,
					// 転送は自分で追う（ほかのドメインへ行かないことを確かめるため）。
					'redirection'         => 0,
					'user-agent'          => $userAgent,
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
				// 転送は、初めの URL が一致したのと同じドメインの中だけ追う（対象ドメインに別のサービスが
				// 並んでいても、そちらへは行かない）。
				if ( '' === $next || self::matchedDomain( $next, array( $domain ) ) !== $domain ) {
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
		return null !== self::matchedDomain( $url, $allowedHosts );
	}

	/**
	 * URL が一致した対象ドメイン（http(s) でなければ・どれにも一致しなければ null）。
	 *
	 * @param list<string> $allowedHosts
	 */
	private static function matchedDomain( string $url, array $allowedHosts ): ?string {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) || ! is_string( $host ) ) {
			return null;
		}
		$host = strtolower( $host );
		foreach ( $allowedHosts as $candidate ) {
			// テンプレートの適用（OfferUrl）と同じ一致の規則を使う。
			if ( PlatformDefinition::hostMatches( $host, array( $candidate ) ) ) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * 転送先（相対参照もある）を絶対 URL にする（RFC 3986 §5.2 の解決）。読めなければ空文字。
	 *
	 * ポートは元の URL のものを保つ。フラグメントは送らないので落とす。
	 */
	public static function resolve( string $base, string $location ): string {
		$location = trim( $location );
		$hash     = strpos( $location, '#' );
		if ( false !== $hash ) {
			$location = substr( $location, 0, $hash );
		}
		if ( '' === $location ) {
			return '';
		}
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $location ) ) {
			return $location;
		}
		$parts = wp_parse_url( $base );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return '';
		}
		$scheme = (string) $parts['scheme'];
		if ( str_starts_with( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}
		$authority = $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		$basePath  = isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';

		if ( str_starts_with( $location, '?' ) ) {
			return $authority . $basePath . $location;
		}

		$query = '';
		$qpos  = strpos( $location, '?' );
		if ( false !== $qpos ) {
			$query    = substr( $location, $qpos );
			$location = substr( $location, 0, $qpos );
		}
		$path = str_starts_with( $location, '/' )
			? $location
			: substr( $basePath, 0, (int) strrpos( $basePath, '/' ) + 1 ) . $location;

		return $authority . self::removeDotSegments( $path ) . $query;
	}

	/**
	 * パスの `.` と `..` を畳む（RFC 3986 §5.2.4）。
	 */
	private static function removeDotSegments( string $path ): string {
		$out = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
				continue;
			}
			$out[] = $segment;
		}
		$resolved = implode( '/', $out );
		// 末尾が . / .. だったときは、ディレクトリを指すので / で終える。
		if ( 1 === preg_match( '#/\.{1,2}$#', $path ) && ! str_ends_with( $resolved, '/' ) ) {
			$resolved .= '/';
		}
		return '' === $resolved || ! str_starts_with( $resolved, '/' ) ? '/' . ltrim( $resolved, '/' ) : $resolved;
	}

	/**
	 * 誰が確かめに来たか分かる User-Agent。
	 */
	private static function userAgent(): string {
		$version = defined( 'AFFILICARD_VERSION' ) ? (string) AFFILICARD_VERSION : 'dev';
		return 'affilicard-link-check/' . $version . ' (+' . home_url( '/' ) . ')';
	}
}
