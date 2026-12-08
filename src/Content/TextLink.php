<?php
declare(strict_types=1);

namespace Affilicard\Content;

use Affilicard\Platform\PlatformConfig;
use Affilicard\Platform\PlatformDefinition;
use Affilicard\Pricing\OfferUrl;
use Affilicard\Renderer\CardRenderer;
use Affilicard\Repository\ProductRepository;
use Affilicard\Repository\ProductRepositoryInterface;
use Affilicard\Settings\GeneralSettings;
use Affilicard\Stock\StockStatus;

/**
 * 本文のテキストリンク（affilicard リンク）を、表示するときに商品の今の URL に差し替える（#228）。
 *
 * 記事に保存される形（ブロックエディタの書式「affilicard リンク」が書く）:
 *
 *     <a class="affilicard-link" data-affilicard-product-id="123" href="(予備の URL)">作品名</a>
 *
 * - `href` は予備の URL。affilicard を止めても普通のリンクとして残る
 * - リンクごとの上書きをしたときだけ `data-affilicard-prefer="<platform code>"` と
 *   `data-affilicard-fallback="order"` が付く（無ければサイト全体の設定を使う）
 *
 * 表示のとき:
 * - ストアはカードと同じ並び・同じ判定で選ぶ（{@see CardRenderer::displayableEntries()}）
 * - `href` をそのストアの今の URL（{@see OfferUrl::ctaHref()}）に差し替え、カードの CTA と同じ
 *   計測用の属性（`data-affilicard-platform` など）と `rel` / `target` を付ける
 * - 商品が無い・公開されていない・取扱終了・どのストアも出せないときは、リンクを外して文字だけにする
 */
final class TextLink {

	public const CLASS_NAME = 'affilicard-link';

	/** @var array<int, array<string, mixed>|null> 1 回の表示の中で読んだ商品（同じ商品を何度も読まない） */
	private array $products = array();

	/** @var list<PlatformDefinition>|null */
	private ?array $platforms = null;

	public function __construct( private ProductRepositoryInterface $repository ) {}

	public static function register_hook(): void {
		$instance = new self( new ProductRepository() );
		// do_blocks（優先度 9）のあと。カードのブロックが描いた HTML には affilicard-link は無い。
		add_filter( 'the_content', array( $instance, 'filter' ), 20 );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueueEditorScript' ) );
	}

	/**
	 * ブロックエディタに書式「affilicard リンク」（build/format.js）を読み込む。
	 */
	public static function enqueueEditorScript(): void {
		$asset_file = AFFILICARD_PLUGIN_DIR . 'build/format.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		wp_enqueue_script(
			'affilicard-format',
			AFFILICARD_PLUGIN_URL . 'build/format.js',
			$asset['dependencies'] ?? array(),
			$asset['version'] ?? AFFILICARD_VERSION,
			true
		);
		wp_set_script_translations( 'affilicard-format', 'affilicard' );
	}

	/**
	 * 本文の affilicard リンクを差し替える。affilicard リンクが無ければそのまま返す。
	 */
	public function filter( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, self::CLASS_NAME ) ) {
			return $content;
		}
		$replaced = preg_replace_callback(
			// 開始タグは引用符の中の `>` で切らない（title="1 > 0" など）
			'#(<a\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(.*?)</a>#is',
			fn( array $m ): string => $this->replaceLink( $m[0], $m[1], $m[2] ),
			$content
		);
		return null === $replaced ? $content : $replaced;
	}

	/**
	 * 1 本のリンクを差し替える。affilicard リンクでなければそのまま返す。
	 */
	private function replaceLink( string $whole, string $open, string $inner ): string {
		$attrs = self::parseAttributes( $open );
		if ( ! in_array( self::CLASS_NAME, preg_split( '/\s+/', $attrs['class'] ?? '', -1, PREG_SPLIT_NO_EMPTY ), true ) ) {
			return $whole;
		}

		$product_id = (int) ( $attrs['data-affilicard-product-id'] ?? 0 );
		$product    = $product_id > 0 ? $this->product( $product_id ) : null;
		if ( null === $product ) {
			return $inner;
		}

		$prefer_attr = trim( $attrs['data-affilicard-prefer'] ?? '' );
		if ( '' !== $prefer_attr ) {
			// リンクごとの上書き。切り替えるのは data-affilicard-fallback="order" のときだけ。
			$prefer   = GeneralSettings::platformCode( $prefer_attr );
			$fallback = 'order' === ( $attrs['data-affilicard-fallback'] ?? '' );
		} else {
			$prefer   = GeneralSettings::textLinkPrefer();
			$fallback = GeneralSettings::textLinkFallback();
		}

		$entries = ( new CardRenderer() )->displayableEntries(
			$product,
			$this->platforms(),
			GeneralSettings::fallbackOnTerminal()
		);
		$entry   = self::choose( $entries, $prefer, $fallback );
		$url     = null === $entry ? '' : OfferUrl::ctaHref( $entry['offer'], $entry['platform'] );
		if ( '' === $url ) {
			return $inner;
		}

		$attrs['href']   = $url;
		$attrs['target'] = '_blank';
		$link_kind       = OfferUrl::linkKind( $entry['offer'], $entry['platform'] );
		$attrs['rel']    = OfferUrl::rel( $link_kind );
		foreach ( self::trackingPairs( $product, $entry['platform']->code, (string) ( $entry['variant'] ?? '' ), $link_kind ) as $suffix => $value ) {
			if ( '' !== $value ) {
				$attrs[ 'data-affilicard-' . $suffix ] = $value;
			}
		}
		return self::buildOpenTag( $attrs ) . $inner . '</a>';
	}

	/**
	 * `<a ...>` の属性を読む（名前は小文字、値は実体参照を戻した文字列。値の無い属性は空文字）。
	 *
	 * @return array<string, string>
	 */
	public static function parseAttributes( string $open ): array {
		// 末尾の `>` だけを外す。`/` は引用符の無い値の一部のことがある（href=https://a.example/）。
		// 値でない `/`（<a href="x"/>）は、属性名の読み取りが `/` を含まないので無視される。
		$body = preg_replace( '#^<a\b|>$#i', '', $open ) ?? '';
		preg_match_all( '/([^\s=\/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?/', $body, $m, PREG_SET_ORDER );
		$attrs = array();
		foreach ( $m as $match ) {
			$name = strtolower( $match[1] );
			if ( isset( $attrs[ $name ] ) ) {
				continue; // HTML と同じく、同じ名前は最初のものを使う
			}
			$value          = $match[2] ?? '';
			$value          = '' !== $value ? $value : ( ( $match[3] ?? '' ) !== '' ? $match[3] : ( $match[4] ?? '' ) );
			$attrs[ $name ] = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $attrs;
	}

	/**
	 * 属性から `<a ...>` を組み立てる。href は esc_url、ほかは esc_attr を通す。
	 *
	 * @param array<string, string> $attrs
	 */
	public static function buildOpenTag( array $attrs ): string {
		$out = '<a';
		foreach ( $attrs as $name => $value ) {
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_:.-]*$/', $name ) ) {
				continue;
			}
			$escaped = 'href' === $name ? esc_url( $value ) : esc_attr( $value );
			$out    .= ' ' . $name . '="' . $escaped . '"';
		}
		return $out . '>';
	}

	/**
	 * 出すストアを選ぶ。
	 *
	 * - 優先なし：並びの先頭
	 * - 優先あり：そのストアの先頭。無ければ、切り替えるなら並びの先頭、切り替えないなら null
	 *
	 * @param list<array{platform: PlatformDefinition, offer: array<string, mixed>}> $entries カードと同じ並び
	 * @return array<string, mixed>|null
	 */
	public static function choose( array $entries, string $prefer, bool $fallback ): ?array {
		if ( array() === $entries ) {
			return null;
		}
		if ( '' === $prefer ) {
			return $entries[0];
		}
		foreach ( $entries as $entry ) {
			if ( $entry['platform']->code === $prefer ) {
				return $entry;
			}
		}
		return $fallback ? $entries[0] : null;
	}

	/**
	 * カードの CTA と同じ計測用の属性（data-affilicard- に続くサフィックス => 値）。
	 *
	 * @param array<string, mixed> $product
	 * @param string               $link_kind {@see OfferUrl::linkKind()} の答え
	 * @return array<string, string>
	 */
	public static function trackingPairs( array $product, string $platform_code, string $variant, string $link_kind = '' ): array {
		return array(
			'platform'      => $platform_code,
			'product-id'    => isset( $product['id'] ) && (int) $product['id'] > 0 ? (string) (int) $product['id'] : '',
			'product-slug'  => isset( $product['slug'] ) ? trim( (string) $product['slug'] ) : '',
			'product-title' => isset( $product['title'] ) ? trim( (string) $product['title'] ) : '',
			'variant'       => $variant,
			'link'          => $link_kind,
		);
	}

	/**
	 * 公開中で取扱中の商品だけを返す（下書き・非公開・取扱終了はリンクを外す）。
	 *
	 * @return array<string, mixed>|null
	 */
	private function product( int $id ): ?array {
		if ( ! array_key_exists( $id, $this->products ) ) {
			$product = $this->repository->find( $id );
			$usable  = null !== $product
				&& 'publish' === ( isset( $product['status'] ) ? (string) $product['status'] : '' )
				&& StockStatus::AVAILABLE === StockStatus::normalize( isset( $product['stock_status'] ) ? (string) $product['stock_status'] : null );

			$this->products[ $id ] = $usable ? $product : null;
		}
		return $this->products[ $id ];
	}

	/**
	 * @return list<PlatformDefinition>
	 */
	private function platforms(): array {
		if ( null === $this->platforms ) {
			$this->platforms = array_values(
				array_filter(
					PlatformConfig::all(),
					static fn( $platform ): bool => $platform->enabled
				)
			);
		}
		return $this->platforms;
	}
}
