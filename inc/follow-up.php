<?php
/** 投稿単位の続報案内。本文・ブロックとは独立して保存する。 */
defined( 'ABSPATH' ) || exit;

function node_follow_up_target( $id, $source_id ) {
	if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || ! (int) $id || (int) $id === (int) $source_id ) {
		return null;
	}
	$post = get_post( (int) $id );
	return $post && 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password ? $post : null;
}

add_action( 'init', static function () {
	register_post_meta( 'post', '_node_follow_up', array(
		'type' => 'object',
		'single' => true,
		'auth_callback' => static function ( $allowed, $key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		},
		'show_in_rest' => array( 'schema' => array(
			'context' => array( 'edit' ),
			'type' => 'object',
			'properties' => array(
				'text' => array( 'type' => 'string' ),
				'target' => array( 'type' => 'integer' ),
			),
			'additionalProperties' => false,
		) ),
	) );
} );

// REST が投稿メタを書き込む前に、保存先の投稿 ID を含めて検証する。
add_filter( 'rest_pre_insert_post', static function ( $prepared, $request ) {
	$meta = $request->get_param( 'meta' );
	if ( is_wp_error( $prepared ) || ! isset( $meta['_node_follow_up'] ) ) {
		return $prepared;
	}
	$value = $meta['_node_follow_up'];
	$text = sanitize_textarea_field( $value['text'] ?? '' );
	$id = $value['target'] ?? 0;
	if ( $id && ! node_follow_up_target( $id, $request->get_param( 'id' ) ) ) {
		return new WP_Error( 'node_invalid_follow_up', '続報には自分以外の公開済み投稿を選択してください。', array( 'status' => 400 ) );
	}
	$meta['_node_follow_up'] = $id && '' !== $text ? array( 'text' => $text, 'target' => (int) $id ) : null;
	$request->set_param( 'meta', $meta );
	return $prepared;
}, 10, 2 );

add_action( 'enqueue_block_editor_assets', static function () {
	if ( 'post' === get_current_screen()->post_type ) {
		wp_enqueue_script( 'node-follow-up', get_template_directory_uri() . '/assets/js/follow-up.js',
			array( 'wp-plugins', 'wp-editor', 'wp-components', 'wp-data', 'wp-core-data', 'wp-element' ),
			filemtime( NODE_THEME_DIR . '/assets/js/follow-up.js' ), true );
	}
} );

function node_render_follow_up( $post_id ) {
	if ( 'post' !== get_post_type( $post_id ) || post_password_required( $post_id ) ) {
		return;
	}
	$value = get_post_meta( $post_id, '_node_follow_up', true );
	$target = node_follow_up_target( $value['target'] ?? 0, $post_id );
	if ( ! $target || '' === trim( $value['text'] ?? '' ) ) {
		return;
	}
	$card = node_blogcard_markup( array(
		'title' => get_the_title( $target ), 'description' => $target->post_excerpt,
		'image' => get_the_post_thumbnail_url( $target, 'medium' ), 'site_name' => get_bloginfo( 'name' ),
		'is_internal' => true,
	), get_permalink( $target ) );
	if ( '' === $card ) {
		return;
	}
	?>
	<aside class="m3-notice m3-notice--info node-follow-up" aria-label="その後">
		<div class="m3-notice__header"><strong class="m3-notice__title">その後</strong></div>
		<div class="m3-notice__body"><p><?php echo nl2br( esc_html( $value['text'] ) ); ?></p></div>
		<?php echo $card; // node_blogcard_markup escapes card fields. ?>
	</aside>
	<?php
}
