<?php
declare(strict_types=1);

namespace Affilicard\Platform;

/**
 * `affilicard_platforms` オプションを読み書きする。
 *
 * オプションは PlatformDefinition::toArray() の配列を直接 PHP serialize で保存する
 * （WordPress option API がシリアライズを担当）。
 */
final class PlatformConfig {

	public const OPTION_KEY = 'affilicard_platforms';

	/**
	 * 全プラットフォームを displayOrder 昇順で返す。
	 *
	 * @return list<PlatformDefinition>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$definitions = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			try {
				$definitions[] = PlatformDefinition::fromArray( $entry );
			} catch ( \InvalidArgumentException $e ) {
				continue;
			}
		}

		self::sortByDisplayOrder( $definitions );
		return $definitions;
	}

	public static function find( string $code ): ?PlatformDefinition {
		foreach ( self::all() as $definition ) {
			if ( $definition->code === $code ) {
				return $definition;
			}
		}
		return null;
	}

	/**
	 * PlatformDefinition もしくは配列の配列を受け取り、保存する。
	 *
	 * 同じ code は最後に書かれたものが勝つ（dedupe）。displayOrder 昇順で並べてから保存する。
	 *
	 * @param array<int, PlatformDefinition|array<string, mixed>> $platforms
	 */
	public static function save( array $platforms ): void {
		/** @var array<string, PlatformDefinition> $by_code */
		$by_code = array();
		foreach ( $platforms as $entry ) {
			if ( $entry instanceof PlatformDefinition ) {
				$definition = $entry;
			} elseif ( is_array( $entry ) ) {
				try {
					$definition = PlatformDefinition::fromArray( $entry );
				} catch ( \InvalidArgumentException $e ) {
					continue;
				}
			} else {
				continue;
			}
			$by_code[ $definition->code ] = $definition;
		}

		$definitions = array_values( $by_code );
		self::sortByDisplayOrder( $definitions );

		$serialized = array();
		foreach ( $definitions as $definition ) {
			$serialized[] = $definition->toArray();
		}

		update_option( self::OPTION_KEY, $serialized, false );
	}

	/**
	 * デフォルトのプラットフォーム定義（12 件: ebook 3 + vod 9）。Plugin::onActivate で seed する想定。
	 *
	 * VOD は配信していると確かめられたサービスを、アフィリエイトの有無に関係なく置く（#198）。
	 * 並びはアフィリエイトのあるサービスを先にする:
	 *
	 * 1. 作品単位のアフィリエイトリンクを作れるサービス（U-NEXT・Hulu・Prime Video・DMM TV）
	 * 2. 入会ページにしかアフィリエイトリンクを作れないサービス（Disney+・ABEMA・dアニメストア・
	 *    WOWOWオンデマンド）。購入リンクの `regular_url` に作品ページ、`affiliate_url` に入会ページの
	 *    アフィリエイトリンクを入れる運用（README「入会ページにしかアフィリエイトリンクを作れないサービス」）
	 * 3. アフィリエイトの無いサービス（Netflix。`affiliate: false`）
	 *
	 * `linkHosts` はサービスのドメインなので既定に入れるが、`linkTemplate` はトラッキング ID を含みサイトごとに
	 * 違うため空にする（管理者が設定画面で入れる）。
	 *
	 * 作品ページの生存確認（`linkCheck`）は、どのサービスも既定で「確認しない」にする。確かめた範囲では、
	 * 404 を返す Disney+・Netflix も robots.txt で検索エンジンなど以外のアクセスを断っている（2026-12-10）。
	 *
	 * カードの注意文（`cardNote`）は、サービスの規約が載せた記事に文面を求めるもの（U-NEXT）だけ既定に入れる。
	 *
	 * 既定値が使われるのは初回有効化時の seed だけで、保存済みのサイトには影響しない。
	 *
	 * @return list<PlatformDefinition>
	 */
	public static function defaults(): array {
		return array(
			new PlatformDefinition(
				'dmm-books',
				__( 'DMMブックス', 'affilicard' ),
				'dmm-ebook',
				1,
				true,
				array( 'ebook' ),
				__( 'DMMブックスで読む', 'affilicard' ),
				'#d72d65',
				'#ffffff',
				eligibleProvider: 'dmm-ebook',
				priceTtlHours: 24
			),
			new PlatformDefinition(
				'amazon-kindle',
				__( 'Amazon Kindle', 'affilicard' ),
				'manual',
				2,
				true,
				array( 'ebook' ),
				__( 'Kindleで読む', 'affilicard' ),
				'#ff9900',
				'#000000',
				eligibleProvider: 'amazon-creators',
				priceTtlHours: 24
			),
			new PlatformDefinition(
				'rakuten-kobo',
				__( '楽天Kobo', 'affilicard' ),
				'rakuten-kobo',
				3,
				true,
				array( 'ebook' ),
				__( '楽天Koboで読む', 'affilicard' ),
				'#bf0000',
				'#ffffff',
				eligibleProvider: 'rakuten-kobo',
				priceTtlHours: 24
			),
			new PlatformDefinition(
				'u-next',
				__( 'U-NEXT', 'affilicard' ),
				'manual',
				5,
				true,
				array( 'vod' ),
				__( 'U-NEXTで見る', 'affilicard' ),
				'#000000',
				'#ffffff',
				priceTtlHours: 24,
				linkHosts: array( 'video.unext.jp' ),
				// U-NEXT のアフィリエイトガイドラインが、U-NEXT を載せた記事に求める注意文。
				/* translators: Keep {date} as is. It is replaced with the year and month the listing was confirmed. */
				cardNote: __( '本ページの情報は{date}時点のものです。最新の配信状況はU-NEXTサイトにてご確認ください。', 'affilicard' )
			),
			new PlatformDefinition(
				'hulu',
				__( 'Hulu', 'affilicard' ),
				'manual',
				6,
				true,
				array( 'vod' ),
				__( 'Huluで見る', 'affilicard' ),
				'#1ce783',
				'#000000',
				priceTtlHours: 24,
				linkHosts: array( 'hulu.jp' )
			),
			new PlatformDefinition(
				'prime-video',
				__( 'Prime Video', 'affilicard' ),
				'manual',
				7,
				true,
				array( 'vod' ),
				__( 'Prime Videoで見る', 'affilicard' ),
				'#00a8e1',
				'#ffffff',
				eligibleProvider: 'amazon-creators',
				priceTtlHours: 24,
				linkHosts: array( 'amazon.co.jp' )
			),
			new PlatformDefinition(
				'dmm-tv',
				__( 'DMM TV', 'affilicard' ),
				'manual',
				8,
				true,
				array( 'vod' ),
				__( 'DMM TVで見る', 'affilicard' ),
				'#222222',
				'#ffffff',
				priceTtlHours: 24,
				linkHosts: array( 'tv.dmm.com' )
			),
			new PlatformDefinition(
				'disney-plus',
				__( 'Disney+', 'affilicard' ),
				'manual',
				9,
				true,
				array( 'vod' ),
				__( 'Disney+で見る', 'affilicard' ),
				'#01147c',
				'#ffffff',
				priceTtlHours: 24,
				linkHosts: array( 'disneyplus.com' )
			),
			new PlatformDefinition(
				'abema',
				__( 'ABEMA', 'affilicard' ),
				'manual',
				10,
				true,
				array( 'vod' ),
				__( 'ABEMAで見る', 'affilicard' ),
				'#000000',
				'#ffffff',
				priceTtlHours: 24,
				linkHosts: array( 'abema.tv' )
			),
			new PlatformDefinition(
				'd-anime-store',
				__( 'dアニメストア', 'affilicard' ),
				'manual',
				11,
				true,
				array( 'vod' ),
				__( 'dアニメストアで見る', 'affilicard' ),
				'#eb5505',
				'#ffffff',
				priceTtlHours: 24,
				linkHosts: array( 'animestore.docomo.ne.jp' )
			),
			new PlatformDefinition(
				'wowow-ondemand',
				__( 'WOWOWオンデマンド', 'affilicard' ),
				'manual',
				12,
				true,
				array( 'vod' ),
				__( 'WOWOWオンデマンドで見る', 'affilicard' ),
				'#c4001a',
				'#ffffff',
				priceTtlHours: 24,
				linkHosts: array( 'wod.wowow.co.jp' )
			),
			new PlatformDefinition(
				'netflix',
				__( 'Netflix', 'affilicard' ),
				'manual',
				13,
				true,
				array( 'vod' ),
				__( 'Netflixで見る', 'affilicard' ),
				'#e50914',
				'#ffffff',
				priceTtlHours: 24,
				linkHosts: array( 'netflix.com' ),
				affiliate: false
			),
		);
	}

	/**
	 * @param list<PlatformDefinition> $definitions
	 */
	private static function sortByDisplayOrder( array &$definitions ): void {
		usort(
			$definitions,
			static function ( PlatformDefinition $a, PlatformDefinition $b ): int {
				return $a->displayOrder <=> $b->displayOrder;
			}
		);
	}
}
