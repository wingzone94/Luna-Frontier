<?php
/** WP-CLI tools and migration service for isolated SPOTLIGHT 2.0 rehearsals. */
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\SpotlightMigration', false ) ) {
final class SpotlightMigration {
	public const SOURCE = '_luna_spotlight_source_category';
	public const BACKUP = 'luna_spotlight_snapshot_v1';

	private bool $locked = false;
	private string $lock_key = '';
	private ?string $test_environment = null;

	/**
	 * @param string|null $test_environment Test-only environment override; ignored outside WP_TESTS_DOMAIN.
	 */
	public function __construct( ?string $test_environment = null ) {
		if ( null !== $test_environment && defined( 'WP_TESTS_DOMAIN' ) && WP_TESTS_DOMAIN ) {
			$this->test_environment = $test_environment;
		}
	}

	public function environment_type(): string {
		return $this->test_environment ?? wp_get_environment_type();
	}

	/**
	 * Compute the deterministic 16-char approval token bound to host, UTC date, and backup filename.
	 */
	public static function production_token( string $host, string $backup_path, ?string $utc_date = null ): string {
		$date = $utc_date ?? gmdate( 'Y-m-d' );
		return substr( hash( 'sha256', 'luna-spotlight-prod|' . strtolower( trim( $host ) ) . '|' . $date . '|' . basename( $backup_path ) ), 0, 16 );
	}

	/**
	 * Enforce environment safety: local/development allowed by default; production/staging require all four explicit gates.
	 *
	 * @param array<string, mixed> $assoc_args CLI flags.
	 */
	private function assert_write_environment( string $command, array $assoc_args, bool $require_legacy ): void {
		if ( $require_legacy && Spotlight::active() ) {
			self::fail( 'Requires an isolated local/development site with legacy reads.' );
		}
		$env = $this->environment_type();
		if ( in_array( $env, array( 'local', 'development' ), true ) ) {
			return;
		}

		// Non-local environments are blocked unless ALL four explicit production safety gates are satisfied.
		if ( empty( $assoc_args['allow-production'] ) ) {
			self::fail( 'Requires an isolated local/development site' . ( $require_legacy ? ' with legacy reads.' : '.' ) );
		}

		$expected_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$confirm_host  = strtolower( trim( (string) ( $assoc_args['confirm-host'] ?? '' ) ) );
		if ( '' === $expected_host || $confirm_host !== $expected_host ) {
			self::fail( 'Production gate failed: --confirm-host must exactly match site host (' . $expected_host . ').' );
		}

		$backup_path = trim( (string) ( $assoc_args['backup-verified'] ?? '' ) );
		if ( '' === $backup_path || ! is_file( $backup_path ) || ! is_readable( $backup_path ) || (int) filesize( $backup_path ) <= 0 ) {
			self::fail( 'Production gate failed: --backup-verified must point to an existing, non-empty readable backup file.' );
		}
		$mtime = (int) filemtime( $backup_path );
		if ( $mtime <= 0 || ( time() - $mtime ) > DAY_IN_SECONDS ) {
			self::fail( 'Production gate failed: backup file must be created within the last 24 hours.' );
		}

		$provided_token = strtolower( trim( (string) ( $assoc_args['confirm-token'] ?? '' ) ) );
		$expected_token = self::production_token( $expected_host, $backup_path );
		if ( '' === $provided_token || ! hash_equals( $expected_token, $provided_token ) ) {
			self::fail( 'Production gate failed: invalid --confirm-token.' );
		}

		self::log(
			wp_json_encode(
				array(
					'event'         => 'luna_spotlight_production_gate_passed',
					'timestamp_utc' => gmdate( 'c' ),
					'command'       => $command,
					'environment'   => $env,
					'host'          => $expected_host,
					'backup_file'   => basename( $backup_path ),
					'backup_bytes'  => (int) filesize( $backup_path ),
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	private static function fail( string $message ): never {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::error( $message );
		}
		throw new \RuntimeException( $message );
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
		// The database also releases the lock if the CLI process is interrupted.
		register_shutdown_function(
			static function () use ( $wpdb, $key ): void {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
			}
		);
		return true;
	}

	public function unlock(): void {
		global $wpdb;
		if ( ! $this->locked || '' === $this->lock_key ) {
			return;
		}
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock_key ) );
		$this->locked   = false;
		$this->lock_key = '';
	}

	private static function checked( $result ) {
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
	public static function inspect( bool $strict = true ): array {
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

		$mapped                 = self::checked( get_terms( array( 'taxonomy' => Spotlight::TAX, 'hide_empty' => false, 'meta_key' => self::SOURCE ) ) );
		$mapped_ids             = array();
		$orphan_spotlight_terms = array();
		foreach ( $mapped as $term ) {
			$source_id = (int) get_term_meta( $term->term_id, self::SOURCE, true );
			if ( isset( $mapped_ids[ $source_id ] ) ) {
				self::fail( 'Multiple terms mapped to category: ' . $source_id );
			}
			$mapped_ids[ $source_id ] = $term->slug;
			if ( $source_id > 0 && ! isset( $parents[ $source_id ] ) ) {
				$orphan_spotlight_terms[] = array(
					'term_id'            => (int) $term->term_id,
					'slug'               => (string) $term->slug,
					'source_category_id' => $source_id,
				);
			}
		}

		$root      = get_category_by_slug( 'spotlight' );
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

		if ( array() !== $root_only ) {
			self::warn( 'Parent-only object IDs: ' . implode( ',', $root_only ) );
		}
		if ( array() !== $orphan_spotlight_terms ) {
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
		return self::inspect( true )['rows'];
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
	public function audit(): array {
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
			$this->assert_write_environment( 'stage', $assoc_args, true );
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
			$to_add   = $existing ? array_values( array_diff( $row['ids'], self::members( (int) $existing->term_id, Spotlight::TAX ) ) ) : $row['ids'];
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
				'links_to_add'  => count( $to_add ),
			);
		}

		if ( $dry_run ) {
			$existing_backup = get_option( self::BACKUP, null );
			$summary['snapshot_conflict'] = ( null !== $existing_backup && $existing_backup !== $rows );
			self::line( wp_json_encode( $summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
			return $summary;
		}

		$acquired = $this->lock();
		try {
			$rows = self::snapshot();
			if ( $refresh ) {
				update_option( self::BACKUP, $rows, false );
			} else {
				add_option( self::BACKUP, $rows, '', false );
				if ( $rows !== get_option( self::BACKUP ) ) {
					self::fail( 'Source changed since backup. Review before resuming (or pass --refresh-snapshot).' );
				}
			}

			foreach ( $rows as $source => $row ) {
				$term = get_term_by( 'slug', $row['slug'], Spotlight::TAX );
				if ( ! $term ) {
					global $wpdb;
					$nested = 0 === (int) $wpdb->get_var( 'SELECT @@autocommit' );
					$wpdb->query( $nested ? 'SAVEPOINT luna_spotlight_stage' : 'START TRANSACTION' );
					try {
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
						$wpdb->query( $nested ? 'RELEASE SAVEPOINT luna_spotlight_stage' : 'COMMIT' );
					} catch ( \Throwable $error ) {
						$wpdb->query( $nested ? 'ROLLBACK TO SAVEPOINT luna_spotlight_stage' : 'ROLLBACK' );
						throw $error;
					}
				} else {
					$id = (int) $term->term_id;
				}

				foreach ( array_chunk( array_diff( $row['ids'], self::members( $id, Spotlight::TAX ) ), 100 ) as $batch ) {
					foreach ( $batch as $post_id ) {
						if ( 'post' !== get_post_type( $post_id ) ) {
							self::fail( 'Unsupported object ID: ' . $post_id );
						}
						self::checked( wp_set_object_terms( $post_id, array( $id ), Spotlight::TAX, true ) );
					}
				}

				$after   = self::members( $id, Spotlight::TAX );
				$missing = array_values( array_diff( $row['ids'], $after ) );
				$extra   = array_values( array_diff( $after, $row['ids'] ) );
				if ( array() !== $missing ) {
					self::fail( 'Membership mismatch (missing posts) for category: ' . $source );
				}
				if ( array() !== $extra ) {
					self::log( sprintf( '%d -> %d: preserved %d additional editorial memberships', $source, $id, count( $extra ) ) );
				}
				self::log( sprintf( '%d -> %d: %d legacy memberships verified (%s)', $source, $id, count( $row['ids'] ), $row['target_state'] ) );
			}
		} finally {
			if ( $acquired ) {
				$this->unlock();
			}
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
			$this->assert_write_environment( 'activate', $assoc_args, true );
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

		$acquired = $this->lock();
		$previous_version = get_option( Spotlight::VERSION, null );
		$previous_paths   = get_option( Spotlight::PATHS, null );
		try {
			$this->stage( array(), $assoc_args );
			$backup = (array) get_option( self::BACKUP, array() );
			$paths  = self::build_legacy_paths( $backup );

			update_option( Spotlight::PATHS, $paths, false );
			update_option( Spotlight::VERSION, 1, false );
			delete_transient( 'node_spotlight_categories_cache' );
			unregister_taxonomy( Spotlight::TAX );
			Spotlight::register();
			flush_rewrite_rules( false );

			$verification = $this->verify_state();
			if ( ! $verification['ok'] ) {
				self::fail( 'Post-activation verification failed: ' . implode( '; ', $verification['errors'] ) );
			}
			self::log( sprintf( 'SPOTLIGHT 2.0 activated (%d legacy paths mapped).', count( $paths ) ) );
			return $verification;
		} catch ( \Throwable $error ) {
			if ( null === $previous_version ) {
				delete_option( Spotlight::VERSION );
			} else {
				update_option( Spotlight::VERSION, $previous_version, false );
			}
			if ( null === $previous_paths ) {
				delete_option( Spotlight::PATHS );
			} else {
				update_option( Spotlight::PATHS, $previous_paths, false );
			}
			delete_transient( 'node_spotlight_categories_cache' );
			unregister_taxonomy( Spotlight::TAX );
			Spotlight::register();
			flush_rewrite_rules( false );
			throw $error;
		} finally {
			if ( $acquired ) {
				$this->unlock();
			}
		}
	}

	/**
	 * Compare legacy categories against migrated luna_spotlight terms and redirect mappings.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_state(): array {
		$inspection = self::inspect( false );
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
	 * : Explicit opt-in required on non-local environments (with --confirm-host, --backup-verified, --confirm-token).
	 *
	 * ## EXAMPLES
	 *
	 *     wp luna spotlight rollback
	 */
	public function rollback( array $args = array(), array $assoc_args = array() ): array {
		unset( $args );
		$this->assert_write_environment( 'rollback', $assoc_args, false );
		$acquired = $this->lock();
		try {
			delete_option( Spotlight::VERSION );
			delete_transient( 'node_spotlight_categories_cache' );
			unregister_taxonomy( Spotlight::TAX );
			Spotlight::register();
			flush_rewrite_rules( false );
			self::log( 'SPOTLIGHT 2.0 rolled back to legacy category reads (staged terms preserved).' );
			return array( 'active' => Spotlight::active() );
		} finally {
			if ( $acquired ) {
				$this->unlock();
			}
		}
	}
}
}

if ( defined( 'WP_CLI' ) && WP_CLI && ! defined( 'LUMINOUS_CORE_SPOTLIGHT_CLI_REGISTERED' ) ) {
	define( 'LUMINOUS_CORE_SPOTLIGHT_CLI_REGISTERED', true );
	\WP_CLI::add_command( 'luna spotlight', SpotlightMigration::class );
}
