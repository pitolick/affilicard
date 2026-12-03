import { useEffect, useState } from '@wordpress/element';
import { SelectControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { fetchPlatforms } from '../api/platforms';

/**
 * 本文のテキストリンク（書式「affilicard リンク」）でどのストアを出すか（#228）。
 *
 * - 優先なし（初期値）：カードの並び順で、表示できる最初のストア
 * - 優先あり：そのストアを出す。出せないときに並び順で次のストアへ切り替えるかを選ぶ
 *
 * @param {Object}   props
 * @param {Object}   props.settings GeneralSettings の値
 * @param {Function} props.update   部分更新
 */
export function TextLinkSettings({ settings, update }) {
	const [platforms, setPlatforms] = useState([]);

	useEffect(() => {
		let active = true;
		Promise.resolve()
			.then(() => fetchPlatforms())
			.then(
				(items) =>
					active && setPlatforms(Array.isArray(items) ? items : [])
			)
			.catch(() => active && setPlatforms([]));
		return () => {
			active = false;
		};
	}, []);

	const prefer = settings.text_link_prefer ?? '';
	const options = [
		{ label: __('指定なし（カードの並び順）', 'affilicard'), value: '' },
		...platforms
			.filter((p) => p && p.code && p.enabled !== false)
			.map((p) => ({ label: p.name || p.code, value: p.code })),
	];
	// 保存済みの値が一覧に無い（無効にしたストア等）ときも、選ばれていることが分かるよう残す
	if (prefer && !options.some((o) => o.value === prefer)) {
		options.push({ label: prefer, value: prefer });
	}

	return (
		<>
			<SelectControl
				label={__('テキストリンクで優先するストア', 'affilicard')}
				value={prefer}
				options={options}
				onChange={(v) => update({ text_link_prefer: v })}
				help={__(
					'本文の文字に付けた affilicard リンクで出すストアです。指定なしなら、カードの並び順で表示できる最初のストアになります。',
					'affilicard'
				)}
			/>
			<ToggleControl
				label={__(
					'優先するストアで出せないときは、カードの並び順で次のストアにする',
					'affilicard'
				)}
				checked={settings.text_link_fallback !== false}
				disabled={!prefer}
				onChange={(v) => update({ text_link_fallback: v })}
				help={__(
					'OFF にすると、優先するストアで出せないときはリンクを外して文字だけを表示します。',
					'affilicard'
				)}
			/>
		</>
	);
}
