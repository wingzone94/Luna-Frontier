<?php
/** Integration tests for SPOTLIGHT 2.0 taxonomy, REST security, admin controls, redirects, SEO, and migration/rollback. */

use LuminousCore\Engine\Spotlight;
use LuminousCore\Engine\SpotlightMigration;

final class Luna_Spotlight_Taxonomy_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__ ) . '/plugins-embedded/luminous-core-engine/spotlight-migration.php';
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		flush_rewrite_rules( false );
		delete_option( Spotlight::VERSION );
		delete_option( Spotlight::PATHS );
		delete_option( SpotlightMigration::BACKUP );
		unregister_taxonomy( Spotlight::TAX );
		Spotlight::register();
	}

	public function tear_down(): void {
		delete_option( Spotlight::VERSION );
		delete_option( Spotlight::PATHS );
		delete_option( SpotlightMigration::BACKUP );
		unregister_taxonomy( Spotlight::TAX );
		Spotlight::register();
		parent::tear_down();
	}

	private function activate_spotlight_taxonomy(): void {
		update_option( Spotlight::VERSION, 1 );
		unregister_taxonomy( Spotlight::TAX );
		Spotlight::register();
		flush_rewrite_rules( false );
	}

	public function test_public_adapter_omits_drafts_retains_archives_and_orders_priority(): void {
		$this->activate_spotlight_taxonomy();
		$terms = array();
		foreach ( array( 'draft', 'published', 'archived' ) as $state ) {
			$id = self::factory()->term->create( array( 'taxonomy' => Spotlight::TAX, 'slug' => $state . '-fixture', 'name' => 'Feature ' . $state ) );
			update_term_meta( $id, Spotlight::STATE, $state );
			$terms[ $state ] = get_term( $id );
		}
		// Add a second published term with explicit priority 1; unset (0) must sort AFTER priority 1.
		$prio_id = self::factory()->term->create( array( 'taxonomy' => Spotlight::TAX, 'slug' => 'prio-first', 'name' => 'Priority First' ) );
		update_term_meta( $prio_id, Spotlight::STATE, 'published' );
		update_term_meta( $prio_id, '_luna_spotlight_priority', 1 );

		$rows = LuminousCore\Engine\get_spotlight_categories();
		$this->assertSame( 'prio-first', $rows[0]['slug'] );
		$this->assertEqualsCanonicalizing( array( 'published', 'archived', 'published' ), wp_list_pluck( $rows, 'state' ) );
		$this->assertFalse( Spotlight::public_term( $terms['draft'] ) );
		$this->assertTrue( Spotlight::public_term( $terms['archived'] ) );

		delete_option( Spotlight::VERSION );
		$this->assertFalse( Spotlight::public_term( $terms['published'] ) );
	}

	public function test_anonymous_rest_search_keeps_categories_but_excludes_editorial_terms(): void {
		wp_set_current_user( 0 );
		$args = Spotlight::search_taxonomies( array( 'taxonomy' => array( 'category', Spotlight::TAX ) ) );
		$this->assertSame( array( 'category' ), array_values( $args['taxonomy'] ) );
	}

	public function test_rest_endpoints_enforce_manage_categories_and_strip_unauthorized_post_links(): void {
		$this->activate_spotlight_taxonomy();
		$term_id = self::factory()->term->create( array( 'taxonomy' => Spotlight::TAX, 'slug' => 'secret-draft', 'name' => 'Secret Draft' ) );
		update_term_meta( $term_id, Spotlight::STATE, 'draft' );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_object_terms( $post_id, array( $term_id ), Spotlight::TAX );

		rest_get_server();
		do_action( 'rest_api_init' );

		// Anonymous -> 401
		wp_set_current_user( 0 );
		$anon_list = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Spotlight::TAX ) );
		$this->assertSame( 401, $anon_list->get_status() );
		$anon_item = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Spotlight::TAX . '/' . $term_id ) );
		$this->assertSame( 401, $anon_item->get_status() );

		// Anonymous post response must omit both field and wp:term link for luna_spotlight.
		$anon_post = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) );
		$this->assertSame( 200, $anon_post->get_status() );
		$this->assertArrayNotHasKey( Spotlight::TAX, $anon_post->get_data() );
		$term_links = $anon_post->get_links()['https://api.w.org/term'] ?? array();
		foreach ( $term_links as $link ) {
			$this->assertNotSame( Spotlight::TAX, $link['attributes']['taxonomy'] ?? '' );
		}

		// Author (lacks manage_categories) -> 403
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author_id );
		$author_list = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Spotlight::TAX ) );
		$this->assertSame( 403, $author_list->get_status() );

		// Editor (has manage_categories) -> 200
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$editor_list = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Spotlight::TAX ) );
		$this->assertSame( 200, $editor_list->get_status() );
		$this->assertContains( $term_id, wp_list_pluck( $editor_list->get_data(), 'id' ) );
	}

	public function test_admin_save_validates_nonce_capability_and_references(): void {
		$this->activate_spotlight_taxonomy();
		$term_id    = self::factory()->term->create( array( 'taxonomy' => Spotlight::TAX, 'slug' => 'admin-check' ) );
		$member_id  = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Member Post' ) );
		$other_id   = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Other Post' ) );
		$draft_id   = self::factory()->post->create( array( 'post_status' => 'draft', 'post_title' => 'Draft Post' ) );
		$library_id = self::factory()->post->create( array( 'post_type' => 'node_library', 'post_status' => 'publish', 'post_title' => 'Library Work' ) );
		wp_set_object_terms( $member_id, array( $term_id ), Spotlight::TAX );
		wp_set_object_terms( $draft_id, array( $term_id ), Spotlight::TAX );

		// Author cannot save even with a valid nonce.
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author_id );
		$_POST = array(
			'luna_spotlight_nonce' => wp_create_nonce( 'luna_spotlight_settings' ),
			'spotlight_state'      => 'published',
			'spotlight_priority'   => '2',
		);
		Spotlight::save( $term_id );
		$this->assertSame( 'draft', (string) get_term_meta( $term_id, Spotlight::STATE, true ) );

		// Editor with invalid nonce cannot save.
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$_POST['luna_spotlight_nonce'] = 'invalid';
		Spotlight::save( $term_id );
		$this->assertSame( 'draft', (string) get_term_meta( $term_id, Spotlight::STATE, true ) );

		// Editor with valid nonce: rejects non-member main, accepts valid library & sanitized color/icon.
		$_POST = array(
			'luna_spotlight_nonce' => wp_create_nonce( 'luna_spotlight_settings' ),
			'spotlight_state'      => 'published',
			'spotlight_icon'       => 'auto_awesome',
			'spotlight_color'      => '#9e3f84',
			'spotlight_priority'   => '3',
			'spotlight_main'       => (string) $other_id,
			'spotlight_library'    => (string) $library_id,
			'spotlight_featured'   => '1',
		);
		Spotlight::save( $term_id );
		$this->assertSame( 'published', get_term_meta( $term_id, Spotlight::STATE, true ) );
		$this->assertSame( 'auto_awesome', get_term_meta( $term_id, '_luna_spotlight_icon', true ) );
		$this->assertSame( '#9e3f84', get_term_meta( $term_id, '_m3_color', true ) );
		$this->assertSame( 0, Spotlight::main_post_id( $term_id ) );
		$this->assertSame( $library_id, Spotlight::library_post_id( $term_id ) );

		// Rejects draft main post even if it belongs to term; accepts published member post.
		$_POST['spotlight_main'] = (string) $draft_id;
		Spotlight::save( $term_id );
		$this->assertSame( 0, Spotlight::main_post_id( $term_id ) );

		$_POST['spotlight_main'] = (string) $member_id;
		Spotlight::save( $term_id );
		$this->assertSame( $member_id, Spotlight::main_post_id( $term_id ) );

		// If main post is later trashed, helper gracefully returns 0.
		wp_trash_post( $member_id );
		$this->assertSame( 0, Spotlight::main_post_id( $term_id ) );

		// Add form renders <div class="form-field"> (not <table>), edit form renders <tr class="form-field">.
		ob_start();
		Spotlight::fields( Spotlight::TAX );
		$add_html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div class="form-field">', $add_html );
		$this->assertStringNotContainsString( '<table class="form-table">', $add_html );

		ob_start();
		Spotlight::fields( get_term( $term_id, Spotlight::TAX ) );
		$edit_html = (string) ob_get_clean();
		$this->assertStringContainsString( '<tr class="form-field">', $edit_html );
		$_POST = array();
	}

	public function test_blocks_legacy_category_creation_and_reparenting_when_active(): void {
		$root_id    = self::factory()->category->create( array( 'slug' => 'spotlight', 'name' => 'SPOTLIGHT' ) );
		$regular_id = self::factory()->category->create( array( 'slug' => 'news', 'name' => 'News' ) );
		$this->activate_spotlight_taxonomy();

		$inserted = wp_insert_term( 'New Legacy', 'category', array( 'parent' => $root_id ) );
		$this->assertWPError( $inserted );
		$this->assertSame( 'luna_spotlight_category', $inserted->get_error_code() );

		// Reparenting an existing category under spotlight must be blocked (parent remains 0).
		wp_update_term( $regular_id, 'category', array( 'parent' => $root_id ) );
		$updated = get_term( $regular_id, 'category' );
		$this->assertSame( 0, (int) $updated->parent );

		// Creating a normal top-level category still succeeds.
		$normal = wp_insert_term( 'Games', 'category' );
		$this->assertIsArray( $normal );
	}

	public function test_legacy_redirect_resolution_handles_japanese_slugs_queries_pagination_and_drafts(): void {
		$root_id    = self::factory()->category->create( array( 'slug' => 'spotlight', 'name' => 'SPOTLIGHT' ) );
		$old_cat_id = self::factory()->category->create( array( 'slug' => 'made-by-google-2026', 'name' => 'Made by Google 2026', 'parent' => $root_id ) );
		$jp_cat_id  = self::factory()->category->create( array( 'name' => '半沢直樹', 'parent' => $root_id ) );
		$normal_cat = self::factory()->category->create( array( 'slug' => 'regular-cat', 'name' => 'Regular' ) );
		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_post_categories( $post_id, array( $old_cat_id, $jp_cat_id ) );

		$migration = new SpotlightMigration( 'local' );
		$migration->activate();
		$this->assertTrue( Spotlight::active() );

		// 1. Legacy child category redirects 301 with query string preserved and routing keys stripped.
		$old_path = (string) wp_parse_url( get_category_link( $old_cat_id ), PHP_URL_PATH );
		$res      = Spotlight::resolve_legacy_redirect( $old_path . '?utm_source=x&cat=' . $old_cat_id, $old_cat_id );
		$this->assertSame( 'redirect', $res['action'] );
		$this->assertSame( 301, $res['status'] );
		$this->assertSame( home_url( '/spotlight/made-by-google-2026/?utm_source=x' ), $res['url'] );

		// 2. Out-of-range pagination clamps to page 1 in a single hop (no /page/99/ -> /page/1/ hop).
		$paged_res = Spotlight::resolve_legacy_redirect( trailingslashit( $old_path ) . 'page/99/?ref=nav', $old_cat_id, 99, 24 );
		$this->assertSame( 'redirect', $paged_res['action'] );
		$this->assertSame( home_url( '/spotlight/made-by-google-2026/?ref=nav' ), $paged_res['url'] );

		// 3. Percent-encoded Japanese slug resolves cleanly.
		$jp_path = (string) wp_parse_url( get_category_link( $jp_cat_id ), PHP_URL_PATH );
		$jp_res  = Spotlight::resolve_legacy_redirect( $jp_path, $jp_cat_id );
		$this->assertSame( 'redirect', $jp_res['action'] );
		$this->assertStringContainsString( '/spotlight/', $jp_res['url'] );

		// 4. Normal category is NOT redirected.
		$normal_path = (string) wp_parse_url( get_category_link( $normal_cat ), PHP_URL_PATH );
		$normal_res  = Spotlight::resolve_legacy_redirect( $normal_path, $normal_cat );
		$this->assertSame( 'none', $normal_res['action'] );

		// 5. Draft spotlight term returns 404 (no leak).
		$mapped_terms = get_terms( array( 'taxonomy' => Spotlight::TAX, 'hide_empty' => false, 'meta_key' => SpotlightMigration::SOURCE, 'meta_value' => $old_cat_id ) );
		update_term_meta( $mapped_terms[0]->term_id, Spotlight::STATE, 'draft' );
		$draft_res = Spotlight::resolve_legacy_redirect( $old_path, $old_cat_id );
		$this->assertSame( '404', $draft_res['action'] );
		$this->assertSame( 404, $draft_res['status'] );
	}

	public function test_migration_dry_run_stage_verify_activate_and_rollback_safety(): void {
		$root_id  = self::factory()->category->create( array( 'slug' => 'spotlight', 'name' => 'SPOTLIGHT' ) );
		$live_cat = self::factory()->category->create( array( 'slug' => 'wwdc26', 'name' => 'WWDC26', 'description' => 'Apple dev keynote', 'parent' => $root_id ) );
		$empty_cat = self::factory()->category->create( array( 'slug' => 'empty-topic', 'name' => 'Empty Topic', 'parent' => $root_id ) );
		update_term_meta( $live_cat, '_m3_color', '#9e3f84' );
		$post1 = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$post2 = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$draft_only_post = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$root_only_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_post_categories( $post1, array( $live_cat ) );
		wp_set_post_categories( $post2, array( $live_cat ) );
		wp_set_post_categories( $draft_only_post, array( $empty_cat ) );
		wp_set_post_categories( $root_only_post, array( $root_id ) );

		$migration = new SpotlightMigration( 'local' );

		// 1. Audit detects root-only post and inventories both children without writes.
		$audit = $migration->audit();
		$this->assertSame( array( $root_only_post ), $audit['root_only_post_ids'] );
		$this->assertCount( 2, $audit['rows'] );
		$this->assertSame( 'published', $audit['rows'][ $live_cat ]['target_state'] );
		$this->assertSame( 'draft', $audit['rows'][ $empty_cat ]['target_state'] );

		// 2. Dry-run makes zero DB writes.
		$dry = $migration->stage( array(), array( 'dry-run' => true ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertSame( 2, $dry['terms_to_create'] );
		$this->assertSame( 0, count( get_terms( array( 'taxonomy' => Spotlight::TAX, 'hide_empty' => false ) ) ) );
		$this->assertFalse( get_option( SpotlightMigration::BACKUP ) );

		// 3. Stage creates terms idempotently: live -> published/featured, empty -> draft/not featured.
		$migration->stage();
		$live_term  = get_term_by( 'slug', 'wwdc26', Spotlight::TAX );
		$empty_term = get_term_by( 'slug', 'empty-topic', Spotlight::TAX );
		$this->assertInstanceOf( WP_Term::class, $live_term );
		$this->assertInstanceOf( WP_Term::class, $empty_term );
		$this->assertSame( 'published', get_term_meta( $live_term->term_id, Spotlight::STATE, true ) );
		$this->assertSame( '1', (string) get_term_meta( $live_term->term_id, '_luna_spotlight_featured', true ) );
		$this->assertSame( '#9e3f84', get_term_meta( $live_term->term_id, '_m3_color', true ) );
		$this->assertSame( 'draft', get_term_meta( $empty_term->term_id, Spotlight::STATE, true ) );
		$this->assertSame( '0', (string) get_term_meta( $empty_term->term_id, '_luna_spotlight_featured', true ) );

		// 4. Re-running stage preserves additional editorial post membership & stays idempotent.
		$extra_post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_object_terms( $extra_post, array( $live_term->term_id ), Spotlight::TAX, true );
		$migration->stage();
		$this->assertTrue( has_term( $live_term->term_id, Spotlight::TAX, $extra_post ) );
		$this->assertTrue( has_term( $live_term->term_id, Spotlight::TAX, $post1 ) );
		$this->assertTrue( has_term( $live_term->term_id, Spotlight::TAX, $post2 ) );

		// 5. Activate dry-run validates without switching.
		$act_dry = $migration->activate( array(), array( 'dry-run' => true ) );
		$this->assertTrue( $act_dry['dry_run'] );
		$this->assertFalse( Spotlight::active() );

		// 6. Activate fails cleanly if a page occupies /spotlight/.
		$blocker_page = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'spotlight', 'post_status' => 'publish' ) );
		try {
			$migration->activate();
			$this->fail( 'Expected activate() to fail when /spotlight/ page exists.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'unoccupied spotlight page', $e->getMessage() );
			$this->assertFalse( Spotlight::active() );
		}
		wp_delete_post( $blocker_page, true );

		// 7. Real activate succeeds & verify passes; sitemap excludes migrated legacy categories.
		$verify = $migration->activate();
		$this->assertTrue( $verify['ok'] );
		$this->assertTrue( Spotlight::active() );
		$cat_sitemap_args = Spotlight::sitemap( array(), 'category' );
		$this->assertContains( $live_cat, $cat_sitemap_args['exclude'] );
		$this->assertContains( $empty_cat, $cat_sitemap_args['exclude'] );

		// 8. Rollback restores legacy reads while preserving both legacy categories and staged terms.
		$migration->rollback();
		$this->assertFalse( Spotlight::active() );
		$this->assertInstanceOf( WP_Term::class, get_term( $live_cat, 'category' ) );
		$this->assertInstanceOf( WP_Term::class, get_term( $live_term->term_id, Spotlight::TAX ) );

		// 9. Re-activation after rollback succeeds cleanly.
		$reverify = $migration->activate();
		$this->assertTrue( $reverify['ok'] );
		$this->assertTrue( Spotlight::active() );
	}

	public function test_seo_canonical_ogp_and_json_ld_align_on_public_spotlight_and_hide_drafts(): void {
		$this->activate_spotlight_taxonomy();
		$term_id = self::factory()->term->create(
			array(
				'taxonomy'    => Spotlight::TAX,
				'slug'        => 'seo-check',
				'name'        => 'SEO特集',
				'description' => 'SEO整合性の確認用特集です。',
			)
		);
		update_term_meta( $term_id, Spotlight::STATE, 'published' );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_object_terms( $post_id, array( $term_id ), Spotlight::TAX );

		$expected_url = get_term_link( $term_id, Spotlight::TAX );
		$this->go_to( $expected_url );
		$this->assertTrue( is_tax( Spotlight::TAX ) );
		$this->assertFalse( is_404() );

		ob_start();
		node_indexing_render_canonical();
		luna_frontier_spotlight_share_tags();
		node_seo_json_ld();
		$head = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $head, 'rel="canonical"' ) );
		$this->assertStringContainsString( esc_url( $expected_url ), $head );
		$this->assertStringContainsString( '<meta property="og:url" content="' . esc_attr( $expected_url ) . '">', $head );
		$this->assertStringContainsString( '"@type":"CollectionPage"', $head );
		$this->assertStringContainsString( '"url":"' . $expected_url . '"', $head );

		// Draft term must become 404 via protect_archive() and emit no canonical/OGP/JSON-LD.
		update_term_meta( $term_id, Spotlight::STATE, 'draft' );
		Spotlight::protect_archive();
		$this->assertTrue( is_404() );
		ob_start();
		node_indexing_render_canonical();
		luna_frontier_spotlight_share_tags();
		node_seo_json_ld();
		$draft_head = (string) ob_get_clean();
		$this->assertSame( '', trim( $draft_head ) );
	}

	public function test_spotlight_tone_mapping_is_deterministic_and_safe(): void {
		$this->assertSame( 'brand', luna_frontier_spotlight_tone( '' ) );
		$this->assertSame( 'brand', luna_frontier_spotlight_tone( 'not-a-color' ) );
		$this->assertSame( 'slate', luna_frontier_spotlight_tone( '#888888' ) );
		$this->assertContains( luna_frontier_spotlight_tone( '#9e3f84' ), array( 'magenta', 'violet' ) );
		$this->assertSame( 'brand', luna_frontier_spotlight_tone( '#ff9900' ) );
	}

	public function test_migration_blocks_production_environment_and_enforces_four_safety_gates(): void {
		$root_id  = self::factory()->category->create( array( 'slug' => 'spotlight', 'name' => 'SPOTLIGHT' ) );
		$live_cat = self::factory()->category->create( array( 'slug' => 'prod-gate', 'name' => 'Prod Gate', 'parent' => $root_id ) );
		$post_id  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_post_categories( $post_id, array( $live_cat ) );

		$prod = new SpotlightMigration( 'production' );

		// 1. All write commands blocked by default on production.
		foreach ( array( 'stage', 'activate', 'rollback' ) as $method ) {
			try {
				$prod->$method();
				$this->fail( "Expected {$method}() to block production without safety gates." );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'local/development', $e->getMessage() );
			}
		}

		// 2. Dry-run remains safe and read-only even on production.
		$dry = $prod->stage( array(), array( 'dry-run' => true ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertFalse( Spotlight::active() );

		// 3. Partial flags (wrong host / missing backup / bad token) are rejected.
		$host   = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$backup = tempnam( sys_get_temp_dir(), 'luna-spot-bak-' );
		file_put_contents( $backup, "-- sql backup fixture\n" );
		try {
			try {
				$prod->stage( array(), array( 'allow-production' => true, 'confirm-host' => 'wrong.example' ) );
				$this->fail( 'Expected mismatched host to fail.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( '--confirm-host', $e->getMessage() );
			}

			try {
				$prod->stage( array(), array( 'allow-production' => true, 'confirm-host' => $host, 'backup-verified' => '/nonexistent/file.sql' ) );
				$this->fail( 'Expected missing backup file to fail.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( '--backup-verified', $e->getMessage() );
			}

			try {
				$prod->stage( array(), array( 'allow-production' => true, 'confirm-host' => $host, 'backup-verified' => $backup, 'confirm-token' => 'deadbeef' ) );
				$this->fail( 'Expected invalid token to fail.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( '--confirm-token', $e->getMessage() );
			}

			// 4. All four matching gates succeed cleanly (stage -> activate -> rollback).
			$token = SpotlightMigration::production_token( $host, $backup );
			$gates = array(
				'allow-production' => true,
				'confirm-host'     => $host,
				'backup-verified'  => $backup,
				'confirm-token'    => $token,
			);
			$verify = $prod->activate( array(), $gates );
			$this->assertTrue( $verify['ok'] );
			$this->assertTrue( Spotlight::active() );

			$rolled = $prod->rollback( array(), $gates );
			$this->assertFalse( $rolled['active'] );
		} finally {
			if ( is_string( $backup ) && is_file( $backup ) ) {
				unlink( $backup );
			}
		}
	}

	public function test_engine_guards_against_duplicate_loading_and_preserves_version(): void {
		$this->assertTrue( defined( 'LUMINOUS_CORE_ENGINE_LOADED' ) );
		$this->assertSame( '1.4.0', LUMINOUS_CORE_ENGINE_VERSION );

		$dir = dirname( __DIR__ ) . '/plugins-embedded/luminous-core-engine';
		// Re-requiring Engine files (e.g. standalone + embedded overlap) must not fatal or duplicate hooks.
		include $dir . '/luminous-core-engine.php';
		include $dir . '/spotlight.php';
		include $dir . '/spotlight-rest.php';
		include $dir . '/spotlight-migration.php';

		$this->assertTrue( class_exists( Spotlight::class ) );
		$this->assertTrue( class_exists( SpotlightMigration::class ) );
		$this->assertTrue( taxonomy_exists( Spotlight::TAX ) );
	}
}
