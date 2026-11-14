<?php
/**
 * 流入元(参照元/メディア)の正規化とチャネル別 2 段グルーピング。
 *
 * GA4 の sessionSourceMedium は "google / organic" / "t.co / referral" / "(direct) / (none)"
 * のような生文字列で、同じサービスが複数表記で割れる(t.co / twitter.com / x.com など)。
 * 正規化テーブルで人間に分かる名前へ束ね、GA4 が返した sessionDefaultChannelGroup を
 * 大分類として「チャネル → 実参照元」の 2 段に畳む。
 *
 * テーブルに無い参照元は生ドメインのまま残す(取りこぼさない)。SNS/検索が増えたら
 * $map に 1 行足すだけで拡張できる。
 *
 * AI サービス(ChatGPT / Perplexity / Gemini 等の回答リンクからの人間の流入)は、
 * GA4 上は Referral(参照サイト)に分類されるため、独自に「AI 流入」チャネルへ束ね直す
 * (rules() の AI 行 = 表示名、ai_matches() = チャネル束ねの判定、の 2 箇所を対応させる)。
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WAR_Source {

	/**
	 * source(ドメイン/サービス名) → 表示名の正規化テーブル。
	 * キーは小文字化した source 文字列の「含む」判定で評価する(前方一致ではなく部分一致)。
	 * 評価は配列順。より限定的なキーを先に置く。
	 *
	 * @return array<int,array{match:string,label:string}>
	 */
	private static function rules() {
		return array(
			// --- AI サービス(回答リンクからの人間の流入)。チャネルは「AI 流入」に束ねる(ai_sources)。
			//     ※ 検索の "google" 等より前に置き、より限定的なホストを先に判定する。
			array( 'match' => 'chatgpt.com',       'label' => 'ChatGPT' ),
			array( 'match' => 'chat.openai.com',   'label' => 'ChatGPT' ),
			array( 'match' => 'openai.com',        'label' => 'ChatGPT' ),
			array( 'match' => 'perplexity.ai',     'label' => 'Perplexity' ),
			array( 'match' => 'gemini.google',     'label' => 'Gemini' ),
			array( 'match' => 'bard.google',       'label' => 'Gemini' ),
			array( 'match' => 'copilot.microsoft', 'label' => 'Microsoft Copilot' ),
			array( 'match' => 'claude.ai',         'label' => 'Claude' ),
			array( 'match' => 'you.com',           'label' => 'You.com' ),
			array( 'match' => 'felo.ai',           'label' => 'Felo' ),
			array( 'match' => 'genspark.ai',       'label' => 'Genspark' ),
			array( 'match' => 'phind.com',         'label' => 'Phind' ),
			array( 'match' => 'poe.com',           'label' => 'Poe' ),
			// --- 検索エンジン ---
			array( 'match' => 'google',            'label' => 'Google 検索' ),
			array( 'match' => 'yahoo',             'label' => 'Yahoo! 検索' ),
			array( 'match' => 'bing',              'label' => 'Bing 検索' ),
			array( 'match' => 'duckduckgo',        'label' => 'DuckDuckGo' ),
			array( 'match' => 'baidu',             'label' => 'Baidu' ),
			array( 'match' => 'ecosia',            'label' => 'Ecosia' ),
			// --- SNS(別表記を束ねる) ---
			array( 'match' => 't.co',              'label' => 'X (Twitter)' ),
			array( 'match' => 'twitter',           'label' => 'X (Twitter)' ),
			array( 'match' => 'x.com',             'label' => 'X (Twitter)' ),
			array( 'match' => 'instagram',         'label' => 'Instagram' ),
			array( 'match' => 'facebook',          'label' => 'Facebook' ),
			array( 'match' => 'fb.com',            'label' => 'Facebook' ),
			array( 'match' => 'l.facebook',        'label' => 'Facebook' ),
			array( 'match' => 'line.me',           'label' => 'LINE' ),
			array( 'match' => 'lin.ee',            'label' => 'LINE' ),
			array( 'match' => 'youtube',           'label' => 'YouTube' ),
			array( 'match' => 'youtu.be',          'label' => 'YouTube' ),
			array( 'match' => 'tiktok',            'label' => 'TikTok' ),
			array( 'match' => 'linkedin',          'label' => 'LinkedIn' ),
			array( 'match' => 'pinterest',         'label' => 'Pinterest' ),
			array( 'match' => 'reddit',            'label' => 'Reddit' ),
			array( 'match' => 'threads',           'label' => 'Threads' ),
			// --- 日本の主要参照元 ---
			array( 'match' => 'b.hatena.ne.jp',    'label' => 'はてなブックマーク' ),
			array( 'match' => 'hatena',            'label' => 'はてな' ),
			array( 'match' => 'smartnews',         'label' => 'SmartNews' ),
			array( 'match' => 'news.yahoo',        'label' => 'Yahoo!ニュース' ),
			array( 'match' => 'feedly',            'label' => 'Feedly' ),
		);
	}

	/**
	 * GA4 の流入元行(run_report_source_by_path の戻り)を、
	 * チャネル大分類 → 正規化済み参照元の 2 段構造へ畳む。
	 *
	 * @param array<int,array{source_medium:string,channel:string,sessions:int,views:int}> $rows
	 * @return array{
	 *   channels: array<int,array{channel:string,sessions:int,views:int,sources:array<int,array{label:string,sessions:int,views:int}>}>,
	 *   total_sessions: int,
	 *   total_views: int
	 * }
	 */
	public static function group( array $rows ) {
		$channels       = array(); // channel => ['sessions'=>,'views'=>,'sources'=>[label=>['sessions','views']]]
		$total_sessions = 0;
		$total_views    = 0;

		foreach ( $rows as $row ) {
			$sm      = isset( $row['source_medium'] ) ? (string) $row['source_medium'] : '';
			$label   = self::normalize_source( $sm );
			// AI サービス由来は GA4 上 Referral(参照サイト)に分類されるため、
			// 独自に「AI 流入」チャネルへ束ね直す(それ以外は GA4 のチャネル分類を使う)。
			$channel = self::is_ai_source( $sm )
				? 'AI 流入'
				: self::channel_label( isset( $row['channel'] ) ? (string) $row['channel'] : '' );
			$sess    = isset( $row['sessions'] ) ? (int) $row['sessions'] : 0;
			$vw      = isset( $row['views'] ) ? (int) $row['views'] : 0;

			$total_sessions += $sess;
			$total_views    += $vw;

			if ( ! isset( $channels[ $channel ] ) ) {
				$channels[ $channel ] = array( 'sessions' => 0, 'views' => 0, 'sources' => array() );
			}
			$channels[ $channel ]['sessions'] += $sess;
			$channels[ $channel ]['views']    += $vw;

			if ( ! isset( $channels[ $channel ]['sources'][ $label ] ) ) {
				$channels[ $channel ]['sources'][ $label ] = array( 'sessions' => 0, 'views' => 0 );
			}
			$channels[ $channel ]['sources'][ $label ]['sessions'] += $sess;
			$channels[ $channel ]['sources'][ $label ]['views']    += $vw;
		}

		// 配列へ整形(セッション降順)。
		$out_channels = array();
		foreach ( $channels as $cname => $c ) {
			$sources = array();
			foreach ( $c['sources'] as $label => $s ) {
				$sources[] = array( 'label' => $label, 'sessions' => $s['sessions'], 'views' => $s['views'] );
			}
			usort(
				$sources,
				static function ( $a, $b ) {
					return $b['sessions'] <=> $a['sessions'];
				}
			);
			$out_channels[] = array(
				'channel'  => $cname,
				'sessions' => $c['sessions'],
				'views'    => $c['views'],
				'sources'  => $sources,
			);
		}
		usort(
			$out_channels,
			static function ( $a, $b ) {
				return $b['sessions'] <=> $a['sessions'];
			}
		);

		return array(
			'channels'       => $out_channels,
			'total_sessions' => $total_sessions,
			'total_views'    => $total_views,
		);
	}

	/**
	 * sessionSourceMedium("source / medium")の source 部分を正規化名へ。
	 * (direct) は「直接/ブックマーク」。テーブルに無ければ source 部分を生で返す。
	 *
	 * @param string $source_medium 例 "google / organic"、"t.co / referral"、"(direct) / (none)"
	 * @return string
	 */
	public static function normalize_source( $source_medium ) {
		$sm     = trim( (string) $source_medium );
		$source = $sm;
		// "source / medium" の source 部分を取り出す。
		if ( false !== strpos( $sm, '/' ) ) {
			$parts  = explode( '/', $sm, 2 );
			$source = trim( $parts[0] );
		}
		$lc = strtolower( $source );

		if ( '' === $source || '(direct)' === $lc || '(none)' === $lc ) {
			return '直接/ブックマーク';
		}

		foreach ( self::rules() as $rule ) {
			if ( false !== strpos( $lc, $rule['match'] ) ) {
				return $rule['label'];
			}
		}
		// テーブル外は生ドメインのまま。
		return $source;
	}

	/**
	 * GA4 の sessionDefaultChannelGroup を日本語のチャネル名へ。
	 * 未知のチャネルは原文のまま返す。
	 *
	 * @param string $channel
	 * @return string
	 */
	public static function channel_label( $channel ) {
		$c = trim( (string) $channel );
		switch ( $c ) {
			case 'Organic Search': return '検索';
			case 'Paid Search':    return '検索(広告)';
			case 'Organic Social': return 'SNS';
			case 'Paid Social':    return 'SNS(広告)';
			case 'Direct':         return '直接';
			case 'Referral':       return '参照サイト';
			case 'Email':          return 'メール';
			case 'Organic Video':  return '動画';
			case 'Display':        return 'ディスプレイ広告';
			case 'Affiliates':     return 'アフィリエイト';
			case '':
			case '(not set)':      return 'その他';
			default:               return $c;
		}
	}

	/**
	 * AI サービス(回答リンク)を判定する match 文字列の一覧。
	 * rules() の AI 行と対応させる(こちらが「AI 流入」チャネル束ねの判定元)。
	 *
	 * @return string[]
	 */
	private static function ai_matches() {
		return array(
			'chatgpt.com',
			'chat.openai.com',
			'openai.com',
			'perplexity.ai',
			'gemini.google',
			'bard.google',
			'copilot.microsoft',
			'claude.ai',
			'you.com',
			'felo.ai',
			'genspark.ai',
			'phind.com',
			'poe.com',
		);
	}

	/**
	 * sessionSourceMedium の source 部分が AI サービスかどうか。
	 *
	 * @param string $source_medium 例 "chatgpt.com / referral"
	 * @return bool
	 */
	public static function is_ai_source( $source_medium ) {
		$sm     = trim( (string) $source_medium );
		$source = $sm;
		if ( false !== strpos( $sm, '/' ) ) {
			$parts  = explode( '/', $sm, 2 );
			$source = trim( $parts[0] );
		}
		$lc = strtolower( $source );
		if ( '' === $lc ) {
			return false;
		}
		foreach ( self::ai_matches() as $m ) {
			if ( false !== strpos( $lc, $m ) ) {
				return true;
			}
		}
		return false;
	}
}
