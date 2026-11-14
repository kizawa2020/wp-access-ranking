<?php
/**
 * Google サービスアカウント認証(GA4 / GSC 共通)。
 *
 * サービスアカウント JSON の private_key で JWT(RS256)を署名し、
 * oauth2.googleapis.com/token でアクセストークンへ交換する。取得したトークンは
 * scope ごとに Transient キャッシュする(GA4 と GSC で別トークンになるため、
 * client_email + scope でキーを分離する)。
 *
 * PHP 標準の openssl_sign + wp_remote_post のみ使用。Composer / 公式 SDK は不要。
 *
 * この認証ロジックは当初 WAR_GA4 に閉じていたが、GSC(Search Console API)連携で
 * scope を webmasters.readonly に切り替えて同じ流れを使うため、独立クラスへ切り出した。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Google_Auth {

	const TOKEN_URL       = 'https://oauth2.googleapis.com/token';
	const TOKEN_PREFIX    = 'war_gtoken_'; // scope 別アクセストークン Transient の接頭辞

	/** @var array{client_email:string,private_key:string} */
	private $sa;

	/**
	 * @param array $sa_key サービスアカウント JSON をデコードした連想配列。
	 * @throws RuntimeException 必須フィールド欠如時。
	 */
	public function __construct( array $sa_key ) {
		if ( empty( $sa_key['client_email'] ) || empty( $sa_key['private_key'] ) ) {
			throw new RuntimeException( 'サービスアカウント JSON に client_email / private_key がありません。' );
		}
		$this->sa = array(
			'client_email' => (string) $sa_key['client_email'],
			'private_key'  => (string) $sa_key['private_key'],
		);
	}

	/**
	 * 指定 scope のアクセストークンを取得する(scope 別に Transient 55 分キャッシュ)。
	 *
	 * @param string $scope OAuth2 スコープ(例 https://www.googleapis.com/auth/analytics.readonly)。
	 * @return string
	 * @throws RuntimeException 認証エラー時(意味のあるメッセージ)。
	 */
	public function get_access_token( $scope ) {
		$scope = (string) $scope;
		$tkey  = self::TOKEN_PREFIX . md5( $this->sa['client_email'] . '|' . $scope );

		$cached = get_transient( $tkey );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$assertion = $this->build_signed_jwt( $scope );

		$res = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $assertion,
				),
			)
		);

		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'トークン取得に失敗しました: ' . $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( 200 !== $code || empty( $json['access_token'] ) ) {
			$desc = is_array( $json ) && isset( $json['error_description'] )
				? (string) $json['error_description']
				: 'HTTP ' . $code;
			throw new RuntimeException( 'アクセストークンを取得できません(' . $desc . ')。サービスアカウント鍵と権限を確認してください。' );
		}

		$token   = (string) $json['access_token'];
		$expires = isset( $json['expires_in'] ) ? (int) $json['expires_in'] : 3600;
		// 期限より少し短め(55 分相当、最低 60 秒)にキャッシュ。
		$ttl = max( 60, min( 55 * MINUTE_IN_SECONDS, $expires - 300 ) );
		set_transient( $tkey, $token, $ttl );

		return $token;
	}

	/**
	 * サービスアカウントの JWT(RS256)を生成して署名する。
	 *
	 * @param string $scope 要求スコープ。
	 * @return string signed JWT (header.claim.signature)
	 * @throws RuntimeException 署名失敗時。
	 */
	private function build_signed_jwt( $scope ) {
		$now    = time();
		$header = array( 'alg' => 'RS256', 'typ' => 'JWT' );
		$claim  = array(
			'iss'   => $this->sa['client_email'],
			'scope' => (string) $scope,
			'aud'   => self::TOKEN_URL,
			'iat'   => $now,
			'exp'   => $now + 3600,
		);

		$signing_input = $this->b64url( wp_json_encode( $header ) )
			. '.' . $this->b64url( wp_json_encode( $claim ) );

		$signature = '';
		$ok = openssl_sign( $signing_input, $signature, $this->sa['private_key'], OPENSSL_ALGO_SHA256 );
		if ( ! $ok ) {
			throw new RuntimeException( 'JWT 署名に失敗しました。サービスアカウントの private_key が不正か、openssl 拡張が無効です。' );
		}

		return $signing_input . '.' . $this->b64url( $signature );
	}

	/**
	 * base64url エンコード(パディング無し)。
	 *
	 * @param string $data
	 * @return string
	 */
	private function b64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
