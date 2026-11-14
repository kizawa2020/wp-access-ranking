=== WP Access Ranking ===
Contributors: tomotaka
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

GA4 のアクセスデータと WordPress の記事データ(著者・投稿日・カテゴリ)を突き合わせ、
記事別アクセスランキングを執筆者向けに表示する。流入元(GA4)・検索ワード(Search Console)の
ドリルダウン付き。プラグイン単体で完結し、外部のインフラは不要。

== 導入 ==
1. 本プラグインを管理画面からアップロードして有効化。
2. 管理メニュー「アクセスランキング」→「設定」で
   GA4 プロパティ ID とサービスアカウント JSON を登録。
3. 「疎通テストを実行」で GA4 接続を確認。
4. (任意)検索ワードを表示する場合は、設定画面で「検索ワード(GSC 連携)」を有効化し
   Search Console のプロパティ(siteUrl)を入力。事前に Search Console API の有効化と、
   同じサービスアカウントの Search Console へのユーザー追加が必要。

サーバー前提: PHP openssl 拡張が有効 / WordPress から外向き HTTPS 通信が可能。

詳細な手順・設計は、リポジトリの README.md と docs/ を参照。

== 主な機能 ==
- ランキング 5 種: 全体 / 投稿者別PV / 投稿者別記事数 / カテゴリ別PV / 自分の記事。
- クイック範囲(今日 / 昨日 / 過去7日 / 過去30日 / 今月 / 先月 / 今年 / 去年)と手動の日付指定。
- 検索・カテゴリ階層フィルタ・列ヘッダの表示ソート・1 ページ 50 件のページネーション。
- 絞り込みに連動するサマリー(総PV数・発信記事数)。
- 記事名・カテゴリ名クリックで、流入元(GA4・AI 流入チャネルを含む)と検索ワード(Search Console)をポップアップ表示。
- CSV ダウンロード(表示中の内容をそのまま。「自分の記事」タブは寄稿者も可)、ダッシュボードウィジェット、GA4 / GSC の疎通テスト。

== 変更履歴 ==
変更履歴は、リポジトリの docs/CHANGELOG.md を参照。
