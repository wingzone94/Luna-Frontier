<?php
/**
 * スポイラー（目隠し）機能
 *
 * @package Luminous_Interactivity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A native checkbox keeps inline disclosures usable without JavaScript.
 * Keep the label and the concealed links separate so revealing cannot navigate.
 */
function luminous_spoiler_controls( string $id, string $content_id ): string {
	return sprintf(
		'<input class="node-spoiler-toggle" type="checkbox" id="%1$s" aria-controls="%2$s"><label class="node-spoiler-label" for="%1$s"><span class="node-spoiler-show">%3$s</span><span class="node-spoiler-hide">%4$s</span></label>',
		esc_attr( $id ),
		esc_attr( $content_id ),
		esc_html__( 'ネタバレを表示', 'luminous-interactivity' ),
		esc_html__( 'ネタバレを隠す', 'luminous-interactivity' )
	);
}

/**
 * スポイラーショートコード [spoiler]ネタバレ内容[/spoiler]
 */
function luminous_spoiler_shortcode( $atts, $content = '' ): string {
	if ( empty( $content ) ) {
		return '';
	}

	$id         = wp_unique_id( 'node-spoiler-' );
	$content_id = $id . '-content';
	wp_enqueue_script( 'luminous-interactivity' );

	return '<span class="node-spoiler">'
		. luminous_spoiler_controls( $id, $content_id )
		. '<span class="node-spoiler__content" id="' . esc_attr( $content_id ) . '">'
		. do_shortcode( $content ) . '</span></span>';
}

/** Expose source ranges without reserializing unrelated author HTML. */
class Luminous_Spoiler_Tags extends WP_HTML_Tag_Processor {
	public function current_span(): array {
		$this->set_bookmark( 'spoiler' );
		$span = $this->bookmarks['spoiler'];
		return [ $span->start, $span->length ?? ( $span->end - $span->start ) ];
	}
}

/**
 * A link applied after the format can straddle both ends of the disclosure.
 * Move the original link inside each uninterrupted run, preserving inline
 * ancestors and their attributes. Only rewrite links that enclose a marker.
 */
function luminous_spoiler_split_links( string $html ): string {
	if ( false === stripos( $html, '<a' ) ) {
		return $html;
	}
	$tags   = new Luminous_Spoiler_Tags( $html );
	$stack  = [];
	$output = '';
	$offset = 0;
	while ( $tags->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
		$tag = $tags->get_tag();
		if ( ! $tags->is_tag_closer() ) {
			if ( ( ! $stack && 'A' !== $tag ) || WP_HTML_Processor::is_void( $tag ) ) {
				continue;
			}
			list( $start, $length ) = $tags->current_span();
			$stack[] = [
				'tag' => $tag, 'start' => $start, 'body' => $start + $length,
				'marker' => 'SPAN' === $tag && $tags->has_class( 'node-spoiler-inline' ),
				'children' => [],
			];
			continue;
		}
		if ( ! $stack ) {
			continue;
		}
		$node = array_pop( $stack );
		if ( $node['tag'] !== $tag ) {
			$stack = []; // Leave malformed author HTML to the browser.
			continue;
		}
		if ( ! $node['marker'] && ! $node['children'] ) {
			continue;
		}
		list( $close, $length ) = $tags->current_span();
		$node['close'] = $close;
		$node['end']   = $close + $length;
		if ( $stack ) {
			$stack[ count( $stack ) - 1 ]['children'][] = $node;
			continue;
		}
		$link = substr( $html, $node['start'], $node['body'] - $node['start'] );
		$copy = new WP_HTML_Tag_Processor( $link );
		$copy->next_tag();
		$copy->remove_attribute( 'id' );
		$next_link = $copy->get_updated_html();
		$wrap = static function ( string $text ) use ( &$link, $next_link ): string {
			if ( '' === $text ) {
				return '';
			}
			$result = $link . $text . '</a>';
			$link   = $next_link;
			return $result;
		};
		$output .= substr( $html, $offset, $node['start'] - $offset );
		$output .= luminous_spoiler_link_runs( $html, $node, $wrap );
		$offset  = $node['end'];
	}
	return $output . substr( $html, $offset );
}

/** Wrap runs on either side of each marked child without crossing tag boundaries. */
function luminous_spoiler_link_runs( string $html, array $node, callable $wrap ): string {
	$result = '';
	$cursor = $node['body'];
	foreach ( $node['children'] as $child ) {
		$result .= $wrap( substr( $html, $cursor, $child['start'] - $cursor ) );
		$result .= substr( $html, $child['start'], $child['body'] - $child['start'] );
		$result .= luminous_spoiler_link_runs( $html, $child, $wrap );
		$result .= substr( $html, $child['close'], $child['end'] - $child['close'] );
		$cursor  = $child['end'];
	}
	return $result . $wrap( substr( $html, $cursor, $node['close'] - $cursor ) );
}

/**
 * Expand only editor-authored format markers. Use the core HTML tokenizer so
 * comments, script text, quoted attributes and unrelated markup stay intact.
 */
function luminous_spoiler_render_formats( string $html ): string {
	if ( ! str_contains( $html, 'node-spoiler-inline' ) ) {
		return $html;
	}

	$html = luminous_spoiler_split_links( $html );
	$tags = new Luminous_Spoiler_Tags( $html );

	$output = '';
	$offset = 0;
	while ( $tags->next_tag( [ 'tag_name' => 'span', 'class_name' => 'node-spoiler-inline' ] ) ) {
		list( $start, $length ) = $tags->current_span();
		$id         = wp_unique_id( 'node-spoiler-' );
		$content_id = $tags->get_attribute( 'id' );
		$content_id = is_string( $content_id ) && '' !== $content_id ? $content_id : $id . '-content';
		$opening    = new WP_HTML_Tag_Processor( substr( $html, $start, $length ) );
		$opening->next_tag();
		$opening->set_attribute( 'id', $content_id );
		$opening->remove_class( 'node-spoiler-inline' );
		$opening->add_class( 'node-spoiler__content' );

		$output .= substr( $html, $offset, $start - $offset );
		$output .= luminous_spoiler_controls( $id, $content_id ) . $opening->get_updated_html();
		$offset  = $start + $length;
	}

	if ( 0 === $offset ) {
		return $html;
	}

	wp_enqueue_script( 'luminous-interactivity' );
	return $output . substr( $html, $offset );
}

/**
 * Remove concealed spoiler text and its show/hide labels from generated text.
 * The article body keeps the controls; excerpts, feeds, cards, search and SEO do not.
 */
function luminous_strip_spoiler_disclosure( string $html ): string {
	if ( '' === $html || ( ! str_contains( $html, 'spoiler' ) && ! str_contains( $html, '[spoiler' ) ) ) {
		return $html;
	}

	$previous = null;
	while ( $previous !== $html ) {
		$previous = $html;
		$html     = preg_replace(
			'/(?<!\[)\[spoiler\b[^\[\]]*\](?:(?!\[\/?spoiler\b).)*\[\/spoiler\]/s',
			'',
			$html
		) ?? $html;
	}

	$html = luminous_strip_spoiler_blocks( $html );
	return luminous_strip_spoiler_elements( $html );
}

function luminous_strip_spoiler_blocks( string $html ): string {
	$open  = '<!-- wp:node/spoiler';
	$close = '<!-- /wp:node/spoiler';
	$end   = '-->';
	$stack = array();
	$cuts  = array();
	$at    = 0;
	$length = strlen( $html );

	while ( $at < $length ) {
		$next_open  = strpos( $html, $open, $at );
		$next_close = strpos( $html, $close, $at );
		if ( false === $next_open && false === $next_close ) {
			break;
		}
		if ( false !== $next_open && ( false === $next_close || $next_open < $next_close ) ) {
			$stack[] = $next_open;
			$token   = strpos( $html, $end, $next_open );
			$at      = false === $token ? $next_open + strlen( $open ) : $token + strlen( $end );
			continue;
		}
		$token = strpos( $html, $end, (int) $next_close );
		$cut   = false === $token ? $length : $token + strlen( $end );
		if ( $stack ) {
			$start = array_pop( $stack );
			if ( ! $stack ) {
				$cuts[] = array( $start, $cut );
			}
		}
		$at = $cut;
	}

	foreach ( array_reverse( $cuts ) as $cut ) {
		$html = substr( $html, 0, $cut[0] ) . substr( $html, $cut[1] );
	}

	return $html;
}

function luminous_strip_spoiler_elements( string $html ): string {
	if ( ! str_contains( $html, 'node-spoiler' ) && ! str_contains( $html, 'wp-block-node-spoiler' ) ) {
		return $html;
	}

	$tags  = new Luminous_Spoiler_Tags( $html );
	$stack = array();
	$cuts  = array();

	while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
		$tag    = $tags->get_tag();
		$closer = $tags->is_tag_closer();
		if ( ! $closer && 'INPUT' === $tag && $tags->has_class( 'node-spoiler-toggle' ) ) {
			list( $start, $length ) = $tags->current_span();
			$cuts[] = array( $start, $start + $length );
			continue;
		}

		$root = ! $closer && (
			( 'DETAILS' === $tag && $tags->has_class( 'wp-block-node-spoiler' ) )
			|| ( in_array( $tag, array( 'SPAN', 'LABEL' ), true ) && (
				$tags->has_class( 'node-spoiler' )
				|| $tags->has_class( 'node-spoiler-inline' )
				|| $tags->has_class( 'node-spoiler__content' )
				|| $tags->has_class( 'node-spoiler-label' )
			) )
		);

		if ( $root ) {
			list( $start, $length ) = $tags->current_span();
			$stack[] = array(
				'tag'   => $tag,
				'start' => $start,
				'depth' => 0,
			);
			continue;
		}

		if ( ! $stack || $stack[ count( $stack ) - 1 ]['tag'] !== $tag ) {
			continue;
		}

		$frame = &$stack[ count( $stack ) - 1 ];
		if ( ! $closer ) {
			$frame['depth']++;
			continue;
		}
		if ( $frame['depth'] > 0 ) {
			$frame['depth']--;
			continue;
		}
		list( $close, $length ) = $tags->current_span();
		$cuts[] = array( $frame['start'], $close + $length );
		array_pop( $stack );
		unset( $frame );
	}

	if ( ! $cuts ) {
		return $html;
	}

	usort( $cuts, static function ( array $left, array $right ): int {
		return $left[0] <=> $right[0] ?: $right[1] <=> $left[1];
	} );
	$outer = array();
	foreach ( $cuts as $cut ) {
		foreach ( $outer as $done ) {
			if ( $cut[0] >= $done[0] && $cut[1] <= $done[1] ) {
				continue 2;
			}
		}
		$outer[] = $cut;
	}
	foreach ( array_reverse( $outer ) as $cut ) {
		$html = substr( $html, 0, $cut[0] ) . substr( $html, $cut[1] );
	}

	return $html;
}

function luminous_strip_spoilers_from_generated_content( string $content ): string {
	if ( ! doing_filter( 'get_the_excerpt' ) && ! doing_filter( 'the_excerpt' ) ) {
		return $content;
	}
	return luminous_strip_spoiler_disclosure( $content );
}
add_filter( 'the_content', 'luminous_strip_spoilers_from_generated_content', 8 );

function luminous_strip_spoilers_from_feed( string $content, string $feed_type ): string {
	unset( $feed_type );
	$post = get_post();
	if ( $post instanceof WP_Post && function_exists( 'luminous_article_has_spoiler' ) && luminous_article_has_spoiler( $post->ID ) ) {
		return $content;
	}
	return luminous_strip_spoiler_disclosure( $content );
}
add_filter( 'the_content_feed', 'luminous_strip_spoilers_from_feed', 20, 2 );
