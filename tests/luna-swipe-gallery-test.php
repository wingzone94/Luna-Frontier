<?php
/**
 * Tests for Luna Frontier Swipe Gallery & Image Spoiler.
 *
 * @package LunaFrontier
 */

require_once dirname( __DIR__ ) . '/inc/hooks.php';
require_once dirname( __DIR__ ) . '/inc/icon-font.php';
require_once dirname( __DIR__ ) . '/inc/luna/swipe-gallery.php';

class Luna_Swipe_Gallery_Test extends WP_UnitTestCase {

	public function test_normal_multi_slide_gallery_renders_controls_and_badges(): void {
		$html = luna_frontier_render_swipe_gallery_block(
			array(
				'images' => array(
					array( 'url' => 'https://example.com/1.jpg', 'alt' => 'Scene 1', 'caption' => 'Cap 1', 'credit' => 'Credit 1' ),
					array( 'url' => 'https://example.com/2.jpg', 'alt' => 'Scene 2', 'caption' => 'Cap 2', 'credit' => '' ),
				),
			)
		);

		$this->assertStringContainsString( '複数枚の写真を表示中', $html );
		$this->assertStringContainsString( '1 / 2', $html );
		$this->assertStringContainsString( 'data-lf-sg-action="prev"', $html );
		$this->assertStringContainsString( 'data-lf-sg-action="next"', $html );
		$this->assertStringContainsString( 'alt="Scene 1"', $html );
		$this->assertStringContainsString( 'Cap 1', $html );
		$this->assertStringContainsString( 'Credit 1', $html );
	}

	public function test_single_image_gallery_omits_multi_slide_controls(): void {
		$html = luna_frontier_render_swipe_gallery_block(
			array(
				'images' => array(
					array( 'url' => 'https://example.com/only.jpg', 'alt' => 'Only' ),
				),
			)
		);

		$this->assertStringNotContainsString( '複数枚の写真を表示中', $html );
		$this->assertStringNotContainsString( 'data-lf-sg-action="prev"', $html );
		$this->assertStringNotContainsString( 'lf-sg-dots', $html );
	}

	public function test_per_slide_spoiler_hides_alt_and_caption_before_reveal(): void {
		$html = luna_frontier_render_swipe_gallery_block(
			array(
				'images' => array(
					array( 'url' => 'https://example.com/safe.jpg', 'alt' => 'Safe alt', 'caption' => 'Safe cap', 'spoiler' => false ),
					array(
						'url'                => 'https://example.com/boss.jpg',
						'alt'                => 'Secret final boss',
						'caption'            => 'Secret ending scene',
						'spoiler'            => true,
						'spoilerWarning'     => '終盤のネタバレを含みます',
						'spoilerButtonLabel' => 'タップして表示',
					),
				),
			)
		);

		$this->assertStringContainsString( ' alt="Safe alt"', $html );
		$this->assertStringNotContainsString( ' alt="Secret final boss"', $html );
		$this->assertStringContainsString( 'data-lf-alt="Secret final boss"', $html );
		$this->assertStringContainsString( '終盤のネタバレを含みます', $html );
		$this->assertStringContainsString( 'lf-spoiler-nojs', $html );
	}

	public function test_gallery_wide_spoiler_renders_gallery_overlay_and_nojs_fallback(): void {
		$html = luna_frontier_render_swipe_gallery_block(
			array(
				'gallerySpoiler' => true,
				'spoilerWarning' => 'クリア後イベントの画像群です',
				'images'         => array(
					array( 'url' => 'https://example.com/a.jpg', 'alt' => 'Spoiler A', 'spoiler' => false ),
					array( 'url' => 'https://example.com/b.jpg', 'alt' => 'Spoiler B', 'spoiler' => true ),
				),
			)
		);

		$this->assertStringContainsString( 'data-lf-gallery-spoiler="true"', $html );
		$this->assertStringContainsString( 'data-lf-gallery-revealed="false"', $html );
		$this->assertStringContainsString( 'クリア後イベントの画像群です', $html );
		$this->assertStringNotContainsString( ' alt="Spoiler A"', $html );
		$this->assertStringNotContainsString( ' alt="Spoiler B"', $html );
	}

	public function test_core_image_spoiler_transforms_only_when_enabled(): void {
		$raw = '<figure class="wp-block-image"><img src="https://example.com/sp.jpg" alt="True villain" /><figcaption>Spoiler cap</figcaption></figure>';

		$unchanged = luna_frontier_render_core_image_spoiler(
			$raw,
			array( 'blockName' => 'core/image', 'attrs' => array() )
		);
		$this->assertSame( $raw, $unchanged );

		$transformed = luna_frontier_render_core_image_spoiler(
			$raw,
			array(
				'blockName' => 'core/image',
				'attrs'     => array(
					'lunaSpoiler'            => true,
					'lunaSpoilerWarning'     => '重要シーンです',
					'lunaSpoilerButtonLabel' => '表示する',
				),
			)
		);

		$this->assertStringContainsString( 'data-lf-image-spoiler="true"', $transformed );
		$this->assertStringContainsString( 'data-lf-revealed="false"', $transformed );
		$this->assertStringNotContainsString( ' alt="True villain"', $transformed );
		$this->assertStringContainsString( 'data-lf-alt="True villain"', $transformed );
		$this->assertStringContainsString( '重要シーンです', $transformed );
		$this->assertStringContainsString( '表示する', $transformed );
	}

	public function test_auto_lightbox_skips_gallery_and_spoiler_images(): void {
		$post_id = self::factory()->post->create();
		$this->go_to( get_permalink( $post_id ) );

		$uploads = wp_upload_dir( null, false );
		$url     = trailingslashit( $uploads['baseurl'] ) . '2026/08/secret.jpg';
		$img     = '<img src="' . esc_url( $url ) . '" alt="" data-lf-no-lightbox="true" />';

		$this->assertSame( $img, luminous_auto_image_lightbox_link( $img ) );
	}

	public function test_icon_subset_includes_visibility_icons(): void {
		$names = node_get_icon_font_names();
		$this->assertContains( 'visibility', $names );
		$this->assertContains( 'visibility_off', $names );
		$this->assertContains( 'photo_library', $names );
		$this->assertContains( 'chevron_left', $names );
		$this->assertContains( 'chevron_right', $names );
		$this->assertContains( 'broken_image', $names );
	}

	public function test_gutenberg_save_reedit_and_revision_restore_preserves_attributes(): void {
		$v1_content = '<!-- wp:luna-frontier/swipe-gallery {"gallerySpoiler":true,"spoilerWarning":"初版警告","images":[{"url":"https://example.com/1.jpg","alt":"初版alt","caption":"初版キャプション","spoiler":true}]} /-->'
			. "\n"
			. '<!-- wp:image {"lunaSpoiler":true,"lunaSpoilerWarning":"単体初版"} --><figure class="wp-block-image"><img src="https://example.com/solo.jpg" alt="単体alt"/><figcaption>単体キャプション</figcaption></figure><!-- /wp:image -->';

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => wp_slash( $v1_content ),
			)
		);
		$v1_rev_id = wp_save_post_revision( $post_id );
		$this->assertNotEmpty( $v1_rev_id, 'Initial revision with v1 attributes should be created' );

		$v2_content = '<!-- wp:luna-frontier/swipe-gallery {"gallerySpoiler":false,"images":[{"url":"https://example.com/2.jpg","alt":"改訂alt","spoiler":false}]} /-->';
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $v2_content ),
			)
		);

		wp_restore_post_revision( (int) $v1_rev_id );
		$restored_post = get_post( $post_id );
		$blocks        = parse_blocks( $restored_post->post_content );
		$non_empty     = array_values( array_filter( $blocks, static fn( $b ) => ! empty( $b['blockName'] ) ) );

		$this->assertSame( 'luna-frontier/swipe-gallery', $non_empty[0]['blockName'] );
		$this->assertTrue( ! empty( $non_empty[0]['attrs']['gallerySpoiler'] ) );
		$this->assertSame( '初版警告', $non_empty[0]['attrs']['spoilerWarning'] );
		$this->assertSame( 'core/image', $non_empty[1]['blockName'] );
		$this->assertTrue( ! empty( $non_empty[1]['attrs']['lunaSpoiler'] ) );
		$this->assertSame( '単体初版', $non_empty[1]['attrs']['lunaSpoilerWarning'] );
	}

	public function test_raw_strip_and_rest_response_hide_spoilers_for_public_view(): void {
		$raw = "<!-- wp:paragraph --><p>導入文</p><!-- /wp:paragraph -->\n"
			. '<!-- wp:image {"lunaSpoiler":true} --><figure class="wp-block-image"><img src="https://example.com/boss.jpg" alt="真犯人"/><figcaption>ネタバレ説明</figcaption></figure><!-- /wp:image -->';

		$stripped = luna_frontier_strip_spoiler_blocks_from_raw( $raw );
		$this->assertStringContainsString( '導入文', $stripped );
		$this->assertStringNotContainsString( 'ネタバレ説明', $stripped );
		$this->assertStringNotContainsString( 'boss.jpg', $stripped );

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => wp_slash( $raw ),
			)
		);
		$post = get_post( $post_id );

		// Public view context strips raw content & excerpt.
		wp_set_current_user( 0 );
		$req_view = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$req_view->set_param( 'context', 'view' );
		$res_view = new WP_REST_Response(
			array(
				'content' => array( 'raw' => $raw, 'rendered' => '' ),
				'excerpt' => array( 'raw' => 'ex', 'rendered' => '' ),
			)
		);
		$filtered_view = luna_frontier_filter_rest_spoiler_response( $res_view, $post, $req_view );
		$this->assertArrayNotHasKey( 'raw', $filtered_view->get_data()['content'] );
		$this->assertArrayNotHasKey( 'raw', $filtered_view->get_data()['excerpt'] );

		// Unauthorized user with context=edit still has raw stripped.
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );
		$req_edit = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$req_edit->set_param( 'context', 'edit' );
		$res_sub = new WP_REST_Response( array( 'content' => array( 'raw' => $raw, 'rendered' => '' ) ) );
		$filtered_sub = luna_frontier_filter_rest_spoiler_response( $res_sub, $post, $req_edit );
		$this->assertArrayNotHasKey( 'raw', $filtered_sub->get_data()['content'] );

		// Authorized editor with context=edit retains raw for Gutenberg.
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$res_ed = new WP_REST_Response( array( 'content' => array( 'raw' => $raw, 'rendered' => '' ) ) );
		$filtered_ed = luna_frontier_filter_rest_spoiler_response( $res_ed, $post, $req_edit );
		$this->assertArrayHasKey( 'raw', $filtered_ed->get_data()['content'] );
	}
}
