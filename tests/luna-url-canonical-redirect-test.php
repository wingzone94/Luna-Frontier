<?php
/** URL identity across WordPress, signed cards, head metadata, and legacy redirects. */
class Luna_URL_Canonical_Redirect_Test extends WP_UnitTestCase {
	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	private function head(): string {
		ob_start();
		do_action( 'wp_head' );
		return (string) ob_get_clean();
	}

	private function assert_card_links( string $url, string $html ): void {
		$tags = new WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $tags->next_tag( array( 'class_name' => 'm3-blogcard__overlay' ) ) );
		$this->assertSame( $url, $tags->get_attribute( 'href' ) );
		foreach ( array( 'copy', 'share' ) as $action ) {
			$this->assertTrue( $tags->next_tag( array( 'class_name' => 'm3-blogcard__action--' . $action ) ) );
			$this->assertSame( $url, $tags->get_attribute( 'data-url' ) );
		}
	}

	public function test_signed_oembed_slots_repair_without_persisting_or_fetching(): void {
		$id = self::factory()->post->create();
		$short = home_url( '/?p=' . $id . '&utm_source=a%26b&utm_term=x%2By#read' );
		$url = get_permalink( $id ) . '?utm_source=a%26b&utm_term=x%2By#read';
		$ogp = node_blogcard_internal_ogp( $short );
		unset( $ogp['post_id'], $ogp['canonical_url'] ); // Shape stored before this fix.
		$slot = node_blogcard_defer( node_blogcard_markup( $ogp, $short ) );
		$source = self::factory()->post->create();
		update_post_meta( $source, '_oembed_url_test', $slot );
		$http = function () { $this->fail( 'Internal card issued an HTTP request' ); };
		add_filter( 'pre_http_request', $http );
		try {
			for ( $i = 0; $i < 2; ++$i ) {
				$this->assert_card_links( $url, node_blogcard_hydrate( get_post_meta( $source, '_oembed_url_test', true ) ) );
				$this->assert_card_links( $url, node_render_blogcard( $short ) );
			}
			$this->assertSame( $slot, get_post_meta( $source, '_oembed_url_test', true ) );
			wp_update_post( array( 'ID' => $id, 'post_password' => 'blocked' ) );
			$this->assertSame( '', node_blogcard_hydrate( $slot ) );
		} finally {
			remove_filter( 'pre_http_request', $http );
		}
	}

	public function test_link_destinations_keep_content_and_comment_pages(): void {
		$id = self::factory()->post->create( array( 'post_content' => 'one<!--nextpage-->two' ) );
		$base = get_permalink( $id );
		foreach ( array( '2/#part', 'comment-page-2/#comments', '?cpage=2#comments' ) as $suffix ) {
			$this->assert_card_links( $base . $suffix, node_render_blogcard( $base . $suffix ) );
		}
		$this->assert_card_links( $base . '?page=2#part', node_render_blogcard( home_url( '/?p=' . $id . '&page=2#part' ) ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assert_card_links( get_permalink( $page ), node_render_blogcard( home_url( '/?page_id=' . $page ) ) );
		$this->set_permalink_structure( '' );
		$url = get_permalink( $page ) . '&utm_source=email#intro';
		$this->assert_card_links( $url, node_blogcard_hydrate( node_pre_oembed_internal_result( null, $url, array() ) ) );
	}

	public function test_endpoint_cards_strip_preview_arguments_and_canonicalize_the_origin(): void {
		$id = self::factory()->post->create( array( 'post_content' => 'one<!--nextpage-->two' ) );
		$base = get_permalink( $id );
		$args = '?p=' . $id . '&preview=true&preview_id=' . $id . '&preview_nonce=old&utm_source=a%26b#part';
		foreach ( array( '2/', 'comment-page-2/', 'embed/' ) as $suffix ) {
			$raw = set_url_scheme( $base, 'https' ) . $suffix . $args;
			$expected = $base . $suffix . '?utm_source=a%26b#part';
			$this->assert_card_links( $expected, node_render_blogcard( $raw ) );
			$ogp = node_blogcard_internal_ogp( $raw );
			unset( $ogp['post_id'], $ogp['canonical_url'] );
			$this->assert_card_links( $expected, node_blogcard_hydrate( node_blogcard_defer( node_blogcard_markup( $ogp, $raw ) ) ) );
		}
		$this->assert_card_links( $base . '?utm_source=a%26b#part', node_render_blogcard( $base . 'obsolete/' . $args ) );
		$this->set_permalink_structure( '' );
		$this->assert_card_links( get_permalink( $id ) . '&utm_source=a%26b#part', node_render_blogcard( home_url( '/index.php' ) . $args ) );
	}

	public function test_unassigned_front_page_does_not_use_the_global_post_permalink(): void {
		self::factory()->post->create();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( is_home() );
		$this->assertNotEmpty( $GLOBALS['post'] );
		$html = $this->head();
		$this->assertStringContainsString( 'rel="canonical" href="' . home_url( '/' ) . '"', $html );
		$this->assertStringContainsString( 'property="og:url" content="' . home_url( '/' ) . '"', $html );
	}

	public function test_destination_query_and_fragment_win(): void {
		$target = home_url( '/?p=123&source=original#part' );
		$this->assertSame(
			home_url( '/?p=123&source=original&utm_source=a%2Fb&utm_term=x+y&utm_term=z#part' ),
			node_404_redirect_preserve_query( $target, '/obsolete/?p=1&page.id=3&%70%5B%5D=9&paged=99&source=other&utm_source=a%2Fb&utm_term=x+y&utm_term=z#ignored' )
		);
	}

	public function test_plain_spotlight_redirect_and_cli_query_fallback(): void {
		$this->set_permalink_structure( '' );
		$base = node_custom_archive_base_url( 'spotlight' );
		$this->assertSame( home_url( '/?node_spotlight=1' ), $base );
		$wp = $GLOBALS['wp'];
		try {
			unset( $GLOBALS['wp'] );
			$this->assertSame( $base . '&utm_source=x', node_404_redirect_preserve_query( $base, '/?cat=7&node_spotlight=0&utm_source=x' ) );
		} finally {
			$GLOBALS['wp'] = $wp;
		}
	}

	public function test_meta_description_uses_the_queried_article(): void {
		$id = self::factory()->post->create( array( 'post_excerpt' => 'Queried article description' ) );
		$other = self::factory()->post->create( array( 'post_excerpt' => 'Secondary query excerpt' ) );
		$this->go_to( get_permalink( $id ) );
		$original = $GLOBALS['post'];
		try {
			$GLOBALS['post'] = get_post( $other );
			ob_start();
			node_seo_meta_description();
			$meta = ob_get_clean();
			$this->assertStringContainsString( 'Queried article description', $meta );
			$this->assertStringNotContainsString( 'Secondary query excerpt', $meta );
		} finally {
			$GLOBALS['post'] = $original;
		}
	}

	public function test_failed_or_unsupported_redirect_falls_through(): void {
		$method = $_SERVER['REQUEST_METHOD'] ?? null;
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		$this->go_to( '/headlines/' );
		$calls = 0;
		$cancel = static function () use ( &$calls ) { ++$calls; return false; };
		add_filter( 'wp_redirect', $cancel );
		try {
			foreach ( array( 'POST', 'PUT', 'PATCH', 'DELETE' ) as $verb ) {
				$_SERVER['REQUEST_METHOD'] = $verb;
				node_redirect_legacy_headlines_url();
				node_handle_404_redirect();
				node_redirect_spotlight_category_archive();
			}
			$this->assertSame( 0, $calls );
			foreach ( array( 'GET', 'HEAD' ) as $verb ) {
				$_SERVER['REQUEST_METHOD'] = $verb;
				node_redirect_legacy_headlines_url();
			}
			$this->assertSame( 2, $calls );
			unset( $_SERVER['REQUEST_METHOD'] );
			$this->assertTrue( node_can_redirect_request() );
		} finally {
			remove_filter( 'wp_redirect', $cancel );
			$_SERVER['REQUEST_URI'] = $uri;
			if ( null !== $method ) {
				$_SERVER['REQUEST_METHOD'] = $method;
			} else {
				unset( $_SERVER['REQUEST_METHOD'] );
			}
		}
	}

	public function test_core_and_metadata_agree_on_split_article(): void {
		$id = self::factory()->post->create( array( 'post_content' => 'one<!--nextpage-->second section' ) );
		update_post_meta( $id, '_node_ogp_image_url', home_url( '/image.png' ) );
		$url = get_permalink( $id ) . '2/';
		$this->go_to( $url . '?native=1&utm_source=x' );
		$html = $this->head();
		$this->assertSame( 1, substr_count( $html, 'rel="canonical"' ) );
		$this->assertStringContainsString( 'rel="canonical" href="' . $url . '"', $html );
		$this->assertStringContainsString( 'property="og:url" content="' . $url . '"', $html );
		$this->assertStringContainsString( '"@id":"' . $url . '"', $html );
		$this->assertStringContainsString( 'second section', $html );
	}

	public function test_home_and_posts_page_use_configured_pagination(): void {
		global $wp_rewrite;
		$old_base = $wp_rewrite->pagination_base;
		$wp_rewrite->pagination_base = 'section';
		$this->set_permalink_structure( '/%postname%' );
		update_option( 'home', home_url( '/subdir' ) );
		try {
			$this->go_to( home_url( '/?p=0&utm_source=x' ) );
			$this->assertSame( home_url( '/' ), node_indexing_listing_url() );
			set_query_var( 'paged', 2 );
			$this->assertSame( home_url( '/section/2' ), node_indexing_listing_url() );
			$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
			$front = self::factory()->post->create( array( 'post_type' => 'page' ) );
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $front );
			update_option( 'page_for_posts', $page );
			$this->go_to( get_permalink( $page ) );
			set_query_var( 'paged', 2 );
			$this->assertSame( get_permalink( $page ) . '/section/2', node_indexing_listing_url() );
			$this->set_permalink_structure( '' );
			$this->go_to( get_permalink( $page ) );
			set_query_var( 'paged', 2 );
			$this->assertSame( get_permalink( $page ) . '&paged=2', node_indexing_listing_url() );
			$this->go_to( home_url( '/' ) );
			$this->assertSame( 1, substr_count( $this->head(), 'rel="canonical"' ) );
		} finally {
			$wp_rewrite->pagination_base = $old_base;
		}
	}

	public function test_only_parent_spotlight_skips_the_intermediate_page(): void {
		get_taxonomy( 'category' )->add_rewrite_rules();
		flush_rewrite_rules( false );
		$parent = self::factory()->category->create( array( 'slug' => 'spotlight' ) );
		$child  = self::factory()->category->create( array( 'slug' => 'series-child', 'parent' => $parent ) );
		self::factory()->post->create( array( 'post_category' => array( $parent, $child ) ) );
		foreach ( array( $parent, $child ) as $category ) {
			$base = get_category_link( $category );
			$this->go_to( $base . 'page/99/?utm_source=x' );
			$this->assertTrue( is_404() );
			$expected = $parent === $category ? node_get_spotlight_url() : $base;
			$this->assertSame( $expected . '?utm_source=x', node_resolve_404_redirect_target( $GLOBALS['wp_query'], $_SERVER['REQUEST_URI'] ) );
		}
	}

	public function test_unpublished_and_protected_views_do_not_emit_private_metadata(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'draft', 'private', 'publish' ) as $status ) {
			$id = self::factory()->post->create( array(
				'post_status' => $status, 'post_password' => 'publish' === $status ? 'locked' : '',
				'post_excerpt' => 'private excerpt', 'post_content' => 'private text<!--nextpage-->secret',
			) );
			update_post_meta( $id, '_node_ogp_image_url', home_url( '/image.png' ) );
			$this->go_to( home_url( '/?p=' . $id . ( 'draft' === $status ? '&preview=true' : '' ) ) );
			$this->assertTrue( is_singular( 'post' ) );
			$this->assertTrue( node_seo_is_private_view() );
			ob_start();
			node_seo_json_ld();
			node_seo_meta_description();
			\Node\SEO\Tools\Share\Meta_Output::instance()->inject_ogp_tags();
			$this->assertSame( '', ob_get_clean() );
		}
	}

	public function test_redirect_ignores_foreign_destinations_and_self_redirects(): void {
		$calls = 0;
		$unexpected = static function () use ( &$calls ) { ++$calls; return false; };
		add_filter( 'wp_redirect', $unexpected );
		try {
			node_send_local_redirect( 'https://example.invalid/spotlight/', '/old/' );
			node_send_local_redirect( '//example.invalid/spotlight/', '/old/' );
			node_send_local_redirect( home_url( '/spotlight/?utm_source=x' ), '/spotlight/?utm_source=x' );
			$this->assertSame( 0, $calls );
		} finally {
			remove_filter( 'wp_redirect', $unexpected );
		}
	}

	public function test_nested_provider_buffer_preserves_noindex_images_and_fallback_output(): void {
		$this->go_to( home_url( '/' ) );
		$level = ob_get_level();
		$open_buffer = static function () {
			echo '<meta name="robots" content="follow, NOINDEX">';
			ob_start();
			echo '<meta property="og:image" content="https://example.org/provider.jpg">';
			echo '<meta name="twitter:image:src" content="https://example.org/social.jpg">';
		};
		add_filter( 'node_has_external_seo_plugin', '__return_true' );
		add_action( 'wp_head', $open_buffer, 7 );
		try {
			$this->assertTrue( node_has_external_seo_plugin() );
			ob_start();
			node_indexing_render_canonical();
			$this->assertSame( '', ob_get_clean() );
			ob_start();
			do_action( 'wp_head' );
			// The provider, not Luna, owns this innermost buffer and flushes it later.
			ob_end_flush();
			\Node\SEO\Tools\Share\External_Head::close_observer();
			$html = ob_get_clean();
			$this->assertSame( $level, ob_get_level() );
			$this->assertStringNotContainsString( 'rel="canonical"', $html );
			$this->assertStringNotContainsString( 'property="og:image:', $html );
			$this->assertStringNotContainsString( 'name="twitter:image:alt"', $html );
			$this->assertSame( 1, substr_count( $html, 'property="og:image"' ) );
			$this->assertSame( 1, substr_count( $html, 'name="twitter:image:src"' ) );
			$this->assertSame( 1, substr_count( $html, 'property="og:url"' ) );
			$this->assertSame( 1, substr_count( $html, '"@type":"WebSite"' ) );
		} finally {
			remove_action( 'wp_head', $open_buffer, 7 );
			remove_filter( 'node_has_external_seo_plugin', '__return_true' );
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	public function test_provider_output_and_disabled_modules_can_coexist(): void {
		$this->go_to( home_url( '/' ) );
		$provider = static function () {
			echo '<link rel="canonical" href="https://example.org/provider/">';
			echo '<meta name="description" content="provider">';
			echo '<meta property="og:title" content="provider title">';
			echo '<script type="application/ld+json">{"@graph":[{"@type":"BreadcrumbList"}]}</script>';
		};
		add_filter( 'node_has_external_seo_plugin', '__return_true' );
		add_action( 'wp_head', $provider, 999 );
		try {
			$html = $this->head();
			$this->assertSame( 1, substr_count( $html, 'rel="canonical"' ) );
			$this->assertSame( 1, substr_count( $html, 'name="description"' ) );
			$this->assertSame( 1, substr_count( $html, 'property="og:title"' ) );
			$this->assertStringContainsString( 'property="og:url" content="https://example.org/provider/"', $html );
			$this->assertSame( 1, substr_count( $html, '"@type":"WebSite"' ) );
			$this->assertSame( 1, substr_count( $html, 'property="og:url"' ) );
		} finally {
			remove_action( 'wp_head', $provider, 999 );
			remove_filter( 'node_has_external_seo_plugin', '__return_true' );
		}
	}
}
