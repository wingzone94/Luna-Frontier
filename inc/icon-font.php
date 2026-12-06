<?php
/**
 * Material Symbols のサブセット読み込み。
 *
 * Google Fonts の Material Symbols は、アイコンを指定せずに要求すると
 * 全アイコン（約3,700種）を可変フォント1本で返す。本番（luminous-core.net）の
 * モバイル実測で **3,874KB** あり、ページ転送量 7.4MB の過半を占めていた。
 * `display=block` なのでこのフォントが届くまでアイコンは空白のままで、
 * 初期表示にも直撃する。
 *
 * 実際に使っているのは下の一覧だけなので `icon_names=` で絞る。
 * 実測 3,874KB → 83.9KB（-97.8%）。
 *
 * 可変軸（FILL / wght / GRAD / opsz）は落とせない。`_material-symbols.css` ほか
 * 多数の CSS が `font-variation-settings` を指定し、遷移まで掛けているため。
 * 軸を固定すれば 9.2KB まで下がるが、見た目が変わる。
 *
 * **一覧に無いアイコンはリガチャの文字がそのまま出る**（例: "settings" と表示される）。
 * アイコンを増やしたら必ずここへ追加すること。取りこぼしと前方一致化けは
 * `bun run verify:icon-subset -- --static-only`（静的抽出との突き合わせ）と
 * `bun run verify:icon-subset`（実ページの描画結果との突き合わせ）が検出する。
 *
 * @package Node
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'node_get_icon_font_names' ) ) {
	/**
	 * テーマと同梱プラグインが使う Material Symbols の一覧。
	 *
	 * @return string[] アイコン名（昇順）。
	 */
	function node_get_icon_font_names(): array {
		$names = array(
			'analytics',
			'apps',
			'arrow_back',
			'arrow_downward',
			'arrow_forward',
			'arrow_upward',
			'article',
			'auto_awesome',
			'auto_stories',
			'block',
			'bolt',
			'broken_image',
			'calendar_month',
			'calendar_today',
			'campaign',
			'category',
			'chat_bubble',
			'check',
			'check_circle',
			'chevron_left',
			'chevron_right',
			'clear_all',
			'close',
			'compress',
			'computer',
			'content_copy',
			'dark_mode',
			'delete_forever',
			'desktop_windows',
			'devices',
			'do_not_disturb_on',
			'download',
			'edit',
			'edit_note',
			'error',
			'expand_less',
			'expand_more',
			'favorite',
			'filter_alt',
			'first_page',
			'folder',
			'format_quote',
			'format_size',
			'grid_view',
			'health_and_safety',
			'home',
			'image',
			'inbox',
			'info',
			'inventory_2',
			'label',
			'laptop_mac',
			'last_page',
			'light_mode',
			'link',
			'list',
			'local_fire_department',
			'media_output',
			'menu_book',
			'more_horiz',
			'movie',
			'music_note',
			'newspaper',
			'open_in_new',
			'pause_circle',
			'pending',
			'perm_media',
			'person',
			'photo_library',
			'print',
			'priority_high',
			'psychology',
			'qr_code_2',
			'reorder',
			'report_problem',
			'restart_alt',
			'restaurant',
			'rss_feed',
			'save',
			'schedule',
			'search',
			'search_off',
			'sell',
			'send',
			'sentiment_dissatisfied',
			'share',
			'shelves',
			'shopping_bag',
			'shopping_cart',
			'smartphone',
			'sort',
			'sort_by_alpha',
			'sports_esports',
			'stop_circle',
			'straighten',
			'sync',
			'tablet',
			'tablet_mac',
			'thumb_down',
			'thumb_up',
			'timer',
			'toc',
			'travel_explore',
			'tune',
			'undo',
			'unfold_less',
			'unfold_more',
			'update',
			'verified',
			'videogame_asset',
			'view_list',
			'visibility',
			'visibility_off',
			'warning',
			'web_asset',
			'whatshot',
		);

		/**
		 * プラグインや追加コードが独自のアイコンを足すためのフック。
		 *
		 * 足し忘れるとリガチャの文字が出るので、追加する側で必ず通すこと。
		 *
		 * @param string[] $names アイコン名の一覧。
		 */
		$names = (array) apply_filters( 'node_icon_font_names', $names );

		$names = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $names ),
					static function ( string $name ): bool {
						// Google Fonts の icon_names はスネークケースの英数字のみ。
						return 1 === preg_match( '/\A[a-z0-9_]{2,40}\z/', $name );
					}
				)
			)
		);

		sort( $names );

		return $names;
	}
}

if ( ! function_exists( 'node_get_icon_font_css' ) ) {
	/**
	 * 登録済みの Material Symbols 名から `[data-icon]::before` 用 CSS を自動生成する。
	 *
	 * Safari のリーダー表示は Web フォントを読まず `aria-hidden` も無視するため、
	 * リガチャ用テキストノードではなく `data-icon` 属性と `::before` で描画する。
	 *
	 * @return string 生成した CSS ルール文字列（未登録時は空文字）。
	 */
	function node_get_icon_font_css(): string {
		$names = node_get_icon_font_names();
		if ( array() === $names ) {
			return '';
		}

		$rules = array(
			'.material-symbols-outlined[data-icon]::before{font-family:inherit;font-feature-settings:inherit;-webkit-font-feature-settings:inherit;font-variation-settings:inherit;line-height:inherit}',
		);

		foreach ( $names as $name ) {
			$rules[] = '.material-symbols-outlined[data-icon="' . $name . '"]::before{content:"' . $name . '";content:"' . $name . '" / ""}';
		}

		return implode( "\n", $rules );
	}
}

if ( ! function_exists( 'node_enqueue_icon_font_content_css' ) ) {
	/**
	 * 自動生成した `[data-icon]::before` CSS をフロントおよびブロックエディタへ登録・出力する。
	 */
	function node_enqueue_icon_font_content_css(): void {
		if ( ! function_exists( 'wp_register_style' ) || ! function_exists( 'wp_enqueue_style' ) || ! function_exists( 'wp_add_inline_style' ) ) {
			return;
		}

		$css = node_get_icon_font_css();
		if ( '' === $css ) {
			return;
		}

		if ( function_exists( 'wp_style_is' ) && wp_style_is( 'node-icon-font-content', 'enqueued' ) ) {
			return;
		}

		wp_register_style( 'node-icon-font-content', false, array(), null );
		wp_enqueue_style( 'node-icon-font-content' );
		wp_add_inline_style( 'node-icon-font-content', $css );
	}
}

if ( ! function_exists( 'node_get_icon_font_url' ) ) {
	/**
	 * Material Symbols の CSS URL を組み立てる。
	 *
	 * 一覧が空になった場合は絞り込みを諦めて全アイコンを返す。
	 * 巨大にはなるがアイコンが文字化けするよりはましなため。
	 *
	 * @return string
	 */
	function node_get_icon_font_url(): string {
		/*
		 * クエリは手で組み立てる。
		 *
		 * add_query_arg() や rawurlencode() を通すと `:` `,` `@` まで
		 * パーセントエンコードされ、Google Fonts が family / icon_names を
		 * 解釈できずに「全アイコンのフォールバック」を返す（実測 3,874KB のまま）。
		 * 空白だけ `+` にして、他はそのまま渡すのが正しい形。
		 */
		$parts = array(
			// 可変軸は CSS 側が使っているので維持する。
			'family=' . str_replace( ' ', '+', 'Material Symbols Outlined' )
				. ':opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200',
		);

		$names = node_get_icon_font_names();
		if ( array() !== $names ) {
			$parts[] = 'icon_names=' . implode( ',', $names );
		}

		// グリフ到着前にリガチャ文字を出さない。
		$parts[] = 'display=block';

		return 'https://fonts.googleapis.com/css2?' . implode( '&', $parts );
	}
}

if ( ! function_exists( 'node_get_text_font_stylesheet_url' ) ) {
	/**
	 * 本文・見出し用 Google Fonts CSS の URL。
	 *
	 * Manrope / Inter / Noto Sans JP は、静的ウェイトを並べても実体は
	 * 同じ可変フォント（wght）だった。`wght@400;500;700` だと @font-face が
	 * ウェイト数だけ重複し、CSS の転送量だけが増える。範囲指定にすると
	 * フォントファイルの URL は変わらず、CSS の重複列挙だけが落ちる。
	 *
	 * 日本語の unicode-range 分割は残す。本文フォントの置き換えもしない。
	 * `display=swap` は、文字の表示待ちを優先して維持する。
	 *
	 * @return string
	 */
	function node_get_text_font_stylesheet_url(): string {
		return 'https://fonts.googleapis.com/css2?family=Manrope:wght@400..800&family=Inter:wght@400..700&family=Noto+Sans+JP:wght@400..700&display=swap';
	}
}

if ( ! function_exists( 'node_code_font_is_enabled' ) ) {
    /** 既存記事に影響しないよう、コード専用フォントは初期値オン。 */
    function node_code_font_is_enabled(): bool {
        return '0' !== (string) get_option( 'node_code_font_enabled', '1' );
    }
}

if ( ! function_exists( 'node_should_load_code_font' ) ) {
	/**
	 * コード専用フォント（JetBrains Mono + M PLUS 1 Code 224KB）を現ページで読み込むべきか判定する（H-9）。
	 * 単一投稿・固定ページかつ本文にコード要素がある場合のみ true。
	 */
	function node_should_load_code_font(): bool {
		if ( ! node_code_font_is_enabled() || ! is_singular() ) {
			return false;
		}
		$post = get_post();
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}
		return 1 === preg_match( '/(?:<code\b|<pre\b|<kbd\b|<samp\b|wp-block-code)/i', (string) $post->post_content );
	}
}

if ( ! function_exists( 'node_get_code_font_stylesheet_url' ) ) {
	/**
	 * コード／コマンド用の英数字フォント（JetBrains Mono）だけ。
	 *
	 * 本文フォントの URL には足さない。ウェイトは 400 と 700 のみ。
	 * `display=swap` で、フォント待ちでコマンドが空白にならないようにする。
	 * 日本語は別ファイル（M PLUS 1 Code。字幅を JetBrains Mono に合わせてある）。
	 *
	 * @return string
	 */
	function node_get_code_font_stylesheet_url(): string {
		return 'https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;700&display=swap';
	}
}

if ( ! function_exists( 'node_get_mplus_code_font_stylesheet_url' ) ) {
	/**
	 * コード内の日本語（M PLUS 1 Code）のスタイルシート。
	 *
	 * Google Fonts の 400 / 700・display=swap を、半角が JetBrains Mono と
	 * 同じ 600 単位になるよう size-adjust したもの。ファイルは assets/css。
	 *
	 * @return string
	 */
	function node_get_mplus_code_font_stylesheet_url(): string {
		$relative = '/assets/css/mplus-1-code.css';
		$url      = get_template_directory_uri() . $relative;
		$path     = get_template_directory() . $relative;

		if ( is_readable( $path ) ) {
			$url .= '?ver=' . (string) filemtime( $path );
		}

		return $url;
	}
}

if ( ! function_exists( 'node_enqueue_code_font_stylesheet' ) ) {
	/**
	 * code / pre / kbd / samp へフォント指定だけを載せる。
	 * テーマ本体の CSS より後。色や余白は触らない。
	 */
	function node_enqueue_code_font_stylesheet(): void {
		if ( is_admin() || ! node_should_load_code_font() ) {
			return;
		}

		$relative = 'assets/css/code-font.css';
		$path     = get_template_directory() . '/' . $relative;

		wp_enqueue_style(
			'node-code-font',
			get_template_directory_uri() . '/' . $relative,
			array(),
			is_readable( $path ) ? (string) filemtime( $path ) : null
		);
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'wp_enqueue_scripts', 'node_enqueue_code_font_stylesheet', 30 );
	add_action( 'wp_enqueue_scripts', 'node_enqueue_icon_font_content_css', 30 );
	add_action( 'enqueue_block_assets', 'node_enqueue_icon_font_content_css', 30 );
}

