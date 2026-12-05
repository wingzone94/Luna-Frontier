<?php
require_once dirname( __DIR__ ) . '/plugins-embedded/node-connect/node-connect.php';

/** Article warning contracts shared by the editor and public WordPress output. */
class Luna_Article_Spoiler_Test extends WP_UnitTestCase {
	public function test_meta_is_typed_and_requires_permission_to_edit_the_post(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );
		$schema = get_registered_meta_keys( 'post', 'post' );
		foreach ( array( '_luminous_article_spoiler' => 'boolean', '_luminous_article_spoiler_note' => 'string' ) as $key => $type ) {
			$this->assertSame( $type, $schema[ $key ]['type'] );
			$this->assertNotEmpty( $schema[ $key ]['show_in_rest'] );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$this->assertFalse( current_user_can( 'edit_post_meta', $id, $key ) );
			wp_set_current_user( $author );
			$this->assertTrue( current_user_can( 'edit_post_meta', $id, $key ) );
		}
		$this->assertFalse( (bool) get_post_meta( $id, '_luminous_article_spoiler', true ) );
		update_post_meta( $id, '_luminous_article_spoiler_note', ' <b>Warning</b> ' );
		$this->assertSame( 'Warning', get_post_meta( $id, '_luminous_article_spoiler_note', true ) );
	}

	public function test_protected_excerpt_and_internal_blogcard_follow_edits(): void {
		$id = self::factory()->post->create( array( 'post_content' => 'UniquePlotMarker', 'post_excerpt' => '', 'post_status' => 'publish' ) );
		$this->assertStringContainsString( 'UniquePlotMarker', get_the_excerpt( $id ) );
		update_post_meta( $id, '_luminous_article_spoiler', true );
		$this->assertStringNotContainsString( 'UniquePlotMarker', get_the_excerpt( $id ) );
		$this->assertStringNotContainsString( 'UniquePlotMarker', node_render_blogcard( get_permalink( $id ) ) );
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Public synopsis' ) );
		$this->assertSame( 'Public synopsis', get_the_excerpt( $id ) );
		wp_update_post( array( 'ID' => $id, 'post_excerpt' => '' ) );
		update_post_meta( $id, '_luminous_article_spoiler', false );
		$this->assertStringContainsString( 'UniquePlotMarker', get_the_excerpt( $id ) );
	}

	public function test_outgoing_article_summaries_use_only_editorial_text_for_warning_posts(): void {
		$id = self::factory()->post->create( array(
			'post_content' => 'Body fixture marker',
			'post_excerpt' => '',
			'post_status'  => 'publish',
		) );
		update_post_meta( $id, '_node_ai_summary', 'Summary fixture marker' );

		$post = get_post( $id );
		$template = '{{summary}}';
		$this->assertSame( 'Summary fixture marker', Node_Connect_X_Poster::render_template( $template, $post ) );
		$event = Node_Connect_Event_Bus::EVENT_POST_PUBLISHED;
		$payload_before = Node_Connect_Event_Bus::build_post_payload( $post );
		$this->assertSame( 'Body fixture marker', $payload_before['excerpt'] );
		$this->assertSame( 'Body fixture marker', Node_Connect_Discord_Formatter::format( $event, $payload_before )['embeds'][0]['description'] );

		update_post_meta( $id, '_luminous_article_spoiler', true );
		$safe = Node_Connect_Event_Bus::get_spoiler_safe_summary( $post );
		$this->assertNotEmpty( $safe );
		$this->assertStringNotContainsString( 'Body fixture marker', $safe );
		$this->assertStringNotContainsString( 'Summary fixture marker', $safe );
		$this->assertSame( $safe, Node_Connect_Event_Bus::build_post_payload( $post )['excerpt'] );
		$this->assertSame( $safe, Node_Connect_Discord_Formatter::format( $event, $payload_before )['embeds'][0]['description'] );
		$this->assertSame( $safe, Node_Connect_X_Poster::render_template( $template, $post ) );
		delete_post_meta( $id, '_node_ai_summary' );
		$this->assertSame( $safe, Node_Connect_X_Poster::render_template( $template, $post ) );

		wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Editorial synopsis' ) );
		$post = get_post( $id );
		$this->assertSame( 'Editorial synopsis', Node_Connect_Event_Bus::build_post_payload( $post )['excerpt'] );
		$this->assertSame( 'Editorial synopsis', Node_Connect_Discord_Formatter::format( $event, $payload_before )['embeds'][0]['description'] );
		$this->assertSame( 'Editorial synopsis', Node_Connect_X_Poster::render_template( $template, $post ) );

		update_post_meta( $id, '_luminous_article_spoiler', false );
		update_post_meta( $id, '_node_ai_summary', 'Summary fixture marker' );
		$this->assertSame( 'Summary fixture marker', Node_Connect_X_Poster::render_template( $template, $post ) );
	}
}
