<?php
/**
 * Luna Frontier hero slider responsive title size unit tests.
 *
 * @package LunaFrontier
 */

class Luna_Hero_Title_Size_Test extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'lf_hero_slider_get_title_size' ) ) {
			require_once dirname( __DIR__ ) . '/inc/hero-slider.php';
		}
	}

	public function test_effective_length_handles_full_width_and_half_width_characters(): void {
		$this->assertSame( 0, lf_hero_slider_get_title_effective_length( '' ) );
		$this->assertSame( 0, lf_hero_slider_get_title_effective_length( '   ' ) );
		// Full-width 15 chars -> 15.
		$this->assertSame( 15, lf_hero_slider_get_title_effective_length( 'あいうえおかきくけこさしすせそ' ) );
		// Half-width 10 chars -> 5.
		$this->assertSame( 5, lf_hero_slider_get_title_effective_length( '0123456789' ) );
		// HTML tags & entities are decoded before measuring ("A & B" -> width 5 -> 3).
		$this->assertSame( 3, lf_hero_slider_get_title_effective_length( '<strong>A &amp; B</strong>' ) );
		// Mixed Japanese (7 full-width = 14) + ASCII (18 half-width = 18) -> 32 / 2 = 16.
		$this->assertSame( 16, lf_hero_slider_get_title_effective_length( 'Nintendo Switch 2 最新情報まとめ' ) );
	}

	public function test_title_size_tiers_cover_all_length_ranges(): void {
		$this->assertSame( 'xl', lf_hero_slider_get_title_size( '短い記事タイトル' ) );
		$this->assertSame( 'xl', lf_hero_slider_get_title_size( str_repeat( 'あ', 15 ) ) );

		$this->assertSame( 'lg', lf_hero_slider_get_title_size( str_repeat( 'あ', 16 ) ) );
		$this->assertSame( 'lg', lf_hero_slider_get_title_size( str_repeat( 'あ', 30 ) ) );

		$this->assertSame( 'md', lf_hero_slider_get_title_size( str_repeat( 'あ', 31 ) ) );
		$this->assertSame( 'md', lf_hero_slider_get_title_size( str_repeat( 'あ', 50 ) ) );

		$this->assertSame( 'sm', lf_hero_slider_get_title_size( str_repeat( 'あ', 51 ) ) );
		$this->assertSame( 'sm', lf_hero_slider_get_title_size( str_repeat( 'あ', 69 ) ) );

		$this->assertSame( 'xs', lf_hero_slider_get_title_size( str_repeat( 'あ', 70 ) ) );
		$this->assertSame( 'xs', lf_hero_slider_get_title_size( str_repeat( 'あ', 95 ) ) );
	}

	public function test_hero_slider_template_outputs_title_size_attribute_without_changing_text(): void {
		$short_title = '短文の速報記事';
		$long_title  = str_repeat( '非常に長い記事タイトルの検証用テキストです', 4 );

		$slides_filter = static function () use ( $short_title, $long_title ): array {
			return array(
				array(
					'id'            => 101,
					'url'           => 'https://example.com/short',
					'title'         => $short_title,
					'title_size'    => lf_hero_slider_get_title_size( $short_title ),
					'excerpt'       => '抜粋',
					'date'          => '2026.12.01',
					'datetime'      => '2026-12-01T00:00:00+09:00',
					'category_name' => 'News',
					'category_html' => '<span class="lf-hero-slide__category">News</span>',
					'image_html'    => '',
					'image_url'     => '',
					'has_image'     => false,
				),
				array(
					'id'            => 102,
					'url'           => 'https://example.com/long',
					'title'         => $long_title,
					'excerpt'       => '抜粋',
					'date'          => '2026.12.01',
					'datetime'      => '2026-12-01T00:00:00+09:00',
					'category_name' => 'News',
					'category_html' => '<span class="lf-hero-slide__category">News</span>',
					'image_html'    => '',
					'image_url'     => '',
					'has_image'     => false,
				),
			);
		};

		add_filter( 'lf_hero_slider_slides', $slides_filter );
		try {
			ob_start();
			require dirname( __DIR__ ) . '/template-parts/hero-slider.php';
			$html = (string) ob_get_clean();
		} finally {
			remove_filter( 'lf_hero_slider_slides', $slides_filter );
		}

		$this->assertStringContainsString( 'data-lf-hero-title-size="xl"', $html );
		$this->assertStringContainsString( 'data-lf-hero-title-size="xs"', $html );
		$this->assertStringContainsString( esc_html( $short_title ), $html );
		$this->assertStringContainsString( esc_html( $long_title ), $html );
		$this->assertStringNotContainsString( 'data-lf-hero-title-size="lg"', $html );
	}
}
