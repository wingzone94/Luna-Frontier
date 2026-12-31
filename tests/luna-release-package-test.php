<?php
/**
 * Luna Frontier Preview ZIPと同梱プラグイン配布物の静的ガード。
 *
 * @package Luna_Frontier
 */

class Luna_Release_Package_Test extends WP_UnitTestCase {
	private const THEME_ROOT = 'luna-frontier/';

	private function repo_dir(): string {
		return dirname( __DIR__ );
	}

	private function theme_zip(): string {
		return $this->repo_dir() . '/luna.zip';
	}

	private function contents( string $archive, string $path ): string {
		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $archive ), 'ZIPを開けません: ' . basename( $archive ) );
		$value = $zip->getFromName( $path );
		$zip->close();
		return is_string( $value ) ? $value : '';
	}

	private function library_version(): string {
		$headers = get_file_data( $this->repo_dir() . '/plugins-embedded/node-library/node-library.php', array( 'version' => 'Version' ) );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', $headers['version'] );
		return $headers['version'];
	}

	public function test_preview_zip_has_expected_root_and_metadata(): void {
		$this->assertFileExists(
			$this->theme_zip(),
			'luna.zip は Git に置かない。Release と同じくビルドと build.json 刻印のあと scripts/build-luna-zip.sh で作る。欠ける場合はスキップせず失敗させる。'
		);
		$this->assertLessThan( 10 * 1024 * 1024, filesize( $this->theme_zip() ), 'Preview ZIPは重複フォントを避けて10MiB未満に保ちます' );
		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $this->theme_zip() ) );
		$entries = [];
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entries[] = (string) $zip->getNameIndex( $i );
		}
		$zip->close();
		foreach ( $entries as $entry ) {
			$this->assertStringStartsWith( self::THEME_ROOT, $entry, 'テーマZIPのルートが不正: ' . $entry );
			$this->assertDoesNotMatchRegularExpression( '#/luna-editor(?:/|\.(?:php|zip)$)#i', $entry, 'Luna EditorはテーマZIPに収録しません' );
			$this->assertDoesNotMatchRegularExpression( '#^luna-frontier/(vendor|tests|node_modules|\.git)/#', $entry );
		}
		foreach ( $entries as $entry ) {
			$this->assertDoesNotMatchRegularExpression( '#\.(?:ttf|otf|woff2?)$#i', $entry, 'フォントはCDNから取得するため配布ZIPに収録しません' );
		}

		$style = $this->contents( $this->theme_zip(), self::THEME_ROOT . 'style.css' );
		$this->assertSame( 1, preg_match( '/^Version:\s*(\S+)/m', $style, $version_match ) );
		$headers = get_file_data( $this->repo_dir() . '/style.css', array( 'version' => 'Version' ) );
		$this->assertSame( $headers['version'], $version_match[1] );
		$build = json_decode( $this->contents( $this->theme_zip(), self::THEME_ROOT . 'build.json' ), true );
		$this->assertIsArray( $build );
		$this->assertSame( $version_match[1], (string) ( $build['version'] ?? '' ) );
		$repo_build = json_decode( (string) file_get_contents( $this->repo_dir() . '/build.json' ), true );
		$this->assertSame( (string) ( $repo_build['build_id'] ?? '' ), (string) ( $build['build_id'] ?? '' ) );

		// dist が無い ZIP はテーマが旧 assets へ黙って落ちる。Release はビルド後に包むので、同じ契約を要求する。
		$manifest = json_decode( $this->contents( $this->theme_zip(), self::THEME_ROOT . 'dist/.vite/manifest.json' ), true );
		$this->assertIsArray( $manifest, '配布ZIPに dist/.vite/manifest.json がありません' );
		$main_file = is_array( $manifest['src/main.js'] ?? null ) ? (string) ( $manifest['src/main.js']['file'] ?? '' ) : '';
		$this->assertMatchesRegularExpression( '#^js/main\.[^/]+\.js$#', $main_file );
		$this->assertNotSame( '', $this->contents( $this->theme_zip(), self::THEME_ROOT . 'dist/' . $main_file ), 'main バンドルが ZIP に無い' );
		$vendor_file = '';
		foreach ( $manifest as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['file'] ?? null ) && 1 === preg_match( '#^js/vendor\.[^/]+\.js$#', $entry['file'] ) ) {
				$vendor_file = $entry['file'];
				break;
			}
		}
		$this->assertNotSame( '', $vendor_file, 'vendor チャンクが manifest に無い' );
		$this->assertNotSame( '', $this->contents( $this->theme_zip(), self::THEME_ROOT . 'dist/' . $vendor_file ), 'vendor バンドルが ZIP に無い' );
	}

	public function test_embedded_plugins_use_luna_brand_and_expected_versions(): void {
		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $this->theme_zip() ) );
		$found = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( ! preg_match( '#^luna-frontier/plugins-embedded/[^/]+/[^/]+\.php$#', $name ) ) {
				continue;
			}
			$header = (string) $zip->getFromIndex( $i );
			if ( ! preg_match( '/^\s*\*?\s*Plugin Name:/m', substr( $header, 0, 1200 ) ) ) {
				continue;
			}
			$this->assertMatchesRegularExpression( '/^\s*\*?\s*Plugin Name:\s*Luna\b/m', substr( $header, 0, 1200 ), $name );
			$expected_version = str_contains( $name, '/luna-interactive/' ) ? '1.5.1' : ( str_contains( $name, '/node-library/' ) ? $this->library_version() : ( str_contains( $name, '/node-ai-tools/' ) ? '1.6.0' : '1.4.0' ) );
			$this->assertMatchesRegularExpression( '/^\s*\*?\s*Version:\s*' . preg_quote( $expected_version, '/' ) . '\s*$/m', substr( $header, 0, 1200 ), $name );
			$found++;
		}
		$zip->close();
		$this->assertSame( 13, $found, 'Lunaブランドの埋め込みプラグイン数' );
	}

	public function test_standalone_plugin_archives_keep_slug_and_expected_header(): void {
		$archives = glob( $this->repo_dir() . '/production_plugins/*.zip' ) ?: [];
		$this->assertCount( 13, $archives );
		foreach ( $archives as $archive ) {
			$zip = new ZipArchive();
			$this->assertTrue( true === $zip->open( $archive ), 'ZIPを開けません: ' . basename( $archive ) );
			$main = null;
			$roots = [];
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$name = (string) $zip->getNameIndex( $i );
				$roots[ strtok( $name, '/' ) ] = true;
				if ( str_ends_with( $name, '.php' ) && preg_match( '/^\s*\*?\s*Plugin Name:/m', substr( (string) $zip->getFromIndex( $i ), 0, 1200 ) ) ) {
					$main = (string) $zip->getFromIndex( $i );
				}
			}
			$zip->close();
			$this->assertSame( [ pathinfo( $archive, PATHINFO_FILENAME ) => true ], $roots, basename( $archive ) . ' のZIPルート/slug' );
			$this->assertNotNull( $main, basename( $archive ) . ' のメインファイル' );
			$this->assertMatchesRegularExpression( '/^\s*\*?\s*Plugin Name:\s*Luna\b/m', substr( (string) $main, 0, 1200 ), basename( $archive ) );
			$expected_version = 'node-library.zip' === basename( $archive )
				? $this->library_version()
				: ( 'node-ai-tools.zip' === basename( $archive )
					? '1.6.0'
					: ( 'luna-interactive.zip' === basename( $archive ) ? '1.5.1' : '1.4.0' ) );
			$this->assertMatchesRegularExpression( '/^\s*\*?\s*Version:\s*' . preg_quote( $expected_version, '/' ) . '\s*$/m', substr( (string) $main, 0, 1200 ), basename( $archive ) );
		}
	}

	/** 単体配布プラグイン ZIP の全ファイルが plugins-embedded/ の正本ソースと SHA-256 完全一致すること。 */
	public function test_standalone_plugin_archives_match_embedded_source_sha256(): void {
		$archives = glob( $this->repo_dir() . '/production_plugins/*.zip' ) ?: [];
		$this->assertCount( 13, $archives );

		foreach ( $archives as $archive ) {
			$slug       = pathinfo( $archive, PATHINFO_FILENAME );
			$source_dir = $this->repo_dir() . '/plugins-embedded/' . $slug;
			$this->assertDirectoryExists( $source_dir, '正本ソースが存在しません: ' . $slug );

			$zip = new ZipArchive();
			$this->assertTrue( true === $zip->open( $archive ), 'ZIPを開けません: ' . basename( $archive ) );
			$zip_hashes = [];
			$prefix     = $slug . '/';
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$name = (string) $zip->getNameIndex( $i );
				if ( str_ends_with( $name, '/' ) ) {
					continue;
				}
				$this->assertStringStartsWith( $prefix, $name, basename( $archive ) . ' の不正なエントリ: ' . $name );
				$rel = substr( $name, strlen( $prefix ) );
				if ( '.DS_Store' === basename( $rel ) ) {
					continue;
				}
				$zip_hashes[ $rel ] = hash( 'sha256', (string) $zip->getFromIndex( $i ) );
			}
			$zip->close();

			$source_hashes = [];
			$iterator      = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $source_dir, FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() || '.DS_Store' === $file->getFilename() ) {
					continue;
				}
				$rel                   = str_replace( $source_dir . '/', '', $file->getPathname() );
				$source_hashes[ $rel ] = hash_file( 'sha256', $file->getPathname() );
			}

			ksort( $zip_hashes );
			ksort( $source_hashes );

			$this->assertSame(
				$source_hashes,
				$zip_hashes,
				sprintf( 'production_plugins/%s.zip が plugins-embedded/%s/ と一致しません。scripts/build-plugin-zips.sh で再生成してください。', $slug, $slug )
			);
		}
	}

	/** 画像修復と実行時PHPが、検証したソースと同じ内容で同梱されること。 */
	public function test_image_repair_and_runtime_php_match_source(): void {
		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $this->theme_zip() ) );
		$required = [
			'inc/image-repair.php',
			'plugins-embedded/node-library/includes/class-luna-release.php',
			'inc/image-repair-admin.php',
			'assets/js/image-repair.js',
			'plugins-embedded/node-image-compressor/includes/class-webp-converter.php',
		];
		$source = $this->repo_dir() . '/src';
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
				$required[] = 'src/' . str_replace( $source . '/', '', $file->getPathname() );
			}
		}
		foreach ( $required as $relative ) {
			$this->assertSame(
				file_get_contents( $this->repo_dir() . '/' . $relative ),
				$zip->getFromName( self::THEME_ROOT . $relative ),
				$relative . ' がZIP内で欠損またはソースと不一致'
			);
		}
		$zip->close();
	}
}
