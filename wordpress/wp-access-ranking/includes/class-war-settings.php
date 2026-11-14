<?php
/**
 * 設定管理: GA4 プロパティ ID・サービスアカウント JSON(暗号化保存)・各種しきい値。
 *
 * サービスアカウント JSON は wp_options に autoload=no で、AUTH_KEY/AUTH_SALT 由来キーで
 * openssl 暗号化して保存する(平文 DB 保存を避ける)。画面には鍵本体を再表示しない。
 *
 * 本クラスは「保存された設定の読み出し」と「GA4 クライアント生成」を担い、
 * 管理 UI(設定フォーム描画)は class-war-admin.php 側が本クラスの静的 API を使う。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Settings {

	const CIPHER = 'aes-256-cbc';

	/** @var WAR_Settings|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * 設定フィールドを登録(保存時の暗号化を含む)。
	 */
	public function register_settings() {
		register_setting(
			'war_settings',
			WAR_OPT_PROPERTY_ID,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_property_id' ),
				'default'           => '',
			)
		);
		register_setting(
			'war_settings',
			WAR_OPT_SLUG_REGEX,
			array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => WAR_DEFAULT_SLUG_REGEX )
		);
		register_setting(
			'war_settings',
			WAR_OPT_CACHE_TTL_OPEN,
			array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => WAR_DEFAULT_TTL_OPEN )
		);
		register_setting(
			'war_settings',
			WAR_OPT_CACHE_TTL_CLOSED,
			array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => WAR_DEFAULT_TTL_CLOSED )
		);
		register_setting(
			'war_settings',
			WAR_OPT_GA4_DAILY_CAP,
			array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => WAR_DEFAULT_GA4_DAILY_CAP )
		);
		register_setting(
			'war_settings',
			WAR_OPT_MAX_RANGE_DAYS,
			array( 'type' => 'integer', 'sanitize_callback' => 'absint', 'default' => WAR_DEFAULT_MAX_RANGE_DAYS )
		);
		register_setting(
			'war_settings',
			WAR_OPT_GSC_ENABLED,
			array( 'type' => 'boolean', 'sanitize_callback' => array( $this, 'sanitize_bool' ), 'default' => false )
		);
		register_setting(
			'war_settings',
			WAR_OPT_GSC_SITE_URL,
			array( 'type' => 'string', 'sanitize_callback' => array( $this, 'sanitize_gsc_site_url' ), 'default' => '' )
		);
		// サービスアカウント JSON は専用処理(貼り付け値を暗号化して autoload=no 保存)。
		// register_setting は使わず、admin-post の保存ハンドラで扱う(class-war-admin)。
	}

	/**
	 * プロパティ ID は数字のみに正規化。
	 */
	public function sanitize_property_id( $value ) {
		return preg_replace( '/[^0-9]/', '', (string) $value );
	}

	/**
	 * チェックボックス値を真偽へ(未チェックは値が来ないため false)。
	 */
	public function sanitize_bool( $value ) {
		return ! empty( $value ) ? 1 : 0;
	}

	/**
	 * GSC siteUrl を正規化。sc-domain: 形式はそのまま、URL 形式は esc_url_raw。
	 */
	public function sanitize_gsc_site_url( $value ) {
		$v = trim( (string) $value );
		if ( '' === $v ) {
			return '';
		}
		if ( 0 === stripos( $v, 'sc-domain:' ) ) {
			// ドメインプロパティ。前置詞は小文字化し、以降はそのまま。
			return 'sc-domain:' . substr( $v, strlen( 'sc-domain:' ) );
		}
		return esc_url_raw( $v );
	}

	// ---------- 読み出し系(他クラスが使う静的 API) ----------

	public static function property_id() {
		return (string) get_option( WAR_OPT_PROPERTY_ID, '' );
	}

	public static function max_range_days() {
		return (int) get_option( WAR_OPT_MAX_RANGE_DAYS, WAR_DEFAULT_MAX_RANGE_DAYS );
	}

	/**
	 * サービスアカウント鍵が設定済みか。
	 */
	public static function has_sa_key() {
		return '' !== (string) get_option( WAR_OPT_SA_KEY_ENC, '' );
	}

	/**
	 * 設定済み鍵の client_email を返す(表示用。無ければ空)。
	 */
	public static function sa_client_email() {
		$key = self::load_sa_key();
		return ( is_array( $key ) && ! empty( $key['client_email'] ) ) ? (string) $key['client_email'] : '';
	}

	/**
	 * GA4 クライアントを生成する。未設定・復号失敗時は例外。
	 *
	 * @return WAR_GA4
	 * @throws RuntimeException
	 */
	public static function make_ga4_client() {
		$key = self::load_sa_key();
		if ( ! is_array( $key ) ) {
			throw new RuntimeException( 'サービスアカウント鍵が未設定、または復号に失敗しました。設定ページで再登録してください。' );
		}
		return new WAR_GA4( $key );
	}

	// ---------- GSC(検索ワード)設定 ----------

	/**
	 * 検索ワード(GSC)機能が有効か。
	 */
	public static function gsc_enabled() {
		return (bool) get_option( WAR_OPT_GSC_ENABLED, false );
	}

	/**
	 * GSC の siteUrl(URL プレフィックス型 or sc-domain:)。未設定なら空。
	 */
	public static function gsc_site_url() {
		return (string) get_option( WAR_OPT_GSC_SITE_URL, '' );
	}

	/**
	 * 検索ワード機能が「使える状態」か(有効 かつ siteUrl 設定済み かつ 鍵設定済み)。
	 */
	public static function gsc_ready() {
		return self::gsc_enabled() && '' !== self::gsc_site_url() && self::has_sa_key();
	}

	/**
	 * GSC クライアントを生成する。未設定・復号失敗時は例外。
	 *
	 * @return WAR_GSC
	 * @throws RuntimeException
	 */
	public static function make_gsc_client() {
		$key = self::load_sa_key();
		if ( ! is_array( $key ) ) {
			throw new RuntimeException( 'サービスアカウント鍵が未設定、または復号に失敗しました。設定ページで再登録してください。' );
		}
		return new WAR_GSC( $key );
	}

	// ---------- 鍵の暗号化保存/復号 ----------

	/**
	 * サービスアカウント JSON(生文字列)を検証・暗号化して autoload=no で保存。
	 *
	 * @param string $json_raw
	 * @return true|WP_Error
	 */
	public static function save_sa_key( $json_raw ) {
		$json_raw = trim( (string) $json_raw );
		if ( '' === $json_raw ) {
			// 空保存はクリア扱い。
			update_option( WAR_OPT_SA_KEY_ENC, '', false );
			return true;
		}
		$parsed = json_decode( $json_raw, true );
		if ( ! is_array( $parsed ) || empty( $parsed['client_email'] ) || empty( $parsed['private_key'] ) ) {
			return new WP_Error( 'war_bad_key', 'サービスアカウント JSON が不正です(client_email / private_key が必要)。' );
		}
		$enc = self::encrypt( $json_raw );
		if ( false === $enc ) {
			return new WP_Error( 'war_enc_fail', '鍵の暗号化に失敗しました(openssl 拡張を確認してください)。' );
		}
		// autoload=no で保存。
		update_option( WAR_OPT_SA_KEY_ENC, $enc, false );
		return true;
	}

	/**
	 * 保存済み鍵を復号して連想配列で返す。無効なら null。
	 *
	 * @return array|null
	 */
	public static function load_sa_key() {
		$enc = (string) get_option( WAR_OPT_SA_KEY_ENC, '' );
		if ( '' === $enc ) {
			return null;
		}
		$plain = self::decrypt( $enc );
		if ( false === $plain ) {
			return null;
		}
		$parsed = json_decode( $plain, true );
		return is_array( $parsed ) ? $parsed : null;
	}

	/**
	 * AUTH_KEY/AUTH_SALT 由来キーで暗号化(iv を前置し base64)。
	 *
	 * @param string $plain
	 * @return string|false
	 */
	private static function encrypt( $plain ) {
		$k = self::derive_key();
		$iv_len = openssl_cipher_iv_length( self::CIPHER );
		if ( false === $iv_len ) {
			return false;
		}
		$iv  = openssl_random_pseudo_bytes( $iv_len );
		$ct  = openssl_encrypt( $plain, self::CIPHER, $k, OPENSSL_RAW_DATA, $iv );
		if ( false === $ct ) {
			return false;
		}
		return base64_encode( $iv . $ct );
	}

	/**
	 * encrypt の逆。
	 *
	 * @param string $b64
	 * @return string|false
	 */
	private static function decrypt( $b64 ) {
		$k = self::derive_key();
		$bin = base64_decode( $b64, true );
		if ( false === $bin ) {
			return false;
		}
		$iv_len = openssl_cipher_iv_length( self::CIPHER );
		if ( false === $iv_len || strlen( $bin ) <= $iv_len ) {
			return false;
		}
		$iv = substr( $bin, 0, $iv_len );
		$ct = substr( $bin, $iv_len );
		return openssl_decrypt( $ct, self::CIPHER, $k, OPENSSL_RAW_DATA, $iv );
	}

	/**
	 * 暗号鍵を WordPress のソルトから導出(32 バイト)。
	 *
	 * @return string
	 */
	private static function derive_key() {
		$seed = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . '|' . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : '' );
		if ( '' === trim( $seed, '|' ) ) {
			// ソルト未定義環境のフォールバック(非推奨だが動作は担保)。
			$seed = wp_salt( 'secure_auth' );
		}
		return hash( 'sha256', $seed, true ); // 32 bytes raw
	}
}
