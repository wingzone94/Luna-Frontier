<?php
/**
 * Article-wide spoiler warnings. The confirmation is a reading preference.
 *
 * @package Luminous_Interactivity
 */

defined( 'ABSPATH' ) || exit;

function luminous_article_has_spoiler( int $post_id ): bool {
	return 'post' === get_post_type( $post_id ) && '1' === get_post_meta( $post_id, '_luminous_article_spoiler', true );
}

function luminous_article_spoiler_default_note(): string {
	return __( 'この記事にはネタバレが含まれています。', 'luminous-interactivity' );
}

function luminous_article_spoiler_register_meta(): void {
	$shared = array(
		'single'        => true,
		'show_in_rest'  => true,
		'auth_callback' => static function ( $allowed, $key, $post_id ): bool {
			return current_user_can( 'edit_post', $post_id );
		},
	);
	register_post_meta( 'post', '_luminous_article_spoiler', array_merge( $shared, array(
		'type'              => 'boolean',
		'default'           => false,
		'sanitize_callback' => static function ( $value ): bool {
			return in_array( $value, array( true, 1, '1', 'true' ), true );
		},
	) ) );
	register_post_meta( 'post', '_luminous_article_spoiler_note', array_merge( $shared, array(
		'type'              => 'string',
		'default'           => '',
		'sanitize_callback' => 'sanitize_text_field',
	) ) );
}
add_action( 'init', 'luminous_article_spoiler_register_meta' );

function luminous_article_spoiler_editor_assets(): void {
	$screen = get_current_screen();
	if ( ! $screen || 'post' !== $screen->post_type ) {
		return;
	}
	wp_enqueue_script( 'luminous-article-spoiler-editor', LUMINOUS_INTER_URL . 'assets/js/article-spoiler-editor.js',
		array( 'wp-plugins', 'wp-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-i18n' ), (string) filemtime( LUMINOUS_INTER_DIR . 'assets/js/article-spoiler-editor.js' ), true );
}
add_action( 'enqueue_block_editor_assets', 'luminous_article_spoiler_editor_assets' );

/** Preempt wp_trim_excerpt(), which otherwise runs the content filters and renders blocks. */
function luminous_article_spoiler_excerpt( string $excerpt, WP_Post $post ): string {
	if ( luminous_article_has_spoiler( $post->ID ) && '' === trim( $excerpt ) ) {
		return luminous_article_spoiler_default_note();
	}
	return $excerpt;
}
add_filter( 'get_the_excerpt', 'luminous_article_spoiler_excerpt', 1, 2 );

function luminous_article_spoiler_feed( string $content ): string {
	$post = get_post();
	if ( $post instanceof WP_Post && luminous_article_has_spoiler( $post->ID ) ) {
		return esc_html( wp_strip_all_tags( get_the_excerpt( $post ) ) );
	}
	return $content;
}
add_filter( 'the_content_feed', 'luminous_article_spoiler_feed', 99 );

function luminous_article_spoiler_badge( int $post_id ): void {
	if ( luminous_article_has_spoiler( $post_id ) ) {
		echo '<span class="luminous-article-spoiler-badge">' . esc_html__( 'ネタバレ注意', 'luminous-interactivity' ) . '</span>';
	}
}
add_action( 'luminous_article_card_notice', 'luminous_article_spoiler_badge' );

/** Open native disclosure(s) before the summary, table of contents and article body. */
function luminous_article_spoiler_start( int $post_id, bool $age_gate ): void {
	$note       = get_post_meta( $post_id, '_luminous_article_spoiler_note', true );
	$content_id = 'luminous-article-content-' . $post_id;
	$warning_id = 'luminous-article-warning-' . $post_id;
	// Render the gate before the body, even when performance tools defer the stylesheet.
	// Fragment navigation auto-opens ancestor details. Keep the controlled sections as siblings.
	?>
	<style>
	.luminous-article-spoiler:not([open]) > summary .luminous-article-spoiler__close,
	.luminous-article-spoiler[open] > summary .luminous-article-spoiler__read,
	.luminous-article-age:not([open]) > summary .luminous-article-age__confirmed,
	.luminous-article-age[open] > summary .luminous-article-age__confirm,
	.luminous-article-spoiler:not([open]) + .luminous-article-spoiler__content,
	.luminous-article-age:not([open]) + .luminous-article-spoiler,
	.luminous-article-age:not([open]) + .luminous-article-spoiler + .luminous-article-spoiler__content,
	body:has(.luminous-article-spoiler:not([open]), .luminous-article-age:not([open])) :is(#m3-toc-trigger, #m3-sticky-toc) { display: none !important; }
	</style>
	<?php
	if ( $age_gate ) {
		luminous_render_age_gate( $post_id );
		?>
		<details class="luminous-article-age">
			<summary aria-controls="<?php echo esc_attr( $warning_id ); ?>">
				<span class="luminous-article-age__confirm"><?php esc_html_e( '年齢制限の確認：18歳以上の方は確認して進む', 'luminous-interactivity' ); ?></span>
				<span class="luminous-article-age__confirmed"><?php esc_html_e( '年齢確認済み', 'luminous-interactivity' ); ?></span>
			</summary>
		</details>
		<?php
	}
	?>
	<details class="luminous-article-spoiler" id="<?php echo esc_attr( $warning_id ); ?>" data-post-id="<?php echo esc_attr( (string) $post_id ); ?>">
		<summary aria-controls="<?php echo esc_attr( $content_id ); ?>">
			<strong><span aria-hidden="true">⚠️</span> <?php esc_html_e( 'ネタバレ注意', 'luminous-interactivity' ); ?></strong>
			<span class="luminous-article-spoiler__note"><?php echo esc_html( is_string( $note ) && '' !== trim( $note ) ? $note : luminous_article_spoiler_default_note() ); ?></span>
			<span class="luminous-article-spoiler__read"><?php esc_html_e( '本文を読む', 'luminous-interactivity' ); ?></span>
			<span class="luminous-article-spoiler__close"><?php esc_html_e( '本文を閉じる', 'luminous-interactivity' ); ?></span>
		</summary>
	</details>
	<div class="luminous-article-spoiler__content" id="<?php echo esc_attr( $content_id ); ?>" data-nosnippet tabindex="-1">
	<?php
}
