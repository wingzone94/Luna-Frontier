<?php
/**
 * Hero selection skips posts that have no eyecatch.
 *
 * @package LunaFrontier
 */

class Luna_Hero_Slide_Image_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'lf_hero_slider_query_posts' ) ) {
			require_once dirname( __DIR__ ) . '/inc/hero-slider.php';
		}
	}

	public function test_latest_hero_skips_posts_without_a_thumbnail(): void {
		update_option( 'lf_hero_slider_source', 'latest' );
		update_option( 'lf_hero_slider_count', 6 );
		$plain = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'No image' ) );
		$imaged = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Has image' ) );
		$attachment = self::factory()->attachment->create_object( 'placeholder.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		set_post_thumbnail( $imaged, $attachment );

		$query = lf_hero_slider_query_posts();
		$ids   = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $imaged, $ids );
		$this->assertNotContains( $plain, $ids );
	}

	public function test_explicit_id_source_keeps_a_post_without_a_thumbnail(): void {
		$plain = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_option( 'lf_hero_slider_source', 'ids' );
		update_option( 'lf_hero_slider_ids', (string) $plain );

		$query = lf_hero_slider_query_posts();
		$ids   = wp_list_pluck( $query->posts, 'ID' );

		$this->assertContains( $plain, $ids );
	}
}
