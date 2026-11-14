<?php
/**
 * CSV 生成・配信(UTF-8 BOM 付き・管理者向け)。
 * 画面で表示中の View(選択中タブ=kind + 選択中期間)を全件エクスポートする。
 *
 * kind:
 *   overall       : 順位,公開日,投稿者,記事名,URL,PV
 *   mine          : 順位,公開日,投稿者,記事名,URL,PV(自分の記事に限定)
 *   author_pv     : 順位,投稿者,記事数,合計PV
 *   author_posts  : 順位,投稿者,記事数
 *   category_pv   : 順位,カテゴリ,記事数,PV
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_CSV {

	/**
	 * CSV をストリーム配信する(ヘッダ + 本文を echo。呼び出し側は直後に exit)。
	 *
	 * @param string $kind
	 * @param array  $result compute_ranking の戻り(items を含む)
	 * @param string $start  YYYY-MM-DD
	 * @param string $end    YYYY-MM-DD
	 * @return void
	 */
	public static function stream( $kind, array $result, $start, $end ) {
		$s        = gmdate( 'Ymd', strtotime( $start ) );
		$e        = gmdate( 'Ymd', strtotime( $end ) );
		$filename = $kind . '_' . $s . '-' . $e . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'w' );

		// Excel 文字化け対策の UTF-8 BOM。
		fwrite( $out, "\xEF\xBB\xBF" );

		list( $header, $rows ) = self::to_rows( $kind, isset( $result['items'] ) ? $result['items'] : array() );

		fputcsv( $out, $header );
		foreach ( $rows as $row ) {
			fputcsv( $out, $row );
		}
		fclose( $out );
	}

	/**
	 * kind ごとにヘッダ行とデータ行(順位付き)を生成。
	 *
	 * @param string $kind
	 * @param array  $items
	 * @return array{0:string[],1:array<int,array>}
	 */
	private static function to_rows( $kind, array $items ) {
		$rows = array();

		switch ( $kind ) {
			case 'overall':
			case 'mine':
				$header = array( '順位', '公開日', '投稿者', '記事名', 'URL', 'PV' );
				$ranks  = self::tie_ranks( $items, 'pv' );
				foreach ( $items as $i => $it ) {
					$rows[] = array(
						$ranks[ $i ],
						isset( $it['posted'] ) ? $it['posted'] : '',
						isset( $it['author'] ) ? $it['author'] : '',
						isset( $it['title'] ) ? $it['title'] : '',
						isset( $it['url'] ) ? $it['url'] : '',
						isset( $it['pv'] ) ? (int) $it['pv'] : 0,
					);
				}
				break;

			case 'author_pv':
				$header = array( '順位', '投稿者', '記事数', '合計PV' );
				$ranks  = self::tie_ranks( $items, 'pv' );
				foreach ( $items as $i => $it ) {
					$rows[] = array(
						$ranks[ $i ],
						isset( $it['author'] ) ? $it['author'] : '',
						isset( $it['posts'] ) ? (int) $it['posts'] : 0,
						isset( $it['pv'] ) ? (int) $it['pv'] : 0,
					);
				}
				break;

			case 'author_posts':
				$header = array( '順位', '投稿者', '記事数' );
				$ranks  = self::tie_ranks( $items, 'posts' );
				foreach ( $items as $i => $it ) {
					$rows[] = array(
						$ranks[ $i ],
						isset( $it['author'] ) ? $it['author'] : '',
						isset( $it['posts'] ) ? (int) $it['posts'] : 0,
					);
				}
				break;

			case 'category_pv':
				$header = array( '順位', 'カテゴリ', '記事数', 'PV' );
				$ranks  = self::tie_ranks( $items, 'pv' );
				foreach ( $items as $i => $it ) {
					$rows[] = array(
						$ranks[ $i ],
						isset( $it['category'] ) ? $it['category'] : '',
						isset( $it['posts'] ) ? (int) $it['posts'] : 0,
						isset( $it['pv'] ) ? (int) $it['pv'] : 0,
					);
				}
				break;

			default:
				$header = array();
		}

		return array( $header, $rows );
	}

	/**
	 * 標準競技順位(1,2,2,4…)を算出する。items は降順ソート済み前提。
	 * 同値は同順位、次は件数分飛ばす。
	 *
	 * @param array  $items
	 * @param string $metric 順位基準のキー(pv / posts)
	 * @return array<int,int> items と同じインデックスの順位配列
	 */
	private static function tie_ranks( array $items, $metric ) {
		$ranks    = array();
		$prev_val = null;
		$i        = 0;
		foreach ( $items as $it ) {
			$val = isset( $it[ $metric ] ) ? (int) $it[ $metric ] : 0;
			if ( 0 === $i || $val !== $prev_val ) {
				$ranks[ $i ] = $i + 1;
			} else {
				$ranks[ $i ] = $ranks[ $i - 1 ];
			}
			$prev_val = $val;
			$i++;
		}
		return $ranks;
	}
}
