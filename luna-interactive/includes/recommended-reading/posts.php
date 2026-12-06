<?php
/**
 * Post lookup and authorization for Recommended Reading.
 */

defined( 'ABSPATH' ) || exit;

function luna_reading_post_is_eligible( WP_Post $post ): bool {
	return 'post' === $post->post_type && '' === $post->post_password
		&& in_array( $post->post_status, array( 'publish', 'future' ), true );
}

function luna_reading_can_edit_posts(): bool {
	return current_user_can( 'edit_posts' );
}

function luna_reading_editor_routes(): void {
	register_rest_route(
		'luna-interactive/v1',
		'/recommended-reading',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => 'luna_reading_can_edit_posts',
				'callback'            => 'luna_reading_search',
				'args'                => array(
					'search' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
					'ids'    => array( 'type' => 'array', 'items' => array( 'type' => 'integer', 'minimum' => 1 ) ),
				),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => 'luna_reading_can_edit_posts',
				'callback'            => 'luna_reading_approve',
				'args'                => array(
					'id'    => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ),
					'image' => array( 'type' => 'boolean', 'default' => false ),
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'luna_reading_editor_routes' );

function luna_reading_query( array $args ): WP_Query {
	return new WP_Query(
		$args + array(
			'post_type'              => 'post',
			'post_status'            => array( 'publish', 'future' ),
			'has_password'           => false,
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		)
	);
}

function luna_reading_search( WP_REST_Request $request ): WP_REST_Response {
	$ids    = $request->get_param( 'ids' );
	$search = trim( (string) $request->get_param( 'search' ) );
	if ( ! $ids && '' === $search ) {
		return rest_ensure_response( array() );
	}

	$args = $ids
		? array( 'post__in' => $ids, 'posts_per_page' => count( $ids ) )
		: array( 's' => $search, 'search_columns' => array( 'post_title' ), 'posts_per_page' => 20 );
	$posts = array();
	foreach ( luna_reading_query( $args )->posts as $post ) {
		if ( ! luna_reading_post_is_eligible( $post )
			|| ( 'future' === $post->post_status && ! current_user_can( 'edit_post', $post->ID ) ) ) {
			continue;
		}

		$posts[] = array(
			'id'       => $post->ID,
			'title'    => $post->post_title,
			'future'   => 'future' === $post->post_status,
			'hasImage' => (bool) get_post_thumbnail_id( $post ),
		);
	}
	$response = rest_ensure_response( $posts );
	$response->header( 'Cache-Control', 'private, no-store' );
	return $response;
}

/**
 * Sign the approval so editors who cannot edit a future post cannot grant
 * themselves access to its schedule or its thumbnail by editing block markup.
 */
function luna_reading_approval_token( int $id, int $image_id ): string {
	return hash_hmac( 'sha256', get_current_blog_id() . ":recommended-reading:$id:$image_id", wp_salt() );
}

function luna_reading_approve( WP_REST_Request $request ) {
	$id   = (int) $request['id'];
	$post = get_post( $id );
	if ( ! $post || ! luna_reading_post_is_eligible( $post ) || 'future' !== $post->post_status
		|| ! current_user_can( 'edit_post', $id ) ) {
		return new WP_Error( 'luna_reading_forbidden', __( 'この投稿の公開予告を許可できません。', 'luna-interactive' ), array( 'status' => 403 ) );
	}

	$image_id = 0;
	if ( $request['image'] ) {
		$image_id = (int) get_post_thumbnail_id( $post );
		if ( ! $image_id || ! current_user_can( 'edit_post', $image_id ) || ! wp_attachment_is_image( $image_id ) ) {
			return new WP_Error( 'luna_reading_image_forbidden', __( 'このアイキャッチ画像の公開を許可できません。', 'luna-interactive' ), array( 'status' => 403 ) );
		}
	}

	return rest_ensure_response(
		array( 'imageId' => $image_id, 'approval' => luna_reading_approval_token( $id, $image_id ) )
	);
}

function luna_reading_text( $value ): string {
	return is_string( $value ) ? sanitize_text_field( $value ) : '';
}

function luna_reading_cards( array $items ): array {
	$selected = array();
	foreach ( $items as $item ) {
		if ( is_array( $item ) && is_int( $item['id'] ?? null ) && $item['id'] > 0 ) {
			$selected[ $item['id'] ] ??= $item;
		}
	}
	if ( ! $selected ) {
		return array();
	}

	$query = luna_reading_query(
		array(
			'post__in'               => array_keys( $selected ),
			'orderby'                => 'post__in',
			'posts_per_page'         => count( $selected ),
			'update_post_term_cache' => true,
		)
	);

	update_post_author_caches( $query->posts );

	$cards = array();
	$images = array();
	foreach ( $query->posts as $post ) {
		if ( ! luna_reading_post_is_eligible( $post ) ) {
			continue;
		}

		$item     = $selected[ $post->ID ];
		$image_id = (int) get_post_thumbnail_id( $post );
		$card     = array(
			'title'       => '',
			'url'         => '',
			'date'        => '',
			'image_id'    => 0,
			'description' => luna_reading_text( $item['description'] ?? '' ),
		);

		if ( 'future' === $post->post_status ) {
			$approved_image = $item['imageId'] ?? 0;
			$approval       = $item['approval'] ?? '';
			$card['title']  = luna_reading_text( $item['teaserTitle'] ?? '' );
			$timestamp      = get_post_timestamp( $post );
			if ( false === $timestamp
				|| ! is_int( $approved_image ) || $approved_image < 0 || ! is_string( $approval )
				|| ! hash_equals( luna_reading_approval_token( $post->ID, $approved_image ), $approval ) ) {
				continue;
			}
			if ( '' === $card['title'] ) {
				$card['title'] = __( '公開予定の記事', 'luna-interactive' );
			}
			$card['date'] = wp_date( 'n月j日', $timestamp );
			$card['image_id'] = $image_id === $approved_image ? $image_id : 0;
		} else {
			$card['title']    = get_the_title( $post );
			$card['url']      = esc_url_raw( get_permalink( $post ) );
			$card['image_id'] = $image_id;
			if ( '' === $card['url'] ) {
				continue;
			}
		}

		if ( $card['image_id'] ) {
			$images[] = $card['image_id'];
		}
		$cards[] = $card;
	}

	if ( $images ) {
		_prime_post_caches( array_unique( $images ), false, true );
	}
	return $cards;
}
