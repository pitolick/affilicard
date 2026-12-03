/**
 * Lightweight stand-ins for @wordpress/components used in JSDOM tests.
 *
 * The real package renders heavy emotion + ariakit + SVG-icon stacks that
 * don't play nicely under JSDOM (and tripp the @wordpress/jest-console
 * unexpected-error assertion). We replace them with simple DOM-native
 * controls that preserve the props contract our components care about.
 */

const React = require( 'react' );

function TextControl( {
	label,
	value,
	onChange,
	onBlur,
	type,
	className,
	help,
	// 実物の TextControl も input へ渡す前にこれらを取り除く（DOM に漏れると
	// 「不明な属性」の React 警告になり、@wordpress/jest-console の
	// assertExpectedCalls に他テストが巻き込まれて落ちる）。
	__nextHasNoMarginBottom,
	__next40pxDefaultSize,
	...rest
} ) {
	// help はラベルの子にすると accessible name（getByLabelText の一致文字列）に混ざってしまうため、
	// label の外側の兄弟要素として描画する。
	// ...rest（required 等）は実物の TextControl と同様に input へそのまま転送する。
	return React.createElement(
		React.Fragment,
		null,
		React.createElement(
			'label',
			{ className },
			label,
			React.createElement( 'input', {
				type: type ?? 'text',
				value,
				onChange: ( e ) => onChange( e.target.value ),
				onBlur,
				...rest,
			} )
		),
		help
			? React.createElement(
					'span',
					{ className: 'components-base-control__help' },
					help
				)
			: null
	);
}

function ToggleControl( { label, checked, onChange, help, disabled } ) {
	// help は TextControl / SelectControl と同様、label の外側の兄弟要素として描画する
	// （getByLabelText の accessible name に混ざらないようにするため）。
	return React.createElement(
		React.Fragment,
		null,
		React.createElement(
			'label',
			null,
			label,
			React.createElement( 'input', {
				type: 'checkbox',
				checked: Boolean( checked ),
				disabled: Boolean( disabled ),
				onChange: ( e ) => onChange( e.target.checked ),
			} )
		),
		help
			? React.createElement(
					'span',
					{ className: 'components-base-control__help' },
					help
				)
			: null
	);
}

function SelectControl( { label, value, options, onChange, help } ) {
	// help は TextControl と同様、label の外側の兄弟要素として描画する
	// （getByLabelText の accessible name に混ざらないようにするため）。
	return React.createElement(
		React.Fragment,
		null,
		React.createElement(
			'label',
			null,
			label,
			React.createElement(
				'select',
				{ value, onChange: ( e ) => onChange( e.target.value ) },
				options.map( ( o ) =>
					React.createElement(
						'option',
						{ key: o.value, value: o.value },
						o.label
					)
				)
			)
		),
		help
			? React.createElement(
					'span',
					{ className: 'components-base-control__help' },
					help
				)
			: null
	);
}

function Button( { children, onClick, disabled, label, icon } ) {
	return React.createElement(
		'button',
		{ onClick, disabled, type: 'button', 'aria-label': label },
		icon || null,
		children
	);
}

function Dashicon( { icon } ) {
	return React.createElement( 'span', { 'data-dashicon': icon } );
}

function Notice( { children, status } ) {
	return React.createElement(
		'div',
		{ role: 'alert', 'data-status': status },
		children
	);
}

function TabPanel( { tabs, children, className, initialTabName } ) {
	const [ active, setActive ] = React.useState(
		initialTabName ?? tabs[ 0 ]?.name
	);
	const activeTab = tabs.find( ( t ) => t.name === active ) ?? tabs[ 0 ];
	return React.createElement(
		'div',
		{ className },
		React.createElement(
			'div',
			{ role: 'tablist' },
			tabs.map( ( t ) =>
				React.createElement(
					'button',
					{
						key: t.name,
						role: 'tab',
						type: 'button',
						'data-tab-name': t.name,
						'aria-selected': t.name === active,
						onClick: () => setActive( t.name ),
					},
					t.title
				)
			)
		),
		React.createElement(
			'div',
			{ role: 'tabpanel' },
			typeof children === 'function' ? children( activeTab ) : children
		)
	);
}

function ComboboxControl( { label, options, onChange, onFilterValueChange, value, __experimentalRenderItem } ) {
	return React.createElement(
		'label',
		null,
		label,
		React.createElement( 'input', {
			'aria-label': label,
			value: value ?? '',
			onChange: ( e ) => {
				if ( onFilterValueChange ) {
					onFilterValueChange( e.target.value );
				}
			},
		} ),
		React.createElement(
			'ul',
			null,
			( options || [] ).map( ( o ) =>
				React.createElement(
					'li',
					{ key: o.value },
					React.createElement(
						'button',
						{ type: 'button', onClick: () => onChange( o.value ) },
						typeof __experimentalRenderItem === 'function'
							? __experimentalRenderItem( { item: o } )
							: o.label
					)
				)
			)
		)
	);
}

function PanelBody( { title, children, initialOpen, opened, onToggle } ) {
	// `opened` が渡されない（＝ initialOpen だけの非制御利用）既存呼び出しは、
	// 折りたたみ挙動を再現せず子を常に描画する。`opened` を渡した制御利用
	// （購入リンク行など）だけは実際に開閉を反映する——同じラベルを持つ複数行が
	// 同時に描画されると getByLabelText が破綻するため。
	//
	// **非制御側で initialOpen を無視するのは意図的**。ここで再現すると、
	// initialOpen={false} の中身を見る 33 本のテストが「開く」操作を書くだけの
	// 差分になり、検証している内容（フィールドの描画とハンドラ）は変わらない。
	// 折りたたみそのものは実 WordPress の @wordpress/components に対して E2E が
	// 見ている——tests/e2e/product-metabox.spec.js の expandSection() が、
	// 追加直後の購入リンク PanelBody が閉じていることを前提に開いてから操作する。
	// モックで似せるより、本物で確かめる方が確かである。
	const isControlled = typeof opened === 'boolean';
	const isOpen = isControlled ? opened : true;
	return React.createElement(
		'section',
		{ 'data-panel': title, 'data-initial-open': initialOpen ? 'true' : 'false' },
		React.createElement(
			'button',
			{
				type: 'button',
				className: 'components-panel__body-title',
				onClick: () => onToggle && onToggle( ! isOpen ),
			},
			title
		),
		isOpen ? children : null
	);
}

function Panel( { children, className } ) {
	return React.createElement( 'div', { className, 'data-panel-container': 'true' }, children );
}

function BaseControl( { label, children } ) {
	return React.createElement( 'div', null, label, children );
}

function ToolbarGroup( { children } ) {
	return React.createElement( 'div', { 'data-toolbar-group': true }, children );
}

function ToolbarButton( { children, onClick } ) {
	return React.createElement(
		'button',
		{ type: 'button', 'data-toolbar-button': true, onClick },
		children
	);
}

function Spinner() {
	return React.createElement( 'span', { 'data-spinner': true, 'aria-label': 'loading' } );
}

function CheckboxControl( { label, checked, onChange } ) {
	return React.createElement(
		'label',
		null,
		label,
		React.createElement( 'input', {
			type: 'checkbox',
			checked: Boolean( checked ),
			onChange: ( e ) => onChange( e.target.checked ),
		} )
	);
}

module.exports = {
	__esModule: true,
	TextControl,
	ToggleControl,
	CheckboxControl,
	SelectControl,
	Button,
	Dashicon,
	Notice,
	TabPanel,
	ComboboxControl,
	PanelBody,
	Panel,
	BaseControl,
	ToolbarGroup,
	ToolbarButton,
	Spinner,
};
