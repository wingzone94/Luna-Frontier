<?php

declare(strict_types=1);
/**
 * 検索インデックス制御（title / canonical / robots / sitemap）。
 *
 * Google Search Console の「ページがインデックスに登録されなかった理由」で
 * 実測した3系統の問題に対応する（2026-08-08 本番スキャン）。
 *
 *   1. 検出/クロール済み - インデックス未登録（155件）
 *      タクソノミーアーカイブ157件のうち91件が収録記事1件。とくにタグは
 *      101件中79件が1記事で、実質その記事の複製でしかない。クロール予算を
 *      薄いアーカイブが食い潰していた。→ 閾値未満は noindex + サイトマップ除外。
 *
 *   2. ページにリダイレクトがあります（11件）
 *      `/category/spotlight/` は wp-sitemap に載るが `/spotlight/` へ301する
 *      （functions.php の node_redirect_spotlight_category_archive）。
 *      サイトマップが転送元を案内していた。→ サイトマップから除外。
 *
 *   3. 重複しています。ユーザーにより、正規ページとして選択されていません（3件）
 *      `/spotlight/` と `/all-articles/` は独自リライト（node_spotlight /
 *      node_all_articles）で is_archive / is_home / is_singular が全て false に
 *      なるため、`<title>` がサイト名のみ・canonical 無しになっていた。
 *      NODE-1.3.md §16.1 で `/headlines/` について実測したのと同じ症状。
 *      HEADLINE は単一カテゴリの別名なので廃止したが、この2つは標準アーカイブに
 *      代替物が無いため、廃止ではなく title / canonical を与えて正規化する。
 *
 * @package Node
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * タグアーカイブを索引対象にする最小記事数。
 *
 * 既定の 2 は「収録1件のタグは、その記事そのものの複製」という判断。
 * 3 以上に上げるとより攻めた間引きになる（本番実測では 2 で79件、3 で89件が対象）。
 * `node_thin_archive_threshold` フィルタで変更できる。
 */
const NODE_THIN_ARCHIVE_THRESHOLD = 2;

/**
 * 薄いアーカイブと見なす下限記事数を返す。
 */
function node_thin_archive_threshold(): int {
	$threshold = (int) apply_filters( 'node_thin_archive_threshold', NODE_THIN_ARCHIVE_THRESHOLD );

	return max( 1, $threshold );
}

/**
 * 指定タームが「薄い」（収録記事が閾値未満）か。
 *
 * @param WP_Term|null $term 判定するターム。
 */
function node_is_thin_term( $term ): bool {
	if ( ! $term instanceof WP_Term ) {
		return false;
	}

	// 間引くのはタグのみ。カテゴリはサイトの構造を表すので件数が少なくても残す。
	if ( 'post_tag' !== $term->taxonomy ) {
		return false;
	}

	return $term->count < node_thin_archive_threshold();
}

/**
 * 独自リライトの一覧ページか判定する。
 *
 * @return string '' / 'spotlight' / 'all_articles'
 */
function node_current_custom_archive(): string {
	if ( get_query_var( 'node_spotlight' ) ) {
		return 'spotlight';
	}

	if ( get_query_var( 'node_all_articles' ) ) {
		return 'all_articles';
	}

	return '';
}

/**
 * 独自リライト一覧ページに `<title>` を与える。
 *
 * これらは is_archive / is_home / is_singular が全て false のため、
 * WordPress 標準のタイトル生成がサイト名だけを返してしまう。
 *
 * @param array<string, string> $parts タイトル要素。
 * @return array<string, string>
 */
function node_indexing_document_title_parts( array $parts ): array {
	$archive = node_current_custom_archive();

	if ( '' === $archive ) {
		return $parts;
	}

	$parts['title'] = 'spotlight' === $archive
		? __( 'SPOTLIGHT 特集一覧', 'node' )
		: __( '記事一覧', 'node' );

	$paged = (int) get_query_var( 'paged' );
	if ( $paged > 1 ) {
		/* translators: %s: ページ番号 */
		$parts['page'] = sprintf( __( '%s ページ目', 'node' ), number_format_i18n( $paged ) );
	}

	return $parts;
}
add_filter( 'document_title_parts', 'node_indexing_document_title_parts' );

/** Archive routes have query forms on installations without pretty permalinks. */
function node_custom_archive_base_url( string $archive ): string {
	global $wp_rewrite;
	if ( ! $wp_rewrite->using_permalinks() ) {
		return add_query_arg( 'node_' . $archive, '1', home_url( '/' ) );
	}
	return 'spotlight' === $archive ? node_get_spotlight_url() : home_url( '/' . NODE_ALL_ARTICLES_SLUG . '/' );
}

/** Canonical listing URL built from the configured route, independent of the request query. */
function node_indexing_listing_url(): string {
	$archive = node_current_custom_archive();
	if ( $archive ) {
		$base = node_custom_archive_base_url( $archive );
	} elseif ( is_tax( 'luna_spotlight' ) ) {
		$base = get_term_link( get_queried_object() );
		if ( is_wp_error( $base ) ) {
			return '';
		}
	} elseif ( is_home() ) {
		$posts_page = (int) get_option( 'page_for_posts' );
		$base = $posts_page > 0 && get_queried_object_id() === $posts_page && 'page' === get_option( 'show_on_front' ) ? get_permalink( $posts_page ) : home_url( '/' );
	} else {
		return '';
	}
	if ( ! $base ) {
		return '';
	}
	$paged = (int) get_query_var( 'paged' );
	if ( 'spotlight' === $archive && $paged > 1 ) {
		// The spotlight catalog has no numbered rewrite rule.
		return add_query_arg( 'paged', $paged, $base );
	}
	return node_listing_page_url( $base, $paged, $archive ? 'page' : '' );
}

/** Number a known listing URL without inheriting query arguments from the current request. */
function node_listing_page_url( string $base, int $paged, string $segment = '' ): string {
	global $wp_rewrite;
	if ( $paged < 2 ) {
		return $base;
	}
	// Custom rewrite routes have their own registered "page" segment.
	if ( ! $wp_rewrite->using_permalinks() || wp_parse_url( $base, PHP_URL_QUERY ) ) {
		return add_query_arg( 'paged', $paged, $base );
	}
	$segment = '' !== $segment ? $segment : $wp_rewrite->pagination_base;
	if ( $wp_rewrite->using_index_permalinks() && $base === home_url( '/' ) ) {
		$base = home_url( '/' . $wp_rewrite->index );
	}
	return user_trailingslashit( trailingslashit( $base ) . $segment . '/' . $paged, 'paged' );
}

function node_indexing_render_canonical(): void {
	if ( is_404() || is_search() || is_preview() || is_feed() || apply_filters( 'node_seo_external_owns', false, 'canonical' ) ) {
		return;
	}
	if ( is_singular() ) {
		// A provider may remove core's callback while disabling its own canonical module.
		$url = doing_action( 'node_seo_fallback_head' ) ? wp_get_canonical_url( get_queried_object_id() ) : '';
	} else {
		$url = node_indexing_listing_url();
	}
	if ( $url ) {
		printf( '<link rel="canonical" href="%s" />' . "\n", esc_url( $url ) );
	}
}
add_action( 'wp_head', 'node_indexing_render_canonical', 10 );
add_action( 'node_seo_fallback_head', 'node_indexing_render_canonical' );

// This module also ships with the standalone OGP plugin. Resolve it after plugins have loaded.
add_action( 'after_setup_theme', static function () {
	$class = \Node\SEO\Tools\Share\External_Head::class;
	if ( ! class_exists( $class ) ) {
		$file = __DIR__ . '/../plugins-embedded/node-seo-tools/includes/Share/External_Head.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
	if ( class_exists( $class ) ) {
		$class::register();
	}
} );

/**
 * 索引に載せる価値の無いアーカイブを noindex にする。
 *
 * いずれも `follow` は残す（リンク先の記事は辿ってほしいため）。
 *
 * @param array<string, bool|string> $robots robotsディレクティブ。
 * @return array<string, bool|string>
 */
function node_indexing_robots( array $robots ): array {
	$should_noindex = false;

	// 日付アーカイブ（/2026/ /2026/08/ /2026/08/07/）。
	// 記事一覧の切り口違いでしかなく、サイトマップにも載っていない。
	if ( is_date() ) {
		$should_noindex = true;
	}

	// 収録記事が閾値未満のタグアーカイブ。
	if ( is_tag() && node_is_thin_term( get_queried_object() ) ) {
		$should_noindex = true;
	}

	if ( $should_noindex ) {
		$robots['noindex'] = true;
		$robots['follow']  = true;
		unset( $robots['nofollow'] );
	}

	return $robots;
}
add_filter( 'wp_robots', 'node_indexing_robots' );

/**
 * サイトマップから除外するタームIDを集める。
 *
 * noindex とサイトマップ除外は対で行う。noindex だけ付けてサイトマップに残すと
 * 「送信された URL に noindex タグが追加されています」というエラーに変わるだけで、
 * 問題が別の欄へ移動する。
 *
 * 除外は `wp_sitemaps_taxonomies_entry` ではなくクエリ引数側で行う。
 * 前者は WP_Sitemaps_Taxonomies::get_url_list() が戻り値を無条件に
 * `$url_list[]` へ push するため、空配列を返すと「除外」ではなく
 * 「空の項目が1件入る」ことになる（wp-includes/sitemaps/providers/
 * class-wp-sitemaps-taxonomies.php）。`exclude` で引く方がページ番号の
 * 計算（get_max_num_pages）とも整合する。
 *
 * @param string $taxonomy タクソノミー名。
 * @return array<int, int> 除外するタームID。
 */
function node_indexing_sitemap_excluded_term_ids( string $taxonomy ): array {
	$excluded = array();

	if ( 'post_tag' === $taxonomy ) {
		$cache_key = 'node_sitemap_excl_tags_' . md5( (string) wp_cache_get_last_changed( 'terms' ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// WP_Term_Query に count の範囲指定が無いため全件取って絞り込む。
		// `fields => 'all'` で ID ではなくターム本体を取り、件数判定のために
		// 1件ずつ get_term() を呼ぶ（＝タグ数ぶんのクエリ）ことを避ける。
		$tags = get_terms(
			array(
				'taxonomy'   => 'post_tag',
				'hide_empty' => false,
				'fields'     => 'all',
				'number'     => 0,
			)
		);

		if ( ! is_wp_error( $tags ) ) {
			foreach ( $tags as $tag ) {
				if ( node_is_thin_term( $tag ) ) {
					$excluded[] = (int) $tag->term_id;
				}
			}
			set_transient( $cache_key, $excluded, 15 * MINUTE_IN_SECONDS );
		}
	}

	// `/category/spotlight/` は node_redirect_spotlight_category_archive() が
	// `/spotlight/` へ301するため、サイトマップに載せると転送元を案内してしまう。
	// 子カテゴリ（/category/spotlight/wwdc26/ 等）は転送されないので残す。
	if ( 'category' === $taxonomy ) {
		$spotlight = get_term_by( 'slug', 'spotlight', 'category' );
		if ( $spotlight instanceof WP_Term ) {
			$excluded[] = (int) $spotlight->term_id;
		}
	}

	return $excluded;
}

/**
 * サイトマップのタームクエリから除外対象を引く。
 *
 * @param array<string, mixed> $args     WP_Term_Query 引数。
 * @param string               $taxonomy タクソノミー名。
 * @return array<string, mixed>
 */
function node_indexing_sitemap_taxonomies_query_args( array $args, string $taxonomy ): array {
	$excluded = node_indexing_sitemap_excluded_term_ids( $taxonomy );

	if ( empty( $excluded ) ) {
		return $args;
	}

	$current = isset( $args['exclude'] ) ? (array) $args['exclude'] : array();

	$args['exclude'] = array_values( array_unique( array_merge( $current, $excluded ) ) );

	return $args;
}
add_filter( 'wp_sitemaps_taxonomies_query_args', 'node_indexing_sitemap_taxonomies_query_args', 10, 2 );

/*
 * `/spotlight/` と `/all-articles/` はサイトマップに追加していない。
 * 独自プロバイダ（WP_Sitemaps_Provider の実装）が必要になる一方、どちらも
 * トップページから常時リンクされており、`/spotlight/` は
 * `/category/spotlight/` からの301の転送先でもあるため発見性は足りている。
 * canonical と title を与えたことで重複判定の材料は解消済み。
 */

/** Share metadata for editorial collections and /spotlight/ catalog uses public term/archive content only. */
function luna_frontier_spotlight_share_tags(): void {
	if ( is_feed() || is_404() || is_preview() ) {
		return;
	}
	$is_catalog = ( 'spotlight' === node_current_custom_archive() );
	$is_feature = is_tax( 'luna_spotlight' );
	if ( ! $is_catalog && ! $is_feature ) {
		return;
	}

	$url = node_indexing_listing_url();
	if ( '' === $url ) {
		return;
	}

	$site_name = (string) get_bloginfo( 'name' );
	if ( $is_feature ) {
		$term = get_queried_object();
		if ( ! $term instanceof WP_Term ) {
			return;
		}
		if ( is_callable( array( \LuminousCore\Engine\Spotlight::class, 'public_term' ) )
			&& ! \LuminousCore\Engine\Spotlight::public_term( $term ) ) {
			return;
		}
		$title = (string) $term->name;
		$desc  = trim( wp_strip_all_tags( (string) $term->description ) );
		if ( '' === $desc ) {
			$desc = sprintf( '%sの特集記事一覧（%s）', $title, $site_name );
		}
	} else {
		$title = __( 'SPOTLIGHT 特集一覧', 'node' );
		$desc  = __( '気になるテーマを、もっと深く。Luminous Core の特集アーカイブ。', 'node' );
	}

	$og = array(
		'og:url'         => $url,
		'og:type'        => 'website',
		'og:title'       => $title,
		'og:description' => $desc,
		'og:site_name'   => $site_name,
		'og:locale'      => 'ja_JP',
	);
	foreach ( $og as $property => $value ) {
		if ( '' !== $value && ! apply_filters( 'node_seo_external_owns', false, $property ) ) {
			printf( '<meta property="%s" content="%s">' . "\n", esc_attr( $property ), esc_attr( $value ) );
		}
	}

	$twitter = array(
		'twitter:card'        => 'summary',
		'twitter:title'       => $title,
		'twitter:description' => $desc,
	);
	foreach ( $twitter as $name => $value ) {
		if ( '' !== $value && ! apply_filters( 'node_seo_external_owns', false, $name ) ) {
			printf( '<meta name="%s" content="%s">' . "\n", esc_attr( $name ), esc_attr( $value ) );
		}
	}
}
add_action( 'wp_head', 'luna_frontier_spotlight_share_tags' );
add_action( 'node_seo_fallback_head', 'luna_frontier_spotlight_share_tags' );
