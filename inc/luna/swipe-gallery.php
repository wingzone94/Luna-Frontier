<?php
/**
 * Luna Frontier — スワイプギャラリーブロック & 画像スポイラー機能
 *
 * - Gutenberg ブロック `luna-frontier/swipe-gallery` の登録とサーバーサイド描画
 * - 既存 `core/image` ブロックのネタバレ防止拡張（`render_block` 経由でブロック検証エラーを回避）
 * - 必要なページにのみ CSS / JS アセットを条件付き読み込み
 * - RSS / 抜粋 / OGP / Lightbox からの未解除ネタバレ露出を防止
 *
 * 注意:
 * CSS のぼかしとオーバーレイは読者の誤閲覧を防ぐ UX 機能であり、アクセス制御ではない。
 * 機密画像や閲覧制限が必要なコンテンツの保護には使用しないこと。
 *
 * @package LunaFrontier
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 許可されるアスペクト比プリセット。
 *
 * @return array<string, string>
 */
function luna_frontier_swipe_gallery_aspect_ratios(): array {
	return array(
		'16/9' => '16 / 9',
		'4/3'  => '4 / 3',
		'3/2'  => '3 / 2',
		'1/1'  => '1 / 1',
		'4/5'  => '4 / 5',
		'auto' => 'auto',
	);
}

/**
 * スワイプギャラリー・画像スポイラー用の Material Symbols をサブセットへ追加する。
 *
 * @param string[] $names アイコン名一覧。
 * @return string[]
 */
function luna_frontier_swipe_gallery_icon_names( array $names ): array {
	return array_merge(
		$names,
		array(
			'broken_image',
			'chevron_left',
			'chevron_right',
			'photo_library',
			'visibility',
			'visibility_off',
		)
	);
}
add_filter( 'node_icon_font_names', 'luna_frontier_swipe_gallery_icon_names' );

/**
 * スワイプギャラリー・画像スポイラー用アセットを登録する。
 * 実際の enqueue はブロック描画時にのみ行う。
 */
function luna_frontier_register_swipe_gallery_assets(): void {
	$style_entry = function_exists( 'luna_frontier_manifest_entry' )
		? luna_frontier_manifest_entry( 'src/luna/styles/luna-swipe-gallery.css' )
		: null;

	if ( null !== $style_entry ) {
		$style_file = $style_entry['css'][0] ?? $style_entry['file'];
		if ( '.css' === substr( $style_file, -4 ) ) {
			wp_register_style(
				'luna-frontier-swipe-gallery',
				luna_frontier_asset_url( $style_entry['base'], $style_file ),
				array(),
				luna_frontier_asset_version( $style_file, $style_entry['base'] )
			);
		}
	} elseif ( is_readable( LUNA_FRONTIER_DIR . '/assets/css/luna-swipe-gallery.css' ) ) {
		wp_register_style(
			'luna-frontier-swipe-gallery',
			LUNA_FRONTIER_URI . '/assets/css/luna-swipe-gallery.css',
			array(),
			luna_frontier_version() . '.' . (string) filemtime( LUNA_FRONTIER_DIR . '/assets/css/luna-swipe-gallery.css' )
		);
	}

	$script_entry = function_exists( 'luna_frontier_manifest_entry' )
		? luna_frontier_manifest_entry( 'src/luna/swipe-gallery.js' )
		: null;

	if ( null !== $script_entry ) {
		wp_register_script(
			'luna-frontier-swipe-gallery',
			luna_frontier_asset_url( $script_entry['base'], $script_entry['file'] ),
			array(),
			luna_frontier_asset_version( $script_entry['file'], $script_entry['base'] ),
			true
		);
	} elseif ( is_readable( LUNA_FRONTIER_DIR . '/assets/js/luna-swipe-gallery.js' ) ) {
		wp_register_script(
			'luna-frontier-swipe-gallery',
			LUNA_FRONTIER_URI . '/assets/js/luna-swipe-gallery.js',
			array(),
			luna_frontier_version() . '.' . (string) filemtime( LUNA_FRONTIER_DIR . '/assets/js/luna-swipe-gallery.js' ),
			true
		);
	}

	$editor_js_rel  = 'assets/js/luna-swipe-gallery-editor.js';
	$editor_css_rel = 'assets/css/luna-swipe-gallery-editor.css';
	$editor_js_abs  = LUNA_FRONTIER_DIR . '/' . $editor_js_rel;
	$editor_css_abs = LUNA_FRONTIER_DIR . '/' . $editor_css_rel;

	if ( is_readable( $editor_js_abs ) ) {
		wp_register_script(
			'luna-frontier-swipe-gallery-editor',
			LUNA_FRONTIER_URI . '/' . $editor_js_rel,
			array(
				'wp-blocks',
				'wp-block-editor',
				'wp-components',
				'wp-compose',
				'wp-element',
				'wp-hooks',
				'wp-i18n',
			),
			luna_frontier_version() . '.' . (string) filemtime( $editor_js_abs ),
			true
		);
	}

	if ( is_readable( $editor_css_abs ) ) {
		wp_register_style(
			'luna-frontier-swipe-gallery-editor',
			LUNA_FRONTIER_URI . '/' . $editor_css_rel,
			array( 'wp-edit-blocks' ),
			luna_frontier_version() . '.' . (string) filemtime( $editor_css_abs )
		);
	}
}
add_action( 'init', 'luna_frontier_register_swipe_gallery_assets', 9 );

/**
 * フロントエンド用スクリプトを type="module" で読み込む。
 *
 * @param string $tag    script タグ。
 * @param string $handle ハンドル名。
 * @return string
 */
function luna_frontier_swipe_gallery_script_module_type( string $tag, string $handle ): string {
	if ( 'luna-frontier-swipe-gallery' !== $handle ) {
		return $tag;
	}

	if ( false !== strpos( $tag, ' type=' ) ) {
		return str_replace(
			" type='text/javascript'",
			" type='module'",
			str_replace( ' type="text/javascript"', ' type="module"', $tag )
		);
	}

	return str_replace( '<script ', '<script type="module" ', $tag );
}
add_filter( 'script_loader_tag', 'luna_frontier_swipe_gallery_script_module_type', 10, 2 );

/**
 * 必要なページにのみフロントエンド CSS / JS を enqueue する。
 */
function luna_frontier_enqueue_swipe_gallery_frontend_assets(): void {
	if ( is_admin() || is_feed() ) {
		return;
	}

	if ( wp_style_is( 'luna-frontier-swipe-gallery', 'registered' ) ) {
		wp_enqueue_style( 'luna-frontier-swipe-gallery' );
	}
	if ( wp_script_is( 'luna-frontier-swipe-gallery', 'registered' ) ) {
		wp_enqueue_script( 'luna-frontier-swipe-gallery' );
	}
}

/**
 * ブロックエディター用に core/image 拡張およびギャラリーエディターアセットを読み込む。
 */
function luna_frontier_enqueue_swipe_gallery_editor_assets(): void {
	if ( wp_script_is( 'luna-frontier-swipe-gallery-editor', 'registered' ) ) {
		wp_enqueue_script( 'luna-frontier-swipe-gallery-editor' );
	}
	if ( wp_style_is( 'luna-frontier-swipe-gallery-editor', 'registered' ) ) {
		wp_enqueue_style( 'luna-frontier-swipe-gallery-editor' );
	}
}
add_action( 'enqueue_block_editor_assets', 'luna_frontier_enqueue_swipe_gallery_editor_assets' );

/**
 * `luna-frontier/swipe-gallery` ブロックを登録する。
 */
function luna_frontier_register_swipe_gallery_block(): void {
	if ( ! function_exists( 'register_block_type' ) ) {
		return;
	}

	register_block_type(
		'luna-frontier/swipe-gallery',
		array(
			'api_version'     => 3,
			'editor_script'   => 'luna-frontier-swipe-gallery-editor',
			'editor_style'    => 'luna-frontier-swipe-gallery-editor',
			'render_callback' => 'luna_frontier_render_swipe_gallery_block',
			'supports'        => array(
				'align' => array( 'wide', 'full' ),
				'html'  => false,
			),
			'attributes'      => array(
				'images'              => array(
					'type'    => 'array',
					'default' => array(),
				),
				'aspectRatio'         => array(
					'type'    => 'string',
					'default' => '16/9',
				),
				'objectFit'           => array(
					'type'    => 'string',
					'default' => 'contain',
				),
				'gallerySpoiler'      => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'spoilerWarning'      => array(
					'type'    => 'string',
					'default' => 'このギャラリーには重要な場面を含みます',
				),
				'spoilerButtonLabel'  => array(
					'type'    => 'string',
					'default' => 'タップして表示',
				),
				'ariaLabel'           => array(
					'type'    => 'string',
					'default' => '',
				),
			),
		)
	);
}
add_action( 'init', 'luna_frontier_register_swipe_gallery_block', 10 );

/**
 * 1枚のスライド画像をサニタイズする。
 *
 * @param mixed $raw 未検証の画像データ。
 * @return array<string, mixed>|null
 */
function luna_frontier_sanitize_gallery_slide( $raw ): ?array {
	if ( ! is_array( $raw ) ) {
		return null;
	}

	$id  = isset( $raw['id'] ) ? absint( $raw['id'] ) : 0;
	$url = isset( $raw['url'] ) && is_string( $raw['url'] ) ? esc_url_raw( trim( $raw['url'] ) ) : '';

	if ( $id <= 0 && '' === $url ) {
		return null;
	}

	$warning = isset( $raw['spoilerWarning'] ) && is_string( $raw['spoilerWarning'] )
		? trim( sanitize_text_field( $raw['spoilerWarning'] ) )
		: '';
	if ( '' === $warning ) {
		$warning = 'この画像には重要な場面を含みます';
	}

	$button_label = isset( $raw['spoilerButtonLabel'] ) && is_string( $raw['spoilerButtonLabel'] )
		? trim( sanitize_text_field( $raw['spoilerButtonLabel'] ) )
		: '';
	if ( '' === $button_label ) {
		$button_label = 'タップして表示';
	}

	return array(
		'id'                 => $id,
		'url'                => $url,
		'alt'                => isset( $raw['alt'] ) && is_string( $raw['alt'] ) ? trim( sanitize_text_field( $raw['alt'] ) ) : '',
		'caption'            => isset( $raw['caption'] ) && is_string( $raw['caption'] ) ? trim( wp_kses_post( $raw['caption'] ) ) : '',
		'credit'             => isset( $raw['credit'] ) && is_string( $raw['credit'] ) ? trim( sanitize_text_field( $raw['credit'] ) ) : '',
		'spoiler'            => ! empty( $raw['spoiler'] ),
		'spoilerWarning'     => $warning,
		'spoilerButtonLabel' => $button_label,
	);
}

/**
 * Material Symbols アイコンの HTML を返す。
 *
 * @param string $name  アイコン名。
 * @param string $class 追加クラス。
 * @return string
 */
function luna_frontier_sg_icon( string $name, string $class = '' ): string {
	$classes = trim( 'material-symbols-outlined ' . $class );
	return '<span class="' . esc_attr( $classes ) . '" aria-hidden="true">' . esc_html( $name ) . '</span>';
}

/**
 * スライド用の <img> HTML を生成する（WordPress 標準の srcset / sizes / lazy を維持）。
 *
 * スポイラー保護時は初期状態の alt を空にし、実際の alt は data-lf-alt に保持する。
 *
 * @param array<string, mixed> $slide        サニタイズ済みスライドデータ。
 * @param bool                 $is_protected 初期状態でスポイラー保護されるか。
 * @param bool                 $is_first     1枚目の画像か。
 * @return string
 */
function luna_frontier_render_gallery_slide_img( array $slide, bool $is_protected, bool $is_first ): string {
	$real_alt = (string) $slide['alt'];
	$attrs    = array(
		'class'              => 'lf-sg-img no-lightbox',
		'alt'                => $is_protected ? '' : $real_alt,
		'loading'            => $is_first ? 'eager' : 'lazy',
		'decoding'           => 'async',
		'draggable'          => 'false',
		'data-lf-no-lightbox' => 'true',
		'data-no-lightbox'   => 'true',
	);

	if ( $is_protected && '' !== $real_alt ) {
		$attrs['data-lf-alt'] = $real_alt;
	}

	if ( ! empty( $slide['id'] ) && function_exists( 'wp_get_attachment_image' ) ) {
		$img_html = wp_get_attachment_image( (int) $slide['id'], 'large', false, $attrs );
		if ( is_string( $img_html ) && '' !== $img_html ) {
			return $img_html;
		}
	}

	$url = (string) $slide['url'];
	if ( '' === $url ) {
		return '';
	}

	$attr_str = '';
	foreach ( $attrs as $key => $val ) {
		$attr_str .= ' ' . esc_attr( $key ) . '="' . esc_attr( (string) $val ) . '"';
	}

	return '<img src="' . esc_url( $url ) . '"' . $attr_str . ' />';
}

/**
 * 単一記事にスワイプギャラリーまたは画像スポイラーが含まれる場合、
 * wp_head で CSS を先行読み込みし、フッター読み込みによる未ぼかしフラッシュ（FOUC）を防ぐ。
 */
function luna_frontier_pre_enqueue_swipe_gallery_assets(): void {
	if ( is_admin() || is_feed() || ! is_singular() ) {
		return;
	}

	$post = get_post();
	if ( ! $post instanceof WP_Post || '' === $post->post_content ) {
		return;
	}

	$has_gallery = function_exists( 'has_block' )
		? has_block( 'luna-frontier/swipe-gallery', $post )
		: ( false !== strpos( $post->post_content, 'wp:luna-frontier/swipe-gallery' ) );
	$has_spoiler = false !== strpos( $post->post_content, '"lunaSpoiler":true' );

	if ( $has_gallery || $has_spoiler ) {
		luna_frontier_enqueue_swipe_gallery_frontend_assets();
	}
}
add_action( 'wp_enqueue_scripts', 'luna_frontier_pre_enqueue_swipe_gallery_assets', 25 );

/**
 * 外部 CSS の遅延・読み込み失敗（404/タイムアウト等）でもネタバレ画像が露出しないよう、
 * 最小限のクリティカルインライン CSS を1リクエストにつき1回だけ出力する。
 *
 * @return string
 */
function luna_frontier_spoiler_critical_css_once(): string {
	static $printed = false;
	if ( $printed ) {
		return '';
	}
	$printed = true;

	return '<style id="lf-spoiler-critical-css">'
		. '.lf-swipe-gallery[data-lf-gallery-spoiler="true"][data-lf-gallery-revealed="false"] .lf-sg-media-inner,'
		. '.lf-sg-slide[data-lf-slide-spoiler="true"][data-lf-revealed="false"] .lf-sg-media-inner,'
		. '.lf-image-spoiler[data-lf-revealed="false"] .lf-image-spoiler__media{'
		. 'filter:blur(28px) saturate(0.7);transform:scale(1.12);pointer-events:none}'
		. '.lf-spoiler-overlay[hidden],.lf-sg-meta[hidden],.lf-spoiler-btn[hidden],.lf-sg-badge[hidden]{display:none}'
		. '.lf-image-spoiler[data-lf-enhanced="false"]:has(.lf-is-nojs[open]) .lf-image-spoiler__media,'
		. '.lf-sg-slide:has(.lf-sg-slide-nojs[open]) .lf-sg-media-inner{filter:none;transform:none;pointer-events:auto}'
		. '.lf-image-spoiler[data-lf-enhanced="false"]:has(.lf-is-nojs[open]) .lf-spoiler-overlay--standalone,'
		. '.lf-sg-slide:has(.lf-sg-slide-nojs[open]) .lf-spoiler-overlay--slide,'
		. '.lf-swipe-gallery[data-lf-enhanced="false"]:has(> .lf-sg-gallery-nojs[open]) .lf-spoiler-overlay--gallery{display:none}'
		. '</style>';
}

/**
 * 生の post_content からネタバレ保護対象のブロック（キャプション含む）を除去する。
 * ページ分割メタディスクリプションや AI 要約への未解除ネタバレ露出を防ぐ。
 *
 * @param string $raw_content 生の投稿本文。
 * @return string
 */
function luna_frontier_strip_spoiler_blocks_from_raw( string $raw_content ): string {
	if ( '' === $raw_content ) {
		return '';
	}

	if ( function_exists( 'parse_blocks' ) && function_exists( 'serialize_blocks' ) ) {
		$blocks   = parse_blocks( $raw_content );
		$filtered = luna_frontier_filter_spoiler_parsed_blocks( $blocks );
		return serialize_blocks( $filtered );
	}

	$clean = preg_replace(
		'/<!--\s*wp:luna-frontier\/swipe-gallery\b.*?\/-->/is',
		'',
		$raw_content
	);
	$clean = preg_replace(
		'/<!--\s*wp:image\s+\{[^}]*"lunaSpoiler"\s*:\s*true[^}]*\}\s*-->.*?<!--\s*\/wp:image\s*-->/is',
		'',
		(string) $clean
	);

	return (string) $clean;
}

/**
 * parse_blocks() 結果からネタバレ保護対象ブロックを再帰的に除外する。
 *
 * @param array<int, array<string, mixed>> $blocks パース済みブロック配列。
 * @return array<int, array<string, mixed>>
 */
function luna_frontier_filter_spoiler_parsed_blocks( array $blocks ): array {
	$out = array();
	foreach ( $blocks as $block ) {
		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		if ( 'core/image' === $name && ! empty( $attrs['lunaSpoiler'] ) ) {
			continue;
		}
		if ( 'luna-frontier/swipe-gallery' === $name ) {
			continue;
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$block['innerBlocks'] = luna_frontier_filter_spoiler_parsed_blocks( $block['innerBlocks'] );
		}
		$out[] = $block;
	}
	return $out;
}

/**
 * REST API リクエストが対象投稿に対する正規の編集コンテキスト（context=edit かつ edit_post 権限あり）かを判定する。
 *
 * @param int                  $post_id 対象投稿ID（0 の場合は現在の投稿IDを参照）。
 * @param WP_REST_Request|null $request REST リクエスト（任意）。
 * @return bool
 */
function luna_frontier_is_authorized_rest_edit_context( int $post_id = 0, $request = null ): bool {
	$context = '';
	if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
		$param   = $request->get_param( 'context' );
		$context = is_string( $param ) ? $param : '';
	} elseif ( isset( $_GET['context'] ) && is_string( $_GET['context'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$context = sanitize_key( wp_unslash( $_GET['context'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	if ( 'edit' !== $context ) {
		return false;
	}

	if ( $post_id <= 0 && function_exists( 'get_the_ID' ) ) {
		$post_id = (int) get_the_ID();
	}

	if ( $post_id <= 0 || ! function_exists( 'current_user_can' ) ) {
		return false;
	}

	return current_user_can( 'edit_post', $post_id );
}

/**
 * 抜粋・検索スニペット・公開 REST API・RSS などのコンテキストかどうかを判定する。
 *
 * @return bool
 */
function luna_frontier_is_summary_context(): bool {
	if ( is_feed() ) {
		return true;
	}
	if ( function_exists( 'doing_filter' ) && ( doing_filter( 'get_the_excerpt' ) || doing_filter( 'wp_trim_excerpt' ) ) ) {
		return true;
	}
	// REST API は context=edit かつ対象投稿への edit_post 権限がある場合のみ通常描画を許可する。
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return ! luna_frontier_is_authorized_rest_edit_context();
	}
	return false;
}

/**
 * 公開 REST API レスポンスの raw / rendered からネタバレ実体が露出しないよう多層防御する。
 *
 * @param WP_REST_Response $response レスポンス。
 * @param WP_Post          $post     投稿オブジェクト。
 * @param WP_REST_Request  $request  リクエスト。
 * @return WP_REST_Response
 */
function luna_frontier_filter_rest_spoiler_response( $response, $post, $request ) {
	if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! is_object( $post ) ) {
		return $response;
	}

	$post_id = isset( $post->ID ) ? (int) $post->ID : 0;
	if ( luna_frontier_is_authorized_rest_edit_context( $post_id, $request ) ) {
		return $response;
	}

	$data = $response->get_data();
	if ( ! is_array( $data ) ) {
		return $response;
	}

	// 非編集コンテキストでは raw フィールドを明示的に除去（WordPress 標準動作の多層防御）。
	if ( isset( $data['content'] ) && is_array( $data['content'] ) && array_key_exists( 'raw', $data['content'] ) ) {
		unset( $data['content']['raw'] );
	}
	if ( isset( $data['excerpt'] ) && is_array( $data['excerpt'] ) && array_key_exists( 'raw', $data['excerpt'] ) ) {
		unset( $data['excerpt']['raw'] );
	}

	$response->set_data( $data );
	return $response;
}
add_filter( 'rest_prepare_post', 'luna_frontier_filter_rest_spoiler_response', 20, 3 );
add_filter( 'rest_prepare_page', 'luna_frontier_filter_rest_spoiler_response', 20, 3 );

/**
 * `luna-frontier/swipe-gallery` ブロックのサーバーサイドレンダリング。
 *
 * @param array<string, mixed> $attributes ブロック属性。
 * @return string
 */
function luna_frontier_render_swipe_gallery_block( array $attributes ): string {
	$raw_images = isset( $attributes['images'] ) && is_array( $attributes['images'] ) ? $attributes['images'] : array();
	$slides     = array();
	foreach ( $raw_images as $raw_slide ) {
		$clean = luna_frontier_sanitize_gallery_slide( $raw_slide );
		if ( null !== $clean ) {
			$slides[] = $clean;
		}
	}

	$slide_count = count( $slides );
	if ( 0 === $slide_count ) {
		return '';
	}

	$gallery_spoiler = ! empty( $attributes['gallerySpoiler'] );
	$gallery_warning = isset( $attributes['spoilerWarning'] ) && is_string( $attributes['spoilerWarning'] )
		? trim( sanitize_text_field( $attributes['spoilerWarning'] ) )
		: '';
	if ( '' === $gallery_warning ) {
		$gallery_warning = 'このギャラリーには重要な場面を含みます';
	}

	$gallery_btn_label = isset( $attributes['spoilerButtonLabel'] ) && is_string( $attributes['spoilerButtonLabel'] )
		? trim( sanitize_text_field( $attributes['spoilerButtonLabel'] ) )
		: '';
	if ( '' === $gallery_btn_label ) {
		$gallery_btn_label = 'タップして表示';
	}

	// RSS / 抜粋コンテキストでは未解除のネタバレ画像や説明を露出させない。
	if ( luna_frontier_is_summary_context() ) {
		if ( $gallery_spoiler ) {
			return '<p class="lf-spoiler-feed-notice">' . esc_html__( '［ネタバレ防止のためギャラリー画像は非表示です。記事ページで表示できます。］', 'node' ) . '</p>';
		}

		$safe_parts = array();
		$has_hidden = false;
		foreach ( $slides as $slide ) {
			if ( ! empty( $slide['spoiler'] ) ) {
				$has_hidden = true;
				continue;
			}
			$img = luna_frontier_render_gallery_slide_img( $slide, false, true );
			if ( '' !== $img ) {
				$cap = '' !== $slide['caption'] ? '<figcaption>' . wp_kses_post( $slide['caption'] ) . '</figcaption>' : '';
				$safe_parts[] = '<figure>' . $img . $cap . '</figure>';
			}
		}
		if ( $has_hidden ) {
			$safe_parts[] = '<p class="lf-spoiler-feed-notice">' . esc_html__( '［一部のネタバレ防止画像は非表示です。記事ページで表示できます。］', 'node' ) . '</p>';
		}
		return implode( "\n", $safe_parts );
	}

	luna_frontier_enqueue_swipe_gallery_frontend_assets();

	$ratios       = luna_frontier_swipe_gallery_aspect_ratios();
	$ratio_key    = isset( $attributes['aspectRatio'] ) && is_string( $attributes['aspectRatio'] ) ? $attributes['aspectRatio'] : '16/9';
	$aspect_ratio = $ratios[ $ratio_key ] ?? '16 / 9';

	$object_fit = ( isset( $attributes['objectFit'] ) && 'cover' === $attributes['objectFit'] ) ? 'cover' : 'contain';
	$is_single  = ( 1 === $slide_count );

	$gallery_id = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'lf-sg-' ) : 'lf-sg-' . uniqid();
	$aria_label = isset( $attributes['ariaLabel'] ) && is_string( $attributes['ariaLabel'] ) && '' !== trim( $attributes['ariaLabel'] )
		? trim( sanitize_text_field( $attributes['ariaLabel'] ) )
		: ( $is_single ? '画像' : sprintf( 'スワイプギャラリー（全%d枚）', $slide_count ) );

	$wrapper_classes = array(
		'lf-swipe-gallery',
		'lf-sg--fit-' . $object_fit,
	);
	if ( $is_single ) {
		$wrapper_classes[] = 'lf-sg--single';
	}
	if ( $gallery_spoiler ) {
		$wrapper_classes[] = 'lf-sg--gallery-spoiler';
	}
	if ( 'auto' === $aspect_ratio ) {
		$wrapper_classes[] = 'lf-sg--ratio-auto';
	}

	$wrapper_extra = array(
		'class'                    => implode( ' ', $wrapper_classes ),
		'id'                       => $gallery_id,
		'data-lf-swipe-gallery'    => 'true',
		'data-lf-enhanced'         => 'false',
		'data-lf-count'            => (string) $slide_count,
		'data-lf-current'          => '0',
		'data-lf-gallery-spoiler'  => $gallery_spoiler ? 'true' : 'false',
		'data-lf-gallery-revealed' => $gallery_spoiler ? 'false' : 'true',
		'style'                    => '--lf-sg-ratio:' . esc_attr( $aspect_ratio ) . ';',
	);

	if (
		function_exists( 'get_block_wrapper_attributes' )
		&& class_exists( 'WP_Block_Supports' )
		&& ! empty( WP_Block_Supports::$block_to_render )
	) {
		$wrapper_attr_str = get_block_wrapper_attributes( $wrapper_extra );
	} else {
		$pairs = array();
		foreach ( $wrapper_extra as $k => $v ) {
			$pairs[] = esc_attr( $k ) . '="' . esc_attr( $v ) . '"';
		}
		$wrapper_attr_str = implode( ' ', $pairs );
	}

	$has_any_spoiler = $gallery_spoiler;
	if ( ! $has_any_spoiler ) {
		foreach ( $slides as $s ) {
			if ( ! empty( $s['spoiler'] ) ) {
				$has_any_spoiler = true;
				break;
			}
		}
	}

	ob_start();
	if ( $has_any_spoiler ) {
		echo luna_frontier_spoiler_critical_css_once(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
	?>
	<section <?php echo $wrapper_attr_str; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		aria-roledescription="<?php echo esc_attr( $is_single ? 'image' : 'carousel' ); ?>"
		aria-label="<?php echo esc_attr( $aria_label ); ?>">

		<?php if ( $gallery_spoiler ) : ?>
			<details class="lf-spoiler-nojs lf-sg-gallery-nojs">
				<summary class="lf-spoiler-nojs__summary">
					<span class="lf-spoiler-nojs__show">
						<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( $gallery_btn_label ); ?></span>
					</span>
					<span class="lf-spoiler-nojs__hide">
						<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span>ギャラリーを隠す</span>
					</span>
				</summary>
				<span class="lf-sr-only">ギャラリーのネタバレ防止を切り替えました</span>
			</details>
		<?php endif; ?>

		<div class="lf-sg-viewport">
			<div class="lf-sg-stage-shell">
				<?php if ( ! $is_single ) : ?>
					<div class="lf-sg-topbar" aria-hidden="false">
						<div class="lf-sg-topbar-left">
							<span class="lf-sg-badge lf-sg-badge--multi">
								<?php echo luna_frontier_sg_icon( 'photo_library', 'lf-sg-badge-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span>複数枚の写真を表示中</span>
							</span>
							<?php if ( $gallery_spoiler ) : ?>
								<span class="lf-sg-badge lf-sg-badge--revealed lf-sg-gallery-revealed-badge" hidden>
									<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-badge-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<span>表示中</span>
								</span>
							<?php endif; ?>
						</div>
						<span class="lf-sg-counter" aria-hidden="true">1 / <?php echo esc_html( (string) $slide_count ); ?></span>
					</div>

					<div class="lf-sg-controls">
						<button type="button"
							class="lf-sg-nav lf-sg-nav--prev"
							data-lf-sg-action="prev"
							aria-label="前の画像へ"
							disabled>
							<?php echo luna_frontier_sg_icon( 'chevron_left', 'lf-sg-nav-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
						<button type="button"
							class="lf-sg-nav lf-sg-nav--next"
							data-lf-sg-action="next"
							aria-label="次の画像へ">
							<?php echo luna_frontier_sg_icon( 'chevron_right', 'lf-sg-nav-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
					</div>
				<?php endif; ?>

				<?php if ( $gallery_spoiler ) : ?>
					<div class="lf-spoiler-overlay lf-spoiler-overlay--gallery" data-lf-gallery-overlay="true">
						<span class="lf-sg-badge lf-sg-badge--spoiler lf-spoiler-corner-badge">
							<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-badge-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<span>ネタバレ防止</span>
						</span>
						<div class="lf-spoiler-overlay__center">
							<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-spoiler-hero-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<p class="lf-spoiler-overlay__title">ネタバレ防止</p>
							<p class="lf-spoiler-overlay__warning"><?php echo esc_html( $gallery_warning ); ?></p>
							<button type="button"
								class="lf-spoiler-btn lf-spoiler-btn--reveal"
								data-lf-sg-action="reveal-gallery"
								aria-expanded="false">
								<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<span><?php echo esc_html( $gallery_btn_label ); ?></span>
							</button>
						</div>
					</div>
				<?php endif; ?>

				<div class="lf-sg-track"
					tabindex="<?php echo esc_attr( $is_single ? '-1' : '0' ); ?>"
					role="group"
					aria-label="スライド一覧">
					<?php foreach ( $slides as $index => $slide ) : ?>
						<?php
						$slide_num     = $index + 1;
						$slide_spoiler = ! empty( $slide['spoiler'] );
						$is_protected  = $slide_spoiler || $gallery_spoiler;
						$slide_id      = $gallery_id . '-slide-' . $slide_num;
						$slide_img     = luna_frontier_render_gallery_slide_img( $slide, $is_protected, 0 === $index );
						$has_caption   = '' !== $slide['caption'];
						$has_credit    = '' !== $slide['credit'];
						?>
						<figure id="<?php echo esc_attr( $slide_id ); ?>"
							class="lf-sg-slide<?php echo $slide_spoiler ? ' is-slide-spoiler' : ''; ?>"
							role="group"
							aria-roledescription="slide"
							aria-label="<?php echo esc_attr( sprintf( '%d / %d 枚目の画像', $slide_num, $slide_count ) ); ?>"
							data-lf-slide-index="<?php echo esc_attr( (string) $index ); ?>"
							data-lf-slide-spoiler="<?php echo $slide_spoiler ? 'true' : 'false'; ?>"
							data-lf-revealed="<?php echo $slide_spoiler ? 'false' : 'true'; ?>">

							<div class="lf-sg-media-box">
								<div class="lf-sg-media-inner"<?php echo $is_protected ? ' aria-hidden="true"' : ''; ?>>
									<?php echo $slide_img; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								</div>

								<div class="lf-sg-error-fallback" hidden role="img" aria-label="画像を読み込めませんでした">
									<?php echo luna_frontier_sg_icon( 'broken_image', 'lf-sg-error-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<span>画像を読み込めませんでした</span>
								</div>

								<?php if ( $slide_spoiler ) : ?>
									<span class="lf-sg-badge lf-sg-badge--revealed lf-slide-revealed-badge" hidden>
										<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-badge-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										<span>表示中</span>
									</span>

									<div class="lf-spoiler-overlay lf-spoiler-overlay--slide" data-lf-slide-overlay="true">
										<span class="lf-sg-badge lf-sg-badge--spoiler lf-spoiler-corner-badge">
											<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-badge-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											<span>ネタバレ防止</span>
										</span>
										<div class="lf-spoiler-overlay__center">
											<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-spoiler-hero-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											<p class="lf-spoiler-overlay__title">ネタバレ防止</p>
											<p class="lf-spoiler-overlay__warning"><?php echo esc_html( (string) $slide['spoilerWarning'] ); ?></p>
											<button type="button"
												class="lf-spoiler-btn lf-spoiler-btn--reveal"
												data-lf-sg-action="reveal-slide"
												data-lf-slide-index="<?php echo esc_attr( (string) $index ); ?>"
												aria-expanded="false">
												<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
												<span><?php echo esc_html( (string) $slide['spoilerButtonLabel'] ); ?></span>
											</button>
										</div>
									</div>

									<details class="lf-spoiler-nojs lf-sg-slide-nojs">
										<summary class="lf-spoiler-nojs__summary">
											<span class="lf-spoiler-nojs__show">
												<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
												<span><?php echo esc_html( (string) $slide['spoilerButtonLabel'] ); ?></span>
											</span>
											<span class="lf-spoiler-nojs__hide">
												<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
												<span>画像を隠す</span>
											</span>
										</summary>
										<?php if ( $has_caption || $has_credit || '' !== (string) $slide['alt'] ) : ?>
											<div class="lf-spoiler-nojs__meta">
												<?php if ( '' !== (string) $slide['alt'] ) : ?>
													<p class="lf-sr-only"><?php echo esc_html( '画像の説明: ' . (string) $slide['alt'] ); ?></p>
												<?php endif; ?>
												<?php if ( $has_caption ) : ?>
													<p class="lf-sg-caption-text"><?php echo wp_kses_post( (string) $slide['caption'] ); ?></p>
												<?php endif; ?>
												<?php if ( $has_credit ) : ?>
													<p class="lf-sg-credit-text"><?php echo esc_html( (string) $slide['credit'] ); ?></p>
												<?php endif; ?>
											</div>
										<?php endif; ?>
									</details>
								<?php endif; ?>
							</div>

							<?php if ( $has_caption || $has_credit || $slide_spoiler || $gallery_spoiler ) : ?>
								<figcaption class="lf-sg-footer">
									<div class="lf-sg-meta"<?php echo $is_protected ? ' hidden' : ''; ?>>
										<?php if ( $has_caption ) : ?>
											<p class="lf-sg-caption-text"><?php echo wp_kses_post( (string) $slide['caption'] ); ?></p>
										<?php endif; ?>
										<?php if ( $has_credit ) : ?>
											<p class="lf-sg-credit-text"><?php echo esc_html( (string) $slide['credit'] ); ?></p>
										<?php endif; ?>
									</div>
									<?php if ( $is_protected ) : ?>
										<p class="lf-sg-meta-masked">ネタバレ防止が有効です（表示すると説明を確認できます）</p>
									<?php endif; ?>

									<div class="lf-sg-footer-actions">
										<?php if ( $slide_spoiler ) : ?>
											<button type="button"
												class="lf-spoiler-btn lf-spoiler-btn--hide"
												data-lf-sg-action="hide-slide"
												data-lf-slide-index="<?php echo esc_attr( (string) $index ); ?>"
												hidden>
												<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
												<span>画像を隠す</span>
											</button>
										<?php endif; ?>
										<?php if ( $gallery_spoiler ) : ?>
											<button type="button"
												class="lf-spoiler-btn lf-spoiler-btn--hide lf-spoiler-btn--hide-gallery"
												data-lf-sg-action="hide-gallery"
												hidden>
												<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
												<span>ギャラリーを隠す</span>
											</button>
										<?php endif; ?>
									</div>
								</figcaption>
							<?php endif; ?>
						</figure>
					<?php endforeach; ?>
				</div>

				<?php if ( ! $is_single ) : ?>
					<nav class="lf-sg-dots" aria-label="画像のページ選択">
						<?php foreach ( $slides as $index => $slide ) : ?>
							<button type="button"
								class="lf-sg-dot"
								data-lf-sg-action="goto"
								data-lf-slide-index="<?php echo esc_attr( (string) $index ); ?>"
								aria-label="<?php echo esc_attr( sprintf( '%d枚目の画像を表示', $index + 1 ) ); ?>"
								<?php echo 0 === $index ? 'aria-current="true"' : 'aria-current="false"'; ?>>
								<span class="lf-sg-dot__visual" aria-hidden="true"></span>
							</button>
						<?php endforeach; ?>
					</nav>
				<?php endif; ?>
			</div>
		</div>

		<p class="lf-sr-only lf-sg-live" role="status" aria-live="polite"></p>
	</section>
	<?php
	return (string) ob_get_clean();
}

/**
 * 既存の `core/image` ブロックでネタバレ防止（lunaSpoiler）が有効な場合、
 * フロントエンド描画を安全な画像スポイラー UI へ変換する。
 *
 * `core/image` の save() HTML は変更しないため、ブロック検証エラーは発生しない。
 *
 * @param string               $block_content 元のブロック HTML。
 * @param array<string, mixed> $block         パース済みブロック配列。
 * @return string
 */
function luna_frontier_render_core_image_spoiler( string $block_content, array $block ): string {
	if ( ( $block['blockName'] ?? '' ) !== 'core/image' ) {
		return $block_content;
	}

	$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	if ( empty( $attrs['lunaSpoiler'] ) ) {
		return $block_content;
	}

	if ( luna_frontier_is_summary_context() ) {
		return '<p class="lf-spoiler-feed-notice">' . esc_html__( '［ネタバレ防止のため画像は非表示です。記事ページで表示できます。］', 'node' ) . '</p>';
	}

	luna_frontier_enqueue_swipe_gallery_frontend_assets();

	$warning = isset( $attrs['lunaSpoilerWarning'] ) && is_string( $attrs['lunaSpoilerWarning'] )
		? trim( sanitize_text_field( $attrs['lunaSpoilerWarning'] ) )
		: '';
	if ( '' === $warning ) {
		$warning = 'この画像には重要な場面を含みます';
	}

	$btn_label = isset( $attrs['lunaSpoilerButtonLabel'] ) && is_string( $attrs['lunaSpoilerButtonLabel'] )
		? trim( sanitize_text_field( $attrs['lunaSpoilerButtonLabel'] ) )
		: '';
	if ( '' === $btn_label ) {
		$btn_label = 'タップして表示';
	}

	// 元 HTML から <img> と <figcaption> を抽出。
	$img_html = '';
	if ( preg_match( '/<img\b[^>]*>/i', $block_content, $img_match ) ) {
		$img_html = $img_match[0];
	}
	if ( '' === $img_html ) {
		return $block_content;
	}

	$caption_html = '';
	if ( preg_match( '/<figcaption\b[^>]*>(.*?)<\/figcaption>/is', $block_content, $cap_match ) ) {
		$caption_html = trim( wp_kses_post( $cap_match[1] ) );
	}

	// alt を空にして data-lf-alt に退避し、lightbox 対象から除外する。
	$real_alt = '';
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$processor = new WP_HTML_Tag_Processor( $img_html );
		if ( $processor->next_tag( 'IMG' ) ) {
			$alt_val = $processor->get_attribute( 'alt' );
			if ( is_string( $alt_val ) && '' !== trim( $alt_val ) ) {
				$real_alt = trim( $alt_val );
				$processor->set_attribute( 'data-lf-alt', $real_alt );
			}
			$processor->set_attribute( 'alt', '' );
			$processor->set_attribute( 'data-lf-no-lightbox', 'true' );
			$processor->set_attribute( 'data-no-lightbox', 'true' );
			$processor->set_attribute( 'draggable', 'false' );
			$processor->add_class( 'lf-image-spoiler__img' );
			$processor->add_class( 'no-lightbox' );
			$img_html = $processor->get_updated_html();
		}
	} else {
		if ( preg_match( '/\balt=(["\'])(.*?)\1/i', $img_html, $alt_m ) ) {
			$real_alt = html_entity_decode( $alt_m[2], ENT_QUOTES, 'UTF-8' );
			$img_html = preg_replace( '/\balt=(["\'])(.*?)\1/i', 'alt="" data-lf-alt="' . esc_attr( $real_alt ) . '"', $img_html, 1 );
		} else {
			$img_html = str_replace( '<img ', '<img alt="" ', $img_html );
		}
		$img_html = str_replace( '<img ', '<img data-lf-no-lightbox="true" data-no-lightbox="true" draggable="false" ', $img_html );
	}

	// align クラスを引き継ぐ。
	$align_class = '';
	if ( isset( $attrs['align'] ) && is_string( $attrs['align'] ) && in_array( $attrs['align'], array( 'wide', 'full', 'center', 'left', 'right' ), true ) ) {
		$align_class = ' align' . $attrs['align'];
	}

	$spoiler_id = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'lf-is-' ) : 'lf-is-' . uniqid();

	ob_start();
	echo luna_frontier_spoiler_critical_css_once(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	?>
	<figure id="<?php echo esc_attr( $spoiler_id ); ?>"
		class="wp-block-image lf-image-spoiler<?php echo esc_attr( $align_class ); ?>"
		data-lf-image-spoiler="true"
		data-lf-enhanced="false"
		data-lf-revealed="false">

		<div class="lf-image-spoiler__frame">
			<div class="lf-image-spoiler__media" aria-hidden="true">
				<?php echo $img_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>

			<div class="lf-sg-error-fallback" hidden role="img" aria-label="画像を読み込めませんでした">
				<?php echo luna_frontier_sg_icon( 'broken_image', 'lf-sg-error-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span>画像を読み込めませんでした</span>
			</div>

			<span class="lf-sg-badge lf-sg-badge--revealed lf-image-spoiler__status-badge" hidden>
				<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-badge-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span>表示中</span>
			</span>

			<div class="lf-spoiler-overlay lf-spoiler-overlay--standalone" data-lf-spoiler-overlay="true">
				<span class="lf-sg-badge lf-sg-badge--spoiler lf-spoiler-corner-badge">
					<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-badge-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span>ネタバレ防止</span>
				</span>
				<div class="lf-spoiler-overlay__center">
					<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-spoiler-hero-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<p class="lf-spoiler-overlay__title">ネタバレ防止</p>
					<p class="lf-spoiler-overlay__warning"><?php echo esc_html( $warning ); ?></p>
					<button type="button"
						class="lf-spoiler-btn lf-spoiler-btn--reveal"
						data-lf-is-action="reveal"
						aria-expanded="false">
						<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( $btn_label ); ?></span>
					</button>
				</div>
			</div>

			<details class="lf-spoiler-nojs lf-is-nojs">
				<summary class="lf-spoiler-nojs__summary">
					<span class="lf-spoiler-nojs__show">
						<?php echo luna_frontier_sg_icon( 'visibility', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( $btn_label ); ?></span>
					</span>
					<span class="lf-spoiler-nojs__hide">
						<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span>画像を隠す</span>
					</span>
				</summary>
				<?php if ( '' !== $caption_html || '' !== $real_alt ) : ?>
					<div class="lf-spoiler-nojs__meta">
						<?php if ( '' !== $real_alt ) : ?>
							<p class="lf-sr-only"><?php echo esc_html( '画像の説明: ' . $real_alt ); ?></p>
						<?php endif; ?>
						<?php if ( '' !== $caption_html ) : ?>
							<p class="lf-sg-caption-text"><?php echo $caption_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</details>
		</div>

		<figcaption class="lf-sg-footer lf-image-spoiler__footer">
			<div class="lf-sg-meta" hidden>
				<?php if ( '' !== $caption_html ) : ?>
					<p class="lf-sg-caption-text"><?php echo $caption_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php endif; ?>
			</div>
			<p class="lf-sg-meta-masked">ネタバレ防止が有効です（表示すると説明を確認できます）</p>
			<div class="lf-sg-footer-actions">
				<button type="button"
					class="lf-spoiler-btn lf-spoiler-btn--hide"
					data-lf-is-action="hide"
					hidden>
					<?php echo luna_frontier_sg_icon( 'visibility_off', 'lf-sg-btn-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<span>画像を隠す</span>
				</button>
			</div>
		</figcaption>

		<p class="lf-sr-only lf-is-live" role="status" aria-live="polite"></p>
	</figure>
	<?php
	return (string) ob_get_clean();
}
add_filter( 'render_block', 'luna_frontier_render_core_image_spoiler', 10, 2 );
