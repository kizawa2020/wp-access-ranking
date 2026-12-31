<?php
/**
 * GA4 Data API クライアント(依存ライブラリ不要)。
 *
 * サービスアカウント認証(JWT RS256 → アクセストークン交換)は WAR_Google_Auth に委譲し、
 * 本クラスは Bearer トークンで analyticsdata.googleapis.com :runReport を呼ぶことに専念する。
 *
 * PHP 標準の openssl_sign + wp_remote_post のみ使用。Composer / 公式 SDK は不要。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_GA4 {

	const DATA_API_BASE = 'https://analyticsdata.googleapis.com/v1beta';
	const SCOPE         = 'https://www.googleapis.com/auth/analytics.readonly';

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
	 * runReport: 指定期間の pagePath 別 screenPageViews を取得する。
	 *
	 * @param string $property_id GA4 プロパティ ID(数字)。
	 * @param string $start       YYYY-MM-DD。
	 * @param string $end         YYYY-MM-DD。
	 * @return array<string,int>  [pagePath => pv]
	 * @throws RuntimeException   認証・API エラー時(意味のあるメッセージ)。
	 */
	public function run_report_pv_by_path( $property_id, $start, $end ) {
		$property_id = preg_replace( '/[^0-9]/', '', (string) $property_id );
		if ( '' === $property_id ) {
			throw new RuntimeException( 'GA4 プロパティ ID(数字)が未設定です。' );
		}

		$token = $this->auth->get_access_token( self::SCOPE );

		// 長期間・高トラフィックだと pagePath の種類が膨大になり、1 リクエストで 10 万行を
		// 一括取得すると巨大レスポンスの decode/処理で PHP の時間・メモリ上限に達し
		// 致命的エラー(HTML エラーページ)になりやすい。offset/limit で分割取得し、
		// 1 ページ=1 万行・累計 20 万行を安全上限として畳みながら集める(メモリは [path=>pv]
		// マップに逐次集約するので行数そのままは保持しない)。
		$page_size = 10000;
		$max_rows  = 200000; // 安全上限(通常はこれに達しない)。
		$offset    = 0;
		$out       = array();

		while ( $offset < $max_rows ) {
			$body = array(
				'dateRanges' => array( array( 'startDate' => $start, 'endDate' => $end ) ),
				'dimensions' => array( array( 'name' => 'pagePath' ) ),
				'metrics'    => array( array( 'name' => 'screenPageViews' ) ),
				'limit'      => $page_size,
				'offset'     => $offset,
			);

			$json = $this->post_run_report( $property_id, $body, $token );
			$this->fold_rows_into_map( $json, $out );

			$rows      = isset( $json['rows'] ) && is_array( $json['rows'] ) ? count( $json['rows'] ) : 0;
			$row_count = isset( $json['rowCount'] ) ? (int) $json['rowCount'] : 0;
			$offset   += $page_size;

			// このページが満杯でない、または総行数に到達したら終了。
			if ( $rows < $page_size || ( $row_count > 0 && $offset >= $row_count ) ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * runReport レスポンスの rows を [pagePath => pv] マップへ逐次合算する(分割取得用)。
	 *
	 * @param array $json 1 ページぶんのレスポンス。
	 * @param array $out  合算先マップ(参照渡し)。
	 * @return void
	 */
	private function fold_rows_into_map( array $json, array &$out ) {
		if ( empty( $json['rows'] ) || ! is_array( $json['rows'] ) ) {
			return;
		}
		foreach ( $json['rows'] as $row ) {
			$path = isset( $row['dimensionValues'][0]['value'] ) ? (string) $row['dimensionValues'][0]['value'] : '';
			if ( '' === $path ) {
				continue;
			}
			$pv = isset( $row['metricValues'][0]['value'] ) ? (int) $row['metricValues'][0]['value'] : 0;
			$out[ $path ] = ( isset( $out[ $path ] ) ? $out[ $path ] : 0 ) + $pv;
		}
	}

	/**
	 * runReport: 1 記事(pagePath)に絞った流入元(参照元/メディア)別セッションを取得する。
	 *
	 * 記事ドリルダウン(流入元)で使う。dimensionFilter で pagePath を限定するため、
	 * 返る行は 1 記事ぶん(参照元の数だけ)で、全件一括のような行数膨張は起きない。
	 *
	 * @param string $property_id GA4 プロパティ ID(数字)。
	 * @param string $path        記事の pagePath(先頭スラッシュ付き。例 /cheap-wordpress/)。
	 * @param string $start       YYYY-MM-DD。
	 * @param string $end         YYYY-MM-DD。
	 * @param bool   $prefix      true の場合 pagePath を前方一致(BEGINS_WITH)で絞る(既定 false=完全一致)。
	 * @return array<int,array{source_medium:string,channel:string,sessions:int,views:int}>
	 * @throws RuntimeException   認証・API エラー時。
	 */
	public function run_report_source_by_path( $property_id, $path, $start, $end, $prefix = false ) {
		$property_id = preg_replace( '/[^0-9]/', '', (string) $property_id );
		if ( '' === $property_id ) {
			throw new RuntimeException( 'GA4 プロパティ ID(数字)が未設定です。' );
		}
		$path = (string) $path;
		if ( '' === $path ) {
			throw new RuntimeException( '記事パスが空です。' );
		}

		$token = $this->auth->get_access_token( self::SCOPE );

		$url  = self::DATA_API_BASE . '/properties/' . $property_id . ':runReport';
		$body = array(
			'dateRanges'      => array( array( 'startDate' => $start, 'endDate' => $end ) ),
			'dimensions'      => array(
				array( 'name' => 'sessionSourceMedium' ),
				array( 'name' => 'sessionDefaultChannelGroup' ),
			),
			'metrics'         => array(
				array( 'name' => 'sessions' ),
				array( 'name' => 'screenPageViews' ),
			),
			'dimensionFilter' => array(
				'filter' => array(
					'fieldName'    => 'pagePath',
					'stringFilter' => array(
						'matchType' => $prefix ? 'BEGINS_WITH' : 'EXACT',
						'value'     => $path,
					),
				),
			),
			'orderBys'        => array(
				array(
					'metric' => array( 'metricName' => 'sessions' ),
					'desc'   => true,
				),
			),
			'limit'           => 1000,
		);

		$json = $this->post_run_report( $property_id, $body, $token );
		return $this->rows_to_source( $json );
	}

	/**
	 * runReport: 複数 pagePath(= あるカテゴリ配下の記事群)をまとめて絞った流入元を取得する。
	 *
	 * カテゴリ別ドリルダウン(方式B)で使う。dimensionFilter の inListFilter で
	 * カテゴリ配下の記事パスをリスト指定し、GA4 側で合算させる(1 回の呼び出しで完結)。
	 * パスが空なら空配列を返す(API を叩かない)。
	 *
	 * @param string   $property_id GA4 プロパティ ID(数字)。
	 * @param string[] $paths       記事 pagePath の配列(先頭スラッシュ付き)。
	 * @param string   $start       YYYY-MM-DD。
	 * @param string   $end         YYYY-MM-DD。
	 * @return array<int,array{source_medium:string,channel:string,sessions:int,views:int}>
	 * @throws RuntimeException      認証・API エラー時。
	 */
	public function run_report_source_by_paths( $property_id, array $paths, $start, $end ) {
		$property_id = preg_replace( '/[^0-9]/', '', (string) $property_id );
		if ( '' === $property_id ) {
			throw new RuntimeException( 'GA4 プロパティ ID(数字)が未設定です。' );
		}
		// 空文字を除去・重複排除。
		$paths = array_values( array_unique( array_filter( array_map( 'strval', $paths ), static function ( $p ) {
			return '' !== $p;
		} ) ) );
		if ( empty( $paths ) ) {
			return array();
		}

		$token = $this->auth->get_access_token( self::SCOPE );

		$body = array(
			'dateRanges'      => array( array( 'startDate' => $start, 'endDate' => $end ) ),
			'dimensions'      => array(
				array( 'name' => 'sessionSourceMedium' ),
				array( 'name' => 'sessionDefaultChannelGroup' ),
			),
			'metrics'         => array(
				array( 'name' => 'sessions' ),
				array( 'name' => 'screenPageViews' ),
			),
			'dimensionFilter' => array(
				'filter' => array(
					'fieldName'   => 'pagePath',
					'inListFilter' => array(
						'values' => $paths,
					),
				),
			),
			'orderBys'        => array(
				array(
					'metric' => array( 'metricName' => 'sessions' ),
					'desc'   => true,
				),
			),
			'limit'           => 1000,
		);

		$json = $this->post_run_report( $property_id, $body, $token );
		return $this->rows_to_source( $json );
	}

	/**
	 * runReport: 1 記事(pagePath)の日別 PV を取得する(PV 推移グラフ用)。
	 *
	 * dimensionFilter で pagePath を EXACT 一致に絞り、`date` ディメンションで日別に集計する。
	 * GA4 は PV が 0 の日の行を返さないため、0 埋めは呼び出し側(WAR_Aggregate::fill_daily_series)で行う。
	 *
	 * @param string $property_id GA4 プロパティ ID(数字)。
	 * @param string $path        記事の pagePath(先頭スラッシュ付き)。
	 * @param string $start       YYYY-MM-DD。
	 * @param string $end         YYYY-MM-DD。
	 * @return array<string,int>  [YYYY-MM-DD => pv](PV が 0 の日は含まれない)
	 * @throws RuntimeException   認証・API エラー時。
	 */
	public function run_report_trend_by_path( $property_id, $path, $start, $end ) {
		$path = (string) $path;
		if ( '' === $path ) {
			throw new RuntimeException( '記事パスが空です。' );
		}
		return $this->run_trend_report(
			$property_id,
			array(
				'fieldName'    => 'pagePath',
				'stringFilter' => array(
					'matchType' => 'EXACT',
					'value'     => $path,
				),
			),
			$start,
			$end
		);
	}

	/**
	 * runReport: 複数 pagePath(= あるカテゴリ配下の記事群)の日別 PV 合計を取得する。
	 *
	 * inListFilter で配下記事のパスをまとめて指定する。`date` だけで集計するため、
	 * GA4 側で記事をまたいだ日別の合計が 1 回の呼び出しで返る。
	 * パスが空なら空配列を返す(API を叩かない)。
	 *
	 * @param string   $property_id GA4 プロパティ ID(数字)。
	 * @param string[] $paths       記事 pagePath の配列(先頭スラッシュ付き)。
	 * @param string   $start       YYYY-MM-DD。
	 * @param string   $end         YYYY-MM-DD。
	 * @return array<string,int>    [YYYY-MM-DD => pv](PV が 0 の日は含まれない)
	 * @throws RuntimeException     認証・API エラー時。
	 */
	public function run_report_trend_by_paths( $property_id, array $paths, $start, $end ) {
		$paths = array_values( array_unique( array_filter( array_map( 'strval', $paths ), static function ( $p ) {
			return '' !== $p;
		} ) ) );
		if ( empty( $paths ) ) {
			return array();
		}
		return $this->run_trend_report(
			$property_id,
			array(
				'fieldName'    => 'pagePath',
				'inListFilter' => array(
					'values' => $paths,
				),
			),
			$start,
			$end
		);
	}

	/**
	 * 日別 PV の runReport(推移グラフ用の共通処理)。
	 *
	 * 返る行数は期間の日数ぶん。通常は 1 回で足りるが、念のため offset/limit で分割取得する。
	 *
	 * @param string $property_id GA4 プロパティ ID(数字)。
	 * @param array  $filter      dimensionFilter.filter に渡す条件(fieldName + stringFilter/inListFilter)。
	 * @param string $start       YYYY-MM-DD。
	 * @param string $end         YYYY-MM-DD。
	 * @return array<string,int>  [YYYY-MM-DD => pv]
	 * @throws RuntimeException   認証・API エラー時。
	 */
	private function run_trend_report( $property_id, array $filter, $start, $end ) {
		$property_id = preg_replace( '/[^0-9]/', '', (string) $property_id );
		if ( '' === $property_id ) {
			throw new RuntimeException( 'GA4 プロパティ ID(数字)が未設定です。' );
		}

		$token     = $this->auth->get_access_token( self::SCOPE );
		$page_size = 10000;
		$max_rows  = 50000; // 安全上限(期間の日数が上限なので通常は 1 ページで終わる)。
		$offset    = 0;
		$out       = array();

		while ( $offset < $max_rows ) {
			$body = array(
				'dateRanges'      => array( array( 'startDate' => $start, 'endDate' => $end ) ),
				'dimensions'      => array( array( 'name' => 'date' ) ),
				'metrics'         => array( array( 'name' => 'screenPageViews' ) ),
				'dimensionFilter' => array( 'filter' => $filter ),
				'orderBys'        => array(
					array(
						'dimension' => array( 'dimensionName' => 'date' ),
						'desc'      => false,
					),
				),
				'limit'           => $page_size,
				'offset'          => $offset,
			);

			$json = $this->post_run_report( $property_id, $body, $token );
			$rows = ( isset( $json['rows'] ) && is_array( $json['rows'] ) ) ? $json['rows'] : array();

			foreach ( $rows as $row ) {
				$d = isset( $row['dimensionValues'][0]['value'] ) ? (string) $row['dimensionValues'][0]['value'] : '';
				// GA4 の date ディメンションは YYYYMMDD。
				if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $d, $m ) ) {
					continue;
				}
				$pv  = isset( $row['metricValues'][0]['value'] ) ? (int) $row['metricValues'][0]['value'] : 0;
				$key = $m[1] . '-' . $m[2] . '-' . $m[3];
				$out[ $key ] = ( isset( $out[ $key ] ) ? $out[ $key ] : 0 ) + $pv;
			}

			$offset += $page_size;
			if ( count( $rows ) < $page_size ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * runReport を POST し、デコード済みレスポンスを返す(共通処理)。
	 *
	 * @param string $property_id
	 * @param array  $body
	 * @param string $token
	 * @return array デコード済みレスポンス。
	 * @throws RuntimeException 接続・API エラー時。
	 */
	private function post_run_report( $property_id, array $body, $token ) {
		$url = self::DATA_API_BASE . '/properties/' . $property_id . ':runReport';

		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 45, // 長期間の大きめレスポンスに備えて余裕を持たせる。
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( 'GA4 への接続に失敗しました: ' . $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = wp_remote_retrieve_body( $res );
		if ( 200 !== $code ) {
			throw new RuntimeException( $this->explain_api_error( $code, $raw ) );
		}

		$json = json_decode( $raw, true );
		if ( ! is_array( $json ) ) {
			throw new RuntimeException( 'GA4 レスポンスの解析に失敗しました。' );
		}
		return $json;
	}

	/**
	 * 流入元 runReport の rows を配列へ整形。
	 * dimension: [sessionSourceMedium, sessionDefaultChannelGroup]
	 * metric:    [sessions, screenPageViews]
	 *
	 * @param array $json
	 * @return array<int,array{source_medium:string,channel:string,sessions:int,views:int}>
	 */
	private function rows_to_source( array $json ) {
		$out = array();
		if ( empty( $json['rows'] ) || ! is_array( $json['rows'] ) ) {
			return $out;
		}
		foreach ( $json['rows'] as $row ) {
			$sm   = isset( $row['dimensionValues'][0]['value'] ) ? (string) $row['dimensionValues'][0]['value'] : '';
			$ch   = isset( $row['dimensionValues'][1]['value'] ) ? (string) $row['dimensionValues'][1]['value'] : '';
			$sess = isset( $row['metricValues'][0]['value'] ) ? (int) $row['metricValues'][0]['value'] : 0;
			$vw   = isset( $row['metricValues'][1]['value'] ) ? (int) $row['metricValues'][1]['value'] : 0;
			$out[] = array(
				'source_medium' => $sm,
				'channel'       => $ch,
				'sessions'      => $sess,
				'views'         => $vw,
			);
		}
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
				return 'GA4 認証エラー(401)。サービスアカウント鍵が不正か失効しています。';
			case 403:
				return 'GA4 権限エラー(403)。サービスアカウントを GA4 プロパティに「閲覧者」で追加したか確認してください。' . ( $msg ? ' 詳細: ' . $msg : '' );
			case 400:
				return 'GA4 リクエストエラー(400)。プロパティ ID や日付範囲を確認してください。' . ( $msg ? ' 詳細: ' . $msg : '' );
			case 429:
				return 'GA4 クォータ超過(429)。しばらく待つか日次呼び出し上限を見直してください。';
			default:
				return 'GA4 API エラー(HTTP ' . $code . ')。' . ( $msg ? ' 詳細: ' . $msg : '' );
		}
	}
}
