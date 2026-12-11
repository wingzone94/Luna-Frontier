<?php
/** Run on the trusted operator machine only. A new ledger must be initialized explicitly. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
umask( 0077 );

function check_event( bool $valid, string $reason ): void {
	if ( ! $valid ) {
		throw new RuntimeException( $reason );
	}
}

function decode_record( string $line ): array {
	check_event( str_ends_with( $line, "\n" ) && 1 === substr_count( $line, "\n" ), 'Incomplete audit event.' );
	return json_decode( $line, true, 8, JSON_THROW_ON_ERROR );
}

if ( count( $argv ) < 3 ) {
	exit( "Usage: php spotlight-witness.php init DIRECTORY | run DIRECTORY LOCAL_GRANT COMMAND [ARG...]\n" );
}
$directory = $argv[2];
if ( 'init' === $argv[1] ) {
	check_event( mkdir( $directory, 0700 ), 'Choose a new protected directory.' );
	$key = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
	check_event( strlen( $key ) === file_put_contents( "$directory/witness.key", $key ), 'Could not save signing key.' );
	check_event( 0 === file_put_contents( "$directory/events.jsonl", '' ), 'Could not initialize audit log.' );
	echo base64_encode( sodium_crypto_sign_publickey_from_secretkey( $key ) ), PHP_EOL;
	exit;
}
check_event( 'run' === $argv[1] && count( $argv ) >= 5, 'Expected run, local grant and command.' );
check_event( 0 === ( fileperms( $directory ) & 0077 ), 'Operator directory must be private.' );
$key   = file_get_contents( "$directory/witness.key" );
$grant = file_get_contents( $argv[3] );
$body  = json_decode( base64_decode( json_decode( $grant, true, 8, JSON_THROW_ON_ERROR )['payload'], true ), true, 16, JSON_THROW_ON_ERROR );
check_event( base64_encode( sodium_crypto_sign_publickey_from_secretkey( $key ) ) === $body['witness_key'], 'Grant requires a different witness.' );
$log = fopen( "$directory/events.jsonl", 'r+b' );
check_event( is_resource( $log ) && flock( $log, LOCK_EX | LOCK_NB ), 'Missing or busy operator ledger.' );
$previous = '';
while ( false !== ( $line = fgets( $log, 4096 ) ) ) {
	$row = decode_record( $line );
	check_event( $previous === $row['previous'] && $body['id'] !== $row['id'], 'Broken history or consumed ID.' );
	$previous = hash( 'sha256', $line );
}
check_event( feof( $log ) && 0 === fseek( $log, 0, SEEK_END ), 'Could not read operator history.' );
$process = proc_open( array_slice( $argv, 4 ), array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), STDERR ), $pipes );
check_event( is_resource( $process ), 'Command failed to start.' );
$last = '';
try {
	while ( false !== ( $message = fgets( $pipes[1], 8192 ) ) ) {
		if ( ! str_starts_with( $message, 'spotlight-v1 ' ) ) {
			echo $message;
			continue;
		}
		check_event( 1 === preg_match( '/\Aspotlight-v1 [a-f0-9]{64} ([a-zA-Z0-9+\/=]+)\n\z/', $message, $match ), 'Invalid challenge.' );
		$line = base64_decode( $match[1], true );
		check_event( is_string( $line ) && strlen( $line ) < 4096, 'Invalid audit line.' );
		$row = decode_record( $line );
		check_event( $previous === $row['previous'] && $body['id'] === $row['id']
			&& $body['operation'] === $row['operation'] && hash( 'sha256', $grant ) === $row['approval_sha256'],
			'Server history or operation differs from the operator ledger.' );
		$next = array( '' => array( 'begin' ), 'begin' => array( 'ready', 'stopped' ), 'ready' => array( 'committed', 'stopped' ) );
		check_event( in_array( $row['event'], $next[ $last ] ?? array(), true ), 'Invalid event order.' );
		check_event( strlen( $line ) === fwrite( $log, $line ) && fflush( $log ) && fsync( $log ), 'Durable append failed.' );
		$previous = hash( 'sha256', $line );
		$last     = $row['event'];
		$reply    = base64_encode( sodium_crypto_sign_detached( rtrim( $message, "\n" ), $key ) ) . "\n";
		check_event( strlen( $reply ) === fwrite( $pipes[0], $reply ) && fflush( $pipes[0] ), 'Acknowledgment failed.' );
	}
} finally {
	fclose( $pipes[0] );
	fclose( $pipes[1] );
	$status = proc_close( $process );
	fclose( $log );
}
check_event( 0 === $status && 'committed' === $last, 'Check both ledgers and database state before recovery.' );
