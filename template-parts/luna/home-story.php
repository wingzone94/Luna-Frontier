<?php
/** @package LunaFrontier */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$lf_story = $args['story'] ?? null;
if ( ! $lf_story instanceof WP_Post ) {
	return;
}
$lf_variant = in_array( $args['variant'] ?? '', array( 'news', 'latest', 'popular' ), true ) ? $args['variant'] : 'latest';
$lf_terms = function_exists( 'node_get_post_categories_for_display' ) ? node_get_post_categories_for_display( $lf_story->ID ) : get_the_category( $lf_story->ID );
$lf_title = get_the_title( $lf_story );
$lf_title = '' !== trim( $lf_title ) ? $lf_title : __( 'タイトルなし', 'node' );
// Keep summaries plain text without WordPress core 55-word "[…]" truncation.
$lf_excerpt = '';
if ( 'popular' !== $lf_variant ) {
	$lf_excerpt = function_exists( 'node_get_clean_excerpt' )
		? node_get_clean_excerpt( $lf_story, 160 )
		: wp_strip_all_tags( strip_shortcodes( get_the_excerpt( $lf_story ) ) );
	if ( 'news' === $lf_variant && preg_match( '/[ぁ-んァ-ヶ一-龠ー]$/u', $lf_excerpt ) ) {
		$lf_excerpt .= '。';
	}
}
$lf_category = $lf_terms ? node_render_category_label(
	$lf_terms[0],
	array(
		'tag'   => 'span',
		'class' => 'lf-home-story__category',
		'href'  => false,
	)
) : '';
?>
<article class="lf-home-story lf-home-story--<?php echo esc_attr( $lf_variant ); ?>">
	<a class="lf-home-story__link" href="<?php echo esc_url( get_permalink( $lf_story ) ); ?>">
		<?php if ( 'popular' === $lf_variant ) : ?><span class="lf-home-story__rank" aria-label="<?php echo esc_attr( sprintf( __( '%d位', 'node' ), (int) $args['rank'] ) ); ?>"><?php echo (int) $args['rank']; ?></span><?php endif; ?>
		<div class="lf-home-story__visual">
			<?php if ( has_post_thumbnail( $lf_story ) ) : ?>
				<?php
				$lf_thumb_id   = (int) get_post_thumbnail_id( $lf_story );
				$lf_saved_alt  = $lf_thumb_id ? trim( (string) get_post_meta( $lf_thumb_id, '_wp_attachment_image_alt', true ) ) : '';
				// The heading already names the link. Keep only separately authored, distinct alt text.
				$lf_normalize_label = static function ( string $label ): string {
					$label = html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					return trim( preg_replace( '/\s+/u', ' ', $label ) ?? $label );
				};
				$lf_alt        = $lf_normalize_label( $lf_saved_alt );
				$lf_image_attr = array(
					'alt'     => $lf_alt === $lf_normalize_label( $lf_title ) ? '' : $lf_alt,
					'loading' => 'news' === $lf_variant ? 'eager' : 'lazy',
					'sizes'   => 'news' === $lf_variant
						? node_get_home_news_image_sizes()
						: '(max-width: 600px) 100px, 160px',
				);
				// 速報は画面内に入る幅・高さもある。eager を維持し、表示位置に応じた
				// 優先度の引き上げをブラウザーに任せる。
				if ( 'news' === $lf_variant ) {
					$lf_image_attr['fetchpriority'] = 'auto';
				}
				$lf_image_html = get_the_post_thumbnail( $lf_story, 'news' === $lf_variant ? 'medium_large' : 'medium', $lf_image_attr );
				echo 'news' === $lf_variant ? node_defer_image_html( $lf_image_html ) : $lf_image_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			<?php else : ?>
				<span class="lf-post-placeholder lf-home-story__placeholder material-symbols-outlined" data-icon="article" aria-hidden="true"></span>
			<?php endif; ?>
		</div>
		<div class="lf-home-story__body">
			<?php if ( 'popular' !== $lf_variant ) : ?>
			<div class="lf-home-story__meta">
				<?php if ( 'latest' === $lf_variant && '' !== $lf_category ) : ?>
					<?php echo $lf_category; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by node_render_category_label(). ?>
				<?php endif; ?>
				<time datetime="<?php echo esc_attr( get_the_date( DATE_W3C, $lf_story ) ); ?>"><?php echo esc_html( get_the_date( 'Y.m.d', $lf_story ) ); ?></time>
			</div>
			<?php endif; ?>
			<?php do_action( 'luminous_article_card_notice', $lf_story->ID ); ?>
			<h3><?php echo esc_html( $lf_title ); ?></h3>
			<?php if ( 'popular' !== $lf_variant && $lf_excerpt ) : ?><p class="lf-home-story__excerpt"><?php echo esc_html( $lf_excerpt ); ?></p><?php endif; ?>
			<?php if ( 'news' === $lf_variant && '' !== $lf_category ) : ?>
				<?php echo $lf_category; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by node_render_category_label(). ?>
			<?php endif; ?>
		</div>
	</a>
</article>
