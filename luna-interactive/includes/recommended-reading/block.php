<?php
/**
 * Dynamic block registration and rendering for Recommended Reading.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/posts.php';

function luna_reading_register_block(): void {
	$path = 'assets/recommended-reading';
	$dir  = dirname( __DIR__, 2 ) . '/';
	wp_register_script(
		'luna-recommended-reading-editor',
		LUNA_INTERACTIVE_URL . $path . '.js',
		array( 'wp-api-fetch', 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-i18n', 'wp-server-side-render', 'wp-url' ),
		filemtime( $dir . $path . '.js' ),
		true
	);
	wp_register_style(
		'luna-recommended-reading',
		LUNA_INTERACTIVE_URL . $path . '.css',
		array(),
		filemtime( $dir . $path . '.css' )
	);

	register_block_type(
		'luna-interactive/recommended-reading',
		array(
			'api_version'     => 3,
			'editor_script'   => 'luna-recommended-reading-editor',
			'editor_style'    => 'luna-recommended-reading',
			'attributes'      => array(
				'heading' => array( 'type' => 'string', 'default' => '' ),
				'items'   => array( 'type' => 'array', 'default' => array(), 'items' => array( 'type' => 'object' ) ),
			),
			'supports'        => array( 'html' => false ),
			'render_callback' => 'luna_reading_render',
		)
	);
}
add_action( 'init', 'luna_reading_register_block' );

/**
 * Cross-post dependencies can change without saving the containing page.
 * WordPress invalidates post/query/metadata caches at the source. Avoid
 * retaining the rendered list in WP Super Cache or an HTTP page cache.
 */
function luna_reading_disable_page_cache(): void {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	if ( ! headers_sent() ) {
		nocache_headers();
	}
}

function luna_reading_prepare_page(): void {
	if ( is_singular() && has_block( 'luna-interactive/recommended-reading', get_queried_object_id() ) ) {
		luna_reading_disable_page_cache();
		wp_enqueue_style( 'luna-recommended-reading' );
	}
}
add_action( 'template_redirect', 'luna_reading_prepare_page' );

function luna_reading_render( array $attributes ): string {
	if ( is_feed() ) {
		return '';
	}

	// Also covers lists inserted through patterns and templates.
	luna_reading_disable_page_cache();
	$cards = luna_reading_cards( $attributes['items'] ?? array() );
	if ( ! $cards ) {
		return '';
	}

	wp_enqueue_style( 'luna-recommended-reading' );
	$heading = luna_reading_text( $attributes['heading'] ?? '' );
	if ( '' === $heading ) {
		$heading = __( 'あわせて読みたい', 'luna-interactive' );
	}
	$heading_id = wp_unique_id( 'luna-reading-heading-' );

	ob_start();
	?>
	<section class="luna-reading" aria-labelledby="<?php echo esc_attr( $heading_id ); ?>">
		<h2 class="luna-reading__heading luna-reading__title-heading" id="<?php echo esc_attr( $heading_id ); ?>">
			<span class="material-symbols-outlined" data-icon="menu_book" aria-hidden="true"></span>
			<span><?php echo esc_html( $heading ); ?></span>
		</h2>
		<ul class="luna-reading__list" role="list">
			<?php foreach ( $cards as $card ) : ?>
				<li>
					<?php if ( $card['date'] ) : ?>
						<div class="luna-reading__card luna-reading__card--future">
					<?php else : ?>
						<a class="luna-reading__card" href="<?php echo esc_url( $card['url'] ); ?>">
					<?php endif; ?>
						<span class="luna-reading__image" aria-hidden="true">
							<?php
							$image = $card['image_id'] ? wp_get_attachment_image(
								$card['image_id'],
								'medium',
								false,
								array( 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async' )
							) : '';
							if ( $image ) {
								echo $image; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress escapes the image attributes.
							} else {
								?>
								<span class="material-symbols-outlined" data-icon="article" aria-hidden="true"></span>
								<?php
							}
							?>
						</span>
						<span class="luna-reading__text">
							<span class="luna-reading__title"><?php echo esc_html( '' !== $card['title'] ? $card['title'] : __( '無題', 'luna-interactive' ) ); ?></span>
							<?php if ( $card['date'] ) : ?>
								<span class="luna-reading__schedule">
									<span class="material-symbols-outlined" data-icon="schedule" aria-hidden="true"></span>
									<?php
									/* translators: %s: scheduled publication date in the site timezone. */
									echo esc_html( sprintf( __( '%s公開予定', 'luna-interactive' ), $card['date'] ) );
									?>
								</span>
							<?php endif; ?>
							<?php if ( '' !== $card['description'] ) : ?>
								<span class="luna-reading__description"><?php echo esc_html( $card['description'] ); ?></span>
							<?php endif; ?>
						</span>
					<?php if ( $card['date'] ) : ?>
						</div>
					<?php else : ?>
							<span class="luna-reading__arrow" aria-hidden="true">
								<span class="material-symbols-outlined" data-icon="arrow_forward" aria-hidden="true"></span>
							</span>
						</a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
	<?php
	return trim( ob_get_clean() );
}
