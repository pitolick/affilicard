<?php
declare(strict_types=1);

namespace Affilicard\LinkCheck;

use Affilicard\Platform\PlatformConfig;
use Affilicard\Platform\PlatformDefinition;
use Affilicard\PostType\ProductPostType;
use Affilicard\Pricing\LegacyOffer;
use Affilicard\Pricing\ListingEligibility;
use Affilicard\Pricing\OfferIdentity;
use Affilicard\Provider\ProviderRegistry;
use Affilicard\Repository\ProductRepository;
use Affilicard\Repository\ProductRepositoryInterface;
use Affilicard\Settings\GeneralSettings;
use Affilicard\Util\ScalarField;

/**
 * 手入力の購入リンクの作品ページが今もあるかを、少しずつ確かめる（#199）。
 *
 * WP-Cron（{@see LinkCheckScheduler}）から 1 時間ごとに呼ばれ、1 回に確かめるのは
 * {@see self::MAX_PROBES_PER_RUN} 件まで。商品はカーソル（option）で順に回る。
 *
 * 対象（すべて満たすもの）:
 * - 設定「リンクの生存確認」（`link_check_enabled`）が ON
 * - プラットフォームが有効で、確認方法が none 以外
 * - プラットフォームの Provider が自動取得でない（API で取るものは、取得の「該当なし」で既に外れる）
 * - 購入リンクの自動更新が ON（{@see ListingEligibility::isAutoEligible()}）
 * - 作品ページ（regular_url）のホストがサービスのドメインに一致する（{@see LinkProbe::isCheckable()}）
 * - 前に確かめてから間隔（`link_check_interval_days`）が過ぎている。1 回「無い」と出たものは、
 *   確かめ直すため 1 日で次に回す
 */
final class LinkCheckRunner {

	public const CURSOR_OPTION = 'affilicard_link_check_cursor';

	/** 1 回の実行で確かめる件数の上限。 */
	public const MAX_PROBES_PER_RUN = 20;

	private const DAY = 86400;

	/** @var callable(string, list<string>, string): string */
	private $probe;

	/**
	 * @param callable(string, list<string>, string): string|null $probe テスト用の差し替え（既定は LinkProbe::probe）。
	 */
	public function __construct(
		private readonly ProductRepositoryInterface $repository,
		private readonly ProviderRegistry $providers,
		?callable $probe = null
	) {
		$this->probe = $probe ?? array( LinkProbe::class, 'probe' );
	}

	/**
	 * 1 回ぶん確かめる。
	 *
	 * @return int 確かめた件数。
	 */
	public function run( ?int $now = null ): int {
		if ( ! GeneralSettings::isLinkCheckEnabled() ) {
			return 0;
		}
		$now       = $now ?? time();
		$platforms = $this->checkablePlatforms();
		if ( array() === $platforms ) {
			return 0;
		}

		// 商品の ID だけを読む（数百件ほどの想定。本文や meta は 1 件ずつ必要な分だけ読む）。
		$ids                       = get_posts(
			array(
				'post_type'      => ProductPostType::POST_TYPE,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$ids                       = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		[ $startPost, $startSkip ] = self::readCursor();

		$probed   = 0;
		$interval = GeneralSettings::linkCheckIntervalDays() * self::DAY;
		$next     = array( 0, 0 );
		foreach ( $ids as $postId ) {
			if ( $postId < $startPost ) {
				continue;
			}
			$skip                = $postId === $startPost ? $startSkip : 0;
			$budget              = self::MAX_PROBES_PER_RUN - $probed;
			[ $count, $stopped ] = $this->checkProduct( $postId, $platforms, $now, $interval, $budget, $skip );
			$probed             += $count;
			if ( null !== $stopped ) {
				// 商品の途中で上限に届いた。次はこの商品の、確かめていない購入リンクから続ける
				// （先頭から数え直すと、購入リンクの多い商品で先頭の分だけを確かめ続けて先へ進めない）。
				$next = array( $postId, $stopped );
				break;
			}
			if ( $probed >= self::MAX_PROBES_PER_RUN ) {
				$next = array( $postId + 1, 0 );
				break;
			}
		}
		// 最後まで回ったら先頭へ戻る。
		update_option(
			self::CURSOR_OPTION,
			array(
				'post'   => $next[0],
				'offset' => $next[1],
			),
			false
		);

		return $probed;
	}

	/**
	 * 1 商品の対象の購入リンクを確かめる。
	 *
	 * 購入リンクは「確かめられる作品ページを持つもの」を先頭から数え、`$skip` 件目までは前の実行で
	 * 見たものとして飛ばす。
	 *
	 * @param array<string, PlatformDefinition> $platforms
	 * @return array{0: int, 1: int|null} 確かめた件数と、上限で止まった位置（数えた購入リンクの件数。最後まで見たら null）。
	 */
	private function checkProduct( int $postId, array $platforms, int $now, int $interval, int $budget, int $skip ): array {
		$probed   = 0;
		$position = 0;
		foreach ( ProductRepository::listingsMeta( $postId ) as $listing ) {
			if ( ! is_array( $listing ) ) {
				continue;
			}
			$code = ScalarField::string( $listing, 'platform' );
			if ( ! isset( $platforms[ $code ] ) || ! ListingEligibility::isAutoEligible( $listing ) ) {
				continue;
			}
			$platform = $platforms[ $code ];
			foreach ( LegacyOffer::offersWithFallback( $listing ) as $offer ) {
				if ( ! is_array( $offer ) ) {
					continue;
				}
				$url = trim( ScalarField::string( $offer, 'regular_url' ) );
				if ( ! LinkProbe::isCheckable( $url, $platform->linkHosts ) ) {
					continue;
				}
				++$position;
				if ( $position <= $skip || ! self::isDue( $offer, $now, $interval ) ) {
					continue;
				}
				if ( $probed >= $budget ) {
					return array( $probed, $position - 1 );
				}
				$result = (string) ( $this->probe )( $url, $platform->linkHosts, $platform->linkCheck );
				++$probed;
				$patch = LinkStatus::patchFor( $offer, $result, gmdate( 'Y-m-d\TH:i:s\Z', $now ) );
				// 確かめている間に URL が変わった・「表示に戻す」が押されたら、古い結果は書かない
				// （身元は external_id で決まるため、身元だけでは URL の変更に気づけない）。
				$this->repository->updateListingOffer( $postId, $code, $patch, OfferIdentity::of( $offer ), self::expectedState( $offer ) );
			}
		}
		return array( $probed, null );
	}

	/**
	 * 確認を始めたときの、結果を書く前に変わっていないか確かめる値。
	 *
	 * @param array<string, mixed> $offer
	 * @return array<string, string>
	 */
	public static function expectedState( array $offer ): array {
		$out = array();
		foreach ( array( 'regular_url', LinkStatus::FIELD_STATUS, LinkStatus::FIELD_GONE_COUNT, LinkStatus::FIELD_CHECKED_AT ) as $field ) {
			$out[ $field ] = ScalarField::string( $offer, $field );
		}
		return $out;
	}

	/**
	 * 続きの位置（商品 ID・その商品の中で飛ばす購入リンクの数）。読めなければ先頭から。
	 *
	 * @return array{0: int, 1: int}
	 */
	private static function readCursor(): array {
		$raw = get_option( self::CURSOR_OPTION, 0 );
		if ( is_array( $raw ) ) {
			return array( max( 0, (int) ( $raw['post'] ?? 0 ) ), max( 0, (int) ( $raw['offset'] ?? 0 ) ) );
		}
		return array( 0, 0 );
	}

	/**
	 * 確かめる時期か。
	 *
	 * @param array<string, mixed> $offer
	 */
	public static function isDue( array $offer, int $now, int $interval ): bool {
		$checked = strtotime( ScalarField::string( $offer, LinkStatus::FIELD_CHECKED_AT ) );
		if ( false === $checked ) {
			return true;
		}
		$pending = ! LinkStatus::isGone( $offer ) && (int) LinkStatus::normaliseCount( $offer[ LinkStatus::FIELD_GONE_COUNT ] ?? '0' ) > 0;
		$wait    = $pending ? self::DAY : $interval;
		return $now - $checked >= $wait;
	}

	/**
	 * 確認の対象になるプラットフォーム（code → 定義）。
	 *
	 * @return array<string, PlatformDefinition>
	 */
	private function checkablePlatforms(): array {
		$out = array();
		foreach ( PlatformConfig::all() as $platform ) {
			if ( ! $platform->enabled || LinkCheckMethod::NONE === $platform->linkCheck || array() === $platform->linkHosts ) {
				continue;
			}
			$provider = $this->providers->get( $platform->provider );
			if ( null !== $provider && $provider->isAutomatic() ) {
				continue;
			}
			$out[ $platform->code ] = $platform;
		}
		return $out;
	}
}
