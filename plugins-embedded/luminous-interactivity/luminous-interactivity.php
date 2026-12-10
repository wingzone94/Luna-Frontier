<?php
/**
 * Plugin Name:  Luna Interactivity
 * Plugin URI:   https://github.com/wingzone94/Node
 * Description:  スポイラー（目隠し）、CERO Z 年齢確認ダイアログ。Luna Frontier テーマと連携。
 * Version:      1.4.0
 * Author:       Luminous Core Teams
 * Author URI:   https://github.com/wingzone94
 * License:      MIT
 * Text Domain:  luminous-interactivity
 * Requires PHP: 8.0
 *
 * @package Luminous_Interactivity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * テーマ同梱版が先に読み込まれていても、単体版の通常有効化を致命的エラーにしない。
 * Node Connect と同じく、定数は実行時、クラスは条件付きで宣言する。
 * 先に読み込まれた版の URL 定数を維持し、次のリクエストでは有効な単体版が先に定義する。
 */
if ( defined( 'LUMINOUS_INTER_VERSION' ) ) {
	return;
}

define( 'LUMINOUS_INTER_VERSION', '1.4.0' );
define( 'LUMINOUS_INTER_DIR', plugin_dir_path( __FILE__ ) );

$luminous_inter_embedded_dir = get_template_directory() . '/plugins-embedded/luminous-interactivity/';
$luminous_inter_embedded_real = is_dir( $luminous_inter_embedded_dir ) ? realpath( $luminous_inter_embedded_dir ) : false;
$luminous_inter_loaded_real   = realpath( __DIR__ );
define(
	'LUMINOUS_INTER_URL',
	is_string( $luminous_inter_loaded_real ) && is_string( $luminous_inter_embedded_real ) && $luminous_inter_loaded_real === $luminous_inter_embedded_real
		? get_template_directory_uri() . '/plugins-embedded/luminous-interactivity/'
		: plugin_dir_url( __FILE__ )
);
unset( $luminous_inter_embedded_dir, $luminous_inter_embedded_real, $luminous_inter_loaded_real );

if ( ! class_exists( 'Luminous_Interactivity', false ) ) :

/**
 * プラグイン初期化
 */
final class Luminous_Interactivity {

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->load_dependencies();
		$this->register_hooks();
	}

	private function load_dependencies(): void {
		require_once LUMINOUS_INTER_DIR . 'includes/spoiler.php';
		require_once LUMINOUS_INTER_DIR . 'includes/cero-z.php';
		require_once LUMINOUS_INTER_DIR . 'includes/article-spoiler.php';

		if ( is_admin() ) {
			require_once LUMINOUS_INTER_DIR . 'admin/meta-box-cero-z.php';
		}
	}

	private function register_hooks(): void {
		// テーマの Hook に応答: CERO Z 判定
		add_filter( 'luminous_content_requires_age_gate', [ $this, 'check_age_gate' ], 10, 2 );

		// テーマの Hook に応答: 年齢確認ダイアログの出力
		add_action( 'luminous_render_age_gate', [ $this, 'render_age_gate_dialog' ] );

		// フロントエンドアセットの読み込み
		add_action( 'luminous_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		add_action( 'init', [ $this, 'register_spoiler_editor' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_spoiler_style' ] );
		add_filter( 'render_block', 'luminous_spoiler_render_formats' );
		add_filter( 'render_block_node/spoiler', [ $this, 'enqueue_spoiler_script' ] );

		// ショートコード
		add_shortcode( 'spoiler', 'luminous_spoiler_shortcode' );
	}

	public function register_spoiler_editor(): void {
		wp_register_script(
			'luminous-interactivity',
			LUMINOUS_INTER_URL . 'assets/js/interactivity.js',
			[],
			filemtime( LUMINOUS_INTER_DIR . 'assets/js/interactivity.js' ),
			true
		);
		wp_register_style(
			'luminous-spoiler-editor',
			LUMINOUS_INTER_URL . 'blocks/spoiler/editor.css',
			[],
			filemtime( LUMINOUS_INTER_DIR . 'blocks/spoiler/editor.css' )
		);
		wp_register_script(
			'luminous-spoiler-editor',
			LUMINOUS_INTER_URL . 'assets/js/spoiler-editor.js',
			[ 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-rich-text' ],
			filemtime( LUMINOUS_INTER_DIR . 'assets/js/spoiler-editor.js' ),
			true
		);
		register_block_type( LUMINOUS_INTER_DIR . 'blocks/spoiler' );
	}

	public function enqueue_spoiler_script( string $html ): string {
		wp_enqueue_script( 'luminous-interactivity' );
		return $html;
	}

	public function enqueue_spoiler_style(): void {
		// Inline formats can also come from synced patterns, query loops and widgets.
		wp_enqueue_style(
			'luminous-spoiler',
			LUMINOUS_INTER_URL . 'assets/css/spoiler.css',
			[],
			filemtime( LUMINOUS_INTER_DIR . 'assets/css/spoiler.css' )
		);
	}

	public function check_age_gate( bool $requires, int $post_id ): bool {
		if ( get_post_meta( $post_id, '_node_is_cero_z', true ) === '1' ) {
			return true;
		}
		return $requires;
	}

	public function render_age_gate_dialog( int $post_id ): void {
		luminous_cero_z_render_dialog( $post_id );
	}

	public function enqueue_assets(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( $post instanceof WP_Post ) {
			if ( '1' !== get_post_meta( $post->ID, '_node_is_cero_z', true ) && ! luminous_article_has_spoiler( $post->ID ) ) {
				return;
			}
		}
		wp_enqueue_style(
			'luminous-interactivity',
			LUMINOUS_INTER_URL . 'assets/css/interactivity.css',
			[],
			(string) filemtime( LUMINOUS_INTER_DIR . 'assets/css/interactivity.css' )
		);
		wp_enqueue_script( 'luminous-interactivity' );
	}
}

endif;

if ( ! function_exists( 'luminous_interactivity_init' ) ) :

/**
 * プラグイン起動
 */
function luminous_interactivity_init(): void {
	Luminous_Interactivity::instance();
}

endif;

add_action( 'plugins_loaded', 'luminous_interactivity_init' );
