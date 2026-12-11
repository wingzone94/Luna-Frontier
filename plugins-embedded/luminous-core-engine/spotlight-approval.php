<?php
/** Authorization and audit for protected SPOTLIGHT migrations. */
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

final class SpotlightApproval {
	private const FORMAT = 'luna-spotlight-approval-v1';

	public static function write_required(): bool {
		return defined( 'LUNA_SPOTLIGHT_APPROVAL_POLICY' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	private static function require( bool $ok, string $reason ): void {
		if ( ! $ok ) {
			throw new \RuntimeException( 'SPOTLIGHT approval: ' . $reason );
		}
	}

	private static function file( string $path ): string {
		self::require( '' !== $path && realpath( $path ) === $path && is_file( $path ), 'expected an absolute regular file without symlinks.' );
		return $path;
	}

	private static function verified_document( string $path, string $key ): array {
		$raw = file_get_contents( self::file( $path ), false, null, 0, 65537 );
		self::require( is_string( $raw ) && strlen( $raw ) <= 65536, 'invalid document size.' );
		$envelope = json_decode( $raw, true, 16, JSON_THROW_ON_ERROR );
		$payload = base64_decode( (string) ( $envelope['payload'] ?? '' ), true );
		$signature = base64_decode( (string) ( $envelope['signature'] ?? '' ), true );
		$public_key = base64_decode( $key, true );
		self::require(
			false !== $payload && is_string( $signature ) && SODIUM_CRYPTO_SIGN_BYTES === strlen( $signature )
			&& is_string( $public_key ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $public_key )
			&& sodium_crypto_sign_verify_detached( $signature, $payload, $public_key ),
			'invalid signature.'
		);
		$data = json_decode( $payload, true, 16, JSON_THROW_ON_ERROR );
		self::require( is_array( $data ), 'invalid document.' );
		return array( $data, hash( 'sha256', $raw ) );
	}

	public static function identity(): array {
		global $wpdb;
		self::require( ! is_multisite(), 'multisite is unsupported.' );
		$db = $wpdb->get_row( 'SELECT DATABASE() AS name, @@hostname AS host, @@port AS port, @@server_id AS server_id', ARRAY_A );
		self::require( is_array( $db ) && $db['name'] === DB_NAME && '' !== $db['host'], 'database identity unavailable.' );
		return array(
			'home'        => home_url(),
			'siteurl'     => site_url(),
			'database'    => $db['name'],
			'server'      => hash( 'sha256', serialize( array( DB_HOST, $db['host'], $db['port'], $db['server_id'] ) ) ),
			'prefix'      => $wpdb->prefix,
			'environment' => wp_get_environment_type(),
		);
	}

	/** Fingerprint the complete migration tables and durable options. No row values are printed. */
	public static function state(): array {
		global $wpdb;
		$orders = array(
			'posts' => 'ID',
			'postmeta' => 'meta_id',
			'terms' => 'term_id',
			'termmeta' => 'meta_id',
			'term_taxonomy' => 'term_taxonomy_id',
			'term_relationships' => 'object_id, term_taxonomy_id',
			'options' => 'option_name',
		);
		$context = hash_init( 'sha256' );
		foreach ( $orders as $table => $order ) {
			$name = $wpdb->$table;
			self::require( 1 === preg_match( '/\A[a-zA-Z0-9_]+\z/', $name ), 'invalid table identifier.' );
			$filter = 'options' === $table ? " WHERE LEFT(option_name, 11) <> '_transient_' AND LEFT(option_name, 16) <> '_site_transient_'" : '';
			hash_update( $context, $table . "\n" );
			for ( $offset = 0; ; $offset += 256 ) {
				$rows = $wpdb->get_results( "SELECT * FROM `$name`$filter ORDER BY $order LIMIT 256 OFFSET $offset", ARRAY_A );
				self::require( '' === $wpdb->last_error && is_array( $rows ), 'could not fingerprint database state.' );
				foreach ( $rows as $row ) {
					if ( 'options' === $table ) {
						unset( $row['option_id'] );
					}
					hash_update( $context, serialize( $row ) . "\n" );
				}
				if ( count( $rows ) < 256 ) {
					break;
				}
			}
		}
		$inspection = SpotlightMigration::inspect( true, false );
		$ids = array_keys( $inspection['rows'] );
		sort( $ids, SORT_NUMERIC );
		return array( 'sha256' => hash_final( $context ), 'features' => $ids );
	}

	/** Keep the ledger locked from the durable claim through the transaction outcome. */
	public static function claim( string $operation, string $approval_path, array $before ): self {
		$policy = defined( 'LUNA_SPOTLIGHT_APPROVAL_POLICY' ) ? LUNA_SPOTLIGHT_APPROVAL_POLICY : array();
		self::require( is_array( $policy ) && function_exists( 'sodium_crypto_sign_verify_detached' ), 'trusted policy or Sodium unavailable.' );
		foreach ( array( 'forward_key', 'rollback_key', 'restore_key', 'release_sha', 'engine_dir', 'backup', 'receipt', 'ledger' ) as $field ) {
			self::require( is_string( $policy[ $field ] ?? null ) && '' !== $policy[ $field ], 'incomplete trusted policy.' );
		}
		self::require( __DIR__ === $policy['engine_dir'], 'running Engine directory differs from the deployed release.' );
		$engine_files = array();
		foreach ( array( 'luminous-core-engine.php', 'spotlight.php', 'spotlight-rest.php', 'spotlight-migration.php', 'spotlight-approval.php' ) as $file ) {
			$engine_files[ $file ] = hash_file( 'sha256', self::file( __DIR__ . '/' . $file ) );
		}
		self::require( $engine_files === ( $policy['engine_files'] ?? null ), 'running Engine files differ from the deployed release.' );
		$keys = array_map( 'base64_decode', array( $policy['forward_key'], $policy['rollback_key'], $policy['restore_key'] ) );
		self::require( 3 === count( array_unique( $keys ) ), 'role keys must be distinct.' );
		$is_rollback = 'rollback' === $operation;
		$key = $policy[ $is_rollback ? 'rollback_key' : 'forward_key' ];
		list( $grant, $grant_hash ) = self::verified_document( $approval_path, $key );
		list( $receipt, $receipt_hash ) = self::verified_document( $policy['receipt'], $policy['restore_key'] );
		$target = self::identity();
		$backup_hash = hash_file( 'sha256', self::file( $policy['backup'] ) );
		$now = time();
		$issued = $grant['issued_at'] ?? null;
		$expires = $grant['expires_at'] ?? null;
		$id = $grant['id'] ?? '';
		$activation = $grant['activation_id'] ?? '';
		$hex = static fn( $value, int $length ): bool => is_string( $value ) && 1 === preg_match( '/\A[0-9a-f]{' . $length . '}\z/', $value );
		self::require( $hex( $policy['release_sha'], 40 ) && $hex( $id, 32 ), 'invalid release SHA or operation ID.' );
		self::require( ! $is_rollback || ( $hex( $activation, 32 ) && $activation !== $id ), 'rollback requires a distinct activation ID.' );
		self::require(
			is_int( $issued ) && is_int( $expires ) && $issued <= $now && $now < $expires
			&& $expires - $issued <= ( $is_rollback ? 604800 : 3600 ),
			'approval expired, premature or outside the permitted lifetime.'
		);
		self::require(
			self::FORMAT === ( $grant['format'] ?? null ) && $operation === ( $grant['operation'] ?? null )
			&& $target === ( $grant['target'] ?? null ) && $target === ( $policy['target'] ?? null )
			&& $policy['release_sha'] === ( $grant['release_sha'] ?? null )
			&& $before['sha256'] === ( $grant['before_sha256'] ?? null )
			&& $before['features'] && $before['features'] === ( $grant['features'] ?? null )
			&& $hex( $grant['after_sha256'] ?? null, 64 ),
			'operation, target, release or approved state differs.'
		);
		$restored = $receipt['restored_target'] ?? array();
		self::require(
			'luna-spotlight-restore-v1' === ( $receipt['format'] ?? null ) && 'passed' === ( $receipt['result'] ?? null )
			&& is_string( $backup_hash ) && $backup_hash === ( $receipt['backup_sha256'] ?? null )
			&& $backup_hash === ( $grant['backup_sha256'] ?? null ) && $receipt_hash === ( $grant['receipt_sha256'] ?? null )
			&& $target === ( $receipt['source_target'] ?? null ) && ( $restored['prefix'] ?? null ) === $target['prefix']
			&& is_string( $restored['database'] ?? null ) && '' !== $restored['database']
			&& $restored['database'] !== $target['database'] && $hex( $restored['server'] ?? null, 64 )
			&& $policy['release_sha'] === ( $receipt['release_sha'] ?? null )
			&& $before['sha256'] === ( $receipt['rehearsal'][ $operation ]['before_sha256'] ?? null )
			&& $grant['after_sha256'] === ( $receipt['rehearsal'][ $operation ]['after_sha256'] ?? null ),
			'backup or independent restoration evidence differs.'
		);

		$witness = $policy['witness_key'] ?? '';
		self::require( $witness === ( $grant['witness_key'] ?? '' ), 'external witness differs from signed grant.' );
		if ( '' !== $witness ) {
			$public = base64_decode( $witness, true );
			self::require( is_string( $public ) && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $public )
				&& ! in_array( $public, $keys, true ), 'invalid external witness key.' );
		}
		$ledger = fopen( self::file( $policy['ledger'] ), 'a+b' );
		self::require( is_resource( $ledger ) && flock( $ledger, LOCK_EX | LOCK_NB ), 'audit ledger unavailable or busy.' );
		$context = array(
			'id' => $id,
			'operation' => $operation,
			'activation_id' => $is_rollback ? $activation : '',
			'release_sha' => $policy['release_sha'],
			'target_sha256' => hash( 'sha256', serialize( $target ) ),
			'backup_sha256' => $backup_hash,
			'approval_sha256' => $grant_hash,
			'receipt_sha256' => $receipt_hash,
			'signer_sha256' => hash( 'sha256', base64_decode( $key ) ),
		);
		$authorization = new self( $ledger, $context, $grant['after_sha256'], $witness );
		$activation_found = false;
		rewind( $ledger );
		while ( false !== ( $line = fgets( $ledger, 4096 ) ) ) {
			self::require( str_ends_with( $line, "\n" ), 'audit record is incomplete.' );
			$entry = json_decode( $line, true, 8, JSON_THROW_ON_ERROR );
			self::require( isset( $entry['id'], $entry['event'], $entry['operation'] ), 'invalid audit record.' );
			if ( '' !== $witness ) {
				self::require( $authorization->previous === ( $entry['previous'] ?? null ), 'broken external audit chain.' );
				$authorization->previous = hash( 'sha256', $line );
			}
			self::require( $id !== $entry['id'], 'operation ID already consumed.' );
			if ( $is_rollback && 'begin' === $entry['event'] ) {
				self::require( $activation !== ( $entry['activation_id'] ?? '' ), 'rollback for this activation already attempted.' );
				if ( $activation === $entry['id'] && 'activate' === $entry['operation'] ) {
					$activation_found = $entry['release_sha'] === $context['release_sha']
						&& $entry['target_sha256'] === $context['target_sha256'] && $entry['backup_sha256'] === $backup_hash;
				}
			}
		}
		self::require( feof( $ledger ) && ( ! $is_rollback || $activation_found ), 'audit history or bound activation unavailable.' );
		$authorization->record( 'begin' );
		return $authorization;
	}

	private string $previous = '';

	private function __construct( private $ledger, private array $context, private string $after, private string $witness ) {}

	/** The operator must durably record this exact event before a write or commit can proceed. */
	private function acknowledge( string $line ): void {
		$request = 'spotlight-v1 ' . bin2hex( random_bytes( 32 ) ) . ' ' . base64_encode( $line );
		self::require( false !== fwrite( STDOUT, $request . "\n" ) && fflush( STDOUT ), 'external witness unavailable.' );
		$read = array( STDIN );
		$write = $except = null;
		self::require( 1 === stream_select( $read, $write, $except, 20 ), 'external witness timeout.' );
		$reply = fgets( STDIN, 128 );
		$signature = base64_decode( trim( (string) $reply ), true );
		self::require( is_string( $signature ) && SODIUM_CRYPTO_SIGN_BYTES === strlen( $signature )
			&& sodium_crypto_sign_verify_detached( $signature, $request, base64_decode( $this->witness, true ) ),
			'external witness rejected event.' );
	}

	public function __destruct() {
		fclose( $this->ledger );
	}

	public function check_result( array $actual ): void {
		self::require( hash_equals( $this->after, $actual['sha256'] ), 'write result differs from the approved state.' );
		$this->record( 'ready' );
	}

	public function record( string $event ): void {
		$entry = $this->context + array( 'event' => $event, 'at' => gmdate( 'c' ) );
		if ( '' !== $this->witness ) {
			$entry['previous'] = $this->previous;
		}
		$line = json_encode( $entry, JSON_THROW_ON_ERROR ) . "\n";
		if ( '' !== $this->witness ) {
			$this->acknowledge( $line );
			$this->previous = hash( 'sha256', $line );
		}
		self::require( strlen( $line ) === fwrite( $this->ledger, $line ) && fflush( $this->ledger ) && fsync( $this->ledger ), 'could not persist audit event.' );
	}
}
