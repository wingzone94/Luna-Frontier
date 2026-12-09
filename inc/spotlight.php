<?php

declare(strict_types=1);
/**
 * SPOTLIGHT表示データのEngine APIブリッジ。
 *
 * @package Luminous_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SPOTLIGHTカテゴリの表示データを返す。
 *
 * @return array<int, array{name: string, slug: string, url: string, color: string, count: int, description: string}>
 */
function node_get_spotlight_categories(): array {
	$engine_api = 'LuminousCore\\Engine\\get_spotlight_categories';

	if ( ! function_exists( $engine_api ) ) {
		return array();
	}

	return $engine_api();
}


/**
 * Show recent activity from published, publicly readable member posts.
 */
function luna_frontier_spotlight_is_recent( array $feature ): bool {
	$taxonomy = isset( $feature['state'] ) ? 'luna_spotlight' : 'category';
	$slug     = (string) ( $feature['slug'] ?? '' );
	if ( '' === $slug || ! taxonomy_exists( $taxonomy ) ) {
		return false;
	}

	$posts = get_posts( array(
		'post_type'      => 'post',
		'post_status'    => 'publish',
		'has_password'  => false,
		'posts_per_page' => 1,
		'orderby'       => 'modified',
		'order'         => 'DESC',
		'tax_query'     => array( array(
			'taxonomy'         => $taxonomy,
			'field'            => 'slug',
			'terms'            => $slug,
			'include_children' => false,
		) ),
	) );

	if ( ! $posts ) {
		return false;
	}
	$age = time() - (int) get_post_modified_time( 'U', true, $posts[0] );
	return $age >= 0 && $age < WEEK_IN_SECONDS;
}

/**
 * Map a sanitized SPOTLIGHT hex accent color to a cross-browser, strict-CSP-safe Material 3 tonal bucket.
 */
function luna_frontier_spotlight_tone( string $color ): string {
	$hex = sanitize_hex_color( $color );
	if ( ! $hex ) {
		return 'brand';
	}
	if ( ! function_exists( 'luna_frontier_hex_to_rgb' ) || ! function_exists( 'luna_frontier_rgb_to_oklch' ) ) {
		return 'brand';
	}
	$rgb = luna_frontier_hex_to_rgb( $hex );
	if ( null === $rgb ) {
		return 'brand';
	}
	$oklch  = luna_frontier_rgb_to_oklch( $rgb );
	$chroma = (float) ( $oklch['c'] ?? 0.0 );
	$hue    = fmod( (float) ( $oklch['h'] ?? 0.0 ) + 360.0, 360.0 );
	if ( $chroma < 0.03 ) {
		return 'slate';
	}
	if ( $hue < 25.0 || $hue >= 345.0 ) {
		return 'crimson';
	}
	if ( $hue < 50.0 ) {
		return 'coral';
	}
	if ( $hue < 80.0 ) {
		return 'brand';
	}
	if ( $hue < 110.0 ) {
		return 'amber';
	}
	if ( $hue < 140.0 ) {
		return 'olive';
	}
	if ( $hue < 170.0 ) {
		return 'emerald';
	}
	if ( $hue < 205.0 ) {
		return 'teal';
	}
	if ( $hue < 235.0 ) {
		return 'cyan';
	}
	if ( $hue < 265.0 ) {
		return 'cobalt';
	}
	if ( $hue < 290.0 ) {
		return 'indigo';
	}
	if ( $hue < 320.0 ) {
		return 'violet';
	}
	return 'magenta';
}

/** Shared feature links on article and Library pages. */
function luna_frontier_related_spotlights( int $post_id ): void {
	if ( ! is_callable( array( \LuminousCore\Engine\Spotlight::class, 'related' ) ) ) {
		return;
	}
	$terms = \LuminousCore\Engine\Spotlight::related( $post_id );
	if ( ! $terms ) {
		return;
	}
	$heading_id = 'lf-related-spotlights-' . $post_id;
	?>
	<nav class="lf-related-spotlights" aria-labelledby="<?php echo esc_attr( $heading_id ); ?>">
		<div class="lf-related-spotlights__header">
			<span class="lf-related-spotlights__eyebrow">SPOTLIGHT</span>
			<h2 id="<?php echo esc_attr( $heading_id ); ?>" class="lf-related-spotlights__title"><?php esc_html_e( '関連する特集', 'node' ); ?></h2>
		</div>
		<ul class="lf-related-spotlights__list">
			<?php foreach ( $terms as $term ) :
				$url = get_term_link( $term );
				if ( is_wp_error( $url ) ) {
					continue;
				}
				$icon  = \LuminousCore\Engine\Spotlight::sanitize_icon( get_term_meta( $term->term_id, '_luna_spotlight_icon', true ) ) ?: 'local_fire_department';
				$state = 'archived' === get_term_meta( $term->term_id, \LuminousCore\Engine\Spotlight::STATE, true ) ? 'アーカイブ済み' : '掲載中';
				?>
				<li class="lf-related-spotlights__item">
					<a class="lf-related-spotlights__link" href="<?php echo esc_url( $url ); ?>">
						<span class="material-symbols-outlined lf-related-spotlights__icon" data-icon="<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
						<span class="lf-related-spotlights__label"><?php echo esc_html( $term->name ); ?></span>
						<span class="lf-related-spotlights__meta"><?php echo esc_html( $state ); ?></span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	</nav>
	<?php
}
add_action( 'node_library_single_after_articles', 'luna_frontier_related_spotlights' );

/**
 * Warn administrators if an outdated standalone/MU Luna Engine shadows the theme's SPOTLIGHT 2.0 implementation.
 */
function luna_frontier_spotlight_engine_mismatch_notice(): void {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( function_exists( 'luminous_core_engine_init' ) && ! defined( \LuminousCore\Engine\Spotlight::class . '::MIGRATION_SCHEMA' ) ) {
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__(
			'Luna Engine の旧版（単一ファイル MU プラグイン等）が優先読み込みされているため、SPOTLIGHT 2.0 の移行対応版を利用できません。wp-content/mu-plugins/luminous-core-engine.php または単体プラグインを移行スキーマ2対応のディレクトリ構成版へ更新してください。',
			'node'
		);
		echo '</p></div>';
	}
}
add_action( 'admin_notices', 'luna_frontier_spotlight_engine_mismatch_notice' );
