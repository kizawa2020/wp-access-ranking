<?php
/**
 * 管理 UI: 設定ページ(鍵の暗号化保存・各種設定・疎通テスト)と
 * 「アクセスランキング」ページ(タブ + 日付範囲 + CSV ボタン)の登録・描画。
 *
 * 本段階では設定ページ(疎通テストまで)を優先実装。ランキング表示ページの
 * フロント(JS/テーブル描画)は後続で assets を足す。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Admin {

	const MENU_SLUG     = 'wp-access-ranking';
	const SETTINGS_SLUG = 'wp-access-ranking-settings';
	const SAVE_KEY_ACTION = 'war_save_sa_key';

	/** @var WAR_Admin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_' . self::SAVE_KEY_ACTION, array( $this, 'handle_save_sa_key' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * ランキングページでのみ JS/CSS を読み込む(権限 edit_posts を再確認)。
	 * 寄稿者も閲覧可。閲覧できるタブ/機能は can* フラグで JS 側が出し分ける。
	 *
	 * @param string $hook 現在の管理画面フック。
	 */
	public function enqueue_assets( $hook ) {
		// トップレベルメニューのページフックは "toplevel_page_<slug>"。
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_enqueue_style(
			'war-admin',
			WAR_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			WAR_VERSION
		);
		wp_enqueue_script(
			'war-admin',
			WAR_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			WAR_VERSION,
			true
		);
		wp_localize_script(
			'war-admin',
			'WAR_CFG',
			array(
				'restRanking' => esc_url_raw( rest_url( WAR_REST_NS . '/ranking' ) ),
				'restCsv'     => esc_url_raw( rest_url( WAR_REST_NS . '/export.csv' ) ),
				'restSource'  => esc_url_raw( rest_url( WAR_REST_NS . '/source' ) ),
				'restSearch'  => esc_url_raw( rest_url( WAR_REST_NS . '/searchterms' ) ),
				'restSourceCat' => esc_url_raw( rest_url( WAR_REST_NS . '/source-category' ) ),
				'restSearchCat' => esc_url_raw( rest_url( WAR_REST_NS . '/searchterms-category' ) ),
				'restTrend'     => esc_url_raw( rest_url( WAR_REST_NS . '/trend' ) ),
				'restTrendCat'  => esc_url_raw( rest_url( WAR_REST_NS . '/trend-category' ) ),
				'gscEnabled'  => WAR_Settings::gsc_ready(),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'isAdmin'     => current_user_can( 'manage_options' ),
				'canOthers'   => current_user_can( 'edit_others_posts' ),
			)
		);
	}

	public function register_menu() {
		// ランキングページ(寄稿者以上。閲覧できるタブ/機能はロールで出し分け)。
		add_menu_page(
			'アクセスランキング',
			'アクセスランキング',
			'edit_posts',
			self::MENU_SLUG,
			array( $this, 'render_ranking_page' ),
			'dashicons-chart-bar',
			58
		);
		// 設定(管理者)。
		add_submenu_page(
			self::MENU_SLUG,
			'アクセスランキング設定',
			'設定',
			'manage_options',
			self::SETTINGS_SLUG,
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * ランキングページ: 日付範囲 + 5タブ + テーブル描画領域 + CSV ボタン(管理者)。
	 * データ取得・描画は assets/js/admin.js(REST 経由)。
	 */
	public function render_ranking_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( '権限がありません。' );
		}
		?>
		<div class="wrap war-wrap">
			<h1>アクセスランキング</h1>

			<div class="war-controls">
				<div class="war-control-group">
					<span class="war-control-title">かんたん選択</span>
					<span class="war-quick">
						<button class="button" data-range="today">今日</button>
						<button class="button" data-range="yesterday">昨日</button>
						<button class="button" data-range="7">過去7日</button>
						<button class="button" data-range="30">過去30日</button>
						<button class="button" data-range="this_month">今月</button>
						<button class="button" data-range="last_month">先月</button>
						<button class="button" data-range="this_year">今年</button>
						<button class="button" data-range="last_year">去年</button>
					</span>
				</div>
				<div class="war-control-group">
					<span class="war-control-title">期間を指定</span>
					<label>開始 <input type="date" id="war-start" /></label>
					<label>終了 <input type="date" id="war-end" /></label>
					<button class="button button-primary" id="war-apply">この期間で表示</button>
				</div>
			</div>

			<h2 class="nav-tab-wrapper war-tabs">
				<a href="#" class="nav-tab nav-tab-active" data-type="overall">全体</a>
				<a href="#" class="nav-tab" data-type="author_pv">投稿者別PV</a>
				<a href="#" class="nav-tab" data-type="author_posts">投稿者別記事数</a>
				<a href="#" class="nav-tab" data-type="category_pv">カテゴリ別PV</a>
				<a href="#" class="nav-tab" data-type="mine">自分の記事</a>
			</h2>

			<div id="war-summary" class="war-summary"></div>
			<p id="war-note" class="description war-note" style="display:none;"></p>

			<div class="war-search">
				<label for="war-search-input" class="war-search-label">検索</label>
				<input type="search" id="war-search-input" class="war-search-input"
					placeholder="記事名・投稿者名で絞り込み" autocomplete="off" />
				<button type="button" class="button war-search-clear" id="war-search-clear">クリア</button>
				<span id="war-category-wrap" class="war-category-wrap" style="display:none;">
					<label for="war-category-filter" class="war-search-label">カテゴリ</label>
					<select id="war-category-filter" class="war-category-filter">
						<option value="">すべてのカテゴリ</option>
					</select>
				</span>
				<span id="war-search-count" class="war-search-count"></span>
			</div>

			<div id="war-table"></div>
			<div id="war-pager" class="war-pager"></div>
			<div id="war-status" class="war-status"></div>

			<hr />
			<h2>CSV ダウンロード</h2>
			<p class="description">いま画面に表示している内容（タブ・期間・検索／カテゴリの絞り込み結果）を、そのまま CSV で書き出します。</p>
			<p class="war-csv-buttons">
				<button class="button button-primary" id="war-csv-view">表示中の内容をCSVダウンロード</button>
				<span id="war-csv-hint" class="description" style="display:none;"></span>
			</p>
		</div>
		<?php
	}

	/**
	 * 設定ページ(プロパティ ID 等 + サービスアカウント鍵 + 疎通テスト)。
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '権限がありません。' );
		}
		$client_email = WAR_Settings::sa_client_email();
		$has_key      = WAR_Settings::has_sa_key();
		?>
		<div class="wrap">
			<h1>アクセスランキング設定</h1>

			<h2>GA4 接続</h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'war_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="war_prop"><?php echo esc_html( 'GA4 プロパティ ID(数字)' ); ?></label></th>
						<td><input name="<?php echo esc_attr( WAR_OPT_PROPERTY_ID ); ?>" id="war_prop" type="text"
							value="<?php echo esc_attr( WAR_Settings::property_id() ); ?>" class="regular-text" placeholder="123456789" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="war_regex"><?php echo esc_html( 'スラッグ抽出正規表現' ); ?></label></th>
						<td><input name="<?php echo esc_attr( WAR_OPT_SLUG_REGEX ); ?>" id="war_regex" type="text"
							value="<?php echo esc_attr( get_option( WAR_OPT_SLUG_REGEX, WAR_DEFAULT_SLUG_REGEX ) ); ?>" class="large-text code" /></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html( 'キャッシュ TTL(秒)' ); ?></th>
						<td>
							当日含む: <input name="<?php echo esc_attr( WAR_OPT_CACHE_TTL_OPEN ); ?>" type="number" min="0"
								value="<?php echo esc_attr( get_option( WAR_OPT_CACHE_TTL_OPEN, WAR_DEFAULT_TTL_OPEN ) ); ?>" />
							&nbsp; 過去閉区間: <input name="<?php echo esc_attr( WAR_OPT_CACHE_TTL_CLOSED ); ?>" type="number" min="0"
								value="<?php echo esc_attr( get_option( WAR_OPT_CACHE_TTL_CLOSED, WAR_DEFAULT_TTL_CLOSED ) ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="war_cap"><?php echo esc_html( 'GA4 日次呼び出し上限' ); ?></label></th>
						<td><input name="<?php echo esc_attr( WAR_OPT_GA4_DAILY_CAP ); ?>" id="war_cap" type="number" min="0"
							value="<?php echo esc_attr( get_option( WAR_OPT_GA4_DAILY_CAP, WAR_DEFAULT_GA4_DAILY_CAP ) ); ?>" /> <span class="description">0 = 無制限</span></td>
					</tr>
					<tr>
						<th scope="row"><label for="war_maxdays"><?php echo esc_html( '範囲上限日数' ); ?></label></th>
						<td><input name="<?php echo esc_attr( WAR_OPT_MAX_RANGE_DAYS ); ?>" id="war_maxdays" type="number" min="0"
							value="<?php echo esc_attr( get_option( WAR_OPT_MAX_RANGE_DAYS, WAR_DEFAULT_MAX_RANGE_DAYS ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html( '検索ワード（GSC 連携）' ); ?></th>
						<td>
							<label>
								<input name="<?php echo esc_attr( WAR_OPT_GSC_ENABLED ); ?>" type="checkbox" value="1"
									<?php checked( WAR_Settings::gsc_enabled() ); ?> />
								記事ごとの検索ワードを表示する（Google Search Console を使用）
							</label>
							<p class="description" style="margin-top:6px;">
								有効にすると、全体／自分の記事タブの記事名、カテゴリ別PVタブのカテゴリ名をクリックしたときのポップアップに「検索ワード」が追加されます。<br />
								別途 Search Console API の有効化と、サービスアカウントの Search Console ユーザー追加が必要です。<br />
								<span style="color:#b7791f;">GSC のデータは 2〜3 日遅れで反映され、表示回数の少ない検索語は省略されます。</span>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="war_gsc_site"><?php echo esc_html( 'GSC プロパティ（siteUrl）' ); ?></label></th>
						<td>
							<input name="<?php echo esc_attr( WAR_OPT_GSC_SITE_URL ); ?>" id="war_gsc_site" type="text"
								value="<?php echo esc_attr( WAR_Settings::gsc_site_url() ); ?>" class="regular-text"
								placeholder="https://example.com/　または　sc-domain:example.com" />
							<p class="description">
								Search Console に登録しているプロパティの文字列を<strong>完全一致</strong>で入力。<br />
								URL プレフィックス型は末尾スラッシュまで含めて（例 <code>https://example.com/</code>）、ドメインプロパティは <code>sc-domain:example.com</code>。
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( '設定を保存' ); ?>
			</form>

			<h2>サービスアカウント鍵</h2>
			<p>
				<?php if ( $has_key ) : ?>
					<span class="dashicons dashicons-yes" style="color:#2f855a;"></span> 設定済み
					<?php if ( $client_email ) : ?>（<code><?php echo esc_html( $client_email ); ?></code>）<?php endif; ?>
				<?php else : ?>
					<span class="dashicons dashicons-warning" style="color:#b7791f;"></span> 未設定
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_KEY_ACTION ); ?>" />
				<?php wp_nonce_field( self::SAVE_KEY_ACTION ); ?>
				<p><textarea name="war_sa_key_json" rows="8" class="large-text code" placeholder='ここにサービスアカウント JSON を貼り付け（保存後は再表示されません。空で保存するとクリア）'></textarea></p>
				<?php submit_button( '鍵を保存（暗号化）' ); ?>
			</form>

			<h2>疎通テスト</h2>
			<p>保存後、以下で GA4 への接続を確認できます（管理者のみ）。検索ワード（GSC）連携を有効にしている場合は GSC への接続も併せて確認します。</p>
			<p><button class="button" id="war-diag-btn">疎通テストを実行</button></p>
			<div id="war-diag-result"></div>
			<script>
			(function(){
				var btn = document.getElementById('war-diag-btn');
				var out = document.getElementById('war-diag-result');
				if(!btn) return;
				btn.addEventListener('click', function(e){
					e.preventDefault();
					out.textContent = '実行中…';
					fetch('<?php echo esc_url_raw( rest_url( WAR_REST_NS . '/diag' ) ); ?>', {
						headers: { 'X-WP-Nonce': '<?php echo esc_js( wp_create_nonce( 'wp_rest' ) ); ?>' }
					}).then(function(r){ return r.json(); }).then(function(j){
						var lines = [];
						// GA4。
						lines.push((j.ga4_ok ? '✅ ' : '⚠️ ') + 'GA4: ' + (j.message || '') +
							(j.ga4_ok ? ('（取得行数: ' + j.sample_rows + '）') : ''));
						// GSC(連携が有効なときのみ)。
						if (j.gsc_enabled) {
							lines.push((j.gsc_ok ? '✅ ' : '⚠️ ') + 'GSC: ' + (j.gsc_message || '') +
								(j.gsc_ok ? ('（取得行数: ' + j.gsc_rows + '／siteUrl: ' + (j.gsc_site_url || '') + '）') : ''));
						} else {
							lines.push('ℹ️ GSC: 検索ワード連携は無効です（確認スキップ）。');
						}
						out.innerHTML = lines.map(function(t){
							return '<p style="margin:4px 0">' + t.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;') + '</p>';
						}).join('');
					}).catch(function(err){ out.textContent = 'エラー: ' + err; });
				});
			})();
			</script>
		</div>
		<?php
	}

	/**
	 * サービスアカウント JSON 保存ハンドラ(admin-post)。
	 */
	public function handle_save_sa_key() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '権限がありません。' );
		}
		check_admin_referer( self::SAVE_KEY_ACTION );

		$raw = isset( $_POST['war_sa_key_json'] ) ? wp_unslash( $_POST['war_sa_key_json'] ) : '';
		$res = WAR_Settings::save_sa_key( $raw );

		$status = is_wp_error( $res ) ? 'error' : 'ok';
		$msg    = is_wp_error( $res ) ? $res->get_error_message() : '鍵を保存しました。';
		$url    = add_query_arg(
			array(
				'page'       => self::SETTINGS_SLUG,
				'war_notice' => rawurlencode( $msg ),
				'war_status' => $status,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}
}
