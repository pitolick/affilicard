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
 *   鮮度切れは「取得を試したのに、表示期限の内側で確かめられていない」購入リンク
 * - `unfetched_max`: 一度も取得を試していない（`last_fetched_at` が空の）購入リンクの数の最大。公開した直後で
 *   最初の取得を待っている商品もここに入るので鮮度切れとは分ける（これも価格は出せない）
 * - `max_gap_seconds`: その日に終わった周回について、前に記録した周回が終わってからの間隔の最大。前の周回が
 *   分からない周回（初めての周回・集計を失った後・先頭から数えていない周回の後）があった日は null。
 *   記録しなかった周回（記録が OFF の間など）をはさむと、間隔はその周回をまたいで長く出る（短く見せない）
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
	 * @param int|null                                       $previousPassAt 前の周回が終わった時刻（分からなければ null）
	 */
	public static function recordPass( string $account, array $counts, int $now, ?int $previousPassAt ): void {
		if ( ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		// 別のプロセスで「記録を消す」を押した後に、長く動くワーカーが覚えている消す前の記録を書き戻さない。
		OptionCache::forget( self::OPTION_PREFIX . $account );
		$days = self::load( $account );
		$date = wp_date( 'Y-m-d', $now );
		$row  = $days[ $date ] ?? null;
		$gap  = null === $previousPassAt ? null : max( 0, $now - $previousPassAt );

		$days[ $date ] = array(
			'passes'          => ( $row['passes'] ?? 0 ) + 1,
			'offers_max'      => max( $row['offers_max'] ?? 0, max( 0, $counts['offers'] ) ),
			'stale_max'       => max( $row['stale_max'] ?? 0, max( 0, $counts['stale'] ) ),
			'unfetched_max'   => max( $row['unfetched_max'] ?? 0, max( 0, $counts['unfetched'] ) ),
			// 前の周回が分からない周回が 1 つでもあれば、その日は null のまま（間隔を小さく見せない）。
			'max_gap_seconds' => ( null === $row )
				? $gap
				: ( ( null === $row['max_gap_seconds'] || null === $gap ) ? null : max( $row['max_gap_seconds'], $gap ) ),
			'last_pass_at'    => $now,
		);
		update_option( self::OPTION_PREFIX . $account, self::withinRetention( $days, $now ), false );
	}

	/**
	 * 残す日数の内側の記録を、日付の古い順に返す（周回の無い日は含めない）。
	 *
	 * @return list<array{date: string, passes: int, offers_max: int, stale_max: int, unfetched_max: int, max_gap_seconds: int|null, last_pass_at: int}>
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
	 * @param array<string, array{passes: int, offers_max: int, stale_max: int, unfetched_max: int, max_gap_seconds: int|null, last_pass_at: int}> $days
	 * @return array<string, array{passes: int, offers_max: int, stale_max: int, unfetched_max: int, max_gap_seconds: int|null, last_pass_at: int}>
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
	 * @return array<string, array{passes: int, offers_max: int, stale_max: int, unfetched_max: int, max_gap_seconds: int|null, last_pass_at: int}>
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
			$gap           = $row['max_gap_seconds'] ?? null;
			$days[ $date ] = array(
				'passes'          => $passes,
				'offers_max'      => max( 0, (int) ( $row['offers_max'] ?? 0 ) ),
				'stale_max'       => max( 0, (int) ( $row['stale_max'] ?? 0 ) ),
				'unfetched_max'   => max( 0, (int) ( $row['unfetched_max'] ?? 0 ) ),
				'max_gap_seconds' => is_numeric( $gap ) ? max( 0, (int) $gap ) : null,
				'last_pass_at'    => max( 0, (int) ( $row['last_pass_at'] ?? 0 ) ),
			);
		}
		return $days;
	}
}
