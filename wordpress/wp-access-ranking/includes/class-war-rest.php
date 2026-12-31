<?php
/**
 * REST 層(すべてプラグイン内、名前空間 war/v1)。
 *
 * ルート:
 *   GET /ranking      ?type=&start=&end=&limit=   権限: edit_posts(寄稿者以上・全タブ)
 *   GET /dashboard    ?scope=mine|overall          権限: ログイン全員(個人設定で集計)
 *   GET /export.csv   ?kind=overall|author_pv|author_posts|category_pv|mine  権限: kind=mine は edit_posts、それ以外は manage_options
 *   GET /source, /searchterms, /source-category, /searchterms-category  権限: edit_posts(流入元・検索ワードのドリルダウン)
 *   GET /trend        ?path=&start=&end=           権限: edit_posts(記事別の日別 PV 推移)
 *   GET /trend-category ?cat=&start=&end=          権限: edit_posts(カテゴリ配下をまとめた日別 PV 推移)
 *   GET /diag                                       権限: manage_options(GA4 疎通テスト・GSC 有効時は GSC も)
 *
 * 集計オーケストレーション(キャッシュ→GA4→集計)も本クラスが担う。
 * CSV 整形は class-war-csv.php へ委譲。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Rest {

	/** PV 推移グラフで指定できる最大日数(「範囲上限日数」を 0=無制限にした場合の暴走防止)。 */
	const TREND_MAX_DAYS = 7300;

	/** @var WAR_Rest|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route(
			WAR_REST_NS,
			'/ranking',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_ranking' ),
				'permission_callback' => array( $this, 'perm_ranking' ),
				'args'                => $this->ranking_args(),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/dashboard',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_dashboard' ),
				'permission_callback' => array( $this, 'perm_logged_in' ),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/export.csv',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_export_csv' ),
				'permission_callback' => array( $this, 'perm_csv' ),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/source',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_source' ),
				'permission_callback' => array( $this, 'perm_source' ),
				'args'                => $this->source_args(),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/searchterms',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_searchterms' ),
				'permission_callback' => array( $this, 'perm_source' ),
				'args'                => $this->searchterms_args(),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/source-category',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_source_category' ),
				'permission_callback' => array( $this, 'perm_source' ),
				'args'                => $this->category_args(),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/searchterms-category',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_searchterms_category' ),
				'permission_callback' => array( $this, 'perm_source' ),
				'args'                => $this->category_args(),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/trend',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_trend' ),
				'permission_callback' => array( $this, 'perm_source' ),
				'args'                => $this->source_args(),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/trend-category',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_trend_category' ),
				'permission_callback' => array( $this, 'perm_source' ),
				'args'                => $this->category_args(),
			)
		);
		register_rest_route(
			WAR_REST_NS,
			'/diag',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_diag' ),
				'permission_callback' => array( $this, 'perm_admin' ),
			)
		);
	}

	// ---------- 権限 ----------

	public function perm_logged_in() {
		return is_user_logged_in();
	}

	public function perm_admin() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * CSV(/export.csv)の権限。
	 * kind=mine(自分の記事)のみ寄稿者以上(edit_posts)に許可する。
	 * mine は実行ユーザー自身の記事だけに絞られるため、他人のデータは取得できない。
	 * それ以外(overall/author_pv/author_posts/category_pv)は管理者のみ。
	 *
	 * @param WP_REST_Request $req
	 * @return bool
	 */
	public function perm_csv( WP_REST_Request $req ) {
		$kind = (string) $req->get_param( 'kind' );
		if ( 'mine' === $kind ) {
			return current_user_can( 'edit_posts' );
		}
		return current_user_can( 'manage_options' );
	}

	/**
	 * /ranking の権限。全タブを寄稿者以上(edit_posts)に開放。
	 * CSV(/export.csv)のみ管理者限定で別ゲート。
	 *
	 * @param WP_REST_Request $req
	 * @return bool
	 */
	public function perm_ranking( WP_REST_Request $req ) {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * /source(記事別流入元ドリルダウン)の権限。
	 * ランキング画面の閲覧と同じ境界=寄稿者以上(edit_posts)に開放する。
	 * 流入元は記事別 PV と同じ閲覧粒度の情報で、書き出し(CSV)ではなく画面表示のため。
	 *
	 * @param WP_REST_Request $req
	 * @return bool
	 */
	public function perm_source( WP_REST_Request $req ) {
		return current_user_can( 'edit_posts' );
	}

	private function ranking_args() {
		return array(
			'type'  => array(
				'required' => true,
				'validate_callback' => static function ( $v ) {
					return in_array( $v, array( 'overall', 'author_pv', 'author_posts', 'category_pv', 'mine' ), true );
				},
			),
			'start' => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
			'end'   => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
			'limit' => array( 'required' => false, 'sanitize_callback' => 'absint', 'default' => 50 ),
		);
	}

	public function is_ymd( $v ) {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v );
	}

	private function source_args() {
		return array(
			'path'  => array(
				'required'          => true,
				'validate_callback' => static function ( $v ) {
					$v = (string) $v;
					return '' !== $v && '/' === substr( $v, 0, 1 );
				},
			),
			'start' => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
			'end'   => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
		);
	}

	// ---------- /source(記事別流入元ドリルダウン) ----------

	/**
	 * 1 記事(pagePath)に絞った流入元(チャネル→参照元の 2 段)を返す。
	 * GA4 を 1 回だけ呼ぶ(dimensionFilter で該当記事に限定)。結果は path+期間でキャッシュ。
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_source( WP_REST_Request $req ) {
		$path  = (string) $req->get_param( 'path' );
		$start = (string) $req->get_param( 'start' );
		$end   = (string) $req->get_param( 'end' );

		$range_err = $this->validate_range( $start, $end );
		if ( is_wp_error( $range_err ) ) {
			return $range_err;
		}

		$property_id = WAR_Settings::property_id();
		if ( '' === $property_id || ! WAR_Settings::has_sa_key() ) {
			return new WP_Error( 'war_not_configured', 'GA4 の設定が未完了です(プロパティ ID / サービスアカウント鍵)。', array( 'status' => 409 ) );
		}

		// キャッシュ優先。
		$key    = WAR_Cache::source_key( $path, $start, $end, $property_id );
		$cached = WAR_Cache::get( $key );
		if ( null !== $cached ) {
			$cached['cached'] = true;
			return rest_ensure_response( $cached );
		}

		if ( ! WAR_Cache::can_call_ga4() ) {
			return new WP_Error( 'war_quota', 'GA4 日次呼び出し上限に達しました。時間をおいて再試行してください。', array( 'status' => 429 ) );
		}

		try {
			$client = WAR_Settings::make_ga4_client();
			$rows   = $client->run_report_source_by_path( $property_id, $path, $start, $end );
			WAR_Cache::record_ga4_call();
		} catch ( Throwable $e ) {
			return new WP_Error( 'war_ga4', $e->getMessage(), array( 'status' => 502 ) );
		}

		$grouped = WAR_Source::group( $rows );
		$res     = array(
			'path'           => $path,
			'start'          => $start,
			'end'            => $end,
			'channels'       => $grouped['channels'],
			'total_sessions' => $grouped['total_sessions'],
			'total_views'    => $grouped['total_views'],
			'cached'         => false,
		);
		WAR_Cache::set( $key, $res, $end );
		return rest_ensure_response( $res );
	}

	// ---------- /searchterms(記事別検索ワード・GSC) ----------

	private function searchterms_args() {
		return array(
			'url'   => array(
				'required'          => true,
				'validate_callback' => static function ( $v ) {
					return '' !== (string) $v && (bool) wp_http_validate_url( (string) $v );
				},
			),
			'start' => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
			'end'   => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
		);
	}

	private function category_args() {
		return array(
			'cat'   => array(
				'required'          => true,
				'sanitize_callback' => static function ( $v ) {
					return sanitize_text_field( (string) $v );
				},
				'validate_callback' => static function ( $v ) {
					return '' !== trim( (string) $v );
				},
			),
			'start' => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
			'end'   => array( 'required' => true, 'validate_callback' => array( $this, 'is_ymd' ) ),
		);
	}

	/**
	 * 1 記事(page=フル URL)に絞った検索ワード(GSC)を返す。
	 * GSC を 1 回だけ呼ぶ。結果は URL+期間+siteUrl でキャッシュ。
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_searchterms( WP_REST_Request $req ) {
		if ( ! WAR_Settings::gsc_enabled() ) {
			return new WP_Error( 'war_gsc_off', '検索ワード(GSC)機能は無効です。設定画面で有効化してください。', array( 'status' => 409 ) );
		}
		$site_url = WAR_Settings::gsc_site_url();
		if ( '' === $site_url || ! WAR_Settings::has_sa_key() ) {
			return new WP_Error( 'war_gsc_not_configured', 'GSC の設定が未完了です(siteUrl / サービスアカウント鍵)。', array( 'status' => 409 ) );
		}

		$page_url = (string) $req->get_param( 'url' );
		$start    = (string) $req->get_param( 'start' );
		$end      = (string) $req->get_param( 'end' );

		$range_err = $this->validate_range( $start, $end );
		if ( is_wp_error( $range_err ) ) {
			return $range_err;
		}

		// キャッシュ優先。
		$key    = WAR_Cache::gsc_key( $page_url, $start, $end, $site_url );
		$cached = WAR_Cache::get( $key );
		if ( null !== $cached ) {
			$cached['cached'] = true;
			return rest_ensure_response( $cached );
		}

		// GSC も GA4 と同じ日次呼び出しカウンタで上限管理する(同一サービスアカウント枠)。
		if ( ! WAR_Cache::can_call_ga4() ) {
			return new WP_Error( 'war_quota', 'API 日次呼び出し上限に達しました。時間をおいて再試行してください。', array( 'status' => 429 ) );
		}

		try {
			$client  = WAR_Settings::make_gsc_client();
			$queries = $client->query_by_page( $site_url, $page_url, $start, $end );
			WAR_Cache::record_ga4_call();
		} catch ( Throwable $e ) {
			return new WP_Error( 'war_gsc', $e->getMessage(), array( 'status' => 502 ) );
		}

		$res = array(
			'url'     => $page_url,
			'start'   => $start,
			'end'     => $end,
			'queries' => $queries,
			'cached'  => false,
		);
		WAR_Cache::set( $key, $res, $end );
		return rest_ensure_response( $res );
	}

	// ---------- /source-category, /searchterms-category(カテゴリ別ドリルダウン・方式B) ----------

	/**
	 * あるカテゴリ(＋子孫)配下の記事群をまとめて絞った流入元(GA4)を返す。
	 * カテゴリ→記事パス解決はプラグイン内。GA4 を 1 回だけ呼ぶ(inListFilter)。
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_source_category( WP_REST_Request $req ) {
		$cat   = (string) $req->get_param( 'cat' );
		$start = (string) $req->get_param( 'start' );
		$end   = (string) $req->get_param( 'end' );

		$range_err = $this->validate_range( $start, $end );
		if ( is_wp_error( $range_err ) ) {
			return $range_err;
		}

		$property_id = WAR_Settings::property_id();
		if ( '' === $property_id || ! WAR_Settings::has_sa_key() ) {
			return new WP_Error( 'war_not_configured', 'GA4 の設定が未完了です(プロパティ ID / サービスアカウント鍵)。', array( 'status' => 409 ) );
		}

		$key    = WAR_Cache::source_cat_key( $cat, $start, $end, $property_id );
		$cached = WAR_Cache::get( $key );
		if ( null !== $cached ) {
			$cached['cached'] = true;
			return rest_ensure_response( $cached );
		}

		// カテゴリ→配下記事パスを解決(親選択で子孫記事も含む・cap で打ち切り)。
		$targets = WAR_Aggregate::category_targets( WAR_Aggregate::build_post_map(), $cat );
		if ( empty( $targets['paths'] ) ) {
			$res = array(
				'category'       => $cat,
				'start'          => $start,
				'end'            => $end,
				'channels'       => array(),
				'total_sessions' => 0,
				'total_views'    => 0,
				'post_count'     => (int) $targets['count'],
				'capped'         => (bool) $targets['capped'],
				'cached'         => false,
			);
			WAR_Cache::set( $key, $res, $end );
			return rest_ensure_response( $res );
		}

		if ( ! WAR_Cache::can_call_ga4() ) {
			return new WP_Error( 'war_quota', 'GA4 日次呼び出し上限に達しました。時間をおいて再試行してください。', array( 'status' => 429 ) );
		}

		try {
			$client = WAR_Settings::make_ga4_client();
			$rows   = $client->run_report_source_by_paths( $property_id, $targets['paths'], $start, $end );
			WAR_Cache::record_ga4_call();
		} catch ( Throwable $e ) {
			return new WP_Error( 'war_ga4', $e->getMessage(), array( 'status' => 502 ) );
		}

		$grouped = WAR_Source::group( $rows );
		$res     = array(
			'category'       => $cat,
			'start'          => $start,
			'end'            => $end,
			'channels'       => $grouped['channels'],
			'total_sessions' => $grouped['total_sessions'],
			'total_views'    => $grouped['total_views'],
			'post_count'     => (int) $targets['count'],
			'capped'         => (bool) $targets['capped'],
			'cached'         => false,
		);
		WAR_Cache::set( $key, $res, $end );
		return rest_ensure_response( $res );
	}

	/**
	 * あるカテゴリ(＋子孫)配下の記事群をまとめた検索ワード(GSC)を返す。
	 * GSC を 1 回だけ呼ぶ(page の OR フィルタ)。間引きで合計は実数よりやや少なめ。
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_searchterms_category( WP_REST_Request $req ) {
		if ( ! WAR_Settings::gsc_enabled() ) {
			return new WP_Error( 'war_gsc_off', '検索ワード(GSC)機能は無効です。設定画面で有効化してください。', array( 'status' => 409 ) );
		}
		$site_url = WAR_Settings::gsc_site_url();
		if ( '' === $site_url || ! WAR_Settings::has_sa_key() ) {
			return new WP_Error( 'war_gsc_not_configured', 'GSC の設定が未完了です(siteUrl / サービスアカウント鍵)。', array( 'status' => 409 ) );
		}

		$cat   = (string) $req->get_param( 'cat' );
		$start = (string) $req->get_param( 'start' );
		$end   = (string) $req->get_param( 'end' );

		$range_err = $this->validate_range( $start, $end );
		if ( is_wp_error( $range_err ) ) {
			return $range_err;
		}

		$key    = WAR_Cache::gsc_cat_key( $cat, $start, $end, $site_url );
		$cached = WAR_Cache::get( $key );
		if ( null !== $cached ) {
			$cached['cached'] = true;
			return rest_ensure_response( $cached );
		}

		$targets = WAR_Aggregate::category_targets( WAR_Aggregate::build_post_map(), $cat );
		if ( empty( $targets['urls'] ) ) {
			$res = array(
				'category'       => $cat,
				'start'          => $start,
				'end'            => $end,
				'queries'        => array(),
				'post_count'     => (int) $targets['count'],
				'capped'         => (bool) $targets['capped'],
				'gsc_page_limit' => WAR_GSC::CATEGORY_PAGE_LIMIT,
				'cached'         => false,
			);
			WAR_Cache::set( $key, $res, $end );
			return rest_ensure_response( $res );
		}

		if ( ! WAR_Cache::can_call_ga4() ) {
			return new WP_Error( 'war_quota', 'API 日次呼び出し上限に達しました。時間をおいて再試行してください。', array( 'status' => 429 ) );
		}

		try {
			$client  = WAR_Settings::make_gsc_client();
			$queries = $client->query_by_pages( $site_url, $targets['urls'], $start, $end );
			WAR_Cache::record_ga4_call();
		} catch ( Throwable $e ) {
			return new WP_Error( 'war_gsc', $e->getMessage(), array( 'status' => 502 ) );
		}

		$res = array(
			'category'       => $cat,
			'start'          => $start,
			'end'            => $end,
			'queries'        => $queries,
			'post_count'     => (int) $targets['count'],
			'capped'         => (bool) $targets['capped'],
			'gsc_page_limit' => WAR_GSC::CATEGORY_PAGE_LIMIT,
			'cached'         => false,
		);
		WAR_Cache::set( $key, $res, $end );
		return rest_ensure_response( $res );
	}

	// ---------- /trend, /trend-category(記事別・カテゴリ別の日別 PV 推移) ----------

	/**
	 * PV 推移用の期間検証。共通の範囲検証に加え、日数の絶対上限(TREND_MAX_DAYS)を設ける。
	 *
	 * @param string $start
	 * @param string $end
	 * @return true|WP_Error
	 */
	private function validate_trend_range( $start, $end ) {
		$err = $this->validate_range( $start, $end );
		if ( is_wp_error( $err ) ) {
			return $err;
		}
		$days = ( strtotime( $end ) - strtotime( $start ) ) / DAY_IN_SECONDS + 1;
		if ( $days > self::TREND_MAX_DAYS ) {
			return new WP_Error( 'war_range', 'PV 推移は ' . self::TREND_MAX_DAYS . ' 日以内の期間で表示できます。', array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * 日別 PV のマップから、レスポンス用の系列(0 埋め済み)と合計 PV を作る。
	 *
	 * @param array<string,int> $map   [YYYY-MM-DD => pv]
	 * @param string            $start YYYY-MM-DD。
	 * @param string            $end   YYYY-MM-DD。
	 * @return array{series:array<int,array{d:string,pv:int}>,total_pv:int}
	 */
	private function build_trend_series( array $map, $start, $end ) {
		$series = WAR_Aggregate::fill_daily_series( $map, $start, $end );
		$total  = 0;
		foreach ( $series as $row ) {
			$total += (int) $row['pv'];
		}
		return array(
			'series'   => $series,
			'total_pv' => $total,
		);
	}

	/**
	 * 1 記事(pagePath)の日別 PV 推移を返す。GA4 を 1 回だけ呼ぶ。結果は path+期間でキャッシュ。
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_trend( WP_REST_Request $req ) {
		$path  = (string) $req->get_param( 'path' );
		$start = (string) $req->get_param( 'start' );
		$end   = (string) $req->get_param( 'end' );

		$range_err = $this->validate_trend_range( $start, $end );
		if ( is_wp_error( $range_err ) ) {
			return $range_err;
		}

		$property_id = WAR_Settings::property_id();
		if ( '' === $property_id || ! WAR_Settings::has_sa_key() ) {
			return new WP_Error( 'war_not_configured', 'GA4 の設定が未完了です(プロパティ ID / サービスアカウント鍵)。', array( 'status' => 409 ) );
		}

		$key    = WAR_Cache::trend_key( $path, $start, $end, $property_id );
		$cached = WAR_Cache::get( $key );
		if ( null !== $cached ) {
			$cached['cached'] = true;
			return rest_ensure_response( $cached );
		}

		if ( ! WAR_Cache::can_call_ga4() ) {
			return new WP_Error( 'war_quota', 'GA4 日次呼び出し上限に達しました。時間をおいて再試行してください。', array( 'status' => 429 ) );
		}

		try {
			$client = WAR_Settings::make_ga4_client();
			$map    = $client->run_report_trend_by_path( $property_id, $path, $start, $end );
			WAR_Cache::record_ga4_call();
		} catch ( Throwable $e ) {
			return new WP_Error( 'war_ga4', $e->getMessage(), array( 'status' => 502 ) );
		}

		$built = $this->build_trend_series( $map, $start, $end );
		$res   = array(
			'path'     => $path,
			'start'    => $start,
			'end'      => $end,
			'series'   => $built['series'],
			'total_pv' => $built['total_pv'],
			'cached'   => false,
		);
		WAR_Cache::set( $key, $res, $end );
		return rest_ensure_response( $res );
	}

	/**
	 * あるカテゴリ(＋子孫)配下の記事群をまとめた日別 PV 推移を返す。GA4 を 1 回だけ呼ぶ(inListFilter)。
	 *
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_trend_category( WP_REST_Request $req ) {
		$cat   = (string) $req->get_param( 'cat' );
		$start = (string) $req->get_param( 'start' );
		$end   = (string) $req->get_param( 'end' );

		$range_err = $this->validate_trend_range( $start, $end );
		if ( is_wp_error( $range_err ) ) {
			return $range_err;
		}

		$property_id = WAR_Settings::property_id();
		if ( '' === $property_id || ! WAR_Settings::has_sa_key() ) {
			return new WP_Error( 'war_not_configured', 'GA4 の設定が未完了です(プロパティ ID / サービスアカウント鍵)。', array( 'status' => 409 ) );
		}

		$key    = WAR_Cache::trend_cat_key( $cat, $start, $end, $property_id );
		$cached = WAR_Cache::get( $key );
		if ( null !== $cached ) {
			$cached['cached'] = true;
			return rest_ensure_response( $cached );
		}

		// カテゴリ→配下記事パスを解決(親選択で子孫記事も含む・cap で打ち切り)。
		$targets = WAR_Aggregate::category_targets( WAR_Aggregate::build_post_map(), $cat );
		if ( empty( $targets['paths'] ) ) {
			$res = array(
				'category'   => $cat,
				'start'      => $start,
				'end'        => $end,
				'series'     => array(),
				'total_pv'   => 0,
				'post_count' => (int) $targets['count'],
				'capped'     => (bool) $targets['capped'],
				'cached'     => false,
			);
			WAR_Cache::set( $key, $res, $end );
			return rest_ensure_response( $res );
		}

		if ( ! WAR_Cache::can_call_ga4() ) {
			return new WP_Error( 'war_quota', 'GA4 日次呼び出し上限に達しました。時間をおいて再試行してください。', array( 'status' => 429 ) );
		}

		try {
			$client = WAR_Settings::make_ga4_client();
			$map    = $client->run_report_trend_by_paths( $property_id, $targets['paths'], $start, $end );
			WAR_Cache::record_ga4_call();
		} catch ( Throwable $e ) {
			return new WP_Error( 'war_ga4', $e->getMessage(), array( 'status' => 502 ) );
		}

		$built = $this->build_trend_series( $map, $start, $end );
		$res   = array(
			'category'   => $cat,
			'start'      => $start,
			'end'        => $end,
			'series'     => $built['series'],
			'total_pv'   => $built['total_pv'],
			'post_count' => (int) $targets['count'],
			'capped'     => (bool) $targets['capped'],
			'cached'     => false,
		);
		WAR_Cache::set( $key, $res, $end );
		return rest_ensure_response( $res );
	}

	// ---------- /ranking ----------

	/**
	 * @param WP_REST_Request $req
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_ranking( WP_REST_Request $req ) {
		$type  = (string) $req->get_param( 'type' );
		$start = (string) $req->get_param( 'start' );
		$end   = (string) $req->get_param( 'end' );
		$limit = (int) $req->get_param( 'limit' );

		$range_err = $this->validate_range( $start, $end );
		if ( is_wp_error( $range_err ) ) {
			return $range_err;
		}

		$mine_author = ( 'mine' === $type ) ? get_current_user_id() : null;

		$result = $this->compute_ranking( $type, $start, $end, $limit, $mine_author );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( $result );
	}

	// ---------- /dashboard ----------

	public function handle_dashboard( WP_REST_Request $req ) {
		$scope = ( 'overall' === $req->get_param( 'scope' ) ) ? 'overall' : 'mine';

		$uid    = get_current_user_id();
		$period = (int) get_user_meta( $uid, WAR_UMETA_DASH_PERIOD, true );
		$count  = (int) get_user_meta( $uid, WAR_UMETA_DASH_COUNT, true );
		if ( $period <= 0 ) {
			$period = WAR_DASH_DEFAULT_PERIOD;
		}
		if ( $count <= 0 ) {
			$count = WAR_DASH_DEFAULT_COUNT;
		}

		$end   = current_time( 'Y-m-d' );
		$start = gmdate( 'Y-m-d', strtotime( $end . ' -' . ( $period - 1 ) . ' days' ) );

		$type        = ( 'overall' === $scope ) ? 'overall' : 'mine';
		$mine_author = ( 'mine' === $type ) ? $uid : null;

		$result = $this->compute_ranking( $type, $start, $end, $count, $mine_author );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( $result );
	}

	// ---------- /export.csv ----------

	public function handle_export_csv( WP_REST_Request $req ) {
		// 画面で表示中の View(選択中タブ=type + 選択中期間=start/end)をそのまま全件出力する。
		$kind = (string) $req->get_param( 'kind' );
		if ( ! in_array( $kind, array( 'overall', 'author_pv', 'author_posts', 'category_pv', 'mine' ), true ) ) {
			return new WP_Error( 'war_bad_kind', 'kind が不正です。', array( 'status' => 400 ) );
		}

		$start = (string) $req->get_param( 'start' );
		$end   = (string) $req->get_param( 'end' );

		if ( $this->is_ymd( $start ) && $this->is_ymd( $end ) ) {
			// 画面で選択中の期間。範囲バリデーションも画面と同じ基準で行う。
			$range_err = $this->validate_range( $start, $end );
			if ( is_wp_error( $range_err ) ) {
				return $range_err;
			}
		} else {
			// 期間未指定時は従来どおり前月(サイト TZ)にフォールバック。
			list( $start, $end ) = $this->previous_month_range();
		}

		// 「自分の記事」は実行中ユーザー(管理者)の記事に絞る。
		$mine_author = ( 'mine' === $kind ) ? get_current_user_id() : null;

		// 全件(limit=0)。
		$result = $this->compute_ranking( $kind, $start, $end, 0, $mine_author );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		WAR_CSV::stream( $kind, $result, $start, $end );
		exit; // stream 内でヘッダ+本文を出力済み。
	}

	// ---------- /diag(疎通テスト) ----------

	public function handle_diag() {
		$out = array(
			'openssl'       => extension_loaded( 'openssl' ),
			'property_set'  => '' !== WAR_Settings::property_id(),
			'key_set'       => WAR_Settings::has_sa_key(),
			'client_email'  => WAR_Settings::sa_client_email(),
			'ga4_ok'        => false,
			'sample_rows'   => 0,
			'message'       => '',
			// GSC(検索ワード)連携が有効なときだけ下記を評価する。
			'gsc_enabled'   => WAR_Settings::gsc_ready(),
			'gsc_checked'   => false,
			'gsc_ok'        => false,
			'gsc_site_url'  => WAR_Settings::gsc_site_url(),
			'gsc_rows'      => 0,
			'gsc_message'   => '',
		);

		if ( ! $out['openssl'] ) {
			$out['message'] = 'PHP openssl 拡張が無効です。';
			return rest_ensure_response( $out );
		}
		if ( ! $out['property_set'] || ! $out['key_set'] ) {
			$out['message'] = 'GA4 プロパティ ID またはサービスアカウント鍵が未設定です。';
			return rest_ensure_response( $out );
		}

		// 直近 1 日で runReport を試す(キャッシュ非経由の実呼び出し)。
		$end   = current_time( 'Y-m-d' );
		$start = $end;
		try {
			$client = WAR_Settings::make_ga4_client();
			$pv     = $client->run_report_pv_by_path( WAR_Settings::property_id(), $start, $end );
			WAR_Cache::record_ga4_call();
			$out['ga4_ok']      = true;
			$out['sample_rows'] = count( $pv );
			$out['message']     = 'GA4 への接続に成功しました。';
		} catch ( Throwable $e ) {
			$out['message'] = $e->getMessage();
		}

		// GSC 連携が有効(機能 ON + siteUrl 設定済み)なら GSC の疎通も確認する。
		if ( $out['gsc_enabled'] ) {
			$out['gsc_checked'] = true;
			// 反映遅延(2〜3 日)を踏まえ、2〜9 日前の窓で最小プローブ。0 件でも接続成功とみなす。
			$g_end   = gmdate( 'Y-m-d', strtotime( '-2 days', strtotime( current_time( 'Y-m-d' ) ) ) );
			$g_start = gmdate( 'Y-m-d', strtotime( '-9 days', strtotime( current_time( 'Y-m-d' ) ) ) );
			try {
				$gsc = WAR_Settings::make_gsc_client();
				$rows = $gsc->diag_probe( $out['gsc_site_url'], $g_start, $g_end );
				$out['gsc_ok']      = true;
				$out['gsc_rows']    = (int) $rows;
				$out['gsc_message'] = 'GSC への接続に成功しました。';
			} catch ( Throwable $e ) {
				$out['gsc_message'] = $e->getMessage();
			}
		}

		return rest_ensure_response( $out );
	}

	// ---------- オーケストレーション(キャッシュ→GA4→集計) ----------

	/**
	 * type に応じてランキングを計算。キャッシュ優先、未ヒット時のみ GA4 を呼ぶ。
	 *
	 * @param string   $type
	 * @param string   $start
	 * @param string   $end
	 * @param int      $limit
	 * @param int|null $mine_author
	 * @return array|WP_Error
	 */
	private function compute_ranking( $type, $start, $end, $limit, $mine_author ) {
		$property_id = WAR_Settings::property_id();

		// キャッシュキー(mine は著者別に分ける)。
		$cache_type = ( 'mine' === $type ) ? ( 'mine_' . (int) $mine_author ) : $type;
		$key        = WAR_Cache::result_key( $cache_type, $start, $end, $limit, $property_id );
		$cached     = WAR_Cache::get( $key );
		if ( null !== $cached ) {
			$cached['cached'] = true;
			return $cached;
		}

		// author_posts は GA4 不要(WP の投稿日だけで算出)。
		$needs_ga4 = in_array( $type, array( 'overall', 'author_pv', 'category_pv', 'mine' ), true );

		$pv_by_slug = array();
		$pv_by_path = array();
		if ( $needs_ga4 ) {
			if ( '' === $property_id || ! WAR_Settings::has_sa_key() ) {
				return new WP_Error( 'war_not_configured', 'GA4 の設定が未完了です(プロパティ ID / サービスアカウント鍵)。', array( 'status' => 409 ) );
			}
			// 長期間・全記事ロード・GA4 分割取得は時間/メモリを食うため、致命的エラー
			// (HTML エラーページ応答)を避けるべく、この重い集計の実行上限を一時的に引き上げる。
			wp_raise_memory_limit( 'admin' );
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			if ( ! WAR_Cache::can_call_ga4() ) {
				return new WP_Error( 'war_quota', 'GA4 日次呼び出し上限に達しました。時間をおいて再試行してください。', array( 'status' => 429 ) );
			}
			try {
				$client     = WAR_Settings::make_ga4_client();
				$pv_by_path = $client->run_report_pv_by_path( $property_id, $start, $end );
				WAR_Cache::record_ga4_call();
				$pv_by_slug = WAR_Aggregate::fold_pv_by_slug( $pv_by_path );
			} catch ( Throwable $e ) {
				return new WP_Error( 'war_ga4', $e->getMessage(), array( 'status' => 502 ) );
			}
		}

		// 投稿数系は範囲内投稿フラグが要るので、その範囲で post_map を作る。
		$post_map = WAR_Aggregate::build_post_map( $start, $end );

		switch ( $type ) {
			case 'overall':
				$items   = WAR_Aggregate::rank_posts( $pv_by_slug, $post_map, $limit, null, $end );
				$summary = WAR_Aggregate::summary( $pv_by_slug, $post_map, $pv_by_path, null, $end );
				$res     = array( 'type' => 'overall', 'items' => $items, 'summary' => $summary, 'category_tree' => WAR_Aggregate::category_tree( $post_map ) );
				break;
			case 'mine':
				$items   = WAR_Aggregate::rank_posts( $pv_by_slug, $post_map, $limit, (int) $mine_author, $end );
				$summary = WAR_Aggregate::summary( $pv_by_slug, $post_map, $pv_by_path, (int) $mine_author, $end );
				$res     = array( 'type' => 'mine', 'items' => $items, 'summary' => $summary, 'category_tree' => WAR_Aggregate::category_tree( $post_map ) );
				break;
			case 'author_pv':
				$items = WAR_Aggregate::rank_author_pv( $pv_by_slug, $post_map, $limit );
				$res   = array( 'type' => 'author_pv', 'items' => $items );
				break;
			case 'author_posts':
				$items = WAR_Aggregate::rank_author_posts( $post_map, $limit );
				$res   = array( 'type' => 'author_posts', 'items' => $items );
				break;
			case 'category_pv':
				$items = WAR_Aggregate::rank_category_pv( $pv_by_slug, $post_map, $limit );
				$res   = array( 'type' => 'category_pv', 'overlap' => true, 'items' => $items, 'category_tree' => WAR_Aggregate::category_tree( $post_map ) );
				break;
			default:
				return new WP_Error( 'war_bad_type', 'type が不正です。', array( 'status' => 400 ) );
		}

		$res['start']  = $start;
		$res['end']    = $end;
		$res['cached'] = false;
		WAR_Cache::set( $key, $res, $end );
		return $res;
	}

	/**
	 * 日付範囲の妥当性(順序・最大日数)。
	 *
	 * @param string $start
	 * @param string $end
	 * @return true|WP_Error
	 */
	private function validate_range( $start, $end ) {
		if ( $start > $end ) {
			return new WP_Error( 'war_range', '開始日が終了日より後です。', array( 'status' => 400 ) );
		}
		$days = ( strtotime( $end ) - strtotime( $start ) ) / DAY_IN_SECONDS + 1;
		$max  = WAR_Settings::max_range_days();
		if ( $max > 0 && $days > $max ) {
			return new WP_Error( 'war_range', '指定期間が長すぎます(最大 ' . $max . ' 日)。', array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * 前月(サイト TZ)の [start, end] を YYYY-MM-DD で返す。
	 *
	 * @return array{0:string,1:string}
	 */
	private function previous_month_range() {
		$first_this = current_time( 'Y-m-01' );
		$end        = gmdate( 'Y-m-d', strtotime( $first_this . ' -1 day' ) );      // 前月末日
		$start      = gmdate( 'Y-m-01', strtotime( $end ) );                        // 前月1日
		return array( $start, $end );
	}
}
