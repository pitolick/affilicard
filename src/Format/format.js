/**
 * ブロックエディタの書式「affilicard リンク」（#228）。
 *
 * 段落などの文字を選び、ツールバーの「▼」（その他の書式）から付ける。保存の形と表示の差し替えは
 * linkAttributes.js と src/Content/TextLink.php を参照。
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
// @wordpress/* は wp-scripts のビルドで外部化され、WordPress が実行時に渡す（eslint.config.js の注記と同じ）。
// rich-text はほかの @wordpress パッケージ経由で node_modules に入っているため、この規則だけ誤検知する。
// eslint-disable-next-line import/no-extraneous-dependencies
import {
	registerFormatType,
	applyFormat,
	removeFormat,
	isCollapsed,
	useAnchor,
} from '@wordpress/rich-text';
import { RichTextToolbarButton } from '@wordpress/block-editor';
import { Popover } from '@wordpress/components';
import { ProductPicker } from './ProductPicker';
import { getProduct } from '../Admin/api/products';
import { resolveLinkAttributes } from './linkAttributes';

export const FORMAT_NAME = 'affilicard/link';

export const settings = {
	title: __('affilicard リンク', 'affilicard'),
	tagName: 'a',
	className: 'affilicard-link',
	// エディタに登録した属性は、段落を直しても RichText が残す
	attributes: {
		productId: 'data-affilicard-product-id',
		url: 'href',
		prefer: 'data-affilicard-prefer',
		fallback: 'data-affilicard-fallback',
	},
	edit: Edit,
};

function Edit({ isActive, value, onChange, contentRef }) {
	const [open, setOpen] = useState(false);
	const anchor = useAnchor({
		editableContentElement: contentRef.current,
		settings,
	});

	return (
		<>
			<RichTextToolbarButton
				icon="cart"
				title={settings.title}
				isActive={isActive}
				onClick={() => {
					if (isActive) {
						onChange(removeFormat(value, FORMAT_NAME));
					} else if (!isCollapsed(value)) {
						setOpen(true);
					}
				}}
			/>
			{open && (
				<Popover
					anchor={anchor}
					placement="bottom"
					focusOnMount="firstElement"
					onClose={() => setOpen(false)}
				>
					<ProductPicker
						onSelect={async (product) => {
							// 検索結果は購入リンクを持たないので、取り直して予備の URL を決める
							const attributes = await resolveLinkAttributes(
								product,
								getProduct
							);
							onChange(
								applyFormat(value, {
									type: FORMAT_NAME,
									attributes,
								})
							);
							setOpen(false);
						}}
					/>
				</Popover>
			)}
		</>
	);
}

registerFormatType(FORMAT_NAME, settings);
