<?php
/**
 * Activate standalone Luna plugins through the admin include path while the theme is loaded.
 * Uses a disposable WordPress and database. Does not write to an existing site.
 */
if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "CLI only\n" );
	exit( 1 );
}

$theme = getenv( 'LUNA_P1_THEME' );
$core  = rtrim( (string) getenv( 'LUNA_P1_CORE' ), '/' );
if ( ! is_string( $theme ) || ! is_file( $theme . '/style.css' ) || ! is_file( $core . '/wp-settings.php' ) ) {
	fwrite( STDERR, "LUNA_P1_THEME and LUNA_P1_CORE are required\n" );
	exit( 1 );
}

$phase = $argv[1] ?? 'run';
$state = getenv( 'LUNA_P1_STATE' ) ?: '';

function luna_p1_db(): array {
	$host = (string) getenv( 'NODE_TEST_DB_HOST' );
	$user = (string) ( getenv( 'NODE_TEST_DB_USER' ) ?: 'root' );
	$pass = (string) ( getenv( 'NODE_TEST_DB_PASSWORD' ) ?: 'root' );
	$socket = '';
	if ( '' === $host ) {
		$socket = (string) getenv( 'NODE_TEST_DB_SOCKET' );
		if ( '' === $socket ) {
			$matches = glob( ( getenv( 'HOME' ) ?: '' ) . '/Library/Application Support/Local/run/*/mysql/mysqld.sock' ) ?: array();
			$socket  = $matches[0] ?? '';
		}
		$host = '' !== $socket ? 'localhost:' . $socket : 'localhost';
	}
	return array( $host, $user, $pass, $socket );
}

function luna_p1_mysql( string $sql ): void {
	list( $host, $user, $pass, $socket ) = luna_p1_db();
	$mysql = (string) getenv( 'LUNA_P1_MYSQL' );
	if ( '' === $mysql ) {
		$mysql = trim( (string) shell_exec( 'command -v mysql 2>/dev/null' ) );
	}
	if ( '' === $mysql ) {
		$candidates = glob( ( getenv( 'HOME' ) ?: '' ) . '/Library/Application Support/Local/lightning-services/mysql-*/bin/darwin/bin/mysql' ) ?: array();
		rsort( $candidates );
		$mysql = $candidates[0] ?? 'mysql';
	}
	$command = escapeshellarg( $mysql );
	if ( '' !== $socket && str_contains( $host, $socket ) ) {
		$command .= ' -S ' . escapeshellarg( $socket );
	} else {
		$parts = explode( ':', $host );
		$command .= ' -h ' . escapeshellarg( $parts[0] );
		if ( isset( $parts[1] ) && ctype_digit( $parts[1] ) ) {
			$command .= ' -P ' . escapeshellarg( $parts[1] );
		}
	}
	$command .= ' -u ' . escapeshellarg( $user ) . ' -p' . escapeshellarg( $pass ) . ' -e ' . escapeshellarg( $sql );
	exec( $command, $output, $status );
	if ( 0 !== $status ) {
		fwrite( STDERR, implode( "\n", $output ) . "\n" );
		exit( 1 );
	}
}

function luna_p1_copy( string $from, string $to ): void {
	if ( ! mkdir( $to, 0777, true ) && ! is_dir( $to ) ) {
		exit( 1 );
	}
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ( $iterator as $item ) {
		$target = $to . '/' . $iterator->getSubPathname();
		if ( $item->isDir() ) {
			mkdir( $target, 0777, true );
		} else {
			copy( $item->getPathname(), $target );
		}
	}
}

if ( 'boot' === $phase ) {
	require $state . '/site/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$action = $argv[2] ?? '';
	if ( 'activate' === $action ) {
		wp_set_current_user( (int) file_get_contents( $state . '/admin-id' ) );
		foreach ( array( 'luminous-interactivity/luminous-interactivity.php', 'luminous-nexus/luminous-nexus.php' ) as $plugin ) {
			$result = activate_plugin( $plugin );
			if ( is_wp_error( $result ) ) {
				fwrite( STDERR, $result->get_error_message() . "\n" );
				exit( 1 );
			}
		}
		echo "activated\n";
		exit( 0 );
	}
	if ( 'deactivate' === $action ) {
		wp_set_current_user( (int) file_get_contents( $state . '/admin-id' ) );
		deactivate_plugins( array( 'luminous-interactivity/luminous-interactivity.php', 'luminous-nexus/luminous-nexus.php' ) );
		echo "deactivated\n";
		exit( 0 );
	}
	if ( 'probe' === $action ) {
		$post_id = (int) file_get_contents( $state . '/post-id' );
		$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query( array( 'p' => $post_id ) );
		if ( ! $GLOBALS['wp_query']->is_singular( 'post' ) ) {
			fwrite( STDERR, "theme request was not a single post\n" );
			exit( 1 );
		}
		$GLOBALS['post'] = get_post( $post_id );
		setup_postdata( $GLOBALS['post'] );
		ob_start();
		wp_head();
		echo apply_filters( 'the_content', (string) get_post_field( 'post_content', $post_id ) );
		wp_footer();
		$html = (string) ob_get_clean();
		$assets = array( 'assets/js/interactivity.js', 'assets/css/spoiler.css', 'assets/css/interactivity.css' );
		$report = array(
			'theme'     => get_stylesheet(),
			'nexus_url' => defined( 'LUMINOUS_NEXUS_URL' ) ? LUMINOUS_NEXUS_URL : '',
			'inter_url' => defined( 'LUMINOUS_INTER_URL' ) ? LUMINOUS_INTER_URL : '',
			'nexus_dir' => defined( 'LUMINOUS_NEXUS_DIR' ) ? LUMINOUS_NEXUS_DIR : '',
			'counts'    => array(),
		);
		foreach ( $assets as $asset ) {
			$report['counts'][ $asset ] = substr_count( $html, $asset );
		}
		echo json_encode( $report, JSON_UNESCAPED_SLASHES ) . "\n";
		exit( 0 );
	}
	fwrite( STDERR, "unknown boot action\n" );
	exit( 1 );
}

list( $db_host, $db_user, $db_pass ) = luna_p1_db();
$db_name = 'luna_p1_' . getmypid() . '_' . bin2hex( random_bytes( 3 ) );
$state   = sys_get_temp_dir() . '/' . $db_name;
$port    = 18000 + ( getmypid() % 1000 );
$origin  = 'http://127.0.0.1:' . $port;
$server  = null;

register_shutdown_function( static function () use ( $db_name, &$server, $state ) {
	if ( is_int( $server ) ) {
		exec( 'kill ' . (int) $server . ' >/dev/null 2>&1' );
	}
	luna_p1_mysql( 'DROP DATABASE IF EXISTS `' . $db_name . '`' );
	if ( is_dir( $state ) ) {
		exec( 'rm -rf ' . escapeshellarg( $state ) );
	}
} );

luna_p1_mysql( 'CREATE DATABASE `' . $db_name . '` CHARACTER SET utf8mb4' );
mkdir( $state . '/site/wp-content/mu-plugins', 0777, true );
mkdir( $state . '/site/wp-content/uploads', 0777, true );
mkdir( $state . '/site/wp-content/themes', 0777, true );
mkdir( $state . '/site/wp-content/plugins', 0777, true );
foreach ( array( 'wp-admin', 'wp-includes' ) as $dir ) {
	symlink( $core . '/' . $dir, $state . '/site/' . $dir );
}
foreach ( glob( $core . '/*' ) ?: array() as $entry ) {
	$base = basename( $entry );
	if ( is_file( $entry ) && 'wp-load.php' !== $base && 'wp-config.php' !== $base ) {
		symlink( $entry, $state . '/site/' . $base );
	}
}
copy( $core . '/wp-load.php', $state . '/site/wp-load.php' );
symlink( $theme, $state . '/site/wp-content/themes/luna-frontier' );
luna_p1_copy( $theme . '/plugins-embedded/luminous-interactivity', $state . '/site/wp-content/plugins/luminous-interactivity' );
luna_p1_copy( $theme . '/plugins-embedded/luminous-nexus', $state . '/site/wp-content/plugins/luminous-nexus' );
file_put_contents( $state . '/site/wp-content/mu-plugins/block-http.php', "<?php\nadd_filter( 'pre_http_request', static function () { return new WP_Error( 'blocked', 'external http disabled' ); }, 1 );\nadd_filter( 'pre_wp_mail', '__return_true' );\n" );
file_put_contents( $state . '/site/wp-config.php', "<?php\ndefine( 'DB_NAME', " . var_export( $db_name, true ) . " );\ndefine( 'DB_USER', " . var_export( $db_user, true ) . " );\ndefine( 'DB_PASSWORD', " . var_export( $db_pass, true ) . " );\ndefine( 'DB_HOST', " . var_export( $db_host, true ) . " );\ndefine( 'DB_CHARSET', 'utf8mb4' );\ndefine( 'DB_COLLATE', '' );\ndefine( 'WP_HOME', " . var_export( $origin, true ) . " );\ndefine( 'WP_SITEURL', WP_HOME );\ndefine( 'WP_HTTP_BLOCK_EXTERNAL', true );\ndefine( 'WP_ENVIRONMENT_TYPE', 'local' );\ndefine( 'DISABLE_WP_CRON', true );\n\$table_prefix = 'wp_';\nrequire_once ABSPATH . 'wp-settings.php';\n" );

$setup = $state . '/setup.php';
file_put_contents( $setup, "<?php\ndefine( 'WP_INSTALLING', true );\n\$_SERVER['HTTP_HOST'] = '127.0.0.1:" . $port . "';\nrequire " . var_export( $state . '/site/wp-load.php', true ) . ";\nrequire_once ABSPATH . 'wp-admin/includes/upgrade.php';\n\$install = wp_install( 'P1 plugins', 'p1-admin', 'p1@example.invalid', false, '', 'p1-admin-password' );\nswitch_theme( 'luna-frontier' );\n\$post_id = wp_insert_post( array( 'post_title' => 'P1 asset fixture', 'post_status' => 'publish', 'post_author' => \$install['user_id'], 'post_content' => \"[spoiler]secret[/spoiler]\\n<!-- wp:node/spoiler -->\\n<details class=\\\"wp-block-node-spoiler\\\"><summary>ネタバレ</summary><div class=\\\"node-spoiler-block__content\\\"><p>hidden</p></div></details>\\n<!-- /wp:node/spoiler -->\" ), true );\nupdate_post_meta( \$post_id, '_luminous_article_spoiler', '1' );\nif ( ! is_int( \$post_id ) || \$post_id <= 0 ) { fwrite( STDERR, \"post failed\\n\" ); exit( 1 ); }\nfile_put_contents( " . var_export( $state . '/post-id', true ) . ", (string) \$post_id );\nfile_put_contents( " . var_export( $state . '/admin-id', true ) . ", (string) \$install['user_id'] );\necho 'installed';\n" );
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $setup ), $status );
if ( 0 !== $status ) {
	exit( $status );
}

$boot = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' boot';
$env  = 'LUNA_P1_STATE=' . escapeshellarg( $state ) . ' LUNA_P1_THEME=' . escapeshellarg( $theme ) . ' LUNA_P1_CORE=' . escapeshellarg( $core );
$run  = static function ( string $action ) use ( $boot, $env ): string {
	$output = array();
	exec( $env . ' ' . $boot . ' ' . escapeshellarg( $action ) . ' 2>&1', $output, $status );
	if ( 0 !== $status ) {
		fwrite( STDERR, implode( "\n", $output ) . "\n" );
		exit( $status );
	}
	return implode( "\n", $output );
};

$embedded = json_decode( (string) preg_replace( '/^[^{]+/', '', $run( 'probe' ) ), true );
$run( 'activate' );
$standalone = json_decode( (string) preg_replace( '/^[^{]+/', '', $run( 'probe' ) ), true );
$run( 'deactivate' );
$restored = json_decode( (string) preg_replace( '/^[^{]+/', '', $run( 'probe' ) ), true );

$expect = static function ( array $report, string $copy ) use ( $theme ): array {
	$errors = array();
	if ( 'luna-frontier' !== ( $report['theme'] ?? '' ) ) {
		$errors[] = 'theme was skipped';
	}
	$plugin = 'wp-content/plugins/';
	$bundle = 'plugins-embedded/';
	$want   = 'standalone' === $copy ? $plugin : $bundle;
	$other  = 'standalone' === $copy ? $bundle : $plugin;
	foreach ( array( 'nexus_url', 'inter_url', 'nexus_dir' ) as $key ) {
		$value = (string) ( $report[ $key ] ?? '' );
		if ( ! str_contains( $value, $want ) || ( 'standalone' === $copy && str_contains( $value, $theme . '/plugins-embedded' ) ) ) {
			$errors[] = $key . ' did not follow the ' . $copy . ' copy: ' . $value;
		}
		if ( 'standalone' === $copy && str_contains( $value, $other ) && 'nexus_dir' !== $key ) {
			$errors[] = $key . ' still points at the bundle: ' . $value;
		}
	}
	foreach ( $report['counts'] ?? array() as $asset => $count ) {
		if ( 1 !== (int) $count ) {
			$errors[] = $asset . ' loaded ' . $count . ' times';
		}
	}
	$joined = json_encode( $report );
	if ( 'standalone' === $copy && ! str_contains( (string) $report['inter_url'], '/plugins/luminous-interactivity/' ) ) {
		$errors[] = 'interactivity URL is not the standalone plugin';
	}
	if ( 'standalone' === $copy && ! str_contains( (string) $report['nexus_url'], '/plugins/luminous-nexus/' ) ) {
		$errors[] = 'nexus URL is not the standalone plugin';
	}
	unset( $joined );
	return $errors;
};

$errors = array_merge(
	$expect( is_array( $embedded ) ? $embedded : array(), 'embedded' ),
	$expect( is_array( $standalone ) ? $standalone : array(), 'standalone' ),
	$expect( is_array( $restored ) ? $restored : array(), 'embedded' )
);
if ( $errors ) {
	fwrite( STDERR, json_encode( array( 'embedded' => $embedded, 'standalone' => $standalone, 'restored' => $restored, 'errors' => $errors ), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n" );
	exit( 1 );
}
echo json_encode( array( 'ok' => true, 'standalone' => $standalone, 'restored' => $restored ), JSON_UNESCAPED_SLASHES ) . "\n";
