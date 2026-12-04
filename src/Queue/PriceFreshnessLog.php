<?php
declare(strict_types=1);

namespace Affilicard\Queue;

use Affilicard\Settings\GeneralSettings;
use Affilicard\Util\OptionCache;

/**
 * account ごとの「価格を出せない購入リンク」の記録（掃引の 1 周ごとに数えた結果）。
 *
 * カードは、API が最後に確かめた時刻（`last_verified_at`）からプラットフォームの表示期限
 * （`priceTtlHours`）を過ぎた購入リンクの価格を出さない（`PriceFreshness::isVerifiedFresh`）。
 * 取得が止まった原因（上限・利用条件・5xx・キューの詰まり・cron の停止）を問わず、結果はここに集まるので、
 * 掃引（`QueueMaintenance::sweep`）が公開中の商品を 1 周するたびに、自動更新の購入リンクのうち
 * 鮮度切れのものを数えて残す（`FreshnessTally` が数え、周回が終わったらここへ書く）。
 *
 * 数えるもの（1 周ごと）:
 * - 購入リンク: 自動更新の購入リンク（恒久失敗・自動取得の対象外・無効なプラットフォームは除く）
 * - 未取得: まだ一度も価格を確かめておらず、取得も試していない（`last_verified_at` も `last_fetched_at` も空の）
 *   購入リンク。公開した直後で最初の取得を待っている商品がここに入るので鮮度切れとは分ける（これも価格は出せない）
 * - 鮮度切れ: 未取得を除いた購入リンクのうち、表示期限の内側で確かめられていないもの（取得を試したか、価格を
 *   確かめた時刻があるのに期限を過ぎたもの）。外から価格と確かめた時刻を書いて登録した購入リンクは、取得の時刻が
 *   空でも期限を過ぎれば鮮度切れに数える
 *
 * 残し方は 2 つ。
 *
 * 1. 周回ごとの記録（`passes()`・option `affilicard_freshness_passes_{account}`）: 周回が始まった時刻・終わった時刻と
 *    上の 3 つの数を、終わった時刻の順に残す。周回の中の購入リンクは、すべて始まりと終わりの間に読んでいるので、
 *    読む側はある期間（たとえば 1 か月）について、周回が切れ目なく覆ったか・期間の中で完結した周回の割合を、
 *    日付の区切りやタイムゾーンに頼らずに確かめられる。判定にはこちらを使う。
 *    隣り合う 2 つの周回 a・b について、a でも b でも読んだ購入リンクは、続けて 2 回読んだ間の時間が
 *    `b の終わり − a の始まり` を超えない。記録しなかった周回やこの account を数えなかった周回をはさんでも、
 *    この長さは上限として成り立つ（長く出る向き）。件数は `MAX_PASSES` までで、超えたら古い順に捨てるので、
 *    残る記録は途中が抜けずに連続する。
 * 2. 日ごとの記録（`days()`・option `affilicard_price_freshness_{account}`）: 周回が終わった日（サイトのタイムゾーン）
 *    ごとの概要。表示用で、別々の周回の最大どうしをまとめるので、割合や月の境目の判定には使わない。
 *    - `passes`: その日に終わった周回の数（0 の日は記録が無い）
 *    - `offers_max` / `stale_max` / `unfetched_max`: その日に終わった周回で数えた、購入リンク / 鮮度切れ / 未取得の数の最大
 *    - `max_gap_seconds`: その日に終わった周回について、この account を前に記録した周回が**始まって**から、
 *      その周回が終わるまでの時間の最大（終わりどうしで測ると、周回が長引いたときに短く出る）。前の周回が分からない
 *      周回（初めての周回・集計を失った後・先頭から数えていない周回の後）があった日は null。記録しなかった周回や、
 *      この account を数えなかった周回（プラットフォームを無効にした間など）をはさむと、その周回をまたいで長く出る
 *    - `last_pass_at`: その日に最後に終わった周回の時刻（Unix 秒）
 *
 * 周回と周回の間だけ切れて戻った購入リンクは数えられない（見える細かさは周回の間隔まで）。
 * 書くのは掃引だけ（一度に 1 つしか動かない）なので、ApiUsage と違って書き込みはぶつからない。
 * 記録の ON/OFF・残す日数・「記録を消す」は ApiUsage と同じ設定に従う（ApiLog が束ねる）。
 * どちらも option に保存する（autoload しない）。
 */
final class PriceFreshnessLog {

	public const OPTION_PREFIX = 'affilicard_price_freshness_';

	/**
	 * 周回ごとの記録の option の prefix。日ごとの記録の prefix（`affilicard_price_freshness_`）の前方一致に
	 * かからない名前にする（ApiLog::storedAccounts が前方一致で account を探すため）。
	 */
	public const PASSES_OPTION_PREFIX = 'affilicard_freshness_passes_';

	/**
	 * 周回ごとの記録を残す件数の上限。更新間隔の下限（1 時間）でも 125 日、既定（3 時間）なら 375 日ぶん残る。
	 * 超えたら古い順に捨てるので、残す日数より短くなることがある（読む側は、期間の初めより前に始まった周回が
	 * 残っているかで確かめる）。
	 */
	public const MAX_PASSES = 3000;

	/**
	 * 1 周の結果を、周回ごとの記録と、周回が終わった日（サイトのタイムゾーン）の記録に足す。記録が OFF なら何もしない。
	 *
	 * @param array{offers: int, stale: int, unfetched: int} $counts
	 * @param int                                            $passStartedAt         この周回が始まった時刻
	 * @param int|null                                       $previousPassStartedAt この account を前に記録した周回が始まった時刻（分からなければ null）
	 */
	public static function recordPass( string $account, array $counts, int $now, int $passStartedAt, ?int $previousPassStartedAt ): void {
		if ( ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		$counts = self::sanitizeCounts( $counts['offers'], $counts['stale'], $counts['unfetched'] );
		self::appendPass( $account, $passStartedAt, $now, $counts );

		// 別のプロセスで「記録を消す」を押した後に、長く動くワーカーが覚えている消す前の記録を書き戻さない。
		OptionCache::forget( self::OPTION_PREFIX . $account );
		$days = self::load( $account );
		$date = wp_date( 'Y-m-d', $now );
		$row  = $days[ $date ] ?? null;
		$gap  = null === $previousPassStartedAt ? null : max( 0, $now - $previousPassStartedAt );

		$days[ $date ] = array(
			'passes'          => ( $row['passes'] ?? 0 ) + 1,
			'offers_max'      => max( $row['offers_max'] ?? 0, $counts['offers'] ),
			'stale_max'       => max( $row['stale_max'] ?? 0, $counts['stale'] ),
			'unfetched_max'   => max( $row['unfetched_max'] ?? 0, $counts['unfetched'] ),
			// 前の周回が分からない周回が 1 つでもあれば、その日は null のまま（間隔を小さく見せない）。
			'max_gap_seconds' => ( null === $row )
				? $gap
				: ( ( null === $row['max_gap_seconds'] || null === $gap ) ? null : max( $row['max_gap_seconds'], $gap ) ),
			'last_pass_at'    => $now,
		);
		update_option( self::OPTION_PREFIX . $account, self::withinRetention( $days, $now ), false );
	}

	/**
	 * 残す日数の内側の周回ごとの記録を、終わった時刻の古い順に返す。
	 *
	 * @return list<array{started_at: int, ended_at: int, offers: int, stale: int, unfetched: int}>
	 */
	public static function passes( string $account, int $now ): array {
		$rows = array();
		foreach ( self::passesWithinRetention( self::loadPasses( $account ), $now ) as $pass ) {
			$rows[] = array(
				'started_at' => $pass[0],
				'ended_at'   => $pass[1],
				'offers'     => $pass[2],
				'stale'      => $pass[3],
				'unfetched'  => $pass[4],
			);
		}
		return $rows;
	}

	/**
	 * 残す日数の内側の日ごとの記録を、日付の古い順に返す（周回の無い日は含めない）。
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
		if ( array() !== $days ) {
			$kept = self::withinRetention( $days, $now );
			if ( count( $kept ) !== count( $days ) ) {
				update_option( self::OPTION_PREFIX . $account, $kept, false );
			}
		}
		$passes = self::loadPasses( $account );
		if ( array() !== $passes ) {
			$keptPasses = self::passesWithinRetention( $passes, $now );
			if ( count( $keptPasses ) !== count( $passes ) ) {
				update_option( self::PASSES_OPTION_PREFIX . $account, $keptPasses, false );
			}
		}
	}

	public static function delete( string $account ): void {
		delete_option( self::OPTION_PREFIX . $account );
		delete_option( self::PASSES_OPTION_PREFIX . $account );
	}

	/**
	 * 1 周の記録を、終わった時刻の順に足す。
	 *
	 * @param array{offers: int, stale: int, unfetched: int} $counts
	 */
	private static function appendPass( string $account, int $startedAt, int $endedAt, array $counts ): void {
		// 別のプロセスで「記録を消す」を押した後に、消す前の記録を書き戻さない。
		OptionCache::forget( self::PASSES_OPTION_PREFIX . $account );
		// 同じ周回をもう一度記録した（記録した後、集計を保存する前にプロセスが止まり、次の呼び出しが同じ周回を
		// 終えた）ときは、後の方で置き換える。終わった時刻が前後して届くと末尾とは限らないので、全体から外す。
		$passes   = array_values(
			array_filter(
				self::loadPasses( $account ),
				static fn( array $pass ): bool => $pass[0] !== $startedAt
			)
		);
		$passes[] = array( $startedAt, max( $startedAt, $endedAt ), $counts['offers'], $counts['stale'], $counts['unfetched'] );
		// 終わった時刻の順に並べる（同じ時刻なら足した順のまま）。
		usort(
			$passes,
			static fn( array $a, array $b ): int => $a[1] <=> $b[1]
		);
		$passes = self::passesWithinRetention( $passes, $endedAt );
		if ( count( $passes ) > self::MAX_PASSES ) {
			$passes = array_slice( $passes, -self::MAX_PASSES );
		}
		update_option( self::PASSES_OPTION_PREFIX . $account, $passes, false );
	}

	/**
	 * 数を 0 以上にそろえ、未取得は購入リンク以下、鮮度切れは未取得を除いた購入リンク以下にする（崩れた集計でも
	 * 割合が 1 を超えないように）。
	 *
	 * @return array{offers: int, stale: int, unfetched: int}
	 */
	private static function sanitizeCounts( mixed $offers, mixed $stale, mixed $unfetched ): array {
		$offers    = max( 0, (int) $offers );
		$unfetched = min( max( 0, (int) $unfetched ), $offers );
		return array(
			'offers'    => $offers,
			'stale'     => min( max( 0, (int) $stale ), $offers - $unfetched ),
			'unfetched' => $unfetched,
		);
	}

	/**
	 * 残す日数の内側（終わった日で区切る。区切りは ApiUsage と同じ）の周回だけを返す。
	 *
	 * @param list<array{0: int, 1: int, 2: int, 3: int, 4: int}> $passes
	 * @return list<array{0: int, 1: int, 2: int, 3: int, 4: int}>
	 */
	private static function passesWithinRetention( array $passes, int $now ): array {
		$cutoff = ApiUsage::retentionCutoffDate( $now );
		return array_values(
			array_filter(
				$passes,
				static fn( array $pass ): bool => wp_date( 'Y-m-d', $pass[1] ) >= $cutoff
			)
		);
	}

	/**
	 * 保存してある周回ごとの記録を読む。形の崩れた件は読み飛ばす（途中が抜けると、読む側には間が長く見える）。
	 *
	 * @return list<array{0: int, 1: int, 2: int, 3: int, 4: int}>
	 */
	private static function loadPasses( string $account ): array {
		$raw = get_option( self::PASSES_OPTION_PREFIX . $account, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$passes = array();
		foreach ( $raw as $pass ) {
			if ( ! is_array( $pass ) || 5 !== count( $pass ) ) {
				continue;
			}
			$pass = array_values( $pass );
			foreach ( $pass as $value ) {
				// 整数でない値（小数など）を整数に丸めて読むと、崩れた値が正しい数に見える。読み飛ばす。
				if ( ! self::isIntegerLike( $value ) ) {
					continue 2;
				}
			}
			$startedAt = (int) $pass[0];
			$endedAt   = (int) $pass[1];
			if ( $startedAt < 0 || $endedAt < $startedAt ) {
				continue;
			}
			$counts   = self::sanitizeCounts( $pass[2], $pass[3], $pass[4] );
			$passes[] = array( $startedAt, $endedAt, $counts['offers'], $counts['stale'], $counts['unfetched'] );
		}
		usort(
			$passes,
			static fn( array $a, array $b ): int => $a[1] <=> $b[1]
		);
		return $passes;
	}

	/**
	 * 整数か、整数を表す文字列か。
	 */
	private static function isIntegerLike( mixed $value ): bool {
		return is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', $value ) );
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
