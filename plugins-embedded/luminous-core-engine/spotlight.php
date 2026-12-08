<?php
/** Editorial collections managed by Luna Engine. */
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

final class Spotlight {
	const TAX = 'luna_spotlight';
	const STATE = '_luna_spotlight_state';
	const PATHS = 'luna_spotlight_legacy_paths_v1';
	const VERSION = 'luna_spotlight_migration_version';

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
				'capabilities'       => array( 'assign_terms' => 'manage_categories' ),
			)
		);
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
			status_header( 404 );
			nocache_headers();
			remove_action( 'template_redirect', 'redirect_canonical' );
		}
	}

	public static function rest_post( $response ) {
		if ( ! current_user_can( 'manage_categories' ) ) {
			unset( $response->data[ self::TAX ] );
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

	public static function sitemap( $args, $taxonomy ) {
		if ( 'category' === $taxonomy && self::active() ) {
			$source_ids = array_values( (array) get_option( self::PATHS, array() ) );
			$args['exclude'] = array_unique( array_merge( wp_parse_id_list( $args['exclude'] ?? array() ), $source_ids ) );
		}
		if ( self::TAX === $taxonomy ) {
			$args['meta_query'][] = array( 'key' => self::STATE, 'value' => array( 'published', 'archived' ), 'compare' => 'IN' );
		}
		return $args;
	}

	public static function path_key( string $url ): string {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		return implode( '/', array_map( static fn( $part ) => rawurlencode( rawurldecode( $part ) ), explode( '/', $path ) ) );
	}

	public static function redirect_old(): void {
		if ( ! self::active() || ( ! is_category() && ! is_404() ) || is_feed() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		global $wp_rewrite;
		$path = self::path_key( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
		$page = (int) get_query_var( 'paged' );
		$pattern = '#/' . preg_quote( $wp_rewrite->pagination_base, '#' ) . '/([1-9][0-9]*)$#D';
		if ( preg_match( $pattern, $path, $match ) ) {
			$path = substr( $path, 0, -strlen( $match[0] ) );
			$page = (int) $match[1];
		}
		$paths = get_option( self::PATHS, array() );
		$old_id = $paths[ $path ] ?? ( is_category() ? get_queried_object_id() : 0 );
		if ( ! $old_id ) {
			return;
		}
		$terms = get_terms( array( 'taxonomy' => self::TAX, 'hide_empty' => false, 'meta_key' => '_luna_spotlight_source_category', 'meta_value' => $old_id, 'number' => 2 ) );
		if ( is_wp_error( $terms ) || 1 !== count( $terms ) ) {
			return;
		}
		if ( ! self::public_term( $terms[0] ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			remove_action( 'template_redirect', 'redirect_canonical' );
			return;
		}
		$url = get_term_link( $terms[0] );
		if ( is_wp_error( $url ) ) {
			return;
		}
		if ( $page > 1 ) {
			$url = user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $page, 'paged' );
		}
		wp_safe_redirect( $url, 301 );
		exit;
	}

	private const SETTINGS = array(
		'icon' => 'Material Symbols アイコン',
		'color' => 'アクセントカラー',
		'priority' => '表示優先順位',
		'main' => 'メイン記事',
		'library' => '関連 Luna Library',
	);

	public static function fields( $term ): void {
		$id = $term instanceof \WP_Term ? $term->term_id : 0;
		if ( ! $id ) {
			echo '<table class="form-table"><tbody>';
		}
		wp_nonce_field( 'luna_spotlight_settings', 'luna_spotlight_nonce' );
		$state = get_term_meta( $id, self::STATE, true );
		?>
		<tr class="form-field"><th><label for="luna-spotlight-state">掲載状態</label></th><td>
		<select name="spotlight_state" id="luna-spotlight-state">
		<?php foreach ( array( 'draft' => '編集中', 'published' => '掲載中', 'archived' => 'アーカイブ済み' ) as $value => $label ) : ?>
			<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $state, $value ); ?>><?php echo esc_html( $label ); ?></option>
		<?php endforeach; ?>
		</select></td></tr>
		<?php foreach ( self::SETTINGS as $key => $label ) :
			$meta = 'color' === $key ? '_m3_color' : '_luna_spotlight_' . $key;
			$value = get_term_meta( $id, $meta, true );
			?>
			<tr class="form-field"><th><label for="spotlight-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td>
			<?php if ( in_array( $key, array( 'main', 'library' ), true ) ) :
				$query = array( 'post_type' => 'library' === $key ? 'node_library' : 'post', 'posts_per_page' => -1, 'post_status' => 'publish' );
				if ( 'main' === $key ) {
					$query['tax_query'] = array( array( 'taxonomy' => self::TAX, 'terms' => $id ) );
				}
				?>
				<select id="spotlight-<?php echo esc_attr( $key ); ?>" name="spotlight_<?php echo esc_attr( $key ); ?>"><option value="0">指定なし</option>
				<?php foreach ( ( 'main' === $key && ! $id ? array() : get_posts( $query ) ) as $article ) : ?>
					<option value="<?php echo esc_attr( (string) $article->ID ); ?>" <?php selected( $value, $article->ID ); ?>><?php echo esc_html( $article->post_title ); ?></option>
				<?php endforeach; ?></select>
			<?php else : ?>
				<input id="spotlight-<?php echo esc_attr( $key ); ?>" name="spotlight_<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endif; ?></td></tr>
		<?php endforeach; ?>
		<tr><th>掲載場所</th><td><label><input type="checkbox" name="spotlight_featured" value="1" <?php checked( get_term_meta( $id, '_luna_spotlight_featured', true ), 1 ); ?>>トップ・ヘッダーに掲載</label></td></tr>
		<?php
		if ( ! $id ) {
			echo '</tbody></table>';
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
			$value = sanitize_text_field( wp_unslash( $_POST[ 'spotlight_' . $key ] ?? '' ) );
			if ( 'color' === $key ) {
				update_term_meta( $id, '_m3_color', sanitize_hex_color( $value ) ?: '' );
				continue;
			}
			if ( 'icon' === $key ) {
				$value = preg_match( '/^[a-z0-9_]{1,64}$/D', $value ) ? $value : '';
			} else {
				$value = absint( $value );
				if ( 'main' === $key && ! has_term( $id, self::TAX, $value ) ) {
					$value = 0;
				}
				if ( 'library' === $key && 'node_library' !== get_post_type( $value ) ) {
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
		switch ( $column ) {
			case 'spotlight_state':
				$labels = array( 'published' => '掲載中', 'archived' => 'アーカイブ済み' );
				return $labels[ get_term_meta( $id, self::STATE, true ) ] ?? '編集中';
			case 'spotlight_main':
				$main = absint( get_term_meta( $id, '_luna_spotlight_main', true ) );
				return $main && has_term( $id, self::TAX, $main ) ? esc_html( get_the_title( $main ) ) : '—';
			case 'spotlight_priority':
				return (string) absint( get_term_meta( $id, '_luna_spotlight_priority', true ) );
			case 'spotlight_featured':
				return 'published' === get_term_meta( $id, self::STATE, true ) && get_term_meta( $id, '_luna_spotlight_featured', true ) ? '掲載' : '—';
		}
		return $content;
	}

	/** Public terms for article and Library navigation. */
	public static function related( int $post_id ): array {
		if ( ! self::active() ) {
			return array();
		}
		if ( 'node_library' === get_post_type( $post_id ) ) {
			$terms = get_terms( array( 'taxonomy' => self::TAX, 'hide_empty' => false, 'meta_key' => '_luna_spotlight_library', 'meta_value' => $post_id ) );
		} else {
			$terms = get_the_terms( $post_id, self::TAX );
		}
		return is_array( $terms ) ? array_filter( $terms, array( self::class, 'public_term' ) ) : array();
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
				$result[] = array(
					'name' => $term->name, 'slug' => $term->slug, 'url' => $url,
					'description' => $term->description, 'count' => (int) $term->count,
					'color' => sanitize_hex_color( get_term_meta( $term->term_id, '_m3_color', true ) ) ?: 'var(--md-sys-color-primary)',
					'icon' => get_term_meta( $term->term_id, '_luna_spotlight_icon', true ) ?: 'local_fire_department',
					'priority' => (int) get_term_meta( $term->term_id, '_luna_spotlight_priority', true ),
					'featured' => (bool) get_term_meta( $term->term_id, '_luna_spotlight_featured', true ),
					'state' => get_term_meta( $term->term_id, self::STATE, true ),
				);
			}
		}
		usort( $result, static fn( $a, $b ) => $a['priority'] <=> $b['priority'] );
		return $result;
	}
}
