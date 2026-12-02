<?php
/**
 * Coordinate fallback metadata from the theme and standalone share plugin.
 *
 * Providers can disable individual modules or suppress a tag on one request.
 * Inspect their actual wp_head output once, without modifying their HTML.
 */
namespace Node\SEO\Tools\Share;

final class External_Head {
	private static int $buffer_level = 0;

	public static function register(): void {
		if ( false === has_action( 'wp_head', array( self::class, 'begin' ) ) ) {
			add_action( 'wp_head', array( self::class, 'begin' ), PHP_INT_MIN );
		}
	}

	public static function begin(): void {
		$detected = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' )
			|| defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_PRESENT' ) || function_exists( 'the_seo_framework' );
		if ( ! apply_filters( 'node_has_external_seo_plugin', $detected ) ) {
			return;
		}
		if ( self::$buffer_level ) {
			return;
		}
		add_filter( 'node_seo_external_owns', array( self::class, 'deferring' ), PHP_INT_MAX );
		ob_start();
		self::$buffer_level = ob_get_level();
		add_action( 'wp_head', array( self::class, 'finish' ), PHP_INT_MAX );
	}

	public static function deferring(): bool {
		return true;
	}

	public static function finish(): void {
		remove_action( 'wp_head', array( self::class, 'finish' ), PHP_INT_MAX );
		remove_filter( 'node_seo_external_owns', array( self::class, 'deferring' ), PHP_INT_MAX );
		$level = self::$buffer_level;
		self::$buffer_level = 0;
		if ( $level !== ob_get_level() ) {
			// A third party owns the current buffer. Leave it to its owner to flush.
			return;
		}
		$html = ob_get_clean();
		echo $html; // Unmodified wp_head output.

		$found = array();
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			switch ( $tags->get_tag() ) {
				case 'LINK':
					if ( in_array( 'canonical', preg_split( '/\s+/', strtolower( (string) $tags->get_attribute( 'rel' ) ) ), true )
						&& $tags->get_attribute( 'href' ) ) {
						$found['canonical'] = (string) $tags->get_attribute( 'href' );
					}
					break;
				case 'META':
					$name = strtolower( (string) ( $tags->get_attribute( 'property' ) ?: $tags->get_attribute( 'name' ) ) );
					if ( 'description' === $name || str_starts_with( $name, 'og:' ) || str_starts_with( $name, 'twitter:' ) || str_starts_with( $name, 'article:' ) ) {
						$found[ $name ] = true;
					}
					break;
				case 'SCRIPT':
					if ( 'application/ld+json' === strtolower( (string) $tags->get_attribute( 'type' ) ) ) {
						$schema = json_decode( $tags->get_modifiable_text(), true );
						if ( is_array( $schema ) ) {
							self::record_schema( $schema, $found );
						}
					}
					break;
			}
		}

		$owns = static function ( $owned, $feature ) use ( $found ) {
			return $owned || isset( $found[ $feature ] );
		};
		$canonical = static fn( $url ) => $found['canonical'] ?? $url;
		add_filter( 'node_seo_fallback_canonical_url', $canonical );
		add_filter( 'node_seo_external_owns', $owns, 10, 2 );
		try {
			do_action( 'node_seo_fallback_head' );
		} finally {
			remove_filter( 'node_seo_external_owns', $owns );
			remove_filter( 'node_seo_fallback_canonical_url', $canonical );
		}
	}

	private static function record_schema( array $node, array &$found ): void {
		foreach ( (array) ( $node['@type'] ?? array() ) as $type ) {
			if ( is_string( $type ) ) {
				$found[ $type ] = true;
				if ( str_ends_with( $type, 'Article' ) || str_ends_with( $type, 'Posting' ) ) {
					$found['Article'] = true;
				}
			}
		}
		foreach ( $node as $value ) {
			if ( is_array( $value ) ) {
				self::record_schema( $value, $found );
			}
		}
	}
}
