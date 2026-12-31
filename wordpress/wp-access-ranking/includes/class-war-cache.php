<?php
/**
 * Transient キャッシュ + GA4 日次呼び出し上限(クォータ・コスト暴走防止)。
 *
 * - ランキング結果は range 単位でキャッシュ。
 *   TTL は「終了日が今日を含む(= データ変動中)」なら短め、過去で閉じた範囲なら長め。
 * - GA4 の実呼び出し回数を日次カウントし、上限超過時は呼び出しを拒否してキャッシュのみ応答させる。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Cache {

	const RESULT_PREFIX = 'war_rank_';     // ランキング結果 Transient の接頭辞
	const SOURCE_PREFIX = 'war_src_';      // 記事別流入元(ドリルダウン)Transient の接頭辞
	const GSC_PREFIX    = 'war_gsc_';      // 記事別検索ワード(GSC)Transient の接頭辞
	const TREND_PREFIX  = 'war_trend_';    // 記事別・カテゴリ別 PV 推移(日別)Transient の接頭辞
	const DAILY_PREFIX  = 'war_ga4_calls_'; // 日次カウンタ Transient の接頭辞

	/**
	 * ランキング結果のキャッシュキー(範囲・種別・件数・プロパティで一意)。
	 *
	 * @param string $type
	 * @param string $start YYYY-MM-DD
	 * @param string $end   YYYY-MM-DD
	 * @param int    $limit
	 * @param string $property_id
	 * @return string
	 */
	public static function result_key( $type, $start, $end, $limit, $property_id ) {
		// プラグインバージョンを含めることで、結果の構造が変わる更新のたびに
		// 旧構造のキャッシュ(例: posted/url 欠落)を自動的に無効化する。
		$ver = defined( 'WAR_VERSION' ) ? WAR_VERSION : '0';
		$raw = implode( '|', array( $ver, $type, $start, $end, (int) $limit, $property_id ) );
		return self::RESULT_PREFIX . md5( $raw );
	}

	/**
	 * 記事別流入元のキャッシュキー(パス・範囲・プロパティで一意)。
	 * 構造変更で自動失効させるためプラグインバージョンも含める。
	 *
	 * @param string $path  記事の pagePath。
	 * @param string $start YYYY-MM-DD
	 * @param string $end   YYYY-MM-DD
	 * @param string $property_id
	 * @return string
	 */
	public static function source_key( $path, $start, $end, $property_id ) {
		$ver = defined( 'WAR_VERSION' ) ? WAR_VERSION : '0';
		$raw = implode( '|', array( $ver, (string) $path, $start, $end, $property_id ) );
		return self::SOURCE_PREFIX . md5( $raw );
	}

	/**
	 * 記事別検索ワード(GSC)のキャッシュキー(URL・範囲・siteUrl で一意)。
	 * 構造変更で自動失効させるためプラグインバージョンも含める。
	 *
	 * @param string $page_url 記事のフル URL。
	 * @param string $start    YYYY-MM-DD
	 * @param string $end      YYYY-MM-DD
	 * @param string $site_url GSC siteUrl。
	 * @return string
	 */
	public static function gsc_key( $page_url, $start, $end, $site_url ) {
		$ver = defined( 'WAR_VERSION' ) ? WAR_VERSION : '0';
		$raw = implode( '|', array( $ver, (string) $page_url, $start, $end, (string) $site_url ) );
		return self::GSC_PREFIX . md5( $raw );
	}

	/**
	 * カテゴリ別流入元のキャッシュキー(カテゴリ名・範囲・プロパティで一意)。
	 *
	 * @param string $category カテゴリ名。
	 * @param string $start    YYYY-MM-DD
	 * @param string $end      YYYY-MM-DD
	 * @param string $property_id
	 * @return string
	 */
	public static function source_cat_key( $category, $start, $end, $property_id ) {
		$ver = defined( 'WAR_VERSION' ) ? WAR_VERSION : '0';
		$raw = implode( '|', array( $ver, 'cat', (string) $category, $start, $end, $property_id ) );
		return self::SOURCE_PREFIX . md5( $raw );
	}

	/**
	 * カテゴリ別検索ワード(GSC)のキャッシュキー(カテゴリ名・範囲・siteUrl で一意)。
	 *
	 * @param string $category カテゴリ名。
	 * @param string $start    YYYY-MM-DD
	 * @param string $end      YYYY-MM-DD
	 * @param string $site_url GSC siteUrl。
	 * @return string
	 */
	public static function gsc_cat_key( $category, $start, $end, $site_url ) {
		$ver = defined( 'WAR_VERSION' ) ? WAR_VERSION : '0';
		$raw = implode( '|', array( $ver, 'cat', (string) $category, $start, $end, (string) $site_url ) );
		return self::GSC_PREFIX . md5( $raw );
	}

	/**
	 * 記事別 PV 推移(日別)のキャッシュキー(パス・範囲・プロパティで一意)。
	 * 構造変更で自動失効させるためプラグインバージョンも含める。
	 *
	 * @param string $path  記事の pagePath。
	 * @param string $start YYYY-MM-DD
	 * @param string $end   YYYY-MM-DD
	 * @param string $property_id
	 * @return string
	 */
	public static function trend_key( $path, $start, $end, $property_id ) {
		$ver = defined( 'WAR_VERSION' ) ? WAR_VERSION : '0';
		$raw = implode( '|', array( $ver, (string) $path, $start, $end, $property_id ) );
		return self::TREND_PREFIX . md5( $raw );
	}

	/**
	 * カテゴリ別 PV 推移(日別)のキャッシュキー(カテゴリ名・範囲・プロパティで一意)。
	 *
	 * @param string $category カテゴリ名。
	 * @param string $start    YYYY-MM-DD
	 * @param string $end      YYYY-MM-DD
	 * @param string $property_id
	 * @return string
	 */
	public static function trend_cat_key( $category, $start, $end, $property_id ) {
		$ver = defined( 'WAR_VERSION' ) ? WAR_VERSION : '0';
		$raw = implode( '|', array( $ver, 'cat', (string) $category, $start, $end, $property_id ) );
		return self::TREND_PREFIX . md5( $raw );
	}

	/**
	 * キャッシュ取得。無ければ null。
	 *
	 * @param string $key
	 * @return array|null
	 */
	public static function get( $key ) {
		$v = get_transient( $key );
		return is_array( $v ) ? $v : null;
	}

	/**
	 * キャッシュ保存。TTL は end がサイトの「今日」を含むかで使い分ける。
	 *
	 * @param string $key
	 * @param array  $value
	 * @param string $end   YYYY-MM-DD(この範囲の終了日)
	 * @return void
	 */
	public static function set( $key, array $value, $end ) {
		$ttl = self::ttl_for_end( $end );
		set_transient( $key, $value, $ttl );
	}

	/**
	 * 終了日に応じた TTL(秒)。今日以降を含むなら短め、過去で閉じていれば長め。
	 *
	 * @param string $end YYYY-MM-DD
	 * @return int
	 */
	public static function ttl_for_end( $end ) {
		$today = current_time( 'Y-m-d' ); // サイトのタイムゾーン基準
		$open  = ( $end >= $today );      // 文字列比較で可(YYYY-MM-DD は辞書順=日付順)
		if ( $open ) {
			return (int) get_option( WAR_OPT_CACHE_TTL_OPEN, WAR_DEFAULT_TTL_OPEN );
		}
		return (int) get_option( WAR_OPT_CACHE_TTL_CLOSED, WAR_DEFAULT_TTL_CLOSED );
	}

	/**
	 * GA4 を実呼び出ししてよいか(日次上限の判定)。
	 *
	 * @return bool true=呼び出し可
	 */
	public static function can_call_ga4() {
		$cap = (int) get_option( WAR_OPT_GA4_DAILY_CAP, WAR_DEFAULT_GA4_DAILY_CAP );
		if ( $cap <= 0 ) {
			return true; // 0/未設定 = 無制限扱い
		}
		return self::today_calls() < $cap;
	}

	/**
	 * GA4 実呼び出しを 1 回記録(日次カウンタを加算)。
	 *
	 * @return void
	 */
	public static function record_ga4_call() {
		$key   = self::daily_key();
		$count = (int) get_transient( $key );
		// 日付境界までの残り秒を TTL にして翌日に自然リセット。
		$ttl = self::seconds_until_midnight();
		set_transient( $key, $count + 1, $ttl );
	}

	/**
	 * 本日の GA4 実呼び出し回数。
	 *
	 * @return int
	 */
	public static function today_calls() {
		return (int) get_transient( self::daily_key() );
	}

	/**
	 * 本日分の日次カウンタ Transient キー。
	 *
	 * @return string
	 */
	private static function daily_key() {
		return self::DAILY_PREFIX . current_time( 'Ymd' );
	}

	/**
	 * サイトのタイムゾーンで「今日の終わり」までの残り秒。
	 *
	 * @return int
	 */
	private static function seconds_until_midnight() {
		$now = (int) current_time( 'timestamp' );
		$end_of_day = (int) current_time( 'timestamp' ) - ( $now % DAY_IN_SECONDS ) + DAY_IN_SECONDS;
		$remain = $end_of_day - $now;
		return max( MINUTE_IN_SECONDS, $remain );
	}
}
