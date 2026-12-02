<?php
/**
 * OGP / Twitter Card meta output.
 *
 * @package Node_SEO_Tools
 */

namespace Node\SEO\Tools\Share;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Meta_Output {
	private const FEATURED_IMAGE_META = '_node_ogp_use_featured_image';

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_featured_image_meta' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
		External_Head::register();
		add_action( 'wp_head', array( $this, 'inject_ogp_tags' ), 5 );
		add_action( 'node_seo_fallback_head', array( $this, 'inject_ogp_tags' ) );
	}

	public function register_featured_image_meta(): void {
		register_post_meta(
			'post',
			self::FEATURED_IMAGE_META,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'default'           => false,
				'show_in_rest'      => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ): bool {
					return current_user_can( 'edit_post', (int) $post_id );
				},
			)
		);
	}

	public function enqueue_editor_assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->post_type ) {
			return;
		}

		$path = NODE_SEO_TOOLS_DIR . 'assets/js/ogp-featured-toggle.js';
		if ( ! is_readable( $path ) ) {
			return;
		}

		wp_enqueue_script(
			'node-seo-ogp-featured-toggle',
			NODE_SEO_TOOLS_URL . 'assets/js/ogp-featured-toggle.js',
			array( 'wp-components', 'wp-data', 'wp-edit-post', 'wp-element', 'wp-plugins' ),
			NODE_SEO_TOOLS_VERSION . '.' . (string) filemtime( $path ),
			true
		);

		wp_localize_script(
			'node-seo-ogp-featured-toggle',
			'nodeSeoOgpData',
			array(
				'canConvert' => current_user_can( 'manage_options' ) && function_exists( 'node_ic_ajax_convert_one' ),
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'node_ic_action' ),
			)
		);
	}

	public function inject_ogp_tags(): void {
		$is_front_page = ( is_front_page() || ( is_home() && ! get_option( 'page_on_front' ) && ! get_queried_object_id() ) ) && ! get_query_var( 'node_all_articles' ) && ! get_query_var( 'node_spotlight' );
		if ( ! $is_front_page && ! is_singular( 'post' ) ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( is_preview() || is_feed() || is_404() || ( is_singular() && (
			'publish' !== get_post_status( $post_id ) || '' !== get_post_field( 'post_password', $post_id, 'raw' )
		) ) ) {
			return;
		}
		$show_og      = ! apply_filters( 'node_seo_external_owns', false, 'og:url' );
		$show_twitter = ! apply_filters( 'node_seo_external_owns', false, 'twitter:card' );
		if ( ! $show_og && ! $show_twitter ) {
			return;
		}
		if ( is_singular() ) {
			$url = wp_get_canonical_url( $post_id );
		} elseif ( function_exists( 'node_indexing_listing_url' ) ) {
			$url = node_indexing_listing_url();
		} else {
			global $wp_rewrite;
			$paged = (int) get_query_var( 'paged' );
			$url   = home_url( '/' );
			if ( $paged > 1 ) {
				$prefix = $wp_rewrite->using_index_permalinks() ? $wp_rewrite->index . '/' : '';
				$url = $wp_rewrite->using_permalinks()
					? home_url( user_trailingslashit( '/' . $prefix . $wp_rewrite->pagination_base . '/' . $paged, 'paged' ) )
					: add_query_arg( 'paged', $paged, $url );
			}
		}
		if ( ! $url ) {
			return;
		}
		// トップはヒーロースライダーと同じブランド画像を共有する。
		$image   = $is_front_page
			? array(
				'url'    => get_theme_file_uri( 'assets/images/luminous-core-card-image-m3.webp' ),
				'width'  => 1200,
				'height' => 630,
				'type'   => 'image/webp',
			)
			: $this->resolve_image( $post_id );
		$ogp_url = $image['url'];
		if ( '' === $ogp_url ) {
			return;
		}

		$title          = $is_front_page ? get_bloginfo( 'name' ) : get_the_title( $post_id );
		$image_alt      = ! $is_front_page && has_post_thumbnail( $post_id ) ? $title : 'Luminous Core';
		$desc           = $is_front_page ? wp_strip_all_tags( get_bloginfo( 'description' ) ) : $this->build_share_description( $post_id );
		$twitter_site   = (string) apply_filters( 'node_seo_twitter_site', '@Luminous_Core_' );
		$twitter_domain = wp_parse_url( home_url(), PHP_URL_HOST );
		$card_type      = 'summary_large_image';

		$og = array(
			'og:type'        => $is_front_page ? 'website' : 'article',
			'og:title'       => $title,
			'og:description' => $desc,
			'og:url'         => esc_url_raw( apply_filters( 'node_seo_fallback_canonical_url', $url ) ),
			'og:site_name'   => get_bloginfo( 'name' ),
			'og:locale'      => 'ja_JP',
		);
		if ( ! $is_front_page ) {
			$og['article:published_time'] = get_the_date( 'c', $post_id );
			$og['article:modified_time']  = get_the_modified_date( 'c', $post_id );
		}
		$og['og:image'] = esc_url_raw( $ogp_url );
		if ( str_starts_with( $ogp_url, 'https://' ) ) {
			$og['og:image:secure_url'] = $og['og:image'];
		}
		$og['og:image:width']  = $image['width'];
		$og['og:image:height'] = $image['height'];
		$og['og:image:type']   = $image['type'];
		$og['og:image:alt']    = $image_alt;

		$twitter = array(
			'twitter:card'        => $card_type,
			'twitter:site'        => $twitter_site,
			'twitter:domain'      => $twitter_domain,
			'twitter:title'       => $title,
			'twitter:description' => $desc,
			'twitter:image'       => $og['og:image'],
			'twitter:image:src'   => $og['og:image'],
			'twitter:image:alt'   => $image_alt,
		);
		foreach ( array_merge( $show_og ? $og : array(), $show_twitter ? $twitter : array() ) as $key => $value ) {
			// Some providers emit a partial group, for example og:title without og:url.
			if ( '' === (string) $value || apply_filters( 'node_seo_external_owns', false, $key ) ) {
				continue;
			}
			printf( '<meta %s="%s" content="%s" />' . "\n",
				str_starts_with( $key, 'twitter:' ) ? 'name' : 'property', esc_attr( $key ), esc_attr( (string) $value )
			);
		}
	}

	/**
	 * @return array{url: string, width: int, height: int, type: string}
	 */
	private function resolve_image( int $post_id ): array {
		if ( rest_sanitize_boolean( get_post_meta( $post_id, self::FEATURED_IMAGE_META, true ) ) ) {
			$attachment_id = (int) get_post_thumbnail_id( $post_id );
			if ( $attachment_id > 0 ) {
				$image = wp_get_attachment_image_src( $attachment_id, 'full' );
				$type  = get_post_mime_type( $attachment_id );
				if ( is_array( $image ) && ! empty( $image[0] ) && $image[1] > 0 && $image[2] > 0 && is_string( $type ) && in_array( $type, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
					return array(
						'url'    => set_url_scheme( $image[0], 'https' ),
						'width'  => (int) $image[1],
						'height' => (int) $image[2],
						'type'   => $type,
					);
				}
			}
		}

		return array(
			'url'    => $this->resolve_ogp_image_url( $post_id ),
			'width'  => 1200,
			'height' => 630,
			'type'   => 'image/png',
		);
	}

	/**
	 * SNS向け説明文（HTML実体・WordPress省略記号を正規化、120文字上限）
	 */
	private function build_share_description( int $post_id ): string {
		$desc = wp_strip_all_tags( get_the_excerpt( $post_id ) );
		$desc = html_entity_decode( $desc, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$desc = preg_replace( '/\[\s*(?:&hellip;|…|\.\.\.)\s*\]/u', '…', $desc ) ?? $desc;
		$desc = preg_replace( '/\.{3,}/u', '…', $desc ) ?? $desc;
		$desc = trim( preg_replace( '/\s+/u', ' ', $desc ) ?? $desc );

		if ( function_exists( 'mb_strlen' ) && mb_strlen( $desc ) > 120 ) {
			$desc = mb_substr( $desc, 0, 119 ) . '…';
		}

		return $desc;
	}

	/**
	 * Resolve a cache-busted HTTPS OGP image URL for SNS crawlers.
	 */
	private function resolve_ogp_image_url( int $post_id ): string {
		$url = get_post_meta( $post_id, '_node_ogp_image_url', true );
		if ( ! is_string( $url ) || '' === $url ) {
			$upload_dir = wp_upload_dir();
			$filepath   = trailingslashit( $upload_dir['basedir'] ) . 'ogp/ogp-' . $post_id . '.png';
			if ( ! is_file( $filepath ) ) {
				return '';
			}
			$url = trailingslashit( $upload_dir['baseurl'] ) . 'ogp/ogp-' . $post_id . '.png';
		}

		$url = set_url_scheme( $url, 'https' );

		$mtime = (int) get_post_meta( $post_id, '_node_ogp_image_mtime', true );
		if ( $mtime <= 0 ) {
			$path = $this->url_to_upload_path( $url );
			if ( '' !== $path && is_file( $path ) ) {
				$mtime = (int) filemtime( $path );
			}
		}

		if ( $mtime > 0 ) {
			$url = add_query_arg( 'v', (string) $mtime, $url );
		}

		return $url;
	}

	private function url_to_upload_path( string $url ): string {
		$upload_dir = wp_upload_dir();
		$baseurl    = trailingslashit( $upload_dir['baseurl'] );
		$basedir    = trailingslashit( $upload_dir['basedir'] );

		if ( ! str_starts_with( $url, $baseurl ) ) {
			$path = wp_parse_url( $url, PHP_URL_PATH );
			if ( ! is_string( $path ) || '' === $path ) {
				return '';
			}
			$relative = ltrim( $path, '/' );
			$uploads  = ltrim( wp_parse_url( $baseurl, PHP_URL_PATH ) ?? '', '/' );
			if ( '' !== $uploads && str_starts_with( $relative, $uploads ) ) {
				$relative = ltrim( substr( $relative, strlen( $uploads ) ), '/' );
			}
			return $basedir . $relative;
		}

		return $basedir . ltrim( substr( $url, strlen( $baseurl ) ), '/' );
	}
}
