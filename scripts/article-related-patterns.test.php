<?php
/** Run using wp eval-file on a disposable local WordPress installation. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( '127.0.0.1', 'localhost' ), true ) ) {
    throw new RuntimeException( 'Local WP-CLI only.' );
}
require_once get_template_directory() . '/inc/luna/related-posts.php';

$created = array();
$make = static function ( $type, $content = '' ) use ( &$created ) {
    $id = wp_insert_post( array(
        'post_type' => $type, 'post_title' => 'Related pattern test',
        'post_status' => 'publish', 'post_content' => $content,
    ), true );
    if ( is_wp_error( $id ) ) {
        throw new RuntimeException( $id->get_error_message() );
    }
    $created[] = $id;
    return $id;
};
$ref = static fn( $id ) => '<!-- wp:block {"ref":' . $id . '} /-->';
try {
    $library = $make( 'node_library' );
    $target = $make( 'post' );
    $manual = '<!-- wp:luna-interactive/recommended-reading {"items":[{"id":' . $target . '}]} /-->';
    $inner = $make( 'wp_block', $manual );
    $outer = $make( 'wp_block', '<!-- wp:group --><div class="wp-block-group">' . $ref( $inner ) . '</div><!-- /wp:group -->' );
    $article = $make( 'post', $ref( $outer ) . $ref( $outer ) );
    add_post_meta( $article, '_node_linked_library_id', $library );
    add_post_meta( $target, '_node_library_card_reference', $library );
    $check = static function ( $case, $expected ) use ( $article, $target ) {
        $ids = luna_frontier_related_ids( $article );
        if ( in_array( $target, $ids, true ) !== $expected || in_array( $article, $ids, true ) || count( array_unique( $ids ) ) !== count( $ids ) ) {
            throw new RuntimeException( $case );
        }
        WP_CLI::log( 'PASS ' . $case );
    };
    $check( 'nested and repeated', false );
    wp_update_post( array( 'ID' => $inner, 'post_status' => 'draft' ) );
    $check( 'draft', true );
    wp_update_post( array( 'ID' => $inner, 'post_status' => 'publish', 'post_password' => 'test' ) );
    $check( 'protected', true );
    wp_update_post( array( 'ID' => $inner, 'post_password' => '', 'post_content' => $ref( $outer ) . $manual ) );
    $check( 'cycle', false );
    wp_update_post( array( 'ID' => $inner, 'post_content' => '' ) );
    $check( 'removed card', true );
    delete_post_meta( $target, '_node_library_card_reference' );
    $check( 'deleted reference', false );
    add_post_meta( $target, '_node_linked_library_id', $library );
    $check( 'added reference', true );
} finally {
    foreach ( array_reverse( $created ) as $id ) {
        wp_delete_post( $id, true );
    }
}
