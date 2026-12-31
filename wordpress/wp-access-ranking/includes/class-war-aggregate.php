<?php
/**
 * 集計ロジック。
 *
 * - pagePath のスラッグ正規化
 * - WP から slug -> {著者, 投稿日, タイトル, カテゴリ[]} マップを生成
 * - GA4 の [pagePath => pv] と突き合わせて 5 種のランキングを集計
 *     overall       : 記事別 PV 降順(PV0 の公開記事も含む)
 *     author_pv     : 著者別 合計 PV 降順(記事数も付す)
 *     author_posts  : 著者別 記事数(範囲内に投稿された本数)降順
 *     category_pv   : カテゴリ別 PV 降順(複数カテゴリは重複計上)
 *     mine          : 指定著者の記事のみ PV 降順(PV0 の記事も含む)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Aggregate {

	/**
	 * pagePath をスラッグ単体へ正規化する。
	 * 設定の抽出正規表現(キャプチャ 1 をスラッグとみなす)を優先し、
	 * 失敗時は末尾セグメントへフォールバック。
	 *
	 * @param string $page_path 例 "/cheap-wordpress/?utm=1"
	 * @return string スラッグ(小文字化なし。WP の post_name と直接比較)
	 */
	public static function slug_from_path( $page_path ) {
		$path = (string) $page_path;
		if ( '' === $path ) {
			return '';
		}
		$regex = (string) get_option( WAR_OPT_SLUG_REGEX, WAR_DEFAULT_SLUG_REGEX );

		$slug = '';
		if ( '' !== $regex ) {
			// 設定の正規表現が不正でも警告を潰して安全にフォールバックさせる。
			$matched = @preg_match( $regex, $path, $m ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( 1 === $matched && isset( $m[1] ) && '' !== $m[1] ) {
				$slug = $m[1];
			}
		}

		if ( '' === $slug ) {
			// フォールバック: クエリ/アンカーを除去し末尾セグメント。
			$clean = preg_replace( '/[?#].*$/', '', $path );
			$clean = rtrim( (string) $clean, '/' );
			$parts = explode( '/', $clean );
			$slug  = end( $parts );
		}

		return rawurldecode( (string) $slug );
	}

	/**
	 * 公開記事から slug をキーにしたマップを生成する。
	 *
	 * @param string|null $posted_start 範囲内投稿数カウント用の下限(YYYY-MM-DD) or null
	 * @param string|null $posted_end   同上限
	 * @return array<string,array{post_id:int,author_id:int,author:string,title:string,url:string,path:string,posted:string,categories:string[],filter_cats:string[],in_range:bool}>
	 */
	public static function build_post_map( $posted_start = null, $posted_end = null ) {
		$map = array();

		$q = new WP_Query(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'fields'                 => 'ids',
			)
		);

		$start_ts = $posted_start ? strtotime( $posted_start . ' 00:00:00' ) : null;
		$end_ts   = $posted_end ? strtotime( $posted_end . ' 23:59:59' ) : null;

		foreach ( $q->posts as $post_id ) {
			$post_id = (int) $post_id;
			$slug    = get_post_field( 'post_name', $post_id );
			if ( '' === $slug ) {
				continue;
			}

			$author_id = (int) get_post_field( 'post_author', $post_id );
			$posted    = get_post_field( 'post_date', $post_id ); // サイトTZのローカル時刻

			$cats = array();
			$filter_cats = array(); // フィルタ用: 所属カテゴリ + その全祖先(親カテゴリ選択で子孫記事を含めるため)。
			foreach ( (array) get_the_category( $post_id ) as $c ) {
				if ( ! isset( $c->name ) || '' === $c->name ) {
					continue;
				}
				$cats[] = $c->name; // 表示用は所属カテゴリのみ。
				$filter_cats[ $c->name ] = true;
				// 祖先カテゴリ名もフィルタ用集合に加える。
				if ( isset( $c->term_id ) ) {
					foreach ( get_ancestors( (int) $c->term_id, 'category', 'taxonomy' ) as $anc_id ) {
						$anc = get_term( (int) $anc_id, 'category' );
						if ( $anc && ! is_wp_error( $anc ) && '' !== $anc->name ) {
							$filter_cats[ $anc->name ] = true;
						}
					}
				}
			}
			$filter_cats = array_keys( $filter_cats );

			$in_range = true;
			if ( null !== $start_ts || null !== $end_ts ) {
				$pts = strtotime( $posted );
				$in_range = ( null === $start_ts || $pts >= $start_ts )
					&& ( null === $end_ts || $pts <= $end_ts );
			}

			$map[ $slug ] = array(
				'post_id'     => $post_id,
				'author_id'   => $author_id,
				'author'      => self::author_name( $author_id ),
				'title'       => get_the_title( $post_id ),
				'url'         => get_permalink( $post_id ),
				'path'        => self::path_from_url( get_permalink( $post_id ) ),
				'posted'      => $posted,
				'categories'  => $cats,
				'filter_cats' => $filter_cats,
				'in_range'    => $in_range,
			);
		}

		return $map;
	}

	/**
	 * フルパーマリンク URL から GA4 pagePath 相当のパスを導出する。
	 *
	 * GA4 の pagePath は「ホスト以降のパス(例 /cheap-wordpress/)」。
	 * get_permalink のフル URL から parse_url でパス部分を取り出し、記事ドリルダウン
	 * (流入元・検索ワード)で GA4 の pagePath / GSC の page フィルタに使う。
	 * クエリ・フラグメントは落とす(GA4 の pagePath はクエリを含み得るが、記事識別には
	 * パス部分で十分で、EXACT が揺れる環境は BEGINS_WITH に切り替える方針)。
	 *
	 * @param string $url フルパーマリンク。
	 * @return string パス(先頭スラッシュ付き)。導出不能時は空文字。
	 */
	public static function path_from_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return '';
		}
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return '';
		}
		return $path;
	}

	/**
	 * 著者 ID から表示名(なければログイン名)を返す。
	 *
	 * @param int $author_id
	 * @return string
	 */
	private static function author_name( $author_id ) {
		$name = get_the_author_meta( 'display_name', $author_id );
		if ( '' === $name ) {
			$name = get_the_author_meta( 'user_login', $author_id );
		}
		return '' !== $name ? $name : ( '#' . $author_id );
	}

	/**
	 * 公開記事が属する全カテゴリの階層ツリーを返す(ドロップダウンのインデント表示用)。
	 *
	 * 親カテゴリを選ぶと子孫記事も含めるフィルタと整合させるため、
	 * 各カテゴリ名に depth(階層の深さ 0 起点)と parent(親カテゴリ名)を付す。
	 * name をキーに一意化する(同名カテゴリは WP 上まれなため name 基準で十分)。
	 *
	 * @param array $post_map build_post_map の戻り
	 * @return array<int,array{name:string,depth:int,parent:string}> ツリー順(親→子)で並ぶ
	 */
	public static function category_tree( array $post_map ) {
		// 記事が属するカテゴリ名を集める。
		$used = array();
		foreach ( $post_map as $info ) {
			foreach ( (array) $info['categories'] as $cat ) {
				$used[ $cat ] = true;
			}
		}
		if ( empty( $used ) ) {
			return array();
		}

		// 使用カテゴリ + その全祖先を term として収集(祖先は選択肢に要る)。
		$terms_by_id   = array(); // term_id => WP_Term
		$name_to_id    = array();
		$all_cats      = get_categories( array( 'hide_empty' => false ) );
		foreach ( $all_cats as $t ) {
			$name_to_id[ $t->name ] = (int) $t->term_id;
			$terms_by_id[ (int) $t->term_id ] = $t;
		}

		$needed = array(); // term_id => true
		foreach ( array_keys( $used ) as $cat_name ) {
			if ( ! isset( $name_to_id[ $cat_name ] ) ) {
				continue;
			}
			$tid = $name_to_id[ $cat_name ];
			$needed[ $tid ] = true;
			foreach ( get_ancestors( $tid, 'category', 'taxonomy' ) as $anc_id ) {
				$needed[ (int) $anc_id ] = true;
			}
		}

		// depth と parent 名を付けてツリー順(親→子)に並べる。
		$nodes = array();
		foreach ( array_keys( $needed ) as $tid ) {
			if ( ! isset( $terms_by_id[ $tid ] ) ) {
				continue;
			}
			$t        = $terms_by_id[ $tid ];
			$ancestors = get_ancestors( $tid, 'category', 'taxonomy' ); // 近い親→遠い祖先
			$depth     = count( $ancestors );
			$parent    = '';
			if ( $depth > 0 && isset( $terms_by_id[ (int) $ancestors[0] ] ) ) {
				$parent = $terms_by_id[ (int) $ancestors[0] ]->name;
			}
			$nodes[] = array(
				'name'   => $t->name,
				'depth'  => $depth,
				'parent' => $parent,
				'_path'  => self::term_path_names( $tid, $terms_by_id ),
			);
		}

		// ツリー順: ルートからのパス名で辞書順に並べると親→子の順になる。
		usort(
			$nodes,
			static function ( $a, $b ) {
				return strcmp( $a['_path'], $b['_path'] );
			}
		);
		// 内部用キーを落とす。
		foreach ( $nodes as &$n ) {
			unset( $n['_path'] );
		}
		unset( $n );

		return $nodes;
	}

	/**
	 * あるカテゴリ名(＋その全子孫カテゴリ)に属する公開記事の pagePath / フル URL を返す。
	 *
	 * カテゴリ別ドリルダウン(方式B)で、GA4(pagePath の inListFilter)と
	 * GSC(page の OR フィルタ)に渡す記事群を解決する。親カテゴリを選べば子孫記事も含める。
	 *
	 * 判定は記事マップの filter_cats(所属＋全祖先カテゴリ名)に選択カテゴリ名を含むか。
	 * これは記事一覧のカテゴリフィルタと同じ意味(親選択で子孫記事も一致)。
	 *
	 * API のフィルタ件数上限・URL 長の暴発を避けるため、paths/urls は $cap 件で打ち切る
	 * (PV 降順などの優先順は持たないため登録順。capped=true で UI に注記させる)。
	 *
	 * @param array  $post_map build_post_map の戻り(filter_cats/path/url を含む)。
	 * @param string $category 選択カテゴリ名。
	 * @param int    $cap      取得する記事パスの上限(既定 200)。
	 * @return array{paths:string[],urls:string[],count:int,capped:bool}
	 */
	public static function category_targets( array $post_map, $category, $cap = 200 ) {
		$category = (string) $category;
		$cap      = max( 1, (int) $cap );
		$paths    = array();
		$urls     = array();
		$total    = 0;

		if ( '' !== $category ) {
			foreach ( $post_map as $info ) {
				$cats = isset( $info['filter_cats'] ) ? (array) $info['filter_cats'] : array();
				if ( ! in_array( $category, $cats, true ) ) {
					continue;
				}
				$total++;
				if ( count( $paths ) >= $cap ) {
					continue; // 件数は数え続けるがリストは cap で打ち切り。
				}
				$p = isset( $info['path'] ) ? (string) $info['path'] : '';
				$u = isset( $info['url'] ) ? (string) $info['url'] : '';
				if ( '' !== $p ) {
					$paths[] = $p;
				}
				if ( '' !== $u ) {
					$urls[] = $u;
				}
			}
		}

		return array(
			'paths'  => array_values( array_unique( $paths ) ),
			'urls'   => array_values( array_unique( $urls ) ),
			'count'  => $total,
			'capped' => ( $total > count( $paths ) ),
		);
	}

	/**
	 * 日別 PV のマップを、期間内の全日付を含む連続した系列へ 0 埋めする(PV 推移グラフ用)。
	 *
	 * GA4 は PV が 0 の日の行を返さないため、そのままでは折れ線が途切れる。
	 * 開始日〜終了日の全日付を昇順で並べ、データの無い日は 0 とする。
	 *
	 * @param array<string,int> $map   [YYYY-MM-DD => pv]
	 * @param string            $start YYYY-MM-DD。
	 * @param string            $end   YYYY-MM-DD。
	 * @return array<int,array{d:string,pv:int}>
	 */
	public static function fill_daily_series( array $map, $start, $end ) {
		$out  = array();
		$utc  = new DateTimeZone( 'UTC' );
		$cur  = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $start, $utc );
		$last = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $end, $utc );
		if ( ! $cur || ! $last ) {
			return $out;
		}
		$guard = 0; // 想定外の巨大な期間でも暴走しないよう日数に上限を置く。
		while ( $cur <= $last && $guard < 20000 ) {
			$d     = $cur->format( 'Y-m-d' );
			$out[] = array(
				'd'  => $d,
				'pv' => isset( $map[ $d ] ) ? (int) $map[ $d ] : 0,
			);
			$cur = $cur->modify( '+1 day' );
			$guard++;
		}
		return $out;
	}

	/**
	 * term のルートからのパス名(例 "IT/技術/WordPress")を返す。ツリー順ソート用。
	 *
	 * @param int   $term_id
	 * @param array $terms_by_id term_id => WP_Term
	 * @return string
	 */
	private static function term_path_names( $term_id, array $terms_by_id ) {
		$ancestors = array_reverse( get_ancestors( (int) $term_id, 'category', 'taxonomy' ) ); // 遠い祖先→近い親
		$parts     = array();
		foreach ( $ancestors as $aid ) {
			if ( isset( $terms_by_id[ (int) $aid ] ) ) {
				$parts[] = $terms_by_id[ (int) $aid ]->name;
			}
		}
		if ( isset( $terms_by_id[ (int) $term_id ] ) ) {
			$parts[] = $terms_by_id[ (int) $term_id ]->name;
		}
		return implode( '/', $parts );
	}

	/**
	 * GA4 の [pagePath => pv] を [slug => pv] へ畳み込む。
	 * 同一スラッグに解決される複数パス(末尾スラッシュ有無等)は合算。
	 *
	 * @param array<string,int> $pv_by_path
	 * @return array<string,int>
	 */
	public static function fold_pv_by_slug( array $pv_by_path ) {
		$out = array();
		foreach ( $pv_by_path as $path => $pv ) {
			$slug = self::slug_from_path( $path );
			if ( '' === $slug ) {
				continue;
			}
			$out[ $slug ] = ( isset( $out[ $slug ] ) ? $out[ $slug ] : 0 ) + (int) $pv;
		}
		return $out;
	}

	/**
	 * サマリー: 総PV数・発信記事数・サイト全体PV(参考値)を算出する。
	 *
	 * - total_pv     : 選択範囲内に閲覧された、記事(公開中 post)にマッチした PV の合計。
	 * - posts        : 選択範囲内に「公開された」記事数(定義B。in_range=true の件数)。
	 * - site_total_pv: 参考値。既定(全体タブ)では GA4 が返した全 pagePath の
	 *                  screenPageViews 合計(トップ・一覧・固定ページ等を含むサイト全体の
	 *                  表示回数)。追加 API 呼び出しは不要(既取得の生データを合算するだけ)。
	 *                  null の場合は生データが無い(算出不能)ことを表す。
	 *
	 * $only_author_id を渡すと(自分の記事タブ)、total_pv / posts を「その著者の記事」
	 * だけに絞り、site_total_pv も「その著者の記事の PV 合計」に置き換える(サイト全体PV
	 * ではなく自分の記事に閉じた参考値=自分の記事の素の合計PV)。$posted_end を渡すと
	 * 「公開日 <= 終了日」の記事だけを対象にし、rank_posts の一覧と件数が一致する。
	 *
	 * @param array<string,int>      $pv_by_slug     記事スラッグに畳んだ PV。
	 * @param array                  $post_map       author_id / posted / in_range 付き。
	 * @param array<string,int>|null $pv_by_path     GA4 の生 [pagePath => pv]。省略時は全体タブの site_total_pv を付けない。
	 * @param int|null               $only_author_id 指定時はその著者の記事だけで集計(自分の記事タブ)。
	 * @param string|null            $posted_end     選択期間の終了日(YYYY-MM-DD)。これより後に公開された記事は total_pv / 自分PV合計から除外。
	 * @return array{total_pv:int,posts:int,site_total_pv?:int}
	 */
	public static function summary( array $pv_by_slug, array $post_map, $pv_by_path = null, $only_author_id = null, $posted_end = null ) {
		$only_author_id = ( null === $only_author_id ) ? null : (int) $only_author_id;
		$end_ts         = $posted_end ? strtotime( $posted_end . ' 23:59:59' ) : null;

		// 対象記事スラッグの集合(著者/公開日で絞り込み)。スラッグ -> true。
		$target = array();
		$posts  = 0;
		foreach ( $post_map as $slug => $info ) {
			if ( null !== $only_author_id && (int) ( $info['author_id'] ?? 0 ) !== $only_author_id ) {
				continue;
			}
			// 終了日より後に公開された記事は total_pv 対象外(一覧と整合)。
			if ( null !== $end_ts && ! empty( $info['posted'] ) ) {
				$pts = strtotime( $info['posted'] );
				if ( false !== $pts && $pts > $end_ts ) {
					continue;
				}
			}
			$target[ $slug ] = true;
			if ( ! empty( $info['in_range'] ) ) {
				$posts++;
			}
		}

		$total_pv = 0;
		foreach ( $pv_by_slug as $slug => $pv ) {
			if ( isset( $target[ $slug ] ) ) {
				$total_pv += (int) $pv;
			}
		}

		$out = array( 'total_pv' => $total_pv, 'posts' => $posts );

		if ( null !== $only_author_id ) {
			// 自分の記事タブ: サイト全体PVは意味を持たないので、参考値を
			// 「自分の記事の素の合計PV(=total_pv)」に置き換える。
			$out['site_total_pv'] = $total_pv;
		} elseif ( is_array( $pv_by_path ) ) {
			$site_total = 0;
			foreach ( $pv_by_path as $pv ) {
				$site_total += (int) $pv;
			}
			$out['site_total_pv'] = $site_total;
		}

		return $out;
	}

	/**
	 * 記事別ランキング(overall / mine)。
	 *
	 * post_map(公開記事全体)を起点に全記事を行にし、PV は pv_by_slug から引く
	 * (GA4 に行が無い=PV0 の記事も一覧に含める)。PV 降順ソートで PV0 は末尾に並ぶ。
	 * WP の公開記事一覧を正として扱うため、GA4 にしか存在しない pagePath は対象外
	 * (記事以外の URL=トップ/一覧/固定ページ等は執筆者向けランキングに含めない)。
	 *
	 * $posted_end を渡すと、その日付の終端(23:59:59)より後に公開された記事は除外する
	 * (過去期間を選んだとき、当時まだ存在しなかった記事をランキングに出さないため)。
	 *
	 * @param array<string,int> $pv_by_slug
	 * @param array             $post_map
	 * @param int               $limit
	 * @param int|null          $only_author_id mine の場合に指定。null なら全記事。
	 * @param string|null       $posted_end     選択期間の終了日(YYYY-MM-DD)。これより後の公開記事を除外。
	 * @return array<int,array{slug:string,title:string,url:string,path:string,author:string,posted:string,categories:string[],filter_cats:string[],pv:int}>
	 */
	public static function rank_posts( array $pv_by_slug, array $post_map, $limit, $only_author_id = null, $posted_end = null ) {
		$rows = array();

		// 期間終了時点で未公開の記事を除外するための上限タイムスタンプ。
		$end_ts = $posted_end ? strtotime( $posted_end . ' 23:59:59' ) : null;

		// 公開記事全体を起点に行を作る。PV は pv_by_slug から引き、無ければ 0。
		foreach ( $post_map as $slug => $info ) {
			if ( null !== $only_author_id && (int) $info['author_id'] !== (int) $only_author_id ) {
				continue;
			}
			// 選択期間の終了時点でまだ公開されていなかった記事は出さない。
			if ( null !== $end_ts ) {
				$pts = isset( $info['posted'] ) ? strtotime( (string) $info['posted'] ) : false;
				if ( false !== $pts && $pts > $end_ts ) {
					continue;
				}
			}
			$pv = isset( $pv_by_slug[ $slug ] ) ? (int) $pv_by_slug[ $slug ] : 0;
			$rows[] = array(
				'slug'        => $slug,
				'title'       => $info['title'],
				'url'         => isset( $info['url'] ) ? $info['url'] : '',
				'path'        => isset( $info['path'] ) ? $info['path'] : '',
				'author'      => $info['author'],
				'posted'      => isset( $info['posted'] ) ? substr( (string) $info['posted'], 0, 10 ) : '',
				'categories'  => isset( $info['categories'] ) ? array_values( (array) $info['categories'] ) : array(),
				'filter_cats' => isset( $info['filter_cats'] ) ? array_values( (array) $info['filter_cats'] ) : array(),
				'pv'          => $pv,
			);
		}

		return self::sort_and_limit( $rows, 'pv', $limit );
	}

	/**
	 * 著者別 PV ランキング(author_pv)。合計 PV 降順、記事数(マップ全体)も付す。
	 *
	 * @param array<string,int> $pv_by_slug
	 * @param array             $post_map
	 * @param int               $limit
	 * @return array<int,array{author_id:int,author:string,pv:int,posts:int}>
	 */
	public static function rank_author_pv( array $pv_by_slug, array $post_map, $limit ) {
		$agg = array(); // author_id => [author, pv, posts]
		// 投稿数(全体)を著者別に先に数える。
		foreach ( $post_map as $info ) {
			$aid = (int) $info['author_id'];
			if ( ! isset( $agg[ $aid ] ) ) {
				$agg[ $aid ] = array( 'author_id' => $aid, 'author' => $info['author'], 'pv' => 0, 'posts' => 0 );
			}
			$agg[ $aid ]['posts']++;
		}
		// PV を著者別に合算。
		foreach ( $pv_by_slug as $slug => $pv ) {
			if ( ! isset( $post_map[ $slug ] ) ) {
				continue;
			}
			$aid = (int) $post_map[ $slug ]['author_id'];
			if ( ! isset( $agg[ $aid ] ) ) {
				$agg[ $aid ] = array( 'author_id' => $aid, 'author' => $post_map[ $slug ]['author'], 'pv' => 0, 'posts' => 0 );
			}
			$agg[ $aid ]['pv'] += (int) $pv;
		}
		return self::sort_and_limit( array_values( $agg ), 'pv', $limit );
	}

	/**
	 * 著者別 記事数ランキング(author_posts)。範囲内に投稿された本数で降順。
	 *
	 * @param array $post_map in_range フラグ付き
	 * @param int   $limit
	 * @return array<int,array{author_id:int,author:string,posts:int}>
	 */
	public static function rank_author_posts( array $post_map, $limit ) {
		$agg = array();
		foreach ( $post_map as $info ) {
			if ( empty( $info['in_range'] ) ) {
				continue;
			}
			$aid = (int) $info['author_id'];
			if ( ! isset( $agg[ $aid ] ) ) {
				$agg[ $aid ] = array( 'author_id' => $aid, 'author' => $info['author'], 'posts' => 0 );
			}
			$agg[ $aid ]['posts']++;
		}
		return self::sort_and_limit( array_values( $agg ), 'posts', $limit );
	}

	/**
	 * カテゴリ別 PV ランキング(category_pv)。複数カテゴリは各カテゴリに全 PV を重複計上。
	 *
	 * @param array<string,int> $pv_by_slug
	 * @param array             $post_map
	 * @param int               $limit
	 * @return array<int,array{category:string,pv:int,posts:int}>
	 */
	public static function rank_category_pv( array $pv_by_slug, array $post_map, $limit ) {
		$agg = array(); // category => [pv, posts]
		// 投稿数(全体)をカテゴリ別に。
		foreach ( $post_map as $info ) {
			foreach ( (array) $info['categories'] as $cat ) {
				if ( ! isset( $agg[ $cat ] ) ) {
					$agg[ $cat ] = array( 'category' => $cat, 'pv' => 0, 'posts' => 0 );
				}
				$agg[ $cat ]['posts']++;
			}
		}
		// PV をカテゴリ別に重複計上。
		foreach ( $pv_by_slug as $slug => $pv ) {
			if ( ! isset( $post_map[ $slug ] ) ) {
				continue;
			}
			foreach ( (array) $post_map[ $slug ]['categories'] as $cat ) {
				if ( ! isset( $agg[ $cat ] ) ) {
					$agg[ $cat ] = array( 'category' => $cat, 'pv' => 0, 'posts' => 0 );
				}
				$agg[ $cat ]['pv'] += (int) $pv;
			}
		}
		return self::sort_and_limit( array_values( $agg ), 'pv', $limit );
	}

	/**
	 * 指定キーで降順ソートし、上位 limit 件に絞る。limit<=0 は全件。
	 *
	 * @param array  $rows
	 * @param string $key
	 * @param int    $limit
	 * @return array
	 */
	private static function sort_and_limit( array $rows, $key, $limit ) {
		usort(
			$rows,
			static function ( $a, $b ) use ( $key ) {
				$av = (int) $a[ $key ];
				$bv = (int) $b[ $key ];
				if ( $av !== $bv ) {
					return $bv <=> $av; // 主キー降順。
				}
				// 同着時は公開日の新しい順(posted がある行=記事別のみ。無ければ 0)。
				$ad = isset( $a['posted'] ) ? (string) $a['posted'] : '';
				$bd = isset( $b['posted'] ) ? (string) $b['posted'] : '';
				return strcmp( $bd, $ad );
			}
		);
		$limit = (int) $limit;
		if ( $limit > 0 && count( $rows ) > $limit ) {
			$rows = array_slice( $rows, 0, $limit );
		}
		return $rows;
	}
}
