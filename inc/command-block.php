<?php
/**
 * Register the Luna Frontier command block.
 *
 * @package Luminous_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register editor assets and block metadata.
 */
function luna_frontier_register_command_block(): void {
	$relative = '/blocks/command';
	$path     = NODE_THEME_DIR . $relative;
	$url      = NODE_THEME_URI . $relative;

	wp_register_script(
		'luna-frontier-command-editor',
		$url . '/editor.js',
		array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ),
		(string) filemtime( $path . '/editor.js' ),
		true
	);
	wp_set_script_translations( 'luna-frontier-command-editor', 'node' );

	wp_register_script(
		'luna-frontier-command-view',
		$url . '/view.js',
		array(),
		(string) filemtime( $path . '/view.js' ),
		true
	);
	wp_register_style(
		'luna-frontier-command-view',
		$url . '/style.css',
		array(),
		(string) filemtime( $path . '/style.css' )
	);

	$font_styles = array();
	if ( is_admin() && node_code_font_is_enabled() ) {
		wp_register_style( 'luna-frontier-command-jetbrains', node_get_code_font_stylesheet_url(), array(), null );
		wp_register_style( 'luna-frontier-command-m-plus', node_get_mplus_code_font_stylesheet_url(), array(), null );
		$font_styles = array( 'luna-frontier-command-jetbrains', 'luna-frontier-command-m-plus' );
	}
	wp_register_style(
		'luna-frontier-command-editor',
		$url . '/editor.css',
		$font_styles,
		(string) filemtime( $path . '/editor.css' )
	);
	if ( $font_styles ) {
		wp_add_inline_style(
			'luna-frontier-command-editor',
			'.lf-command-editor__body { --lf-command-editor-font: "JetBrains Mono", "M PLUS 1 Code", ui-monospace, monospace; }'
		);
	}

	register_block_type( $path );
}

add_action( 'init', 'luna_frontier_register_command_block' );
