<?php
declare(strict_types=1);

namespace Affilicard\Rest;

use Affilicard\Content\AdultDetection;
use Affilicard\LinkCheck\LinkStatus;
use Affilicard\Pricing\FetchStatus;
use Affilicard\Pricing\OfferConfirmedDate;
use Affilicard\Pricing\LegacyOffer;
use Affilicard\Pricing\OfferSelector;
use Affilicard\Stock\StockStatus;
use Affilicard\Util\ScalarField;

/**
 * `/products` 系エンドポイントの input schema を返す。
 *
 * register_rest_route の args として渡すことを想定。
 */
final class ProductSchema {

	/**
	 * 移行中だけ「身元（regular_url / external_id）を 1 つも持たない offer を弾く」
	 * ルールを外すフラグ。
	 *
	 * 既定は false（＝新規保存では必ず弾く）。{@see self::withLegacyOfferPreservation()}
	 * の実行中だけ true になる。
	 *
	 * @var bool
	 */
	private static bool $preserveOffersWithoutRegularUrl = false;

	/**
	 * 「身元（regular_url / external_id）を 1 つも持たない offer を弾く」ルールを外して
	 * $callback を実行する。
	 *
	 * このルールは新規入力向けである（生死を判定できない offer を今後は作らせない）。
	 * v3 以前のインストールには手入力で affiliate_url だけを持つ listing（身元を 1 つも
	 * 持たない形）が実在し得るため、
	 * 移行に遡って適用すると復元不能な形でデータが消える。
	 *
	 * **移行の書き込みが `update_post_meta()` を通ると、WordPress は `update_metadata()`
	 * の中で `sanitize_meta()` を走らせる。** ProductMeta::register() が META_LISTINGS に
	 * `sanitize_callback => ProductSchema::sanitizeListings` を登録しているため、移行が
	 * メモリ上でどれだけ丁寧に温存しても、保存の瞬間に sanitizeOffers() が同じ offer を
	 * 落としてしまう。この窓はその一点だけを無効化するためにある。
	 *
	 * sanitize 自体は止めない（esc_url_raw / sanitize_text_field / whitelist はそのまま
	 * 通す）。フィルタを外して生値を書く方式より窓が狭く、移行が壊れた値を保存する
	 * 余地を残さないため。窓は移行の書き込み 1 回分に限定し、finally で必ず戻す。
	 *
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function withLegacyOfferPreservation( callable $callback ) {
		$previous                              = self::$preserveOffersWithoutRegularUrl;
		self::$preserveOffersWithoutRegularUrl = true;
		try {
			return $callback();
		} finally {
			self::$preserveOffersWithoutRegularUrl = $previous;
		}
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		return array(
			'title'        => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'content'      => array(
				'type'              => 'string',
				'required'          => false,
				'default'           => '',
				'sanitize_callback' => 'wp_kses_post',
			),
			'status'       => array(
				'type'    => 'string',
				'enum'    => array( 'publish', 'draft', 'pending', 'future' ),
				'default' => 'publish',
			),
			'product_type' => array(
				'type'              => 'string',
				'default'           => 'generic',
				'sanitize_callback' => 'sanitize_key',
			),
			'stock_status' => array(
				'type'    => 'string',
				'enum'    => StockStatus::all(),
				'default' => StockStatus::AVAILABLE,
			),
			'extras'       => array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( self::class, 'sanitizeExtras' ),
			),
			'release_date' => array(
				'type'              => 'string',
				'required'          => false,
				'default'           => '',
				'sanitize_callback' => array( self::class, 'sanitizeReleaseDateParam' ),
				'validate_callback' => array( self::class, 'validateReleaseDate' ),
			),
			'listings'     => array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( self::class, 'sanitizeListings' ),
			),
		);
	}

	/**
	 * PATCH（部分更新）用の args。
	 *
	 * create 用 {@see self::args()} から `required` と `default` を取り除く。
	 * これにより未送信フィールドは `WP_REST_Request::get_param()` で null となり、
	 * ProductsController::update() のマージで既存値が保持される（真の部分更新）。
	 * 例えば metabox は title を送らないため、title を必須にすると 400 になり保存できない。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function updateArgs(): array {
		$args = self::args();
		foreach ( $args as $key => $definition ) {
			unset( $definition['required'] );
			unset( $definition['default'] );
			$args[ $key ] = $definition;
		}
		return $args;
	}

	/**
	 * bulk 用に 1 商品アイテムをサニタイズする。
	 *
	 * register_rest_route の per-arg sanitize_callback を通らない bulk 入力に対し、
	 * 単品 create と同等のサニタイズを適用する。extras/listings は既存 sanitizer を再利用。
	 *
	 * @param array<string, mixed> $item
	 * @return array{title: string, content: string, status: string, product_type: string, stock_status: string, release_date: string, extras: list<array<string, string>>, listings: list<array<string, mixed>>}
	 */
	public static function sanitizeItem( array $item ): array {
		$status = isset( $item['status'] ) ? (string) $item['status'] : 'publish';
		if ( ! in_array( $status, array( 'publish', 'draft', 'pending', 'future' ), true ) ) {
			$status = 'publish';
		}

		$product_type = isset( $item['product_type'] ) && '' !== (string) $item['product_type']
			? (string) sanitize_key( (string) $item['product_type'] )
			: 'generic';

		$stock_status = isset( $item['stock_status'] ) ? (string) $item['stock_status'] : StockStatus::AVAILABLE;
		if ( ! in_array( $stock_status, StockStatus::all(), true ) ) {
			$stock_status = StockStatus::AVAILABLE;
		}

		return array(
			'title'        => isset( $item['title'] ) ? (string) sanitize_text_field( (string) $item['title'] ) : '',
			'content'      => isset( $item['content'] ) ? (string) wp_kses_post( (string) $item['content'] ) : '',
			'status'       => $status,
			'product_type' => $product_type,
			'stock_status' => $stock_status,
			'release_date' => self::sanitizeReleaseDate( $item['release_date'] ?? '' ),
			'extras'       => self::sanitizeExtras( $item['extras'] ?? array() ),
			'listings'     => self::sanitizeListings( $item['listings'] ?? array() ),
		);
	}

	/**
	 * Hybrid extras を sanitize する。
	 *
	 * - 各エントリは ['label' => string, 'value' => string, 'key' => string?] を期待
	 * - label / value が両方空のエントリは除外する
	 *
	 * @param mixed $extras
	 * @return list<array<string, string>>
	 */
	public static function sanitizeExtras( $extras ): array {
		if ( ! is_array( $extras ) ) {
			return array();
		}

		$result = array();
		foreach ( $extras as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$label = isset( $entry['label'] ) ? (string) sanitize_text_field( (string) $entry['label'] ) : '';
			$value = isset( $entry['value'] ) ? (string) sanitize_text_field( (string) $entry['value'] ) : '';

			if ( '' === $label && '' === $value ) {
				continue;
			}

			$row = array(
				'label' => $label,
				'value' => $value,
			);

			if ( isset( $entry['key'] ) && '' !== (string) $entry['key'] ) {
				$row['key'] = (string) sanitize_key( (string) $entry['key'] );
			}

			$result[] = $row;
		}

		return $result;
	}

	/**
	 * release_date が保存してよい値か。空文字（発売日を消す）か、実在する日付の `YYYY-MM-DD`。
	 *
	 * **形式違いは 400 で弾く**（{@see self::validateReleaseDate()}）。以前は
	 * {@see self::sanitizeReleaseDate()} が空文字に丸めて保存していたため、`2026/09/16` の
	 * ような値を送ると 200 が返ったまま**既存の発売日が消えていた**。
	 *
	 * @param mixed $value
	 */
	public static function isValidReleaseDate( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$str = trim( $value );
		if ( '' === $str ) {
			return true;
		}
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $str, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * REST の validate_callback。形式違いの release_date を 400（`rest_invalid_param`）にする。
	 *
	 * @param mixed $value
	 * @return true|\WP_Error
	 */
	public static function validateReleaseDate( $value ) {
		if ( self::isValidReleaseDate( $value ) ) {
			return true;
		}
		return new \WP_Error(
			'rest_invalid_param',
			self::releaseDateErrorMessage(),
			array( 'status' => 400 )
		);
	}

	/**
	 * release_date が形式違いのときのメッセージ（単品の 400 と bulk の item エラーで共有）。
	 */
	public static function releaseDateErrorMessage(): string {
		return __( 'release_date は YYYY-MM-DD 形式の実在する日付か、空文字で指定してください。', 'affilicard' );
	}

	/**
	 * REST の sanitize_callback。`null` は `null` のまま返す（＝未指定として扱う）。
	 *
	 * WordPress は `null` の引数の**検証は飛ばすが、サニタイズは呼ぶ**
	 * （`WP_REST_Request::has_valid_params()` は `null !== $param` のときだけ検証し、
	 * `sanitize_params()` は値を問わずサニタイズする）。{@see self::sanitizeReleaseDate()} を
	 * そのまま使うと `null` が空文字になり、`{"release_date": null}` の PATCH で既存の発売日が
	 * 消える。`null` を残せば {@see \Affilicard\Rest\ProductsController} の取り出しが
	 * 未指定として読み飛ばす。meta の保存は従来どおり {@see self::sanitizeReleaseDate()} を使う。
	 *
	 * @param mixed $value
	 */
	public static function sanitizeReleaseDateParam( $value ): ?string {
		return null === $value ? null : self::sanitizeReleaseDate( $value );
	}

	/**
	 * release_date を `YYYY-MM-DD` のみ許可する。不正・空は空文字。
	 *
	 * @param mixed $value
	 * @return string
	 */
	public static function sanitizeReleaseDate( $value ): string {
		$str = is_string( $value ) ? trim( $value ) : '';
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $str ) ? $str : '';
	}

	/**
	 * listings を sanitize する。
	 *
	 * - 各エントリの platform は文字列必須（空文字なら除外）
	 * - enabled / auto_update は bool キャスト
	 * - listing が持つのは設定 6 フィールド（platform / enabled / update_mode /
	 *   auto_update / button_label_override / platform_extras）のみで、
	 *   購入リンクは {@see self::sanitizeOffers()} が `offers[]` へまとめる
	 *
	 * @param mixed $listings
	 * @return list<array<string, mixed>>
	 */
	public static function sanitizeListings( $listings ): array {
		if ( ! is_array( $listings ) ) {
			return array();
		}

		$result = array();
		foreach ( $listings as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$platform = (string) sanitize_key( self::stringField( $entry, 'platform' ) );
			if ( '' === $platform ) {
				continue;
			}

			$platform_extras = array();
			if ( isset( $entry['platform_extras'] ) && is_array( $entry['platform_extras'] ) ) {
				foreach ( $entry['platform_extras'] as $k => $v ) {
					if ( ! is_string( $k ) ) {
						continue;
					}
					$platform_extras[ $k ] = is_scalar( $v ) ? (string) $v : '';
				}
			}

			$row = array(
				'platform'              => $platform,
				'enabled'               => isset( $entry['enabled'] ) ? (bool) $entry['enabled'] : true,
				'update_mode'           => isset( $entry['update_mode'] ) ? (string) sanitize_key( self::stringField( $entry, 'update_mode' ) ) : 'auto',
				'auto_update'           => isset( $entry['auto_update'] ) ? (bool) $entry['auto_update'] : true,
				'button_label_override' => (string) sanitize_text_field( self::stringField( $entry, 'button_label_override' ) ),
				'platform_extras'       => $platform_extras,
				'offers'                => self::sanitizeOffers( $entry ),
			);

			$result[] = $row;
		}

		return $result;
	}

	/**
	 * 配列から文字列フィールドを安全に取り出す（非スカラーは空文字）。
	 *
	 * **REST の入力は配列・オブジェクトを含み得る。** `(string)` キャストは配列なら
	 * 警告を出したうえで "Array" という値を作り、`__toString` を持たないオブジェクトでは
	 * 致命的エラーになる。前者は「でたらめな身元・URL が保存される」形で沈黙するため、
	 * 弾かずに通す方が危険である（身元が "Array" の offer は再同定も生死判定もできない）。
	 *
	 * 非スカラーは「値なし」と同じ空文字に倒す。スカラーの扱いは従来どおり
	 * （bool の "1"／数値の文字列化を含め `(string)` と同じ）。
	 * sanitizeListings() の platform_extras が既に取っているのと同じ流儀。
	 *
	 * @param array<string, mixed> $source
	 */
	private static function stringField( array $source, string $key ): string {
		return ScalarField::string( $source, $key );
	}

	/**
	 * listing から購入リンク（offers）を取り出して正規化する。
	 *
	 * `offers` が無い場合は、v3 以前の flat な取得結果フィールドを offers[0] へ
	 * 畳む。これにより外部の投稿パイプラインの改修を待たずにリリースできる。
	 *
	 * @param array<string, mixed> $entry
	 * @return list<array<string, mixed>>
	 */
	private static function sanitizeOffers( array $entry ): array {
		$raw = array();
		if ( isset( $entry['offers'] ) && is_array( $entry['offers'] ) ) {
			$raw = $entry['offers'];
		} elseif ( LegacyOffer::hasFlatFetchFields( $entry ) ) {
			// 畳み込みは LegacyOffer に委ねる。ここで $entry をそのまま offer として扱うと
			// 旧 `fetch_error`（文言）が `fetch_status`（コード）へ写らず、失敗していた
			// 購入リンクが以後ずっと「取得成功」として振る舞う（移行バッチが到達する前に
			// 別プラットフォームの価格更新などで保存された商品で実際に起きる）。
			$raw = array( LegacyOffer::toOffer( $entry ) );
		}

		$byKey = array();
		foreach ( $raw as $index => $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}

			$regular    = (string) esc_url_raw( self::stringField( $offer, 'regular_url' ) );
			$externalId = (string) sanitize_text_field( self::stringField( $offer, 'external_id' ) );
			if ( '' === $regular && '' === $externalId && ! self::$preserveOffersWithoutRegularUrl ) {
				// 身元（spec §3-4: external_id、無ければ regular_url）を 1 つも持たない offer は
				// 生死の判定も再同定もできず永久に残るため弾く。
				//
				// **regular_url だけを必須にしない。** それは新規入力向けのルール（§3-3）で
				// あって、保存のたびに既存データへ遡って適用してよいものではない——
				// ProductRepository::updateListing() は 1 platform の更新でも商品の全 listing を
				// 再 sanitize するため、移行が温存した購入リンクが「別プラットフォームの
				// 定期価格更新」で数時間後に消えていた。external_id があれば再同定できる。
				//
				// 移行中（withLegacyOfferPreservation）はこのルール自体を外す——身元を
				// 1 つも持たない既存データもアップグレードでは消さないため。
				//
				// **affiliate_url は身元にならない（§3-3）。** リダイレクタは転送先が 404 でも
				// 302 を返すため、アフィリエイト URL では生死を判定できない。affiliate_url
				// だけの offer を残すと、二度と検証も再同定もできないまま永久に居座る。
				// 配列位置（下の 'idx:' キー）で代用することもしない——並べ替えや途中の
				// 削除で位置が変わると別の offer を指すことになり、識別子として使えない。
				// あれは移行の温存モードでだけ使う、その場限りの束ね方である。
				continue;
			}
			if ( '' !== $externalId ) {
				$key = 'id:' . $externalId;
			} elseif ( '' !== $regular ) {
				$key = 'url:' . $regular;
			} else {
				// 温存された offer は識別子を 1 つも持たないことがある。'url:' で
				// 束ねると複数の温存 offer が 1 件に潰れて消えるため、位置で分ける。
				$key = 'idx:' . $index;
			}

			// 識別子が重複したら後勝ち（同じ SKU を 2 つ並べない）。
			//
			// **位置も後の出現に合わせる。** 値だけ差し替えて最初の位置に残すと、
			// display_order が同値のときの並び（OfferSelector は配列の出現順で
			// 同順位を解く）が入力順とずれる。例: 同じ身元の A・別の B・再び A を
			// 同順位で並べると、入力順は B → A なのに A が先に選ばれてしまう。
			unset( $byKey[ $key ] );

			$byKey[ $key ] = array(
				'display_order'              => OfferSelector::normaliseOrder( $offer['display_order'] ?? null ),
				'external_id'                => $externalId,
				'regular_url'                => $regular,
				'affiliate_url'              => (string) esc_url_raw( self::stringField( $offer, 'affiliate_url' ) ),
				'price'                      => (string) sanitize_text_field( self::stringField( $offer, 'price' ) ),
				// 価格が最低価格（ほかにも高い価格がある）か。'1' ならカードで「¥400〜」と出す。
				// Prime Video のように 1 つの商品に価格が複数返り、どれが何か分からないストアで使う。
				'price_from'                 => '1' === self::stringField( $offer, 'price_from' ) ? '1' : '',
				'list_price'                 => (string) sanitize_text_field( self::stringField( $offer, 'list_price' ) ),
				// 基準価格の種類を示すラベル（例「過去価格:」）。取り消し線の価格が何と比べた値かを示す。
				'list_price_label'           => (string) sanitize_text_field( self::stringField( $offer, 'list_price_label' ) ),
				'badge'                      => (string) sanitize_text_field( self::stringField( $offer, 'badge' ) ),
				// 提供形態のラベル（例「見放題」「レンタル」「読み放題」）。価格に依存しないので、
				// 価格の鮮度に関係なくカードに出す（割引の badge とは別物）。
				'plan_label'                 => (string) sanitize_text_field( self::stringField( $offer, 'plan_label' ) ),
				// バージョンの名前（例「通常版」「特装版」「字幕版」「吹替版」）。同じ listing の中で
				// 名前の違う購入リンクは、カードに 1 行ずつ並べる（OfferSelector::selectPerVariant()）。
				'variant_label'              => (string) sanitize_text_field( self::stringField( $offer, 'variant_label' ) ),
				// 付与ポイント（整数）。数字以外は空にする（カードは数字だけを「◯pt還元」と出す）。
				'points'                     => self::pointsField( $offer ),
				// ストアの成人向け判定（'1' / '0' / '' ＝未確認）。R18 表示の自動判定に使う。
				'adult'                      => AdultDetection::normalise( $offer['adult'] ?? '' ),
				'image_url'                  => (string) esc_url_raw( self::stringField( $offer, 'image_url' ) ),
				'search_key'                 => (string) sanitize_text_field( self::stringField( $offer, 'search_key' ) ),
				'fetch_status'               => FetchStatus::normalise( (string) sanitize_key( self::stringField( $offer, 'fetch_status' ) ) ),
				'last_fetched_at'            => (string) sanitize_text_field( self::stringField( $offer, 'last_fetched_at' ) ),
				'last_verified_at'           => (string) sanitize_text_field( self::stringField( $offer, 'last_verified_at' ) ),
				// 作品ページの生存確認の結果（#199・LinkStatus）。書くのは確認だけ。運用者・API の保存では
				// OfferStatusReset::carryLinkStatus() が保存前の値に戻すので、送られた値は使わない。
				LinkStatus::FIELD_STATUS     => LinkStatus::normaliseStatus( $offer[ LinkStatus::FIELD_STATUS ] ?? '' ),
				LinkStatus::FIELD_GONE_COUNT => LinkStatus::normaliseCount( $offer[ LinkStatus::FIELD_GONE_COUNT ] ?? '0' ),
				LinkStatus::FIELD_CHECKED_AT => (string) sanitize_text_field( self::stringField( $offer, LinkStatus::FIELD_CHECKED_AT ) ),
				// 確認日（Y-m-d）。運用者がこの購入リンクを確かめた日で、カードの注意文の {date} に使う。
				// 空なら保存の前に OfferConfirmedDate::stamp() が決める（新しい・URL を変えた購入リンクは今日）。
				OfferConfirmedDate::FIELD    => OfferConfirmedDate::normalise( $offer[ OfferConfirmedDate::FIELD ] ?? '' ),
			);
			// 「表示に戻す」（生存確認の結果を白紙にする）の依頼。保存の前に OfferStatusReset が読んで消す。
			if ( LinkStatus::isResetRequested( $offer ) ) {
				$byKey[ $key ][ LinkStatus::FIELD_RESET ] = '1';
			}
		}

		return array_values( $byKey );
	}

	/**
	 * 付与ポイントを正の整数の文字列に揃える。数値で来ても文字列で来てもよい。それ以外（0・負数・小数・
	 * 数字以外）は空文字。
	 *
	 * @param array<string, mixed> $offer
	 */
	private static function pointsField( array $offer ): string {
		$raw = $offer['points'] ?? '';
		if ( is_int( $raw ) ) {
			$raw = (string) $raw;
		}
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = trim( $raw );
		if ( 1 !== preg_match( '/^[0-9]+$/', $raw ) ) {
			return '';
		}
		$value = ltrim( $raw, '0' );
		return '' === $value ? '' : $value;
	}
}
