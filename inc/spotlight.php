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


/** Shared feature links on article and Library pages. */
function luna_frontier_related_spotlights( int $post_id ): void {
	if ( ! is_callable( array( \LuminousCore\Engine\Spotlight::class, 'related' ) ) ) {
		return;
	}
	$terms = \LuminousCore\Engine\Spotlight::related( $post_id );
	if ( ! $terms ) {
		return;
	}
	?>
	<nav aria-label="<?php esc_attr_e( '関連する特集', 'node' ); ?>">
		<h2>SPOTLIGHT</h2>
		<ul>
			<?php foreach ( $terms as $term ) :
				$url = get_term_link( $term );
				if ( is_wp_error( $url ) ) {
					continue;
				}
				?>
				<li><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $term->name ); ?></a></li>
			<?php endforeach; ?>
		</ul>
	</nav>
	<?php
}
add_action( 'node_library_single_after_articles', 'luna_frontier_related_spotlights' );
