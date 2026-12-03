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
 * - started: 停止が始まった時刻
 * - last_failed_at / failures: 停止中に最後に失敗した時刻と、失敗した回数
 * - ended / end: 終わり方。`recovered`（取得に成功して解けた・ended は成功した時刻）、
 *   `superseded`（終わりを見ないまま次の停止に替わった・ended は null）、null（続いている）
 *
 * 終わりを見ていない停止に時刻をでっち上げない。`superseded` と続いているものは ended を null にする
 * （記録を OFF にしていた間に解けた停止も、終わりは分からない）。
 *
 * 設定「API の利用記録を残す」が OFF の間は書かない（今ある履歴は消さない）。残す日数は ApiUsage と
 * 同じ設定。終わった停止は終わり（終わりが分からなければ最後に失敗した時刻）が日数より古くなったら捨て、
 * 続いている停止は残す。万一の膨張に備え件数にも上限を置く。option に保存する（autoload しない）。
 */
final class PauseHistory {

	public const OPTION_PREFIX = 'affilicard_pause_history_';

	public const END_RECOVERED  = 'recovered';
	public const END_SUPERSEDED = 'superseded';

	/** 残す件数の上限（古いものから捨てる）。 */
	private const MAX_ENTRIES = 500;

	/**
	 * 429 / 403 で停止を記録した（AccountPause::store から呼ぶ）。
	 *
	 * @param array{until: int, reason: string, since: int, streak: int, updated: int} $record AccountPause が保存した記録。
	 * @param bool                                                                     $isNew  新しい停止として数え始めたか。
	 */
	public static function failed( string $account, array $record, bool $isNew, int $now ): void {
		if ( ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		$entries = self::loadFresh( $account );
		$open    = self::openIndex( $entries );
		if ( $isNew || null === $open || $entries[ $open ]['reason'] !== $record['reason'] ) {
			if ( null !== $open ) {
				$entries[ $open ]['end'] = self::END_SUPERSEDED;
			}
			$entries[] = array(
				'reason'         => $record['reason'],
				'started'        => $record['since'] > 0 ? $record['since'] : $now,
				'last_failed_at' => $now,
				// 記録が OFF の間に始まった停止の続きなら、それまでの失敗の回数（streak）から数える。
				'failures'       => $isNew ? 1 : max( 1, $record['streak'] ),
				'ended'          => null,
				'end'            => null,
			);
		} else {
			$entries[ $open ]['last_failed_at'] = $now;
			++$entries[ $open ]['failures'];
		}
		self::save( $account, $entries, $now );
	}

	/**
	 * 取得に成功して停止が解けた（AccountPause::recordSuccess で停止を消したときに呼ぶ）。
	 */
	public static function recovered( string $account, int $now ): void {
		if ( ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		$entries = self::loadFresh( $account );
		$open    = self::openIndex( $entries );
		if ( null === $open ) {
			return;
		}
		$entries[ $open ]['ended'] = $now;
		$entries[ $open ]['end']   = self::END_RECOVERED;
		self::save( $account, $entries, $now );
	}

	/**
	 * 残す日数の内側の履歴を、始まりの古い順に返す。
	 *
	 * @return list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}>
	 */
	public static function entries( string $account, int $now ): array {
		return self::withinRetention( self::load( $account ), $now );
	}

	/**
	 * 残す日数より古い履歴を捨てる（設定で日数を短くしたとき）。
	 */
	public static function prune( string $account, int $now ): void {
		$entries = self::load( $account );
		if ( array() === $entries ) {
			return;
		}
		$kept = self::withinRetention( $entries, $now );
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
		update_option( self::OPTION_PREFIX . $account, self::withinRetention( $entries, $now ), false );
	}

	/**
	 * 続いている停止（end が null）のうち最後のもの。
	 *
	 * @param list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}> $entries
	 */
	private static function openIndex( array $entries ): ?int {
		for ( $i = count( $entries ) - 1; $i >= 0; $i-- ) {
			if ( null === $entries[ $i ]['end'] ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * @param list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}> $entries
	 * @return list<array{reason: string, started: int, last_failed_at: int, failures: int, ended: int|null, end: string|null}>
	 */
	private static function withinRetention( array $entries, int $now ): array {
		$cutoff = $now - GeneralSettings::apiLogRetentionDays() * DAY_IN_SECONDS;
		$kept   = array_values(
			array_filter(
				$entries,
				static fn( array $entry ): bool => null === $entry['end'] || ( $entry['ended'] ?? $entry['last_failed_at'] ) >= $cutoff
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
