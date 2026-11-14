<?php
/**
 * Plugin Name: WP Access Ranking
 * Description: GA4 のアクセスデータと WordPress の記事データ(著者・投稿日・カテゴリ)を突き合わせ、記事別アクセスランキングを執筆者向けに表示する。流入元(GA4)・検索ワード(Search Console)のドリルダウン付き。プラグイン単体で完結。
 * Version:     2.0.0
 * Author:      Tomotaka Kizawa
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-access-ranking
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WAR_VERSION', '2.0.0' );
define( 'WAR_PLUGIN_FILE', __FILE__ );
define( 'WAR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WAR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// REST 名前空間。
define( 'WAR_REST_NS', 'war/v1' );

// オプションキー(サイト共通設定)。
define( 'WAR_OPT_PROPERTY_ID', 'war_ga4_property_id' );      // GA4 プロパティ ID(数字)
define( 'WAR_OPT_SA_KEY_ENC', 'war_ga4_sa_key_enc' );        // サービスアカウント JSON(暗号化)・autoload=no
define( 'WAR_OPT_SLUG_REGEX', 'war_slug_regex' );            // pagePath -> slug 抽出正規表現
define( 'WAR_OPT_CACHE_TTL_OPEN', 'war_cache_ttl_open' );    // 当日含む範囲の TTL(秒)
define( 'WAR_OPT_CACHE_TTL_CLOSED', 'war_cache_ttl_closed' );// 過去閉区間の TTL(秒)
define( 'WAR_OPT_GA4_DAILY_CAP', 'war_ga4_daily_cap' );      // GA4 日次呼び出し上限
define( 'WAR_OPT_MAX_RANGE_DAYS', 'war_max_range_days' );    // 1 クエリの最大日数
define( 'WAR_OPT_GSC_ENABLED', 'war_gsc_enabled' );          // 検索ワード(GSC)機能の有効/無効
define( 'WAR_OPT_GSC_SITE_URL', 'war_gsc_site_url' );        // GSC プロパティの siteUrl(URLプレフィックス型 or sc-domain:)

// 既定値。
define( 'WAR_DEFAULT_SLUG_REGEX', '#/([^/?#]+)/?(?:[?#].*)?$#' ); // 末尾セグメントをスラッグとみなす
define( 'WAR_DEFAULT_TTL_OPEN', 3600 );      // 1h
define( 'WAR_DEFAULT_TTL_CLOSED', 86400 );   // 24h
define( 'WAR_DEFAULT_GA4_DAILY_CAP', 200 );
define( 'WAR_DEFAULT_MAX_RANGE_DAYS', 4000 );
define( 'WAR_GSC_LAG_DAYS', 3 ); // GSC のデータ反映遅延(日)。検索ワードの既定終了日は「今日−この日数」。

// ユーザーメタ(ダッシュボードウィジェットの個人設定)。
define( 'WAR_UMETA_DASH_PERIOD', 'war_dash_period_days' );   // 個人の期間(日数)
define( 'WAR_UMETA_DASH_COUNT', 'war_dash_count' );          // 個人の件数

// ダッシュボードウィジェット既定。
define( 'WAR_DASH_DEFAULT_PERIOD', 30 );
define( 'WAR_DASH_DEFAULT_COUNT', 5 );

require_once WAR_PLUGIN_DIR . 'includes/class-war-google-auth.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-ga4.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-gsc.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-cache.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-aggregate.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-source.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-settings.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-rest.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-csv.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-admin.php';
require_once WAR_PLUGIN_DIR . 'includes/class-war-dashboard.php';

add_action(
	'plugins_loaded',
	function () {
		WAR_Settings::instance();
		WAR_Rest::instance();
		WAR_Admin::instance();
		WAR_Dashboard::instance();
	}
);
