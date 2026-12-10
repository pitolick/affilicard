<?php
declare(strict_types=1);

namespace Affilicard\Renderer;

use Affilicard\Platform\PlatformDefinition;
use Affilicard\Pricing\LegacyOffer;
use Affilicard\Pricing\OfferConfirmedDate;
use Affilicard\Pricing\OfferSelector;
use Affilicard\Pricing\OfferUrl;
use Affilicard\Pricing\PriceFreshness;
use Affilicard\Provider\DisplayPolicy;
use Affilicard\Stock\StockStatus;
use Affilicard\Util\ScalarField;

/**
 * 商品データ + platform 定義から商品カードの HTML 文字列を生成する純粋なレンダラ。
 *
 * 副作用を持たず（DB/option を読まない）、入力はすべて引数で受け取る。
 * WordPress の escape 関数のみに依存する。fallback_on_terminal のような設定値も
 * 呼び出し元（CardHtmlBuilder）が GeneralSettings を読んで $options 経由で渡す
 * ——このクラス自身は一切 option を読まない。
 */
final class CardRenderer {

	/**
	 * R18 バッジ（自作オリジナル・白地に太い赤リング＋黒「18」＋赤の禁止斜線）。
	 * assets/r18-badge.svg と同期。既存キャラクター／マークを模倣しない汎用の禁止標識風デザイン。
	 * 白ディスク＋黒数字で任意の表紙上でも視認性を確保。
	 * 静的マークアップのみで外部依存・副作用を持たない（純粋レンダラの制約を維持）。
	 */
	private const R18_BADGE_SVG = '<svg class="affilicard-card__cover-badge" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" role="img" aria-label="18歳未満閲覧禁止"><circle cx="50" cy="50" r="43" fill="#ffffff" stroke="#e60012" stroke-width="10"/><text x="50" y="67" text-anchor="middle" font-family="Arial, sans-serif" font-size="52" font-weight="700" fill="#111111">18</text><line x1="21" y1="21" x2="79" y2="79" stroke="#e60012" stroke-width="10" stroke-linecap="round"/></svg>';

	/** 画像なしプレースホルダの汎用アイコン(中立の「画像」意匠。既存マーク非模倣・静的 SVG)。 */
	private const MEDIA_PLACEHOLDER_ICON_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="40" height="40" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="画像なし"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.6"/><path d="M4 17l5-5 4 4 3-3 4 4"/></svg>';

	/**
	 * platform code => そのストアの Provider が申告した表示の決まり（設計 2026-11-24 §5）。
	 *
	 * @var array<string, DisplayPolicy>
	 */
	private array $policies = array();

	/**
	 * この描画で使う現在時刻。価格の鮮度・書影の表示期限の判定を 1 回の描画の中で揃える
	 * （別々に time() を取ると、期限ちょうどで価格は出たのに免責文言や提供元表記が出ない、が起き得る）。
	 *
	 * @var int
	 */
	private int $nowTs = 0;

	/**
	 * 商品タイプ固有の購入リンクの項目のうち、この描画で出してよいもの
	 * （ProductTypeInterface::offerFields()。null は「タイプを知らない呼び出し」で制限しない）。
	 *
	 * @var list<string>|null
	 */
	private ?array $offerFields = null;

	/**
	 * @param array<string, mixed>     $product   ProductRepository::find() の戻り値形
	 * @param list<PlatformDefinition> $platforms enabled な platform（displayOrder 昇順想定）
	 * @param array<string, mixed>     $options   hide_platforms / image_url / colors / display_policies / offer_fields
	 */
	public function render( array $product, array $platforms, array $options = array() ): string {
		$this->nowTs       = time();
		$this->policies    = array();
		$this->offerFields = isset( $options['offer_fields'] ) && is_array( $options['offer_fields'] )
			? array_values( array_map( 'strval', $options['offer_fields'] ) )
			: null;
		if ( isset( $options['display_policies'] ) && is_array( $options['display_policies'] ) ) {
			foreach ( $options['display_policies'] as $code => $policy ) {
				if ( $policy instanceof DisplayPolicy ) {
					$this->policies[ (string) $code ] = $policy;
				}
			}
		}

		$by_code = array();
		foreach ( $platforms as $platform ) {
			if ( $platform instanceof PlatformDefinition ) {
				$by_code[ $platform->code ] = $platform;
			}
		}

		$hide                 = isset( $options['hide_platforms'] ) && is_array( $options['hide_platforms'] ) ? array_map( 'strval', $options['hide_platforms'] ) : array();
		$only                 = isset( $options['only_platforms'] ) && is_array( $options['only_platforms'] ) ? array_map( 'strval', $options['only_platforms'] ) : array();
		$fallback_image       = isset( $options['image_url'] ) ? (string) $options['image_url'] : '';
		$fallback_on_terminal = ! empty( $options['fallback_on_terminal'] );
		$visible_listings     = $this->visibleListings(
			isset( $product['listings'] ) && is_array( $product['listings'] ) ? $product['listings'] : array(),
			$by_code,
			$hide,
			$only,
			$fallback_on_terminal
		);
		// 商品画像を出さない設定のときは、画像カラムごと描画しない。
		// 画像だけ空にしてプレースホルダに落とすと「画像がありません」と出て
		// 読み込み失敗に見えるため、枠ごと畳んで本文を全幅にする。
		$hide_media   = ! empty( $options['hide_media'] );
		$image        = $hide_media
			? array(
				'url'  => '',
				'code' => '',
			)
			: $this->selectCardImage( $visible_listings, $fallback_image );
		$image_url    = $image['url'];
		$colors       = isset( $options['colors'] ) && is_array( $options['colors'] ) ? $options['colors'] : array();
		$header_keys  = isset( $options['header_keys'] ) && is_array( $options['header_keys'] ) ? array_map( 'strval', $options['header_keys'] ) : array( 'author', 'publisher' );
		$hidden_keys  = isset( $options['hidden_keys'] ) && is_array( $options['hidden_keys'] ) ? array_map( 'strval', $options['hidden_keys'] ) : array();
		$media_label  = isset( $options['media_label'] ) ? (string) $options['media_label'] : (string) __( '商品画像', 'affilicard' );
		$media_aspect = isset( $options['media_aspect_ratio'] ) ? trim( (string) $options['media_aspect_ratio'] ) : '';
		if ( '' === $media_aspect ) {
			$media_aspect = '1 / 1';
		}
		$cta_overrides = isset( $options['cta_label_overrides'] ) && is_array( $options['cta_label_overrides'] )
			? $options['cta_label_overrides']
			: array();

		$mask_blur  = ! empty( $options['mask_blur'] );
		$mask_r18   = ! empty( $options['mask_r18'] );
		$mask_label = isset( $options['mask_label'] ) ? trim( (string) $options['mask_label'] ) : '';
		// R18 はぼかしを強制する。
		$mask_blur = $mask_blur || $mask_r18;

		$stock        = StockStatus::normalize( isset( $product['stock_status'] ) ? (string) $product['stock_status'] : null );
		$is_available = StockStatus::AVAILABLE === $stock;

		$is_preorder        = $is_available && ! empty( $options['is_preorder'] );
		$release_date_label = isset( $options['release_date_label'] ) ? (string) $options['release_date_label'] : '';

		$extras = isset( $product['extras'] ) && is_array( $product['extras'] ) ? $product['extras'] : array();

		// 計測用の商品識別子。カードのルート要素と各 CTA の両方に同じ値を出す。
		$tracking = array(
			'product-id'    => isset( $product['id'] ) && (int) $product['id'] > 0 ? (string) (int) $product['id'] : '',
			'product-slug'  => isset( $product['slug'] ) ? trim( (string) $product['slug'] ) : '',
			'product-title' => isset( $product['title'] ) ? trim( (string) $product['title'] ) : '',
		);

		$style      = $this->rootStyle( $colors );
		$root_class = 'affilicard-card' . ( $hide_media ? ' affilicard-card--no-media' : '' );
		$html       = '<div class="' . esc_attr( $root_class ) . '"' . $this->trackingAttributes( $tracking ) . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . '>';

		$html .= '<div class="affilicard-card__inner">';

		// 書影カラム（画像が無ければプレースホルダ）。inline aspect-ratio は枠（padding 込みの
		// border-box）ではなく実画像/マスクカバー/プレースホルダ側に付与し、type 別の比率が
		// そのまま実際の content box に適用されるようにする（padding が比率を歪ませない）。
		// 実画像は object-fit: contain（全 type 共通）で枠内に収める。mask/R18/label は不変。
		$aspect_attr = ' style="aspect-ratio: ' . esc_attr( $media_aspect ) . '"';

		if ( ! $hide_media ) {
			$html .= '<div class="affilicard-card__media">';
			if ( '' !== $image_url ) {
				$src = esc_url( $image_url );
				$alt = esc_attr( (string) ( $product['title'] ?? '' ) );
				if ( $mask_blur ) {
					// マスク時: aspect-ratio はカバーラッパ側が持つ。内側のぼかし画像は cover を
					// そのまま埋めるだけでよい（アスペクトを持たせない）。
					$img     = '<img class="affilicard-card__media-image" src="' . $src . '" alt="' . $alt . '" loading="lazy" />';
					$overlay = '';
					if ( $mask_r18 ) {
						$overlay .= self::R18_BADGE_SVG;
					}
					if ( '' !== $mask_label ) {
						$overlay .= '<span class="affilicard-card__cover-label">' . esc_html( $mask_label ) . '</span>';
					}
					$overlay_html = '' !== $overlay
						? '<div class="affilicard-card__cover-overlay">' . $overlay . '</div>'
						: '';
					$html        .= '<div class="affilicard-card__cover affilicard-card__cover--masked"' . $aspect_attr . '>'
						. '<div class="affilicard-card__cover-blur">' . $img . '</div>'
						. $overlay_html
						. '</div>';
				} else {
					$html .= '<img class="affilicard-card__media-image" src="' . $src . '" alt="' . $alt . '" loading="lazy"' . $aspect_attr . ' />';
				}
			} else {
				// 可視ラベルは中立の「画像がありません」に固定する（type 名を出すと読み込み失敗に見えるため）。
				// type別ラベル（書影／商品画像／キービジュアル等）は role="img" + aria-label の
				// スクリーンリーダー向け情報として保持する。
				$placeholder_label = sprintf(
					/* translators: %s: media type label (e.g. 書影). */
					(string) __( '%sがありません', 'affilicard' ),
					$media_label
				);
				$html .= '<div class="affilicard-card__media-placeholder"' . $aspect_attr . ' role="img" aria-label="' . esc_attr( $placeholder_label ) . '">'
					. '<span class="affilicard-card__media-placeholder-icon" aria-hidden="true">' . self::MEDIA_PLACEHOLDER_ICON_SVG . '</span>'
					. '<span class="affilicard-card__media-placeholder-label" aria-hidden="true">' . esc_html__( '画像がありません', 'affilicard' ) . '</span>'
					. '</div>';
			}
			$html .= '</div>';
		}

		// 本文カラム。
		$html .= '<div class="affilicard-card__body">';
		$html .= $this->renderMetaHeader( $extras, $header_keys );
		$html .= '<h3 class="affilicard-card__title">' . esc_html( (string) ( $product['title'] ?? '' ) ) . '</h3>';

		if ( ! $is_available ) {
			$html .= '<span class="affilicard-card__badge affilicard-card__badge--' . esc_attr( $stock ) . '">' . esc_html( StockStatus::label( $stock ) ) . '</span>';
		}

		if ( $is_preorder ) {
			$html .= '<div class="affilicard-card__preorder">';
			$html .= '<span class="affilicard-card__badge affilicard-card__badge--preorder">' . esc_html__( '予約受付中', 'affilicard' ) . '</span>';
			if ( '' !== $release_date_label ) {
				$html .= '<span class="affilicard-card__release-date">' . esc_html( $release_date_label ) . '</span>';
			}
			$html .= '</div>';
		}

		$content = (string) ( $product['content'] ?? '' );
		if ( '' !== $content ) {
			$html .= '<div class="affilicard-card__desc">' . wp_kses_post( $content ) . '</div>';
		}

		$html .= $this->renderExtras( $extras, $header_keys, $hidden_keys );

		if ( $is_available ) {
			$html .= $this->renderListings(
				$visible_listings,
				$cta_overrides,
				$is_preorder,
				$tracking
			);
		}

		$html .= '</div>'; // __body
		$html .= '</div>'; // __inner

		// 注釈（価格の確認時刻・提供元の表記）は 1 つの枠に箇条書きでまとめる。
		// 「※」は CSS の ::before で描き、折り返した行が「※」の下に回り込まないようにする。
		$notes = '';
		if ( $is_available ) {
			$notes .= $this->renderTimestamp( $visible_listings );
		}
		$notes .= $this->renderAttribution( $visible_listings, $is_available, $image['code'] );
		if ( $is_available ) {
			$notes .= $this->renderPlatformNotes( $visible_listings, isset( $product['modified'] ) ? (string) $product['modified'] : '' );
		}
		if ( '' !== $notes ) {
			$html .= '<div class="affilicard-card__notes"><ul class="affilicard-card__notes-list">' . $notes . '</ul></div>';
		}

		$html .= '</div>'; // __card
		return $html;
	}

	/**
	 * @param array<string, mixed> $colors
	 */
	private function rootStyle( array $colors ): string {
		$map   = array(
			'card_bg'     => '--affilicard-card-bg',
			'card_border' => '--affilicard-card-border',
			'cta_bg'      => '--affilicard-cta-bg',
			'cta_text'    => '--affilicard-cta-text',
		);
		$parts = array();
		foreach ( $map as $key => $var ) {
			$raw = isset( $colors[ $key ] ) ? trim( (string) $colors[ $key ] ) : '';
			if ( '' === $raw ) {
				continue;
			}
			$value = (string) sanitize_hex_color( $raw );
			if ( '' === $value ) {
				continue;
			}
			$parts[] = $var . ':' . $value;
		}
		return array() === $parts ? '' : implode( ';', $parts ) . ';';
	}

	/**
	 * @param list<array<string, mixed>> $extras
	 * @param list<string>               $header_keys
	 * @param list<string>               $hidden_keys
	 */
	private function renderExtras( array $extras, array $header_keys, array $hidden_keys ): string {
		$excluded = array_merge( $header_keys, $hidden_keys );
		$rows     = '';
		foreach ( $extras as $extra ) {
			if ( ! is_array( $extra ) ) {
				continue;
			}
			$key = isset( $extra['key'] ) ? (string) $extra['key'] : '';
			if ( '' !== $key && in_array( $key, $excluded, true ) ) {
				continue;
			}
			$label = isset( $extra['label'] ) ? trim( (string) $extra['label'] ) : '';
			$value = isset( $extra['value'] ) ? trim( (string) $extra['value'] ) : '';
			if ( '' === $label || '' === $value ) {
				continue;
			}
			$rows .= '<div class="affilicard-card__extra"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		return '' === $rows ? '' : '<dl class="affilicard-card__extras">' . $rows . '</dl>';
	}

	/**
	 * header_keys に昇格した extras を書誌ヘッダ行にまとめる。
	 * author キーのみ「著」を付す（書誌表記）。
	 *
	 * @param list<array<string, mixed>> $extras
	 * @param list<string>               $header_keys
	 */
	private function renderMetaHeader( array $extras, array $header_keys ): string {
		$parts = array();
		foreach ( $header_keys as $key ) {
			$value = $this->extraValueByKey( $extras, $key );
			if ( '' === $value ) {
				continue;
			}
			// 著者キーのみ「著」を付す（書誌表記）。
			$parts[] = 'author' === $key ? esc_html( $value ) . esc_html__( ' 著', 'affilicard' ) : esc_html( $value );
		}
		if ( array() === $parts ) {
			return '';
		}
		return '<div class="affilicard-card__meta">' . implode( ' ／ ', $parts ) . '</div>';
	}

	/**
	 * @param list<array<string, mixed>> $extras
	 */
	private function extraValueByKey( array $extras, string $key ): string {
		// 同じ key が複数あれば最初のマッチを返す。
		foreach ( $extras as $extra ) {
			if ( ! is_array( $extra ) ) {
				continue;
			}
			$k = isset( $extra['key'] ) ? (string) $extra['key'] : '';
			if ( $k === $key ) {
				return isset( $extra['value'] ) ? trim( (string) $extra['value'] ) : '';
			}
		}
		return '';
	}

	/**
	 * 表示中（API確認済み・鮮度内＝PriceFreshness::isPriceDisplayable）listing のうち
	 * 最新 last_verified_at（ISO8601）から「YYYY年M月D日 HH:MM時点の価格です。…」の注釈（li）を生成する
	 * （先頭の「※」は CSS で描く）。
	 * 日付のみだと「時点」が最大24時間の幅を持ち、規約（価格は取得後24h以内）に照らして
	 * 期限超過に見え得るため、時刻（サイトのタイムゾーン）まで明示して鮮度を一意にする。
	 * 表示中の価格 listing が1件も無ければ空文字（免責文言は出さない＝手動/未確認/期限切れのみの
	 * カードでは価格の裏付けが無いため注記自体を出さない）。
	 *
	 * 判定対象は各 listing について OfferSelector::select() が選んだ購入リンク（offer）である。
	 *
	 * @param list<array{listing: array<string, mixed>, offer: array<string, mixed>, platform: PlatformDefinition}> $entries visibleListings() の戻り
	 */
	private function renderTimestamp( array $entries ): string {
		$now_ts = $this->nowTs;
		$latest = 0;
		foreach ( $entries as $entry ) {
			$offer    = $entry['offer'];
			$platform = $entry['platform'];
			if ( ! PriceFreshness::isPriceDisplayable( $offer, $platform, $now_ts ) ) {
				// CTA 行の価格スパンと同じ集合（表示中のみ）に揃える。
				continue;
			}
			$at = isset( $offer['last_verified_at'] ) ? trim( (string) $offer['last_verified_at'] ) : '';
			$ts = '' !== $at ? strtotime( $at ) : false;
			if ( false !== $ts && $ts > $latest ) {
				$latest = $ts;
			}
		}
		if ( 0 === $latest ) {
			return '';
		}
		// 日付＋時刻（サイトのタイムゾーン）まで表示する。日付のみだと最大24時間の幅が生まれ、
		// 規約（Amazon Creators API/楽天/DMM とも価格は取得後24h以内の表示）に照らして期限超過に
		// 見え得るため、時刻を添えて「いつ確認したか」を一意にする。
		$date = (string) wp_date( 'Y年n月j日 H:i', $latest );
		$note = sprintf(
			/* translators: %s: formatted date and time */
			(string) __( '%s時点の価格です。最新価格は各販売サイトでご確認ください。', 'affilicard' ),
			$date
		);

		// 価格を出しているストアのうち、免責文言を求めるもの（Amazon のライセンス (o) 等）。
		// 文言は「詳しくはこちら」から開く形で出す（ライセンスがリンク・ポップアップでの表示を認めている）。
		$disclaimers = array();
		foreach ( $entries as $entry ) {
			if ( ! PriceFreshness::isPriceDisplayable( $entry['offer'], $entry['platform'], $now_ts ) ) {
				continue;
			}
			$policy = $this->policies[ $entry['platform']->code ] ?? null;
			if ( null !== $policy && '' !== $policy->priceDisclaimer ) {
				$disclaimers[ $policy->priceDisclaimer ] = true;
			}
		}
		// 付与ポイントを出しているストアの添え書き。免責文言（規定の原文）の後ろに別の段落で置く。
		foreach ( $entries as $entry ) {
			if ( ! PriceFreshness::isPriceDisplayable( $entry['offer'], $entry['platform'], $now_ts ) ) {
				continue;
			}
			$policy = $this->policies[ $entry['platform']->code ] ?? null;
			if (
				null !== $policy && '' !== $policy->pointsNote
				&& '' !== trim( ScalarField::string( $entry['offer'], 'price' ) )
				&& '' !== self::displayablePoints( $entry['offer'] )
			) {
				$disclaimers[ $policy->pointsNote ] = true;
			}
		}
		$details = '';
		if ( array() !== $disclaimers ) {
			$details = '<details class="affilicard-card__price-disclaimer">'
				. '<summary>' . esc_html__( '詳しくはこちら', 'affilicard' ) . '</summary>';
			foreach ( array_keys( $disclaimers ) as $text ) {
				$details .= '<p>' . esc_html( (string) $text ) . '</p>';
			}
			$details .= '</details>';
		}

		return '<li class="affilicard-card__note affilicard-card__timestamp">' . esc_html( $note ) . $details . '</li>';
	}

	/**
	 * そのストアの情報（価格・書影）を表示しているときに、Provider が求める提供元の表記を出す
	 * （Amazon のライセンス (q)。カードごとに出す）。
	 *
	 * @param list<array{listing: array<string, mixed>, offer: array<string, mixed>, platform: PlatformDefinition}> $entries    visibleListings() の戻り
	 * @param string                                                                                                $imageCode 書影の出所の platform code（無ければ空）
	 */
	private function renderAttribution( array $entries, bool $pricesShown, string $imageCode ): string {
		$codes = array();
		if ( '' !== $imageCode ) {
			$codes[ $imageCode ] = true;
		}
		if ( $pricesShown ) {
			$now_ts = $this->nowTs;
			foreach ( $entries as $entry ) {
				if ( PriceFreshness::isPriceDisplayable( $entry['offer'], $entry['platform'], $now_ts ) ) {
					$codes[ $entry['platform']->code ] = true;
				}
			}
		}
		// API が返した提供形態（Prime Video の「見放題」など）も、そのストアのテキストのコンテンツ。
		// 価格を出さない行でも提供元の表記が要る。
		foreach ( $entries as $entry ) {
			if ( '' !== trim( ScalarField::string( $entry['offer'], 'last_verified_at' ) )
				&& '' !== $this->displayablePlanLabel( $entry['offer'], $entry['platform'], $this->nowTs ) ) {
				$codes[ $entry['platform']->code ] = true;
			}
		}

		$texts = array();
		foreach ( array_keys( $codes ) as $code ) {
			$policy = $this->policies[ (string) $code ] ?? null;
			if ( null !== $policy && '' !== $policy->contentAttribution ) {
				$texts[ $policy->contentAttribution ] = true;
			}
		}
		$html = '';
		foreach ( array_keys( $texts ) as $text ) {
			$html .= '<li class="affilicard-card__note affilicard-card__attribution">' . esc_html( (string) $text ) . '</li>';
		}
		return $html;
	}

	/**
	 * プラットフォームの注意文（{@see PlatformDefinition::$cardNote}）を、そのプラットフォームの購入リンクを
	 * カードに出しているときだけ添える（例: U-NEXT の「本ページの情報は○○年○月時点のものです。…」）。
	 *
	 * `{date}` は、そのプラットフォームでカードに出している購入リンクの確認日（`confirmed_on`）のうち
	 * **いちばん古いもの**の年月にする（新しい方に合わせると、確かめていない購入リンクまで新しい時点に見える）。
	 * 確認日の無い購入リンク（この項目より前に作ったもの）は、商品の更新日を確認日の代わりにする。
	 * どちらも無い購入リンクがあれば `{date}` を含む注意文は出さない（時点の無い「○○時点」を出さない）。
	 * 同じ文面は 1 回だけ出す。
	 *
	 * @param list<array{listing: array<string, mixed>, offer: array<string, mixed>, platform: PlatformDefinition}> $entries  visibleListings() の戻り
	 * @param string                                                                                                $modified 商品の更新日時（post_modified・`Y-m-d H:i:s`）
	 */
	private function renderPlatformNotes( array $entries, string $modified ): string {
		$fallback = OfferConfirmedDate::normalise( substr( trim( $modified ), 0, 10 ) );
		$dates    = array();
		$order    = array();
		foreach ( $entries as $entry ) {
			$platform = $entry['platform'];
			if ( '' === $platform->cardNote ) {
				continue;
			}
			$code = $platform->code;
			if ( ! isset( $order[ $code ] ) ) {
				$order[ $code ] = $platform;
				$dates[ $code ] = array();
			}
			// 確認日の無い購入リンクは商品の更新日で代える（確認日のある購入リンクと並んでも、古い方を拾うため）。
			$date             = OfferConfirmedDate::normalise( $entry['offer'][ OfferConfirmedDate::FIELD ] ?? '' );
			$dates[ $code ][] = '' !== $date ? $date : $fallback;
		}

		$texts = array();
		foreach ( $order as $code => $platform ) {
			$known = array_values( array_filter( $dates[ $code ], static fn( string $d ): bool => '' !== $d ) );
			sort( $known );
			$note = $platform->cardNote;
			if ( str_contains( $note, PlatformDefinition::PLACEHOLDER_DATE ) ) {
				if ( array() === $known || count( $known ) !== count( $dates[ $code ] ) ) {
					// 時点の分からない購入リンクがある（確認日も商品の更新日も無い）。時点の無い「○○時点」は出さない。
					continue;
				}
				$note = str_replace( PlatformDefinition::PLACEHOLDER_DATE, self::yearMonth( $known[0] ), $note );
			}
			$texts[ $note ] = true;
		}

		$html = '';
		foreach ( array_keys( $texts ) as $text ) {
			$html .= '<li class="affilicard-card__note affilicard-card__platform-note">' . esc_html( (string) $text ) . '</li>';
		}
		return $html;
	}

	/**
	 * 確認日（`Y-m-d`）を注意文の `{date}` の形（既定「2026年12月」）にする。書式は翻訳で変えられる。
	 */
	private static function yearMonth( string $date ): string {
		[ $year, $month ] = array_map( 'intval', explode( '-', $date ) );
		return sprintf(
			/* translators: 1: year, 2: month. The {date} of a platform's card note. */
			(string) __( '%1$d年%2$d月', 'affilicard' ),
			$year,
			$month
		);
	}

	/**
	 * カードが CTA に出す購入リンクを、カードと同じ並び・同じ判定で返す（テキストリンク用。#228）。
	 *
	 * テキストリンクが「カードの並び順で、表示できる最初のストア」を選ぶときに、カードと先頭が
	 * ずれないよう、選択は {@see self::visibleListings()} の 1 箇所に寄せる。
	 *
	 * @param array<string, mixed>     $product   ProductRepository::find() の戻り値形
	 * @param list<PlatformDefinition> $platforms enabled な platform
	 * @return list<array{listing: array<string, mixed>, offer: array<string, mixed>, platform: PlatformDefinition, variant: string, group: int}>
	 */
	public function displayableEntries( array $product, array $platforms, bool $fallback_on_terminal ): array {
		$by_code = array();
		foreach ( $platforms as $platform ) {
			if ( $platform instanceof PlatformDefinition ) {
				$by_code[ $platform->code ] = $platform;
			}
		}
		return $this->visibleListings(
			isset( $product['listings'] ) && is_array( $product['listings'] ) ? $product['listings'] : array(),
			$by_code,
			array(),
			array(),
			$fallback_on_terminal
		);
	}

	/**
	 * 表示対象（platform 既知・hide 非該当・only 許可・platform/listing 有効）の listing について、
	 * platform の displayOrder 昇順（同値は元の出現順）で並べたうえで、各 listing に対して
	 * OfferSelector::selectPerVariant() が選んだ購入リンク（offer）を組にして返す。
	 *
	 * **1 つの listing から複数の組が出ることがある。** 通常版・特装版のようにバージョン
	 * （variant_label）の違う購入リンクは、バージョンごとに 1 組ずつ返す（同じ listing の組は
	 * 隣り合って並ぶ）。バージョンを持たない listing は従来どおり 0 組か 1 組。
	 *
	 * **購入リンクの選択はここ 1 箇所でしか行わない。** CTA ボタン（renderListings）・書影
	 * （selectCardImage）・日時フッター（renderTimestamp）は全員この戻り値の offer だけを見る
	 * ため、ボタンと書影が別の offer を指すといったズレが構造的に起こらない。
	 *
	 * offer が選べない（0 件）listing、または選ばれた offer に CTA へ出せる URL が無い listing は
	 * 戻り値から除く＝非表示扱いにする。
	 *
	 * @param list<array<string, mixed>>        $listings
	 * @param array<string, PlatformDefinition> $by_code
	 * @param list<string>                      $hide
	 * @param list<string>                      $only                 許可リスト（空 = 全表示）
	 * @param bool                              $fallback_on_terminal GeneralSettings::fallbackOnTerminal()（呼び出し元が解決して渡す。
	 *                                                                CardRenderer 自身は option を読まない）
	 * @return list<array{listing: array<string, mixed>, offer: array<string, mixed>, platform: PlatformDefinition, variant: string, group: int}>
	 */
	private function visibleListings( array $listings, array $by_code, array $hide, array $only, bool $fallback_on_terminal ): array {
		$filtered = array();
		foreach ( $listings as $listing ) {
			if ( ! is_array( $listing ) ) {
				continue;
			}
			$code = isset( $listing['platform'] ) ? (string) $listing['platform'] : '';
			if ( '' === $code || ! isset( $by_code[ $code ] ) || in_array( $code, $hide, true ) ) {
				continue;
			}
			if ( ! empty( $only ) && ! in_array( $code, $only, true ) ) {
				continue;
			}
			if ( ! $by_code[ $code ]->enabled ) {
				continue;
			}
			if ( isset( $listing['enabled'] ) && false === (bool) $listing['enabled'] ) {
				continue;
			}
			$filtered[] = $listing;
		}

		$sorted = $this->sortByDisplayOrder( $filtered, $by_code );

		$out = array();
		foreach ( $sorted as $group => $listing ) {
			$offers   = LegacyOffer::offersWithFallback( $listing );
			$platform = $by_code[ (string) $listing['platform'] ];
			// 選べる購入リンクが無い listing は CTA 行を出さない＝非表示扱い。
			foreach ( OfferSelector::selectPerVariant( $offers, $fallback_on_terminal ) as $offer ) {
				// URL が無い offer は CTA 行を出さない＝非表示扱い。
				// renderListings の行と renderTimestamp の日付計算を同一集合に揃える。
				if ( '' === OfferUrl::ctaHref( $offer, $platform ) ) {
					continue;
				}
				$out[] = array(
					'listing'  => $listing,
					'offer'    => $offer,
					'platform' => $platform,
					'variant'  => OfferSelector::variantLabel( $offer ),
					// どの listing から出た組か（同じ listing のバージョン違いを 1 まとまりに描くため）。
					'group'    => (int) $group,
				);
			}
		}
		return $out;
	}

	/**
	 * listing を platform の displayOrder 昇順に並べ替える。同値は元の出現順を保つ。
	 *
	 * CTA 行の並びを listing の登録順から切り離すのが目的。listing を後から追記する運用
	 * （生成後に別ストアの listing を merge する等）では登録順がカードごとにばらつき、
	 * 同一記事内でボタン位置が食い違うため、表示順はプラットフォーム設定を単一の出所とする。
	 *
	 * PHP 8.0 以降の usort は安定ソートだが、意図を明示するため元 index を第 2 キーにする。
	 *
	 * @param list<array<string, mixed>>        $listings visibleListings() でフィルタ済みの listing
	 * @param array<string, PlatformDefinition> $by_code  code => PlatformDefinition（全 code 存在が保証済み）
	 * @return list<array<string, mixed>>
	 */
	private function sortByDisplayOrder( array $listings, array $by_code ): array {
		$indexed = array();
		foreach ( $listings as $index => $listing ) {
			$indexed[] = array(
				'index'   => $index,
				'order'   => $by_code[ (string) $listing['platform'] ]->displayOrder,
				'listing' => $listing,
			);
		}

		usort(
			$indexed,
			static function ( array $a, array $b ): int {
				if ( $a['order'] === $b['order'] ) {
					return $a['index'] <=> $b['index'];
				}
				return $a['order'] <=> $b['order'];
			}
		);

		$sorted = array();
		foreach ( $indexed as $entry ) {
			$sorted[] = $entry['listing'];
		}
		return $sorted;
	}

	/**
	 * カードに出す提供形態（見放題・レンタルなど）。出さないなら空文字。
	 *
	 * - 商品タイプが提供形態を使わない（動画配信以外）なら出さない
	 * - **API が確かめた値（last_verified_at を持つ購入リンク）は、価格と同じ鮮度のあいだだけ出す。**
	 *   自動取得（Amazon の動画）は毎回この値を上書きする。取得が止まったまま古い「見放題」を
	 *   出し続けると、見放題から外れた作品を見放題と案内してしまう（ライセンスの (n)・(g) も
	 *   24 時間を超えたコンテンツの表示を認めていない）
	 * - 手入力（last_verified_at が無い）は従来どおり、いつでも出す
	 *
	 * @param array<string, mixed> $offer
	 */
	private function displayablePlanLabel( array $offer, PlatformDefinition $platform, int $nowTs ): string {
		if ( ! $this->allowsOfferField( 'plan_label' ) ) {
			return '';
		}
		$label = trim( ScalarField::string( $offer, 'plan_label' ) );
		if ( '' === $label ) {
			return '';
		}
		if ( '' !== trim( ScalarField::string( $offer, 'last_verified_at' ) )
			&& ! PriceFreshness::isVerifiedFresh( $offer, $platform, $nowTs ) ) {
			return '';
		}
		return $label;
	}

	/**
	 * 商品タイプ固有の購入リンクの項目（$field）を出してよいか。
	 *
	 * CardHtmlBuilder は商品タイプの offerFields() を必ず渡す。渡されないのは、タイプを
	 * 知らずにこのクラスを直接使う呼び出しだけで、その場合は制限しない（従来どおり）。
	 */
	private function allowsOfferField( string $field ): bool {
		return null === $this->offerFields || in_array( $field, $this->offerFields, true );
	}

	/**
	 * 表示中 listing を表示順（displayOrder 昇順）の先頭から走査し、image_url が非空の
	 * 最初の 1 件を書影に採る。どれにも無ければ $fallback（WP アイキャッチ）。
	 *
	 * 書影の選択順は CTA ボタンの並びと同じ「表示順」に従う。かつて存在した imagePriority
	 * （書影だけを別の優先度で選ぶ設定）は撤去した。設定はあるのに描画へ効かない値を
	 * 増やさないため、順序の概念を displayOrder 1 本に統合する。
	 *
	 * 判定対象は各 listing について OfferSelector::select() が選んだ購入リンク（offer）である。
	 * CTA ボタンと書影が別の offer を指すことがない（visibleListings() が両方の唯一の出所）。
	 *
	 * @param list<array{listing: array<string, mixed>, offer: array<string, mixed>, platform: PlatformDefinition}> $visibleListings visibleListings() の戻り（displayOrder 昇順）
	 * @return array{url: string, code: string} 書影の URL と、その出所の platform code（アイキャッチなら空）
	 */
	private function selectCardImage( array $visibleListings, string $fallback ): array {
		$now_ts = $this->nowTs;
		foreach ( $visibleListings as $entry ) {
			$offer = isset( $entry['offer'] ) && is_array( $entry['offer'] ) ? $entry['offer'] : array();
			$img   = trim( ScalarField::string( $offer, 'image_url' ) );
			// esc_url_raw は javascript: 等の危険スキームを空文字にする。空になった offer は飛ばす。
			$img = esc_url_raw( $img );
			if ( '' === $img ) {
				continue;
			}
			$code = $entry['platform']->code;
			if ( ! $this->isImageWithinTtl( $offer, $code, $now_ts ) ) {
				// 表示期限を過ぎた書影（Amazon のライセンス (n) は画像へのリンクを最長 24 時間に限る）は
				// 候補から外し、表示順で次のストアの書影へ譲る。
				continue;
			}
			return array(
				'url'  => $img,
				'code' => $code,
			);
		}
		return array(
			'url'  => $fallback,
			'code' => '',
		);
	}

	/**
	 * その platform の Provider が書影の表示期限を申告していれば、last_verified_at から期限内か。
	 * 申告が無ければ常に true。確認時刻が無い・読めない書影は、期限内と言えないので false。
	 *
	 * @param array<string, mixed> $offer
	 */
	private function isImageWithinTtl( array $offer, string $code, int $nowTs ): bool {
		$policy = $this->policies[ $code ] ?? null;
		if ( null === $policy || null === $policy->imageTtlHours ) {
			return true;
		}
		$at = trim( ScalarField::string( $offer, 'last_verified_at' ) );
		$ts = '' !== $at ? strtotime( $at ) : false;
		if ( false === $ts ) {
			return false;
		}
		return ( $nowTs - $ts ) <= $policy->imageTtlHours * HOUR_IN_SECONDS;
	}

	/**
	 * @param list<array{listing: array<string, mixed>, offer: array<string, mixed>, platform: PlatformDefinition, variant: string, group: int}> $visible_listings visibleListings() の戻り（render() から渡される。ここで選択をやり直さない）
	 * @param array<string, string>                                                                                                              $cta_overrides    ブロック属性由来の CTA ラベル上書き（code→label）
	 */
	private function renderListings( array $visible_listings, array $cta_overrides = array(), bool $is_preorder = false, array $tracking = array() ): string {
		$rows    = '';
		$now_ts  = $this->nowTs;
		$entries = array_values( $visible_listings );
		$count   = count( $entries );
		foreach ( $entries as $index => $entry ) {
			$listing  = $entry['listing'];
			$offer    = $entry['offer'];
			$platform = $entry['platform'];
			$code     = $platform->code;
			$variant  = $entry['variant'] ?? '';

			// 同じ listing のバージョン違いは隣り合って並ぶ（visibleListings()）。2 行目以降は
			// ストア名を目で見える形では繰り返さず（スクリーンリーダーには読ませる）、
			// 次の行が同じ listing のバージョン違いなら区切り線を弱めて 1 まとまりに見せる。
			$group          = $entry['group'] ?? $index;
			$continues_prev = $index > 0 && ( $entries[ $index - 1 ]['group'] ?? null ) === $group;
			$continues_next = $index + 1 < $count && ( $entries[ $index + 1 ]['group'] ?? null ) === $group;

			$url       = OfferUrl::ctaHref( $offer, $platform );
			$link_kind = OfferUrl::linkKind( $offer, $platform );

			$block_override = isset( $cta_overrides[ $code ] ) ? trim( (string) $cta_overrides[ $code ] ) : '';
			$override       = isset( $listing['button_label_override'] ) ? trim( (string) $listing['button_label_override'] ) : '';
			if ( '' !== $block_override ) {
				$label = $block_override;
			} elseif ( '' !== $override ) {
				$label = $override;
			} elseif ( $is_preorder ) {
				$label = (string) __( '予約する', 'affilicard' );
			} else {
				$label = $platform->buttonLabel;
			}

			// CTA はプラットフォーム別ブランド色を維持（block 注入の --affilicard-cta-* で上書き可能）。
			$brand = (string) sanitize_hex_color( $platform->brandColor );
			if ( '' === $brand ) {
				$brand = '#444444';
			}
			$text = (string) sanitize_hex_color( $platform->buttonTextColor );
			if ( '' === $text ) {
				$text = '#ffffff';
			}
			$btn_style = 'background:var(--affilicard-cta-bg,' . $brand . ');color:var(--affilicard-cta-text,' . $text . ');';

			// 価格エリア（通常価格(取り消し線) + ¥価格 + （税込） + 割引バッジ）。
			// API 確認済み・鮮度内（PriceFreshness::isPriceDisplayable）のときだけ表示する。
			// 手動入力／未確認／TTL 期限切れの listing は CTA ボタンのみを残す。
			// 提供形態のラベル（見放題・レンタルなど）。価格の主張ではないため、価格の鮮度に
			// 関係なく出す（手入力で価格を持たない VOD でも出る）。割引の badge とは別物。
			$pricing = '';
			// バージョンの名前（通常版・特装版、字幕版・吹替版など）。提供形態のラベルより前に置き、行の見出しにする。
			if ( '' !== $variant ) {
				$pricing .= '<span class="affilicard-card__variant">' . esc_html( $variant ) . '</span>';
			}
			// 提供形態（見放題・レンタルなど）は、それを持つ商品タイプ（動画配信）のときだけ出す。
			$plan_label = $this->displayablePlanLabel( $offer, $platform, $now_ts );
			if ( '' !== $plan_label ) {
				$pricing .= '<span class="affilicard-card__plan">' . esc_html( $plan_label ) . '</span>';
			}
			if ( PriceFreshness::isPriceDisplayable( $offer, $platform, $now_ts ) ) {
				$price    = trim( ScalarField::string( $offer, 'price' ) );
				$list_raw = trim( ScalarField::string( $offer, 'list_price' ) );

				// 参考価格(取り消し線): list_price と price が共に正の数値で list_price > price、かつ
				// 何と比べた価格か（list_price_label。例「過去価格:」「定価」）があるときのみ。
				// 根拠の分からない比較対照価格は、景品表示法の価格表示ガイドラインが不当表示の
				// おそれを挙げる「あいまいな表示」になるため、ラベルの無い参考価格は出さない。
				$list_label = trim( ScalarField::string( $offer, 'list_price_label' ) );
				$list_num   = self::priceToNumber( $list_raw );
				$price_num  = self::priceToNumber( $price );
				if ( '' !== $list_label && null !== $list_num && null !== $price_num && $list_num > $price_num ) {
					$list_no_yen = (string) preg_replace( '/^[\x{00A5}\x{FFE5}\s]+/u', '', $list_raw );
					// ラベルと参考価格は 1 行目、販売価格・（税込）・割引率は 2 行目に置く
					// （1 行に詰めると、どの価格に何が掛かっているのか読み取りにくい）。
					$pricing .= '<span class="affilicard-card__list-price-line">'
						. '<span class="affilicard-card__list-price-label">' . esc_html( $list_label ) . '</span>'
						. '<span class="affilicard-card__list-price">¥' . esc_html( $list_no_yen ) . '</span>';
					$pricing .= '</span>';
				}

				if ( '' !== $price ) {
					// 先頭の半角¥(U+00A5)/全角￥(U+FFE5)/空白のみを安全に除去（ltrim のバイト単位破壊を回避）。
					$price_no_yen = (string) preg_replace( '/^[\x{00A5}\x{FFE5}\s]+/u', '', $price );
					// 最低価格（ほかにも高い価格がある）なら「〜」を添える（Prime Video の購入・レンタル等）。
					$price_from = '1' === ScalarField::string( $offer, 'price_from' )
						? '<span class="affilicard-card__price-from">' . esc_html__( '〜', 'affilicard' ) . '</span>'
						: '';
					$pricing   .= '<span class="affilicard-card__price">¥' . esc_html( $price_no_yen ) . $price_from . '</span>';
					$pricing   .= '<span class="affilicard-card__tax">' . esc_html__( '（税込）', 'affilicard' ) . '</span>';
				}
				// 割引率のバッジと付与ポイントは 1 つのまとまりにする。両方あるときは
				// `--both` を付け、広い幅では販売価格の下の段にまとめて送る（CSS）。
				$perks = array();
				$badge = trim( ScalarField::string( $offer, 'badge' ) );
				if ( '' !== $badge ) {
					$perks[] = '<span class="affilicard-card__discount">' . esc_html( $badge ) . '</span>';
				}
				// 付与ポイント。ストアが返した数をそのまま出す（還元率や「実質◯円」は自前で計算しない。
				// ストア側の丸めやクーポン時の上限で実際の値とずれ、情報の書き足しにもなるため）。
				$points = self::displayablePoints( $offer );
				if ( '' !== $price && '' !== $points ) {
					$perks[] = '<span class="affilicard-card__points">' . esc_html(
						sprintf(
							/* translators: %s: 付与ポイント数 */
							(string) __( '%spt還元', 'affilicard' ),
							$points
						)
					) . '</span>';
				}
				if ( array() !== $perks ) {
					$pricing .= '<span class="affilicard-card__perks' . ( count( $perks ) > 1 ? ' affilicard-card__perks--both' : '' ) . '">'
						. implode( '', $perks )
						. '</span>';
				}
			}

			// link: アフィリエイトリンクか（affiliate / direct / fallback。{@see OfferUrl::linkKind()}）。
			$cta_tracking = array_merge(
				array( 'platform' => $code ),
				$tracking,
				array(
					'variant' => $variant,
					'link'    => $link_kind,
				)
			);

			$row_class = 'affilicard-card__row';
			if ( $continues_prev ) {
				$row_class .= ' affilicard-card__row--variant-continued';
			}
			if ( $continues_next ) {
				$row_class .= ' affilicard-card__row--variant-next';
			}
			$platform_html = $continues_prev
				? '<div class="affilicard-card__platform affilicard-card__platform--continued"><span class="affilicard-card__sr-only">' . esc_html( $platform->name ) . '</span></div>'
				: '<div class="affilicard-card__platform">' . esc_html( $platform->name ) . '</div>';

			$rows .= '<li class="' . esc_attr( $row_class ) . '">'
				. $platform_html
				. '<div class="affilicard-card__pricing">' . $pricing . '</div>'
				. '<a class="affilicard-card__cta"' . $this->trackingAttributes( $cta_tracking ) . ' href="' . esc_url( $url ) . '" target="_blank" rel="' . esc_attr( OfferUrl::rel( $link_kind ) ) . '" style="' . esc_attr( $btn_style ) . '">' . esc_html( $label ) . '</a>'
				. '</li>';
		}
		return '' === $rows ? '' : '<ul class="affilicard-card__listings">' . $rows . '</ul>';
	}

	/**
	 * カードに出してよい付与ポイント（正の整数の文字列）。無い・数字でなければ空文字。
	 *
	 * @param array<string, mixed> $offer
	 */
	private static function displayablePoints( array $offer ): string {
		$points = trim( ScalarField::string( $offer, 'points' ) );
		return 1 === preg_match( '/^[1-9][0-9]*$/', $points ) ? $points : '';
	}

	/**
	 * 計測用の data 属性文字列を組み立てる。
	 *
	 * 値が空文字の項目は属性ごと省略する（空文字を出すと計測基盤側に空の
	 * パラメータが届くため）。キーは呼び出し元が渡すリテラルのみで、外部
	 * 入力は値だけ。値は esc_attr を通す。
	 *
	 * @param array<string, string> $pairs data-affilicard- に続くサフィックス => 値
	 */
	private function trackingAttributes( array $pairs ): string {
		$out = '';
		foreach ( $pairs as $suffix => $value ) {
			$value = (string) $value;
			if ( '' === $value ) {
				continue;
			}
			$out .= ' data-affilicard-' . $suffix . '="' . esc_attr( $value ) . '"';
		}
		return $out;
	}

	/**
	 * 価格文字列を比較用の正の数値に変換する。¥/￥/カンマ/空白を除去し、
	 * is_numeric かつ 0 より大きいなら float を返す。それ以外は null。
	 */
	private static function priceToNumber( string $raw ): ?float {
		$normalized = preg_replace( '/[\x{00A5}\x{FFE5},\s]/u', '', $raw );
		if ( null === $normalized || '' === $normalized || ! is_numeric( $normalized ) ) {
			return null;
		}
		$num = (float) $normalized;
		return $num > 0 ? $num : null;
	}
}
