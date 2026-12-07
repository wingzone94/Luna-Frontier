<?php
/** RC regressions at provider, delayed notification and cached-card boundaries. */
class Luna_Carbon_RC_Test extends WP_Ajax_UnitTestCase {
	private function fixture(): string {
		return 'PUBLIC_BODY [spoiler]HIDDEN_SHORT[/spoiler] <span class="node-spoiler-inline">HIDDEN_INLINE</span>'
			. '<!-- wp:node/spoiler --><p>HIDDEN_BLOCK</p><!-- /wp:node/spoiler -->'
			. '<!-- wp:image {"lunaSpoiler":true} --><figure><figcaption>HIDDEN_IMAGE</figcaption></figure><!-- /wp:image -->'
			. '<!-- wp:image --><figure><figcaption>PUBLIC_IMAGE</figcaption></figure><!-- /wp:image -->'
			. '<!-- wp:luna-frontier/swipe-gallery {"images":[{"caption":"PUBLIC_SLIDE"},{"spoiler":true,"caption":"HIDDEN_SLIDE"}]} /-->'
			. '<!-- wp:luna-frontier/swipe-gallery {"gallerySpoiler":true,"images":[{"caption":"HIDDEN_GALLERY"}]} /-->';
	}

	public function test_long_nested_shortcode_and_standalone_copies(): void {
		$raw = 'visible [spoiler]' . str_repeat( 'hidden ', 20000 ) . '[spoiler]nested[/spoiler][/spoiler] tail';
		$this->assertSame( 'visible   tail', Luna_Public_Text::from_raw( $raw ) );
		$root = dirname( __DIR__ );
		foreach ( array( 'node-ai-tools', 'node-connect' ) as $slug ) {
			$this->assertFileEquals( $root . '/inc/class-luna-public-text.php', $root . '/plugins-embedded/' . $slug . '/includes/class-luna-public-text.php' );
		}
	}

	public static function modes(): array {
		return array( array( true, true ), array( true, false ), array( false, true ), array( false, false ) );
	}

	/** @dataProvider modes */
	public function test_provider_input( bool $manual, bool $warning ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = self::factory()->post->create( array( 'post_excerpt' => '', 'post_content' => $this->fixture(), 'post_status' => 'publish' ) );
		update_post_meta( $id, '_luminous_article_spoiler', $warning );
		update_option( 'node_ai_provider', 'gemini' );
		update_option( 'node_ai_gemini_model', 'gemini-2.5-flash' );
		update_option( 'node_ai_gemini_api_key', 'mock-only' );
		$request = '';
		$mock = static function ( $pre, $args, $url ) use ( &$request ) {
			if ( ! str_contains( $url, ':generateContent' ) ) {
				return new WP_Error( 'offline', 'Unrelated HTTP disabled' );
			}
			if ( ! empty( $args['body'] ) ) {
				$request = $args['body'];
			}
			return array( 'headers' => array(), 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
				'candidates' => array( array( 'content' => array( 'parts' => array( array( 'text' => '{"summary":"SAFE_RESULT"}' ) ) ) ) ),
			) ) );
		};
		add_filter( 'pre_http_request', $mock, 99, 3 );
		try {
			if ( $manual ) {
				$_POST = array( 'post_id' => $id, 'nonce' => wp_create_nonce( 'node_ai_generate_action' ) );
				try {
					$this->_handleAjax( 'node_generate_ai_summary' );
				} catch ( WPAjaxDieContinueException $e ) {
					// Inspect the captured provider request below.
				}
			} else {
				do_action( 'node_ai_auto_generate_summary', $id );
			}
		} finally {
			remove_filter( 'pre_http_request', $mock, 99 );
		}
		$this->assertStringNotContainsString( 'HIDDEN_', $request );
		foreach ( array( 'PUBLIC_BODY', 'PUBLIC_IMAGE', 'PUBLIC_SLIDE' ) as $visible ) {
			$this->assertStringContainsString( $visible, $request );
		}
		$this->assertSame( 'SAFE_RESULT', luminous_get_ai_summary( $id ) );
		wp_update_post( array( 'ID' => $id, 'post_content' => $this->fixture() . ' changed' ) );
		$this->assertSame( '', luminous_get_ai_summary( $id ) );
		$this->assertSame( 'SAFE_RESULT', get_post_meta( $id, '_node_ai_summary', true ) );
	}

	public function test_old_summary_in_public_outputs(): void {
		$id = self::factory()->post->create( array( 'post_excerpt' => '', 'post_content' => $this->fixture() ) );
		$post = get_post( $id );
		update_post_meta( $id, '_node_ai_summary', 'HIDDEN_OLD' );
		$this->assertSame( '', luminous_get_ai_summary( $id ) );
		$this->assertStringNotContainsString( 'HIDDEN_', Node_Connect_X_Poster::render_template( '{{summary}}', $post ) );
		ob_start();
		node_render_x_rss_feed();
		$xml = (string) ob_get_clean();
		$this->assertStringContainsString( get_the_title( $id ), $xml );
		$this->assertStringNotContainsString( 'HIDDEN_OLD', $xml );
	}

	public function test_queued_excerpt(): void {
		$id = self::factory()->post->create( array( 'post_excerpt' => '', 'post_content' => $this->fixture() ) );
		$post = get_post( $id );
		$payload = Node_Connect_Event_Bus::build_post_payload( $post );
		$this->assertStringNotContainsString( 'HIDDEN_', $payload['excerpt'] );
		$this->assertStringContainsString( 'PUBLIC_SLIDE', $payload['excerpt'] );
		$payload['excerpt'] = 'HIDDEN_QUEUED';
		$event = Node_Connect_Event_Bus::EVENT_POST_PUBLISHED;
		$this->assertSame( Node_Connect_Event_Bus::build_post_payload( $post )['excerpt'], Node_Connect_Discord_Formatter::format( $event, $payload )['embeds'][0]['description'] );
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'EDITORIAL' ) );
		$this->assertSame( 'EDITORIAL', Node_Connect_Discord_Formatter::format( $event, $payload )['embeds'][0]['description'] );
	}

	public function test_cached_slot_after_partial_spoiler_added(): void {
		$id = self::factory()->post->create( array( 'post_excerpt' => '', 'post_content' => 'HIDDEN_INLINE before edit' ) );
		$slot = node_blogcard_defer( node_render_blogcard( get_permalink( $id ) ) );
		$this->assertStringContainsString( 'HIDDEN_INLINE', node_blogcard_hydrate( $slot ) );
		wp_update_post( array( 'ID' => $id, 'post_content' => $this->fixture() ) );
		$html = node_blogcard_hydrate( $slot );
		$this->assertStringContainsString( 'PUBLIC_BODY', $html );
		$this->assertStringNotContainsString( 'HIDDEN_', $html );
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'EDITORIAL' ) );
		$this->assertStringContainsString( 'EDITORIAL', node_blogcard_hydrate( $slot ) );
	}
}
