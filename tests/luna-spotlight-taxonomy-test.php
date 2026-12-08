<?php
/** Integration tests for the public collection boundary. */

use LuminousCore\Engine\Spotlight;

final class Luna_Spotlight_Taxonomy_Test extends WP_UnitTestCase {
	public function test_public_adapter_omits_drafts_and_retains_archives(): void {
		update_option( Spotlight::VERSION, 1 );
		$terms = array();
		foreach ( array( 'draft', 'published', 'archived' ) as $state ) {
			$id = self::factory()->term->create( array( 'taxonomy' => Spotlight::TAX, 'slug' => $state . '-fixture' ) );
			update_term_meta( $id, Spotlight::STATE, $state );
			$terms[ $state ] = get_term( $id );
		}
		$rows = LuminousCore\Engine\get_spotlight_categories();
		$this->assertEqualsCanonicalizing( array( 'published', 'archived' ), wp_list_pluck( $rows, 'state' ) );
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
}
