<?php
declare(strict_types=1);

namespace Affilicard\Queue;

/**
 * 掃引の 1 周ぶんの「自動更新の購入リンクの数・そのうち鮮度切れの数」を account ごとに数え、
 * 周回が終わったら PriceFreshnessLog に書く。
 *
 * 掃引はカーソル方式で何回かに分けて走る（QueueMaintenance::sweep）ので、途中の集計を option に
 * 持ち越す。カーソルを巻き戻して同じ商品をもう一度読んだときに二重に数えないよう、数え終えた最後の
 * post_id（`counted_through`）も残す（掃引は post_id の昇順に読む）。カーソルが 0（周回の始まり）なら
 * 集計を空にして数え直す。前の周回が終わった時刻（`last_pass_at`）は、周回と周回の間隔を記録するために残す。
 *
 * 書くのは掃引だけ（一度に 1 つしか動かない）。option に保存する（autoload しない）。
 */
final class FreshnessTally {

	public const OPTION_KEY = 'affilicard_freshness_tally';

	/**
	 * @var array{counted_through: int, accounts: array<string, array{offers: int, stale: int}>, last_pass_at: int|null}
	 */
	private array $state;

	public function __construct() {
		$this->state = self::emptyState( null );
	}

	/**
	 * 掃引の 1 回の呼び出しの始まり。$cursorAfter は今回読み始める位置（0 なら周回の始まり）。
	 */
	public function begin( int $cursorAfter ): void {
		$this->state = self::load();
		if ( $cursorAfter <= 0 ) {
			$this->state = self::emptyState( $this->state['last_pass_at'] );
		}
	}

	/**
	 * 1 商品ぶんの数を足す。この周回で数え終えた商品（巻き戻しで読み直したもの）は足さない。
	 *
	 * @param array<string, array{offers: int, stale: int}> $perAccount
	 */
	public function addProduct( int $postId, array $perAccount ): void {
		if ( $postId <= $this->state['counted_through'] ) {
			return;
		}
		foreach ( $perAccount as $account => $counts ) {
			$current                             = $this->state['accounts'][ $account ] ?? array(
				'offers' => 0,
				'stale'  => 0,
			);
			$this->state['accounts'][ $account ] = array(
				'offers' => $current['offers'] + $counts['offers'],
				'stale'  => $current['stale'] + $counts['stale'],
			);
		}
		$this->state['counted_through'] = $postId;
	}

	/**
	 * 掃引の 1 回の呼び出しの終わり。周回が終わったら account ごとに記録へ書き、集計を空にする。
	 */
	public function finish( bool $completed, int $now ): void {
		if ( $completed ) {
			foreach ( $this->state['accounts'] as $account => $counts ) {
				PriceFreshnessLog::recordPass( (string) $account, $counts, $now, $this->state['last_pass_at'] );
			}
			$this->state = self::emptyState( $now );
		}
		update_option( self::OPTION_KEY, $this->state, false );
	}

	/**
	 * @return array{counted_through: int, accounts: array<string, array{offers: int, stale: int}>, last_pass_at: int|null}
	 */
	private static function load(): array {
		$raw = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $raw ) ) {
			return self::emptyState( null );
		}
		$lastPassAt = $raw['last_pass_at'] ?? null;
		$state      = self::emptyState( is_numeric( $lastPassAt ) && (int) $lastPassAt > 0 ? (int) $lastPassAt : null );

		$state['counted_through'] = max( 0, (int) ( $raw['counted_through'] ?? 0 ) );
		foreach ( is_array( $raw['accounts'] ?? null ) ? $raw['accounts'] : array() as $account => $counts ) {
			if ( ! is_string( $account ) || '' === $account || ! is_array( $counts ) ) {
				continue;
			}
			$state['accounts'][ $account ] = array(
				'offers' => max( 0, (int) ( $counts['offers'] ?? 0 ) ),
				'stale'  => max( 0, (int) ( $counts['stale'] ?? 0 ) ),
			);
		}
		return $state;
	}

	/**
	 * @return array{counted_through: int, accounts: array<string, array{offers: int, stale: int}>, last_pass_at: int|null}
	 */
	private static function emptyState( ?int $lastPassAt ): array {
		return array(
			'counted_through' => 0,
			'accounts'        => array(),
			'last_pass_at'    => $lastPassAt,
		);
	}
}
