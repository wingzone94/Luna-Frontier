<?php
/**
 * Plugin Name:  Luna Nexus
 * Plugin URI:   https://github.com/wingzone94/Node
 * Description:  ゲーム・アプリ情報の管理、商品カード、ブログカード（OGP 取得）。Luna Frontier テーマと連携。
 * Version:      1.4.0
 * Author:       Luminous Core Teams
 * Author URI:   https://github.com/wingzone94
 * License:      MIT
 * Text Domain:  luminous-nexus
 * Requires PHP: 8.0
 *
 * @package Luminous_Nexus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * テーマ同梱版が先に読み込まれていても、単体版の通常有効化を致命的エラーにしない。
 * アセット URL は同梱ディレクトリの有無ではなく、このリクエストで実際に読み込んだファイルを基準にする。
 */
if ( defined( 'LUMINOUS_NEXUS_VERSION' ) ) {
	return;
}

define( 'LUMINOUS_NEXUS_VERSION', '1.4.0' );
define( 'LUMINOUS_NEXUS_DIR', plugin_dir_path( __FILE__ ) );

$luminous_nexus_embedded_dir  = get_template_directory() . '/plugins-embedded/luminous-nexus/';
$luminous_nexus_embedded_real = is_dir( $luminous_nexus_embedded_dir ) ? realpath( $luminous_nexus_embedded_dir ) : false;
$luminous_nexus_loaded_real   = realpath( __DIR__ );
define(
	'LUMINOUS_NEXUS_URL',
	is_string( $luminous_nexus_loaded_real ) && is_string( $luminous_nexus_embedded_real ) && $luminous_nexus_loaded_real === $luminous_nexus_embedded_real
		? get_template_directory_uri() . '/plugins-embedded/luminous-nexus/'
		: plugin_dir_url( __FILE__ )
);
unset( $luminous_nexus_embedded_dir, $luminous_nexus_embedded_real, $luminous_nexus_loaded_real );

if ( ! class_exists( 'Luminous_Nexus', false ) ) :

/**
 * プラグイン初期化
 */
final class Luminous_Nexus {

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
		require_once LUMINOUS_NEXUS_DIR . 'includes/shortcode-blogcard.php';
		require_once LUMINOUS_NEXUS_DIR . 'includes/shortcode-product.php';

		if ( is_admin() ) {
			require_once LUMINOUS_NEXUS_DIR . 'includes/meta-box-game-info.php';
			require_once LUMINOUS_NEXUS_DIR . 'includes/admin-settings.php';
		}
	}

	private function register_hooks(): void {
		// テーマの Hook に応答: 記事ヘッダー直後に Nexus カードを挿入
		add_action( 'luminous_after_article_header', [ $this, 'render_nexus_card' ] );

		// ショートコード登録（テーマ inc/blogcard.php が先に登録済みの場合はスキップ）
		if ( ! shortcode_exists( 'blogcard' ) ) {
			add_shortcode( 'blogcard', 'luminous_nexus_blogcard_shortcode' );
		}
		add_shortcode( 'product_card', 'luminous_nexus_product_card_shortcode' );
		add_shortcode( 'm3_product', 'luminous_nexus_product_card_shortcode' );

		// URL の自動ブログカード変換（テーマ側で未登録の場合のみ）
		if ( ! has_filter( 'the_content', 'node_auto_blogcard' ) ) {
			add_filter( 'the_content', [ $this, 'auto_blogcard' ], 11 );
		}

		// Amazon oEmbed の無効化
		add_filter( 'oembed_providers', [ $this, 'disable_amazon_oembed' ] );
	}

	public function render_nexus_card( int $post_id ): void {
		$game_info = get_post_meta( $post_id, '_node_game_info', true );
		if ( is_array( $game_info ) && ! empty( $game_info['title'] ) ) {
			$info = $game_info;
			include LUMINOUS_NEXUS_DIR . 'templates/card-nexus.php';
		}
	}

	public function auto_blogcard( string $content ): string {
		$pattern = '/^(<p>)?(https?:\/\/[-_.!~*\'()a-zA-Z0-9;\/?:\@&=+\$,%#]+)(<\/p>)?$/im';
		return preg_replace_callback( $pattern, function ( $matches ) {
			return luminous_nexus_blogcard_shortcode( [ 'url' => $matches[2] ] );
		}, $content );
	}

	public function disable_amazon_oembed( array $providers ): array {
		foreach ( $providers as $url => $provider ) {
			if ( strpos( $url, 'amazon' ) !== false ) {
				unset( $providers[ $url ] );
			}
		}
		return $providers;
	}
}

endif;

if ( ! function_exists( 'luminous_nexus_init' ) ) :

/**
 * プラグイン起動
 */
function luminous_nexus_init(): void {
	Luminous_Nexus::instance();
}

endif;

add_action( 'plugins_loaded', 'luminous_nexus_init' );
