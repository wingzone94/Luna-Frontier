<?php
/** Regression coverage for legacy post_content, using the WordPress shortcode parser. */
class Luna_Spoiler_Test extends WP_UnitTestCase {
	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__ ) . '/plugins-embedded/luminous-interactivity/includes/spoiler.php';
		add_shortcode( 'spoiler', 'luminous_spoiler_shortcode' );
	}

	public function test_empty_and_zero_match_legacy_output(): void {
		$this->assertSame( '', do_shortcode( '[spoiler][/spoiler]' ) );
		$this->assertSame( '', do_shortcode( '[spoiler]0[/spoiler]' ) );
	}

	public function test_attributes_are_ignored_and_inner_shortcodes_render(): void {
		add_shortcode( 'preview_note', static fn() => '<em>nested handler</em>' );
		$output = do_shortcode( '[spoiler title="discard-me"]Before [preview_note] after[/spoiler]' );
		$this->assertStringNotContainsString( 'discard-me', $output );
		$this->assertStringContainsString( 'Before <em>nested handler</em> after', $output );
	}

	public function test_same_tag_nesting_retains_wordpress_parser_behavior(): void {
		$output = do_shortcode( '[spoiler]A[spoiler]B[/spoiler]C[/spoiler]' );
		$this->assertStringContainsString( 'AB', wp_strip_all_tags( $output ) );
		$this->assertStringEndsWith( 'C[/spoiler]', trim( $output ) );
	}

	public function test_render_formats_preserves_surrounding_markup_and_link(): void {
		$html   = '<p>Before <span data-hint="x > y" class="other node-spoiler-inline"><a href="#answer"><b>answer</b></a></span> after</p>';
		$result = luminous_spoiler_render_formats( $html );
		$this->assertStringStartsWith( '<p>Before <input', $result );
		$this->assertStringEndsWith( '<a href="#answer"><b>answer</b></a></span> after</p>', $result );
		$this->assertStringContainsString( 'other', $result );
		$this->assertSame( $result, luminous_spoiler_render_formats( $result ) );
		$comment = '<!--' . $html . '-->';
		$this->assertSame( $comment, luminous_spoiler_render_formats( $comment ) );
	}

	public function test_link_applied_across_a_formatted_range(): void {
		$html = '<p><a id="jump" href="#answer"><em>prefix <span class="node-spoiler-inline"><b>secret</b></span> suffix</em></a></p>';
		$split = luminous_spoiler_split_links( $html );
		// The WP tokenizer may retain whitespace from the removed duplicate id.
		$split = preg_replace( '/<a\s+href=/', '<a href=', $split );
		$this->assertSame(
			'<p><em><a id="jump" href="#answer">prefix </a><span class="node-spoiler-inline"><a href="#answer"><b>secret</b></a></span><a href="#answer"> suffix</a></em></p>',
			$split
		);
		$this->assertStringContainsString( 'prefix </a><input', luminous_spoiler_render_formats( $html ) );
	}
	public function test_private_headings_are_not_exported_without_shifting_public_anchors(): void {
		require_once dirname( __DIR__ ) . '/inc/toc-engine.php';
		$content = '<h2>Public A</h2>'
			. '<details class="wp-block-node-spoiler"><summary>Warning</summary><div>'
			. '<h2>SPOILER_HEADING_TEST</h2><details><summary>Nested</summary><h3>Second Hidden</h3></details>'
			. '<h3>Third Hidden</h3></div></details>'
			. '<details><summary>Ordinary disclosure</summary><h2>Public Details</h2></details>'
			. '<h3>Public title with <span class="node-spoiler-inline">TOP_SECRET</span></h3>'
			. '<h2>Public B</h2>';
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );
		$this->go_to( get_permalink( $post_id ) );
		$GLOBALS['post'] = get_post( $post_id );
		$this->assertSame( array( 'Public A', 'Public Details', 'Public title with', 'Public B' ), array_column( node_get_article_toc_items( $post_id ), 'text' ) );
		$this->assertSame( array( '#public-a', '#public-details', '#public-title-with', '#public-b' ), array_column( node_get_article_toc_export_items( $post_id ), 'href' ) );
		$rendered = node_add_heading_ids( $content );
		foreach ( array( 'public-a' => 'Public A', 'public-details' => 'Public Details', 'public-b' => 'Public B' ) as $id => $title ) {
			$this->assertStringContainsString( '<h2 id="' . $id . '">' . $title . '</h2>', $rendered );
		}
		$this->assertStringContainsString( '<h3 id="public-title-with">Public title with <span class="node-spoiler-inline">TOP_SECRET</span></h3>', $rendered );
		$this->assertDoesNotMatchRegularExpression( '/id="[^"]*(spoiler_heading_test|top_secret|second-hidden|third-hidden|ネタバレ)/i', $rendered );
		$this->assertStringNotContainsString( 'data-node-toc-spoiler', $rendered );
	}

	public function test_shortcode_headings_keep_surrounding_public_ids_unique(): void {
		require_once dirname( __DIR__ ) . '/inc/toc-engine.php';
		$content = '<h2>Before</h2>'
			. '<h2>[spoiler]WHOLE_SHORTCODE_HEADING[/spoiler]</h2>'
			. '[spoiler]<h2>INNER_SHORTCODE_HEADING</h2>[/spoiler]'
			. '<h2>After <span class="node-spoiler-inline">INLINE_HEADING_SECRET</span></h2>';
		$post_id = self::factory()->post->create( array( 'post_content' => $content, 'post_status' => 'publish' ) );
		$this->go_to( get_permalink( $post_id ) );
		$items = node_get_article_toc_items( $post_id );
		$this->assertSame( array( 'Before', 'After' ), array_column( $items, 'text' ) );
		$this->assertSame( array( 'before', 'after' ), array_column( $items, 'id' ) );
		$rendered = apply_filters( 'the_content', $content );
		$this->assertStringContainsString( 'id="before"', $rendered );
		$this->assertStringContainsString( 'id="after"', $rendered );
		$this->assertStringNotContainsString( 'id="whole-shortcode-heading"', $rendered );
		$this->assertStringNotContainsString( 'id="inner-shortcode-heading"', $rendered );
		$this->assertStringNotContainsString( 'id="inline-heading-secret"', $rendered );
		$this->assertDoesNotMatchRegularExpression( '/id="[^"]*(whole_shortcode_heading|inner_shortcode_heading|inline_heading_secret|ネタバレを表示|ネタバレを隠す)/i', $rendered );
		$this->assertSame( array(), node_get_article_toc_items( self::factory()->post->create( array(
			'post_content' => '<h2>[spoiler]ONLY_HIDDEN[/spoiler]</h2>[spoiler]<h2>ALSO_HIDDEN</h2>[/spoiler]',
		) ) ) );
	}

}
