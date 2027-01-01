# affilicard

汎用アフィリエイト商品カードの WordPress プラグイン。電子書籍 / VOD / 家電など複数の商品ジャンルに対応する拡張可能設計。

## 主な機能 (v1.0.0)

- カスタム投稿タイプ `affilicard_product` で 1 商品 = N プラットフォーム listing を管理
- 商品タイプ拡張 (`Affilicard\Types\ProductTypeInterface`): 汎用 / 電子書籍 / 動画配信
- Provider 拡張 (`Affilicard\Provider\ProviderInterface`): 手動入力 / DMM ebook API / 楽天Kobo API / Amazon Creators API
- React + `@wordpress/scripts` ベースの管理画面 (Settings + 商品編集 Metabox)
- WP REST API (`/wp-json/affilicard/v1/*`) で外部ツールから商品 upsert 可能
- AES-256-CBC で Provider 認証情報を暗号化保存
- URL フォールバック (アフィリエイト URL 未設定時は通常 URL) + admin 可視化 (CPT 一覧 + ダッシュボードウィジェット)
- 自動更新: GitHub Releases から [plugin-update-checker](https://github.com/YahnisElsts/plugin-update-checker) v5.7 で配信
- **Gutenberg Block** (`affilicard/product-card`): ブロックエディタから商品カードを挿入、サーバサイドレンダリングで常に最新情報を表示

## Gutenberg Block の使い方

### ブロックの挿入

1. 投稿・固定ページのブロックエディタで「Affilicard 商品カード」ブロックを挿入
2. 「商品を検索」コンボボックスで登録済み商品を検索・選択（`/products?search=` REST API 経由）
3. 右サイドバーの「色設定」パネルでボタン・カードの色を調整（テーマパレット連携）

表示はサーバサイドレンダリング（dynamic block）で行われるため、常に最新の商品情報・在庫状態が反映されます。在庫切れ (`out_of_stock`) や販売終了 (`discontinued`) 時は CTA ボタンが非表示になります。

### 色のカスタマイズ

ブロック属性（InspectorControls）で設定した色は CSS カスタムプロパティとしてブロック要素に付与されます。テーマやカスタム CSS からも以下のプロパティで上書き可能です。

| CSS カスタムプロパティ     | 説明                 |
| -------------------------- | -------------------- |
| `--affilicard-card-bg`     | カード背景色         |
| `--affilicard-card-border` | カード枠線色         |
| `--affilicard-cta-bg`      | CTA ボタン背景色     |
| `--affilicard-cta-text`    | CTA ボタンテキスト色 |

```css
/* テーマの style.css やカスタム CSS で上書きする例 */
.wp-block-affilicard-product-card {
	--affilicard-cta-bg: #e60033;
	--affilicard-cta-text: #ffffff;
}
```

## 計測用 data 属性

商品カードは、タグマネージャや解析ツールから読めるように `data-affilicard-*` 属性を出力します。
プラグイン自体は計測イベントを送信しません（フロント JS を一切読み込みません）。送信は
Google Tag Manager などの外部ツール側で組み立ててください。

### CTA ボタン（`a.affilicard-card__cta`）

| 属性 | 内容 |
| --- | --- |
| `data-affilicard-platform` | プラットフォームコード（例: `rakuten-kobo`） |
| `data-affilicard-product-id` | 商品 CPT の投稿 ID |
| `data-affilicard-product-slug` | 商品 CPT のスラッグ |
| `data-affilicard-product-title` | 商品タイトル |
| `data-affilicard-variant` | 購入リンクのバージョン名（例: `字幕版`。無ければ属性ごと省く） |
| `data-affilicard-link` | リンクの種類。`affiliate`（アフィリエイトリンク）/ `direct`（アフィリエイトの無いサービスの作品ページ）/ `fallback`（アフィリエイトのあるサービスなのに作品ページへ落ちている）。詳しくは「アフィリエイトの無いサービス・入会ページ型のサービスを載せる」 |

本文のテキストリンク（`a.affilicard-link`）にも同じ属性が付きます。

### カードのルート要素（`.affilicard-card`）

`data-affilicard-product-id` / `data-affilicard-product-slug` / `data-affilicard-product-title` の 3 つ。
`data-affilicard-platform` は出力しません（1 枚のカードに複数プラットフォームが並ぶため単一値にならないため）。

### 注意

- **値が空の項目は属性ごと出力されません。** 空文字の属性が計測側に空パラメータとして届くのを避けるためです
- クリックを拾うセレクタは `a[data-affilicard-platform]`、カードの表示を拾うセレクタは `.affilicard-card` を推奨します
- 将来 CTA の内部に要素が増えてもクリック対象がずれないよう、イベント側では `closest()` で祖先を辿ってください
- **非 ASCII のタイトルから WordPress が自動生成したスラッグはパーセントエンコードされ、非常に長くなります**（和文 20 文字程度で 180 文字前後）。計測基盤にはパラメータ値の長さ制限があることが多く（例: GA4 は 100 文字で無言の切り詰め）、超えた分は復元できません。長さが問題になる場合は商品に明示的な ASCII スラッグを与えてください。**スラッグは REST API が返す値と一致している必要があるため、プラグイン側でデコードして出力することはしません**

## 動作要件

- WordPress 6.8+
- PHP 8.1+
- Node.js 20+ (開発時)

## インストール

1. [Releases](https://github.com/pitolick/affilicard/releases) から最新の zip をダウンロード
2. WP 管理画面の「プラグイン > 新規追加 > プラグインのアップロード」から導入
3. 有効化すると `Affilicard` メニューが追加されます

## REST API

すべてのエンドポイントは `https://example.com/wp-json/affilicard/v1/` 配下。

| メソッド | パス                                | 必要権限           | 説明                                                                    |
| -------- | ----------------------------------- | ------------------ | ----------------------------------------------------------------------- |
| POST     | `/products`                         | `edit_posts`       | 商品作成 (upsert)                                                       |
| POST     | `/products/bulk`                    | `edit_posts`       | 複数商品を一括作成（最大 100 件・部分成功・per-item 結果を 207 で返す） |
| GET      | `/products?search=&per_page=&page=` | `edit_posts`       | 商品検索                                                                |
| GET      | `/products/{id}`                    | `edit_post` (id)   | 商品取得                                                                |
| PATCH    | `/products/{id}`                    | `edit_post` (id)   | 商品更新                                                                |
| DELETE   | `/products/{id}`                    | `delete_post` (id) | 商品削除                                                                |
| GET      | `/settings`                         | `manage_options`   | 一般設定取得                                                            |
| PUT      | `/settings`                         | `manage_options`   | 一般設定更新                                                            |
| GET      | `/platforms`                        | `manage_options`   | プラットフォーム一覧取得                                                |
| PUT      | `/platforms`                        | `manage_options`   | プラットフォーム一括更新                                                |
| GET      | `/accounts/{code}/credentials`      | `manage_options`   | アカウント単位の認証情報取得 (マスク)                                    |
| PUT      | `/accounts/{code}/credentials`      | `manage_options`   | アカウント単位の認証情報保存                                             |
| DELETE   | `/accounts/{code}/credentials`      | `manage_options`   | アカウント単位の認証情報削除                                             |
| POST     | `/providers/{code}/test-connection` | `manage_options`   | provider 単位の接続テスト（保存前の入力値でテスト）                       |

### 認証

WordPress Application Passwords を推奨。

```bash
curl -u 'username:xxxx xxxx xxxx xxxx xxxx xxxx' \
     -X POST https://example.com/wp-json/affilicard/v1/products \
     -H 'Content-Type: application/json' \
     -d '{
       "title": "サンプル商品",
       "product_type": "ebook",
       "stock_status": "available",
       "extras": [
         { "key": "author",    "label": "著者",   "value": "山田太郎" },
         { "key": "publisher", "label": "出版社", "value": "サンプル社" }
       ],
       "listings": [
         {
           "platform": "dmm-books",
           "enabled": true,
           "auto_update": true,
           "external_id": "56869",
           "regular_url":   "https://book.dmm.com/product/56869/",
           "affiliate_url": "https://al.dmm.com/?lurl=...",
           "price": "600",
           "list_price": "1000",
           "badge": "40%OFF"
         }
       ]
     }'
```

`auto_update`（既定 `true`）は **listing 単位の自動更新スイッチ**で、全プラットフォーム共通。`false` にすると定期実行の価格更新から外れる（同期の負荷を抑えたい listing に使う）。設定画面の「強制一括更新」は `false` の listing も更新する。自動取得そのものの可否はプラットフォームの Provider 側で決まるため、Provider が手動入力のプラットフォームでは `true` でも取得されない。

なお `update_mode`（既定 `auto`）は v3.2.x 以前の互換フィールドで、保存済みの値も判定に使われる。`manual` の listing は `auto_update` が `true` でも自動更新されない（`api` は `auto` の旧表記として扱う）。商品編集画面で「自動更新」トグルを操作すると `auto` へ正規化される。

### エラー応答（商品の作成・更新）

保存した内容が入らなかったときだけ、専用のコードを返す。

| HTTP | `code`                      | 意味                                                             | 呼び出し側の対応                       |
| ---- | --------------------------- | ---------------------------------------------------------------- | -------------------------------------- |
| 409  | `affilicard_listing_locked` | 同じ商品を別の処理が更新中で、購入リンクを**書かずに見送った**    | そのままやり直せば通る（待ち時間 10 秒）|
| 500  | `affilicard_save_failed`    | 書いたのに**入らなかった**フィールドがある、または保存自体に失敗した | 原因を取り除くまで直らない（下記）    |

```json
{
	"code": "affilicard_listing_locked",
	"message": "ほかの処理がこの商品の購入リンクを更新中のため、…",
	"id": 123,
	"unsaved_fields": [ "listings" ]
}
```

**`unsaved_fields` は「入らなかったと分かっているフィールド」である。** 本プラグインは
投稿行（`title` / `content` / `status`）→ 購入リンク以外のメタ → `listings` の順に書き、
**書いたメタは読み直して確かめる**（`update_post_meta()` の戻り値は「入ったかどうか」を
表さない——ほかのプラグインが `update_post_metadata` フィルタで短絡すると、1 バイトも
書かずに成功を返す）。**409 / 500 が返る時点で要求の大半は既に保存されている**ので、
やり直しは全項目の送り直しではなく、**ここに載ったフィールドだけを送れば足りる**
（全項目を送り直すと、同時に入った別経路の編集を巻き戻す）。分岐はフィールド名で
行うこと——`message` の文言は翻訳で変わる。

値に出てくるフィールド名は `product_type` / `stock_status` / `extras` / `release_date` /
`listings` のいずれか。

**ただし「ここに載らない＝保存された」とは読めない。** 読み直して確かめているのは
**要求が実際に運んでくるメタ**（上記 5 つ）だけで、`mask_blur` / `mask_r18` /
`mask_label` / `schema_version` と投稿行の `title` / `content` / `status` は
確かめていない。前者はこの API から設定できず（書かれるのは既存値か既定値なので、
潰されても要求は失われない）、後者は投稿 API の戻り値しか見ていない。
この配列は**確実に送り直すべきものの一覧**であって、保存された範囲の裏返しではない。

**`unsaved_fields` が無い 500 は「1 つも保存されていない」**。投稿行そのものを作れなかった
（作成）／更新できなかった（更新）ときで、商品は元のままである。`id` の有無が「商品ができたか
否か」を表すのと同じように、`unsaved_fields` の有無が「部分保存かどうか」を表す。

**`id` は「サーバが実在を知っている商品」の投稿 ID である。** 作成（`POST /products`）でこれらが返るとき、**商品そのものは既に作られている**——本プラグインは投稿行を作ってから購入リンクを書くため——ので、`id` を無視して `POST` をやり直すと**同じ商品が増える**。やり直しは `PATCH /products/{id}` で行うこと。

**`id` が無い 500 は 1 つだけ**——作成で投稿行そのものを作れなかったときで、このときは商品が 1 件も無い。つまり **`id` の有無がそのまま「`PATCH` で直せるか／`POST` し直すか」を表す**。更新（`PATCH /products/{id}`）は商品が実在するので常に `id` を返す（呼び出し側は既に知っているが、応答の形をメソッドで変えないため）。

`500` の原因は商品のメタ保存に介入する別プラグイン、壊れた meta 行、DB の書き込み失敗など。時間を置いても解消しないため、自動リトライの対象にしないこと。

### 一括作成（bulk）

複数商品を 1 リクエストで投入する（**1 リクエスト最大 100 件**）。1 件の検証エラーは全体を止めず、各アイテムの結果を返す（部分成功）。上限超過時は何も保存せず `400`（`affilicard_bulk_too_many`）を返す。

```bash
curl -u 'username:xxxx xxxx xxxx xxxx xxxx xxxx' \
     -X POST https://example.com/wp-json/affilicard/v1/products/bulk \
     -H 'Content-Type: application/json' \
     -d '{
       "products": [
         { "title": "作品A", "product_type": "vod",
           "extras": [{ "key": "director", "label": "監督", "value": "山田太郎" }],
           "listings": [{ "platform": "u-next", "regular_url": "https://www.video.unext.jp/title/SID0000000", "affiliate_url": "https://example.com/a" }] },
         { "title": "作品B", "product_type": "ebook" }
       ]
     }'
```

レスポンス（HTTP 207 Multi-Status）:

```json
{
	"results": [
		{ "index": 0, "status": "created", "id": 123 },
		{ "index": 1, "status": "created", "id": 124 }
	],
	"created": 2,
	"failed": 0
}
```

失敗したアイテムは `{ "index": N, "status": "error", "message": "..." }` を返す。保存した内容が入らなかった場合は `code`（`affilicard_listing_locked` / `affilicard_save_failed`）と、**作成されてしまった商品の `id`**、**入らなかったフィールドの `unsaved_fields`** が加わる（意味は上の「エラー応答（商品の作成・更新）」と同じ——item ごとの報告でも形は変えない）。

```json
{
	"index": 0,
	"status": "error",
	"code": "affilicard_listing_locked",
	"message": "ほかの処理がこの商品の購入リンクを更新中のため、…",
	"id": 123,
	"unsaved_fields": [ "listings" ]
}
```

この `id` を無視してアイテムを積み直すと、同じ商品が 1 回ごとに増える。積み直しではなく `PATCH /products/{id}` に、`unsaved_fields` が名指ししたフィールドだけを載せて続きをやり直すこと。

### Hybrid extras 形式

```json
[
	{ "key": "author", "label": "著者", "value": "..." },
	{ "key": "publisher", "label": "出版社", "value": "..." },
	{ "label": "ラベル", "value": "値" }
]
```

- `key` を含む行は ProductType の `extrasSchema()` 由来 (electronic book なら `author/publisher/isbn`)
- `key` なしの行はカスタム追加
- 未知の `key` が来た場合は無視 (label/value のみ保持)

## 商品タイプ・プラットフォーム拡張

### 新しい ProductType を追加

1. `src/Types/MyType.php` で `Affilicard\Types\AbstractProductType` を継承
2. `code()` / `label()` / `extrasSchema()` を実装（最低限この 3 つ）
3. `extrasSchema()` の各フィールドに `card` 区分を付与してカード表示を制御:
    - `'card' => 'header'`: 書誌ヘッダ（タイトル下）に昇格
    - `'card' => 'detail'`（既定）: カード詳細部に表示
    - `'card' => 'hidden'`: カード非表示（メタ情報のみ）
    - `'placeholder' => '…'`: 商品編集画面の入力欄に出す例（任意）
4. 画像プレースホルダ文言を変えるなら `cardMediaLabel()` を override
5. 購入リンクにタイプ固有の項目を使うなら `offerFields()` を override（今あるのは提供形態 `plan_label` だけ。既定は空で、動画配信が `array( 'plan_label' )` を返す）
6. 外部 API 連携があれば `extractExtrasFromProvider()` を実装（手動入力のみなら `return array();`）
7. `Plugin::buildProductTypeRegistry()` に `$registry->register(new MyType())` を追加

実装例は `src/Types/EbookType.php`（API provider 連携あり）と `src/Types/VodType.php`（手動入力のみ・監督/出演を header に昇格）を参照。VOD のように provider 連携が無い場合は `extractExtrasFromProvider()` を空配列で返すだけでよい。新しいプラットフォームを使う場合は `PlatformConfig::defaults()` に `applicableTypes` を新タイプの code にした `PlatformDefinition` を追加する（`src/Platform/PlatformConfig.php` の VOD platform 群を参照）。

**管理画面（React）にタイプを書く必要はない。** タイプの一覧・追加情報の入力欄・購入リンクの項目は PHP の定義（`ProductTypeUiList`）から `window.affilicardProductTypes` として渡され、商品編集画面のタイプの選択肢・設定の「デフォルト商品タイプ」・プラットフォーム設定のタブ名に使われる。

#### 既定の商品タイプ

設定 → 一般の「デフォルト商品タイプ」（`default_product_type`）は次の 2 か所で使う（`Affilicard\Types\DefaultProductType`）。

- **商品編集画面で新しく作る商品**: そのタイプで作られる
- **ストアの URL から自動で作る商品**（自動作成）: ストアの対象タイプ（`applicableTypes`）にこのタイプがあればそれを、無ければストアの対象タイプの先頭を使う（既定が「動画配信」のサイトで電子書籍ストアの商品を作ったとき、動画配信の商品にならないようにするため）

REST（`POST /affilicard/v1/products`）で `product_type` を省いたときの既定は、この設定に関係なく `generic` のまま。

商品編集画面のストアの選択肢は、商品タイプ向けのストアを先に、ほかのタイプ向けのストアを「（電子書籍 向け）」のように添えて後ろに並べる（選べなくはしない。カードもタイプでストアを絞らない）。

### 提供形態のラベル（見放題・レンタルなど）

購入リンク（offer）の `plan_label` に入れた文字列（例「見放題」「レンタル」「購入」）は、カードの価格欄にラベルとして出る。**提供形態は商品タイプ「動画配信」（`vod`）の商品だけが使う**（`ProductTypeInterface::offerFields()`）。ほかのタイプの商品では管理画面に入力欄が出ず、値が残っていてもカードには出ない。手入力の提供形態は価格の主張ではないため、**価格の鮮度に関係なく表示する**（手入力で価格を持たない VOD の購入リンクでも出る）。ただし **API が確かめた提供形態（`last_verified_at` を持つ購入リンク。Prime Video の自動取得）は、価格と同じく確かめてから TTL（24 時間）のあいだだけ出す**。価格に紐づく割引の `badge`（「40%OFF」など）は従来どおり、価格を表示できるときだけ出す。

### Prime Video の自動取得（Amazon Creators API）

Prime Video も Amazon Kindle と同じ Amazon Creators API（`amazon-creators`。認証情報・呼び出しの上限・10 件のまとめ取得は Amazon で共通）で自動取得できる。設定 → プラットフォームで Prime Video を「自動取得」に切り替える（既存のインストールにも、切り替えの候補を一度だけ補う。切り替えるかどうかは管理者が決める）。

応答の種類（`itemInfo.classifications` の `Video On Demand` / `Prime Video`）で動画と見分け、書籍とは別の作り方で購入リンクを埋める。Prime Video は 1 つの ASIN に価格が複数返り（購入・レンタル・画質違い）、どれが何かのラベルが付かないため:

| 応答 | 価格（`price`） | 最低価格の印（`price_from`） | 提供形態（`plan_label`） |
| --- | --- | --- | --- |
| ¥0 の出品がある（プライム会員の見放題） | 空 | 空 | 「見放題」 |
| 有料の価格だけ（2 種類以上） | いちばん安い価格 | `1`（カードで「¥400〜」） | 空 |
| 有料の価格が 1 種類 | その価格 | 空 | 空 |
| 価格が無い（配信停止 `UNAVAILABLE` など） | 空 | 空 | 空 |

**提供形態は取得のたびに上書きする**（見放題に入った・外れたを追う）。手入力の値は残らない。書籍（Kindle）は提供形態と最低価格の印を返さないので、手入力の値がそのまま残る。

代表でない ASIN（同じ作品の別の入口）は API が `ItemNotAccessible` を返し、取得できない。Prime Video の商品ページの ASIN ではなく、`searchItems`（`searchIndex: AmazonVideo`）が返す ASIN を使う。

### バージョン違い（通常版・特装版など）を並べる

同じ商品が通常版・特装版、字幕版・吹替版のように**別の商品ページ**で売られているときは、1 つの listing の購入リンク（offer）にそれぞれを入れ、`variant_label`（管理画面の「バージョン」）に名前を付ける。カードでは同じストアの中にバージョンごとの行が並ぶ（2 行目以降はストア名を省き、区切り線を点線にする）。

- 同じ `variant_label`（空欄どうしも同じ）の購入リンクは、従来どおり「優先順位つきの代わりのリンク」として扱い、表示順が先の 1 件だけを出す（設定「商品が見つからない購入リンクを飛ばして、次の購入リンクを表示する」（`fallback_on_terminal`）が有効なときだけ、恒久失敗した購入リンクを飛ばして次へ切り替わる）
- バージョンの並びは、表示順（`display_order`）で各バージョンが最初に現れた位置で決まる
- CTA には計測用に `data-affilicard-variant`（バージョン名）が付く
- **自動更新（価格の取得）もバージョンごとに 1 件ずつ**（v4.6.0。カードに並ぶものと同じ `OfferSelector::selectForRefresh()`）。1 回の更新で全バージョンを取り直し、まとめ取得できる Provider（Amazon）なら 10 件まで 1 リクエスト。それを超える分と、まとめ取得できない Provider（DMM・楽天）の 2 件目以降は、**呼び出しごとにレート制限の枠を取ってから**叩く（間隔は管理画面の上書きを含む有効間隔）
  - 1 件でも一時失敗したら全体を再試行する。全件が恒久失敗（該当なし）のときだけ give-up する。一部だけ恒久失敗なら、そのバージョンは価格を出さなくなり（行と購入ボタンは残る。代わりのリンクがあれば繰り上がる）、残りの更新は続く
  - 掃引は、どれか 1 つのバージョンでも古くなったら積む

### リンクテンプレート（作品 URL からアフィリエイトリンクを組み立てる）

プラットフォームに `linkTemplate`（組み立て方）と `linkHosts`（対象ドメイン）を設定すると、購入リンクに `affiliate_url` が無いとき、`regular_url`（作品・商品ページ）からアフィリエイトリンクを**表示時に**組み立てる。ASP を乗り換えても設定 1 箇所を直せば全カードに反映される。

CTA のリンク先は次の順で決まる:

1. `affiliate_url`（購入リンクごとの上書き。リンクごとに ID を発行する ASP 用）
2. `linkTemplate` で `regular_url` から組み立てた URL（`regular_url` のドメインが `linkHosts` に一致するときだけ）
3. `regular_url`

2 で組み立てた購入リンクはフォールバック扱いにしない（一覧の警告列・ダッシュボードの件数に出ない）。3 に落ちたときも、「アフィリエイトなし」のサービスならフォールバック扱いにしない（次節）。

| 差し込み口 | 置き換わる値 |
| --- | --- |
| `{url}` | `regular_url` そのまま |
| `{url_enc}` | `regular_url` を URL エンコードしたもの |
| `{sep}` | `regular_url` にクエリがあれば `&`、無ければ `?`。クエリが空か `&` で終わっていれば空 |

```text
https://example.com/redirect?id=XXXX&url={url_enc}   … リダイレクタで包む ASP
{url}{sep}tag=XXXX                                    … クエリを足す ASP
```

- `https://` か `{url}` で始まり、`{url}` か `{url_enc}` を含む形だけ有効（それ以外は保存時に空になる）
- `linkHosts` はサブドメインにも当たる（`hulu.jp` は `www.hulu.jp` にも一致）。空ならテンプレートを使わない
- 設定は管理画面（設定 → プラットフォーム）か `PUT /affilicard/v1/platforms`（`manage_options`）。トラッキング ID はサイトごとに違うため、既定値には入れていない

### アフィリエイトの無いサービス・入会ページ型のサービスを載せる

カードには、配信・販売していると確かめられたサービスを**アフィリエイトの有無に関係なく**載せる（読者に伝えたいのは「どこで観られるか・買えるか」のため）。カードの見た目はどのサービスも同じで、違うのは内部の扱いだけ。

#### アフィリエイトの無いサービス（Netflix など）

プラットフォームの設定「アフィリエイトなし」（`affiliate: false`。管理画面の 設定 → プラットフォーム、または `PUT /affilicard/v1/platforms`）をオンにし、購入リンクの `regular_url` に作品ページを入れる。

- 作品ページへのリンクをフォールバックとして警告しない（一覧の警告列・ダッシュボードの件数・商品編集画面）
- CTA・テキストリンクの `rel` に `sponsored` を付けない（`nofollow noopener`）
- 既定（新規インストール時）では Netflix が「アフィリエイトなし」。この設定より前に保存したプラットフォームは「アフィリエイトあり」として扱う（v4.2.0 より前の既定で入った Netflix などは、設定で「アフィリエイトなし」をオンにする）
- 「アフィリエイトなし」でも、`affiliate_url` を入れた購入リンクと、リンクテンプレートで組み立てたリンクはアフィリエイトリンク（`sponsored` あり）として扱う。オンにするサービスでは、ふつうはリンクテンプレートを空にしておく

#### 入会ページにしかアフィリエイトリンクを作れないサービス（Disney+・ABEMA・dアニメストア・WOWOWオンデマンド など）

プラットフォームの設定は変えずに（「アフィリエイトあり」のまま）、購入リンクを次のように入れる。

- `regular_url`: 作品ページ
- `affiliate_url`: 入会ページのアフィリエイトリンク（CTA のリンク先になる）

ASP が作品単位のリンクに対応したら、プラットフォームにリンクテンプレートを設定し、作品ごとの `affiliate_url` を空にする（作品ページからアフィリエイトリンクを組み立てるようになる）。

#### リンクの種類と計測

CTA のリンク先がどこから来たかで、`rel` と計測用の `data-affilicard-link` が決まる（判定は `Pricing\OfferUrl::linkKind()` 1 箇所。カードの CTA と本文のテキストリンクに付く）。

| `data-affilicard-link` | リンク先 | `rel` | 管理画面の警告 |
| --- | --- | --- | --- |
| `affiliate` | `affiliate_url` か、リンクテンプレートで組み立てた URL | `nofollow sponsored noopener` | なし |
| `direct` | 「アフィリエイトなし」のサービスの `regular_url` | `nofollow noopener` | なし |
| `fallback` | 「アフィリエイトあり」のサービスの `regular_url`（アフィリエイトリンクの入れ忘れ） | `nofollow noopener` | フォールバックとして警告 |

「アフィリエイトなし」のサービスでも、`affiliate_url` を入れた購入リンクは `affiliate` になる（設定より実際のリンク先を優先）。

### カードに注意文を添える（規約が求める「○年○月時点」など）

サービスの規約が、載せた記事に決まった文を求めることがある（例: U-NEXT のアフィリエイトガイドラインの「本ページの情報は○○年○月時点のものです。最新の配信状況はU-NEXTサイトにてご確認ください。」）。プラットフォームの設定「カードの注意文」（`cardNote`。管理画面の 設定 → プラットフォーム、または `PUT /affilicard/v1/platforms`）に文を入れると、そのプラットフォームの購入リンクをカードに出すときだけ、カードの下の注記に 1 行添える。

- `{date}` は購入リンクの**確認日**（`confirmed_on`）の年月（例「2026年12月」）に置き換わる。1 枚のカードに同じプラットフォームの購入リンクが複数出ていれば、そのカードの中でいちばん古い確認日を使う（カードごとに決める）
- 確認日は、運用者がその購入リンクを確かめた日（`Y-m-d`）。空のまま保存すると、新しい購入リンクと URL（`regular_url`・`affiliate_url`）を変えた購入リンクには保存した日（サイトのタイムゾーン）が入り、それ以外は前の値を引き継ぐ。確認日を変えずに URL だけ変えた保存でも保存した日になる（商品編集画面は URL を変えるとその購入リンクの確認日を空にする。API で送るときも、URL を変えたら確認日を送らないか新しい日付にする）。商品編集画面の「今日確かめた」（ブラウザの日付）でも入れられる。価格の取得では変わらない（取得は配信を確かめたことにならない）。自動作成した購入リンクには作った日が入る
- 確認日の無い購入リンク（この項目を足す前に作ったもの）は、商品の更新日を代わりに使う。更新日は確かめていない編集（誤字の直しなど）でも新しくなるので、規約の文に使うプラットフォームでは、購入リンクに確認日を入れておく。どちらも無い購入リンクがあれば `{date}` を含む注意文は出さない
- カードに出していない購入リンク（無効・ブロックで隠したもの）と、販売中でない商品（在庫切れ・取扱終了）には出さない。同じ文は 1 回だけ出す
- カード以外（本文のテキストリンク）には出さない。規約が文を求めるサービスのテキストリンクを置く記事では、本文に書くかカードも置く
- 新規インストールでは U-NEXT に上の文が既定で入る。既に有効化済みのサイトは、設定で入れる

### 作品ページが無くなった購入リンクを外す（リンクの生存確認）

手入力の購入リンクは、配信が終わってもそのまま残る。一般設定「リンクの生存確認」（`link_check_enabled`。既定はオフ）をオンにすると、作品ページ（`regular_url`）が今もあるかを定期的に確かめ、無くなったものをカードに出さない。

1. 設定 → プラットフォームで、確かめたいサービスの「確認の方法」を「ページが 404・410 なら無いとみなす」（`linkCheck: http_status`）にし、「対象ドメイン」（`linkHosts`）にサービスのドメインを入れる
2. 設定 → 一般で「リンクの生存確認」をオンにし、間隔（既定 7 日）を選ぶ

決まりごと:

- **開くのは作品ページだけで、アフィリエイトの URL は開かない。** ASP の中継 URL を開くと、計測上は自分のクリックになる（多くの ASP が規約で禁じる自己クリック）。作品ページもホストが `linkHosts` に一致するものだけを開き、転送も同じドメインの中だけ追う
- 対象は、API で価格を取らないプラットフォームの、自動更新がオンの購入リンク。API で取るものは、取得の「該当なし」で既に外せる（設定「商品が見つからない購入リンクを飛ばす」）
- 2 回続けて 404・410 なら外す（`link_status: gone`）。1 回だけなら 1 日後に確かめ直す。ページが戻れば次の確認で元に戻る。403・429・5xx・通信の失敗は結果を変えない（次の確認まで間隔を空ける）
- 結果を書くのは確認だけ。商品の保存（管理画面・REST）で送られた値は使わない。作品ページの URL を直すと結果は白紙に戻る
- 外した購入リンクは、商品編集画面の「表示に戻す」で戻せる。設定をオフにしたり「確認の方法」を「確認しない」に戻したりしても、外した購入リンクは外れたまま
- WP-Cron で 1 時間ごとに、1 回 20 件まで確かめる。User-Agent は `affilicard-link-check/<版> (+<サイトの URL>)`
- 無い作品にも 200 を返すサービス（ページをブラウザで描くもの）は、この方法では見分けられない。「確認の方法」は「確認しない」のままにする
- **robots.txt で禁止されたページは開かない。** 作品ページを開く前にそのサイトの robots.txt を読み（ホストごとに 1 日キャッシュ）、禁止されていれば「確かめられなかった」として結果を変えない（転送の先も同じ）。`User-agent: affilicard-link-check` 宛ての指定があればそれに、無ければ `*` 宛てに従う（RFC 9309）。robots.txt が無ければ制限なし、読めなければ全部禁止とみなす
- 2026-12-10 時点で、Hulu・Disney+・Netflix は robots.txt で検索エンジンなど以外のアクセスを断っているため、確認の方法を選んでも作品ページは開かない（既定はどのサービスも「確認しない」）
- サービスの利用規約で自動のアクセスを禁じているときは使わない。robots.txt で許されていても、確かめる前に規約を見ておく

### Account / Provider を追加する

1. `src/Account/<Name>Account.php` に `AccountInterface`（`code`/`label`/`credentialsSchema`）を実装し、
   `Plugin::buildAccountRegistry()` に register する。
2. `src/Provider/<Name>/<Name>Provider.php` に `ProviderInterface`（`code`/`label`/`isAutomatic`/
   `accountCode`/`fetch`/`testConnection`）を実装し、`Plugin::buildProviderRegistry()` に register する。

3. 1 リクエストで複数商品を取れる API なら、`BatchFetchingProvider`（`maxBatchSize`/`prefetch`/
   `hasPrefetched`/`clearPrefetched`）も実装する。バッチ更新ジョブがレート枠 1 つで最大
   `maxBatchSize` 件をまとめて取得し、ジョブのバッチサイズも同じ倍率で増える（例: `AmazonProvider`）。

設定画面のアカウント認証フィールド・provider ドロップダウンは、`AccountUiList`/`ProviderUiList` →
`wp_add_inline_script` → `accounts.js`/`providers.js` で **自動生成**される（管理画面 JS の改修は不要）。

## 開発

```bash
composer install
npm install --legacy-peer-deps

# テスト
composer test          # PHPUnit 9.6 + WP_Mock
npm run test:js        # Jest (wp-scripts)

# Lint
composer lint
npm run lint:js

# ビルド (build/ 配下に bundle 出力)
npm run build
```

WP Playground でのプレビューは PR ごとに自動で払い出されます。PR で `composer install` + `npm run build` を実行してビルド済みプラグイン zip を生成し (`.github/workflows/pr-preview-build.yml`)、その zip を Playground にインストールする Preview ボタンを PR のコメントに投稿します (`.github/workflows/pr-preview-publish.yml`)。これにより React/Block を含むビルド成果物も Playground 上で動作確認できます（`build/` は git 管理せず CI でビルド）。

## ライセンス

MIT
