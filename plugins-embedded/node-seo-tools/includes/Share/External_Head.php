<?php
/**
 * Coordinate fallback metadata from the theme and standalone share plugin.
 *
 * Providers can disable individual modules or suppress a tag on one request.
 * Inspect their actual wp_head output once, without modifying their HTML.
 */
namespace Node\SEO\Tools\Share;

require_once dirname( __DIR__ ) . '/external-seo.php';

final class External_Head {
	private static int $buffer_level = 0;
	private static ?string $observed = null;

	public static function register(): void {
		if ( false === has_action( 'wp_head', array( self::class, 'begin' ) ) ) {
			add_action( 'wp_head', array( self::class, 'begin' ), PHP_INT_MIN );
			add_filter( 'node_seo_external_owns', array( self::class, 'outside_head' ) );
		}
	}

	public static function outside_head( $owned ): bool {
		return $owned || ( ! doing_action( 'wp_head' ) && ! doing_action( 'node_seo_fallback_head' ) && node_has_external_seo_plugin() );
	}

	public static function begin(): void {
		if ( ! node_has_external_seo_plugin() || self::$buffer_level ) {
			return;
		}
		add_filter( 'node_seo_external_owns', array( self::class, 'deferring' ), PHP_INT_MAX );
		self::$observed = '';
		// Pass bytes through immediately. An optimizer can keep a nested buffer until the footer.
		ob_start( array( self::class, 'observe' ), 1 );
		self::$buffer_level = ob_get_level();
		add_action( 'wp_head', array( self::class, 'finish' ), PHP_INT_MAX );
	}

	public static function observe( string $chunk, int $phase ): string {
		if ( null !== self::$observed && ! ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
			self::$observed .= $chunk;
		}
		if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
			self::$buffer_level = 0;
		}
		return $chunk;
	}

	public static function close_observer(): void {
		if ( self::$buffer_level && ob_get_level() === self::$buffer_level ) {
			ob_end_flush();
		}
		if ( ! self::$buffer_level ) {
			remove_action( 'wp_footer', array( self::class, 'close_observer' ), PHP_INT_MAX );
			remove_action( 'shutdown', array( self::class, 'close_observer' ), 0 );
		}
	}

	public static function deferring(): bool {
		return true;
	}

	public static function finish(): void {
		remove_action( 'wp_head', array( self::class, 'finish' ), PHP_INT_MAX );
		remove_filter( 'node_seo_external_owns', array( self::class, 'deferring' ), PHP_INT_MAX );
		$html = (string) self::$observed;
		self::$observed = null;
		if ( self::$buffer_level && ob_get_level() > self::$buffer_level ) {
			// Include pending provider markup without flushing or closing the other plugin's buffer.
			$html .= ob_get_contents();
			add_action( 'wp_footer', array( self::class, 'close_observer' ), PHP_INT_MAX );
			add_action( 'shutdown', array( self::class, 'close_observer' ), 0 );
		}
		self::close_observer();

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
					if ( in_array( $name, array( 'robots', 'googlebot', 'bingbot' ), true ) && self::noindex( (string) $tags->get_attribute( 'content' ) ) ) {
						$found['noindex'] = true;
					}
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

		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'X-Robots-Tag:' ) && self::noindex( substr( $header, strlen( 'X-Robots-Tag:' ) ) ) ) {
				$found['noindex'] = true;
			}
		}
		$owns = static function ( $owned, $feature ) use ( $found ) {
			if ( 'canonical' === $feature && isset( $found['noindex'] ) ) {
				return true;
			}
			if ( str_starts_with( $feature, 'og:image:' ) && isset( $found['og:image'] ) ) {
				return true;
			}
			if ( str_starts_with( $feature, 'twitter:image' ) && ( isset( $found['twitter:image'] ) || isset( $found['twitter:image:src'] ) ) ) {
				return true;
			}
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

	private static function noindex( string $directives ): bool {
		return (bool) preg_match( '/(?:^|[,:\\s])(?:noindex|none)(?:$|[,\\s])/i', $directives );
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
