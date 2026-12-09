<?php
declare(strict_types=1);

namespace Affilicard\LinkCheck;

use Affilicard\Util\ScalarField;

/**
 * 購入リンク（offer）に持たせる生存確認の結果（#199）。
 *
 * - `link_status`      : '' ＝確認していない・生きている / 'gone' ＝作品ページが無い（カードに出さない）
 * - `link_gone_count`  : 続けて「無い」と判定した回数（'0' 以上の整数の文字列）
 * - `link_checked_at`  : 最後に確かめた時刻（ISO 8601・UTC）
 *
 * 「無い」と決めるのは {@see self::GONE_THRESHOLD} 回続いたときだけ。確認できなかった
 * （403・429・5xx・タイムアウト・ほかのサイトへの転送）ときは結果を変えず、時刻だけ進める
 * （次の確認まで間隔を空け、同じページを毎時開き続けない）。
 *
 * 結果を書くのは確認（{@see LinkCheckRunner}）だけ。運用者・API の保存で送られた値は使わず、
 * 保存前の値を引き継ぐ（{@see \Affilicard\Pricing\OfferStatusReset::carryLinkStatus()}）。
 */
final class LinkStatus {

	public const FIELD_STATUS     = 'link_status';
	public const FIELD_GONE_COUNT = 'link_gone_count';
	public const FIELD_CHECKED_AT = 'link_checked_at';

	/**
	 * 運用者が「表示に戻す」を押したときだけ送る印（'1'）。保存はされない
	 * （{@see \Affilicard\Pricing\OfferStatusReset::carryLinkStatus()} が結果を白紙にして消す）。
	 */
	public const FIELD_RESET = 'link_reset';

	public const ALIVE = '';
	public const GONE  = 'gone';

	/** 何回続けて「無い」と判定したら隠すか。 */
	public const GONE_THRESHOLD = 2;

	/**
	 * @param array<string, mixed> $offer
	 */
	public static function isGone( array $offer ): bool {
		return self::GONE === ScalarField::string( $offer, self::FIELD_STATUS );
	}

	/**
	 * 「表示に戻す」が依頼されているか。
	 *
	 * @param array<string, mixed> $offer
	 */
	public static function isResetRequested( array $offer ): bool {
		$value = $offer[ self::FIELD_RESET ] ?? null;
		return true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * 保存できる値に揃える（知らない値は ''＝生きている側へ倒す）。
	 */
	public static function normaliseStatus( mixed $value ): string {
		return is_string( $value ) && self::GONE === trim( $value ) ? self::GONE : self::ALIVE;
	}

	/**
	 * 回数を 0 以上の整数の文字列に揃える。
	 */
	public static function normaliseCount( mixed $value ): string {
		if ( is_int( $value ) ) {
			return (string) max( 0, $value );
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,4}$/', trim( $value ) ) ) {
			return (string) (int) trim( $value );
		}
		return '0';
	}

	/**
	 * 確認の結果から、offer に書き込む差分を作る。
	 *
	 * @param array<string, mixed> $offer  今の offer。
	 * @param string               $result {@see LinkProbe} の ALIVE / GONE / UNKNOWN。
	 * @return array<string, string> 書き込む差分。UNKNOWN（確認できなかった）は時刻だけ。
	 */
	public static function patchFor( array $offer, string $result, string $checkedAt ): array {
		if ( LinkProbe::ALIVE === $result ) {
			return array(
				self::FIELD_STATUS     => self::ALIVE,
				self::FIELD_GONE_COUNT => '0',
				self::FIELD_CHECKED_AT => $checkedAt,
			);
		}
		if ( LinkProbe::GONE === $result ) {
			$count = (int) self::normaliseCount( $offer[ self::FIELD_GONE_COUNT ] ?? '0' ) + 1;
			return array(
				self::FIELD_STATUS     => $count >= self::GONE_THRESHOLD ? self::GONE : self::normaliseStatus( $offer[ self::FIELD_STATUS ] ?? '' ),
				self::FIELD_GONE_COUNT => (string) min( $count, 9999 ),
				self::FIELD_CHECKED_AT => $checkedAt,
			);
		}
		// 確かめられなかった。結果は変えず、時刻だけ進める（次の確認まで間隔を空ける）。
		return array( self::FIELD_CHECKED_AT => $checkedAt );
	}
}
