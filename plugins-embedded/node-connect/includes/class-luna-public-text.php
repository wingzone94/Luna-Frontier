<?php
/**
 * Public text for generated summaries and notifications. Shipped with both standalone plugins.
 */
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Luna_Public_Text', false ) ) {
	final class Luna_Public_Text extends WP_HTML_Tag_Processor {
		public static function has_disclosure( WP_Post $post ): bool {
			$raw = $post->post_content;
			if ( false === stripos( $raw, 'spoiler' ) ) {
				return false;
			}
			if ( preg_match( '~(?<!\[)\[spoiler\b|wp:node/spoiler\b|node-spoiler~i', $raw ) ) {
				return true;
			}
			$hidden = false;
			self::block_text( parse_blocks( $raw ), $hidden );
			return $hidden;
		}

		/** Bind provenance to the exact input revision and output, including concurrent edits. */
		public static function signature( string $raw, string $summary ): string {
			return hash( 'sha256', hash( 'sha256', $raw ) . $summary );
		}

		public static function public_summary( WP_Post $post, string $summary ): string {
			if ( '' === $summary || ( ! self::has_disclosure( $post ) && ! get_post_meta( $post->ID, '_luminous_article_spoiler', true ) ) ) {
				return $summary;
			}
			return self::signature( $post->post_content, $summary ) === get_post_meta( $post->ID, '_node_ai_summary_source', true ) ? $summary : '';
		}

		public static function from_raw( string $raw ): string {
			return trim( wp_strip_all_tags( strip_shortcodes( self::visible_html( $raw ) ) ) );
		}

		public static function visible_html( string $raw ): string {
			$html = self::block_text( parse_blocks( $raw ) );
			return self::strip_inline( self::strip_shortcodes( $html ) );
		}

		/** Scan delimiters only, so a long or nested disclosure cannot exhaust PCRE's stack. */
		private static function strip_shortcodes( string $html ): string {
			if ( false === stripos( $html, '[spoiler' ) ) {
				return $html;
			}
			$count = preg_match_all( '~(?<!\[)\[(/?)spoiler\b[^\]]*\]~i', $html, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
			if ( false === $count ) {
				return '';
			}
			$depth = 0;
			$offset = 0;
			$output = '';
			foreach ( $tokens as $token ) {
				list( $tag, $start ) = $token[0];
				if ( '/' === $token[1][0] ) {
					if ( $depth && 0 === --$depth ) {
						$offset = $start + strlen( $tag );
					}
				} elseif ( ! str_ends_with( $tag, '/]' ) ) {
					if ( 0 === $depth++ ) {
						$output .= substr( $html, $offset, $start - $offset ) . ' ';
					}
				}
			}
			return $depth ? $output : $output . substr( $html, $offset );
		}

		/** Walk innerContent slots in order, without rendering shortcodes or dynamic blocks. */
		private static function block_text( array $blocks, bool &$hidden = false ): string {
			$html = '';
			foreach ( $blocks as $block ) {
				$name = $block['blockName'];
				$attrs = $block['attrs'];
				if ( 'node/spoiler' === $name || ( 'core/image' === $name && ! empty( $attrs['lunaSpoiler'] ) ) ) {
					$hidden = true;
					$html .= ' ';
					continue;
				}
				if ( 'luna-frontier/swipe-gallery' === $name ) {
					if ( ! empty( $attrs['gallerySpoiler'] ) ) {
						$hidden = true;
					} else {
						foreach ( (array) ( $attrs['images'] ?? array() ) as $slide ) {
							if ( ! empty( $slide['spoiler'] ) ) {
								$hidden = true;
							} elseif ( is_string( $slide['caption'] ?? null ) ) {
								$html .= ' ' . $slide['caption'] . ' ';
							}
						}
					}
					continue;
				}
				$child = 0;
				foreach ( $block['innerContent'] as $piece ) {
					$html .= $piece ?? self::block_text( array( $block['innerBlocks'][ $child++ ] ), $hidden );
				}
			}
			return $html;
		}

		/** Remove entire disclosure elements, including nested markup and unclosed tails. */
		private static function strip_inline( string $html ): string {
			if ( ! str_contains( $html, 'spoiler' ) ) {
				return $html;
			}
			$tags = new self( $html );
			$depth = 0;
			$output = '';
			$offset = 0;
			$root = '';
			while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
				$tag = $tags->get_tag();
				if ( $depth ) {
					if ( $tag === $root ) {
						$depth += $tags->is_tag_closer() ? -1 : 1;
						if ( 0 === $depth ) {
							$tags->set_bookmark( 'cut' );
							$span = $tags->bookmarks['cut'];
							$offset = $span->end ?? ( $span->start + $span->length );
						}
					}
					continue;
				}
				if ( $tags->is_tag_closer() || ! in_array( $tag, array( 'SPAN', 'LABEL', 'DETAILS' ), true ) ) {
					continue;
				}
				foreach ( array( 'node-spoiler-inline', 'node-spoiler', 'node-spoiler__content', 'node-spoiler-label', 'wp-block-node-spoiler' ) as $class ) {
					if ( $tags->has_class( $class ) ) {
						$tags->set_bookmark( 'cut' );
						$output .= substr( $html, $offset, $tags->bookmarks['cut']->start - $offset ) . ' ';
						$root = $tag;
						$depth = 1;
						break;
					}
				}
			}
			return $depth ? $output : $output . substr( $html, $offset );
		}
	}
}
