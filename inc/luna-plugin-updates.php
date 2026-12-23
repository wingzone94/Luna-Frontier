<?php
/** Offers official packages to WordPress for installed Luna Frontier companion plugins. */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/plugins-embedded/node-library/includes/class-luna-release.php';

/** Read the current stable release entry for an exact plugin basename. */
function node_luna_plugin_release_entry( string $file, array $release, array $metadata ): ?array {
	$slug = dirname( $file );
	$entry = $metadata['plugins'][ $file ] ?? null;
	if ( null === $entry && 'node-library/node-library.php' === $file ) {
		// Older stable releases published these two fields before the plugin manifest existed.
		$entry = array(
			'asset'   => 'node-library.zip',
			'version' => $metadata['plugin_version'] ?? null,
			'sha256'  => $metadata['plugin_sha256'] ?? null,
		);
	}
	if ( ! is_array( $entry ) || "$slug.zip" !== ( $entry['asset'] ?? null )
		|| ! is_string( $entry['version'] ?? null ) || ! preg_match( '/\A\d+\.\d+\.\d+\z/', $entry['version'] )
		|| ! is_string( $entry['sha256'] ?? null ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $entry['sha256'] ) ) {
		return null;
	}
	$package = Luna_GitHub_Release::asset_url( $release, $entry['asset'] );
	if ( null === $package ) {
		return null;
	}
	return array( 'version' => $entry['version'], 'sha256' => $entry['sha256'], 'package' => $package );
}

/** Existing companion installs may predate the Update URI header. Match their file and vendor headers. */
function node_luna_register_plugin_updates( array $known_files ): void {
	add_filter( 'pre_set_site_transient_update_plugins', static function ( $transient ) use ( $known_files ) {
		if ( ! is_object( $transient ) || ! is_array( $transient->checked ?? null ) ) {
			return $transient;
		}

		$installed = array_intersect_key( $transient->checked, array_fill_keys( $known_files, true ) );
		if ( ! $installed ) {
			return $transient;
		}
		$recognized = array();
		$headers = array( 'name' => 'Plugin Name', 'author' => 'Author', 'uri' => 'Update URI' );
		foreach ( $installed as $file => $version ) {
			$current = get_file_data( WP_PLUGIN_DIR . '/' . $file, $headers );
			$embedded = get_file_data( NODE_THEME_DIR . '/plugins-embedded/' . $file, $headers );
			if ( '' === $current['name'] || $current['name'] !== $embedded['name']
				|| $current['author'] !== $embedded['author']
				|| ( '' !== $current['uri'] && Luna_GitHub_Release::REPOSITORY !== $current['uri'] ) ) {
				continue;
			}
			// A WordPress.org plugin may use the same directory as a legacy Luna install.
			unset( $transient->response[ $file ] );
			$recognized[ $file ] = $version;
		}
		if ( ! $recognized ) {
			return $transient;
		}

		$release = Luna_GitHub_Release::latest();
		$theme_version = Luna_GitHub_Release::theme_version( $release['tag_name'] ?? null );
		if ( null === $theme_version || ! preg_match( '/\A\d+\.\d+\.\d+\z/', $theme_version )
			|| ! empty( $release['prerelease'] ) || ! empty( $release['draft'] ) ) {
			return $transient;
		}
		$metadata = Luna_GitHub_Release::metadata( $release );
		foreach ( $recognized as $file => $version ) {
			$entry = node_luna_plugin_release_entry( $file, $release, $metadata );
			if ( null === $entry || ! is_string( $version ) || ! version_compare( $entry['version'], $version, '>' ) ) {
				continue;
			}
			$transient->response[ $file ] = (object) array(
				'id'          => Luna_GitHub_Release::REPOSITORY,
				'slug'        => dirname( $file ),
				'plugin'      => $file,
				'new_version' => $entry['version'],
				'url'         => Luna_GitHub_Release::REPOSITORY . '/releases/tag/' . $release['tag_name'],
				'package'     => $entry['package'],
			);
			unset( $transient->no_update[ $file ] );
		}
		return $transient;
	} );

	add_filter( 'upgrader_pre_download', static function ( $reply, string $package, $upgrader, array $context ) use ( $known_files ) {
		$file = $context['plugin'] ?? null;
		if ( false !== $reply || ! is_string( $file ) || ! in_array( $file, $known_files, true )
			|| ! str_starts_with( $package, Luna_GitHub_Release::REPOSITORY . '/releases/download/' ) ) {
			return $reply;
		}
		$release = Luna_GitHub_Release::latest();
		$entry = node_luna_plugin_release_entry( $file, $release, Luna_GitHub_Release::metadata( $release ) );
		if ( null === $entry || $entry['package'] !== $package ) {
			return new WP_Error( 'luna_plugin_update_metadata', __( '更新ZIPの検証情報を取得できません。更新情報を再読み込みしてください。', 'node' ) );
		}
		$download = download_url( $package, 300 );
		if ( is_wp_error( $download ) ) {
			return $download;
		}
		if ( $entry['sha256'] !== hash_file( 'sha256', $download ) ) {
			wp_delete_file( $download );
			return new WP_Error( 'luna_plugin_update_hash', __( '更新ZIPのSHA-256が一致しません。', 'node' ) );
		}
		return $download;
	}, 10, 4 );
}
