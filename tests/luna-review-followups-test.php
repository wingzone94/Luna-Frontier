<?php
/**
 * 検索候補 API（/node/v1/search/suggest と /luminous-core-engine/v1/search/tags）の
 * 検索語の長さ上限・レート制限と、トップページの meta description 補完の回帰テスト。
 */
class Luna_Review_Followups_Test extends WP_UnitTestCase {
	private function dispatch( string $route, array $params ) {
		$request = new WP_REST_Request( 'GET', $route );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
	}

	public function tear_down(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	public function test_suggest_rejects_too_long_query(): void {
		$res = $this->dispatch( '/node/v1/search/suggest', array( 'q' => str_repeat( 'あ', 101 ) ) );
		$this->assertSame( 400, $res->get_status() );
		$ok = $this->dispatch( '/node/v1/search/suggest', array( 'q' => 'apple' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertIsArray( $ok->get_data() );
	}

	public function test_suggest_rate_limits_per_ip(): void {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertSame( 200, $this->dispatch( '/node/v1/search/suggest', array( 'q' => 'apple' ) )->get_status() );
		}
		$this->assertSame( 429, $this->dispatch( '/node/v1/search/suggest', array( 'q' => 'apple' ) )->get_status() );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.11';
		$this->assertSame( 200, $this->dispatch( '/node/v1/search/suggest', array( 'q' => 'apple' ) )->get_status() );
	}

	public function test_tag_suggest_rejects_too_long_query_and_rate_limits(): void {
		$res = $this->dispatch( '/luminous-core-engine/v1/search/tags', array( 'q' => str_repeat( 'a', 101 ) ) );
		$this->assertSame( 400, $res->get_status() );
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertSame( 200, $this->dispatch( '/luminous-core-engine/v1/search/tags', array( 'q' => 'apple' ) )->get_status() );
		}
		$this->assertSame( 429, $this->dispatch( '/luminous-core-engine/v1/search/tags', array( 'q' => 'apple' ) )->get_status() );
	}

	private function render_home_description(): string {
		$this->go_to( home_url( '/' ) );
		ob_start();
		node_seo_meta_description();
		return (string) ob_get_clean();
	}

	public function test_home_description_falls_back_to_about_page_when_tagline_empty(): void {
		update_option( 'blogdescription', '' );
		self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'about',
				'post_title'   => 'このブログについて',
				'post_excerpt'  => '',
				'post_content' => '<!-- wp:paragraph --><p>サンプルの説明文です。続きの文章。</p><!-- /wp:paragraph -->',
			)
		);
		$out = $this->render_home_description();
		$this->assertStringContainsString( '<meta name="description" content="サンプルの説明文です。">', $out );
	}

	public function test_home_description_keeps_tagline_when_set(): void {
		update_option( 'blogdescription', 'キャッチフレーズ' );
		self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'about', 'post_content' => 'about の本文' ) );
		$out = $this->render_home_description();
		$this->assertStringContainsString( 'content="キャッチフレーズ"', $out );
		$this->assertStringNotContainsString( 'about の本文', $out );
	}

	public function test_home_description_outputs_nothing_without_about_page(): void {
		update_option( 'blogdescription', '' );
		$this->assertSame( '', trim( $this->render_home_description() ) );
	}
}

