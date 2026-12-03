<?php
/** Shared detection for embedded and standalone installations, after providers have loaded. */
if ( ! function_exists( 'node_has_external_seo_plugin' ) ) {
	function node_has_external_seo_plugin(): bool {
		$detected = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' )
			|| defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_PRESENT' ) || function_exists( 'the_seo_framework' );
		return (bool) apply_filters( 'node_has_external_seo_plugin', $detected );
	}
}
