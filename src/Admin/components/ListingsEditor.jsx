import { useEffect, useRef, useState } from '@wordpress/element';
import {
	TextControl,
	ToggleControl,
	SelectControl,
	Button,
	Notice,
	Panel,
	PanelBody,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { fetchPlatforms } from '../api/platforms';
import { canApplyLinkTemplate, isAffiliatePlatform } from '../linkTemplate';
import { productTypeLabel, typeAllowsOfferField } from '../productTypes';

// Affilicard\Pricing\OfferSelector::DEFAULT_ORDER と揃える。
const DEFAULT_DISPLAY_ORDER = 100;

/**
 * PHP の `(int)` キャストと同じ整数化。
 *
 * PHP 側（`LegacyOffer::toOffer()` / `ProductSchema::sanitizeOffers()` /
 * `OfferSelector::sorted()`）は display_order を `(int)` で畳む。JS が
 * `Number()` で畳むと、空文字は PHP の 0 に対して NaN、数字でない文字列も
 * NaN になり、並べ替えの結果が未定義になる（＝「使用中」の印が PHP の選ぶ
 * 購入リンクとずれる）。ここで PHP の規則をそのまま写す:
 * 先頭の空白を飛ばし、先頭から続く数値表現だけを読み、残りは捨てて 0 方向へ丸める。
 *
 * @param {*} value
 * @return {number}
 */
/**
 * offer の display_order を PHP と同じ規則で整数へ揃える唯一の場所。
 *
 * PHP 側は `Affilicard\Pricing\OfferSelector::normaliseOrder()`。
 *
 * **読めない値は最優先（0）ではなく既定値（100）へ倒す。** `(int)` 相当で畳むと
 * 空文字も非数値文字列も 0 になり、打ち間違いや壊れた入力が「いちばん先に
 * 表示される購入リンク」に化ける。並び順の指定が読めないなら、指定が無いときと
 * 同じ扱いにするのが安全側である。
 *
 * 数値文字列は読む（'12' → 12）。数字で始まるだけの文字列（'12abc'）は読まない
 * ——PHP の `is_numeric()` が false を返すのに合わせる。小数は切り捨てる。
 *
 * @param {*} raw
 * @return {number}
 */
function offerDisplayOrder(raw) {
	if (typeof raw === 'number') {
		return Number.isFinite(raw) ? Math.trunc(raw) : DEFAULT_DISPLAY_ORDER;
	}
	if (typeof raw === 'string') {
		const trimmed = raw.trim();
		// PHP の is_numeric() 相当。全体が数値として読めるときだけ受け取る。
		if (trimmed !== '' && /^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/.test(trimmed)) {
			const parsed = Math.trunc(Number(trimmed));
			// '1e9999' のような桁あふれは Infinity になる。画面に Infinity と出るし、
			// 並び順も PHP の正規化結果と揃わない。読めなかった扱いにする。
			if (Number.isFinite(parsed)) {
				return parsed;
			}
		}
	}
	return DEFAULT_DISPLAY_ORDER;
}

/**
 * `Affilicard\Util\ScalarField::string()`（PHP、src/Util/ScalarField.php）と同じ
 * 「外部由来の値から文字列フィールドを読む」規則。
 *
 * **PHP がスカラーしか受け取らないので JS も受け取らない。** `String(value)` で畳むと
 * 配列 `['r-1']` が `'r-1'`、オブジェクトが `'[object Object]'` になり、PHP が
 * 「値なし」と捨てる入力から編集画面だけが購入リンクを合成する。その状態で保存すると
 * でたらめな文字列が本物の身元（external_id）や URL として永続化され、以後の再同定も
 * 生死判定もできなくなる。
 *
 * スカラーの畳み方も PHP の `(string)` に合わせる——真偽値は `true` が `'1'`、
 * `false` が `''`。null / undefined は PHP の `isset()` が偽になるのと同じく空文字。
 *
 * @param {*} value
 * @return {string}
 */
function scalarString(value) {
	if (typeof value === 'string') {
		return value;
	}
	if (typeof value === 'number') {
		return String(value);
	}
	if (typeof value === 'boolean') {
		// PHP の (string) true === '1' / (string) false === ''。
		return value ? '1' : '';
	}
	return '';
}

const EMPTY_LISTING = {
	platform: '',
	enabled: true,
	// 自動取得の可否はプラットフォームの Provider 側で決まるため、listing 側は
	// 既定で自動更新の対象にする（'manual' 固定だと追加した listing が永久に
	// 更新されない）。止めたい listing だけ「自動更新」トグルを OFF にする。
	update_mode: 'auto',
	auto_update: true,
	button_label_override: '',
	platform_extras: [],
	offers: [],
};

function emptyOffer() {
	return {
		display_order: DEFAULT_DISPLAY_ORDER,
		external_id: '',
		regular_url: '',
		affiliate_url: '',
		price: '',
		price_from: '',
		list_price: '',
		list_price_label: '',
		badge: '',
		plan_label: '',
		variant_label: '',
		points: '',
		adult: '',
		image_url: '',
		search_key: '',
		fetch_status: '',
		last_fetched_at: '',
		last_verified_at: '',
		confirmed_on: '',
	};
}

/**
 * 今日の日付（`YYYY-MM-DD`・閲覧しているブラウザの時刻）。購入リンクの「確認日」に入れる。
 *
 * @param {Date} [now] 現在時刻（テスト用）
 * @return {string} 今日の日付
 */
export function todayYmd(now = new Date()) {
	const pad = (n) => String(n).padStart(2, '0');
	return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(
		now.getDate()
	)}`;
}

/**
 * `Affilicard\Pricing\LegacyOffer::hasFlatFetchFields()`（PHP）と同じ判定。
 * v3 以前の flat な取得結果フィールドを 1 つでも持っているか（空文字は「持たない」）。
 *
 * 値の読み方は legacyOffer() と同じ scalarString() を通す（PHP が
 * `ScalarField::string()` を両方で使うのと同じ）。ここだけ別の読み方をすると、
 * 「合成すると判定したのに合成した offer は全フィールドが空」という食い違いが出る。
 *
 * @param {Object} listing
 * @return {boolean}
 */
function hasFlatFetchFields(listing) {
	return [
		'external_id',
		'regular_url',
		'affiliate_url',
		'price',
		'image_url',
		'search_key',
	].some((key) => scalarString(listing?.[key]) !== '');
}

/**
 * `Affilicard\Pricing\FetchStatus::fromLegacyMessage()`（PHP）と同じ写像。
 * v3 以前が保存していた `fetch_error`（日本語の文言）をコードへ写す。
 * いずれにも一致しない値は transient へ倒す（恒久と誤認して購入リンクを
 * 飛ばすより安全）。
 *
 * **原文だけでなく現在ロケールの訳語も拾う**（PHP の
 * `FetchStatus::matchesLegacy()` と同じ規則）。v3 の ListingRefresher は
 * `__()` の戻り値を fetch_error へ保存していたため、affilicard の翻訳を
 * 入れているサイトの値は日本語リテラルと一致しない。ここでリテラルだけを
 * 見ると、サーバが terminal と判定する listing を編集画面だけが transient と
 * 見なし、fallback_on_terminal が ON のとき保存で誤った fetch_status を
 * 書き込む。`wp_set_script_translations()` は 3 つのハンドル全てに登録済みなので
 * （src/Plugin.php / src/PostType/ProductMetaBox.php / src/Block/Block.php）、
 * `__()` は PHP と同じ訳語を返す。
 *
 * @param {string} message
 * @return {string}
 */
function fetchStatusFromLegacyMessage(message) {
	const trimmed = String(message ?? '').trim();
	if (trimmed === '') {
		return '';
	}
	if (
		trimmed === '対応する自動 Provider がありません' ||
		trimmed === __('対応する自動 Provider がありません', 'affilicard')
	) {
		return 'unsupported';
	}
	if (
		trimmed === '該当する商品が見つかりませんでした' ||
		trimmed === __('該当する商品が見つかりませんでした', 'affilicard')
	) {
		return 'terminal';
	}
	return 'transient';
}

/**
 * `Affilicard\Pricing\LegacyOffer::toOffer()`（PHP）と同じ変換。
 * flat な listing を offers[0] 相当の 1 件へ写す。
 *
 * @param {Object} listing
 * @return {Object}
 */
function legacyOffer(listing) {
	// PHP の toOffer() は全フィールドを ScalarField::string() で読む。JS も同じ
	// scalarString() を通す（hasFlatFetchFields() と共有する唯一の読み取り規則）。
	const fetchStatus = scalarString(listing.fetch_status);
	return {
		display_order: offerDisplayOrder(listing.display_order),
		external_id: scalarString(listing.external_id),
		regular_url: scalarString(listing.regular_url),
		affiliate_url: scalarString(listing.affiliate_url),
		price: scalarString(listing.price),
		price_from: scalarString(listing.price_from),
		list_price: scalarString(listing.list_price),
		badge: scalarString(listing.badge),
		plan_label: scalarString(listing.plan_label),
		variant_label: scalarString(listing.variant_label),
		image_url: scalarString(listing.image_url),
		search_key: scalarString(listing.search_key),
		fetch_status:
			fetchStatus !== ''
				? fetchStatus
				: fetchStatusFromLegacyMessage(scalarString(listing.fetch_error)),
		last_fetched_at: scalarString(listing.last_fetched_at),
		last_verified_at: scalarString(listing.last_verified_at),
	};
}

/**
 * 編集画面へ入ってきた listing の購入リンクを offers[] へ揃える。
 *
 * `Affilicard\Pricing\LegacyOffer::offersWithFallback()`（PHP、
 * src/Pricing/LegacyOffer.php）と同じ規則——`offers` が非空ならその中身が正、
 * 空・不在なら flat な取得結果フィールドから 1 件を合成し、そのフィールドも
 * 無ければ 0 件。移行バッチが当該商品へ到達する前でも編集画面が同じ購入リンクを
 * 見るようにするためで、揃えずに渡すと「編集・追加・並べ替え・保存のどれをしても
 * 既存の購入リンクが保存の瞬間に消える」（保存側は offers キーがあればそちらを
 * 正とするため）。
 *
 * PHP と JS で同じ規則を二重に持つのは意図的（管理画面が REST 往復せずに
 * 判定するため）。分岐を変えるときは両方直し、
 * tests/js/components/ListingsEditor.test.jsx の一致確認テストも一緒に直すこと。
 *
 * 旧 flat な取得結果フィールドは**どちらの枝でも**落とす（残すと、購入リンクを
 * 全件削除した次の描画でそこから 1 件が再生成され、削除が無言で取り消される）。
 *
 * 変換も除去も要らない listing は同じ参照をそのまま返す（無駄な再生成をしない）。
 *
 * @param {Object} listing
 * @return {Object}
 */
export function withNormalisedOffers(listing) {
	if (!listing || typeof listing !== 'object') {
		return listing;
	}
	const offers = Array.isArray(listing.offers) ? listing.offers : [];
	// 非空の offers が正（PHP の offersWithFallback と同じ優先順位）。
	// 空・不在で flat な取得結果フィールドを持つときだけ 1 件を合成する。
	const next =
		offers.length === 0 && hasFlatFetchFields(listing)
			? [legacyOffer(listing)]
			: offers;

	// **旧 flat フィールドは offers が非空でも必ず落とす。** 合成した経路だけで
	// 落としていると、`offers` と旧フィールドの両方を持つ listing
	// （移行前に外部パイプラインが offers を書いた等）で旧フィールドが残り、
	// 購入リンクを全件削除した次の描画でそこから 1 件が再生成される
	// ——削除が無言で取り消される。
	if (
		next === offers &&
		Array.isArray(listing.offers) &&
		!hasLegacyFetchField(listing)
	) {
		// 変換も除去も要らない listing は同じ参照を返す（無駄な再生成をしない）。
		return listing;
	}
	return { ...withoutLegacyFetchFields(listing), offers: next };
}

/**
 * flat な取得結果フィールドを listing から取り除く。
 *
 * `Affilicard\Upgrade\PluginUpgrade::LEGACY_FETCH_FIELDS`（PHP）と同じ一覧。
 * 残したままにすると、購入リンクを 1 件も持たない状態にしたときに
 * withNormalisedOffers() が旧フィールドから再生成し、**削除したはずの購入リンクが
 * 復活する**。移行バッチも同じ理由でこれらを unset している。
 *
 * @param {Object} listing
 * @return {Object}
 */
const LEGACY_FETCH_FIELDS = [
	'external_id',
	'regular_url',
	'affiliate_url',
	'price',
	'list_price',
	'badge',
	'image_url',
	'search_key',
	'fetch_error',
	'last_fetched_at',
	'last_verified_at',
];

function withoutLegacyFetchFields(listing) {
	const stripped = { ...listing };
	for (const field of LEGACY_FETCH_FIELDS) {
		delete stripped[field];
	}
	return stripped;
}

/**
 * 旧 flat な取得結果フィールドを 1 つでも「持っている」か（空文字でも持っている）。
 *
 * 合成の可否を決める hasFlatFetchFields() とは別物。あちらは「購入リンクを
 * 1 件合成するに足る中身があるか」（空文字は中身なし）で、こちらは
 * 「落とすべきキーが残っているか」を見る。
 *
 * @param {Object} listing
 * @return {boolean}
 */
function hasLegacyFetchField(listing) {
	return LEGACY_FETCH_FIELDS.some((field) => field in listing);
}

// ストアの対象タイプ。未設定なら汎用（PHP の PlatformDefinition::fromArray() と同じ）。
function platformTypes(platform) {
	const types = Array.isArray(platform?.applicableTypes)
		? platform.applicableTypes.filter((t) => typeof t === 'string' && t)
		: [];
	return types.length > 0 ? types : ['generic'];
}

function isPlatformForType(platform, productType) {
	return platformTypes(platform).includes(productType);
}

function platformTypesLabel(platform) {
	return platformTypes(platform).map(productTypeLabel).join('・');
}

/**
 * ストアの選択肢。商品タイプが分かっていれば、そのタイプ向けのストアを先に、
 * 他のタイプ向けのストアは後ろに「（電子書籍 向け）」のように添えて並べる。
 * 隠さないのは、電子書籍の原作を動画配信の商品に載せるような使い方もあるため
 * （カードもタイプでストアを絞らない）。
 *
 * @param {Array<Object>}    platforms
 * @param {string|undefined} productType
 * @return {{value: string, label: string}[]} 選択肢。
 */
export function platformOptionsFor(platforms, productType) {
	const list = Array.isArray(platforms) ? platforms : [];
	if (productType === undefined) {
		return list.map((p) => ({ value: p.code, label: p.name }));
	}
	const forType = list.filter((p) => isPlatformForType(p, productType));
	const others = list.filter((p) => !isPlatformForType(p, productType));
	return [
		...forType.map((p) => ({ value: p.code, label: p.name })),
		...others.map((p) => ({
			value: p.code,
			label: sprintf(
				/* translators: 1: ストア名 2: ストアの対象タイプ名 */
				__('%1$s（%2$s 向け）', 'affilicard'),
				p.name,
				platformTypesLabel(p)
			),
		})),
	];
}

// 選んだストアが商品タイプ向けでないときの注意（選べなくはしない）。
function PlatformTypeNotice({ platform, productType }) {
	if (
		productType === undefined ||
		!platform ||
		isPlatformForType(platform, productType)
	) {
		return null;
	}
	return (
		<Notice status="warning" isDismissible={false}>
			{sprintf(
				/* translators: 1: 商品タイプ名 2: ストアの対象タイプ名 */
				__(
					'この商品タイプ向けのストアではありません（商品: %1$s／ストア: %2$s 向け）。カードには表示されます。',
					'affilicard'
				),
				productTypeLabel(productType),
				platformTypesLabel(platform)
			)}
		</Notice>
	);
}

function platformName(platforms, code) {
	const p = (platforms || []).find((x) => x.code === code);
	return p ? p.name : '';
}

function rowTitle(platforms, row) {
	const name = platformName(platforms, row.platform);
	return name || __('（プラットフォーム未選択）', 'affilicard');
}

/**
 * `Affilicard\Pricing\OfferSelector::sorted()`（PHP）と同じ並べ替え。
 * display_order 昇順・同値は元の配列での出現順（安定ソート）。
 *
 * 元の配列での位置（index）を添えて返す。編集画面はこの並びで描画しつつ、
 * 行の身元（uid）・編集・削除は元の位置で引く必要があるため。
 *
 * @param {Array<Object>} offers
 * @return {Array<{offer: Object, index: number, order: number}>}
 */
function sortOffersWithIndex(offers) {
	return offers
		.map((offer, index) => ({ offer, index }))
		.filter(({ offer }) => offer && typeof offer === 'object')
		.map(({ offer, index }) => ({
			offer,
			index,
			order: offerDisplayOrder(offer.display_order),
		}))
		.sort((a, b) => (a.order === b.order ? a.index - b.index : a.order - b.order));
}

/**
 * 上と同じ並べ替えの結果から offer だけを取り出す。
 *
 * @param {Array<Object>} offers
 * @return {Array<Object>}
 */
function sortOffersForSelection(offers) {
	return sortOffersWithIndex(offers).map((entry) => entry.offer);
}

/**
 * どの購入リンク（offer）が「使用中」かを決める。
 *
 * `Affilicard\Pricing\OfferSelector::select()`（PHP、src/Pricing/OfferSelector.php）
 * をそのまま JS へ写したもの。カード描画も価格更新もこの PHP 側の規則だけを見るため、
 * 管理画面がここで別の規則を使うと「印は付いているのに実際に表示されるリンクは違う」
 * という食い違いが起きる。分岐を変えるときは両方直し、
 * tests/js/components/ListingsEditor.test.jsx の一致確認テストも一緒に直すこと。
 *
 * @param {Array<Object>} offers
 * @param {boolean}       fallbackOnTerminal
 * @return {Object|null} 使用中の offer（配列内の同一参照）。offers が空なら null。
 */
export function selectInUseOffer(offers, fallbackOnTerminal) {
	const rows = Array.isArray(offers) ? offers : [];
	// 作品ページが無くなった購入リンク（#199）は設定に関係なく選ばない（PHP の
	// LinkStatus::isGone() で落とすのと同じ）。全部無くなれば null＝カードに出ない。
	const sorted = sortOffersForSelection(rows).filter(
		(offer) => !isOfferLinkGone(offer)
	);
	if (sorted.length === 0) {
		return null;
	}
	if (!fallbackOnTerminal) {
		return sorted[0];
	}
	const survivor = sorted.find((offer) => offer.fetch_status !== 'terminal');
	// 全件 terminal。非破壊に倒し、先頭を返す（PHP 側と同じ）。
	return survivor ?? sorted[0];
}

/**
 * バージョン（variant_label）ごとに使用中の購入リンクを返す。
 *
 * `Affilicard\Pricing\OfferSelector::selectPerVariant()`（PHP）の写し。同じバージョン名
 * （空どうしも同じ）の購入リンクを 1 グループにし、表示順で最初に現れた位置の順に、
 * 各グループから {@link selectInUseOffer} の規則で 1 件ずつ選ぶ。バージョン名を
 * 誰も持たなければ selectInUseOffer() と同じ 1 件（空なら 0 件）になる。
 *
 * @param {Array<Object>} offers
 * @param {boolean}       fallbackOnTerminal
 * @return {Array<Object>} 使用中の offer（配列内の同一参照）
 */
export function selectInUseOffers(offers, fallbackOnTerminal) {
	const rows = Array.isArray(offers) ? offers : [];
	const groups = new Map();
	for (const offer of sortOffersForSelection(rows)) {
		// PHP の trim() と同じ文字だけを落とす（String.prototype.trim() は全角空白も
		// 落とすため、「字幕版　」のような値で PHP とグループ分けが食い違う）。
		const key = scalarString(offer.variant_label).replace(
			/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g,
			''
		);
		if (!groups.has(key)) {
			groups.set(key, []);
		}
		groups.get(key).push(offer);
	}
	const out = [];
	for (const group of groups.values()) {
		const selected = selectInUseOffer(group, fallbackOnTerminal);
		if (selected) {
			out.push(selected);
		}
	}
	return out;
}

/**
 * `Affilicard\LinkCheck\LinkStatus::isGone()`（PHP）と同じ判定。
 *
 * @param {Object} offer
 * @return {boolean}
 */
export function isOfferLinkGone(offer) {
	return scalarString(offer?.link_status) === 'gone';
}

/**
 * `Affilicard\Pricing\FetchStatus::label()`（PHP）と同じ文言。
 *
 * unsupported と transient は再試行の分類こそ同じだが、人に見せる意味は別なので
 * 文言も分ける（自動取得対象外 ≠ 一時的な失敗）。
 *
 * **`__()` は呼ばれるたびに評価する。** モジュール直下の定数へ畳むと、翻訳が
 * 読み込まれる前（wp_set_script_translations が配る JSON の適用前）に評価され、
 * 原文のまま固定されてしまう。
 */
function offerStatusLabel(status) {
	switch (status) {
		case 'unsupported':
			return __('自動取得の対象外です', 'affilicard');
		case 'transient':
			return __('一時的に取得できませんでした', 'affilicard');
		case 'terminal':
			return __('商品が見つかりません', 'affilicard');
		default:
			return '';
	}
}

// アフィリエイト URL 未設定・通常 URL 設定済みなら、カード描画は通常 URL へ
// フォールバックする（CardRenderer と同じ判定）。ただしプラットフォームのリンク
// テンプレートで組み立てられるならフォールバックではない（PHP の OfferUrl と同じ規則）。
// アフィリエイトの無いサービスの作品ページもフォールバックではない（OfferUrl::linkKind() の `direct`）。
function isOfferFallback(offer, platform) {
	return (
		isAffiliatePlatform(platform) &&
		(offer.affiliate_url ?? '') === '' &&
		(offer.regular_url ?? '') !== '' &&
		!canApplyLinkTemplate(platform, offer.regular_url)
	);
}

// アフィリエイト URL 未設定で、リンクテンプレートで組み立てる購入リンクか。
function isOfferTemplated(offer, platform) {
	return (
		(offer.affiliate_url ?? '') === '' &&
		canApplyLinkTemplate(platform, offer.regular_url ?? '')
	);
}

function offerTitle(offer) {
	const id = (offer.external_id ?? '').trim();
	return id !== '' ? id : __('（外部 ID 未設定）', 'affilicard');
}

function offerTestId(offer, index) {
	const id = (offer.external_id ?? '').trim();
	return id !== '' ? id : `pos-${index}`;
}

function OffersEditor({
	offers,
	fallbackOnTerminal,
	platform,
	productType,
	onChange,
}) {
	const rows = Array.isArray(offers) ? offers : [];
	// 提供形態（見放題・レンタルなど）は商品タイプの offerFields にあるときだけ使う
	// （PHP の ProductTypeInterface::offerFields()。今は動画配信だけ）。
	// productType を渡されない呼び出しは従来どおり出す（PHP の CardRenderer と同じ）。
	const planLabelAllowed =
		productType === undefined ||
		typeAllowsOfferField(productType, 'plan_label');

	// 行の身元（React key ＝ PanelBody の開閉キー）は、中身（external_id 等）から
	// 導出してはいけない。導出すると、外部 ID を1文字打つたびに識別子が変わって
	// React が行を作り直し、openKeys が古いキーのままになって入力中のパネルが
	// 閉じ、フォーカスも失われる（1文字ごとに入力が止まる）。ここでは行が
	// 生成された瞬間に発行する uid を使い、以後は並べ替え・追加・削除のときだけ
	// この配列も同じ操作でなぞる。フィールドの編集では一切触らない。
	const nextUidRef = useRef(0);
	const makeUid = () => {
		nextUidRef.current += 1;
		return `offer-uid-${nextUidRef.current}`;
	};
	const [uids, setUids] = useState(() => rows.map(() => makeUid()));

	const [openKeys, setOpenKeys] = useState(() => new Set());
	// バージョン（variant_label）ごとに 1 件ずつ使用中になる（カードに 1 行ずつ並ぶ）。
	const inUseOffers = selectInUseOffers(rows, fallbackOnTerminal);

	// 描画は配列の並びではなく PHP の OfferSelector と同じ並び（display_order 昇順・
	// 同値は出現順）で行う。配列順で描くと、外部パイプラインが書いた listing や
	// 過去 UI で並べ替えた listing で「PHP は 2 行目を使っているのに、画面では
	// 1 行目に使用中の印が付いている」という食い違いが起きる。
	const sortedEntries = sortOffersWithIndex(rows);

	const setOpen = (key, isOpen) => {
		setOpenKeys((prev) => {
			const next = new Set(prev);
			if (isOpen) {
				next.add(key);
			} else {
				next.delete(key);
			}
			return next;
		});
	};

	// フィールドの編集は行の身元にもならない配列の並びにも触れない。
	const updateOffer = (idx, patch) => {
		onChange(rows.map((o, i) => (i === idx ? { ...o, ...patch } : o)));
	};

	// 削除では残りの display_order を詰めない。外部パイプライン等が明示的に
	// 振った番号かもしれず、詰めると別の書き手の意図を壊すため。
	const removeOffer = (idx) => {
		setUids((prev) => prev.filter((_, i) => i !== idx));
		onChange(rows.filter((_, i) => i !== idx));
	};

	const addOffer = () => {
		setUids((prev) => [...prev, makeUid()]);
		onChange([...rows, emptyOffer()]);
	};

	// 並べ替えは人の操作が明示的な意図なので、新しい並びに display_order を
	// 振り直す（同値が並んでいても確実に順序が変わるように）。削除時に詰めない
	// ルールとは別。身元（uids）もデータと同じ入れ替えでなぞり、開いていた行が
	// 新しい位置でも開いたままになるようにする。
	//
	// 受け取るのは配列の位置ではなく**描画されている並び**での位置。配列の位置で
	// 動かすと、配列の並びと display_order がずれている listing で ↑↓ が見えている
	// 並びと違う行を動かす。並べ替えたあとは配列の並びも描画順に揃える。
	const move = (position, direction) => {
		const target = position + direction;
		if (target < 0 || target >= sortedEntries.length) {
			return;
		}
		const entries = [...sortedEntries];
		[entries[position], entries[target]] = [
			entries[target],
			entries[position],
		];
		setUids((prev) =>
			entries.map((entry) => prev[entry.index] ?? `pos:${entry.index}`)
		);
		onChange(
			entries.map((entry, i) => ({
				...entry.offer,
				display_order: (i + 1) * 10,
			}))
		);
	};

	return (
		<div className="affilicard-offers-editor">
			<h4>{__('購入リンク', 'affilicard')}</h4>
			{rows.length === 0 && (
				<p className="description">
					{__('購入リンクがありません', 'affilicard')}
				</p>
			)}
			{sortedEntries.map(({ offer, index: i }, position) => {
				// uids は rows と同じ操作（追加・削除・並べ替え）でしか変わらないため、
				// 常に rows と同じ長さ・同じ並びのはず。念のため index にフォールバックする。
				// 引くのは描画位置ではなく元の配列での位置（i）。
				const key = uids[i] ?? `pos:${i}`;
				const isInUse = inUseOffers.includes(offer);
				const statusLabel = isOfferLinkGone(offer)
					? __(
							'作品ページが見つかりません（カードに表示しません）',
							'affilicard'
					  )
					: offerStatusLabel(offer.fetch_status);
				return (
					<div
						className="affilicard-offer-row"
						key={key}
						data-testid={`offer-${offerTestId(offer, i)}`}
					>
						<div className="affilicard-offer-row__header">
							<span className="affilicard-offer-row__order">
								{__('表示順', 'affilicard')}:{' '}
								{offerDisplayOrder(offer.display_order)}
							</span>
							<Button
								icon="arrow-up-alt2"
								size="small"
								label={__('上へ移動', 'affilicard')}
								disabled={position === 0}
								onClick={() => move(position, -1)}
							/>
							<Button
								icon="arrow-down-alt2"
								size="small"
								label={__('下へ移動', 'affilicard')}
								disabled={position === sortedEntries.length - 1}
								onClick={() => move(position, 1)}
							/>
							{isInUse && (
								<span className="affilicard-offer-row__badge">
									{__('使用中', 'affilicard')}
								</span>
							)}
							{statusLabel && (
								<span className="affilicard-offer-row__status">
									{statusLabel}
								</span>
							)}
							{isOfferLinkGone(offer) && (
								<Button
									variant="link"
									size="small"
									onClick={() =>
										updateOffer(i, {
											link_reset: '1',
											link_status: '',
											link_gone_count: '0',
											link_checked_at: '',
										})
									}
								>
									{__('表示に戻す', 'affilicard')}
								</Button>
							)}
							{isOfferFallback(offer, platform) && (
								<Notice status="warning" isDismissible={false}>
									{__(
										'⚠ アフィリエイト URL 未設定、通常 URL にフォールバック中',
										'affilicard'
									)}
								</Notice>
							)}
							{isOfferTemplated(offer, platform) && (
								<Notice status="info" isDismissible={false}>
									{__(
										'アフィリエイト URL はプラットフォームのリンクテンプレートで通常 URL から組み立てます',
										'affilicard'
									)}
								</Notice>
							)}
						</div>
						<PanelBody
							title={offerTitle(offer)}
							opened={openKeys.has(key)}
							onToggle={(isOpen) => setOpen(key, isOpen)}
						>
							{'1' === String(offer.adult ?? '') && (
								<p className="components-base-control__help">
									{__(
										'ストアの判定: 成人向け（自動取得で更新されます）',
										'affilicard'
									)}
								</p>
							)}
							<TextControl
								label={__('外部 ID', 'affilicard')}
								value={offer.external_id ?? ''}
								placeholder={__('ストアの商品 ID', 'affilicard')}
								onChange={(v) =>
									updateOffer(i, { external_id: v })
								}
							/>
							<TextControl
								label={__('通常 URL', 'affilicard')}
								help={__(
									'価格の自動更新と生死判定はこの URL で行います。外部 ID も通常 URL も空のまま保存すると、指し直せないためこの購入リンクは破棄されます。',
									'affilicard'
								)}
								value={offer.regular_url ?? ''}
								placeholder={__(
									'https://example.com/item/123',
									'affilicard'
								)}
								onChange={(v) =>
									updateOffer(i, {
										regular_url: v,
										confirmed_on: '',
									})
								}
							/>
							<TextControl
								label={__('アフィリエイト URL', 'affilicard')}
								value={offer.affiliate_url ?? ''}
								placeholder={__(
									'https://al.example.com/item/123',
									'affilicard'
								)}
								onChange={(v) =>
									updateOffer(i, {
										affiliate_url: v,
										confirmed_on: '',
									})
								}
							/>
							<TextControl
								label={__('価格', 'affilicard')}
								value={offer.price ?? ''}
								placeholder={__('例: 660', 'affilicard')}
								onChange={(v) => updateOffer(i, { price: v })}
							/>
							<ToggleControl
								label={__(
									'最低価格として出す（「〜」を付ける）',
									'affilicard'
								)}
								help={__(
									'価格が複数ある商品（購入・レンタルなど）で、いちばん安い価格だけを出しているときに使います。Prime Video の自動取得では取得結果で上書きされます。',
									'affilicard'
								)}
								checked={offer.price_from === '1'}
								onChange={(v) =>
									updateOffer(i, { price_from: v ? '1' : '' })
								}
							/>
							<TextControl
								label={__('参考価格', 'affilicard')}
								value={offer.list_price ?? ''}
								placeholder={__('例: 880', 'affilicard')}
								onChange={(v) =>
									updateOffer(i, { list_price: v })
								}
							/>
							<TextControl
								label={__('参考価格のラベル', 'affilicard')}
								value={offer.list_price_label ?? ''}
								placeholder={__('例: 過去価格:', 'affilicard')}
								help={__(
									'取り消し線の価格の前に出す文言（例: 定価、過去価格:）。ストアのページに書かれている名称をそのまま入れてください。空の場合、参考価格は表示されません。',
									'affilicard'
								)}
								onChange={(v) =>
									updateOffer(i, { list_price_label: v })
								}
							/>
							{(planLabelAllowed ||
								String(offer.plan_label ?? '').trim() !== '') && (
								<TextControl
									label={__('提供形態', 'affilicard')}
									value={offer.plan_label ?? ''}
									placeholder={__('例: 見放題', 'affilicard')}
									help={
										planLabelAllowed
											? __(
													'見放題・レンタル・購入など、このストアでの提供形態。価格の有無に関係なくカードに出ます。Prime Video の自動取得では取得結果（見放題か空）で上書きされます。',
													'affilicard'
												)
											: __(
													'この商品タイプではカードに表示されません。不要なら空にしてください。',
													'affilicard'
												)
									}
									onChange={(v) =>
										updateOffer(i, { plan_label: v })
									}
								/>
							)}
							<TextControl
								label={__('バージョン', 'affilicard')}
								value={offer.variant_label ?? ''}
								placeholder={__('例: 通常版', 'affilicard')}
								help={__(
									'通常版・特装版、字幕版・吹替版など、同じ商品が別の商品ページになっているときの名前。バージョンの違う購入リンクはカードに 1 行ずつ並びます。同じバージョン（空欄どうしも同じ）の購入リンクは、表示順で 1 つだけが使われます。',
									'affilicard'
								)}
								onChange={(v) =>
									updateOffer(i, { variant_label: v })
								}
							/>
							<TextControl
								label={__('バッジ', 'affilicard')}
								value={offer.badge ?? ''}
								placeholder={__('例: 40%OFF', 'affilicard')}
								onChange={(v) => updateOffer(i, { badge: v })}
							/>
							<TextControl
								label={__('付与ポイント', 'affilicard')}
								value={offer.points ?? ''}
								placeholder={__('例: 28', 'affilicard')}
								help={__(
									'ストアのページに表示されている付与ポイント数（数字のみ）。価格の横に「28pt還元」のように出ます。空の場合は表示されません。',
									'affilicard'
								)}
								onChange={(v) => updateOffer(i, { points: v })}
							/>
							<div className="affilicard-offer__confirmed">
								<TextControl
									type="date"
									label={__('確認日', 'affilicard')}
									value={offer.confirmed_on ?? ''}
									help={__(
										'この購入リンク（作品ページ・提供形態）を確かめた日。プラットフォームの「カードの注意文」の {date} に年月で出ます（例: ○○年○月時点）。空のまま保存すると、新しい購入リンクと URL を変えた購入リンクには保存した日（サイトのタイムゾーン）が入ります。URL を直すと確認日は空に戻ります。「今日確かめた」はこのブラウザの日付です。',
										'affilicard'
									)}
									onChange={(v) =>
										updateOffer(i, { confirmed_on: v })
									}
								/>
								<Button
									variant="secondary"
									onClick={() =>
										updateOffer(i, {
											confirmed_on: todayYmd(),
										})
									}
								>
									{__('今日確かめた', 'affilicard')}
								</Button>
							</div>
							<TextControl
								label={__('画像 URL', 'affilicard')}
								value={offer.image_url ?? ''}
								placeholder={__(
									'https://example.com/cover.jpg',
									'affilicard'
								)}
								onChange={(v) =>
									updateOffer(i, { image_url: v })
								}
							/>
							<Button
								variant="link"
								isDestructive
								onClick={() => removeOffer(i)}
							>
								{__('購入リンクを削除', 'affilicard')}
							</Button>
						</PanelBody>
					</div>
				);
			})}
			<Button variant="secondary" onClick={addOffer}>
				{__('購入リンクを追加', 'affilicard')}
			</Button>
		</div>
	);
}

export function ListingsEditor({
	listings,
	platforms: platformsProp,
	productType,
	onChange,
	fallbackOnTerminal = false,
}) {
	const [fetchedPlatforms, setFetchedPlatforms] = useState(null);

	useEffect(() => {
		// 呼び出し側が platforms を直接渡す場合（テスト等）は内部フェッチをしない。
		if (platformsProp) {
			return;
		}
		fetchPlatforms()
			.then((list) => setFetchedPlatforms(Array.isArray(list) ? list : []))
			.catch(() => setFetchedPlatforms([]));
	}, [platformsProp]);

	// 移行前の flat な listing も offers[] へ揃えてから編集する（揃えないと、
	// 編集・追加・並べ替え・保存のどれをしても既存の購入リンクが消える）。
	const rows = (Array.isArray(listings) ? listings : []).map(
		withNormalisedOffers
	);

	const updateRow = (idx, patch) => {
		const next = rows.map((r, i) => (i === idx ? { ...r, ...patch } : r));
		onChange(next);
	};

	const removeRow = (idx) => onChange(rows.filter((_, i) => i !== idx));

	const addRow = () => onChange([...rows, { ...EMPTY_LISTING, offers: [] }]);

	const platforms = platformsProp ?? fetchedPlatforms;

	if (platforms === null) {
		return <p>{__('プラットフォーム読み込み中…', 'affilicard')}</p>;
	}

	const platformOptions = [
		{ value: '', label: __('— 選択 —', 'affilicard') },
		...platformOptionsFor(platforms, productType),
	];

	return (
		<div className="affilicard-listings-editor">
			<h3>{__('プラットフォーム listing', 'affilicard')}</h3>
			{rows.length === 0 && (
				<p className="description">
					{__('listing がありません', 'affilicard')}
				</p>
			)}
			<Panel className="affilicard-listings-panel">
				{rows.map((row, i) => (
					<PanelBody
						key={i}
						title={rowTitle(platforms, row)}
						initialOpen={i === 0}
					>
						<SelectControl
							label={__('プラットフォーム', 'affilicard')}
							value={row.platform}
							options={platformOptions}
							onChange={(v) => updateRow(i, { platform: v })}
						/>
						<ToggleControl
							label={__('有効', 'affilicard')}
							checked={Boolean(row.enabled)}
							onChange={(v) => updateRow(i, { enabled: v })}
						/>
						<ToggleControl
							label={__('自動更新', 'affilicard')}
							checked={Boolean(row.auto_update)}
							onChange={(v) =>
								// update_mode は v3.3.0 でこのトグルに一本化した。旧 UI が
								// 書いた 'manual' が残っていると ON にしても PHP 側で弾かれ、
								// トグルが無言で効かないため、操作時に auto へ正規化する。
								// （'api' は PHP 側が auto の別表記として救済する）
								updateRow(i, {
									auto_update: v,
									update_mode: 'auto',
								})
							}
							help={__(
								'OFF にするとこの listing は定期実行の自動更新の対象から外れます。ただし設定 →「強制一括更新」を実行した場合は OFF の listing も更新されます。プラットフォームの Provider が手動入力の場合は ON でも自動取得されません。',
								'affilicard'
							)}
						/>
						<TextControl
							label={__('ボタンラベル上書き', 'affilicard')}
							value={row.button_label_override}
							placeholder={__('例: ○○で読む', 'affilicard')}
							onChange={(v) =>
								updateRow(i, { button_label_override: v })
							}
						/>
						<PlatformTypeNotice
							platform={(platforms || []).find(
								(p) => p.code === row.platform
							)}
							productType={productType}
						/>
						<OffersEditor
							offers={row.offers}
							fallbackOnTerminal={fallbackOnTerminal}
							productType={productType}
							platform={(platforms || []).find(
								(p) => p.code === row.platform
							)}
							onChange={(nextOffers) =>
								updateRow(i, { offers: nextOffers })
							}
						/>
						<Button
							variant="link"
							isDestructive
							onClick={() => removeRow(i)}
						>
							{__('listing を削除', 'affilicard')}
						</Button>
					</PanelBody>
				))}
			</Panel>
			<Button variant="secondary" onClick={addRow}>
				{__('listing を追加', 'affilicard')}
			</Button>
		</div>
	);
}
