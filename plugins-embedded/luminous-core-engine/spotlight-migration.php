<?php
/** WP-CLI tools for isolated migration rehearsals. */
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'WP_CLI' ) && WP_CLI || exit;

final class SpotlightMigration {
	private const SOURCE = '_luna_spotlight_source_category';
	private bool $locked = false;

	private function lock(): void {
		global $wpdb;
		if ( $this->locked ) {
			return;
		}
		$key = 'luna_spotlight_' . md5( DB_NAME . $wpdb->prefix );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) ) {
			\WP_CLI::error( 'Another migration is running.' );
		}
		$this->locked = true;
		// The database also releases the lock if the CLI process is interrupted.
		register_shutdown_function( static function () use ( $wpdb, $key ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		} );
	}

	private const BACKUP = 'luna_spotlight_snapshot_v1';

	private static function checked( $result ) {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		return $result;
	}

	private static function members( int $id, string $taxonomy ): array {
		$ids = array_map( 'intval', self::checked( get_objects_in_term( $id, $taxonomy ) ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	private static function snapshot(): array {
		$parents = self::checked( get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'id=>parent' ) ) );
		foreach ( $parents as $id => $parent ) {
			if ( $parent && ! isset( $parents[ $parent ] ) ) {
				\WP_CLI::error( 'Orphan category: ' . $id );
			}
		}
		$root = get_category_by_slug( 'spotlight' );
		$rows = array();
		if ( ! $root ) {
			return $rows;
		}
		$children = self::checked( get_terms( array( 'taxonomy' => 'category', 'child_of' => $root->term_id, 'hide_empty' => false ) ) );
		$mapped = self::checked( get_terms( array( 'taxonomy' => Spotlight::TAX, 'hide_empty' => false, 'meta_key' => self::SOURCE ) ) );
		$mapped_ids = array();
		foreach ( $mapped as $term ) {
			$id = (int) get_term_meta( $term->term_id, self::SOURCE, true );
			if ( isset( $mapped_ids[ $id ] ) ) {
				\WP_CLI::error( 'Multiple terms mapped to category: ' . $id );
			}
			$mapped_ids[ $id ] = $term->slug;
		}
		$root_only = self::members( $root->term_id, 'category' );
		foreach ( $children as $term ) {
			if ( (int) $term->parent !== (int) $root->term_id ) {
				\WP_CLI::error( 'Unexpected nested category: ' . $term->term_id );
			}
			$existing = get_term_by( 'slug', $term->slug, Spotlight::TAX );
			if ( isset( $mapped_ids[ $term->term_id ] ) && $term->slug !== $mapped_ids[ $term->term_id ] ) {
				\WP_CLI::error( 'Mapped term slug changed: ' . $term->term_id );
			}
			if ( $existing && (int) get_term_meta( $existing->term_id, self::SOURCE, true ) !== (int) $term->term_id ) {
				\WP_CLI::error( 'Unmapped slug collision: ' . $term->slug );
			}
			$ids = self::members( $term->term_id, 'category' );
			$root_only = array_diff( $root_only, $ids );
			$rows[ $term->term_id ] = array(
				'name' => $term->name, 'slug' => $term->slug, 'description' => $term->description,
				'url' => self::checked( get_term_link( $term ) ), 'color' => get_term_meta( $term->term_id, '_m3_color', true ), 'ids' => $ids,
			);
		}
		if ( $root_only ) {
			\WP_CLI::warning( 'Parent-only object IDs: ' . implode( ',', $root_only ) );
		}
		return $rows;
	}

	/** Print the source snapshot and detect collisions without writes. */
	public function audit(): void {
		\WP_CLI::line( wp_json_encode( self::snapshot(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	}

	/** Rehearse a copy, keeping legacy reads active. */
	public function stage(): void {
		if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || Spotlight::active() ) {
			\WP_CLI::error( 'Requires an isolated local/development site with legacy reads.' );
		}
		$this->lock();
		$rows = self::snapshot();
		add_option( self::BACKUP, $rows, '', false );
		if ( $rows !== get_option( self::BACKUP ) ) {
			\WP_CLI::error( 'Source changed since backup. Review before resuming.' );
		}
		foreach ( $rows as $source => $row ) {
			$term = get_term_by( 'slug', $row['slug'], Spotlight::TAX );
			if ( ! $term ) {
				global $wpdb;
				$wpdb->query( 'START TRANSACTION' );
				$created = self::checked( wp_insert_term( $row['name'], Spotlight::TAX, array( 'slug' => $row['slug'], 'description' => $row['description'] ) ) );
				$id = (int) $created['term_id'];
				if ( ! self::checked( add_term_meta( $id, self::SOURCE, $source, true ) ) ) {
					\WP_CLI::error( 'Could not record source mapping.' );
				}
				self::checked( add_term_meta( $id, '_luna_spotlight_source_url', $row['url'], true ) );
				self::checked( add_term_meta( $id, '_m3_color', sanitize_hex_color( $row['color'] ), true ) );
				self::checked( add_term_meta( $id, Spotlight::STATE, 'published', true ) );
				self::checked( add_term_meta( $id, '_luna_spotlight_featured', 1, true ) );
				$wpdb->query( 'COMMIT' );
			} else {
				$id = $term->term_id;
			}
			foreach ( array_chunk( array_diff( $row['ids'], self::members( $id, Spotlight::TAX ) ), 100 ) as $batch ) {
				foreach ( $batch as $post_id ) {
					if ( 'post' !== get_post_type( $post_id ) ) {
						\WP_CLI::error( 'Unsupported object ID: ' . $post_id );
					}
					self::checked( wp_set_object_terms( $post_id, array( $id ), Spotlight::TAX, true ) );
				}
			}
			if ( $row['ids'] !== self::members( $id, Spotlight::TAX ) ) {
				\WP_CLI::error( 'Membership mismatch: ' . $source );
			}
			\WP_CLI::log( sprintf( '%d -> %d: %d memberships verified', $source, $id, count( $row['ids'] ) ) );
		}
	}
	/** Switch an isolated rehearsal site to verified terms. */
	public function activate(): void {
		$this->stage();
		if ( ! get_option( 'permalink_structure' ) || get_page_by_path( 'spotlight' ) ) {
			\WP_CLI::error( 'Pretty permalinks and an unoccupied spotlight page path are required.' );
		}
		$paths = array();
		foreach ( get_option( self::BACKUP, array() ) as $id => $row ) {
			$path = Spotlight::path_key( $row['url'] );
			if ( isset( $paths[ $path ] ) ) {
				\WP_CLI::error( 'Ambiguous legacy URL: ' . $row['url'] );
			}
			$paths[ $path ] = (int) $id;
		}
		update_option( Spotlight::PATHS, $paths, false );
		update_option( Spotlight::VERSION, 1, false );
		unregister_taxonomy( Spotlight::TAX );
		Spotlight::register();
		flush_rewrite_rules( false );
	}

	/** Restore legacy reads, keeping both sets of relationships for inspection. */
	public function rollback(): void {
		if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			\WP_CLI::error( 'Requires an isolated local/development site.' );
		}
		$this->lock();
		delete_option( Spotlight::VERSION );
		delete_transient( 'node_spotlight_categories_cache' );
		unregister_taxonomy( Spotlight::TAX );
		Spotlight::register();
		flush_rewrite_rules( false );
	}

}

\WP_CLI::add_command( 'luna spotlight', SpotlightMigration::class );
