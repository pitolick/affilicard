import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { ComboboxControl } from '@wordpress/components';
import { searchProducts } from '../Admin/api/products';

/**
 * 商品を検索して 1 つ選ぶ（カードのブロックの検索と同じ REST を使う）。
 *
 * @param {Object}   props
 * @param {Function} props.onSelect 選んだ商品（REST の形）を受け取る
 */
export function ProductPicker({ onSelect }) {
	const [filter, setFilter] = useState('');
	const [options, setOptions] = useState([]);

	useEffect(() => {
		let active = true;
		// 入力ごとに REST を呼ばないよう 300ms 待つ（カードのブロックと同じ）
		const timer = setTimeout(() => {
			searchProducts({ search: filter, perPage: 20 })
				.then((items) => {
					if (active) {
						setOptions(
							(items || []).map((p) => ({
								value: String(p.id),
								label: `${p.title} (#${p.id})`,
								item: p,
							}))
						);
					}
				})
				.catch(() => active && setOptions([]));
		}, 300);
		return () => {
			active = false;
			clearTimeout(timer);
		};
	}, [filter]);

	return (
		<div
			className="affilicard-link-picker"
			style={{ padding: 12, minWidth: 280 }}
		>
			<ComboboxControl
				label={__('リンクする商品', 'affilicard')}
				value={null}
				options={options}
				onFilterValueChange={setFilter}
				onChange={(value) => {
					const found = options.find(
						(o) => o.value === String(value)
					);
					if (found) {
						onSelect(found.item);
					}
				}}
				help={__(
					'表示のときに、カードの並び順で最初に出せるストアのリンクになります（設定で変えられます）。',
					'affilicard'
				)}
			/>
		</div>
	);
}
