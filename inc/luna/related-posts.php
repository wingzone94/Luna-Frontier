<?php
declare(strict_types=1);

/** Editorial cards take precedence, including nested groups on other pages. */
function luna_frontier_reading_ids( array $blocks, array &$seen = array() ): array {
    $ids = array();
    foreach ( $blocks as $block ) {
        // Match core/block visibility and visit each synced pattern only once.
        if ( 'core/block' === $block['blockName'] ) {
            $ref = $block['attrs']['ref'] ?? 0;
            if ( ! is_int( $ref ) || $ref <= 0 || isset( $seen[ $ref ] ) ) {
                continue;
            }
            $seen[ $ref ] = true;
            $pattern = get_post( $ref );
            if ( $pattern && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status && empty( $pattern->post_password ) ) {
                $ids = array_merge( $ids, luna_frontier_reading_ids( parse_blocks( $pattern->post_content ), $seen ) );
            }
            continue;
        }
        if ( 'luna-interactive/recommended-reading' === $block['blockName'] ) {
            foreach ( (array) ( $block['attrs']['items'] ?? array() ) as $item ) {
                if ( is_int( $item['id'] ?? null ) ) {
                    $ids[] = $item['id'];
                }
            }
        }
        if ( ! empty( $block['innerBlocks'] ) ) {
            $ids = array_merge( $ids, luna_frontier_reading_ids( $block['innerBlocks'], $seen ) );
        }
    }
    return $ids;
}

/** Query each tier independently so recent category matches cannot crowd out older titles. */
function luna_frontier_related_ids( int $post_id ): array {
    $excluded = array( $post_id );
    if ( has_block( 'luna-interactive/recommended-reading', $post_id ) || has_block( 'core/block', $post_id ) ) {
        $excluded = array_merge( $excluded, luna_frontier_reading_ids( parse_blocks( get_post_field( 'post_content', $post_id, 'raw' ) ) ) );
    }

    $tiers = array();
    $keys = array( '_node_linked_library_id', '_node_library_card_reference' );
    $references = array();
    foreach ( $keys as $key ) {
        $references = array_merge( $references, get_post_meta( $post_id, $key, false ) );
    }
    $library = array_filter( array_unique( array_map( 'absint', $references ) ), static function ( $id ) {
        return $id && 'node_library' === get_post_type( $id ) && 'publish' === get_post_status( $id );
    } );
    if ( $library ) {
        // Resolve both reference keys first. Joining every article to its metadata
        // before filtering is particularly costly for rarely linked titles.
        global $wpdb;
        sort( $library, SORT_NUMERIC );
        // Core refreshes the posts generation on post metadata mutations.
        $generation = wp_cache_get_last_changed( 'posts' );
        $cache_key = 'library-links-' . md5( implode( ',', $library ) );
        $cached = wp_cache_get( $cache_key, 'luna_related' );
        if ( is_array( $cached ) && $cached['generation'] === $generation ) {
            $linked = $cached['ids'];
        } else {
            $placeholders = implode( ', ', array_fill( 0, count( $library ), '%s' ) );
            $linked = $wpdb->get_col( $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key IN (%s, %s) AND meta_value IN ($placeholders)",
                array_merge( $keys, array_values( $library ) )
            ) );
            if ( ! $wpdb->last_error ) {
                wp_cache_set( $cache_key, array( 'generation' => $generation, 'ids' => $linked ), 'luna_related', HOUR_IN_SECONDS );
            }
        }
        // WP_Query does not combine post__in and post__not_in.
        $linked = array_values( array_diff( array_unique( array_map( 'intval', $linked ) ), $excluded ) );
        if ( $linked ) {
            $tiers[] = array( 'post__in' => $linked );
        }
    }

    foreach ( array( 'luna_spotlight', 'post_tag', 'category' ) as $taxonomy ) {
        if ( 'luna_spotlight' === $taxonomy ) {
            // Respect the engine's migration switch and unpublished features.
            $terms = is_callable( array( \LuminousCore\Engine\Spotlight::class, 'related' ) )
                ? \LuminousCore\Engine\Spotlight::related( $post_id )
                : array();
        } else {
            $terms = get_the_terms( $post_id, $taxonomy );
        }
        if ( ! $terms || is_wp_error( $terms ) ) {
            continue;
        }
        $ids = wp_list_pluck( $terms, 'term_id' );
        if ( 'category' === $taxonomy ) {
            $ids = array_diff( $ids, array( (int) get_option( 'default_category' ) ) );
        }
        if ( $ids ) {
            $tiers[] = array( 'tax_query' => array( array(
                'taxonomy' => $taxonomy, 'terms' => array_values( $ids ), 'include_children' => false,
            ) ) );
        }
    }

    $selected = array();
    foreach ( $tiers as $tier ) {
        if ( ! isset( $tier['post__in'] ) ) {
            $tier['post__not_in'] = array_merge( $excluded, $selected );
        }
        $matches = get_posts( $tier + array(
            'post_type' => 'post', 'post_status' => 'publish', 'has_password' => false,
            'posts_per_page' => 4 - count( $selected ), 'fields' => 'ids',
            'orderby' => array( 'date' => 'DESC', 'ID' => 'DESC' ),
        ) );
        $selected = array_unique( array_merge( $selected, $matches ) );
        if ( count( $selected ) >= 4 ) {
            break;
        }
    }
    return $selected;
}
