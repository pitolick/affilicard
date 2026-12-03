<?php
declare(strict_types=1);

namespace Affilicard\Queue;

use Affilicard\Settings\GeneralSettings;
use Affilicard\Util\OptionCache;

/**
 * account ごとの API 呼び出しの日次集計（呼び出し回数・429・403・成功・そのほかの失敗）。
 *
 * 1 日の上限がある API（Amazon Creators API）で、上限に対してどれだけ使っているか、上限に
 * 当たっているかを更新キューの画面と `GET /affilicard/v1/api-status` で見えるようにするためのもの。
 * 日付はサイトのタイムゾーンで区切る。
 *
 * - 設定「API の利用記録を残す」（`api_log_enabled`）が OFF なら新しく数えない。今ある記録は消さない。
 * - 残す日数は設定「記録を残す日数」（`api_log_retention_days`・既定 7 日・今日を 1 日目に暦の日で数える）。
 *   記録するたびと prune() で古い日を捨てる。読むとき（days()）も日数の内側だけを返す（OFF の間は
 *   記録が書かれず切り詰めも起きないため）。
 * - 同時に動くワーカーどうしの読み書きは排他しない。ほぼ同時に足すと、回数が少なめになることがある
 *   （目安の数として使う）。リクエスト内キャッシュの古さで落とすことはない。
 *
 * 集計は「API に届いた呼び出し」だけを数える（通信断・認証前の失敗は API の上限を消費しない）。
 * `calls` は届いたリクエストの数（401 でトークンを取り直して再送したら 2）。残りは 1 回の取得の結果で 1 つずつ数える:
 * `succeeded`（200 で応答を読めた）・`rate_limited`（429）・`not_eligible`（403 の利用条件）・`failed`（それ以外。
 * 5xx・そのほかの 4xx・応答を読めない 200・再送の途中の通信断など）。保存済みと同じ認証情報での接続テストも
 * 1 回の取得として数える（上限を消費するため）。
 * option に保存する（autoload しない）。
 */
final class ApiUsage {

	public const OPTION_PREFIX = 'affilicard_api_usage_';

	public const KIND_CALLS        = 'calls';
	public const KIND_RATE_LIMITED = 'rate_limited';
	public const KIND_NOT_ELIGIBLE = 'not_eligible';
	public const KIND_SUCCEEDED    = 'succeeded';
	public const KIND_FAILED       = 'failed';

	private const KINDS = array( self::KIND_CALLS, self::KIND_RATE_LIMITED, self::KIND_NOT_ELIGIBLE, self::KIND_SUCCEEDED, self::KIND_FAILED );

	/**
	 * @param int $count 足す回数（401 でトークンを取り直して再送したときは 2 回ぶん）。
	 */
	public static function record( string $account, string $kind, int $now, int $count = 1 ): void {
		if ( ! in_array( $kind, self::KINDS, true ) || ! GeneralSettings::isApiLogEnabled() ) {
			return;
		}
		// 別のワーカーが足した回数を落とさないよう、リクエスト内キャッシュを捨てて読む。
		OptionCache::forget( self::OPTION_PREFIX . $account );
		$days = self::load( $account );
		$date = wp_date( 'Y-m-d', $now );
		if ( ! isset( $days[ $date ] ) ) {
			$days[ $date ] = self::empty();
		}
		$days[ $date ][ $kind ] += max( 1, $count );
		update_option( self::OPTION_PREFIX . $account, self::withinRetention( $days, $now ), false );
	}

	/**
	 * その日（サイトのタイムゾーン）の集計。記録が無ければすべて 0。
	 *
	 * @return array{calls: int, rate_limited: int, not_eligible: int, succeeded: int, failed: int}
	 */
	public static function forDay( string $account, int $now ): array {
		$days = self::load( $account );
		return $days[ wp_date( 'Y-m-d', $now ) ] ?? self::empty();
	}

	/**
	 * 残す日数の内側の記録を、日付の古い順に返す（記録の無い日は含めない）。
	 *
	 * @return list<array{date: string, calls: int, rate_limited: int, not_eligible: int, succeeded: int, failed: int}>
	 */
	public static function days( string $account, int $now ): array {
		$rows = array();
		foreach ( array_reverse( self::withinRetention( self::load( $account ), $now ), true ) as $date => $counts ) {
			$rows[] = array_merge( array( 'date' => (string) $date ), $counts );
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
	 * 残す日数の内側でいちばん古い日（サイトのタイムゾーンの Y-m-d）。今日（$now の日）を 1 日目に数える。
	 * PauseHistory も同じ区切りを使う。
	 *
	 * 暦の日で数える（`$now - N * 86400` だと、夏時間の切り替わる日に 1 日ずれる）。
	 */
	public static function retentionCutoffDate( int $now ): string {
		$days = GeneralSettings::apiLogRetentionDays() - 1;
		return ( new \DateTimeImmutable( '@' . $now ) )
			->setTimezone( wp_timezone() )
			->modify( '-' . $days . ' days' )
			->format( 'Y-m-d' );
	}

	/**
	 * 残す日数の内側の日だけを、日付の新しい順に返す。
	 *
	 * @param array<string, array{calls: int, rate_limited: int, not_eligible: int, succeeded: int, failed: int}> $days
	 * @return array<string, array{calls: int, rate_limited: int, not_eligible: int, succeeded: int, failed: int}>
	 */
	private static function withinRetention( array $days, int $now ): array {
		$cutoff = self::retentionCutoffDate( $now );
		$kept   = array();
		foreach ( $days as $date => $counts ) {
			if ( $date >= $cutoff ) {
				$kept[ $date ] = $counts;
			}
		}
		krsort( $kept );
		return $kept;
	}

	/**
	 * @return array<string, array{calls: int, rate_limited: int, not_eligible: int, succeeded: int, failed: int}>
	 */
	private static function load( string $account ): array {
		$raw = get_option( self::OPTION_PREFIX . $account, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$days = array();
		foreach ( $raw as $date => $counts ) {
			if ( ! is_string( $date ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! is_array( $counts ) ) {
				continue;
			}
			$row = self::empty();
			foreach ( self::KINDS as $kind ) {
				$row[ $kind ] = max( 0, (int) ( $counts[ $kind ] ?? 0 ) );
			}
			$days[ $date ] = $row;
		}
		return $days;
	}

	/**
	 * @return array{calls: int, rate_limited: int, not_eligible: int, succeeded: int, failed: int}
	 */
	private static function empty(): array {
		return array(
			self::KIND_CALLS        => 0,
			self::KIND_RATE_LIMITED => 0,
			self::KIND_NOT_ELIGIBLE => 0,
			self::KIND_SUCCEEDED    => 0,
			self::KIND_FAILED       => 0,
		);
	}
}
