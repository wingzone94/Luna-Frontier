<?php
/**
 * Concealed spoiler text stays out of generated summaries when the article warning is off.
 */
class Luna_Spoiler_Leak_Test extends WP_UnitTestCase {
	private string $content = '';

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'block_http' ), 1 );
		add_filter( 'pre_wp_mail', '__return_true' );
		$this->content = '[spoiler]SHORTCODE_SECRET[/spoiler] '
			. '<span class="node-spoiler-inline">INLINE_SECRET</span> '
			. '<!-- wp:node/spoiler --><details class="wp-block-node-spoiler"><summary>ネタバレ</summary><div class="node-spoiler-block__content"><p>BLOCK_SECRET</p></div></details><!-- /wp:node/spoiler --> '
			. 'VisibleLead public sentence.'
			. '<!--nextpage-->PAGE2_VISIBLE [spoiler]PAGE2_SECRET[/spoiler]';
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'block_http' ), 1 );
		parent::tear_down();
	}

	public function block_http() {
		return new WP_Error( 'blocked', 'external http disabled' );
	}

	private function publish(): int {
		return self::factory()->post->create( array(
			'post_title'   => 'VisibleLead title',
			'post_status'  => 'publish',
			'post_excerpt' => '',
			'post_content' => $this->content,
		) );
	}

	private function assert_clean( string $text, string $surface ): void {
		foreach ( array( 'SHORTCODE_SECRET', 'INLINE_SECRET', 'BLOCK_SECRET', 'PAGE2_SECRET', 'ネタバレを表示', 'ネタバレを隠す' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text, $surface );
		}
	}

	public function test_paginated_description_filters_image_and_text_spoilers_together(): void {
		$this->content = '<!-- wp:paragraph --><p>PAGE_ONE_VISIBLE</p><!-- /wp:paragraph -->'
			. '<!--nextpage-->'
			. '<!-- wp:image {"lunaSpoiler":true} --><figure><img src="https://example.test/secret.png" alt=""><figcaption>IMAGE_SECRET</figcaption></figure><!-- /wp:image -->'
			. '<!-- wp:luna-frontier/swipe-gallery {"caption":"GALLERY_SECRET"} /-->'
			. '<!-- wp:node/spoiler --><details class="wp-block-node-spoiler is-style-blackout"><summary>ネタバレ</summary><div class="node-spoiler-block__content"><!-- wp:paragraph --><p>BLOCK_SECRET</p><!-- /wp:paragraph --></div></details><!-- /wp:node/spoiler -->'
			. '<!-- wp:paragraph --><p>PAGE_TWO_VISIBLE [spoiler]SHORTCODE_SECRET[/spoiler] <span class="node-spoiler-inline">INLINE_SECRET</span></p><!-- /wp:paragraph -->'
			. '<!-- wp:image --><figure><img src="https://example.test/public.png" alt=""><figcaption>PUBLIC_CAPTION</figcaption></figure><!-- /wp:image -->';
		$id = $this->publish();
		$this->go_to( get_permalink( $id ) );
		set_query_var( 'page', 2 );

		ob_start();
		node_seo_meta_description();
		$description = (string) ob_get_clean();

		$this->assertStringContainsString( 'PAGE_TWO_VISIBLE', $description );
		$this->assertStringContainsString( 'PUBLIC_CAPTION', $description );
		$this->assertStringContainsString( '全2ページ中2ページ目', $description );
		$this->assertStringNotContainsString( 'PAGE_ONE_VISIBLE', $description );
		$this->assertStringNotContainsString( 'IMAGE_SECRET', $description );
		$this->assertStringNotContainsString( 'GALLERY_SECRET', $description );
		$this->assert_clean( $description, 'combined spoilers in paginated SEO description' );

		$request = new WP_REST_Request( 'GET', '/luminous-core-engine/v1/search/results' );
		$request->set_param( 's', 'VisibleLead title' );
		$response = rest_do_request( $request );
		$this->assertFalse( $response->is_error() );
		$results = array_column( $response->get_data()['results'] ?? array(), 'excerpt', 'id' );
		$this->assertArrayHasKey( $id, $results );
		$this->assertStringContainsString( 'PAGE_TWO_VISIBLE', $results[ $id ] );
		$this->assertStringContainsString( 'PUBLIC_CAPTION', $results[ $id ] );
		$this->assertStringNotContainsString( 'IMAGE_SECRET', $results[ $id ] );
		$this->assertStringNotContainsString( 'GALLERY_SECRET', $results[ $id ] );
		$this->assert_clean( $results[ $id ], 'combined spoilers in live search' );

		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'CURATED_EXCERPT' ) );
		$results = array_column( rest_do_request( $request )->get_data()['results'] ?? array(), 'excerpt', 'id' );
		$this->assertSame( 'CURATED_EXCERPT', $results[ $id ] );

	}

	public function test_generated_surfaces_omit_concealed_text_until_a_manual_excerpt_is_set(): void {
		$id   = $this->publish();
		$post = get_post( $id );
		$this->go_to( get_permalink( $id ) );

		$excerpt = get_the_excerpt( $id );
		$this->assertStringContainsString( 'VisibleLead', $excerpt );
		$this->assert_clean( $excerpt, 'excerpt' );
		$this->assert_clean( node_get_clean_excerpt( $id ), 'home and archive excerpt' );

		$card = function_exists( 'node_render_blogcard' ) ? node_render_blogcard( get_permalink( $id ) ) : '';
		$this->assertNotSame( '', $card );
		$this->assert_clean( $card, 'internal blog card' );

		$request = new WP_REST_Request( 'GET', '/luminous-core-engine/v1/search/results' );
		$request->set_param( 's', 'BLOCK_SECRET' );
		$response = rest_do_request( $request );
		$this->assertFalse( $response->is_error() );
		$results = $response->get_data()['results'] ?? array();
		$this->assertNotEmpty( $results );
		foreach ( $results as $result ) {
			if ( (int) $result['id'] === $id ) {
				$this->assertStringContainsString( 'VisibleLead', $result['excerpt'] );
				$this->assert_clean( $result['excerpt'], 'live search' );
			}
		}

		ob_start();
		node_seo_meta_description();
		node_seo_json_ld();
		$head = (string) ob_get_clean();
		$this->assert_clean( $head, 'seo and json-ld' );
		$this->assertStringContainsString( 'VisibleLead', $head );

		$GLOBALS['page'] = 2;
		set_query_var( 'page', 2 );
		ob_start();
		node_seo_meta_description();
		node_seo_json_ld();
		$page_head = (string) ob_get_clean();
		$this->assertStringContainsString( 'PAGE2_VISIBLE', $page_head );
		$this->assert_clean( $page_head, 'paginated seo and json-ld' );
		$GLOBALS['page'] = 1;
		set_query_var( 'page', 1 );

		update_post_meta( $id, '_node_ogp_image_url', 'https://example.test/ogp.png' );
		ob_start();
		\Node\SEO\Tools\Share\Meta_Output::instance()->inject_ogp_tags();
		$social = (string) ob_get_clean();
		$this->assertStringContainsString( 'og:description', $social );
		$this->assertStringContainsString( 'twitter:description', $social );
		$this->assert_clean( $social, 'ogp and twitter' );

		$rendered = apply_filters( 'the_content', $this->content );
		$this->assertStringContainsString( 'SHORTCODE_SECRET', $rendered );
		$this->assertStringContainsString( 'ネタバレを表示', $rendered );
		$rss = apply_filters( 'the_content_feed', $rendered, 'rss2' );
		$atom = apply_filters( 'the_content_feed', $rendered, 'atom' );
		$this->assertStringContainsString( 'VisibleLead', $rss );
		$this->assert_clean( $rss, 'rss2' );
		$this->assert_clean( $atom, 'atom' );

		$payload = Node_Connect_Event_Bus::build_post_payload( $post );
		$this->assert_clean( $payload['excerpt'], 'node connect' );
		$this->assertStringContainsString( 'VisibleLead', $payload['excerpt'] );
		delete_post_meta( $id, '_node_ai_summary' );
		$x = Node_Connect_X_Poster::render_template( '{{summary}}', $post );
		$this->assert_clean( $x, 'x' );
		$this->assertStringContainsString( 'VisibleLead', $x );

		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'MANUAL_EXCERPT_TOKEN' ) );
		$post = get_post( $id );
		$this->assertSame( 'MANUAL_EXCERPT_TOKEN', get_the_excerpt( $id ) );
		$this->assertStringContainsString( 'MANUAL_EXCERPT_TOKEN', node_get_clean_excerpt( $id ) );
		$this->assertSame( 'MANUAL_EXCERPT_TOKEN', Node_Connect_Event_Bus::build_post_payload( $post )['excerpt'] );
		$this->assertSame( 'MANUAL_EXCERPT_TOKEN', Node_Connect_X_Poster::render_template( '{{summary}}', $post ) );
	}
}
