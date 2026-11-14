# WP Access Ranking v2.0.0

GA4 の記事別アクセスランキングを、WordPress の管理画面で執筆者向けに見せるプラグインの**初の公開リリース（安定版）**です。
記事名・カテゴリ名をクリックすると、**流入元（GA4）** と **検索ワード（Google Search Console）** もポップアップで確認できます。

> **English:** First public stable release of a WordPress plugin that shows per-article GA4 access rankings to authors in wp-admin,
> with drill-down popups for traffic sources (GA4) and search queries (Search Console). Self-contained, no Composer dependencies. GPL-2.0-or-later.

## ハイライト

- **ランキング 5 種**: 全体 / 投稿者別PV / 投稿者別記事数 / カテゴリ別PV / 自分の記事。任意の日付範囲で表示。
- **ドリルダウン**: 記事名またはカテゴリ名のクリックで、流入元（チャネル → 参照元の 2 段）と検索ワード（クリック・表示回数・CTR・掲載順位）をポップアップ表示。
  ChatGPT / Perplexity / Gemini などの AI サービス経由の訪問は、独自の **「AI 流入」チャネル**として表示します。
- **絞り込みに連動するサマリー**: 総PV数・発信記事数が、カテゴリ・検索・公開期間の絞り込み結果に合わせて再計算されます。
- **表示ソート**: 順位・公開日・投稿者・PV・記事数の列ヘッダをクリックで並べ替え。CSV も表示中の並びで出力。
- **長い期間でも安定**: GA4 の取得を分割して集計するため、期間を長くしてもタイムアウトやメモリ超過で落ちにくくなっています。
- **依存ライブラリ不要**: Composer 不要。zip を入れるだけで動作し、GA4 / Search Console は PHP から直接呼び出します。

## 主な機能

| 分野 | 内容 |
|---|---|
| ランキング | 5 タブ、クイック範囲（今日 / 昨日 / 過去7日 / 過去30日 / 今月 / 先月 / 今年 / 去年）と手動の日付指定、1 ページ 50 件のページネーション、同着は標準競技順位 |
| 絞り込み | 記事名・投稿者名の検索、カテゴリ選択（上位カテゴリを選ぶと配下カテゴリの記事も含む）、「期間内に公開された記事のみ」 |
| ドリルダウン | 記事別・カテゴリ別の流入元（GA4）と検索ワード（GSC・任意）。遅延取得とキャッシュで API 呼び出しを最小化 |
| 出力 | CSV ダウンロード（表示中の内容をそのまま・UTF-8 BOM 付き）、ダッシュボードウィジェット |
| 運用 | GA4 / GSC の疎通テスト、Transient キャッシュ、日次の API 呼び出し上限、範囲上限日数の設定 |
| 権限 | 閲覧・ドリルダウンは寄稿者以上、設定は管理者、CSV は管理者（「自分の記事」のみ寄稿者可）。REST 側でも同じ境界を強制 |

## 動作要件

- WordPress 6.0 以上 / PHP 7.4 以上
- PHP `openssl` 拡張が有効、WordPress から外向き HTTPS 通信が可能
- GA4 プロパティと、読み取り用の Google サービスアカウント（GA4「閲覧者」）
- 検索ワードを使う場合は、Search Console のプロパティと、同じサービスアカウントの Search Console への追加（「制限付き」）

## インストール

1. 下記の `wp-access-ranking.zip` をダウンロード。
2. WP 管理画面 →「プラグイン」→「新規追加」→「プラグインのアップロード」で導入し、有効化。
3. 「アクセスランキング」→「設定」で GA4 プロパティ ID とサービスアカウント JSON を登録。
4. 「疎通テスト」で接続を確認。

サービスアカウントの作成、GA4 / Search Console への追加、検索ワード（GSC 連携）の設定は、[README](https://github.com/kizawa2020/wp-access-ranking/blob/main/README.md) に手順があります。

## 既存の v1.x からのアップグレード

- zip を**上書きインストール**するだけで更新できます。プラグインの識別子（ディレクトリ名・メインファイル名・Text Domain・REST 名前空間・設定のキー）は v1.0.0 から変わらないため、**設定（鍵・プロパティ ID など）は引き継がれます**。
- 結果キャッシュは更新時に自動で無効になります。画面が古いままのときは、ブラウザでスーパーリロード（Ctrl+Shift+R）してください。
- 検索ワード（GSC 連携）は**既定でオフ**です。使う場合のみ設定画面で有効にします。
- v2.0.0 は v1.10.0 から機能の追加・変更はありません（ドキュメントとメタ情報の整備のみ）。

## 知っておいてほしいこと

- **検索ワード（GSC）のデータの性質**: 反映が 2〜3 日遅れで、表示回数が少ない検索語は省略され、取得できるのは約 16 か月までです。「今日」「昨日」では検索ワードは空になります。表示されたがクリックされなかった検索語は、クリック 0・CTR 0.0% と表示されます（正常です）。
- **カテゴリ別の検索ワード**: GSC が複数ページの一括取得に対応していないため、記事ごとに取得して合算します。対象は配下記事の先頭 20 件までです。
- **集計期間**: 手動指定で「範囲上限日数」（既定 4000 日）まで指定できます。実際に取得できる期間は Google 側のデータ保持に依存します。
- **鍵の保管**: サービスアカウント鍵は暗号化して DB に保存します。DB 単体の流出には有効ですが、サーバー自体への侵入には対抗できません。鍵の権限は読み取り専用に留めてください。詳細は [SECURITY.md](https://github.com/kizawa2020/wp-access-ranking/blob/main/SECURITY.md) を参照。
- **記事数の目安**: 〜1 万記事は問題なし。1 万〜5 万記事はキャッシュ切れ時の初回集計が重くなるため、`memory_limit` 256M 以上を推奨します。

## ダウンロード

| ファイル | 内容 |
|---|---|
| `wp-access-ranking.zip` | プラグイン本体（WordPress の管理画面からアップロードして導入） |

SHA-256:

```
5bb51717b2905e22ce90cd29f3382be5906fd9ae410205f25ad9291e00ae7124  wp-access-ranking.zip
```

## ドキュメント

- [README](https://github.com/kizawa2020/wp-access-ranking/blob/main/README.md)（機能・セットアップ・設定項目）
- [変更履歴（CHANGELOG）](https://github.com/kizawa2020/wp-access-ranking/blob/main/docs/CHANGELOG.md)（v0.1.0〜v2.0.0）
- [設計仕様書](https://github.com/kizawa2020/wp-access-ranking/blob/main/docs/design.md)
- [SECURITY.md](https://github.com/kizawa2020/wp-access-ranking/blob/main/SECURITY.md)（鍵の保管方式・報告方法）

## ライセンス

GPL v2 or later（[LICENSE](https://github.com/kizawa2020/wp-access-ranking/blob/main/LICENSE)）。
