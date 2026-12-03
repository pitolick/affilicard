/**
 * 書式「affilicard リンク」を本文へ付ける処理（#228）。
 */
// @wordpress/* は wp-scripts のビルドで外部化され、WordPress が実行時に渡す（format.js の注記と同じ）。
// eslint-disable-next-line import/no-extraneous-dependencies
import { applyFormat, removeFormat } from '@wordpress/rich-text';

export const FORMAT_NAME = 'affilicard/link';

/**
 * 選んだ範囲に affilicard リンクを付ける。
 *
 * 範囲に普通のリンク（core/link）があると <a> が入れ子になり、表示のときに差し替えられないため、
 * 範囲の中の core/link だけを外してから付ける（太字などほかの書式は残す）。
 *
 * @param {Object} value      RichText の値
 * @param {Object} attributes 書式の属性
 * @return {Object} 新しい値
 */
export function applyProductLink(value, attributes) {
	const withoutLink = removeFormat(
		value,
		'core/link',
		value.start,
		value.end
	);
	return applyFormat(withoutLink, { type: FORMAT_NAME, attributes });
}

/**
 * 商品を取り直している間に本文や選択が変わっていないか。
 *
 * 変わっていたら、取り直す前の値で上書きすると書き足した文字が消えるので、付けずにやめる。
 *
 * @param {Object} before 取り直す前の値
 * @param {Object} now    今の値
 * @return {boolean} 変わっていなければ true
 */
export function isSameRecord(before, now) {
	if (before === now) {
		return true;
	}
	if (!before || !now) {
		return false;
	}
	return (
		before.text === now.text &&
		before.start === now.start &&
		before.end === now.end
	);
}

/**
 * 商品を取り直したあとに付ける。本文か選択が変わっていたら null（付けない）。
 *
 * 付ける先は取り直したあとの今の値にする。取り直す前の値に付けると、その間に足した
 * 太字などの書式が消えるため。
 *
 * @param {Object} before     取り直す前の値
 * @param {Object} now        今の値
 * @param {Object} attributes 書式の属性
 * @return {Object|null} 新しい値。付けないときは null
 */
export function applyAfterFetch(before, now, attributes) {
	if (!isSameRecord(before, now)) {
		return null;
	}
	return applyProductLink(now, attributes);
}
