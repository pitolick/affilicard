<?php
declare(strict_types=1);

namespace Affilicard\LinkCheck;

/**
 * リンクの生存確認で、作品ページを開いてよいかをサイトの robots.txt で決める（#199）。
 *
 * **robots.txt で禁止されたページは開かない。** 読み方は RFC 9309（Robots Exclusion Protocol）に合わせる:
 * - グループは `User-agent` で選ぶ。{@see self::PRODUCT_TOKEN} 宛てのグループがあればそれを、無ければ `*` 宛てを使う
 *   （同じ相手宛てのグループが複数あればまとめる）。どれも無ければ許可
 * - `Allow` / `Disallow` は最も長く一致した規則に従い、同じ長さなら `Allow` を採る。`*`（任意の文字列）と
 *   末尾の `$`（URL の終わり）を解釈する。空の `Disallow` は規則にならない
 * - robots.txt が 4xx（429 を除く）なら許可、5xx・429・通信の失敗なら全部禁止とみなす（RFC 9309 §2.3.1.3・2.3.1.4）
 * - robots.txt の転送は同じホストの中だけ 5 回まで追う。ほかのホストへの転送は読めなかったものとする
 * - パスはパーセントエンコードの書き方をそろえてから比べる
 *
 * 読んだ結果はホスト（スキーム・ポート込み）ごとに 1 日キャッシュする（RFC 9309 §2.4 の上限）。
 * 禁止のときは {@see LinkProbe} が「確かめられなかった」（UNKNOWN）として、購入リンクの表示を変えない。
 */
final class RobotsPolicy {

	/** robots.txt の `User-agent` で affilicard を指す名前（{@see LinkProbe} の User-Agent の先頭と同じ）。 */
	public const PRODUCT_TOKEN = 'affilicard-link-check';

	/** キャッシュの transient の接頭辞。 */
	public const TRANSIENT_PREFIX = 'affilicard_robots_';

	/** 読み取れたとき（2xx・4xx）のキャッシュの長さ（秒）。 */
	private const CACHE_TTL = 86400;

	/** 読み取れなかったとき（5xx・429・通信の失敗）のキャッシュの長さ（秒）。早めに読み直す。 */
	private const RETRY_TTL = 3600;

	/** robots.txt の転送を追う回数の上限（RFC 9309 §2.3.1.2）。 */
	private const MAX_REDIRECTS = 5;

	/** 読む robots.txt の大きさの上限（RFC 9309 §2.5 は 500 KiB 以上を求める）。 */
	private const MAX_BYTES = 512000;

	private const ALLOW_ALL    = 'allow_all';
	private const DISALLOW_ALL = 'disallow_all';
	private const RULES        = 'rules';

	/**
	 * URL を開いてよいか。
	 */
	public static function isAllowed( string $url, string $userAgent ): bool {
		$origin = self::origin( $url );
		if ( null === $origin ) {
			return false;
		}
		$policy = self::policyFor( $origin, $userAgent );
		if ( self::ALLOW_ALL === $policy['mode'] ) {
			return true;
		}
		if ( self::DISALLOW_ALL === $policy['mode'] ) {
			return false;
		}
		return self::allowedByRules( $policy['rules'], self::normalisePath( self::pathOf( $url ) ) );
	}

	/**
	 * robots.txt の本文から、affilicard に当たる規則を取り出す。
	 *
	 * @return list<array{0: bool, 1: string}> [Allow なら true, パターン] の並び。
	 */
	public static function rulesFor( string $body, string $productToken = self::PRODUCT_TOKEN ): array {
		$token = strtolower( $productToken );
		// 規則はグループごとに 1 度だけ持ち、相手（User-agent）はグループの番号で引く
		// （User-agent 行の数 × 規則の数だけ規則を複製しない）。
		/** @var list<list<array{0: bool, 1: string}>> $groups */
		$groups = array();
		/** @var array<string, array<int, true>> $groupsByAgent */
		$groupsByAgent = array();
		$current       = -1;
		$inAgentLines  = false;

		if ( str_starts_with( $body, "\xEF\xBB\xBF" ) ) {
			$body = substr( $body, 3 );
		}
		$lines = preg_split( '/\r\n|\r|\n/', $body );
		foreach ( false === $lines ? array() : $lines as $line ) {
			$hash = strpos( $line, '#' );
			if ( false !== $hash ) {
				$line = substr( $line, 0, $hash );
			}
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			$key   = strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );

			if ( 'user-agent' === $key ) {
				if ( ! $inAgentLines ) {
					// 新しいグループ。規則が 1 つも続かなくてもグループは在る（全部許可）。
					$groups[] = array();
					$current  = count( $groups ) - 1;
				}
				$inAgentLines = true;
				$groupsByAgent[ self::agentToken( $value ) ][ $current ] = true;
				continue;
			}
			if ( 'allow' !== $key && 'disallow' !== $key ) {
				// Sitemap などはグループを区切らない。
				continue;
			}
			$inAgentLines = false;
			// グループの外の規則と、空の Disallow（と Allow）は規則にならない。
			if ( $current >= 0 && '' !== $value ) {
				$groups[ $current ][] = array( 'allow' === $key, self::normalisePath( $value ) );
			}
		}

		$selected = $groupsByAgent[ $token ] ?? $groupsByAgent['*'] ?? array();
		$rules    = array();
		foreach ( array_keys( $selected ) as $index ) {
			foreach ( $groups[ $index ] as $rule ) {
				$rules[] = $rule;
			}
		}
		return $rules;
	}

	/**
	 * 規則に照らして、パス（クエリ込み）を開いてよいか。
	 *
	 * @param list<array{0: bool, 1: string}> $rules
	 */
	public static function allowedByRules( array $rules, string $path ): bool {
		if ( '/robots.txt' === $path ) {
			return true;
		}
		$bestLength = -1;
		$allowed    = true;
		foreach ( $rules as list( $allow, $pattern ) ) {
			if ( ! self::matches( $pattern, $path ) ) {
				continue;
			}
			$length = strlen( $pattern );
			if ( $length > $bestLength || ( $length === $bestLength && $allow ) ) {
				$bestLength = $length;
				$allowed    = $allow;
			}
		}
		return $allowed;
	}

	/**
	 * パス・パターンの書き方をそろえる（RFC 9309 §2.2.2）。ASCII でない文字はパーセントエンコードし、
	 * `%xx` の 16 進は大文字にする（`/作品/` と `/%E4%BD%9C%E5%93%81/` を同じものとして比べる）。
	 * unreserved な ASCII（英数字と `-._~`）のエスケープは元の文字に戻す（`/%70rivate` は `/private`）。
	 * `%2F` などの予約文字のエスケープは戻さない。
	 */
	public static function normalisePath( string $path ): string {
		$path = (string) preg_replace_callback( '/[\x80-\xFF]/', static fn( array $m ): string => sprintf( '%%%02X', ord( $m[0] ) ), $path );
		return (string) preg_replace_callback(
			'/%([0-9a-fA-F]{2})/',
			static function ( array $m ): string {
				$char = chr( (int) hexdec( $m[1] ) );
				return 1 === preg_match( '/^[A-Za-z0-9\-._~]$/', $char ) ? $char : '%' . strtoupper( $m[1] );
			},
			$path
		);
	}

	/**
	 * パターン（`*` と末尾の `$`）がパスの先頭から一致するか。
	 *
	 * 正規表現も、1 文字ずつの巻き戻しも使わない（`*` の多いパターンで後戻りの上限に当たったり、
	 * 時間がかかりすぎたりするため）。`*` で区切った固定の文字列を、前から順に strpos で探す
	 * （いちばん左で見つかった位置で進めてよい。後ろの文字列が見つかる余地はそれで最大になる）。
	 */
	private static function matches( string $pattern, string $path ): bool {
		$anchored = str_ends_with( $pattern, '$' );
		if ( $anchored ) {
			$pattern = substr( $pattern, 0, -1 );
		}
		$parts = explode( '*', $pattern );
		$first = (string) array_shift( $parts );
		if ( ! str_starts_with( $path, $first ) ) {
			return false;
		}
		if ( array() === $parts ) {
			// `*` が無い: 先頭一致（`$` があれば完全一致）。
			return ! $anchored || $path === $first;
		}
		$pos  = strlen( $first );
		$last = (string) array_pop( $parts );
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$found = strpos( $path, $part, $pos );
			if ( false === $found ) {
				return false;
			}
			$pos = $found + strlen( $part );
		}
		if ( $anchored ) {
			// 最後の文字列は URL の終わりに来る（それまでの一致と重ならない）。
			return strlen( $path ) - strlen( $last ) >= $pos && str_ends_with( $path, $last );
		}
		return '' === $last || false !== strpos( $path, $last, $pos );
	}

	/**
	 * `User-agent` の値から名前（英字・`-`・`_` の並び）を小文字で取り出す。`*` はそのまま。
	 */
	private static function agentToken( string $value ): string {
		if ( str_starts_with( $value, '*' ) ) {
			return '*';
		}
		return 1 === preg_match( '/^[A-Za-z_-]+/', $value, $m ) ? strtolower( $m[0] ) : '';
	}

	/**
	 * ホストの robots.txt を読み（キャッシュがあればそれを使い）、規則にする。
	 *
	 * @return array{mode: string, rules: list<array{0: bool, 1: string}>}
	 */
	private static function policyFor( string $origin, string $userAgent ): array {
		$key    = self::TRANSIENT_PREFIX . md5( $origin );
		$cached = get_transient( $key );
		if ( self::isValidPolicy( $cached ) ) {
			return $cached;
		}

		$policy = self::fetch( $origin, $userAgent );
		set_transient( $key, $policy, self::DISALLOW_ALL === $policy['mode'] ? self::RETRY_TTL : self::CACHE_TTL );
		return $policy;
	}

	/**
	 * キャッシュの値が今の形か（形の違う値は読み直す）。
	 *
	 * @phpstan-assert-if-true array{mode: string, rules: list<array{0: bool, 1: string}>} $value
	 */
	private static function isValidPolicy( mixed $value ): bool {
		if ( ! is_array( $value ) || ! in_array( $value['mode'] ?? null, array( self::ALLOW_ALL, self::DISALLOW_ALL, self::RULES ), true ) || ! is_array( $value['rules'] ?? null ) || ! array_is_list( $value['rules'] ) ) {
			return false;
		}
		foreach ( $value['rules'] as $rule ) {
			if ( ! is_array( $rule ) || ! array_is_list( $rule ) || 2 !== count( $rule ) || ! is_bool( $rule[0] ) || ! is_string( $rule[1] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @return array{mode: string, rules: list<array{0: bool, 1: string}>}
	 */
	private static function fetch( string $origin, string $userAgent ): array {
		$unreachable = array(
			'mode'  => self::DISALLOW_ALL,
			'rules' => array(),
		);
		$host        = (string) wp_parse_url( $origin, PHP_URL_HOST );
		$current     = $origin . '/robots.txt';
		// RFC 9309 §2.3.1.2: 転送は 5 回まで追う。ただし作品ページと同じく、ほかのホストへは行かない
		// （そのときは読めなかったものとして全部禁止）。
		for ( $hop = 0; ; $hop++ ) {
			$response = wp_remote_get(
				$current,
				array(
					'timeout'             => 10,
					'redirection'         => 0,
					'user-agent'          => $userAgent,
					'limit_response_size' => self::MAX_BYTES,
				)
			);
			if ( is_wp_error( $response ) ) {
				return $unreachable;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 300 || $code >= 400 ) {
				break;
			}
			$location = wp_remote_retrieve_header( $response, 'location' );
			$next     = is_string( $location ) ? LinkProbe::resolve( $current, $location ) : '';
			$nextHost = '' === $next ? '' : strtolower( (string) wp_parse_url( $next, PHP_URL_HOST ) );
			if ( $hop >= self::MAX_REDIRECTS || '' === $next || $nextHost !== $host ) {
				return $unreachable;
			}
			$current = $next;
		}
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'mode'  => self::RULES,
				'rules' => self::rulesFor( (string) wp_remote_retrieve_body( $response ) ),
			);
		}
		if ( $code >= 400 && $code < 500 && 429 !== $code ) {
			// robots.txt が無い（置いていない）→ 制限なし。
			return array(
				'mode'  => self::ALLOW_ALL,
				'rules' => array(),
			);
		}
		// 5xx・429・そのほか → 読めなかった。全部禁止として扱う。
		return $unreachable;
	}

	/**
	 * `scheme://host[:port]`（小文字）。読めなければ null。
	 */
	private static function origin( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}
		return $scheme . '://' . strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * 照らし合わせるパス（クエリ込み。パスが空なら `/`）。
	 */
	private static function pathOf( string $url ): string {
		$parts = wp_parse_url( $url );
		$path  = is_array( $parts ) && isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
		if ( is_array( $parts ) && isset( $parts['query'] ) ) {
			$path .= '?' . $parts['query'];
		}
		return $path;
	}
}
