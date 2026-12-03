/**
 * 書式「affilicard リンク」が保存する属性（#228）。
 *
 * 保存の形: <a class="affilicard-link" data-affilicard-product-id="123" href="(予備の URL)">
 * - 表示のときに affilicard が商品の今の URL に差し替える（src/Content/TextLink.php）
 * - href は予備の URL。affilicard を止めても普通のリンクとして残る
 * - リンクごとの上書き（data-affilicard-prefer / data-affilicard-fallback）はまだ付けない
 */

/**
 * 予備の URL：有効な購入リンクの先頭で、アフィリエイト URL か商品 URL を持つもの。無ければ空文字。
 *
 * @param {Object} product REST の商品
 * @return {string} 予備の URL
 */
export function fallbackUrl(product) {
	const listings = Array.isArray(product?.listings) ? product.listings : [];
	for (const listing of listings) {
		if (!listing || listing.enabled === false) {
			continue;
		}
		const offers = Array.isArray(listing.offers) ? listing.offers : [];
		for (const offer of offers) {
			const url = (
				offer?.affiliate_url ||
				offer?.regular_url ||
				''
			).trim();
			if (/^https?:\/\//i.test(url)) {
				return url;
			}
		}
	}
	return '';
}

/**
 * applyFormat に渡す attributes（書式の属性名 → 値）。
 *
 * @param {Object} product REST の商品
 * @return {Object} attributes
 */
export function linkAttributes(product) {
	const attributes = { productId: String(product.id) };
	const url = fallbackUrl(product);
	if (url) {
		attributes.url = url;
	}
	return attributes;
}
