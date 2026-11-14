# WP Access Ranking 設計仕様書（WordPress 完結版・v2.0.0）

WordPress 記事の **アクセスランキング**を、GA4(Google Analytics 4)のデータと
WordPress の記事データ(著者・投稿日・カテゴリ)を突き合わせて、**執筆者向けに**管理画面で見せる機能。
記事名・カテゴリ名のクリックで、流入元(GA4)と検索ワード(Google Search Console)のドリルダウンも表示する。

**WordPress プラグインだけで完結**させる構成(外部のインフラは使わない)。GA4 Data API と Search Console API は PHP から直接叩き、
突き合わせ・集計・キャッシュ・CSV 生成もすべてプラグイン内で行う。
複数サイトで再利用できるよう、サイト固有の値はすべてプラグイン設定で外出しする。

> 本書は v0.x の初版設計をもとに、実装で確定した内容(v2.0.0 時点)へ更新している。版ごとの変更点は「16. 改訂履歴」と [`CHANGELOG.md`](CHANGELOG.md) を参照。

---

## 1. 目的と要件

### 見せたいランキング(5種)
1. **全体ランキング** — 全記事を PV 降順。表示列は **順位 / 公開日 / 投稿者 / 記事名 / URL / PV**。
2. **投稿者別 PV ランキング** — pagePath→投稿者で突き合わせ、投稿者ごとに PV を合算して降順。表示列は **順位 / 投稿者 / 記事数 / 合計PV**。
3. **投稿者別 記事数ランキング** — 選択範囲内に **投稿された** 記事本数を投稿者別にカウント(WP データのみ、GA4 不要)。
4. **自分の記事** — ログイン中のユーザーが書いた記事だけを PV 降順(列は全体と同じ)。
5. **カテゴリ別 PV 集計** — pagePath→記事→カテゴリで突き合わせ、カテゴリごとに PV を合算して降順。
   1 記事が複数カテゴリに属する場合は **各カテゴリに全 PV を計上**(重複計上)。合計が実 PV と一致しない旨を画面に注記する。

**表記の統一**: UI・CSV・見出しの投稿者を指す語は **「投稿者」** に統一する(「著者」「寄稿者」の表記ゆれを排除)。内部データキー `author` は API 契約として維持し、表示ラベルのみ統一する。

**順位付け(同着対応)**: ランキングの順位は **標準競技順位(1, 2, 2, 4 …)** で振る。順位基準の値(PV タブは PV、記事数タブは記事数)が同値なら同順位とし、次は件数分飛ばす。画面テーブルと CSV の両方に適用する。

**集計サマリー(表の上)**: 全体 / 自分の記事タブでは、表の上に **総PV数** と **発信記事数** をカード型で表示する。
- 総PV数 = 選択範囲内に閲覧された、記事にマッチした PV の合計。
- 発信記事数 = 選択範囲内に **公開された** 記事数(**定義B**)。
- ビジュアル: ラベル(小・グレー)＋数値(大・色付き。総PV=青 / 発信記事数=緑)のカード、左にアクセントボーダー。

### CSV ダウンロード
- **画面に表示している内容(選択中のタブ・期間・検索/カテゴリの絞り込み・ソート順)をそのまま全件書き出す**。ブラウザ側(JS)で生成する。
- 対象は全 5 タブ。権限は **管理者(`manage_options`)のみ**。ただし **「自分の記事」タブに限り寄稿者以上(`edit_posts`)も可**(本人の記事に限定されるため他人のデータは取れない)。REST 側の `permission_callback` でも同じ境界を強制する。
- カラム:
  - 全体 / 自分の記事 … `順位,公開日,投稿者,記事名,URL,PV`
  - 投稿者別PV … `順位,投稿者,記事数,合計PV`
  - 投稿者別記事数 … `順位,投稿者,記事数`
  - カテゴリ別PV … `順位,カテゴリ,記事数,PV`
- 順位は画面と同じ **同着対応(標準競技順位)**。絞り込み・ソートしても各行の順位は全体順位を保持する。
- 文字コードは Excel で文字化けしないよう **UTF-8 BOM 付き**。ファイル名は `種別_開始日-終了日.csv`。
- (サーバー側 `/export.csv` も残してあり、`WAR_CSV` が同じ列順で生成する。画面のボタンはクライアント生成を使う。)

### 管理画面ダッシュボードウィジェット（ログイン後トップ）
- wp-admin ダッシュボード(`wp_add_dashboard_widget`)に「アクセスランキング」ウィジェットを追加。
- 中身はログインユーザーのロールで出し分け:
  - **全ロール共通で「自分の記事」ランキング**(自分が書いた記事の PV 上位)を表示。
  - 加えて **全員に「全体ランキング」** も表示(＝自分の記事＋全体の 2 ブロック構成)。
- **既定: 過去30日・上位5件**(自分/全体それぞれ)。
- **個人オーバーライド**: 各ユーザーがウィジェットの設定(歯車)から **期間・件数を自分用に変更可能**
  (`get_user_meta`/`update_user_meta` に保存。未設定ならサイト既定値)。寄稿者を含む全ログインユーザーが対象。
  - 期間はプリセット選択(例: 7日/30日/90日)、件数は 5〜20 のプリセット。自由入力の日付ピッカーは置かない(GA4負荷抑制)。
- データ源は**キャッシュ優先**。詳細は「もっと見る」リンクで専用ランキングページへ誘導。

### 共通要件
- **任意の日付範囲**(開始日・終了日)を画面から自由に指定して表示できる。
- → 事前日次集計(固定期間)では任意範囲に対応できないため、**表示時にその範囲で GA4 をオンデマンド集計**する。
- 同一範囲の再表示が高速になるよう、**WordPress Transients API** で短期キャッシュを持つ。
- **クイック範囲(かんたん選択)**: **今日** / **昨日** / 過去7日 / 過去30日 / 今月 / 先月 / 今年 / 去年。クリックで即時に再取得する。
  - 「すべて(全期間)」ボタンは **採用しない**。GA4 は取得期間が長いほどデータ量が増え、取得できる期間もプロパティのデータ保持設定に依存する。長期間は手動の日付指定で、設定の「範囲上限日数」(既定 4000 日・0 で無制限)まで指定できる。
  - 長期間でもサーバーの時間/メモリ上限に当たりにくいよう、GA4 の取得は分割(ページング)して逐次集計する(v1.9.0・「13.2」参照)。
  - 「今日」「昨日」は GA4 のデータが確定しておらず少なめに出ることがあり、GSC(検索ワード)は 2〜3 日遅れのため空になる。日付はブラウザのローカル日付で計算する。
- **期間指定(手動)**: 開始日・終了日を入力し「この期間で表示」ボタンで反映する。かんたん選択・タブ切替は自動反映だが、手動の日付入力はこのボタンで確定する。

### 期間軸の定義(重要)
- **PV 系(1,2,4,5)** は「選択範囲内に **閲覧された** PV」。GA4 の dateRange で絞る。
- **記事数(3)** は「選択範囲内に **投稿された** 記事本数」。WP の投稿日(`post_date`)で絞る。
- 2 つは軸が異なる(閲覧 vs 投稿)が、同じ日付ピッカーの範囲を両者に適用する。

---

## 2. アーキテクチャ（WordPress 完結）

```
┌──────────────────────────────────────────────────────────────┐
│ WordPress サイト（プラグイン WP Access Ranking 単体で完結）        │
│                                                                │
│  管理画面「アクセスランキング」ページ（JS + REST）                   │
│   ├ 日付範囲ピッカー(開始/終了) + クイック範囲(今日/昨日/7日/30日/今月/先月/今年/去年)│
│   ├ タブ: 全体 / 投稿者別PV / 投稿者別記事数 / カテゴリ別PV / 自分の記事 │
│   ├ 表示ソート / 検索 / カテゴリ階層フィルタ / ページ送り               │
│   ├ 記事名・カテゴリ名クリック → 流入元(GA4)・検索ワード(GSC)のポップアップ│
│   └ [CSVダウンロード] ボタン(表示中の内容をブラウザ側で生成)            │
│            │ fetch (X-WP-Nonce)                                 │
│            ▼                                                    │
│  プラグイン REST ハンドラ (/war/v1/*)                             │
│   - nonce 検証 + 権限チェック(閲覧・ドリルダウンは寄稿者以上 / 設定は管理者)│
│            │                                                    │
│            ▼                                                    │
│  集計サービス(PHP)                                               │
│   1. Transient キャッシュ参照(キー= type+start+end のハッシュ)      │
│   2. 未ヒット → GA4 クライアント(PHP)で runReport                  │
│        ・サービスアカウント鍵で JWT 署名 → OAuth2 アクセストークン    │
│        ・Data API v1beta :runReport を wp_remote_post で呼ぶ       │
│          (長期間は offset/limit で分割取得し [pagePath=>PV] へ逐次合算) │
│        ・検索ワードは GSC の searchAnalytics.query(記事ごと/カテゴリは合算)│
│        ・依存ライブラリ不要(素の JWT + REST。openssl 拡張のみ使用)   │
│   3. WP DB から slug→{著者,投稿日,タイトル,カテゴリ[]} マップを生成   │
│      (WP_Query / get_posts。記事数は post_date で範囲フィルタ)      │
│   4. pagePath をスラッグ化して突き合わせ、type 別に 5 種を集計       │
│   5. Transient に TTL 付き保存(当日含む=短/過去閉区間=長)           │
│      → JSON を画面へ返す / 流入元は WAR_Source で参照元を正規化し    │
│        チャネル別(AI 流入を含む)に 2 段へ畳む                        │
│            │                                                    │
│            ▼                                                    │
│  鍵の保管: wp_options(autoload=no) に簡易暗号化して保存            │
│   - 管理画面でサービスアカウント JSON を貼り付け                     │
│   - AUTH_KEY/AUTH_SALT 由来のキーで openssl 暗号化して格納          │
└───────────────────────────────┬──────────────────────────────┘
                                 │ HTTPS(サーバー間)
                                 ▼
          [Google Analytics Data API v1beta]  [Search Console API v3]
            GA4 プロパティに対し runReport      検索ワード(任意・設定で有効化)
```

- 外部に出るのは **GA4 Data API と Search Console API への HTTPS 呼び出しのみ**。どちらも無料(クォータ制)で、外部のインフラや課金サービスは使わない。
- 認証は共通クラス `WAR_Google_Auth`(JWT 署名 → OAuth2 トークン交換)が担い、scope(GA4=`analytics.readonly` / GSC=`webmasters.readonly`)ごとにトークンをキャッシュする。1 つのサービスアカウント鍵を両 API で共用できる。
- 著者・カテゴリの突き合わせは WP DB の事実をそのまま使う(GA4 は PV の事実のみ)。

### なぜ依存ライブラリ不要の素 JWT 方式か
- Google 公式 PHP SDK(`google/analytics-data`)は Composer 前提で、レンタルサーバー等では導入が難しい。
- サービスアカウント認証は「JWT を鍵で署名 → トークンエンドポイントでアクセストークンに交換 →
  Bearer で Data API を叩く」だけで成立する。PHP 標準の `openssl_sign` と `wp_remote_post` で実装でき、
  **Composer 不要**。プラグインを zip で入れるだけで動く(他サイト展開に有利)。

### なぜオンデマンド + Transient キャッシュか
- 要件「任意範囲」は固定日次集計では不可能 → 表示時にその範囲で GA4 集計。
- 毎回 GA4 を叩くとクォータ・レイテンシが問題 → **範囲単位で Transient キャッシュ**。
- 当日データは変動するため、**終了日が今日を含む範囲は TTL 短め(既定 1h)**、過去で閉じた範囲は長め(既定 24h)。

---

## 3. REST API 仕様（すべてプラグイン内）

名前空間 `war/v1`。全エンドポイントで `X-WP-Nonce`(`wp_rest` nonce)を検証。

- `GET /war/v1/ranking?type=&start=&end=&limit=`
  - `type`: `overall|author_pv|author_posts|category_pv|mine`
  - `start`/`end`: `YYYY-MM-DD`、`limit`: 既定 50(画面は `limit=4000` で一括取得し、ページ送り・絞り込み・ソートはクライアント側で行う)。
  - 期間は設定の「範囲上限日数」(既定 4000・0 で無制限)を超えると 400。
  - 権限: **全 type とも `edit_posts`(寄稿者以上)**。全タブを執筆者ロール全員に開放する(方針変更後)。
  - レスポンス(type により items が変わる。overall/mine は表の上に出す `summary` を含む):
    ```jsonc
    // overall / mine
    {"type":"overall","start":"...","end":"...","cached":false,
     "summary":{"total_pv":12345,"posts":42},
     "items":[{"slug":"...","title":"...","author":"山田","posted":"2026-10-01","url":"https://.../slug/","pv":1234}, ...]}
    // author_pv (表示列順は 順位/投稿者/記事数/合計PV)
    {"type":"author_pv", ..., "items":[{"author_id":3,"author":"山田","pv":5678,"posts":12}, ...]}
    // author_posts
    {"type":"author_posts", ..., "items":[{"author_id":3,"author":"山田","posts":9}, ...]}
    // category_pv (複数カテゴリは重複計上)
    {"type":"category_pv", ..., "overlap":true,
     "items":[{"category":"WordPress","pv":4321,"posts":15}, ...]}
    ```
  - 順位はレスポンスに含めず、同着対応(標準競技順位)でクライアント(画面)/CSV 側が付与する。
- `GET /war/v1/export.csv?kind=&start=&end=`  — サーバー側で CSV を生成して返す。
  - `kind`: `overall` | `author_pv` | `author_posts` | `category_pv` | `mine`。`start`/`end` は `/ranking` と同じ。
  - 権限: **`kind=mine` のみ `edit_posts`(寄稿者以上・本人の記事に限定)、それ以外は `manage_options`(管理者)**。
  - PHP で **UTF-8 BOM 付き CSV** を生成、`Content-Type: text/csv` + `Content-Disposition: attachment`。
  - カラム(順位は同着対応で付与):
    - `overall` / `mine` … `順位,公開日,投稿者,記事名,URL,PV`
    - `author_pv` … `順位,投稿者,記事数,合計PV`
    - `author_posts` … `順位,投稿者,記事数`
    - `category_pv` … `順位,カテゴリ,記事数,PV`
  - ※ 画面の「CSV ダウンロード」ボタンは、表示中の内容(絞り込み・ソート順を含む)をブラウザ側で生成する。本ルートはサーバー側の同等出力。
- `GET /war/v1/dashboard?scope=`  — ダッシュボードウィジェット用。ログインユーザー全員。
  - `scope`: `mine` | `overall`。ユーザー個人設定(期間・件数, user_meta)またはサイト既定で集計。
  - キャッシュ優先で読む。レスポンスは `/ranking` と同形。
- ドリルダウン(権限はすべて `edit_posts`。`start`/`end` は `/ranking` と同じ):
  - `GET /war/v1/source?path=` … 記事 1 本の流入元(GA4)。`path` は先頭 `/` の pagePath。
    レスポンス: `channels:[{channel,sessions,views,sources:[{label,sessions,views}]}]`、`total_sessions`、`total_views`、`cached`。
  - `GET /war/v1/searchterms?url=` … 記事 1 本の検索ワード(GSC)。`url` は記事のフル URL。
    レスポンス: `queries:[{query,clicks,impressions,ctr,position}]`(クリック降順・上位 50)、`cached`。
  - `GET /war/v1/source-category?cat=` / `GET /war/v1/searchterms-category?cat=` … カテゴリ配下の記事をまとめた同等の集計。
    追加フィールド: `post_count`(配下の記事数)、`capped`(上限で打ち切ったか)、検索ワードは `gsc_page_limit`(合算対象の記事上限=20)。
  - 検索ワード系は GSC 機能が OFF、または siteUrl・鍵が未設定なら `409`。GA4/GSC の日次呼び出し上限超過は `429`。結果は Transient でキャッシュ(`war_src_` / `war_gsc_` 接頭辞 + `WAR_VERSION`)。
- `GET /war/v1/diag`（管理者のみ）: 疎通テスト。GA4(トークン取得 → 1 日分の runReport)の成否を返し、GSC 連携が有効なときは GSC(`diag_probe()`)の成否も `gsc_ok`/`gsc_message` で返す。

---

## 4. GA4 呼び出し（PHP・依存なし）

`class-war-ga4.php` が担当。

1. **アクセストークン取得**(キャッシュ: Transient 55 分)
   - サービスアカウント JSON から `client_email` / `private_key` を取り出す。
   - JWT ヘッダ `{"alg":"RS256","typ":"JWT"}` + クレーム(`iss`=client_email, `scope`=`https://www.googleapis.com/auth/analytics.readonly`, `aud`=トークンURL, `iat`/`exp`)を base64url。
   - `openssl_sign(..., OPENSSL_ALGO_SHA256)` で署名。
   - `https://oauth2.googleapis.com/token` に `grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer` で POST → `access_token`。
2. **runReport**
   - `POST https://analyticsdata.googleapis.com/v1beta/properties/<ID>:runReport`
   - body: `{"dateRanges":[{"startDate":start,"endDate":end}], "dimensions":[{"name":"pagePath"}], "metrics":[{"name":"screenPageViews"}], "limit": 100000}`
   - `Authorization: Bearer <token>` + `wp_remote_post`(タイムアウト 20s)。
3. 戻り値を `[pagePath => pv]` に整形して返す。
- 例外・エラー(401/権限不足/プロパティ誤り)は意味のあるメッセージで上位へ。

---

## 5. 突き合わせ(pagePath → 記事 → 著者/カテゴリ)

- GA4 の `pagePath` は `/英語スラッグ/`。正規化: 前後の `/` を落とし、`?`以降とアンカーを除去 → **スラッグ単体**。
- WP 側は `get_posts`/`WP_Query` で公開記事を取得し、`post_name`(スラッグ)をキーに
  `{author_id, author(表示名), title, posted(post_date), categories[]}` のマップを作る。
- **カテゴリ**は `get_the_category($post_id)` で付与された全カテゴリ名を `categories[]` に。重複計上方式。
- pagePath→slug 変換の正規表現を **設定でパラメータ化**(既定: 末尾セグメントをスラッグ)。
- マップに無い pagePath(トップ・カテゴリ・固定ページ)は**常に除外**(v0.5.1 で「(不明)保持」設定を廃止)。

---

## 6. WordPress 画面・権限

- 管理メニューに「アクセスランキング」ページを追加。
- 日付ピッカー(開始/終了) + クイック範囲(今日/昨日/過去7日/30日/今月/先月/今年/去年)。コントロールは「かんたん選択」「期間を指定」の2グループに縦積みで分離。
- タブ: 全体 / 投稿者別PV / 投稿者別記事数 / カテゴリ別PV / 自分の記事。
- 全体 / 自分の記事タブは表の上に **サマリーカード(総PV数・発信記事数)**、表の下に **キャッシュ状態表示(「（キャッシュ）」)** を置く。絞り込み(検索・カテゴリ・公開期間)に連動してカードの数字も再計算される(v1.8.0)。
- 列ヘッダのクリックで表示ソート(v1.4.0〜)。記事名・カテゴリ名のクリックで流入元・検索ワードのポップアップ(v1.1.0〜)。
- ページ下部の **CSVダウンロード** ボタンは、表示中の内容(タブ・期間・絞り込み・ソート順)を書き出す。管理者は全タブ、寄稿者以上は「自分の記事」タブのみ。
- **ダッシュボードウィジェット**(ログイン後トップ): 「自分の記事」+「全体」の2ブロック、既定 過去30日・上位5件、
  各ユーザーが歯車で期間・件数を個人変更可(プリセット)。「もっと見る」で専用ページへ(リンクは `edit_others_posts` を持つユーザーにのみ表示)。

### 権限ポリシー(方針変更の経緯込み)

当初は「全体・投稿者別・カテゴリ別は編集者以上(`edit_others_posts`)、自分の記事のみ全員」という設計だったが、
**執筆者(寄稿者を含む)全員にランキング閲覧を開放する**方針に変更した。最終的な権限は次のとおり。

| 対象 | 権限(capability) | 備考 |
|------|------------------|------|
| 「アクセスランキング」メニュー / ページ / アセット(JS/CSS) | `edit_posts`(寄稿者以上) | 寄稿者もアクセス可 |
| ランキング全5タブ(全体・投稿者別PV・投稿者別記事数・カテゴリ別PV・自分の記事) | `edit_posts`(寄稿者以上) | REST `/ranking` の permission_callback は全 type を `edit_posts` で許可 |
| 流入元・検索ワードのドリルダウン(記事別・カテゴリ別) | `edit_posts`(寄稿者以上) | REST `/source` `/searchterms` `/source-category` `/searchterms-category`。検索ワードは機能 OFF/未設定なら 409 |
| ダッシュボードウィジェット | ログインユーザー全員 | — |
| CSV ダウンロード | `manage_options`(管理者)。ただし「自分の記事」タブのみ `edit_posts`(寄稿者以上) | 画面の表示中の内容をクライアント側で生成。ボタン表示と REST `/export.csv` の両方で同じ境界を確認 |
| 設定ページ(`/diag` 含む) | `manage_options`(管理者)のみ | サブメニュー登録・ページ本体・REST の3層で確認。寄稿者には**表示されない** |

- **表示と実行の境界を揃える**: タブやボタンを隠すだけでなく、REST 側の permission_callback でも同じ権限を強制する(画面で隠した機能を API 直叩きで取れないようにする)。
- 設定サブメニューは `add_submenu_page( ..., 'manage_options', ... )` で登録し、`render_settings_page` 冒頭でも `manage_options` を再チェック。親メニューが `edit_posts` でも、より強い権限の子(設定)は寄稿者のメニューに現れない。
- 「自分の記事」/ `mine` は各ユーザー自身の記事に限定され、他人の記事は見えない。
- 設定ページ(`manage_options`)… GA4 プロパティ ID・サービスアカウント JSON・スラッグ抽出正規表現・キャッシュ TTL・GA4 日次呼び出し上限・範囲上限日数・検索ワード(GSC)機能の ON/OFF と siteUrl。

---

## 7. セキュリティ

- **nonce**: 全 REST で `X-WP-Nonce` 検証。ブラウザ⇄WP 間を保護。
- **権限**: セクション6のポリシーを全レイヤ(メニュー表示・アセット読込・REST permission_callback・ページ本体)で統一。ランキングとドリルダウンは `edit_posts`、設定は `manage_options`、CSV は管理者(ただし「自分の記事」タブのみ `edit_posts`)。
- **サービスアカウント鍵の保管**(詳細と限界は [`SECURITY.md`](../SECURITY.md)):
  - 管理画面でサービスアカウント JSON を貼り付け。
  - `wp_options` に **autoload=no** で保存し、`AUTH_KEY`+`AUTH_SALT` から SHA-256 で導出したキーで **AES-256-CBC 暗号化**(IV はランダム生成して先頭に付与・平文DB保存を避ける)。
  - 画面には鍵本体を再表示せず、`client_email` と「設定済み」バッジのみ表示。
  - DB 単体の流出には有効だが、サーバーのファイルシステムに侵入された場合(`wp-config.php` も読まれる)は防げない。鍵の権限は GA4「閲覧者」・GSC「制限付き」の読み取り専用に留める。
- **日次呼び出し上限**: プラグイン内カウンタ(Transient/option)で 1 日あたりの Google API(GA4・GSC 共通枠)の実呼び出し回数に上限。
  上限到達後はキャッシュのみで応答し、クォータ・コスト暴走を防ぐ。
- **キャッシュキーのバージョニング**: ランキング結果のキャッシュキーに **プラグインバージョン(`WAR_VERSION`)を含める**。結果の構造を変える更新ではバージョンを上げることで旧フォーマットの Transient が自動失効し、「構造変更したのに旧キャッシュが返る」事故を防ぐ。あわせてアセットの `?ver=` も更新され、ブラウザキャッシュ(JS/CSS)も切り替わる。
- **XSS 対策**: 画面描画は全出力を `escapeHtml` 相当でエスケープ。ダッシュボードウィジェットの棒グラフは管理画面の `<style>` 除去対策として各要素の `style` 属性に直接スタイルを付与。
- **外部送信**: GA4 Data API・Search Console API と、その OAuth2 トークン交換(`oauth2.googleapis.com`)以外へは送信しない。

---

## 8. パラメータ(他サイト活用のため設定で外出し)

| 設定項目 | 説明 |
|---------|------|
| GA4 プロパティ ID | 数字(例 123456789) |
| サービスアカウント JSON | 貼り付け → 暗号化保存。`client_email`/`private_key` を使用 |
| スラッグ抽出正規表現 | pagePath→slug 変換(既定: 末尾セグメント) |
| キャッシュ TTL(当日含む/過去閉区間) | 既定 3600 / 86400 秒 |
| GA4 日次呼び出し上限 | 既定 200 回/日(GA4・GSC 共通。0 = 無制限) |
| 範囲上限日数 | 1 回のクエリで許す最大日数(既定 4000・0 = 無制限)。長期の手動範囲を通すため広めに設定 |
| 検索ワード(GSC)機能 | ON/OFF(既定 OFF)。ON でも siteUrl が空なら無効(`gsc_ready()`) |
| GSC プロパティ(siteUrl) | `sc-domain:example.com`(ドメイン)または `https://example.com/`(URL プレフィックス)。自動推測せず手動入力 |

> v0.5.1 で「未マッチ pagePath の扱い(除外/(不明)保持)」設定は廃止。WP 記事一覧を正とする方式に一本化し、GA4 にしか存在しない pagePath(トップ・一覧・固定ページ等)は常に対象外になった。

---

## 9. GA4 サービスアカウント発行手順(ユーザー作業)

1. Google Cloud でプロジェクトを用意(既存可)。
2. 「APIとサービス」→ **Google Analytics Data API** を有効化。
3. 「IAMと管理」→「サービスアカウント」を新規作成 → **JSON 鍵**を発行・ダウンロード。
4. GA4 管理 →「プロパティのアクセス管理」で、そのサービスアカウントのメールを **「閲覧者」** で追加。
5. **GA4 プロパティID**(数字)を控える。
6. プラグイン設定ページに JSON を貼り付け、プロパティ ID を入力して保存。
7. (任意・検索ワードを使う場合)同じ Google Cloud プロジェクトで **Search Console API** を有効化し、同じサービスアカウントを Search Console の対象プロパティに **「制限付き」ユーザー**として追加。設定ページで検索ワード機能を ON にして siteUrl(`sc-domain:example.com` または `https://example.com/`)を入力。
   手順の詳細は [`README.md`](../README.md)「検索ワード(GSC 連携)の設定」を参照。

---

## 10. ディレクトリ構成

```
.
├── wordpress/wp-access-ranking/       # プラグイン本体(このフォルダを zip 化して配布)
│   ├── wp-access-ranking.php          # プラグイン本体(ブート・定数)
│   ├── includes/
│   │   ├── class-war-admin.php        # 管理メニュー・ランキングページ・設定ページ描画
│   │   ├── class-war-dashboard.php    # ダッシュボードウィジェット(自分+全体・個人設定 user_meta)
│   │   ├── class-war-settings.php     # 設定の登録・サービスアカウント鍵の暗号化保存・GA4/GSC クライアント生成
│   │   ├── class-war-rest.php         # REST ルート(/war/v1/*)・権限・キャッシュ→取得→集計の組み立て
│   │   ├── class-war-google-auth.php  # 共通認証(JWT RS256 署名 → OAuth2 トークン・scope 別キャッシュ)
│   │   ├── class-war-ga4.php          # GA4 Data API(runReport:一覧PV/流入元/カテゴリ一括、分割取得)
│   │   ├── class-war-gsc.php          # Search Console API(searchAnalytics.query:検索ワード・疎通プローブ)
│   │   ├── class-war-source.php       # 流入元の正規化・チャネル別 2 段グルーピング(AI 流入を含む)
│   │   ├── class-war-aggregate.php    # 5種の集計ロジック + 突き合わせ + 記事マップ + カテゴリ解決
│   │   ├── class-war-cache.php        # Transient キャッシュ(TTL 使い分け) + 日次クォータ
│   │   └── class-war-csv.php          # UTF-8 BOM 付き CSV 生成・配信(サーバー側 /export.csv)
│   ├── assets/
│   │   ├── js/admin.js                # 日付ピッカー・タブ・fetch・テーブル描画・ソート・ドリルダウン
│   │   └── css/admin.css
│   └── readme.txt                     # プラグインの概要・導入・状態
├── wordpress/wp-access-ranking.zip    # 配布用 zip
├── docs/
│   ├── design.md                      # 本書
│   ├── CHANGELOG.md                   # 変更履歴
│   ├── RELEASE_NOTES_v2.0.0.md        # GitHub Releases 用のリリースノート
│   ├── confluence.md                  # 社内共有向けまとめ
│   └── architecture.svg / .png        # 構成図
├── README.md
├── SECURITY.md
└── LICENSE
```

## 11. 配布・運用

- **サーバー前提**: PHP `openssl` 拡張が有効 / WordPress からの外向き HTTPS 通信が可能。
- 外部のデプロイ作業は不要。`wordpress/wp-access-ranking/` を zip 化し、WP 管理画面からアップロードして有効化(GitHub では Releases に zip を添付して配布)。
- 設定ページで GA4 プロパティ ID とサービスアカウント JSON を登録(検索ワードを使う場合は GSC 設定も)。
- 他サイトへは同じ zip を入れ、各サイトの設定値を入力するだけ。
- 動作確認は設定ページの「疎通テスト(`/war/v1/diag`)」で GA4(有効時は GSC も)の接続を確認してからランキング表示。
- **アップグレード**: プラグインの識別子(ディレクトリ名・メインファイル名・Text Domain・`WAR_` 定数・REST 名前空間・設定キー)は全バージョンで同一のため、zip の上書き導入で更新でき、設定は引き継がれる。

## 12. テスト方針

- PHP ユニット(可能なら WP の PHPUnit): スラッグ正規化・突き合わせ・5種集計・CSV 生成・鍵暗号化往復・同着順位(標準競技順位)・サマリー算出(総PV/発信記事数=定義B)。
- GA4 クライアントは HTTP をモック(`pre_http_request` フィルタ)してトークン取得と runReport 整形を検証。

---

## 13. コストとスケール

### 13.1 Google Cloud に掛かるコスト

**結論: 月額 ¥0**。現行実装が呼ぶ Google 側 API は次の 3 つだけで、いずれも無料。

| 呼び先 | 用途 | 課金 |
|--------|------|------|
| `analyticsdata.googleapis.com :runReport` | PV 集計・流入元の取得(GA4 Data API) | **無料**(クォータ制) |
| `searchconsole.googleapis.com … searchAnalytics/query` | 検索ワードの取得(Search Console API・任意) | **無料**(クォータ制) |
| `oauth2.googleapis.com/token` | サービスアカウントのトークン交換 | **無料** |

- GA4 Data API・Search Console API は「有料 API」ではなく **クォータ(1 日あたり呼び出し回数の上限)で制御される無料 API**。使いすぎても課金されず、超過時は `429` で一時的に止まるだけ。
- このプラグインは **Google Cloud の課金サービス(BigQuery / Cloud Functions / Cloud Storage 等)も一切使わない**。GCP プロジェクトは「サービスアカウント鍵の発行」と「GA4 Data API・Search Console API の有効化」にしか使っておらず、これらは無料。
- サーバー側 Transient キャッシュにより、同条件の再表示は GA4 を呼ばない。`runReport` の実呼び出しは **TTL 切れ後に新しい条件で誰かが開いたときだけ**で、執筆者数名が 1 日数回開く程度なら無料クォータに対してごく僅か。
- **将来コストが発生し得るケース(現行は非該当)**: (1) GA4 360(有償版 GA4)を契約した場合、(2) 設計を変えて BigQuery エクスポート等の GCP 課金サービスを使う場合。
- **GCP アカウントと GA4 プロパティのオーナーが別でも支障なし**。サービスアカウントを GA4 プロパティに「閲覧者」で追加しさえすれば動作する。仮に将来課金が生じても請求は GCP プロジェクト所有者側に立ち、GA4 オーナーには行かない。

### 13.2 記事数のスケール限界

固定の上限はないが、スケールを決める箇所が 3 つある。

| 箇所 | 実装 | 性質 |
|------|------|------|
| GA4 Data API の取得行数 | `runReport` を `offset`/`limit` で**分割取得**(1 ページ 1 万行・累計 20 万行上限・v1.9.0) | 期間内に PV のあった個別 URL が多くても分割して `[pagePath => pv]` マップに逐次合算するため、巨大レスポンスの一括 decode による時間/メモリ超過(致命的エラー)を回避。累計 20 万 URL が安全上限 |
| WP 記事マップ構築 | `WP_Query( posts_per_page => -1 )` で公開記事を全件メモリロード | 記事数増加で一番効く。TTL 切れ時の**初回計算**が重くなる(`memory_limit`・実行時間に依存) |
| 表示件数 `limit` | REST 既定 50・CSV は全件(`limit=0`) | 上位 N 件の**表示制御**であり、記事数の限界とは無関係 |

**現実的な目安**:

| 記事数 | 状態 |
|--------|------|
| 〜1 万 | 完全に問題なし(想定どおりの規模) |
| 1 万〜5 万 | 動くが、TTL 切れ時の初回計算が重くなる。`memory_limit`(256M 以上推奨)とサーバー実行時間に注意 |
| 5 万〜 | WordPress の記事を全件メモリに読み込む方式が効き始める(GA4 は分割取得のため行数上限は問題になりにくい)。設計見直し推奨 |

**長期間取得の安定化(v1.9.0・実装済み)**:
- GA4 の PV 取得を `offset`/`limit` の**分割取得**にし、`[pagePath => pv]` マップへ逐次合算(行をそのまま溜め込まずメモリ節約)。GA4 リクエストの HTTP タイムアウトを 20→45 秒に延長。
- 重い集計(`compute_ranking` の GA4 経路)の入口で `wp_raise_memory_limit('admin')` と `set_time_limit(120)` を実行し、長期間・高トラフィック時の致命的エラー(HTML エラーページ応答)を回避。
- 症状: 集計期間を長くすると `取得に失敗しました: SyntaxError: Unexpected token '<', "<!DOCTYPE "...`(= サーバー側 PHP の時間/メモリ超過で HTML エラーページが返り、JSON パースに失敗)。上記で解消。

**さらに大規模化に備える場合の改修(現行は不要)**:
- `WP_Query( posts_per_page => -1 )` の全件ロードを `$wpdb` 直クエリ(必要な slug / ID / author / date のみ取得)に置き換える。
- これで数十万記事規模まで対応可能になる。

---

## 15. ドリルダウン：流入元（実装済み v1.1.x）・検索ワード（実装済み v1.2.0）／カテゴリ別（v1.3.0〜）

記事名・カテゴリ名クリックで、その対象の詳細を**遅延取得**して表示する機能。
「流入元（GA4）」は **v1.1.0 で実装し、v1.1.1 でモーダル（ポップアップ）表示に変更、v1.1.2〜1.1.3 で表レイアウトに整形**した。
「検索ワード（GSC）」は **v1.2.0 で実装**（別 API 連携が前提。流入元と同じモーダルに下段セクションとして同居）。

> 本機能は v1.0.0 の後継として開発し、v2.0.0 に含まれる(識別子・スラッグ・REST 名前空間は v1.0.0 から変わらない)。

### 15.0 全体方針（共通）

- **記事 × 指標の全件一括取得はしない**。1600 記事 × 流入元/検索ワードは行数が膨らみ GA4 の 10 万行上限・負荷ともに非現実的。
- **記事クリックで「その記事だけ」を都度問い合わせる遅延取得**に統一する。
  - 返るのは 1 記事ぶん（数十行）のみ。10 万行上限・負荷の問題が消える。
  - 現在表示中の期間（start/end）をそのまま引き継ぐ。
  - 一度開いた「記事 × 期間」はクライアント側でキャッシュ（`sourceCache`）し、再クリックで再問い合わせしない。
- 対象タブは**全体 / 自分の記事**（記事行があるタブ）のみ。投稿者別・カテゴリ別タブは記事単位でないため対象外。
- **表示はモーダル（ポップアップ）**。記事名（📊アイコン＋下線リンク風）クリックで画面中央にモーダルを開き、×ボタン / オーバーレイクリック / Esc キーで閉じる。タブ切替・期間変更・再取得で自動的に閉じる。当初はドリルダウン（行インライン展開）で実装したが、表のレイアウトが動く・幅が狭いため v1.1.1 でモーダルへ変更した。
- データ源（GA4 / GSC）と注記を各セクションに明示する。

### 15.0.1 共通認証基盤（フェーズ0・実装済み v1.1.0）

流入元・検索ワードの両方が、scope を切り替えて同じサービスアカウント認証を使えるよう、
認証（JWT RS256 署名 → OAuth2 トークン交換）を GA4 クライアントから独立クラス **`WAR_Google_Auth`** へ切り出した。

- `WAR_Google_Auth::get_access_token( $scope )` … scope を受け取り、トークンを **scope 別に Transient キャッシュ**（キー `war_gtoken_<md5(client_email|scope)>`）。GA4（`analytics.readonly`）と GSC（`webmasters.readonly`）でトークンが混ざらない。
- `WAR_GA4` は認証を本クラスに委譲（旧 `build_signed_jwt()`/`get_access_token()`/固定トークンキャッシュ `war_ga4_access_token` は撤去）。既存環境では次回アクセス時に一度だけトークンを取り直す（害なし）。
- 記事マップ（`build_post_map`）と記事ランキング行（`rank_posts`）に、GA4 pagePath / GSC page の突き合わせ用の **`path`**（`get_permalink` → `wp_parse_url` でホスト以降のパス）を追加。

### 15.1 流入元ドリルダウン（GA4・追加連携なし・実装済み v1.1.x）

GA4 Data API に **`pagePath` フィルタ付き runReport** を 1 回投げ、その記事のチャネル別・参照元別の流入を取る。
**既存のサービスアカウント・API 有効化で足りる**（新規連携不要・追加 API 料金なし）。

**実装（確定）**:
- GA4 クライアントに `run_report_source_by_path( $property_id, $path, $start, $end, $prefix = false )` を新設。
  - ディメンション = `sessionSourceMedium` ＋ `sessionDefaultChannelGroup`（分類と実参照元を同時取得）。
  - 指標 = `sessions`（主）・`screenPageViews`。`orderBys` で sessions 降順。
  - `dimensionFilter` で対象記事の `pagePath` を絞る。既定は `EXACT`、`$prefix=true` で `BEGINS_WITH`（末尾スラッシュ揺れ対策、REST フラグ化は必要時）。
- REST 新ルート **`GET /source?path=&start=&end=`**（`class-war-rest.php`）。権限は `edit_posts`（ランキング閲覧と同じ境界）。キャッシュ優先・GA4 日次上限ガード付き。
- キャッシュは接頭辞 `war_src_` ＋ `WAR_Cache::source_key()`（path＋期間＋`WAR_VERSION` で一意、構造変更で自動失効）。
- 正規化・2 段グルーピングは新クラス **`class-war-source.php`**（`WAR_Source::group()` / `normalize_source()` / `channel_label()`）。

**粒度**: チャネル分類だけでなく、**具体的な参照元ドメイン・SNS 名まで**出す。
- `sessionSourceMedium` の source 部分を正規化し、`sessionDefaultChannelGroup` を大分類（日本語化：検索 / SNS / 直接 / 参照サイト …）として 2 段に畳む。

**正規化テーブル（`WAR_Source::rules()`）**: `sessionSource` は生文字列で表記が揺れる（X=`t.co`/`twitter.com`/`x.com` 等）。
同義ドメインを人間に分かる表示名へ束ねて合算する。マップに無いものは**生ドメインのまま表示**（取りこぼさない）。SNS 追加はコード 1 行の追記で拡張。

| 生の source | 表示名（正規化後） |
|------------|------------------|
| `t.co` / `twitter.com` / `x.com` | X (Twitter) |
| `instagram.com` / `l.instagram.com` | Instagram |
| `facebook.com` / `m.facebook.com` / `l.facebook.com` | Facebook |
| `google` | Google 検索 |
| `yahoo` | Yahoo! 検索 |
| `b.hatena.ne.jp` | はてなブックマーク |
| `(direct)` / `(none)` | 直接/ブックマーク |
| その他 | 生ドメインをそのまま表示 |

初期カバー: 検索（Google / Yahoo! / Bing / DuckDuckGo / Baidu / Ecosia）、SNS（X / Instagram / Facebook / LINE / YouTube / TikTok / LinkedIn / Pinterest / Reddit / Threads）、日本の主要参照元（はてなブックマーク / はてな / SmartNews / Yahoo!ニュース / Feedly）。

**見せ方（確定）**: モーダル内に **「流入元｜合計｜内訳」の 3 カラム表**。
- チャネルごとに 1 ブロック。流入元名と合計はブロック先頭だけに表示（内訳が複数なら `rowspan` でまとめ、2 行目以降の左 2 列は空）。
- 内訳は参照元ごとに 1 行、数値は右寄せ・等幅（桁揃え）。
- 見出し（流入元 / 合計 / 内訳）は `white-space: nowrap` で折り返さない。
- 末尾に「GA4・セッション数（合計 N）」の注記。

### 15.2 検索ワードドリルダウン（GSC・別 API 連携・実装済み v1.2.0）

**GA4 では取得不可**（Google 検索のクエリは GA4 で `(not provided)`。GA4 Data API に検索ワード次元は無い）。
記事別検索ワードは **Google Search Console (GSC) の Search Analytics API** で取る。

**API 仕様（記事 1 本に絞る）**:
```
POST https://searchconsole.googleapis.com/webmasters/v3/sites/{siteUrl}/searchAnalytics/query
Scope: https://www.googleapis.com/auth/webmasters.readonly
{
  "startDate": "2025-10-01", "endDate": "2025-10-29",
  "dimensions": ["query"],
  "dimensionFilterGroups": [{ "filters": [{
    "dimension": "page", "operator": "equals",
    "expression": "https://example.com/該当記事/"
  }]}],
  "rowLimit": 50, "dataState": "final"
}
```
レスポンス（記事 1 本ぶん）: `query / clicks / impressions / ctr / position`。

**実装（確定・v1.2.0）**:
- GSC クライアント **`class-war-gsc.php`**（新規）。`WAR_GSC::query_by_page()` が `page` フィルタ＋`query` 次元・`dataState=final`・`rowLimit=50` で検索ワードを取得。認証はフェーズ0の `WAR_Google_Auth` を **scope=`webmasters.readonly`** で流用（GA4 と scope 別にトークンキャッシュ）。403/404 等は日本語メッセージ化。
- REST 新ルート **`GET /searchterms?url=&start=&end=`**（`class-war-rest.php`）。`page` フィルタはフル URL が要るため、記事行の `url`（フルパーマリンク）を受け取る。権限 `edit_posts`（流入元と同じ境界）。機能 OFF／未設定時は 409、キャッシュ優先、日次上限ガード（GA4 と同一枠）。
- キャッシュは接頭辞 `war_gsc_` ＋ `WAR_Cache::gsc_key()`（URL＋期間＋siteUrl＋`WAR_VERSION` で一意、構造変更で自動失効）。
- 設定は `class-war-settings.php` に `gsc_enabled()`/`gsc_site_url()`/`gsc_ready()`/`make_gsc_client()`、siteUrl のサニタイズ（`sc-domain:` 形式はそのまま／URL 形式は `esc_url_raw`）。定数 `WAR_OPT_GSC_ENABLED`/`WAR_OPT_GSC_SITE_URL`/`WAR_GSC_LAG_DAYS`。
- 設定画面（`class-war-admin.php`）に **検索ワード機能 ON/OFF トグル＋siteUrl 入力欄**（反映遅延・間引きの注意書き付き）。JS へ `restSearch`・`gscEnabled`（=`gsc_ready()`）をローカライズ。
- JS（`admin.js`）はモーダルを 2 セクション構成に拡張。`fetchSearchTerms()`/`renderSearchPanelBody()`/`searchCache`/`searchKeyFor()` を追加。記事名ボタンに `data-url`（GSC の page フィルタ用フル URL）を付与。GSC が有効なときだけ下段に検索ワードセクションを表示。
- CSS（`admin.css`）にセクション区切りと検索ワード表（`war-search-table`）のスタイル。

**認証の流用（実コード確認済み）**:

| 要素 | 既存（GA4） | GSC での扱い |
|------|------------|-------------|
| 認証（JWT RS256 署名 → OAuth2 トークン交換） | `WAR_Google_Auth`（フェーズ0で切り出し済み） | **同一クラスを流用**。差分は `scope` のみ（`analytics.readonly` → `webmasters.readonly`） |
| サービスアカウント鍵の暗号化保存 | `class-war-settings.php`（AUTH_KEY 由来キーで AES-256） | **同じ鍵を流用**（同一 SA に GSC 権限を足せば 1 鍵で両対応） |
| Transient キャッシュ＋日次上限 | `class-war-cache.php` | **同じ機構に別接頭辞（`war_gsc_`）で相乗り** |
| 期間バリデーション・権限ゲート | `class-war-rest.php` | そのまま流用 |

- トークンは scope 単位でキャッシュ（`war_gtoken_<md5(client_email|scope)>`）するため、**GA4 用と GSC 用でトークンを別々に保持**する。

**GSC 特有の制約（設計に織り込む）**:

| 制約 | 内容 | 対処 |
|------|------|------|
| データ反映遅延 | 2〜3 日遅れ。直近データは欠落 | 期間 UI に注記。既定の問い合わせ終了日を「今日−3 日」も検討 |
| 間引き（データ欠落） | `page` × `query` で引くと少量データは省略される | 「表示回数が少ない語は省略」と画面に明記。取れた分だけ表示 |
| プライバシー閾値 | クリック/表示が極少の語は非表示（ロングテール欠落） | 同上 |
| 保持 16 か月 | 16 か月より前は取得不可 | 期間バリデーションで上限ガード |
| siteUrl 形式の一致 | URL プレフィックス型（`https://example.com/`）とドメイン型（`sc-domain:example.com`）で文字列が異なる | 設定画面で siteUrl を**明示入力**（自動推測しない） |
| page 一致方式 | 記事 URL の末尾スラッシュ・https で厳密一致が要る | 実装は `page` を `equals`＋記事のフル URL（`data-url`）で指定。**ドメインプロパティ（`sc-domain:`）なら http/https・www 有無をまとめて集計するため末尾スラッシュ揺れに強い**。URL プレフィックス型で取りこぼす場合は将来 `contains` 切替を検討 |

**ユーザー側の前提作業（コード実装の前に必要）**:
1. 対象サイトが Search Console に登録・所有権確認済み。
2. GCP プロジェクトで Search Console API を有効化（GA4 Data API とは別 API）。
3. 既存のサービスアカウントを GSC のユーザーに追加（制限付きユーザーで可）。
4. GSC のプロパティ種別（URL プレフィックス / ドメイン）と siteUrl 文字列を確認。

### 15.3 実装範囲（ファイル別）

**流入元（実装済み v1.1.x）**:

| 層 | 内容 | 状態 |
|----|------|------|
| `class-war-google-auth.php`（新規） | scope 引数の認証（JWT 署名 → トークン交換）、scope 別トークンキャッシュ | ✅ |
| `class-war-ga4.php` | 認証を `WAR_Google_Auth` へ委譲。`run_report_source_by_path()` を新設（POST は `post_run_report()` に共通化） | ✅ |
| `class-war-source.php`（新規） | 参照元の正規化テーブル・チャネル別 2 段グルーピング | ✅ |
| `class-war-aggregate.php` | 記事マップ／ランキング行に `path`（`path_from_url()`）を追加 | ✅ |
| `class-war-cache.php` | 接頭辞 `war_src_`・`source_key()` | ✅ |
| `class-war-rest.php` | 新ルート `GET /source?path=&start=&end=`（権限 `edit_posts`） | ✅ |
| `class-war-admin.php` | JS へ `restSource` URL をローカライズ | ✅ |
| `assets/js/admin.js` | 記事名→モーダル（`openSourceModal`/`closeSourceModal`/`renderModal`）、`sourceCache`、3 カラム表描画 | ✅ |
| `assets/css/admin.css` | モーダル（`war-modal-*`）＋流入元表（`war-source-table`）のスタイル | ✅ |

**検索ワード（実装済み v1.2.0）**:

| 層 | 内容 | 状態 |
|----|------|------|
| `class-war-gsc.php`（新規） | scope=`webmasters.readonly`・`searchAnalytics.query`（`query_by_page()`）。認証は `WAR_Google_Auth` を流用。403/404 等を日本語化 | ✅ |
| `wp-access-ranking.php` | 定数 `WAR_OPT_GSC_ENABLED`/`WAR_OPT_GSC_SITE_URL`/`WAR_GSC_LAG_DAYS`、GSC クライアントの require | ✅ |
| `class-war-settings.php` | GSC 設定の登録・サニタイズ（`sc-domain:` 形式／URL 形式）、`gsc_enabled()`/`gsc_site_url()`/`gsc_ready()`/`make_gsc_client()`。鍵は既存 SA を流用 | ✅ |
| `class-war-admin.php` | 設定画面に検索ワード機能 ON/OFF トグル＋siteUrl 入力欄。JS へ `restSearch`・`gscEnabled` をローカライズ | ✅ |
| `class-war-rest.php` | 新ルート `GET /searchterms?url=&start=&end=`（権限 `edit_posts`、機能 OFF/未設定は 409、日次上限ガード） | ✅ |
| `class-war-cache.php` | GSC 用接頭辞 `war_gsc_`・`gsc_key()`（URL＋期間＋siteUrl＋バージョン） | ✅ |
| `assets/js/admin.js` | 既存の流入元モーダルに「検索ワード（GSC）」セクションを追加（`fetchSearchTerms`/`renderSearchPanelBody`/`searchCache`、記事行に `data-url`） | ✅ |
| `assets/css/admin.css` | セクション区切り・検索ワード表（`war-search-table`）のスタイル | ✅ |

**疎通テスト（実装済み v1.7.0）**: 設定画面の「疎通テストを実行」ボタンで GA4 に加え、**GSC 連携が有効なとき（`gsc_ready()`）は GSC の疎通も確認**する。GSC は `WAR_GSC::diag_probe()` が `page` フィルタ無しの最小クエリ（反映遅延を踏まえ 2〜9 日前の窓・`rowLimit=1`）で認証＋siteUrl 到達性を確認。0 件でも「接続成功」とみなす（間引き・遅延で 0 件は正常）。`/diag` 応答に `gsc_enabled`/`gsc_ok`/`gsc_message`/`gsc_rows`/`gsc_site_url` を追加し、UI は GA4・GSC の 2 行で結果表示。

### 15.4 設定画面の項目（検索ワード・実装済み v1.2.0）

```
── Google Search Console 連携（検索ワード機能）──
[ ] 記事ごとの検索ワードを表示する
GSCプロパティ（siteUrl）: [ sc-domain:example.com            ]
         （URL プレフィックス型は https://example.com/ をそのまま）
サービスアカウント: GA4 と同じ鍵を使用（GSC にユーザー追加が必要）
※ データは 2〜3 日遅れ・少量ワードは間引きで省略されます
[疎通テストを実行]  ← GA4＋（有効時）GSC の接続を確認（v1.7.0）
```
- 機能 ON トグルと siteUrl の両方が揃って初めて有効（`gsc_ready()`）。
- siteUrl は自動推測せず**手動入力**。`sc-domain:example.com`（ドメイン型）と `https://example.com/`（URL プレフィックス型）の両対応。
- **疎通テスト（v1.7.0 実装済み）**: 既存の GA4 疎通テストに GSC の確認を追加（`WAR_GSC::diag_probe()`・15.3 参照）。

### 15.5 設計分岐（確定事項と残課題）

1. **権限（確定）**: 流入元・検索ワードとも `edit_posts`（寄稿者以上）に開放。ランキング閲覧と同じ境界で、書き出し（CSV＝管理者のみ）とは別。
2. **siteUrl 自動推測の是非（確定）**: `home_url()` から推測せず手動入力。`sc-domain:` 形式と URL プレフィックス形式の両対応。
3. **実装順（完了）**: 流入元（GA4・完結・軽い）を **v1.1.x**、検索ワード（GSC・別 API・重い）を **v1.2.0** で実装。検索ワードはユーザー側の前提作業（GSC 登録・API 有効化・SA 権限付与）が揃わないと空データになる点を設定画面・モーダルに明示。
4. **残課題**:
   - 流入元: `pagePath` の `EXACT` 一致が外れる環境向けに `BEGINS_WITH` 切替を設定で選べるようにするか（現状は GA4 クライアント側の引数のみ）。
   - 検索ワード: URL プレフィックス型で取りこぼす場合の `contains` 切替。カテゴリ別 GSC の対象記事上限（既定 20）の PV 上位順選択・可変化。
   - （接続テストは v1.7.0 で実装済み。15.3／15.4 参照）

### 15.6 カテゴリ別ドリルダウン（方式B・実装済み v1.3.0）

カテゴリ別PVタブで**カテゴリ名をクリック**すると、そのカテゴリ配下の記事をまとめた流入元・検索ワードを同じモーダルで表示する。親カテゴリをクリックすれば子孫カテゴリの記事も合算（記事一覧のカテゴリフィルタと同じ `filter_cats` 判定）。

- **カテゴリ→配下記事の解決**: `WAR_Aggregate::category_targets()`（カテゴリ＋子孫を解決し `paths`／`urls`／`count`／`capped` を返す。上限 `cap=200` 記事で打ち切り、超過は `capped=true` で UI 注記）。
- **流入元（GA4）**: `WAR_GA4::run_report_source_by_paths()` が `pagePath` の **`inListFilter`** で配下記事をまとめて 1 クエリ。
- **検索ワード（GSC）**: GSC の `dimensionFilterGroups.groupType` は **`"and"` のみ対応で OR（複数 page の union）は不可**（公式仕様。`"or"` は not yet supported）。そこで `WAR_GSC::query_by_pages()` は**記事 URL ごとに `page=equals` で 1 回ずつ問い合わせ、`query` 単位で合算**（clicks/impressions は加算、position は impressions 加重平均）。時間・クォータ保護のため対象記事は上位 `CATEGORY_PAGE_LIMIT=20` 件に制限し、超過時はモーダルに注記（`gsc_page_limit` を応答に含める）。
  - ※ v1.5.0 の修正。初期実装は `groupType:"or"` を送っており GSC がエラー化し HTML（非 JSON）応答で画面がエラーになっていた。
- **REST**: 新ルート `GET /source-category?cat=&start=&end=`・`GET /searchterms-category?cat=&start=&end=`（権限 `edit_posts`、機能 OFF/未設定は 409、日次上限ガード）。キャッシュは `WAR_Cache::source_cat_key()`／`gsc_cat_key()`（カテゴリ名＋期間＋`WAR_VERSION`）。
- **JS**: モーダルをモード分岐（記事別／カテゴリ別）。`openCategoryModal()`/`fetchSourceCategory()`/`fetchSearchCategory()`/`sourceCatCache`/`searchCatCache`。カテゴリ配下 N 記事を合算した旨・cap 注記を表示。

### 15.7 一覧表の表示ソートと UI 調整（v1.4.0〜v1.7.0）

- **表示ソート（v1.4.0）**: 対象列の**列ヘッダクリック**で昇順/降順トグル。取得済み `pager.items` に対するクライアント側の安定ソート（`pager.ranks` と行をペアで並べ替え、順位列は常に全体順位を保持）。CSV は表示中の順を出力するため**並びが自動連動**。対象列は順位・公開日・PV・記事数（既定方向: 順位/公開日=昇順、PV/記事数=降順）。
- **投稿者ソート追加・「記事数」表記統一・タブ名変更（v1.4.1）**: 投稿者列もソート対象に追加（日本語ロケール比較・昇順既定）。`posts` 列の表示を全画面「**記事数**」に統一（旧「投稿数」を排除。画面・CSV・PHP `WAR_CSV` 両方）。タブ名「投稿者別投稿数」→「**投稿者別記事数**」。
- **自分の記事タブは投稿者ソート除外（v1.5.1）**: `mine` は全行同一投稿者のため投稿者列のソート指定を外す。
- **カテゴリ別PVの列順入替（v1.5.2）**: 「カテゴリ / PV / 記事数」→「カテゴリ / **記事数 / PV**」（画面・CSV とも。ランク基準は PV のまま）。
- **既定ソート列に方向記号（v1.5.3）**: 未操作時もタブ既定のソート列（ランク指標＝PV または記事数・降順）に ▼ を表示（`defaultSortFor()`）。既定列の初回クリックも実効ソート基準で素直にトグル。
- **順位列の幅調整（v1.5.4）**: 列数の少ないタブで順位列が広がる問題に対し、順位列に `war-col-rank`（`width:4.5em`・中央寄せ）を付与。
- **流入元に「AI 流入」チャネル（v1.6.0）**: `WAR_Source` に ChatGPT/Perplexity/Gemini/Copilot/Claude 等の正規化を追加し、GA4 上 Referral に分類されるこれらを**独自の「AI 流入」チャネルに束ね直す**（`is_ai_source()`/`ai_matches()`）。クローラーではなく「AI 回答リンクからの人間の流入」を可視化。
- **パースエラー修正（v1.4.2）**: フェーズ0 の認証リファクタで `WAR_GA4::post_run_report()` の docコメント開始 `/**` が欠落し全体が parse error になっていたのを修正（ブラウザ非実行のため気付きにくく、管理画面ロードで発覚）。

---

## 16. 改訂履歴(実装反映)

初版設計(2026-10-02)以降、実装で確定・変更した主な点。最新バージョンは **v2.0.0（安定版・GitHub 公開）**。版ごとの変更の一覧は [`CHANGELOG.md`](CHANGELOG.md) を参照。
本番リリース版は v1.0.0。流入元・検索ワード・カテゴリ別ドリルダウン等の次世代開発(v1.1.0〜v1.10.0)を経て、v2.0.0 として公開した(識別子は v1.0.0 から変わらない)。

- **表記統一**: UI/CSV/見出しの投稿者を指す語を「投稿者」に統一(「著者」「寄稿者」を排除)。内部キー `author` は維持。
- **全体/自分の記事タブの列順**: 順位 / 公開日 / 投稿者 / 記事名 / URL / PV。スラッグ表示をフル URL のリンクに変更。
- **投稿者別PVの列順**: 順位 / 投稿者 / 投稿数 / 合計PV。
- **サマリーカード**: 全体/自分の記事タブの表の上に「総PV数(青)・発信記事数(緑・定義B)」をカード型(ラベル小+数値大)で表示。
- **キャッシュ状態表示**: 「（キャッシュ）」を表の**下**に小さく表示。
- **同着順位**: 標準競技順位(1,2,2,4)を画面・CSV 両方に適用。
- **クイック範囲**: 「今年」「去年」を追加。「すべて(全期間)」は GA4 保持期間・サーバー実行時間の制約で**不採用**。範囲上限日数の既定を 4000 に。
- **コントロール整理**: 「かんたん選択」「期間を指定」の2グループに縦積みで分離。手動日付は「この期間で表示」ボタンで確定。
- **ダッシュボードウィジェット**: 既定表示件数を 5 に。棒グラフは `<style>` 除去対策で style 属性インライン方式。
- **キャッシュのバージョニング**: 結果キャッシュキーに `WAR_VERSION` を含め、構造変更時の旧キャッシュを自動失効。
- **権限方針の変更(最終形)**: ランキング全5タブを **`edit_posts`(寄稿者以上)に開放**。CSV ダウンロードと設定ページは **`manage_options`(管理者)のみ**で、寄稿者には表示しない。REST 側でも同じ権限を強制。
- **GA 全体 PV(参考値)の追加(v0.3.2)**: 全体/自分の記事タブのサマリーに 3 枚目のカード「GA 全体 PV(参考・グレー)」を追加。記事に紐づく「総PV数」との違い(トップ・一覧・固定ページ等を含む全体)を併記。取得済みの生 `pagePath` PV を合計するだけで **GA4 への追加呼び出しは発生しない**。
- **コスト・スケールの文書化**: Google Cloud コスト(月額 ¥0・GA4 Data API/OAuth はいずれも無料)と記事数のスケール限界(GA4 1 クエリ 10 万行・WP 全件ロード)をセクション13に追記。
- **流入元ドリルダウン(v1.1.0〜1.1.3・wp-ga-ranking-gsc)**: 記事名クリックでその記事 1 本の流入元(チャネル→参照元の 2 段)を遅延取得して表示。
  - 共通認証クラス `WAR_Google_Auth` を切り出し(scope 引数・scope 別トークンキャッシュ)、`WAR_GA4` は委譲。記事行に `path` を追加。GSC(検索ワード)も同じ認証基盤を流用予定。
  - GA4 `run_report_source_by_path()`＋正規化クラス `WAR_Source`＋REST `GET /source`＋キャッシュ接頭辞 `war_src_`。
  - 表示は v1.1.0 で行インライン展開(ドリルダウン)→ **v1.1.1 でモーダル(ポップアップ)に変更** → v1.1.2 で「流入元｜合計｜内訳」の 3 カラム表に整形 → v1.1.3 で見出しを `nowrap` 化。
  - 識別子・スラッグ・REST 名前空間 `war/v1` は従来のまま維持(既存インストールの後継として動作)。
- **検索ワードドリルダウン(v1.2.0・wp-ga-ranking-gsc)**: 記事名クリックのモーダル下段に「検索ワード(GSC)」セクションを同居。Search Console の `searchAnalytics.query` を `page`(記事フル URL)でフィルタ＋`query` 次元で取得し、検索ワード / クリック / 表示回数 / CTR / 平均掲載順位 を表示。
  - GSC クライアント `class-war-gsc.php`(新規・`query_by_page()`)。認証はフェーズ0の `WAR_Google_Auth` を scope=`webmasters.readonly` で流用(GA4 と scope 別トークン)。REST `GET /searchterms?url=`(権限 `edit_posts`・機能 OFF/未設定は 409)、キャッシュ接頭辞 `war_gsc_`＋`gsc_key()`。
  - 設定に検索ワード機能 ON/OFF トグル＋siteUrl 入力(`sc-domain:` 形式/URL プレフィックス形式の両対応・手動入力)。既定 OFF。`gsc_ready()` で機能有効判定。
  - GSC 特有の制約(反映 2〜3 日遅れ・少量ワードの間引き・保持 16 か月)を設定画面とモーダルに明示。ユーザー側の前提作業(GSC 登録・Search Console API 有効化・既存 SA を GSC ユーザーに追加)が必要。
  - 残課題: 設定画面の接続テストボタン、URL プレフィックス型で取りこぼす場合の `contains` 切替。
- **将来拡張設計の文書化**: 記事ドリルダウン(流入元=GA4・検索ワード=GSC)の設計をセクション15に追記。記事クリックで 1 本ぶんを遅延取得する方針、流入元は `sessionSourceMedium`＋正規化テーブルでドメイン/SNS 名まで 2 段表示(GA4 完結・追加連携なし)、検索ワードは GSC Search Analytics API を別連携(認証は既存 JWT を scope 差し替えで流用・反映遅延/間引き等の制約)として整理。実装順は流入元(GA4)→検索ワード(GSC)の段階実装を推奨。いずれも**この時点では検討中の設計**だったが、後に流入元を v1.1.x、検索ワードを v1.2.0 で実装済み(下記参照)。
- **v1.0.0(本番リリース・2026-10-30)**: 下記の機能群を積み上げて本番リリース。v0.3.x 以降の主な実装追加は次のとおり。
  - **ページネーション(v0.4.0)**: 画面は 1 ページ 50 件・ページ送り。順位はページをまたいで通し連番(同着=標準競技順位を全件に対して先に確定してから分割)。取得は 1 回のみ(REST 取得上限を 500→4000 に引き上げ)でページ送りは再取得しない。1600 記事超のサイトにも対応。
  - **CSV を「表示中の View」ダウンロードに変更(v0.4.1)→ 見出しから「管理者」表記を削除(v0.4.2)→ クライアント側生成で絞り込み結果と一致(v0.9.2)**: 前月固定・3 ボタンを廃し、選択中タブ＋期間＋検索/カテゴリ絞り込みの結果をそのまま全件出力。全 5 タブ対応・ファイル名に期間反映。
  - **PV0 記事の表示(v0.5.0)**: 集計の起点を「GA4 の PV データ」から「WP 公開記事全体」へ反転。期間内に PV の無い記事も PV=0 で末尾に表示(同着内は公開日降順で安定ソート)。
  - **未マッチ pagePath 設定の削除(v0.5.1)**: WP 記事一覧を正とする方式へ一本化したため不要になった「未マッチ pagePath(除外/(不明)として残す)」設定を UI・内部とも完全撤去し、挙動を exclude 固定に。セクション8のパラメータ表からも該当行を削除。
  - **自分の記事タブの CSV を寄稿者に開放(v0.6.0)**: `kind=mine` のみ `edit_posts`(寄稿者以上)で CSV 可(自身の記事に限定され他人のデータは取れない)。それ以外のタブ CSV は従来どおり管理者のみ。REST の permission_callback でも同じ境界を強制。
  - **記事名・投稿者名の検索(v0.7.0)**: クライアント側フィルタ(方式A)。タブ別に検索対象列を自動切替(全体/自分=記事名+投稿者、投稿者別=投稿者、カテゴリ別=カテゴリ)。順位は全体順位を保持。
  - **カテゴリフィルタ(v0.8.0)→ 親子階層対応(v0.9.0)**: 全体/自分の記事タブにカテゴリ選択プルダウン。各記事に表示用 `categories`(所属のみ)とフィルタ用 `filter_cats`(所属＋全祖先)を持たせ、**親カテゴリ指定で子孫カテゴリの記事も含める**。選択肢は階層インデント表示(`category_tree`)。
  - **カテゴリ別PVタブの絞り込みをプルダウン化＋過去期間の未公開記事除外(v0.9.1)**: カテゴリ別PVタブはテキスト検索を廃しカテゴリ選択に統一(親選択で子孫カテゴリ行も表示)。`rank_posts` に期間終了日を渡し「公開日 > 期間終了日」の記事を一覧から除外(過去のランキングが当時の実態に一致)。
  - **発信記事数カードのクリック絞り込み(v0.10.0)**: 全体/自分の記事タブの「発信記事数」カードをトグルにし、クリックで期間内に公開された記事だけに絞り込み(検索・カテゴリと AND・追加通信なし)。
  - **自分の記事タブのサマリー個人スコープ化(v0.10.1)**: mine タブの「総PV数」「発信記事数」を自分の記事だけに絞った数字に(`summary()` に `$only_author_id`/`$posted_end` を追加)。意味を持たない「GA 全体 PV(参考)」カードは mine タブでは非表示。
- **カテゴリ別ドリルダウン(方式B・v1.3.0)**: カテゴリ名クリックで配下記事をまとめた流入元・検索ワードをモーダル表示。`WAR_Aggregate::category_targets()`(カテゴリ＋子孫→paths/urls・cap=200)、流入元は GA4 `inListFilter` で一括、検索ワードは GSC が OR 非対応のため記事ごとに呼び合算(上位 20)。REST `GET /source-category`・`/searchterms-category`、キャッシュ `source_cat_key()`/`gsc_cat_key()`。詳細は 15.6。
- **表示ソート(v1.4.0)**: 列ヘッダクリックで昇順/降順。順位・公開日・PV・記事数が対象。取得済みデータのクライアント側安定ソート、順位列は全体順位を保持。CSV も表示順に連動。
- **投稿者ソート追加・記事数統一・タブ名変更(v1.4.1)**: 投稿者列もソート対象に(日本語ロケール比較)。`posts` 列の表記を全画面「記事数」に統一(旧「投稿数」排除・画面/CSV/PHP)。タブ名「投稿者別投稿数」→「投稿者別記事数」。
- **パースエラー修正(v1.4.2)**: `WAR_GA4::post_run_report()` の docコメント `/**` 欠落による parse error を修正(フェーズ0 リファクタの取りこぼし)。
- **GSC カテゴリの OR 非対応修正(v1.5.0)**: `dimensionFilterGroups.groupType` が `"and"` のみ対応(OR は not yet supported)のため、カテゴリ別検索ワードを「記事ごとに `page=equals` で問い合わせ→`query` 単位で合算(clicks/impressions 加算・position 加重平均)」に変更。対象記事は上位 20 件に制限(`CATEGORY_PAGE_LIMIT`)。初期実装の `groupType:"or"` が HTML(非 JSON)エラーを招いていたのを解消。
- **自分の記事タブは投稿者ソート除外(v1.5.1)**: 全行同一投稿者のため `mine` の投稿者列ソートを外す。
- **カテゴリ別PV列順入替(v1.5.2)**: 「カテゴリ/PV/記事数」→「カテゴリ/記事数/PV」(画面・CSV。ランク基準は PV のまま)。
- **既定ソート列に方向記号(v1.5.3)**: 未操作時もタブ既定のソート列(PV または記事数・降順)に ▼ を表示(`defaultSortFor()`)。
- **順位列の幅調整(v1.5.4)**: 列数の少ないタブで広がる順位列に `war-col-rank`(幅 4.5em・中央寄せ)を付与。
- **流入元に「AI 流入」チャネル(v1.6.0)**: ChatGPT/Perplexity/Gemini/Copilot/Claude 等を `WAR_Source` で正規化し、GA4 上 Referral に分類されるこれらを独自の「AI 流入」チャネルに束ね直す(`is_ai_source()`/`ai_matches()`)。AI 回答リンクからの人間の流入を可視化(クローラーとは別物)。
- **疎通テストに GSC 確認を追加(v1.7.0)**: 設定画面の「疎通テストを実行」で GA4 に加え、GSC 連携有効時は GSC の疎通も確認。`WAR_GSC::diag_probe()`(page フィルタ無し・2〜9 日前・rowLimit=1 の最小クエリ、0 件でも接続成功)。`/diag` 応答に GSC 関連フィールドを追加し UI は GA4・GSC の 2 行表示。
- **構成図の更新(v1.7.0 反映)**: `docs/architecture.svg`／`.png` を現行実装に更新(カテゴリ別ルート・表示ソート・AI 流入・GSC 疎通テスト・記事数統一を反映。タイトルの「AWS なし」表記を削除、見出しを「Google Cloud(無料 API)」に、矢印を各 API ボックスへ直接接続)。
- **サマリーのカテゴリ連動(v1.8.0)**: 全体/自分の記事タブで、カテゴリ/検索/公開期間の絞り込みに連動して「総PV数」「発信記事数」カードもその絞り込み後の数字に再計算する。クライアント側(`admin.js`)で絞り込み後の `pager.items` から集計(総PV=pv 合計・発信記事数=期間内公開の行数)。絞り込み解除でサーバー返却の全体値に戻す(`serverSummary` を保持)。絞り込み中は意味を持たない「GA 全体 PV(参考)」カードを非表示にし、PV カードのサブ表記を「絞り込み中の合計」に。追加 API 呼び出しなし。
- **長期間取得の安定化(v1.9.0)**: 集計期間を長くすると `SyntaxError: Unexpected token '<', "<!DOCTYPE "...`(サーバー側 PHP の時間/メモリ超過で HTML エラーページが返り JSON パース失敗)で取得失敗する事象を解消。GA4 の PV 取得を `limit:100000` の一括から `offset`/`limit` の**分割取得**(1 ページ 1 万行・累計 20 万行上限)に変更し `[pagePath => pv]` に逐次合算、GA4 HTTP タイムアウトを 20→45 秒、集計入口で `wp_raise_memory_limit('admin')`＋`set_time_limit(120)`。旧 `rows_to_map()` は `fold_rows_into_map()` に置換。詳細は 13.2。
- **クイック範囲に「今日」「昨日」を追加(v1.10.0)**: 開始日・終了日とも同日で取得。日付はブラウザのローカル日付で計算(`setRange()` に `today`/`yesterday`)。GA4 は当日分が未確定で少なめに出ることがあり、GSC は 2〜3 日遅れのため検索ワードは空になる。
- **安定版 v2.0.0(GitHub 公開)**: 機能の追加・変更は無く、公開に向けたドキュメント整備とメタ情報の更新。
  - バージョンを 2.0.0 に更新(ヘッダ `Version:`・`WAR_VERSION`・`readme.txt` の `Stable tag`)。プラグインヘッダに `License URI`・`Requires at least` を追加し、説明文を現行機能に合わせた。
  - `LICENSE`(GPL v2)・`SECURITY.md`(鍵の保管方式と限界・漏洩時の影響・推奨運用・報告方法)を追加。`README.md` を全面更新(GSC 連携・ドリルダウン・ソート・AI 流入・設定項目・アップグレード・zip のビルド手順)。`.gitignore` に `.kiro/` を追加。
  - 本書も現行仕様に整合させた(CSV を「表示中の内容をクライアント生成・全 5 タブ・自分の記事は寄稿者可」に、ウィジェット既定を上位 5 件に、クイック範囲・権限表・ディレクトリ構成・コスト(Search Console API を追加)・「投稿数」→「記事数」表記など)。
