<?php
declare(strict_types=1);

namespace Affilicard\Queue;

use Affilicard\Settings\GeneralSettings;
use Affilicard\Util\OptionCache;

/**
 * account ごとの「API の上限（429）・利用条件（403）で価格更新を止めた」履歴。
 *
 * AccountPause が持つのは「今の停止」1 件だけで、取得に成功すると消える。あとから「いつ、
 * どの理由で、どれだけ止まっていたか」を振り返れるよう、停止の始まりと終わりをここに残す
 * （更新キューの画面と `GET /affilicard/v1/api-status` で見る）。
 *
 * 1 件は次の形（時刻は UNIX 秒）:
 * - reason: `rate_limited`（429）/ `not_eligible`（403）
 * - started: 停止が始まった時刻（AccountPause の記録の since）
 * - last_failed_at / failures: 停止中に最後に失敗した時刻と、失敗した回数（AccountPause の streak）
 * - ended / end: 終わり方。`recovered`（取得に成功して解けた・ended は成功した時刻）、
 *   `superseded`（終わりを見ないまま次の停止が始まった・ended は null）、null（終わりを記録していない）
 *
 * ## 同じ停止の見分け方
 *
 * 1 回の停止は (reason, started) で見分ける。AccountPause は 1 回の停止の間 since を変えないので、
 * 同じ記録から何度書いても 1 件にまとまる（同時に動くワーカーの書き込みが前後しても行が重複しない）。
 * 終わりも、消した記録の since の停止だけに付ける。
 *
 * 終わりを見ていない停止に時刻をでっち上げない。`superseded` と、終わりを記録していないもの
 * （記録を OFF にしていた間に解けたなど）は ended を null にする。
 *
 * ## 残す期間
 *
 * 設定「API の利用記録を残す」が OFF の間は書かない（今ある履歴は消さない）。残す日数は ApiUsage と
 * 同じ設定・同じ区切り（今日を 1 日目に暦の日で数える）。終わった日（終わりが分からなければ最後に
 * 失敗した日）が区切りより古い停止を捨てる。今の停止（AccountPause の記録と同じ停止）は日数に関係なく
 * 残す。万一の膨張に備え件数にも上限を置く。option に保存する（autoload しない）。
 *
 * 同時に動くワーカーどうしの読み書きは排他しない（ほぼ同時に書くと、片方の更新が後から書いた側に
 * 上書きされることがある）。
 */
final class PauseHistory {

	public const OPTION_PREFIX = 'affilicard_pause_history_';

	public const END_RECOVERED  = 'recovered';
	public const END_SUPERSEDED = 'superseded';

	/** 残す件数の上限（古いものから捨てる）。 */
	private const MAX_ENTRIES = 500;

	/**
	 * 429 / 403 で停止を記録した（AccountPause::store から、保存した記録を渡して呼ぶ）。
	 *
	 * 今の停止かどうかは、時刻ではなく保存されている停止の記録（キャッシュを捨てて読み直す）で決める
	 * （時刻は秒単位なので、同じ秒に別の書き込みがあると前後を決められない）。
	 * - この記録が今の停止なら、この停止を続いている扱いにし（先に解けた・替わったとされていても戻す）、
	 *   ほかの終わりを記録していない停止を「次の停止に替わった」にする
	 * - 今の停止が別の停止なら（この書き込みが遅れて届いた）、この停止を「次の停止に替わった」にする
	 * - 停止の記録が無ければ（成功で消えた後に遅れて届いた）、終わり方は変えない
	 *
	 * @param array{until: int, reason: string, since: int, streak: int, updated: int} $record
	 */
	public static function failed( string $account, array $record ): void {
		if ( ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		$entries = self::loadFresh( $account );
		$index   = self::find( $entries, $record['reason'], $record['since'] );
		if ( null === $index ) {
			$entries[] = array(
				'reason'         => $record['reason'],
				'started'        => $record['since'],
				'last_failed_at' => $record['updated'],
				'failures'       => max( 1, $record['streak'] ),
				'ended'          => null,
				'end'            => null,
			);
			$index     = count( $entries ) - 1;
		} else {
			$entries[ $index ]['last_failed_at'] = max( $entries[ $index ]['last_failed_at'], $record['updated'] );
			$entries[ $index ]['failures']       = max( $entries[ $index ]['failures'], $record['streak'] );
		}

		$current = self::currentPause( $account );
		if ( self::isCurrent( $entries[ $index ], $current ) ) {
			$entries[ $index ]['ended'] = null;
			$entries[ $index ]['end']   = null;
			foreach ( $entries as $i => $entry ) {
				if ( $i !== $index && null === $entry['end'] ) {
					$entries[ $i ]['end'] = self::END_SUPERSEDED;
				}
			}
		} elseif ( null !== $current && null === $entries[ $index ]['end'] ) {
			$entries[ $index ]['end'] = self::END_SUPERSEDED;
		}
		self::save( $account, $entries, $record['updated'] );
	}

	/**
	 * 取得に成功して停止が解けた（AccountPause::recordSuccess で記録を消したときに、消した記録を渡して呼ぶ）。
	 *
	 * 消した後に別のワーカーが同じ停止の続きを書き戻していれば（成功と並行して 429 を受けた）、
	 * 停止は続いているので終わりを付けない。
	 *
	 * @param array{until: int, reason: string, since: int, streak: int, updated: int} $record 消した記録。
	 * @param int                                                                      $now    成功した時刻。
	 */
	public static function recovered( string $account, array $record, int $now ): void {
		if ( ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		$entries = self::loadFresh( $account );
		$index   = self::find( $entries, $record['reason'], $record['since'] );
		// 記録を OFF にしていた間に始まった停止は、履歴に無いので何もしない。
		if ( null === $index
			|| self::END_RECOVERED === $entries[ $index ]['end']
			|| self::isCurrent( $entries[ $index ], self::currentPause( $account ) ) ) {
			return;
		}
		// 先に「次の停止に替わった」とされていても、解けたことが分かったので解けたにする。
		$entries[ $index ]['ended'] = $now;
		$entries[ $index ]['end']   = self::END_RECOVERED;
		self::save( $account, $entries, $now );
	}

	/**
	 * 残す日数の内側の履歴を、始まりの古い順に返す。
	 *
	 * @return list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}>
	 */
	public static function entries( string $account, int $now ): array {
		return self::withinRetention( self::load( $account ), $now, AccountPause::get( $account ) );
	}

	/**
	 * 停止の記録（AccountPause）と同じ停止か。
	 *
	 * @param array{reason: string, started: int}                                           $entry
	 * @param array{until: int, reason: string, since: int, streak: int, updated: int}|null $current
	 */
	public static function isCurrent( array $entry, ?array $current ): bool {
		return null !== $current && $current['reason'] === $entry['reason'] && $current['since'] === $entry['started'];
	}

	/**
	 * 残す日数より古い履歴を捨てる（設定で日数を短くしたとき）。
	 */
	public static function prune( string $account, int $now ): void {
		$entries = self::loadFresh( $account );
		if ( array() === $entries ) {
			return;
		}
		$kept = self::withinRetention( $entries, $now, AccountPause::get( $account ) );
		if ( count( $kept ) !== count( $entries ) ) {
			update_option( self::OPTION_PREFIX . $account, $kept, false );
		}
	}

	public static function delete( string $account ): void {
		delete_option( self::OPTION_PREFIX . $account );
	}

	/**
	 * @param list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}> $entries
	 */
	private static function save( string $account, array $entries, int $now ): void {
		update_option( self::OPTION_PREFIX . $account, self::withinRetention( $entries, $now, AccountPause::get( $account ) ), false );
	}

	/**
	 * 保存されている今の停止の記録（別のワーカーが書いた記録を見落とさないよう、キャッシュを捨てて読む）。
	 *
	 * @return array{until: int, reason: string, since: int, streak: int, updated: int}|null
	 */
	private static function currentPause( string $account ): ?array {
		OptionCache::forget( AccountPause::OPTION_PREFIX . $account );
		return AccountPause::get( $account );
	}

	/**
	 * @param list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}> $entries
	 */
	private static function find( array $entries, string $reason, int $started ): ?int {
		foreach ( $entries as $i => $entry ) {
			if ( $entry['reason'] === $reason && $entry['started'] === $started ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * @param list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}> $entries
	 * @param array{until: int, reason: string, since: int, streak: int, updated: int}|null                                    $current 今の停止の記録。
	 * @return list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}>
	 */
	private static function withinRetention( array $entries, int $now, ?array $current ): array {
		$cutoff = ApiUsage::retentionCutoffDate( $now );
		$kept   = array_values(
			array_filter(
				$entries,
				static fn( array $entry ): bool => self::isCurrent( $entry, $current )
					|| wp_date( 'Y-m-d', $entry['ended'] ?? $entry['last_failed_at'] ) >= $cutoff
			)
		);
		usort( $kept, static fn( array $a, array $b ): int => $a['started'] <=> $b['started'] );
		return array_slice( $kept, -self::MAX_ENTRIES );
	}

	/**
	 * 書き換える前は、別のワーカーが書いた履歴を落とさないようリクエスト内キャッシュを捨てて読む。
	 *
	 * @return list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}>
	 */
	private static function loadFresh( string $account ): array {
		OptionCache::forget( self::OPTION_PREFIX . $account );
		return self::load( $account );
	}

	/**
	 * @return list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}>
	 */
	private static function load( string $account ): array {
		$raw = get_option( self::OPTION_PREFIX . $account, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$entries = array();
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['started'] ) ) {
				continue;
			}
			$end       = $item['end'] ?? null;
			$end       = in_array( $end, array( self::END_RECOVERED, self::END_SUPERSEDED ), true ) ? $end : null;
			$entries[] = array(
				'reason'         => AccountPause::REASON_NOT_ELIGIBLE === ( $item['reason'] ?? '' ) ? AccountPause::REASON_NOT_ELIGIBLE : AccountPause::REASON_RATE_LIMITED,
				'started'        => (int) $item['started'],
				'last_failed_at' => (int) ( $item['last_failed_at'] ?? $item['started'] ),
				'failures'       => max( 1, (int) ( $item['failures'] ?? 1 ) ),
				'ended'          => self::END_RECOVERED === $end && isset( $item['ended'] ) ? (int) $item['ended'] : null,
				'end'            => $end,
			);
		}
		return $entries;
	}
}
