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
