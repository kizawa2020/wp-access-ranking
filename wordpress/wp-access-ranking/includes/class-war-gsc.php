<?php
/**
 * Google Search Console (GSC) Search Analytics API クライアント(依存ライブラリ不要)。
 *
 * 記事別の検索ワードを取得する。認証(JWT RS256 署名 → アクセストークン交換)は
 * WAR_Google_Auth に委譲し、scope は webmasters.readonly を使う(GA4 とは別トークン)。
 *
 * 1 記事(page)に絞って query(検索ワード)で集計する:
 *   POST .../webmasters/v3/sites/{siteUrl}/searchAnalytics/query
 *   { dimensions:[query], dimensionFilterGroups:[{filters:[{dimension:page, operator:equals, expression:URL}]}] }
 *
 * GSC 特有の性質: データ反映 2〜3 日遅延・少量データは間引きで省略・保持 16 か月。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_GSC {

	const API_BASE = 'https://searchconsole.googleapis.com/webmasters/v3';
	const SCOPE    = 'https://www.googleapis.com/auth/webmasters.readonly';

	// カテゴリ別検索ワードで GSC を記事ごとに呼ぶ際の対象記事上限(時間・クォータ保護)。
	const CATEGORY_PAGE_LIMIT = 20;

	/** @var WAR_Google_Auth */
	private $auth;

	/**
	 * @param array $sa_key サービスアカウント JSON をデコードした連想配列。
	 * @throws RuntimeException 必須フィールド欠如時。
	 */
	public function __construct( array $sa_key ) {
		$this->auth = new WAR_Google_Auth( $sa_key );
	}

	/**
	 * 1 記事(page)に絞った検索ワード(query 別)を取得する。
	 *
	 * @param string $site_url GSC プロパティの siteUrl。URL プレフィックス型(https://example.com/)
	 *                         または ドメイン型(sc-domain:example.com)。
	 * @param string $page_url 記事のフル URL(page フィルタの expression)。
	 * @param string $start    YYYY-MM-DD。
	 * @param string $end      YYYY-MM-DD。
	 * @param int    $row_limit 取得上限(既定 50)。
	 * @return array<int,array{query:string,clicks:int,impressions:int,ctr:float,position:float}>
	 * @throws RuntimeException 認証・API エラー時(意味のあるメッセージ)。
	 */
	public function query_by_page( $site_url, $page_url, $start, $end, $row_limit = 50 ) {
		$site_url = (string) $site_url;
		if ( '' === $site_url ) {
			throw new RuntimeException( 'GSC の siteUrl が未設定です。設定画面で登録してください。' );
		}
		$page_url = (string) $page_url;
		if ( '' === $page_url ) {
			throw new RuntimeException( '記事 URL が空です。' );
		}

		$token = $this->auth->get_access_token( self::SCOPE );

		$body = array(
			'startDate'             => $start,
			'endDate'               => $end,
			'dimensions'            => array( 'query' ),
			'dimensionFilterGroups' => array(
				array(
					'filters' => array(
						array(
							'dimension'  => 'page',
							'operator'   => 'equals',
							'expression' => $page_url,
						),
					),
				),
			),
			'rowLimit'              => max( 1, (int) $row_limit ),
			'dataState'             => 'final',
		);

		return $this->post_query( $site_url, $body, $token );
	}

	/**
	 * 複数 page(= あるカテゴリ配下の記事群)をまとめて絞った検索ワードを取得する。
	 *
	 * カテゴリ別ドリルダウン(方式B)で使う。dimensionFilterGroups の OR グループに
	 * 各記事 URL の page=equals を並べ、カテゴリ配下をまとめて 1 回で集計する。
	 *
	 * GSC 特有の注意: page × query の粒度で少量データは間引かれるため、カテゴリ合計は
	 * 各記事で間引かれた分を取りこぼし、実数よりやや少なめに出る。
	 *
	 * @param string   $site_url  GSC プロパティの siteUrl。
	 * @param string[] $page_urls 記事フル URL の配列。
	 * @param string   $start     YYYY-MM-DD。
	 * @param string   $end       YYYY-MM-DD。
	 * @param int      $row_limit 取得上限(既定 50)。
	 * @return array<int,array{query:string,clicks:int,impressions:int,ctr:float,position:float}>
	 * @throws RuntimeException 認証・API エラー時。
	 */
	public function query_by_pages( $site_url, array $page_urls, $start, $end, $row_limit = 50 ) {
		$site_url = (string) $site_url;
		if ( '' === $site_url ) {
			throw new RuntimeException( 'GSC の siteUrl が未設定です。設定画面で登録してください。' );
		}
		$page_urls = array_values( array_unique( array_filter( array_map( 'strval', $page_urls ), static function ( $u ) {
			return '' !== $u;
		} ) ) );
		if ( empty( $page_urls ) ) {
			return array();
		}

		// GSC の dimensionFilterGroups は groupType="and" のみ対応で、OR(複数 page を
		// 1 クエリで union)はできない(公式仕様: "or" は not yet supported)。
		// そこで記事 URL ごとに page=equals で 1 回ずつ問い合わせ、query 単位で合算する。
		// 呼び出し回数・実行時間の暴発を防ぐため、対象 URL は $max_pages 件で打ち切る。
		$max_pages = self::CATEGORY_PAGE_LIMIT;
		if ( count( $page_urls ) > $max_pages ) {
			$page_urls = array_slice( $page_urls, 0, $max_pages );
		}

		$token = $this->auth->get_access_token( self::SCOPE );

		// query => 合算結果(clicks/impressions は加算、position は impressions 加重平均)。
		$agg = array();
		foreach ( $page_urls as $u ) {
			$body = array(
				'startDate'             => $start,
				'endDate'               => $end,
				'dimensions'            => array( 'query' ),
				'dimensionFilterGroups' => array(
					array(
						'groupType' => 'and',
						'filters'   => array(
							array(
								'dimension'  => 'page',
								'operator'   => 'equals',
								'expression' => $u,
							),
						),
					),
				),
				'rowLimit'              => max( 1, (int) $row_limit ),
				'dataState'             => 'final',
			);

			$rows = $this->post_query( $site_url, $body, $token );
			foreach ( $rows as $r ) {
				$q = $r['query'];
				if ( ! isset( $agg[ $q ] ) ) {
					$agg[ $q ] = array(
						'query'       => $q,
						'clicks'      => 0,
						'impressions' => 0,
						'pos_weight'  => 0.0, // position × impressions の総和。
					);
				}
				$agg[ $q ]['clicks']      += (int) $r['clicks'];
				$agg[ $q ]['impressions'] += (int) $r['impressions'];
				$agg[ $q ]['pos_weight']  += (float) $r['position'] * (int) $r['impressions'];
			}
		}

		$out = array();
		foreach ( $agg as $a ) {
			$imp = (int) $a['impressions'];
			$out[] = array(
				'query'       => $a['query'],
				'clicks'      => (int) $a['clicks'],
				'impressions' => $imp,
				'ctr'         => ( $imp > 0 ) ? ( (float) $a['clicks'] / $imp ) : 0.0,
				'position'    => ( $imp > 0 ) ? ( (float) $a['pos_weight'] / $imp ) : 0.0,
			);
		}
		// クリック降順に整列し、上位 $row_limit 件に揃える。
		usort(
			$out,
			static function ( $x, $y ) {
				return $y['clicks'] <=> $x['clicks'];
			}
		);
		if ( count( $out ) > (int) $row_limit ) {
			$out = array_slice( $out, 0, (int) $row_limit );
		}
		return $out;
	}

	/**
	 * 疎通テスト用の最小プローブ。page フィルタ無しで直近 1 日を 1 行だけ問い合わせ、
	 * 認証(サービスアカウント権限)と siteUrl の到達性を確認する。
	 *
	 * データ 0 件でも「接続成功・該当データなし」として扱う(間引き/反映遅延のため正常)。
	 *
	 * @param string $site_url GSC プロパティの siteUrl。
	 * @param string $start    YYYY-MM-DD。
	 * @param string $end      YYYY-MM-DD。
	 * @return int 取得できた行数(0 でも成功)。
	 * @throws RuntimeException 認証・権限・siteUrl 不一致などの API エラー時(意味のあるメッセージ)。
	 */
	public function diag_probe( $site_url, $start, $end ) {
		$site_url = (string) $site_url;
		if ( '' === $site_url ) {
			throw new RuntimeException( 'GSC の siteUrl が未設定です。設定画面で登録してください。' );
		}

		$token = $this->auth->get_access_token( self::SCOPE );

		$body = array(
			'startDate'  => $start,
			'endDate'    => $end,
			'dimensions' => array( 'query' ),
			'rowLimit'   => 1,
			'dataState'  => 'all', // プローブは直近でも何か返りやすいよう暫定込みで確認。
		);

		$rows = $this->post_query( $site_url, $body, $token );
		return count( $rows );
	}

	/**
	 * searchAnalytics.query を POST し、整形済み検索ワード配列を返す(共通化)。
	 *
	 * @param string $site_url GSC siteUrl。
	 * @param array  $body     リクエストボディ。
	 * @param string $token    アクセストークン。
	 * @return array<int,array{query:string,clicks:int,impressions:int,ctr:float,position:float}>
	 * @throws RuntimeException 接続・API エラー時。
	 */
	private function post_query( $site_url, array $body, $token ) {
		// siteUrl は URL エンコードして path に埋め込む(sc-domain:example.com もそのまま)。
		$url = self::API_BASE . '/sites/' . rawurlencode( $site_url ) . '/searchAnalytics/query';

		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'GSC への接続に失敗しました: ' . $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = wp_remote_retrieve_body( $res );
		if ( 200 !== $code ) {
			throw new RuntimeException( $this->explain_api_error( $code, $raw ) );
		}

		$json = json_decode( $raw, true );
		if ( ! is_array( $json ) ) {
			throw new RuntimeException( 'GSC レスポンスの解析に失敗しました。' );
		}

		return $this->rows_to_queries( $json );
	}

	/**
	 * searchAnalytics の rows を検索ワード配列へ整形(クリック降順)。
	 *
	 * @param array $json
	 * @return array<int,array{query:string,clicks:int,impressions:int,ctr:float,position:float}>
	 */
	private function rows_to_queries( array $json ) {
		$out = array();
		if ( empty( $json['rows'] ) || ! is_array( $json['rows'] ) ) {
			return $out; // データ 0 件(または間引きで全省略)は正常。
		}
		foreach ( $json['rows'] as $row ) {
			$q = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
			if ( '' === $q ) {
				continue;
			}
			$out[] = array(
				'query'       => $q,
				'clicks'      => isset( $row['clicks'] ) ? (int) round( $row['clicks'] ) : 0,
				'impressions' => isset( $row['impressions'] ) ? (int) round( $row['impressions'] ) : 0,
				'ctr'         => isset( $row['ctr'] ) ? (float) $row['ctr'] : 0.0,
				'position'    => isset( $row['position'] ) ? (float) $row['position'] : 0.0,
			);
		}
		// API は既定で clicks 降順だが、念のため明示的に整列。
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['clicks'] <=> $a['clicks'];
			}
		);
		return $out;
	}

	/**
	 * API エラーを人間可読メッセージへ。
	 *
	 * @param int    $code
	 * @param string $raw
	 * @return string
	 */
	private function explain_api_error( $code, $raw ) {
		$json = json_decode( $raw, true );
		$msg  = is_array( $json ) && isset( $json['error']['message'] ) ? (string) $json['error']['message'] : '';

		switch ( $code ) {
			case 401:
				return 'GSC 認証エラー(401)。サービスアカウント鍵が不正か失効しています。';
			case 403:
				return 'GSC 権限エラー(403)。サービスアカウントを Search Console のユーザーに追加したか、Search Console API を有効化したか確認してください。' . ( $msg ? ' 詳細: ' . $msg : '' );
			case 400:
				return 'GSC リクエストエラー(400)。siteUrl の形式(URL プレフィックス型 / sc-domain:)や日付範囲を確認してください。' . ( $msg ? ' 詳細: ' . $msg : '' );
			case 404:
				return 'GSC プロパティが見つかりません(404)。siteUrl が Search Console に登録済みか、文字列が完全一致か確認してください。' . ( $msg ? ' 詳細: ' . $msg : '' );
			case 429:
				return 'GSC クォータ超過(429)。しばらく待って再試行してください。';
			default:
				return 'GSC API エラー(HTTP ' . $code . ')。' . ( $msg ? ' 詳細: ' . $msg : '' );
		}
	}
}
