<?php
/**
 * Plugin Name: Luna Engine MU Loader
 * Description: Loads the exact Luna Engine revision pinned by the site operator.
 */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LUNA_ENGINE_MU_RELEASE' ) ) {
	return;
}

(static function (): void {
	$release = LUNA_ENGINE_MU_RELEASE;
	$revision = $release['sha'] ?? null;
	$root = realpath( WPMU_PLUGIN_DIR );
	if ( ! $root || ! is_string( $revision ) || ! preg_match( '/\A[0-9a-f]{40}\z/', $revision ) ) {
		throw new RuntimeException( 'Luna Engine MU: invalid release configuration.' );
	}
	if ( defined( 'LUMINOUS_CORE_ENGINE_LOADED' ) || function_exists( 'luminous_core_engine_init' ) ) {
		throw new RuntimeException( 'Luna Engine MU: another Engine loaded before the pinned release.' );
	}

	$directory = $root . '/luna-engine-' . $revision;
	foreach ( array( 'luminous-core-engine.php', 'spotlight.php', 'spotlight-rest.php', 'spotlight-migration.php', 'spotlight-approval.php' ) as $name ) {
		$file = $directory . '/' . $name;
		$expected = $release['files'][ $name ] ?? null;
		if ( ! is_string( $expected ) || realpath( $file ) !== $file || ! is_file( $file ) || ! is_readable( $file )
			|| $expected !== hash_file( 'sha256', $file ) ) {
			throw new RuntimeException( 'Luna Engine MU: pinned release file missing or changed.' );
		}
	}

	require_once $directory . '/luminous-core-engine.php';

	if ( ! defined( 'LUMINOUS_CORE_ENGINE_DIR' ) || $directory !== LUMINOUS_CORE_ENGINE_DIR
		|| ! class_exists( \LuminousCore\Engine\Spotlight::class, false ) ) {
		throw new RuntimeException( 'Luna Engine MU: pinned release did not initialize SPOTLIGHT.' );
	}
})();
