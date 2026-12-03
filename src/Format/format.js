/**
 * ブロックエディタの書式「affilicard リンク」（#228）。
 *
 * 段落などの文字を選び、ツールバーの「▼」（その他の書式）から付ける。保存の形と表示の差し替えは
 * linkAttributes.js と src/Content/TextLink.php を参照。
 */
import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
// @wordpress/* は wp-scripts のビルドで外部化され、WordPress が実行時に渡す（eslint.config.js の注記と同じ）。
// rich-text はほかの @wordpress パッケージ経由で node_modules に入っているため、この規則だけ誤検知する。
// eslint-disable-next-line import/no-extraneous-dependencies
import {
	registerFormatType,
	removeFormat,
	isCollapsed,
	useAnchor,
} from '@wordpress/rich-text';
import { RichTextToolbarButton } from '@wordpress/block-editor';
import { Popover } from '@wordpress/components';
import { ProductPicker } from './ProductPicker';
import { getProduct } from '../Admin/api/products';
import { resolveLinkAttributes } from './linkAttributes';
import { FORMAT_NAME, applyAfterFetch } from './applyLink';

export { FORMAT_NAME };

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
	// 今の値（商品を取り直している間に本文が変わったかを見る）と、待っている取り直し
	const valueRef = useRef(value);
	const pendingRef = useRef(null);
	// ref への書き込みは確定した render の値だけにする（render 中には書かない）。
	// useLayoutEffect はコミットと同じ同期処理の中で動くので、取り直しの Promise が
	// コミットと ref の更新の間に割り込むことはない（useEffect だと描画のあとまで遅れうる）
	useLayoutEffect(() => {
		valueRef.current = value;
	}, [value]);
	useEffect(
		() => () => {
			pendingRef.current = null;
		},
		[]
	);
	const close = () => {
		pendingRef.current = null;
		setOpen(false);
	};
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
					onClose={close}
				>
					<ProductPicker
						onSelect={async (product) => {
							// 検索結果は購入リンクを持たないので、取り直して予備の URL を決める
							const token = {};
							pendingRef.current = token;
							const before = valueRef.current;
							const attributes = await resolveLinkAttributes(
								product,
								getProduct
							);
							// 閉じた・別の商品を選んだときは付けない
							if (pendingRef.current !== token) {
								return;
							}
							// 本文や選択が変わっていたら付けない。付けるときは今の値に付ける
							// （取り直す前の値で上書きすると、その間の書き足しや書式が消える）
							const next = applyAfterFetch(
								before,
								valueRef.current,
								attributes
							);
							if (!next) {
								return;
							}
							pendingRef.current = null;
							onChange(next);
							setOpen(false);
						}}
					/>
				</Popover>
			)}
		</>
	);
}

registerFormatType(FORMAT_NAME, settings);
