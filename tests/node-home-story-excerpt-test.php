<?php
/**
 * N4: 速報・新着カード抜粋が「[…]」や英単語途中で切断されないことを検証する。
 */

class Node_Home_Story_Excerpt_Test extends WP_UnitTestCase {

	public function test_auto_excerpt_ends_at_sentence_boundary_without_bracket_ellipsis(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => '速報テスト記事',
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>NTTドコモ、au、ソフトバンク、楽天モバイルの携帯大手4社から、iPhone 18 Pro・iPhone 18 Pro Maxの販売価格が発表されました。Apple Storeでの発売価格を含めた一括販売価格は以下の通りとなり、各社で異なる割引プログラムが提供されています。</p><!-- /wp:paragraph -->',
			)
		);

		$excerpt = node_get_clean_excerpt( $post_id, 160 );
		$this->assertStringNotContainsString( '[…]', $excerpt );
		$this->assertStringNotContainsString( '[...]', $excerpt );
		$this->assertStringEndsWith( '。', $excerpt );
	}

	public function test_auto_excerpt_without_period_avoids_splitting_ascii_words(): void {
		$content = str_repeat( '日本語テスト記事の説明文を続けて配置します ', 6 ) . 'SuperLongIdentifierTokenName';
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => '句点なしテスト記事',
				'post_excerpt' => '',
				'post_content' => $content,
			)
		);

		$excerpt = node_get_clean_excerpt( $post_id, 140 );
		$this->assertStringNotContainsString( '[…]', $excerpt );
		$this->assertStringEndsWith( '…', $excerpt );
		$this->assertStringNotContainsString( 'SuperLongIdent', $excerpt );
	}

	public function test_auto_truncated_stored_excerpt_is_rebuilt_from_content(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => '自動抜粋保存テスト',
				'post_excerpt' => 'NTTドコモ、au、ソフトバンクから価格が発表されました。発売価格は以下 [&#8230;]',
				'post_content' => '<p>NTTドコモ、au、ソフトバンクから価格が発表されました。</p><p>発売価格は以下の通りです。</p>',
			)
		);

		$excerpt = node_get_clean_excerpt( $post_id, 160 );
		$this->assertSame( 'NTTドコモ、au、ソフトバンクから価格が発表されました。 発売価格は以下の通りです。', $excerpt );
	}

	public function test_manual_excerpt_without_auto_ellipsis_is_preserved(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => '手動抜粋テスト',
				'post_excerpt' => '手動で設定した紹介文です。',
				'post_content' => '本文テキストです。',
			)
		);

		$excerpt = node_get_clean_excerpt( $post_id, 160 );
		$this->assertSame( '手動で設定した紹介文です。', $excerpt );
	}

	public function test_auto_truncated_excerpt_without_content_normalizes_bracket(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => '本文なし抜粋テスト',
				'post_excerpt' => '紹介文の途中です [&#8230;]',
				'post_content' => '',
			)
		);

		$excerpt = node_get_clean_excerpt( $post_id, 160 );
		$this->assertSame( '紹介文の途中です…', $excerpt );
	}

	public function test_home_story_renders_clean_excerpt_for_news_and_latest_only(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'テンプレート出力テスト',
				'post_excerpt' => '',
				'post_content' => '<p>任天堂は最新アップデートを配信開始しました。新コース追加に加えて対戦バランスの調整も行われています。</p>',
			)
		);
		$story = get_post( $post_id );

		foreach ( array( 'news', 'latest' ) as $variant ) {
			$args = array(
				'story'   => $story,
				'variant' => $variant,
			);
			ob_start();
			include dirname( __DIR__ ) . '/template-parts/luna/home-story.php';
			$html = ob_get_clean();

			$this->assertStringContainsString( 'lf-home-story__excerpt', $html );
			$this->assertStringNotContainsString( '[…]', $html );
			$this->assertStringNotContainsString( '[&hellip;]', $html );
		}

		$args = array(
			'story'   => $story,
			'variant' => 'popular',
			'rank'    => 1,
		);
		ob_start();
		include dirname( __DIR__ ) . '/template-parts/luna/home-story.php';
		$popular_html = ob_get_clean();
		$this->assertStringNotContainsString( 'lf-home-story__excerpt', $popular_html );
	}
}
