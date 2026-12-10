<?php
declare(strict_types=1);

namespace Affilicard\Pricing;

use Affilicard\Util\ScalarField;

/**
 * 購入リンク（offer）の確認日（`confirmed_on`・`Y-m-d`）。
 *
 * 運用者がその購入リンク（作品ページ・アフィリエイト URL・提供形態）を確かめた日。
 * プラットフォームのカードの注意文（{@see \Affilicard\Platform\PlatformDefinition::$cardNote}）の
 * `{date}` に使う（例: U-NEXT の規約が求める「本ページの情報は○○年○月時点のものです」）。
 *
 * **日付を自動で入れるのは、購入リンクを足したとき・URL を変えたときだけ。** 運用者・API の保存
 * （{@see \Affilicard\Repository\ProductRepository::saveMeta()} と
 * {@see \Affilicard\Rest\ListingsEditFilter}）で、確認日が空の購入リンクについて次のように決める。
 *
 * - 保存前に同じ platform・同じ身元の購入リンクがあり、`regular_url` と `affiliate_url` が同じ
 *   → 保存前の確認日を引き継ぐ（確認日を知らない書き手の保存で消さない）
 * - 無い（新しい購入リンク）、または URL が変わった → 今日
 *
 * 確認日が送られてきたら（編集画面の日付・「今日確かめた」）、その値を使う。
 * 価格の取得（{@see \Affilicard\Cron\ListingRefresher}）はこの層を通らないので、確認日を動かさない
 * （取得は配信を確かめたことにならない）。
 *
 * flat な（offers を持たない、移行前の形の）listing には手を出さない。
 */
final class OfferConfirmedDate {

	public const FIELD = 'confirmed_on';

	/**
	 * `Y-m-d` の実在する日付ならそのまま、それ以外は空文字。
	 */
	public static function normalise( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : '';
	}

	/**
	 * 確認日を「Y年n月」にする（カードの注意文の `{date}`）。日付でなければ空文字。
	 */
	public static function yearMonth( string $date ): string {
		$date = self::normalise( $date );
		if ( '' === $date ) {
			return '';
		}
		[ $year, $month ] = explode( '-', $date );
		return sprintf( '%d年%d月', (int) $year, (int) $month );
	}

	/**
	 * 保存前の listings と突き合わせ、確認日が空の購入リンクに確認日を入れる。
	 *
	 * @param array<int, mixed> $stored   保存前の listings meta（新規作成なら空）。
	 * @param array<int, mixed> $incoming これから保存する listings。
	 * @param string            $today    今日（`Y-m-d`・サイトのタイムゾーン）。
	 * @return array<int, mixed> $incoming と同じ並び・同じキーで、確認日を入れたもの。
	 */
	public static function stamp( array $stored, array $incoming, string $today ): array {
		$today = self::normalise( $today );
		if ( '' === $today ) {
			return $incoming;
		}

		$known = array();
		foreach ( $stored as $listing ) {
			if ( ! is_array( $listing ) ) {
				continue;
			}
			$platform = ScalarField::string( $listing, 'platform' );
			foreach ( LegacyOffer::offersWithFallback( $listing ) as $offer ) {
				if ( is_array( $offer ) ) {
					$known[ $platform ][ OfferIdentity::of( $offer ) ] = $offer;
				}
			}
		}

		foreach ( $incoming as $index => $listing ) {
			if ( ! is_array( $listing ) || ! isset( $listing['offers'] ) || ! is_array( $listing['offers'] ) ) {
				continue;
			}
			$platform = ScalarField::string( $listing, 'platform' );
			$offers   = $listing['offers'];
			$changed  = false;
			foreach ( $offers as $offerIndex => $offer ) {
				if ( ! is_array( $offer ) ) {
					continue;
				}
				if ( '' !== self::normalise( $offer[ self::FIELD ] ?? '' ) ) {
					continue;
				}
				if ( '' === trim( ScalarField::string( $offer, 'regular_url' ) ) && '' === trim( ScalarField::string( $offer, 'affiliate_url' ) ) ) {
					// リンクの無い行（入力途中など）は確かめたものがない。
					continue;
				}
				$previous = $known[ $platform ][ OfferIdentity::of( $offer ) ] ?? null;
				$date     = $today;
				if ( is_array( $previous ) && self::sameUrls( $previous, $offer ) ) {
					$date = self::normalise( $previous[ self::FIELD ] ?? '' );
					if ( '' === $date ) {
						// 確認日の無い購入リンク（この項目より前に作ったもの）は、触っていなければ空のまま。
						continue;
					}
				}
				$offers[ $offerIndex ][ self::FIELD ] = $date;
				$changed                              = true;
			}
			if ( $changed ) {
				$incoming[ $index ]['offers'] = $offers;
			}
		}
		return $incoming;
	}

	/**
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private static function sameUrls( array $a, array $b ): bool {
		foreach ( array( 'regular_url', 'affiliate_url' ) as $field ) {
			if ( trim( ScalarField::string( $a, $field ) ) !== trim( ScalarField::string( $b, $field ) ) ) {
				return false;
			}
		}
		return true;
	}
}
