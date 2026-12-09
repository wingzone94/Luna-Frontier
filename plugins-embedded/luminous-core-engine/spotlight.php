<?php
/** Editorial collections managed by Luna Engine. */
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\Spotlight', false ) ) {
final class Spotlight {
	const MIGRATION_SCHEMA = 2;
	const TAX = 'luna_spotlight';
	const STATE = '_luna_spotlight_state';
	const PATHS = 'luna_spotlight_legacy_paths_v1';
	const VERSION = 'luna_spotlight_migration_version';

	public static function intent_key( int $term_id ): string {
		return '_luna_spotlight_editorial_' . $term_id;
	}

	/** Record changes made through WordPress separately from imported relationships. */
	public static function membership_added( $object_id, $tt_id, $taxonomy ): void {
		if ( self::TAX === $taxonomy ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id, self::TAX );
			if ( $term ) {
				update_post_meta( $object_id, self::intent_key( $term->term_id ), 'include' );
			}
		}
	}

	public static function membership_removed( $object_id, $tt_ids, $taxonomy ): void {
		if ( self::TAX === $taxonomy ) {
			foreach ( $tt_ids as $tt_id ) {
				$term = get_term_by( 'term_taxonomy_id', $tt_id, self::TAX );
				if ( $term ) {
					update_post_meta( $object_id, self::intent_key( $term->term_id ), 'exclude' );
				}
			}
		}
	}

	public static function active(): bool {
		return 1 === (int) get_option( self::VERSION );
	}

	public static function register(): void {
		require_once __DIR__ . '/spotlight-rest.php';
		register_taxonomy(
			self::TAX,
			'post',
			array(
				'label'              => 'SPOTLIGHT',
				'labels'             => array(
					'name' => 'SPOTLIGHT', 'singular_name' => '特集', 'menu_name' => 'SPOTLIGHT',
					'search_items' => '特集を検索', 'all_items' => 'SPOTLIGHT一覧', 'edit_item' => '特集を編集',
					'add_new_item' => '特集を追加', 'update_item' => '特集を更新', 'view_item' => '特集を表示',
					'not_found' => '特集が見つかりません', 'add_or_remove_items' => '特集を追加または削除',
				),
				'public'             => self::active(),
				'show_ui'            => true,
				'show_in_rest'       => true,
				'rest_controller_class' => SpotlightRest::class,
				'show_in_nav_menus'  => false,
				'show_in_quick_edit' => false,
				'show_tagcloud'      => false,
				'query_var'          => false,
				'rewrite'            => self::active() ? array( 'slug' => 'spotlight', 'with_front' => false ) : false,
				'capabilities'       => array(
					'manage_terms' => 'manage_categories',
					'edit_terms'   => 'manage_categories',
					'delete_terms' => 'manage_categories',
					'assign_terms' => 'manage_categories',
				),
			)
		);
		self::register_meta();
	}

	private static function register_meta(): void {
		$auth = static fn(): bool => current_user_can( 'manage_categories' );
		register_term_meta(
			self::TAX,
			self::STATE,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => 'draft',
				'show_in_rest'      => false,
				'sanitize_callback' => static fn( $v ): string => in_array( sanitize_key( (string) $v ), array( 'draft', 'published', 'archived' ), true ) ? sanitize_key( (string) $v ) : 'draft',
				'auth_callback'     => $auth,
			)
		);
		register_term_meta(
			self::TAX,
			'_luna_spotlight_icon',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => false,
				'sanitize_callback' => array( self::class, 'sanitize_icon' ),
				'auth_callback'     => $auth,
			)
		);
		register_term_meta(
			self::TAX,
			'_m3_color',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => false,
				'sanitize_callback' => static fn( $v ): string => sanitize_hex_color( (string) $v ) ?: '',
				'auth_callback'     => $auth,
			)
		);
		foreach ( array( '_luna_spotlight_priority', '_luna_spotlight_main', '_luna_spotlight_library', '_luna_spotlight_featured', '_luna_spotlight_source_category' ) as $int_key ) {
			register_term_meta(
				self::TAX,
				$int_key,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => 0,
					'show_in_rest'      => false,
					'sanitize_callback' => 'absint',
					'auth_callback'     => $auth,
				)
			);
		}
		register_term_meta(
			self::TAX,
			'_luna_spotlight_source_url',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => false,
				'sanitize_callback' => 'esc_url_raw',
				'auth_callback'     => $auth,
			)
		);
	}

	public static function sanitize_icon( $value ): string {
		$icon = sanitize_key( (string) $value );
		return 1 === preg_match( '/^[a-z0-9_]{1,64}$/D', $icon ) ? $icon : '';
	}

	/** Return a verified published main article ID belonging to this spotlight term, or 0. */
	public static function main_post_id( int $term_id ): int {
		$main = absint( get_term_meta( $term_id, '_luna_spotlight_main', true ) );
		if ( $main <= 0 || 'post' !== get_post_type( $main ) || 'publish' !== get_post_status( $main ) || ! has_term( $term_id, self::TAX, $main ) ) {
			return 0;
		}
		return $main;
	}

	/** Return a verified published Luna Library post ID linked to this spotlight term, or 0. */
	public static function library_post_id( int $term_id ): int {
		$library = absint( get_term_meta( $term_id, '_luna_spotlight_library', true ) );
		if ( $library <= 0 || 'node_library' !== get_post_type( $library ) || 'publish' !== get_post_status( $library ) ) {
			return 0;
		}
		return $library;
	}

	public static function published_articles( $query ): void {
		if ( ! is_admin() && $query->is_main_query() && $query->is_tax( self::TAX ) ) {
			$query->set( 'post_status', 'publish' );
		}
	}

	public static function public_term( $term ): bool {
		return $term instanceof \WP_Term && self::TAX === $term->taxonomy && self::active()
			&& in_array( get_term_meta( $term->term_id, self::STATE, true ), array( 'published', 'archived' ), true );
	}

	public static function protect_archive(): void {
		if ( is_tax( self::TAX ) && ! self::public_term( get_queried_object() ) ) {
			global $wp_query;
			$wp_query->set_404();
			$wp_query->set( 'luna_spotlight_terminal_404', true );
			status_header( 404 );
			nocache_headers();
			remove_action( 'template_redirect', 'redirect_canonical' );
		}
	}

	public static function rest_post( $response ) {
		if ( ! current_user_can( 'manage_categories' ) ) {
			unset( $response->data[ self::TAX ] );
			if ( method_exists( $response, 'get_links' ) && method_exists( $response, 'remove_link' ) ) {
				$links = $response->get_links();
				if ( ! empty( $links['https://api.w.org/term'] ) ) {
					foreach ( $links['https://api.w.org/term'] as $link ) {
						if ( isset( $link['attributes']['taxonomy'], $link['href'] ) && self::TAX === $link['attributes']['taxonomy'] ) {
							$response->remove_link( 'https://api.w.org/term', $link['href'] );
						}
					}
				}
			}
		}
		return $response;
	}

	public static function search_taxonomies( $args ) {
		if ( ! current_user_can( 'manage_categories' ) ) {
			$args['taxonomy'] = array_diff( (array) $args['taxonomy'], array( self::TAX ) );
		}
		return $args;
	}

	public static function block_legacy_creation( $term, $taxonomy, $args ) {
		if ( 'category' === $taxonomy && self::active() && ! empty( $args['parent'] ) ) {
			$root = get_category_by_slug( 'spotlight' );
			if ( $root && ( (int) $args['parent'] === $root->term_id || term_is_ancestor_of( $root, (int) $args['parent'], 'category' ) ) ) {
				return new \WP_Error( 'luna_spotlight_category', '特集はSPOTLIGHTから作成してください。' );
			}
		}
		return $term;
	}

	/** Prevent reparenting existing categories into the legacy spotlight subtree after activation. */
	public static function block_legacy_reparent( $parent, $term_id, $taxonomy, $parsed_args, $args ) {
		unset( $parsed_args, $args );
		if ( 'category' !== $taxonomy || ! self::active() || ! $parent ) {
			return $parent;
		}
		$root = get_category_by_slug( 'spotlight' );
		if ( $root && ( (int) $parent === $root->term_id || term_is_ancestor_of( $root, (int) $parent, 'category' ) ) ) {
			$current = get_term( (int) $term_id, 'category' );
			if ( $current instanceof \WP_Term ) {
				return (int) $current->parent;
			}
			return 0;
		}
		return $parent;
	}

	public static function sitemap( $args, $taxonomy ) {
		if ( 'category' === $taxonomy && self::active() ) {
			$source_ids = wp_parse_id_list( array_values( (array) get_option( self::PATHS, array() ) ) );
			if ( $source_ids ) {
				$terms = get_terms(
					array(
						'taxonomy'   => self::TAX,
						'hide_empty' => false,
						'meta_query' => array(
							array( 'key' => '_luna_spotlight_source_category', 'value' => $source_ids, 'compare' => 'IN' ),
						),
					)
				);
				$by_source = array();
				foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
					$source = (int) get_term_meta( $term->term_id, '_luna_spotlight_source_category', true );
					$by_source[ $source ][] = $term;
				}
				$excluded = wp_parse_id_list( $args['exclude'] ?? array() );
				foreach ( $by_source as $source => $targets ) {
					if ( 1 === count( $targets ) && self::public_term( $targets[0] ) ) {
						$excluded[] = $source;
					}
				}
				$args['exclude'] = array_values( array_unique( $excluded ) );
			}
		}
		if ( self::TAX === $taxonomy ) {
			$args['meta_query'][] = array( 'key' => self::STATE, 'value' => array( 'published', 'archived' ), 'compare' => 'IN' );
		}
		return $args;
	}

	public static function path_key( string $url ): string {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return '';
		}
		$parts = array_values( array_filter( explode( '/', $path ), static fn( string $part ): bool => '' !== $part ) );
		return implode( '/', array_map( static fn( string $part ): string => rawurlencode( rawurldecode( $part ) ), $parts ) );
	}

	/** Preserve non-routing query string parameters when redirecting legacy URLs. */
	public static function preserve_query_string( string $target, string $request_uri ): string {
		$query_string = wp_parse_url( $request_uri, PHP_URL_QUERY );
		if ( ! is_string( $query_string ) || '' === $query_string ) {
			return $target;
		}
		global $wp;
		$routing = $wp instanceof \WP ? $wp : new \WP();
		$blocked = array_fill_keys(
			array_merge(
				$routing->public_query_vars,
				$routing->private_query_vars,
				array( 'cat', 'category_name', 'paged', 'page', 'taxonomy', 'term', 'preview_nonce', 'preview_id', 'rest_route' )
			),
			true
		);
		wp_parse_str( (string) wp_parse_url( $target, PHP_URL_QUERY ), $existing );
		foreach ( array_keys( $existing ) as $existing_key ) {
			$blocked[ (string) $existing_key ] = true;
		}
		$pairs = array();
		foreach ( explode( '&', $query_string ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$key = urldecode( explode( '=', $pair, 2 )[0] );
			$key = substr( $key, 0, strcspn( $key, "[\0" ) );
			$key = strtr( ltrim( $key, ' ' ), '. ', '__' );
			if ( '' !== $key && ! isset( $blocked[ $key ] ) ) {
				$pairs[] = $pair;
			}
		}
		if ( array() === $pairs ) {
			return $target;
		}
		$parts = explode( '#', $target, 2 );
		$base  = rtrim( $parts[0], '?&' );
		return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . implode( '&', $pairs )
			. ( isset( $parts[1] ) ? '#' . $parts[1] : '' );
	}

	/**
	 * Resolve legacy category redirect behavior without performing HTTP side effects.
	 *
	 * @return array{action: 'none'|'404'|'redirect', url: string, status: int}
	 */
	public static function resolve_legacy_redirect( string $request_uri, ?int $queried_cat_id = null, int $paged = 0, ?int $per_page = null ): array {
		if ( ! self::active() ) {
			return array( 'action' => 'none', 'url' => '', 'status' => 0 );
		}
		global $wp_rewrite;
		$pagination_base = ( $wp_rewrite instanceof \WP_Rewrite && '' !== (string) $wp_rewrite->pagination_base )
			? (string) $wp_rewrite->pagination_base
			: 'page';
		$path = self::path_key( $request_uri );
		$page = max( 0, $paged );
		$pattern = '#/' . preg_quote( $pagination_base, '#' ) . '/([1-9][0-9]*)$#D';
		if ( preg_match( $pattern, $path, $match ) ) {
			$path = substr( $path, 0, -strlen( $match[0] ) );
			$page = (int) $match[1];
		}
		$paths  = (array) get_option( self::PATHS, array() );
		$old_id = isset( $paths[ $path ] ) ? (int) $paths[ $path ] : (int) ( $queried_cat_id ?? 0 );
		if ( $old_id <= 0 ) {
			return array( 'action' => 'none', 'url' => '', 'status' => 0 );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAX,
				'hide_empty' => false,
				'meta_key'   => '_luna_spotlight_source_category',
				'meta_value' => $old_id,
				'number'     => 2,
			)
		);
		if ( is_wp_error( $terms ) || 1 !== count( $terms ) ) {
			return array( 'action' => 'none', 'url' => '', 'status' => 0 );
		}
		$target_term = $terms[0];
		if ( ! self::public_term( $target_term ) ) {
			// Keep the existing public category available until its replacement is public.
			return $queried_cat_id === $old_id
				? array( 'action' => 'none', 'url' => '', 'status' => 0 )
				: array( 'action' => '404', 'url' => '', 'status' => 404 );
		}
		$url = get_term_link( $target_term );
		if ( is_wp_error( $url ) ) {
			return array( 'action' => 'none', 'url' => '', 'status' => 0 );
		}
		if ( $page > 1 ) {
			$effective_per_page = $per_page !== null && $per_page > 0
				? $per_page
				: max( 1, (int) apply_filters( 'luna_spotlight_archive_posts_per_page', (int) get_option( 'posts_per_page', 24 ) ) );
			$old_category = get_term( $old_id, 'category' );
			$old_count = $old_category instanceof \WP_Term ? (int) $old_category->count : 0;
			$max_page = (int) ceil( min( $old_count, (int) $target_term->count ) / $effective_per_page );
			if ( $page > $max_page ) {
				return array( 'action' => '404', 'url' => '', 'status' => 404 );
			}
			$url = user_trailingslashit( trailingslashit( $url ) . $pagination_base . '/' . $page, 'paged' );
		}
		$url = self::preserve_query_string( $url, $request_uri );
		if ( self::path_key( $url ) === self::path_key( $request_uri )
			&& (string) wp_parse_url( $url, PHP_URL_QUERY ) === (string) wp_parse_url( $request_uri, PHP_URL_QUERY ) ) {
			return array( 'action' => 'none', 'url' => '', 'status' => 0 );
		}
		return array( 'action' => 'redirect', 'url' => $url, 'status' => 301 );
	}

	public static function redirect_old(): void {
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		if ( ! self::active() || ( ! is_category() && ! is_404() ) || is_feed() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		global $wp_query;
		$request_uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
		$per_page    = $wp_query instanceof \WP_Query ? (int) $wp_query->get( 'posts_per_page' ) : 0;
		$resolved    = self::resolve_legacy_redirect(
			$request_uri,
			is_category() ? (int) get_queried_object_id() : null,
			(int) get_query_var( 'paged' ),
			$per_page > 0 ? $per_page : null
		);
		if ( '404' === $resolved['action'] ) {
			$wp_query->set_404();
			$wp_query->set( 'luna_spotlight_terminal_404', true );
			status_header( 404 );
			nocache_headers();
			remove_action( 'template_redirect', 'redirect_canonical' );
			return;
		}
		if ( 'redirect' === $resolved['action'] && '' !== $resolved['url'] ) {
			wp_safe_redirect( $resolved['url'], $resolved['status'] );
			exit;
		}
	}

	private const SETTINGS = array(
		'icon'     => 'Material Symbols アイコン',
		'color'    => 'アクセントカラー',
		'priority' => '表示優先順位',
		'main'     => 'メイン記事',
		'library'  => '関連 Luna Library',
	);

	public static function fields( $term ): void {
		$id     = $term instanceof \WP_Term ? $term->term_id : 0;
		$is_add = 0 === $id;
		wp_nonce_field( 'luna_spotlight_settings', 'luna_spotlight_nonce' );
		$state = $id ? (string) get_term_meta( $id, self::STATE, true ) : 'draft';
		if ( ! in_array( $state, array( 'draft', 'published', 'archived' ), true ) ) {
			$state = 'draft';
		}

		$open_field = static function ( string $for, string $label ) use ( $is_add ): void {
			if ( $is_add ) {
				echo '<div class="form-field"><label for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label>';
			} else {
				echo '<tr class="form-field"><th scope="row"><label for="' . esc_attr( $for ) . '">' . esc_html( $label ) . '</label></th><td>';
			}
		};
		$close_field = static function ( string $hint = '' ) use ( $is_add ): void {
			if ( '' !== $hint ) {
				echo '<p class="description">' . esc_html( $hint ) . '</p>';
			}
			echo $is_add ? '</div>' : '</td></tr>';
		};

		$open_field( 'luna-spotlight-state', '掲載状態' );
		?>
		<select name="spotlight_state" id="luna-spotlight-state">
		<?php foreach ( array( 'draft' => '編集中', 'published' => '掲載中', 'archived' => 'アーカイブ済み' ) as $value => $label ) : ?>
			<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $state, $value ); ?>><?php echo esc_html( $label ); ?></option>
		<?php endforeach; ?>
		</select>
		<?php
		$close_field( '「編集中」は公開ページおよび匿名REST APIから非公開になります。' );

		foreach ( self::SETTINGS as $key => $label ) :
			$meta  = 'color' === $key ? '_m3_color' : '_luna_spotlight_' . $key;
			$value = $id ? get_term_meta( $id, $meta, true ) : '';
			$open_field( 'spotlight-' . $key, $label );
			if ( in_array( $key, array( 'main', 'library' ), true ) ) :
				$query = array(
					'post_type'              => 'library' === $key ? 'node_library' : 'post',
					'posts_per_page'         => -1,
					'post_status'            => 'publish',
					'orderby'                => 'library' === $key ? 'title' : 'date',
					'order'                  => 'library' === $key ? 'ASC' : 'DESC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				);
				if ( 'main' === $key ) {
					$query['tax_query'] = array( array( 'taxonomy' => self::TAX, 'terms' => $id ) );
				}
				$selected_id = 'main' === $key ? ( $id ? self::main_post_id( $id ) : 0 ) : ( $id ? self::library_post_id( $id ) : 0 );
				?>
				<select id="spotlight-<?php echo esc_attr( $key ); ?>" name="spotlight_<?php echo esc_attr( $key ); ?>"><option value="0">指定なし</option>
				<?php foreach ( ( 'main' === $key && ! $id ? array() : get_posts( $query ) ) as $article ) : ?>
					<option value="<?php echo esc_attr( (string) $article->ID ); ?>" <?php selected( $selected_id, $article->ID ); ?>><?php echo esc_html( $article->post_title ); ?></option>
				<?php endforeach; ?></select>
				<?php
				$hint = 'main' === $key
					? ( $is_add ? '特集作成後、所属記事を紐付けてからメイン記事を指定できます。' : 'この特集に所属する公開済み記事から先頭表示する記事を選びます。' )
					: '特集ページと作品ページを相互リンクする公開済み Luna Library を選びます。';
				$close_field( $hint );
			elseif ( 'priority' === $key ) :
				?>
				<input type="number" min="0" step="1" id="spotlight-priority" name="spotlight_priority" value="<?php echo esc_attr( (string) absint( $value ) ); ?>">
				<?php
				$close_field( '1以上の小さい数値ほど先頭に表示されます（0は未設定・末尾）。' );
			elseif ( 'color' === $key ) :
				?>
				<input type="text" id="spotlight-color" name="spotlight_color" value="<?php echo esc_attr( sanitize_hex_color( (string) $value ) ?: '' ); ?>" placeholder="#ff9900" pattern="^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$">
				<?php
				$close_field( 'HEX形式（例: #9e3f84）。未指定時はブランドオレンジを使用します。' );
			else :
				?>
				<input type="text" id="spotlight-icon" name="spotlight_icon" value="<?php echo esc_attr( self::sanitize_icon( $value ) ); ?>" placeholder="local_fire_department" pattern="^[a-z0-9_]{1,64}$">
				<?php
				$close_field( '小文字英数字とアンダースコア（例: local_fire_department, auto_awesome）。' );
			endif;
		endforeach;

		if ( $is_add ) {
			echo '<div class="form-field"><label><input type="checkbox" name="spotlight_featured" value="1"> トップ・ヘッダーに掲載</label><p class="description">「掲載中」の特集のみトップ・ヘッダーナビに表示されます。</p></div>';
		} else {
			?>
			<tr class="form-field"><th scope="row">掲載場所</th><td><label><input type="checkbox" name="spotlight_featured" value="1" <?php checked( (int) get_term_meta( $id, '_luna_spotlight_featured', true ), 1 ); ?>> トップ・ヘッダーに掲載</label><p class="description">「掲載中」の特集のみトップ・ヘッダーナビに表示されます。</p></td></tr>
			<?php
		}
	}

	public static function save( int $id ): void {
		if ( ! current_user_can( 'manage_categories' ) || ! isset( $_POST['luna_spotlight_nonce'], $_POST['spotlight_state'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['luna_spotlight_nonce'] ) ), 'luna_spotlight_settings' ) ) {
			return;
		}
		$state = sanitize_key( wp_unslash( $_POST['spotlight_state'] ) );
		if ( in_array( $state, array( 'draft', 'published', 'archived' ), true ) ) {
			update_term_meta( $id, self::STATE, $state );
		}
		update_term_meta( $id, '_luna_spotlight_featured', isset( $_POST['spotlight_featured'] ) ? 1 : 0 );
		foreach ( self::SETTINGS as $key => $label ) {
			$raw = sanitize_text_field( wp_unslash( $_POST[ 'spotlight_' . $key ] ?? '' ) );
			if ( 'color' === $key ) {
				update_term_meta( $id, '_m3_color', sanitize_hex_color( $raw ) ?: '' );
				continue;
			}
			if ( 'icon' === $key ) {
				$value = self::sanitize_icon( $raw );
			} else {
				$value = absint( $raw );
				if ( 'main' === $key && ( $value <= 0 || 'post' !== get_post_type( $value ) || 'publish' !== get_post_status( $value ) || ! has_term( $id, self::TAX, $value ) ) ) {
					$value = 0;
				}
				if ( 'library' === $key && ( $value <= 0 || 'node_library' !== get_post_type( $value ) || 'publish' !== get_post_status( $value ) ) ) {
					$value = 0;
				}
			}
			update_term_meta( $id, '_luna_spotlight_' . $key, $value );
		}
	}

	public static function columns( $columns ) {
		return $columns + array( 'spotlight_state' => '掲載状態', 'spotlight_main' => 'メイン記事', 'spotlight_priority' => '表示順', 'spotlight_featured' => 'トップ・ヘッダー' );
	}

	public static function column_value( $content, $column, $id ) {
		$term_id = (int) $id;
		switch ( $column ) {
			case 'spotlight_state':
				$labels = array( 'published' => '掲載中', 'archived' => 'アーカイブ済み' );
				return esc_html( $labels[ (string) get_term_meta( $term_id, self::STATE, true ) ] ?? '編集中' );
			case 'spotlight_main':
				$main = self::main_post_id( $term_id );
				return $main ? esc_html( get_the_title( $main ) ) : '—';
			case 'spotlight_priority':
				$priority = absint( get_term_meta( $term_id, '_luna_spotlight_priority', true ) );
				return $priority > 0 ? esc_html( (string) $priority ) : '—';
			case 'spotlight_featured':
				return 'published' === get_term_meta( $term_id, self::STATE, true ) && get_term_meta( $term_id, '_luna_spotlight_featured', true ) ? '掲載' : '—';
		}
		return $content;
	}

	/** Sort helper: explicit positive priority ascending (1, 2, ...), unset (0) last, deterministic tie-breaker. */
	private static function sort_key( int $priority ): int {
		return $priority > 0 ? $priority : PHP_INT_MAX;
	}

	/** Public terms for article and Library navigation. */
	public static function related( int $post_id ): array {
		if ( ! self::active() || $post_id <= 0 ) {
			return array();
		}
		if ( 'node_library' === get_post_type( $post_id ) ) {
			$terms = get_terms( array( 'taxonomy' => self::TAX, 'hide_empty' => false, 'meta_key' => '_luna_spotlight_library', 'meta_value' => $post_id ) );
		} else {
			$terms = get_the_terms( $post_id, self::TAX );
		}
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$public = array_values( array_filter( $terms, array( self::class, 'public_term' ) ) );
		usort(
			$public,
			static function ( \WP_Term $a, \WP_Term $b ): int {
				$pa = self::sort_key( absint( get_term_meta( $a->term_id, '_luna_spotlight_priority', true ) ) );
				$pb = self::sort_key( absint( get_term_meta( $b->term_id, '_luna_spotlight_priority', true ) ) );
				return $pa <=> $pb ?: strcmp( $a->name, $b->name ) ?: ( $a->term_id <=> $b->term_id );
			}
		);
		return $public;
	}

	public static function listings(): array {
		$terms = get_terms( array(
			'taxonomy'   => self::TAX,
			'hide_empty' => false,
			'meta_query' => array( array( 'key' => self::STATE, 'value' => array( 'published', 'archived' ), 'compare' => 'IN' ) ),
		) );
		$result = array();
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			$url = get_term_link( $term );
			if ( ! is_wp_error( $url ) ) {
				$icon = self::sanitize_icon( get_term_meta( $term->term_id, '_luna_spotlight_icon', true ) );
				$result[] = array(
					'term_id'     => (int) $term->term_id,
					'name'        => $term->name,
					'slug'        => $term->slug,
					'url'         => $url,
					'description' => $term->description,
					'count'       => (int) $term->count,
					'color'       => sanitize_hex_color( (string) get_term_meta( $term->term_id, '_m3_color', true ) ) ?: 'var(--md-sys-color-primary)',
					'icon'        => '' !== $icon ? $icon : 'local_fire_department',
					'priority'    => absint( get_term_meta( $term->term_id, '_luna_spotlight_priority', true ) ),
					'featured'    => (bool) get_term_meta( $term->term_id, '_luna_spotlight_featured', true ),
					'state'       => (string) get_term_meta( $term->term_id, self::STATE, true ),
				);
			}
		}
		usort(
			$result,
			static fn( array $a, array $b ): int => self::sort_key( $a['priority'] ) <=> self::sort_key( $b['priority'] )
				?: strcmp( $a['name'], $b['name'] )
				?: ( $a['term_id'] <=> $b['term_id'] )
		);
		return $result;
	}
}
}
