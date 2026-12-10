<?php
/** WP-CLI tools and migration service for isolated SPOTLIGHT 2.0 rehearsals. */
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/spotlight-approval.php';

if ( ! class_exists( __NAMESPACE__ . '\\SpotlightMigration', false ) ) {
final class SpotlightMigration {
	public const SOURCE = '_luna_spotlight_source_category';
	public const BACKUP = 'luna_spotlight_snapshot_v1';

	private bool $locked = false;
	private string $lock_key = '';
	/** Protected writes require a signed and recorded approval. */
	private function assert_write_environment( array $args, bool $legacy ): void {
		if ( 'cli' !== PHP_SAPI ) {
			self::fail( 'Migration writes require a CLI process.' );
		}
		if ( SpotlightApproval::write_required() ) {
			if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'LUNA_SPOTLIGHT_APPROVAL_POLICY' ) || empty( $args['approval'] ) ) {
				self::fail( 'Production/staging migration is disabled pending operator approval.' );
			}
			if ( ! in_array( wp_get_environment_type(), array( 'production', 'staging' ), true ) || ! empty( $args['refresh-snapshot'] ) ) {
				self::fail( 'SPOTLIGHT approval: invalid protected environment or snapshot refresh.' );
			}
			if ( ! defined( 'LUNA_SPOTLIGHT_MIGRATION_FREEZE' ) || true !== LUNA_SPOTLIGHT_MIGRATION_FREEZE
				|| ! defined( 'DISABLE_WP_CRON' ) || true !== DISABLE_WP_CRON ) {
				self::fail( 'SPOTLIGHT approval: freeze scheduling before applying a protected migration.' );
			}
		} elseif ( isset( $args['approval'] ) ) {
			self::fail( 'Protected approvals cannot be used on a rehearsal site.' );
		}
		if ( array_intersect( array_keys( $args ), array( 'allow-production', 'confirm-host', 'backup-verified', 'confirm-token' ) ) ) {
			self::fail( 'SPOTLIGHT approval: legacy production flags cannot authorize migration.' );
		}
		if ( $legacy && Spotlight::active() ) {
			self::fail( 'Requires legacy reads.' );
		}
	}

	private static function fail( string $message ): never {
		throw new \RuntimeException( $message );
	}

	/** A SAVEPOINT survives a statement only inside a caller-owned transaction. */
	private function atomic( callable $operation, string $verb, array $args ): array {
		global $wpdb;
		if ( wp_using_ext_object_cache() ) {
			self::fail( 'Migration requires the persistent object cache to be disabled.' );
		}
		$savepoint = 'spotlight_' . bin2hex( random_bytes( 8 ) );
		$driver = new \mysqli_driver();
		$previous_report_mode = $driver->report_mode;
		$acquired = false;
		$rollback = '';
		$protected = SpotlightApproval::write_required();
		$authorization = null;
		$previous_suppression = $protected ? $wpdb->suppress_errors( true ) : null;
		try {
			// WordPress would otherwise reconnect and replay a write outside the lost transaction.
			$driver->report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;
			$acquired = $this->lock();
			foreach ( array( $wpdb->options, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->termmeta, $wpdb->term_relationships, $wpdb->postmeta, $wpdb->posts ) as $table ) {
				$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
				if ( 'InnoDB' !== $engine ) {
					self::fail( 'InnoDB required for ' . $table );
				}
			}
			self::sql( 'SAVEPOINT ' . $savepoint );
			try {
				self::sql( 'ROLLBACK TO SAVEPOINT ' . $savepoint );
				$nested = true;
			} catch ( \mysqli_sql_exception $error ) {
				if ( 1305 !== $error->getCode() ) {
					throw $error;
				}
				$nested = false;
			}
			if ( $nested && ( $protected || 'stage' !== $verb ) ) {
				// A caller's later rollback cannot restore this process's taxonomy and rewrite objects.
				self::sql( 'RELEASE SAVEPOINT ' . $savepoint );
				self::fail( 'Public migration changes require a standalone transaction.' );
			}
			if ( ! $nested ) {
				self::sql( 'START TRANSACTION' );
			}
			$rollback = $nested ? 'ROLLBACK TO SAVEPOINT ' . $savepoint : 'ROLLBACK';
			if ( $nested ) {
				// A later caller-owned rollback also invalidates the request-local WP cache.
				add_filter( 'query', array( self::class, 'invalidate_on_rollback' ) );
			}
			$before = self::public_options();
			if ( $protected ) {
				$authorization = SpotlightApproval::claim( $verb, $args['approval'], SpotlightApproval::state() );
			}
			$result = $operation();
			if ( $authorization ) {
				$authorization->check_result( SpotlightApproval::state() );
			}
			self::sql( $nested ? 'RELEASE SAVEPOINT ' . $savepoint : 'COMMIT' );
			$rollback = '';
			if ( $authorization ) {
				$authorization->record( 'committed' );
			}
			return $result;
		} catch ( \Throwable $error ) {
			try {
				$authorization?->record( 'stopped' );
			} catch ( \Throwable $audit_error ) {
				// A failed audit append must never prevent transaction recovery.
			}
			if ( $error instanceof \mysqli_sql_exception && in_array( $error->getCode(), array( 2006, 2013, 2055 ), true ) ) {
				// MySQL discards the transaction and releases its locks when the session ends.
				$acquired = false;
				$this->locked = false;
				$this->lock_key = '';
				wp_cache_flush();
				throw new \RuntimeException( 'Migration database connection lost. Inspect persisted state before retrying.', 0, $error );
			}
			try {
				if ( '' !== $rollback ) {
					self::sql( $rollback );
					if ( $nested ) {
						self::sql( 'RELEASE SAVEPOINT ' . $savepoint );
					}
					wp_cache_flush();
					if ( isset( $before ) && self::public_options() !== $before ) {
						self::fail( 'Persisted activation, path or rewrite options differ from their original state.' );
					}
					unregister_taxonomy( Spotlight::TAX );
					Spotlight::register();
					global $wp_rewrite;
					$wp_rewrite->rules = get_option( 'rewrite_rules', array() );
				}
			} catch ( \Throwable $recovery ) {
				throw new \RuntimeException( 'Recovery failed: ' . $recovery->getMessage() . ' after ' . $error->getMessage(), 0, $error );
			}
			throw $error;
		} finally {
			try {
				if ( $acquired ) {
					$this->unlock();
				}
			} finally {
				$driver->report_mode = $previous_report_mode;
				if ( null !== $previous_suppression ) {
					$wpdb->suppress_errors( $previous_suppression );
				}
			}
		}
	}

	private static function public_options(): array {
		return array( get_option( Spotlight::VERSION ), get_option( Spotlight::PATHS ), get_option( 'rewrite_rules' ) );
	}

	public static function invalidate_on_rollback( string $query ): string {
		if ( preg_match( '/^\s*ROLLBACK\b/i', $query ) ) {
			wp_cache_flush();
		}
		return $query;
	}

	private static function sql( string $query ): void {
		global $wpdb;
		if ( false === $wpdb->query( $query ) ) {
			self::fail( 'Migration SQL failed: ' . $wpdb->last_error );
		}
	}

	private static function warn( string $message ): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::warning( $message );
		}
	}

	private static function log( string $message ): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::log( $message );
		}
	}

	private static function line( string $message ): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::line( $message );
		}
	}

	public function lock(): bool {
		global $wpdb;
		if ( $this->locked ) {
			return false;
		}
		$key = 'luna_spotlight_' . md5( DB_NAME . $wpdb->prefix );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) ) {
			self::fail( 'Another migration is running.' );
		}
		$this->locked   = true;
		$this->lock_key = $key;
		return true;
	}

	public function unlock(): void {
		global $wpdb;
		if ( ! $this->locked || '' === $this->lock_key ) {
			return;
		}
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock_key ) ) ) {
			self::fail( 'Could not release the owned migration lock. Inspect the database connection.' );
		}
		$this->locked   = false;
		$this->lock_key = '';
	}

	private static function checked( $result ) {
		if ( false === $result ) {
			self::fail( 'WordPress database write failed.' );
		}
		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_message() );
		}
		return $result;
	}

	/**
	 * @return int[]
	 */
	private static function members( int $id, string $taxonomy ): array {
		$ids = array_map( 'intval', self::checked( get_objects_in_term( $id, $taxonomy ) ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Inspect legacy spotlight categories, staged terms, collisions, and orphans without writing.
	 *
	 * @return array{
	 *   environment: string,
	 *   active: bool,
	 *   root_category_id: int,
	 *   root_only_post_ids: int[],
	 *   orphan_categories: int[],
	 *   orphan_spotlight_terms: array<int, array{term_id: int, slug: string, source_category_id: int}>,
	 *   rows: array<int, array{name: string, slug: string, description: string, url: string, color: string, ids: int[], target_state: string, target_featured: int}>
	 * }
	 */
	public static function inspect( bool $strict = true, bool $emit_warnings = true ): array {
		$parents           = self::checked( get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'id=>parent' ) ) );
		$orphan_categories = array();
		foreach ( $parents as $id => $parent ) {
			if ( $parent && ! isset( $parents[ $parent ] ) ) {
				$orphan_categories[] = (int) $id;
				if ( $strict ) {
					self::fail( 'Orphan category: ' . $id );
				}
			}
		}

		$root = get_category_by_slug( 'spotlight' );
		$mapped                 = self::checked( get_terms( array( 'taxonomy' => Spotlight::TAX, 'hide_empty' => false, 'meta_key' => self::SOURCE ) ) );
		$mapped_ids             = array();
		$orphan_spotlight_terms = array();
		foreach ( $mapped as $term ) {
			$source_id = (int) get_term_meta( $term->term_id, self::SOURCE, true );
			if ( isset( $mapped_ids[ $source_id ] ) ) {
				self::fail( 'Multiple terms mapped to category: ' . $source_id );
			}
			$mapped_ids[ $source_id ] = $term->slug;
			if ( ! $root || ! isset( $parents[ $source_id ] ) || (int) $parents[ $source_id ] !== (int) $root->term_id ) {
				$orphan_spotlight_terms[] = array(
					'term_id'            => (int) $term->term_id,
					'slug'               => (string) $term->slug,
					'source_category_id' => $source_id,
				);
			}
		}

		$rows      = array();
		$root_only = array();
		if ( $root instanceof \WP_Term ) {
			$children  = self::checked( get_terms( array( 'taxonomy' => 'category', 'child_of' => $root->term_id, 'hide_empty' => false ) ) );
			$root_only = self::members( (int) $root->term_id, 'category' );
			foreach ( $children as $term ) {
				if ( (int) $term->parent !== (int) $root->term_id ) {
					self::fail( 'Unexpected nested category: ' . $term->term_id );
				}
				$existing = get_term_by( 'slug', $term->slug, Spotlight::TAX );
				if ( isset( $mapped_ids[ $term->term_id ] ) && $term->slug !== $mapped_ids[ $term->term_id ] ) {
					self::fail( 'Mapped term slug changed: ' . $term->term_id );
				}
				if ( $existing && (int) get_term_meta( $existing->term_id, self::SOURCE, true ) !== (int) $term->term_id ) {
					self::fail( 'Unmapped slug collision: ' . $term->slug );
				}
				$ids       = self::members( (int) $term->term_id, 'category' );
				$root_only = array_values( array_diff( $root_only, $ids ) );
				$has_posts = (int) $term->count > 0;
				$rows[ (int) $term->term_id ] = array(
					'name'            => (string) $term->name,
					'slug'            => (string) $term->slug,
					'description'     => (string) $term->description,
					'url'             => (string) self::checked( get_term_link( $term ) ),
					'color'           => sanitize_hex_color( (string) get_term_meta( $term->term_id, '_m3_color', true ) ) ?: '',
					'ids'             => $ids,
					'target_state'    => $has_posts ? 'published' : 'draft',
					'target_featured' => $has_posts ? 1 : 0,
				);
			}
		}

		if ( $emit_warnings && array() !== $root_only ) {
			self::warn( 'Parent-only object IDs: ' . implode( ',', $root_only ) );
		}
		if ( $strict && $orphan_spotlight_terms ) {
			self::fail( 'Orphan spotlight source mapping.' );
		}
		if ( $emit_warnings && array() !== $orphan_spotlight_terms ) {
			self::warn( 'Orphan spotlight terms referencing missing source categories: ' . count( $orphan_spotlight_terms ) );
		}

		return array(
			'environment'            => wp_get_environment_type(),
			'active'                 => Spotlight::active(),
			'root_category_id'       => $root instanceof \WP_Term ? (int) $root->term_id : 0,
			'root_only_post_ids'     => $root_only,
			'orphan_categories'      => $orphan_categories,
			'orphan_spotlight_terms' => $orphan_spotlight_terms,
			'rows'                   => $rows,
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function snapshot(): array {
		return self::inspect( true, ! SpotlightApproval::write_required() )['rows'];
	}

	/**
	 * Build normalized legacy path map from a snapshot, rejecting ambiguous paths.
	 *
	 * @param array<int, array<string, mixed>> $rows Snapshot rows keyed by source category ID.
	 * @return array<string, int>
	 */
	private static function build_legacy_paths( array $rows ): array {
		$paths = array();
		foreach ( $rows as $id => $row ) {
			$path = Spotlight::path_key( (string) ( $row['url'] ?? '' ) );
			if ( '' === $path ) {
				self::fail( 'Empty legacy path for category: ' . $id );
			}
			if ( isset( $paths[ $path ] ) ) {
				self::fail( 'Ambiguous legacy URL: ' . (string) $row['url'] );
			}
			$paths[ $path ] = (int) $id;
		}
		return $paths;
	}

	/**
	 * Print the source inventory and detect collisions/orphans without writes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp luna spotlight audit
	 */
	public function audit( array $args = array(), array $assoc_args = array() ): array {
		if ( ! empty( $assoc_args['approval-state'] ) ) {
			$report = array( 'target' => SpotlightApproval::identity(), 'state' => SpotlightApproval::state() );
			self::line( wp_json_encode( $report, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
			return $report;
		}
		$report = self::inspect( true );
		self::line( wp_json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		return $report;
	}

	/**
	 * Rehearse a copy of legacy SPOTLIGHT categories into luna_spotlight, keeping legacy reads active.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Preview planned creations and memberships without modifying the database.
	 *
	 * [--refresh-snapshot]
	 * : Replace an existing rehearsal snapshot when legacy categories changed intentionally before activation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp luna spotlight stage --dry-run
	 *     wp luna spotlight stage
	 */
	public function stage( array $args = array(), array $assoc_args = array() ): array {
		unset( $args );
		$dry_run = ! empty( $assoc_args['dry-run'] );
		$refresh = ! empty( $assoc_args['refresh-snapshot'] );

		if ( $dry_run ) {
			if ( Spotlight::active() ) {
				self::fail( 'Requires legacy reads to preview staging.' );
			}
		} else {
			$this->assert_write_environment( $assoc_args, true );
		}

		$rows    = self::snapshot();
		$summary = array(
			'dry_run'         => $dry_run,
			'terms_total'     => count( $rows ),
			'terms_to_create' => 0,
			'terms_existing'  => 0,
			'links_to_add'    => 0,
			'items'           => array(),
		);

		foreach ( $rows as $source => $row ) {
			foreach ( $row['ids'] as $post_id ) {
				if ( 'post' !== get_post_type( $post_id ) ) {
					self::fail( 'Unsupported object ID: ' . $post_id );
				}
			}
			$existing = get_term_by( 'slug', $row['slug'], Spotlight::TAX );
			$changes = $existing ? self::membership_plan( (int) $existing->term_id, $row['ids'] ) : array( 'add' => $row['ids'], 'remove' => array() );
			$to_add = $changes['add'];
			if ( $existing ) {
				++$summary['terms_existing'];
			} else {
				++$summary['terms_to_create'];
			}
			$summary['links_to_add'] += count( $to_add );
			$summary['items'][ $source ] = array(
				'slug'          => $row['slug'],
				'action'        => $existing ? 'reuse' : 'create',
				'target_state'  => $row['target_state'],
				'target_featured' => $row['target_featured'],
				'total_posts'   => count( $row['ids'] ),
				'links_to_remove' => count( $changes['remove'] ),
				'links_to_add'  => count( $to_add ),
			);
		}

		if ( $dry_run ) {
			$existing_backup = get_option( self::BACKUP, null );
			$summary['snapshot_conflict'] = ( null !== $existing_backup && $existing_backup !== $rows );
			self::line( wp_json_encode( $summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
			return $summary;
		}

		return $this->atomic( function () use ( $assoc_args, $refresh, $summary ) {
			$this->assert_write_environment( $assoc_args, true );
			return $this->stage_rows( $refresh, $summary );
		}, 'stage', $assoc_args );
	}

	/** Plan only changes owned by the importer. Target-side edits take precedence. */
	private static function membership_plan( int $id, array $source_ids ): array {
		$before = self::members( $id, Spotlight::TAX );
		$owned = get_term_meta( $id, '_luna_spotlight_imported_ids', true );
		$owned = is_array( $owned ) ? $owned : array();
		$changes = array( 'add' => array(), 'remove' => array(), 'owned' => array() );
		foreach ( array_unique( array_merge( $source_ids, $before, $owned ) ) as $post_id ) {
			$present = in_array( $post_id, $before, true );
			$source_has = in_array( $post_id, $source_ids, true );
			$was_owned = in_array( $post_id, $owned, true );
			$intent = get_post_meta( $post_id, Spotlight::intent_key( $id ), true );
			if ( 'include' === $intent || 'exclude' === $intent ) {
				if ( $present !== ( 'include' === $intent ) ) {
					self::fail( "Editorial membership conflict: term $id, post $post_id." );
				}
				continue;
			}
			if ( ( $present && ! $was_owned ) || ( ! $present && $was_owned && get_post( $post_id ) ) ) {
				self::fail( "Unknown membership provenance: term $id, post $post_id. Resolve the relationship before migrating." );
			}
			if ( $source_has ) {
				$changes['owned'][] = $post_id;
			}
			if ( $present !== $source_has ) {
				$changes[ $source_has ? 'add' : 'remove' ][] = $post_id;
			}
		}
		return $changes;
	}

	private function stage_rows( bool $refresh, array $summary ): array {
		$rows = self::snapshot();
		if ( $refresh ) {
			update_option( self::BACKUP, $rows, false );
		} else {
			add_option( self::BACKUP, $rows, '', false );
		}
		if ( $rows !== get_option( self::BACKUP ) ) {
			self::fail( 'Source changed since backup. Review before resuming (or pass --refresh-snapshot).' );
		}

		foreach ( $rows as $source => $row ) {
			$term = get_term_by( 'slug', $row['slug'], Spotlight::TAX );
			if ( ! $term ) {
				$created = self::checked(
					wp_insert_term(
						$row['name'],
						Spotlight::TAX,
						array(
							'slug'        => $row['slug'],
							'description' => $row['description'],
						)
					)
				);
				$id = (int) $created['term_id'];
				if ( ! self::checked( add_term_meta( $id, self::SOURCE, $source, true ) ) ) {
					self::fail( 'Could not record source mapping.' );
				}
				self::checked( add_term_meta( $id, '_luna_spotlight_source_url', $row['url'], true ) );
				self::checked( add_term_meta( $id, '_m3_color', sanitize_hex_color( (string) $row['color'] ) ?: '', true ) );
				self::checked( add_term_meta( $id, Spotlight::STATE, $row['target_state'], true ) );
				self::checked( add_term_meta( $id, '_luna_spotlight_featured', $row['target_featured'], true ) );
			} else {
				$id = (int) $term->term_id;
			}

			$source_ids = $row['ids'];
			foreach ( $source_ids as $post_id ) {
				if ( 'post' !== get_post_type( $post_id ) ) {
					self::fail( 'Unsupported object ID: ' . $post_id );
				}
			}
			$changes = self::membership_plan( $id, $source_ids );
			foreach ( $changes['remove'] as $post_id ) {
				self::checked( wp_remove_object_terms( $post_id, $id, Spotlight::TAX ) );
				delete_post_meta( $post_id, Spotlight::intent_key( $id ) );
			}
			foreach ( $changes['add'] as $post_id ) {
				self::checked( wp_set_object_terms( $post_id, array( $id ), Spotlight::TAX, true ) );
				delete_post_meta( $post_id, Spotlight::intent_key( $id ) );
			}
			$owned = $changes['owned'];
			update_term_meta( $id, '_luna_spotlight_imported_ids', $owned );
			if ( get_term_meta( $id, '_luna_spotlight_imported_ids', true ) !== $owned ) {
				self::fail( 'Could not persist migration provenance.' );
			}
		}
		$check = $this->verify_state();
		if ( ! $check['ok'] ) {
			self::fail( implode( '; ', $check['errors'] ) );
		}

		return $summary;
	}

	/**
	 * Switch an isolated rehearsal site to verified luna_spotlight terms.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Validate prerequisites and show the legacy URL redirect mapping without switching.
	 *
	 * [--refresh-snapshot]
	 * : Pass through to stage() to refresh an outdated pre-activation snapshot.
	 *
	 * ## EXAMPLES
	 *
	 *     wp luna spotlight activate --dry-run
	 *     wp luna spotlight activate
	 */
	public function activate( array $args = array(), array $assoc_args = array() ): array {
		unset( $args );
		$dry_run = ! empty( $assoc_args['dry-run'] );

		if ( $dry_run ) {
			if ( Spotlight::active() ) {
				self::fail( 'Requires legacy reads to preview activation.' );
			}
		} else {
			$this->assert_write_environment( $assoc_args, true );
		}
		if ( ! get_option( 'permalink_structure' ) || get_page_by_path( 'spotlight' ) ) {
			self::fail( 'Pretty permalinks and an unoccupied spotlight page path are required.' );
		}

		if ( $dry_run ) {
			$stage = $this->stage( array(), array( 'dry-run' => true ) );
			$rows  = self::snapshot();
			$paths = self::build_legacy_paths( $rows );
			$plan  = array(
				'dry_run'      => true,
				'stage'        => $stage,
				'legacy_paths' => $paths,
			);
			self::line( wp_json_encode( $plan, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
			return $plan;
		}

		return $this->atomic( function () use ( $assoc_args ) {
			$this->assert_write_environment( $assoc_args, true );
			$this->stage_rows( ! empty( $assoc_args['refresh-snapshot'] ), array() );
			$backup = (array) get_option( self::BACKUP, array() );
			$paths  = self::build_legacy_paths( $backup );

			update_option( Spotlight::PATHS, $paths, false );
			update_option( Spotlight::VERSION, 1, false );
			delete_transient( 'node_spotlight_categories_cache' );
			unregister_taxonomy( Spotlight::TAX );
			Spotlight::register();
			flush_rewrite_rules( false );
			$rules = get_option( 'rewrite_rules' );
			if ( ! is_array( $rules ) || ! $rules || $rules !== $GLOBALS['wp_rewrite']->rules ) {
				self::fail( 'Rewrite state does not match migration mode.' );
			}

			if ( ! Spotlight::active() || get_option( Spotlight::PATHS ) !== $paths ) {
				self::fail( 'Could not persist activation state.' );
			}
			$verification = $this->verify_state();
			if ( ! $verification['ok'] ) {
				self::fail( 'Post-activation verification failed: ' . implode( '; ', $verification['errors'] ) );
			}
			self::log( sprintf( 'SPOTLIGHT 2.0 activated (%d legacy paths mapped).', count( $paths ) ) );
			return $verification;
		}, 'activate', $assoc_args );
	}

	/**
	 * Compare legacy categories against migrated luna_spotlight terms and redirect mappings.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_state(): array {
		$inspection = self::inspect( false, ! SpotlightApproval::write_required() );
		$rows       = $inspection['rows'];
		$errors     = array();
		$compared   = array();

		if ( array() !== $inspection['orphan_categories'] ) {
			$errors[] = 'Orphan categories detected: ' . implode( ',', $inspection['orphan_categories'] );
		}
		if ( array() !== $inspection['orphan_spotlight_terms'] ) {
			$errors[] = 'Orphan spotlight terms detected: ' . count( $inspection['orphan_spotlight_terms'] );
		}

		$paths = (array) get_option( Spotlight::PATHS, array() );
		foreach ( $rows as $source_id => $row ) {
			$terms = self::checked(
				get_terms(
					array(
						'taxonomy'   => Spotlight::TAX,
						'hide_empty' => false,
						'meta_key'   => self::SOURCE,
						'meta_value' => $source_id,
					)
				)
			);
			if ( 1 !== count( $terms ) ) {
				$errors[] = sprintf( 'Source category %d (%s) mapped term count is %d', $source_id, $row['slug'], count( $terms ) );
				continue;
			}
			$term    = $terms[0];
			$after   = self::members( (int) $term->term_id, Spotlight::TAX );
			$missing = array_values( array_diff( $row['ids'], $after ) );
			$extra   = array_values( array_diff( $after, $row['ids'] ) );
			$missing = array_values( array_filter( $missing, static fn( $post_id ) => 'exclude' !== get_post_meta( $post_id, Spotlight::intent_key( $term->term_id ), true ) ) );
			foreach ( $extra as $post_id ) {
				if ( 'include' !== get_post_meta( $post_id, Spotlight::intent_key( $term->term_id ), true ) ) {
					$errors[] = "Unknown extra membership: term {$term->term_id}, post $post_id.";
				}
			}
			if ( array() !== $missing ) {
				$errors[] = sprintf( 'Source category %d missing %d post memberships', $source_id, count( $missing ) );
			}
			$legacy_path = Spotlight::path_key( $row['url'] );
			$path_mapped = isset( $paths[ $legacy_path ] ) && (int) $paths[ $legacy_path ] === $source_id;
			if ( Spotlight::active() && ! $path_mapped ) {
				$errors[] = sprintf( 'Missing legacy path map for %s (category %d)', $legacy_path, $source_id );
			}
			$compared[ $source_id ] = array(
				'term_id'        => (int) $term->term_id,
				'slug'           => (string) $term->slug,
				'state'          => (string) get_term_meta( $term->term_id, Spotlight::STATE, true ),
				'legacy_count'   => count( $row['ids'] ),
				'migrated_count' => count( $after ),
				'missing_posts'  => $missing,
				'extra_posts'    => $extra,
				'path_mapped'    => $path_mapped,
			);
		}

		return array(
			'ok'                 => array() === $errors,
			'active'             => Spotlight::active(),
			'legacy_total'       => count( $rows ),
			'compared_total'     => count( $compared ),
			'legacy_paths_count' => count( $paths ),
			'root_only_post_ids' => $inspection['root_only_post_ids'],
			'errors'             => $errors,
			'items'              => $compared,
		);
	}

	/**
	 * Verify pre/post migration counts, memberships, orphans, and redirect mappings.
	 *
	 * ## EXAMPLES
	 *
	 *     wp luna spotlight verify
	 */
	public function verify(): array {
		$report = $this->verify_state();
		self::line( wp_json_encode( $report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		if ( ! $report['ok'] ) {
			self::fail( 'SPOTLIGHT verification failed with ' . count( $report['errors'] ) . ' error(s).' );
		}
		return $report;
	}

	/**
	 * Restore legacy reads, keeping both sets of relationships for inspection.
	 *
	 * ## OPTIONS
	 *
	 * [--allow-production]
	 * : Reserved for a future approved production workflow. Currently rejected.
	 *
	 * ## EXAMPLES
	 *
	 *     wp luna spotlight rollback
	 */
	public function rollback( array $args = array(), array $assoc_args = array() ): array {
		unset( $args );
		$this->assert_write_environment( $assoc_args, false );
		return $this->atomic( function () {
			delete_option( Spotlight::VERSION );
			delete_transient( 'node_spotlight_categories_cache' );
			unregister_taxonomy( Spotlight::TAX );
			Spotlight::register();
			flush_rewrite_rules( false );
			$rules = get_option( 'rewrite_rules' );
			if ( ! is_array( $rules ) || ! $rules || $rules !== $GLOBALS['wp_rewrite']->rules ) {
				self::fail( 'Rewrite state does not match migration mode.' );
			}
			if ( Spotlight::active() ) {
				self::fail( 'Could not restore legacy reads.' );
			}
			self::log( 'SPOTLIGHT 2.0 rolled back to legacy category reads (staged terms preserved).' );
			return array( 'active' => Spotlight::active() );
		}, 'rollback', $assoc_args );
	}
}
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! defined( 'LUMINOUS_CORE_SPOTLIGHT_CLI_REGISTERED' ) ) {
	define( 'LUMINOUS_CORE_SPOTLIGHT_CLI_REGISTERED', true );
	$service = new SpotlightMigration();
	foreach ( array( 'audit', 'stage', 'activate', 'verify', 'rollback' ) as $command ) {
		$options = 'audit' === $command ? array( array( 'type' => 'flag', 'name' => 'approval-state', 'optional' => true ) ) : array();
		if ( in_array( $command, array( 'stage', 'activate', 'rollback' ), true ) ) {
			$options[] = array( 'type' => 'assoc', 'name' => 'approval', 'optional' => true );
			foreach ( array( 'allow-production' => 'flag', 'confirm-host' => 'assoc', 'backup-verified' => 'assoc', 'confirm-token' => 'assoc' ) as $name => $type ) {
				$options[] = array( 'type' => $type, 'name' => $name, 'optional' => true );
			}
			if ( 'rollback' !== $command ) {
				foreach ( array( 'dry-run', 'refresh-snapshot' ) as $name ) {
					$options[] = array( 'type' => 'flag', 'name' => $name, 'optional' => true );
				}
			}
		}
		\WP_CLI::add_command( 'luna spotlight ' . $command, static function ( $args, $flags ) use ( $service, $command ) {
			try {
				$service->$command( $args, $flags );
			} catch ( \Throwable $error ) {
				$protected = SpotlightApproval::write_required() && in_array( $command, array( 'stage', 'activate', 'rollback' ), true ) && empty( $flags['dry-run'] );
				$message = $error->getMessage();
				if ( $protected && ! str_starts_with( $message, 'SPOTLIGHT approval: ' ) && ! str_starts_with( $message, 'Production/staging migration is disabled' ) ) {
					$message = 'Protected migration stopped. Inspect the ledger and persisted state before any further write.';
				}
				\WP_CLI::error( $message );
			}
		}, array( 'synopsis' => $options ) );
	}
}
