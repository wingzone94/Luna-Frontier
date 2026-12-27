<?php

declare(strict_types=1);
/**
 * TOC Engine — Heading ID Auto-Generation
 *
 * 記事内の見出し（h2-h6）に自動的にIDを付与し、目次機能のジャンプを確実に動作させます。
 *
 * @package Node
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function node_get_current_multipage_number() {
    global $page;

    $current_page = max( 1, (int) $page );
    if ( $current_page > 1 ) {
        return $current_page;
    }

    return max( 1, (int) get_query_var( 'page' ) );
}

function node_extract_heading_id_from_attr( $attr ) {
    if ( preg_match( '/\sid=(["\'])(.*?)\1/i', $attr, $match ) ) {
        return html_entity_decode( trim( $match[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }

    return '';
}

function node_normalize_toc_heading_text( $html ) {
    $html = (string) $html;
    if ( function_exists( 'luminous_strip_spoiler_disclosure' ) ) {
        $html = luminous_strip_spoiler_disclosure( $html );
    }
    return trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $html ) ) ) );
}

function node_spoiler_shortcode_spans( string $html ): array {
    $spans = array();
    $at    = 0;
    while ( preg_match( '/(?<!\[)\[spoiler\b[^\[\]]*\]/', $html, $open, PREG_OFFSET_CAPTURE, $at ) ) {
        $start  = $open[0][1];
        $cursor = $start + strlen( $open[0][0] );
        $depth  = 1;
        $found  = false;
        while ( $depth > 0 && preg_match( '/\[(\/)?spoiler\b[^\[\]]*\]/', $html, $next, PREG_OFFSET_CAPTURE, $cursor ) ) {
            $cursor = $next[0][1] + strlen( $next[0][0] );
            $depth += empty( $next[1][0] ) ? 1 : -1;
            if ( 0 === $depth ) {
                $spans[] = array( $start, $cursor );
                $found   = true;
            }
        }
        $at = $found ? $cursor : $start + strlen( $open[0][0] );
    }
    return $spans;
}

function node_html_spoiler_element_spans( string $html ): array {
    if ( ! str_contains( $html, 'node-spoiler' ) && ! str_contains( $html, 'wp-block-node-spoiler' ) ) {
        return array();
    }
    if ( ! class_exists( 'Luminous_Spoiler_Tags' ) && defined( 'LUMINOUS_INTER_DIR' ) ) {
        require_once LUMINOUS_INTER_DIR . 'includes/spoiler.php';
    }
    if ( ! class_exists( 'Luminous_Spoiler_Tags' ) ) {
        return array();
    }

    $tags  = new Luminous_Spoiler_Tags( $html );
    $stack = array();
    $spans = array();
    while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
        $tag = $tags->get_tag();
        $root = ! $tags->is_tag_closer() && (
            ( 'DETAILS' === $tag && $tags->has_class( 'wp-block-node-spoiler' ) )
            || ( 'SPAN' === $tag && ( $tags->has_class( 'node-spoiler' ) || $tags->has_class( 'node-spoiler__content' ) || $tags->has_class( 'node-spoiler-inline' ) ) )
        );
        if ( $root ) {
            list( $start, $length ) = $tags->current_span();
            $stack[] = array( 'tag' => $tag, 'start' => $start, 'depth' => 0 );
            continue;
        }
        if ( ! $stack || $stack[ count( $stack ) - 1 ]['tag'] !== $tag ) {
            continue;
        }
        if ( ! $tags->is_tag_closer() ) {
            $stack[ count( $stack ) - 1 ]['depth']++;
            continue;
        }
        if ( $stack[ count( $stack ) - 1 ]['depth'] > 0 ) {
            $stack[ count( $stack ) - 1 ]['depth']--;
            continue;
        }
        list( $close, $length ) = $tags->current_span();
        $frame = array_pop( $stack );
        $spans[] = array( $frame['start'], $close + $length );
    }
    return $spans;
}

function node_offset_in_spans( int $offset, array $spans ): bool {
    foreach ( $spans as $span ) {
        if ( $offset >= $span[0] && $offset < $span[1] ) {
            return true;
        }
    }
    return false;
}

function node_mark_shortcode_spoiler_headings( string $html ): string {
    $spans = node_spoiler_shortcode_spans( $html );
    if ( ! $spans || ! preg_match_all( '/<(h[1-6])\b([^>]*)>/i', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
        return $html;
    }
    $out    = '';
    $cursor = 0;
    foreach ( $matches as $match ) {
        $tag = $match[0][0];
        $pos = $match[0][1];
        $out .= substr( $html, $cursor, $pos - $cursor );
        if ( node_offset_in_spans( $pos, $spans ) && ! str_contains( $tag, 'data-node-toc-spoiler=' ) ) {
            $tag = substr( $tag, 0, -1 ) . ' data-node-toc-spoiler="1">';
        }
        $out   .= $tag;
        $cursor = $pos + strlen( $match[0][0] );
    }
    return $out . substr( $html, $cursor );
}

function node_heading_contains_spoiler( string $html ): bool {
    return str_contains( $html, '[spoiler' )
        || str_contains( $html, 'node-spoiler' )
        || str_contains( $html, 'wp-block-node-spoiler' );
}

/**
 * Public headings keep only their visible wording. A heading with no public
 * wording, or one inside a spoiler, stays in the private index so later
 * anchors do not move, but it is not exported.
 *
 * @return array{spoiler: bool, text: string}|null
 */
function node_toc_classify_heading( string $inner, string $attr, bool $inside_spoiler ): ?array {
    if ( str_contains( $attr, 'm3-blogcard__title' ) ) {
        return null;
    }
    $inside = $inside_spoiler || str_contains( $attr, 'data-node-toc-spoiler="1"' );
    $text   = node_normalize_toc_heading_text( $inner );
    $hidden = $inside || ( '' === $text && node_heading_contains_spoiler( $inner ) );
    if ( '' === $text && ! $hidden ) {
        return null;
    }
    return array(
        'spoiler' => $hidden,
        'text'    => $hidden ? '' : $text,
    );
}

function node_create_toc_heading_id( $text, array &$used_ids ) {
    // A URL fragment is decoded by the browser before matching the DOM id.
    $slug = sanitize_title( $text );
    $base_id = rawurldecode( $slug );
    if ( ! preg_match( '/^[^\s\x00-\x1f]+$/u', $base_id ) ) {
        $base_id = $slug;
    }

    if ( empty( $base_id ) ) {
        $base_id = 'section-' . substr( md5( $text ), 0, 8 );
    }

    $id     = $base_id;
    $suffix = 2;

    while ( in_array( $id, $used_ids, true ) ) {
        $id = $base_id . '-' . $suffix;
        $suffix++;
    }

    $used_ids[] = $id;

    return $id;
}

/**
 * Mark headings inside a spoiler on a temporary copy used only for TOC indexing.
 * Track all details elements so an unrelated nested disclosure cannot end a
 * surrounding spoiler early. The markers never appear in the published HTML.
 */
function node_mark_toc_spoiler_headings( string $html ): string {
    if ( ! str_contains( $html, 'wp-block-node-spoiler' ) ) {
        return $html;
    }

    $tags = new WP_HTML_Tag_Processor( $html );
    $details = array();
    $spoiler_depth = 0;

    while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
        $tag = $tags->get_tag();
        if ( 'DETAILS' === $tag ) {
            if ( $tags->is_tag_closer() ) {
                if ( array_pop( $details ) ) {
                    $spoiler_depth--;
                }
            } else {
                $is_spoiler = $tags->has_class( 'wp-block-node-spoiler' );
                $details[] = $is_spoiler;
                if ( $is_spoiler ) {
                    $spoiler_depth++;
                }
            }
        } elseif ( $spoiler_depth > 0 && ! $tags->is_tag_closer() && preg_match( '/^H[1-6]$/', $tag ) ) {
            $tags->set_attribute( 'data-node-toc-spoiler', '1' );
        }
    }

    return $tags->get_updated_html();
}

function node_get_article_heading_index( $post_id = null ) {
    $post_id = $post_id ? (int) $post_id : (int) get_the_ID();
    if ( ! $post_id ) {
        return array();
    }

    static $cache = array();
    if ( isset( $cache[ $post_id ] ) ) {
        return $cache[ $post_id ];
    }

    $content = get_post_field( 'post_content', $post_id );
    if ( ! is_string( $content ) || '' === trim( $content ) ) {
        $cache[ $post_id ] = array();
        return $cache[ $post_id ];
    }

    $pages    = preg_split( '/<!--\s*nextpage\s*-->/i', $content );
    $items    = array();
    $used_ids = array();
    $pattern  = '/<(h[1-6])\b([^>]*)>(.*?)<\/\1>/is';

    // Reserve editor anchors before allocating automatic slugs, including later pages.
    $anchors = new WP_HTML_Tag_Processor( $content );
    while ( $anchors->next_tag() ) {
        $anchor = $anchors->get_attribute( 'id' );
        if ( is_string( $anchor ) && '' !== $anchor ) {
            $used_ids[] = $anchor;
        }
    }
    $claimed = array();
    foreach ( $pages as $page_index => $page_content ) {
        if ( ! preg_match_all( $pattern, node_mark_toc_spoiler_headings( node_mark_shortcode_spoiler_headings( $page_content ) ), $matches, PREG_SET_ORDER ) ) {
            continue;
        }

        foreach ( $matches as $match ) {
            $classified = node_toc_classify_heading( $match[3], $match[2], false );
            if ( null === $classified ) {
                continue;
            }

            $is_spoiler  = $classified['spoiler'];
            $text        = $classified['text'];
            $existing_id = node_extract_heading_id_from_attr( $match[2] );
            // Keep the heading's place in the private index without generating a fragment from spoiler text.
            if ( '' !== $existing_id && ! isset( $claimed[ $existing_id ] ) ) {
                $id = $existing_id;
                $claimed[ $id ] = true;
            } else {
                $id = node_create_toc_heading_id( $is_spoiler ? 'spoiler-heading' : $text, $used_ids );
            }

            $items[] = array(
                'id'    => $id,
                'level' => strtolower( $match[1] ),
                'text'  => $is_spoiler ? '' : $text,
                'page'  => $page_index + 1,
                'spoiler' => $is_spoiler,
            );
        }
    }

    $cache[ $post_id ] = $items;

    return $cache[ $post_id ];
}

function node_get_article_toc_items( $post_id = null ) {
    $items = array();
    foreach ( node_get_article_heading_index( $post_id ) as $item ) {
        if ( $item['spoiler'] ) {
            continue;
        }
        unset( $item['spoiler'] );
        $items[] = $item;
    }
    return $items;
}

function node_get_multipage_url( $page_number, $post_id = null ) {
    $page_number = max( 1, (int) $page_number );
    $post_id     = $post_id ? (int) $post_id : (int) get_the_ID();

    if ( function_exists( '_wp_link_page' ) ) {
        $link = _wp_link_page( $page_number );
        if ( preg_match( '/href=(["\'])(.*?)\1/', $link, $match ) ) {
            return html_entity_decode( $match[2], ENT_QUOTES, get_bloginfo( 'charset' ) );
        }
    }

    $permalink = get_permalink( $post_id );
    if ( $page_number <= 1 ) {
        return $permalink;
    }

    return trailingslashit( $permalink ) . $page_number . '/';
}

function node_get_article_toc_export_items( $post_id = null ) {
    $post_id      = $post_id ? (int) $post_id : (int) get_the_ID();
    $current_page = node_get_current_multipage_number();

    return array_map(
        static function ( $item ) use ( $post_id, $current_page ) {
            $item['href']    = ( (int) $item['page'] === $current_page )
                ? '#' . rawurlencode( $item['id'] )
                : node_get_multipage_url( (int) $item['page'], $post_id ) . '#' . rawurlencode( $item['id'] );
            $item['current'] = ( (int) $item['page'] === $current_page );

            return $item;
        },
        node_get_article_toc_items( $post_id )
    );
}

/**
 * 本文中の見出しタグに ID を自動付与する
 */
function node_add_heading_ids( $content ) {
    if ( ! is_singular() ) {
        return $content;
    }

    $toc_items    = node_get_article_heading_index( get_the_ID() );
    $current_page = node_get_current_multipage_number();
    $page_items   = array_values(
        array_filter(
            $toc_items,
            static function ( $item ) use ( $current_page ) {
                return (int) $item['page'] === $current_page;
            }
        )
    );
    // Match by level and wording. A block inserted by a filter must never
    // consume the next unrelated heading. Keep repeated headings in source order.
    $queues = array();
    foreach ( array_reverse( $page_items ) as $item ) {
        $queues[ $item['level'] ][ $item['text'] ][] = $item['id'];
    }
    $pattern       = '/<(h[1-6])\b([^>]*)>(.*?)<\/\1>/is';
    $spans         = array_merge( node_spoiler_shortcode_spans( $content ), node_html_spoiler_element_spans( $content ) );
    if ( ! preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
        return $content;
    }

    $output = '';
    $cursor = 0;
    foreach ( $matches as $match ) {
        $full = $match[0][0];
        $pos  = $match[0][1];
        $output .= substr( $content, $cursor, $pos - $cursor );
        $cursor  = $pos + strlen( $full );
        // ブログカード等、本文フィルターが後から差し込む見出しは目次項目に含まれない。
        $classified = node_toc_classify_heading( $match[3][0], $match[2][0], node_offset_in_spans( $pos, $spans ) );
        if ( null === $classified ) {
            $output .= $full;
            continue;
        }

        $level = strtolower( $match[1][0] );
        $text = $classified['text'];
        if ( empty( $queues[ $level ][ $text ] ) ) {
            $output .= $full;
            continue;
        }
        $id = array_pop( $queues[ $level ][ $text ] );
        $heading = new WP_HTML_Tag_Processor( $full );
        $heading->next_tag();
        $heading->set_attribute( 'id', $id );
        $output .= $heading->get_updated_html();
    }

    return $output . substr( $content, $cursor );
}
// Run on saved markup before do_blocks (9), typography and shortcodes.
add_filter( 'the_content', 'node_add_heading_ids', 8 );
