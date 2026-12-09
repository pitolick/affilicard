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
		$ids    = get_posts(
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
		$ids    = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );

		$probed   = 0;
		$interval = GeneralSettings::linkCheckIntervalDays() * self::DAY;
		$next     = 0;
		foreach ( $ids as $postId ) {
			if ( $postId <= $cursor ) {
				continue;
			}
			$budget                = self::MAX_PROBES_PER_RUN - $probed;
			[ $count, $completed ] = $this->checkProduct( $postId, $platforms, $now, $interval, $budget );
			$probed               += $count;
			if ( ! $completed ) {
				// 商品の途中で上限に届いた。次はこの商品から続ける（確かめ済みの購入リンクは間隔で飛ばされる）。
				$next = $postId - 1;
				break;
			}
			if ( $probed >= self::MAX_PROBES_PER_RUN ) {
				$next = $postId;
				break;
			}
		}
		// 最後まで回ったら先頭へ戻る。
		update_option( self::CURSOR_OPTION, max( 0, $next ), false );

		return $probed;
	}

	/**
	 * 1 商品の対象の購入リンクを確かめる。
	 *
	 * @param array<string, PlatformDefinition> $platforms
	 * @return array{0: int, 1: bool} 確かめた件数と、商品の最後まで見たか。
	 */
	private function checkProduct( int $postId, array $platforms, int $now, int $interval, int $budget ): array {
		$probed = 0;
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
				if ( ! LinkProbe::isCheckable( $url, $platform->linkHosts ) || ! self::isDue( $offer, $now, $interval ) ) {
					continue;
				}
				if ( $probed >= $budget ) {
					return array( $probed, false );
				}
				$result = (string) ( $this->probe )( $url, $platform->linkHosts, $platform->linkCheck );
				++$probed;
				$patch = LinkStatus::patchFor( $offer, $result, gmdate( 'Y-m-d\TH:i:s\Z', $now ) );
				$this->repository->updateListingOffer( $postId, $code, $patch, OfferIdentity::of( $offer ) );
			}
		}
		return array( $probed, true );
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
