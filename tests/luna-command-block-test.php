<?php
/**
 * Command block storage and rendering regressions.
 *
 * @package Luna_Frontier
 */

class Luna_Command_Block_Test extends WP_UnitTestCase {

	public function test_author_saved_command_renders_verbatim_with_shortcode_and_embed_filters(): void {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author_id );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );

		$long_line = str_repeat( 'long-command-', 40 );
		$expected  = "\n  echo <b>文字</b> & \"quotes\" 'single' &lt; <!--example-->\n\n"
			. "\t[lf_command_fixture] [embed]https://example.org/video[/embed]\nhttps://example.org/standalone\n"
			. $long_line . "\n\n";
		$saved     = '<!-- wp:luna-frontier/command {"environment":"PowerShell"} -->'
			. '<pre class="lf-command__body"><code class="lf-command__text">'
			. "\n  echo &lt;b&gt;文字&lt;/b&gt; &amp; \"quotes\" 'single' &amp;lt; &lt;!--example--&gt;\n\n"
			. "\t&#91;lf_command_fixture] &#91;embed]https&#58;//example.org/video&#91;/embed]\nhttps&#58;//example.org/standalone\n"
			. $long_line . "\n\n</code></pre>"
			. '<p class="lf-command__description">補足 &lt;i&gt;文字&lt;/i&gt;</p><!-- /wp:luna-frontier/command -->';
		$post_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => $author_id,
				'post_content' => wp_slash( $saved ),
			)
		);
		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $post_id ) );

		$shortcode_calls = 0;
		add_shortcode(
			'lf_command_fixture',
			static function () use ( &$shortcode_calls ) {
				++$shortcode_calls;
				return 'shortcode expanded';
			}
		);
		try {
			$this->assertTrue( node_should_load_code_font() );
			$rendered = apply_filters( 'the_content', get_post( $post_id )->post_content );
		} finally {
			remove_shortcode( 'lf_command_fixture' );
		}

		$this->assertSame( 0, $shortcode_calls );
		$this->assertStringNotContainsString( '<b>文字</b>', $rendered );
		$this->assertStringContainsString( '>PowerShell</span>', $rendered );
		$this->assertStringContainsString( '補足 &lt;i&gt;文字&lt;/i&gt;', $rendered );
		$this->assertStringContainsString( 'tabindex="0"', $rendered );
		$this->assertStringContainsString( 'role="status"', $rendered );
		$this->assertSame( 1, preg_match( '~<code class="lf-command__text">(.*?)</code>~s', $rendered, $matches ) );
		$this->assertSame( $expected, html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public function test_whitespace_description_and_core_code_block_stay_literal(): void {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author_id );

		$command     = "\n\techo tail   \r\n\r\n[lf_ws] https://example.com/ws\n\n";
		$description = "一行目 <i>\n\n二行目 \"q\"   ";
		$saved       = '<!-- wp:luna-frontier/command {"environment":"Linux"} -->'
			. '<pre class="lf-command__body"><code class="lf-command__text">'
			. self::escape_command_text( $command )
			. '</code></pre>'
			. '<p class="lf-command__description">' . self::escape_command_text( $description ) . '</p>'
			. '<!-- /wp:luna-frontier/command -->'
			. "\n<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>echo core &lt;b&gt; not-a-tag</code></pre>\n<!-- /wp:code -->";
		$post_id     = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => $author_id,
				'post_content' => wp_slash( $saved ),
			)
		);
		wp_set_current_user( 0 );

		$shortcode_calls = 0;
		add_shortcode(
			'lf_ws',
			static function () use ( &$shortcode_calls ) {
				++$shortcode_calls;
				return 'shortcode expanded';
			}
		);
		try {
			$rendered = apply_filters( 'the_content', get_post( $post_id )->post_content );
		} finally {
			remove_shortcode( 'lf_ws' );
		}

		$this->assertSame( 0, $shortcode_calls );
		$this->assertStringContainsString( 'wp-block-code', $rendered );
		$this->assertStringContainsString( 'wp-block-luna-frontier-command', $rendered );
		$this->assertStringNotContainsString( '<b>', $rendered );
		$this->assertStringNotContainsString( '<i>', $rendered );
		$this->assertStringNotContainsString( '<br', strtolower( $rendered ) );
		$this->assertSame( 1, preg_match( '~<code class="lf-command__text">(.*?)</code>~s', $rendered, $command_html ) );
		$this->assertSame(
			$command,
			html_entity_decode( $command_html[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' )
		);
		$this->assertSame( 1, preg_match( '~<p class="lf-command__description">(.*?)</p>~s', $rendered, $description_html ) );
		// wptexturize curls quotation marks in the description paragraph. The command text is inside pre/code, so it is skipped.
		$count = 0;
		$expected_description = str_replace( '"', '&#8220;', self::escape_command_text( $description ), $count );
		// The second quote closes the pair.
		$expected_description = preg_replace( '/&#8220;(q)&#8220;/', '&#8220;$1&#8221;', $expected_description, 1 );
		$this->assertSame( 2, $count );
		$this->assertSame( $expected_description, $description_html[1] );
	}

	/**
	 * Same substitutions as blocks/command/editor.js escapeText().
	 */
	private static function escape_command_text( string $text ): string {
		return strtr(
			$text,
			array(
				'&' => '&amp;',
				'<' => '&lt;',
				'>' => '&gt;',
				'[' => '&#91;',
				':' => '&#58;',
			)
		);
	}

	public function test_invalid_environment_falls_back_to_default_and_description_is_optional(): void {
		$saved    = '<!-- wp:luna-frontier/command {"environment":"unknown"} -->'
			. '<pre class="lf-command__body"><code class="lf-command__text">say hello</code></pre>'
			. '<!-- /wp:luna-frontier/command -->';
		$rendered = do_blocks( $saved );

		$this->assertStringContainsString( 'wp-block-luna-frontier-command', $rendered );
		$this->assertStringContainsString( '>Minecraft</span>', $rendered );
		$this->assertStringNotContainsString( 'lf-command__description', $rendered );
	}
}
