<?php
/**
 * ダッシュボードウィジェット(ログイン後トップ)。
 *
 * - 「自分の記事」+「全体」の 2 ブロックを表示。
 * - 既定 過去30日・上位10件。各ユーザーが設定(歯車)で期間・件数を個人変更可(user_meta)。
 * - データは REST(/war/v1/dashboard)経由でキャッシュ優先取得。描画は JS。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Dashboard {

	const WIDGET_ID = 'war_dashboard_widget';

	/** @var WAR_Dashboard|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widget' ) );
	}

	public function register_widget() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		wp_add_dashboard_widget(
			self::WIDGET_ID,
			'アクセスランキング',
			array( $this, 'render' ),
			array( $this, 'render_config' ) // 設定(歯車)コールバック → 個人設定フォーム
		);
	}

	/**
	 * ウィジェット本体(JS が REST から取得して描画)。
	 */
	public function render() {
		$uid    = get_current_user_id();
		$period = (int) get_user_meta( $uid, WAR_UMETA_DASH_PERIOD, true );
		$count  = (int) get_user_meta( $uid, WAR_UMETA_DASH_COUNT, true );
		if ( $period <= 0 ) {
			$period = WAR_DASH_DEFAULT_PERIOD;
		}
		if ( $count <= 0 ) {
			$count = WAR_DASH_DEFAULT_COUNT;
		}
		$nonce    = wp_create_nonce( 'wp_rest' );
		$base     = esc_url_raw( rest_url( WAR_REST_NS . '/dashboard' ) );
		$more_url = esc_url( admin_url( 'admin.php?page=' . WAR_Admin::MENU_SLUG ) );
		?>
		<div class="war-dash" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-base="<?php echo esc_attr( $base ); ?>">
			<p class="description">過去 <?php echo (int) $period; ?> 日・上位 <?php echo (int) $count; ?> 件</p>
			<h4 style="margin:14px 0 6px;">あなたの記事</h4>
			<div class="war-block" data-scope="mine"><em>読み込み中…</em></div>
			<h4 style="margin:14px 0 6px;">サイト全体</h4>
			<div class="war-block" data-scope="overall"><em>読み込み中…</em></div>
			<?php if ( current_user_can( 'edit_others_posts' ) ) : ?>
			<p><a href="<?php echo $more_url; // phpcs:ignore ?>">もっと見る →</a></p>
			<?php endif; ?>
		</div>
		<script>
		(function(){
			var root = document.currentScript.previousElementSibling;
			while(root && !(root.classList && root.classList.contains('war-dash'))){ root = root.previousElementSibling; }
			if(!root){ return; }
			var nonce = root.getAttribute('data-nonce');
			var base  = root.getAttribute('data-base');
			function escapeHtml(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }
			function render(items){
				var max = 0;
				items.forEach(function(it){ var pv = +it.pv || 0; if(pv>max){ max=pv; } });
				if(max<=0){ max = 1; }
				// スタイルは各要素の style 属性に直接付与(管理画面での <style> 除去やキャッシュに影響されない)。
				var ulS   = 'margin:0;padding:0;list-style:none;';
				var liS   = 'margin:0 0 8px;';
				var labS  = 'display:flex;justify-content:space-between;gap:8px;font-size:12px;line-height:1.3;margin-bottom:3px;';
				var nameS = 'overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';
				var pvS   = 'flex:0 0 auto;color:#50575e;';
				var trkS  = 'display:block;background:#e2e4e7;border-radius:3px;height:12px;width:100%;overflow:hidden;';
				var filS  = 'display:block;background:#2271b1;height:12px;border-radius:3px;';
				var html = '<ul style="' + ulS + '">';
				items.forEach(function(it){
					var label = it.title || it.slug || '';
					var pv = +it.pv || 0;
					var pct = Math.max(2, Math.round(pv / max * 100));
					html += '<li style="' + liS + '">'
						+ '<span style="' + labS + '">'
						+ '<span style="' + nameS + '" title="' + escapeHtml(label) + '">' + escapeHtml(label) + '</span>'
						+ '<span style="' + pvS + '">' + pv.toLocaleString() + ' PV</span>'
						+ '</span>'
						+ '<span style="' + trkS + '"><span style="' + filS + 'width:' + pct + '%;"></span></span>'
						+ '</li>';
				});
				html += '</ul>';
				return html;
			}
			function load(scope){
				var box = root.querySelector('.war-block[data-scope="'+scope+'"]');
				fetch(base + '?scope=' + scope, { headers: { 'X-WP-Nonce': nonce } })
					.then(function(r){ return r.json(); })
					.then(function(j){
						if(!j || !j.items || !j.items.length){ box.innerHTML = '<em>データがありません</em>'; return; }
						box.innerHTML = render(j.items);
					})
					.catch(function(){ box.innerHTML = '<em>取得に失敗しました</em>'; });
			}
			load('mine'); load('overall');
		})();
		</script>
		<?php
	}

	/**
	 * 個人設定フォーム(歯車)。期間・件数のプリセットを user_meta に保存。
	 */
	public function render_config() {
		$uid = get_current_user_id();

		// 保存処理(ダッシュボードのウィジェット設定 POST)。
		if ( isset( $_POST['war_dash_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			check_admin_referer( 'war_dash_config', 'war_dash_nonce' );
			$period = isset( $_POST[ WAR_UMETA_DASH_PERIOD ] ) ? (int) $_POST[ WAR_UMETA_DASH_PERIOD ] : WAR_DASH_DEFAULT_PERIOD;
			$cnt    = isset( $_POST[ WAR_UMETA_DASH_COUNT ] ) ? (int) $_POST[ WAR_UMETA_DASH_COUNT ] : WAR_DASH_DEFAULT_COUNT;

			$period = in_array( $period, array( 7, 30, 90 ), true ) ? $period : WAR_DASH_DEFAULT_PERIOD;
			$cnt    = max( 5, min( 20, $cnt ) );

			update_user_meta( $uid, WAR_UMETA_DASH_PERIOD, $period );
			update_user_meta( $uid, WAR_UMETA_DASH_COUNT, $cnt );
		}

		$period = (int) get_user_meta( $uid, WAR_UMETA_DASH_PERIOD, true );
		$count  = (int) get_user_meta( $uid, WAR_UMETA_DASH_COUNT, true );
		if ( $period <= 0 ) {
			$period = WAR_DASH_DEFAULT_PERIOD;
		}
		if ( $count <= 0 ) {
			$count = WAR_DASH_DEFAULT_COUNT;
		}

		wp_nonce_field( 'war_dash_config', 'war_dash_nonce' );
		?>
		<input type="hidden" name="war_dash_submit" value="1" />
		<p>
			<label>期間:
				<select name="<?php echo esc_attr( WAR_UMETA_DASH_PERIOD ); ?>">
					<?php foreach ( array( 7, 30, 90 ) as $d ) : ?>
						<option value="<?php echo (int) $d; ?>" <?php selected( $period, $d ); ?>><?php echo (int) $d; ?> 日</option>
					<?php endforeach; ?>
				</select>
			</label>
		</p>
		<p>
			<label>件数:
				<input type="number" name="<?php echo esc_attr( WAR_UMETA_DASH_COUNT ); ?>" min="5" max="20" value="<?php echo (int) $count; ?>" />
				<span class="description">(5〜20)</span>
			</label>
		</p>
		<?php
	}
}
