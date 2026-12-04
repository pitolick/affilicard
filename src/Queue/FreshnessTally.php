<?php
declare(strict_types=1);

namespace Affilicard\Queue;

use Affilicard\Settings\GeneralSettings;
use Affilicard\Util\OptionCache;

/**
 * 掃引の 1 周ぶんの「自動更新の購入リンクの数・そのうち鮮度切れの数・未取得（まだ価格を確かめても取得を試してもいない）の数」を
 * account ごとに数え、周回が終わったら PriceFreshnessLog に書く。
 *
 * 掃引はカーソル方式で何回かに分けて走る（QueueMaintenance::sweep）ので、途中の集計を option に
 * 持ち越す。カーソルを巻き戻して同じ商品をもう一度読んだときに二重に数えないよう、数え終えた最後の
 * post_id（`counted_through`）も残す（掃引は post_id の昇順に読む）。カーソルが 0（周回の始まり）なら
 * 集計を空にして数え直し、周回が始まった時刻（`pass_started_at`）を残す。
 *
 * 周回と周回の間隔は、その account を前に記録した周回が**始まった**時刻（`last_pass_start_by_account`）から、
 * 今の周回が終わった時刻までで測る。前の周回でも今の周回でも読んだ購入リンクは、前の周回の始まりより後に読まれ、
 * 今の周回の終わりより前に読まれるので、続けて 2 回読んだ間の時間がこれを超えない（前の周回で読まなかった購入
 * リンク〈その周回の間だけ自動更新から外していた等〉は、これより長く読まれていないことがある。終わりどうしで測ると、キューが詰まって
 * 周回が長引いたときに、周回の初めに読んだ購入リンクを見ていない時間より短く出る）。account ごとに持つのは、
 * ある account を数えなかった周回（プラットフォームを無効にした間など）をはさんだときに、その account の間隔を
 * 短く見せないため。
 *
 * 次に読み始める位置（`next_cursor`）も残し、掃引のカーソルと食い違ったら（周回の途中でこのクラスを
 * 入れた更新・古い版へ戻して上げ直した・「記録を消す」で集計を消した等）、その周回は先頭から数えていないので
 * 記録しない（`partial`）。記録すると、カーソルより手前の鮮度切れが抜けて少なく出る。
 * 記録を OFF にしていた間に数えた件数も残さない（記録が OFF の状態で始まった呼び出しを含む周回と、
 * 終わったときに OFF だった周回は記録しない。PauseHistory が OFF の間に始まった停止を記録しないのと同じ扱い）。
 * ON/OFF は呼び出しの始まりと周回の終わりに保存先から読み直す（別のリクエストで変えた設定を見落とさない）。
 * 1 回の呼び出しの途中で OFF にしてその呼び出しの間に ON に戻したときは見分けない。
 *
 * 前の周回の始まりの時刻（`last_pass_start_by_account`）は記録した周回のものだけを残す。記録しなかった周回をはさむと、
 * 次に記録する周回の間隔はその周回をまたいで長く出る（先頭から数えていない周回では、前の周回が分からないので null）。
 * 前の版は account に関わらず前の周回の終わりの時刻を 1 つだけ（`last_pass_at`）残し、周回の始まりの時刻を
 * 残していなかった。どちらも使わない（この版に上げて最初に記録する周回は、前の周回が分からないとする。
 * 前の版が始めた周回は始まりの時刻が分からないので記録しない）。
 *
 * 周回の途中でプラットフォームを有効・無効に切り替えたときは見分けない（その周回は、その account の購入リンクを
 * 一部だけ数えて記録する）。
 *
 * 書くのは掃引だけ（一度に 1 つしか動かない）。option に保存する（autoload しない）。
 */
final class FreshnessTally {

	public const OPTION_KEY = 'affilicard_freshness_tally';

	/**
	 * @var array{counted_through: int, accounts: array<string, array{offers: int, stale: int, unfetched: int}>, pass_started_at: int|null, last_pass_start_by_account: array<string, int>, next_cursor: int|null, partial: bool}
	 */
	private array $state;

	public function __construct() {
		$this->state = self::emptyState( array() );
	}

	/**
	 * 掃引の 1 回の呼び出しの始まり。$cursorAfter は今回読み始める位置（0 なら周回の始まり）、$now は今の時刻。
	 */
	public function begin( int $cursorAfter, int $now ): void {
		// 別のワーカーが書いた集計を読み直す（掃引のカーソルと同じ時点の値にそろえる）。
		OptionCache::forget( self::OPTION_KEY );
		$this->state = self::load();
		if ( $cursorAfter <= 0 ) {
			$this->state                    = self::emptyState( $this->state['last_pass_start_by_account'] );
			$this->state['pass_started_at'] = $now;
		} elseif ( $this->state['next_cursor'] !== $cursorAfter || null === $this->state['pass_started_at'] ) {
			// 前回の続きではない（先頭から数えていない）か、周回が始まった時刻が分からない（前の版が始めた周回）。
			// この周回は記録しない。
			$this->state            = self::emptyState( array() );
			$this->state['partial'] = true;
		}
		if ( ! self::isLogEnabled() ) {
			// 記録が OFF の間に数えた件数を、ON に戻した後に終わった周回の記録に入れない。
			$this->state['partial'] = true;
		}
	}

	/**
	 * 1 商品ぶんの数を足す。この周回で数え終えた商品（巻き戻しで読み直したもの）は足さない。
	 *
	 * @param array<string, array{offers: int, stale: int, unfetched: int}> $perAccount
	 */
	public function addProduct( int $postId, array $perAccount ): void {
		if ( $postId <= $this->state['counted_through'] ) {
			return;
		}
		foreach ( $perAccount as $account => $counts ) {
			$current                             = $this->state['accounts'][ $account ] ?? self::zero();
			$this->state['accounts'][ $account ] = array(
				'offers'    => $current['offers'] + $counts['offers'],
				'stale'     => $current['stale'] + $counts['stale'],
				'unfetched' => $current['unfetched'] + $counts['unfetched'],
			);
		}
		$this->state['counted_through'] = $postId;
	}

	/**
	 * 掃引の 1 回の呼び出しの終わり。周回が終わったら account ごとに記録へ書き、集計を空にする。
	 * 終わっていなければ、次に読み始める位置（掃引が保存するカーソル）を残す。
	 */
	public function finish( bool $completed, int $now, int $nextCursor ): void {
		if ( $completed ) {
			$startedAt = $this->state['pass_started_at'];
			$recorded  = ! $this->state['partial'] && null !== $startedAt && self::isLogEnabled();
			$lastStart = $this->state['last_pass_start_by_account'];
			if ( $recorded ) {
				foreach ( $this->state['accounts'] as $account => $counts ) {
					$account = (string) $account;
					PriceFreshnessLog::recordPass( $account, $counts, $now, $startedAt, $lastStart[ $account ] ?? null );
					$lastStart[ $account ] = $startedAt;
				}
			}
			// 間隔は「その account を前に記録した周回」から測る。記録しなかった周回・その account を数えなかった周回の
			// 時刻を使うと、読む側に見えない周回をはさんだ間隔が短く見える（OFF の期間をまたいでも表示期限より短く出てしまう）。
			$this->state = self::emptyState( $lastStart );
		} else {
			$this->state['next_cursor'] = $nextCursor;
		}
		update_option( self::OPTION_KEY, $this->state, false );
	}

	/**
	 * 記録の ON/OFF を保存先から読み直して返す。掃引は長く動くワーカー（Action Scheduler の実行）で走るので、
	 * リクエストの初めに読んだ値のままだと、別のリクエストで OFF にした後の周回も記録してしまう。
	 */
	private static function isLogEnabled(): bool {
		OptionCache::forget( GeneralSettings::OPTION_KEY );
		return GeneralSettings::isApiLogEnabled();
	}

	/**
	 * @return array{counted_through: int, accounts: array<string, array{offers: int, stale: int, unfetched: int}>, pass_started_at: int|null, last_pass_start_by_account: array<string, int>, next_cursor: int|null, partial: bool}
	 */
	private static function load(): array {
		$raw = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $raw ) ) {
			return self::emptyState( array() );
		}
		// 前の版の account 共通の時刻（`last_pass_at`）は読まない（クラスの説明）。
		$lastStart = array();
		foreach ( is_array( $raw['last_pass_start_by_account'] ?? null ) ? $raw['last_pass_start_by_account'] : array() as $account => $at ) {
			if ( is_string( $account ) && '' !== $account && is_numeric( $at ) && (int) $at >= 0 ) {
				$lastStart[ $account ] = (int) $at;
			}
		}
		$state = self::emptyState( $lastStart );

		$startedAt                = $raw['pass_started_at'] ?? null;
		$state['pass_started_at'] = is_numeric( $startedAt ) && (int) $startedAt >= 0 ? (int) $startedAt : null;

		$state['counted_through'] = max( 0, (int) ( $raw['counted_through'] ?? 0 ) );
		$nextCursor               = $raw['next_cursor'] ?? null;
		$state['next_cursor']     = is_numeric( $nextCursor ) ? (int) $nextCursor : null;
		$state['partial']         = true === ( $raw['partial'] ?? false );
		foreach ( is_array( $raw['accounts'] ?? null ) ? $raw['accounts'] : array() as $account => $counts ) {
			if ( ! is_string( $account ) || '' === $account || ! is_array( $counts ) ) {
				continue;
			}
			$state['accounts'][ $account ] = array(
				'offers'    => max( 0, (int) ( $counts['offers'] ?? 0 ) ),
				'stale'     => max( 0, (int) ( $counts['stale'] ?? 0 ) ),
				'unfetched' => max( 0, (int) ( $counts['unfetched'] ?? 0 ) ),
			);
		}
		return $state;
	}

	/**
	 * @return array{offers: int, stale: int, unfetched: int}
	 */
	private static function zero(): array {
		return array(
			'offers'    => 0,
			'stale'     => 0,
			'unfetched' => 0,
		);
	}

	/**
	 * @param array<string, int> $lastPassStartByAccount
	 * @return array{counted_through: int, accounts: array<string, array{offers: int, stale: int, unfetched: int}>, pass_started_at: int|null, last_pass_start_by_account: array<string, int>, next_cursor: int|null, partial: bool}
	 */
	private static function emptyState( array $lastPassStartByAccount ): array {
		return array(
			'counted_through'            => 0,
			'accounts'                   => array(),
			'pass_started_at'            => null,
			'last_pass_start_by_account' => $lastPassStartByAccount,
			'next_cursor'                => null,
			'partial'                    => false,
		);
	}
}
