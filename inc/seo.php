<?php

declare(strict_types=1);
/**
 * SEO & Semantic HTML Functions
 *
 * 構造化データ (JSON-LD)、パンくずリスト、動的タイトル管理など
 * SEO対策の中核を担うロジック。
 *
 * @package Node
 */

/** Metadata from restricted content must not enter the public head, including with a password cookie. */
function node_seo_is_private_view(): bool {
    if ( is_preview() ) {
        return true;
    }
    $post = get_queried_object();
    return is_singular() && ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password );
}

/** Article and WebSite structured data for eligible public views. */
function node_seo_json_ld() {
    if ( node_seo_is_private_view() || is_feed() || is_404() ) {
        return;
    }
    $payloads = [];

    // Article applies to editorial posts. Pages and Library items have different semantics.
    if ( is_singular() && ! is_singular( array( 'page', 'attachment', 'node_library' ) )
        && is_post_type_viewable( get_post_type( get_queried_object_id() ) ) && ! apply_filters( 'node_seo_external_owns', false, 'Article' ) ) {
        $post_id   = get_queried_object_id();
        $canonical = wp_get_canonical_url( $post_id );
        if ( ! $canonical ) {
            return;
        }
        $author_id = get_post_field( 'post_author', $post_id );
        $site_icon = get_site_icon_url();
        $image_url = get_the_post_thumbnail_url( $post_id, 'large' ) ?: $site_icon;
        $headline  = html_entity_decode( (string) get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $excerpt   = trim( html_entity_decode( wp_strip_all_tags( (string) wp_trim_words( get_the_excerpt( $post_id ), 160 ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

        $publisher = [
            '@type' => 'Organization',
            'name'  => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
        ];
        if ( is_string( $site_icon ) && '' !== $site_icon ) {
            $publisher['logo'] = [
                '@type' => 'ImageObject',
                'url'   => $site_icon,
            ];
        }

        $article = [
            '@context'         => 'https://schema.org',
            '@type'            => 'Article',
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id'   => apply_filters( 'node_seo_fallback_canonical_url', $canonical ),
            ],
            'headline'      => $headline,
            'datePublished' => get_the_date( 'c', $post_id ),
            'dateModified'  => get_the_modified_date( 'c', $post_id ),
            'author'        => [
                '@type' => 'Person',
                'name'  => get_the_author_meta( 'display_name', $author_id ),
                'url'   => get_author_posts_url( $author_id ),
            ],
            'publisher'     => $publisher,
        ];

        if ( is_string( $image_url ) && '' !== $image_url ) {
            $article['image'] = [ $image_url ];
        }
        if ( '' !== $excerpt ) {
            $article['description'] = $excerpt;
        }

        $payloads[] = $article;
    }

    // 2. WebSite Schema (Home page only)
    if ( is_front_page() && ! is_paged() && (int) get_query_var( 'page' ) <= 1 && '' === node_current_custom_archive() && ! apply_filters( 'node_seo_external_owns', false, 'WebSite' ) ) {
        $payloads[] = [
            '@context' => 'https://schema.org',
            '@type'    => 'WebSite',
            'name'     => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
            'url'      => home_url( '/' ),
            // target は文字列ではなく EntryPoint で包む。
            // 素の文字列で書くと Google がテンプレートを普通のURLとみなして
            // `/?s={search_term_string}` を**そのままクロール**し、GSC の
            // 「noindex タグによって除外されました」に積み上がる（2026-08-08 実測、
            // NODE-1.3.md §23）。urlTemplate はプレースホルダを含むため
            // esc_url を通さない（`{` `}` が壊れる）。
            'potentialAction' => [
                '@type' => 'SearchAction',
                'target' => [
                    '@type'       => 'EntryPoint',
                    'urlTemplate' => home_url( '/?s={search_term_string}' ),
                ],
                'query-input' => 'required name=search_term_string',
            ],
        ];
    }

    // 3. CollectionPage Schema (SPOTLIGHT catalog & public feature archives)
    $is_spotlight_catalog = function_exists( 'node_current_custom_archive' ) && 'spotlight' === node_current_custom_archive();
    $is_spotlight_tax     = is_tax( 'luna_spotlight' );
    if ( ( $is_spotlight_catalog || $is_spotlight_tax ) && ! apply_filters( 'node_seo_external_owns', false, 'CollectionPage' ) ) {
        $collection_url = function_exists( 'node_indexing_listing_url' ) ? node_indexing_listing_url() : '';
        if ( '' !== $collection_url ) {
            $collection_valid = true;
            if ( $is_spotlight_tax ) {
                $term = get_queried_object();
                if ( ! $term instanceof WP_Term
                    || ( is_callable( array( \LuminousCore\Engine\Spotlight::class, 'public_term' ) )
                        && ! \LuminousCore\Engine\Spotlight::public_term( $term ) ) ) {
                    $collection_valid = false;
                } else {
                    $collection_name = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                    $collection_desc = trim( html_entity_decode( wp_strip_all_tags( (string) $term->description ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
                }
            } else {
                $collection_name = 'SPOTLIGHT 特集一覧';
                $collection_desc = '気になるテーマを、もっと深く。Luminous Core の特集アーカイブ。';
            }

            if ( $collection_valid ) {
                $collection = [
                    '@context' => 'https://schema.org',
                    '@type'    => 'CollectionPage',
                    '@id'      => $collection_url,
                    'url'      => $collection_url,
                    'name'     => $collection_name,
                    'isPartOf' => [
                        '@type' => 'WebSite',
                        'name'  => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
                        'url'   => home_url( '/' ),
                    ],
                ];
                if ( '' !== $collection_desc ) {
                    $collection['description'] = $collection_desc;
                }
                $payloads[] = $collection;
            }
        }
    }

    foreach ( $payloads as $payload ) {
        $json = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
        if ( is_string( $json ) && '' !== $json ) {
            echo "\n" . '<script type="application/ld+json">' . $json . '</script>' . "\n";
        }
    }
}
add_action( 'wp_head', 'node_seo_json_ld' );
add_action( 'node_seo_fallback_head', 'node_seo_json_ld' );

/**
 * OpenSearch description document support.
 */
function node_opensearch_xml_escape( $value ) {
    return function_exists( 'esc_xml' ) ? esc_xml( $value ) : esc_html( $value );
}

function node_opensearch_description_url(): string {
    return home_url( '/opensearch.xml' );
}

function node_opensearch_search_template(): string {
    return home_url( '/?s={searchTerms}' );
}

function node_output_opensearch_link() {
    echo '<link rel="search" type="application/opensearchdescription+xml" title="' . esc_attr( get_bloginfo( 'name' ) . ' Search' ) . '" href="' . esc_url( node_opensearch_description_url() ) . '">' . "\n";
}
add_action( 'wp_head', 'node_output_opensearch_link', 2 );

function node_maybe_render_opensearch_description() {
    $request_path   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : '';
    $opensearch_url = (string) wp_parse_url( node_opensearch_description_url(), PHP_URL_PATH );

    if ( untrailingslashit( $request_path ) !== untrailingslashit( $opensearch_url ) ) {
        return;
    }

    $site_name   = get_bloginfo( 'name' );
    $description = sprintf( '%s のサイト内検索', $site_name );

    status_header( 200 );
    nocache_headers();
    header( 'Content-Type: application/opensearchdescription+xml; charset=' . get_bloginfo( 'charset' ) );

    echo '<?xml version="1.0" encoding="' . esc_attr( get_bloginfo( 'charset' ) ) . '"?>' . "\n";
    echo '<OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/">' . "\n";
    echo "\t" . '<ShortName>' . node_opensearch_xml_escape( $site_name ) . '</ShortName>' . "\n";
    echo "\t" . '<Description>' . node_opensearch_xml_escape( $description ) . '</Description>' . "\n";
    echo "\t" . '<InputEncoding>UTF-8</InputEncoding>' . "\n";
    echo "\t" . '<Image height="16" width="16" type="image/x-icon">' . esc_url( get_site_icon_url( 16 ) ?: home_url( '/favicon.ico' ) ) . '</Image>' . "\n";
    echo "\t" . '<Url type="text/html" method="get" template="' . esc_attr( node_opensearch_search_template() ) . '" />' . "\n";
    echo '</OpenSearchDescription>' . "\n";
    exit;
}
add_action( 'template_redirect', 'node_maybe_render_opensearch_description', 0 );

/**
 * サイトのキャッチフレーズが空のとき、トップページ用の説明文を既存ページから補う。
 *
 * 固定ページ「about」（このブログについて）が公開されていれば、その本文の
 * 最初の一文を使う。新しい宣伝文は作らない。自動生成の抜粋は末尾に […] が
 * 付くため使わない。
 * 該当ページが無い、または本文が空なら空文字を返し、従来どおり出力しない。
 */
function node_seo_home_fallback_description(): string {
    $page = get_page_by_path( 'about', OBJECT, 'page' );

    if ( ! $page instanceof WP_Post || 'publish' !== $page->post_status || '' !== (string) $page->post_password ) {
        return '';
    }

    $text = strip_shortcodes( excerpt_remove_blocks( (string) $page->post_content ) );
    $text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );

    if ( '' === $text ) {
        return '';
    }

    if ( preg_match( '/^(.+?[。！？])/u', $text, $matches ) ) {
        $text = trim( $matches[1] );
    }

    /**
     * Filters the front page description used when the site tagline is empty.
     *
     * @param string $text Description derived from the "about" page.
     */
    return (string) apply_filters( 'node_seo_home_fallback_description', $text );
}

/**
 * 2. 標準メタディスクリプションの出力
 */
function node_seo_meta_description() {
    if ( apply_filters( 'node_seo_external_owns', false, 'description' ) || node_seo_is_private_view() || is_404() ) {
        return;
    }
    if ( is_singular() ) {
        $desc = get_the_excerpt( get_queried_object_id() );

        if ( is_singular( 'post' ) ) {
            $current_page = max( 1, (int) get_query_var( 'page' ) );

            if ( $current_page > 1 && ! ( function_exists( 'luminous_article_has_spoiler' ) && luminous_article_has_spoiler( get_queried_object_id() ) ) ) {
                $content = get_post_field( 'post_content', get_queried_object_id() );
                $pages   = is_string( $content ) ? preg_split( '/<!--\s*nextpage\s*-->/i', $content ) : array();

                if ( isset( $pages[ $current_page - 1 ] ) ) {
                    $raw_page = $pages[ $current_page - 1 ];
                    if ( function_exists( 'luna_frontier_strip_spoiler_blocks_from_raw' ) ) {
                        $raw_page = luna_frontier_strip_spoiler_blocks_from_raw( $raw_page );
                    }
                    if ( function_exists( 'luminous_strip_spoiler_disclosure' ) ) {
                        $raw_page = luminous_strip_spoiler_disclosure( $raw_page );
                    }
                    $page_desc = strip_shortcodes( $raw_page );
                    $page_desc = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $page_desc ) ) );

                    if ( '' !== $page_desc ) {
                        $desc = wp_html_excerpt( $page_desc, 140, '…' );
                    }

                    $desc .= sprintf(
                        '（全%1$dページ中%2$dページ目）',
                        count( $pages ),
                        $current_page
                    );
                }
            }
        }
    } elseif ( function_exists( 'node_current_custom_archive' ) && 'spotlight' === node_current_custom_archive() ) {
        $desc = '気になるテーマを、もっと深く。Luminous Core の特集アーカイブ。';
    } elseif ( is_category() || is_tag() || is_tax() ) {
        $desc = term_description();
    } else {
        $desc = get_bloginfo( 'description' );

        if ( '' === trim( (string) $desc ) && ( is_front_page() || is_home() ) && ! is_paged() ) {
            $desc = node_seo_home_fallback_description();
        }
    }

    $desc = wp_strip_all_tags( $desc );
    $desc = wp_trim_words( $desc, 160 );

    if ( $desc ) {
        echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
    }
}
add_action( 'wp_head', 'node_seo_meta_description', 1 );
add_action( 'node_seo_fallback_head', 'node_seo_meta_description' );

/**
 * 3. パンくずリスト生成関数
 */
function node_the_breadcrumbs() {
    if ( function_exists( 'node_is_native_app' ) && node_is_native_app() ) {
        return;
    }

    if ( is_front_page() || is_home() ) {
        return;
    }

    echo '<nav class="m3-breadcrumbs" aria-label="Breadcrumb">';
    echo '<ol class="m3-breadcrumbs__list" itemscope itemtype="https://schema.org/BreadcrumbList">';
    
    // Home
    echo '<li class="m3-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
    echo '<a itemprop="item" href="' . esc_url( home_url( '/' ) ) . '"><span itemprop="name">ホーム</span></a>';
    echo '<meta itemprop="position" content="1" /></li>';

    if ( is_singular( 'node_library' ) ) {
        $library_url = get_post_type_archive_link( 'node_library' );
        echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<a itemprop="item" href="' . esc_url( $library_url ) . '"><span itemprop="name">Luna Library</span></a>';
        echo '<meta itemprop="position" content="2" /></li>';
        echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item m3-breadcrumbs__item--current" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<span itemprop="name">' . esc_html( get_the_title() ) . '</span>';
        echo '<meta itemprop="position" content="3" /></li>';
    } elseif ( is_singular() ) {
        $cat = node_get_primary_category();
        if ( $cat ) {
            echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
            echo '<li class="m3-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a itemprop="item" href="' . esc_url( get_category_link( $cat->term_id ) ) . '"><span itemprop="name">' . esc_html( $cat->name ) . '</span></a>';
            echo '<meta itemprop="position" content="2" /></li>';
        }
        echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item m3-breadcrumbs__item--current" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<span itemprop="name">' . esc_html( get_the_title() ) . '</span>';
        echo '<meta itemprop="position" content="3" /></li>';
    } elseif ( is_year() || is_month() || is_day() ) {
        $pos = 2;
        $y = (int) get_query_var( 'year' );
        $m = (int) get_query_var( 'monthnum' );
        $d = (int) get_query_var( 'day' );
        if ( is_month() || is_day() ) {
            echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
            echo '<li class="m3-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a itemprop="item" href="' . esc_url( get_year_link( $y ) ) . '"><span itemprop="name">' . esc_html( $y . '年' ) . '</span></a>';
            echo '<meta itemprop="position" content="' . $pos++ . '" /></li>';
        }
        if ( is_day() ) {
            echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
            echo '<li class="m3-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
            echo '<a itemprop="item" href="' . esc_url( get_month_link( $y, $m ) ) . '"><span itemprop="name">' . esc_html( $m . '月' ) . '</span></a>';
            echo '<meta itemprop="position" content="' . $pos++ . '" /></li>';
        }
        $current_label = is_year() ? $y . '年' : ( is_month() ? $m . '月' : $d . '日' );
        echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item m3-breadcrumbs__item--current" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<span itemprop="name">' . esc_html( $current_label ) . '</span>';
        echo '<meta itemprop="position" content="' . $pos . '" /></li>';
    } elseif ( is_tax( 'luna_spotlight' ) ) {
        echo '<li class="m3-breadcrumbs__separator" aria-hidden="true"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<a itemprop="item" href="' . esc_url( node_get_spotlight_url() ) . '"><span itemprop="name">SPOTLIGHT</span></a>';
        echo '<meta itemprop="position" content="2" /></li>';
        echo '<li class="m3-breadcrumbs__separator" aria-hidden="true"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item m3-breadcrumbs__item--current" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem" aria-current="page">';
        echo '<span itemprop="name">' . esc_html( single_term_title( '', false ) ) . '</span>';
        echo '<meta itemprop="position" content="3" /></li>';
    } elseif ( is_category() || is_tag() || is_tax() ) {
        echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item m3-breadcrumbs__item--current" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<span itemprop="name">' . esc_html( single_term_title( '', false ) ) . '</span>';
        echo '<meta itemprop="position" content="2" /></li>';
    } elseif ( is_post_type_archive() ) {
        echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item m3-breadcrumbs__item--current" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<span itemprop="name">' . esc_html( post_type_archive_title( '', false ) ) . '</span>';
        echo '<meta itemprop="position" content="2" /></li>';
    } elseif ( is_search() ) {
        echo '<li class="m3-breadcrumbs__separator"><span class="material-symbols-outlined" data-icon="chevron_right"></span></li>';
        echo '<li class="m3-breadcrumbs__item m3-breadcrumbs__item--current" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">';
        echo '<span itemprop="name">検索結果: ' . esc_html( get_search_query() ) . '</span>';
        echo '<meta itemprop="position" content="2" /></li>';
    }

    echo '</ol></nav>';
}

/**
 * 4. 動的アーカイブタイトル取得 (h1用)
 */
function node_get_archive_title() {
    if ( is_category() ) {
        return single_cat_title( '', false );
    } elseif ( is_tag() ) {
        return single_tag_title( '', false );
    } elseif ( is_tax() ) {
        return single_term_title( '', false );
    } elseif ( is_author() ) {
        return get_the_author();
    } elseif ( is_year() ) {
        return get_the_date( 'Y年' );
    } elseif ( is_month() ) {
        return get_the_date( 'Y年m月' );
    } elseif ( is_day() ) {
        return get_the_date( 'Y年m月d日' );
    } elseif ( is_post_type_archive() ) {
        return post_type_archive_title( '', false );
    } elseif ( is_search() ) {
        return '検索結果: ' . get_search_query();
    } elseif ( is_home() ) {
        return 'Luminous Core';
    }
    return '記事一覧';
}
