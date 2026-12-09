<?php
declare(strict_types=1);

namespace Affilicard\LinkCheck;

/**
 * プラットフォームごとの「作品ページの生存確認」の方法（#199）。
 *
 * - none        : 確認しない（既定。サーバーから見分けられないサービス・API で取るサービス）
 * - http_status : 作品ページ（regular_url）を読み、404・410 なら「無い」とみなす
 *
 * 方法を足すときは定数と {@see self::all()} に足し、{@see LinkProbe} に判定を足す。
 */
final class LinkCheckMethod {

	public const NONE        = 'none';
	public const HTTP_STATUS = 'http_status';

	/**
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::NONE, self::HTTP_STATUS );
	}

	/**
	 * 知らない値・文字列以外は NONE（確認しない側へ倒す。誤って作品を隠さないため）。
	 */
	public static function normalise( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return self::NONE;
		}
		$value = strtolower( trim( $value ) );
		return in_array( $value, self::all(), true ) ? $value : self::NONE;
	}
}
