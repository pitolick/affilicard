<?php
declare(strict_types=1);

namespace Affilicard\Queue;

use Affilicard\Settings\GeneralSettings;
use Affilicard\Util\OptionCache;

/**
 * account ごとの「価格を出せない購入リンク」の日次記録（掃引の 1 周ごとに数えた結果）。
 *
 * カードは、API が最後に確かめた時刻（`last_verified_at`）からプラットフォームの表示期限
 * （`priceTtlHours`）を過ぎた購入リンクの価格を出さない（`PriceFreshness::isVerifiedFresh`）。
 * 取得が止まった原因（上限・利用条件・5xx・キューの詰まり・cron の停止）を問わず、結果はここに集まるので、
 * 掃引（`QueueMaintenance::sweep`）が公開中の商品を 1 周するたびに、自動更新の購入リンクのうち
 * 鮮度切れのものを数えて残す（`FreshnessTally` が数え、周回が終わったらここへ書く）。
 *
 * 1 日の記録:
 * - `passes`: その日に終わった周回の数（0 の日は記録が無い）
 * - `offers_max` / `stale_max`: その日に終わった周回で数えた、自動更新の購入リンクの数 / そのうち鮮度切れの数の最大。
 *   鮮度切れは、未取得（下）を除いた購入リンクのうち、表示期限の内側で確かめられていないもの（取得を試したか、
 *   価格を確かめた時刻があるのに期限を過ぎたもの）
 * - `unfetched_max`: まだ一度も価格を確かめておらず、取得も試していない（`last_verified_at` も `last_fetched_at` も空の）
 *   購入リンク（未取得）の数の最大。公開した直後で最初の取得を待っている商品がここに入るので鮮度切れとは分ける
 *   （これも価格は出せない）。外から価格と確かめた時刻を書いて登録した購入リンクは、取得の時刻が空でも期限を過ぎれば
 *   鮮度切れに数える
 * - `worst_stale` / `worst_offers`: その日の周回のうち、鮮度切れの割合（鮮度切れ ÷ 未取得を除いた購入リンク）が
 *   最も高かった周回の、鮮度切れの数 / 未取得を除いた購入リンク（購入リンク − 未取得）の数。
 *   上の最大どうしは別々の周回の値になりうるので、割合はこの 2 つで出す。未取得を除いた購入リンクが無い周回には
 *   割合が無いので選ばない（その日のどの周回にも無ければ 0 / 0）。割合の数を持たない行（この 2 つを数える前の版が
 *   書いた行）に足した日は、その日の前の周回の割合が分からないので null / null
 * - `max_gap_seconds`: その日に終わった周回について、この account を前に記録した周回が**始まって**から、その周回が
 *   終わるまでの時間の最大（前の周回でも今の周回でも読んだ購入リンクは、続けて 2 回読んだ間の時間がこれを超えない。終わりどうしで測ると、周回が
 *   長引いたときに短く出る）。
 *   前の周回が分からない周回（初めての周回・集計を失った後・先頭から数えていない周回の後）があった日は null。
 *   記録しなかった周回（記録が OFF の間など）や、この account を数えなかった周回（プラットフォームを無効にした間など）を
 *   はさむと、間隔はその周回をまたいで長く出る（短く見せない）
 * - `last_pass_started_at`: その日に最後に終わった周回が始まった時刻（Unix 秒）。その周回で読んだ購入リンクは、
 *   この時刻より後に読んでいる（最後の周回の後に切れた価格は、読む側がこの時刻からの時間で見積もる）。この版に上げる
 *   前の版が書いた行は null
 * - `last_pass_at`: その日に最後に終わった周回の時刻（Unix 秒）
 *
 * 周回と周回の間だけ切れて戻った購入リンクは数えられない（見える細かさは周回の間隔まで）。
 * 書くのは掃引だけ（一度に 1 つしか動かない）なので、ApiUsage と違って書き込みはぶつからない。
 * 記録の ON/OFF・残す日数・「記録を消す」は ApiUsage と同じ設定に従う（ApiLog が束ねる）。
 * option に保存する（autoload しない）。
 */
final class PriceFreshnessLog {

	public const OPTION_PREFIX = 'affilicard_price_freshness_';

	/**
	 * 1 周の結果を、周回が終わった日（サイトのタイムゾーン）の記録に足す。記録が OFF なら何もしない。
	 *
	 * @param array{offers: int, stale: int, unfetched: int} $counts
	 * @param int                                            $passStartedAt         この周回が始まった時刻
	 * @param int|null                                       $previousPassStartedAt この account を前に記録した周回が始まった時刻（分からなければ null）
	 */
	public static function recordPass( string $account, array $counts, int $now, int $passStartedAt, ?int $previousPassStartedAt ): void {
		if ( ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		// 別のプロセスで「記録を消す」を押した後に、長く動くワーカーが覚えている消す前の記録を書き戻さない。
		OptionCache::forget( self::OPTION_PREFIX . $account );
		$days = self::load( $account );
		$date = wp_date( 'Y-m-d', $now );
		$row  = $days[ $date ] ?? null;
		$gap  = null === $previousPassStartedAt ? null : max( 0, $now - $previousPassStartedAt );

		$unfetched = max( 0, $counts['unfetched'] );
		// 未取得を除いた購入リンク（鮮度切れはこの中にある）。未取得は割合の分母に入れない。
		$offers = max( 0, $counts['offers'] - $unfetched );
		// 集計が崩れていても、割合が 1 を超えないようにする。
		$stale = min( max( 0, $counts['stale'] ), $offers );
		$worst = self::worstPass( $row, $stale, $offers );

		$days[ $date ] = array(
			'passes'               => ( $row['passes'] ?? 0 ) + 1,
			'offers_max'           => max( $row['offers_max'] ?? 0, max( 0, $counts['offers'] ) ),
			'stale_max'            => max( $row['stale_max'] ?? 0, max( 0, $counts['stale'] ) ),
			'unfetched_max'        => max( $row['unfetched_max'] ?? 0, $unfetched ),
			'worst_stale'          => $worst['worst_stale'],
			'worst_offers'         => $worst['worst_offers'],
			// 前の周回が分からない周回が 1 つでもあれば、その日は null のまま（間隔を小さく見せない）。
			'max_gap_seconds'      => ( null === $row )
				? $gap
				: ( ( null === $row['max_gap_seconds'] || null === $gap ) ? null : max( $row['max_gap_seconds'], $gap ) ),
			'last_pass_started_at' => $passStartedAt,
			'last_pass_at'         => $now,
		);
		update_option( self::OPTION_PREFIX . $account, self::withinRetention( $days, $now ), false );
	}

	/**
	 * その日の周回のうち、鮮度切れの割合が最も高い周回の 2 つの数を返す（$row はその日の前の周回までの行。
	 * $offers は未取得を除いた購入リンクの数）。
	 *
	 * @param array{worst_stale: int|null, worst_offers: int|null}|null $row
	 * @return array{worst_stale: int|null, worst_offers: int|null}
	 */
	private static function worstPass( ?array $row, int $stale, int $offers ): array {
		$current = array(
			'worst_stale'  => $stale,
			'worst_offers' => $offers,
		);
		if ( null === $row ) {
			return $current;
		}
		$previous = array(
			'worst_stale'  => $row['worst_stale'],
			'worst_offers' => $row['worst_offers'],
		);
		// 割合の数を持たない行に足した日は、その日の前の周回の割合が分からないので、分からないままにする。
		if ( null === $previous['worst_stale'] || null === $previous['worst_offers'] ) {
			return array(
				'worst_stale'  => null,
				'worst_offers' => null,
			);
		}
		// 未取得を除いた購入リンクが無い周回には割合が無い。割合のある周回を残す。
		if ( 0 === $offers ) {
			return $previous;
		}
		if ( 0 === $previous['worst_offers'] ) {
			return $current;
		}
		// 割合を掛け算で比べる（浮動小数の誤差を出さない）。同じ割合なら先に残した周回のまま。
		return $stale * $previous['worst_offers'] > $previous['worst_stale'] * $offers ? $current : $previous;
	}

	/**
	 * 残す日数の内側の記録を、日付の古い順に返す（周回の無い日は含めない）。
	 *
	 * @return list<array{date: string, passes: int, offers_max: int, stale_max: int, unfetched_max: int, worst_stale: int|null, worst_offers: int|null, max_gap_seconds: int|null, last_pass_started_at: int|null, last_pass_at: int}>
	 */
	public static function days( string $account, int $now ): array {
		$rows = array();
		foreach ( array_reverse( self::withinRetention( self::load( $account ), $now ), true ) as $date => $row ) {
			$rows[] = array_merge( array( 'date' => (string) $date ), $row );
		}
		return $rows;
	}

	/**
	 * 残す日数より古い記録を捨てる（設定で日数を短くしたとき）。
	 */
	public static function prune( string $account, int $now ): void {
		$days = self::load( $account );
		if ( array() === $days ) {
			return;
		}
		$kept = self::withinRetention( $days, $now );
		if ( count( $kept ) !== count( $days ) ) {
			update_option( self::OPTION_PREFIX . $account, $kept, false );
		}
	}

	public static function delete( string $account ): void {
		delete_option( self::OPTION_PREFIX . $account );
	}

	/**
	 * 残す日数の内側の日だけを、日付の新しい順に返す（区切りは ApiUsage と同じ）。
	 *
	 * @param array<string, array{passes: int, offers_max: int, stale_max: int, unfetched_max: int, worst_stale: int|null, worst_offers: int|null, max_gap_seconds: int|null, last_pass_started_at: int|null, last_pass_at: int}> $days
	 * @return array<string, array{passes: int, offers_max: int, stale_max: int, unfetched_max: int, worst_stale: int|null, worst_offers: int|null, max_gap_seconds: int|null, last_pass_started_at: int|null, last_pass_at: int}>
	 */
	private static function withinRetention( array $days, int $now ): array {
		$cutoff = ApiUsage::retentionCutoffDate( $now );
		$kept   = array();
		foreach ( $days as $date => $row ) {
			if ( $date >= $cutoff ) {
				$kept[ $date ] = $row;
			}
		}
		krsort( $kept );
		return $kept;
	}

	/**
	 * @return array<string, array{passes: int, offers_max: int, stale_max: int, unfetched_max: int, worst_stale: int|null, worst_offers: int|null, max_gap_seconds: int|null, last_pass_started_at: int|null, last_pass_at: int}>
	 */
	private static function load( string $account ): array {
		$raw = get_option( self::OPTION_PREFIX . $account, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$days = array();
		foreach ( $raw as $date => $row ) {
			if ( ! is_string( $date ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! is_array( $row ) ) {
				continue;
			}
			$passes = (int) ( $row['passes'] ?? 0 );
			if ( $passes < 1 ) {
				continue;
			}
			$gap = $row['max_gap_seconds'] ?? null;
			// 割合の 2 つの数は、片方でも無い・数でない・鮮度切れの方が多い（崩れた値）なら、両方とも分からない
			// （この 2 つを数える前の版が書いた行など）。
			$worstStale    = $row['worst_stale'] ?? null;
			$worstOffers   = $row['worst_offers'] ?? null;
			$worstKnown    = is_numeric( $worstStale ) && is_numeric( $worstOffers )
				&& 0 <= (int) $worstStale && (int) $worstStale <= (int) $worstOffers;
			$startedAt     = $row['last_pass_started_at'] ?? null;
			$days[ $date ] = array(
				'passes'               => $passes,
				'offers_max'           => max( 0, (int) ( $row['offers_max'] ?? 0 ) ),
				'stale_max'            => max( 0, (int) ( $row['stale_max'] ?? 0 ) ),
				'unfetched_max'        => max( 0, (int) ( $row['unfetched_max'] ?? 0 ) ),
				'worst_stale'          => $worstKnown ? (int) $worstStale : null,
				'worst_offers'         => $worstKnown ? (int) $worstOffers : null,
				'max_gap_seconds'      => is_numeric( $gap ) ? max( 0, (int) $gap ) : null,
				'last_pass_started_at' => is_numeric( $startedAt ) && (int) $startedAt >= 0 ? (int) $startedAt : null,
				'last_pass_at'         => max( 0, (int) ( $row['last_pass_at'] ?? 0 ) ),
			);
		}
		return $days;
	}
}
