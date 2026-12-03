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

/**
 * 検索結果の商品から attributes を作る。
 *
 * 商品の検索（GET /products?search=）は軽い形で購入リンクを含まないため、商品を 1 件取り直して
 * 予備の URL を決める。取り直せなかったときは商品 ID だけで付ける（表示は ID だけで差し替わる）。
 *
 * @param {Object}   item         検索結果の商品（id を持つ）
 * @param {Function} fetchProduct ID から商品（REST の形）を返す関数
 * @return {Promise<Object>} attributes
 */
export async function resolveLinkAttributes(item, fetchProduct) {
	try {
		const product = await fetchProduct(item.id);
		if (product && product.id) {
			return linkAttributes(product);
		}
	} catch {
		// 取り直せなくても、商品 ID だけで付ける
	}
	return linkAttributes(item);
}
