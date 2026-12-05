<?php
/**
 * Standalone Interactivity and Nexus activate through the normal admin include
 * while the theme bundle is already loaded, then serve their own assets once.
 */
class Luna_Standalone_Plugin_Activation_Test extends WP_UnitTestCase {
	public function test_standalone_plugins_activate_without_skipping_the_theme(): void {
		$theme = dirname( __DIR__ );
		$core  = getenv( 'NODE_TEST_WP_CORE_DIR' );
		if ( ! is_string( $core ) || ! is_file( $core . '/wp-settings.php' ) ) {
			$core = defined( 'ABSPATH' ) ? ABSPATH : '';
		}
		$core = rtrim( (string) $core, '/' );
		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $theme . '/scripts/isolated-plugin-activation.php' );
		$env = array(
			'LUNA_P1_THEME'          => $theme,
			'LUNA_P1_CORE'           => $core,
			'NODE_TEST_DB_HOST'      => (string) getenv( 'NODE_TEST_DB_HOST' ),
			'NODE_TEST_DB_USER'      => (string) ( getenv( 'NODE_TEST_DB_USER' ) ?: 'root' ),
			'NODE_TEST_DB_PASSWORD'  => (string) ( getenv( 'NODE_TEST_DB_PASSWORD' ) ?: 'root' ),
			'NODE_TEST_DB_SOCKET'    => (string) getenv( 'NODE_TEST_DB_SOCKET' ),
			'HOME'                   => (string) getenv( 'HOME' ),
			'PATH'                   => (string) getenv( 'PATH' ),
		);
		$spec = array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
		$process = proc_open( $command, $spec, $pipes, $theme, $env );
		$this->assertIsResource( $process );
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $process );
		$this->assertSame( 0, $status, $stderr . $stdout );
		$this->assertStringContainsString( '"ok":true', $stdout );
	}
}
