<?php
/** Editorial collections managed by Luna Engine. */
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

final class Spotlight {
	const TAX = 'luna_spotlight';
	const STATE = '_luna_spotlight_state';
	const VERSION = 'luna_spotlight_migration_version';

	public static function active(): bool {
		return 1 === (int) get_option( self::VERSION );
	}

	public static function register(): void {
		register_taxonomy(
			self::TAX,
			'post',
			array(
				'label'              => 'SPOTLIGHT',
				'public'             => self::active(),
				'show_ui'            => true,
				'show_in_nav_menus'  => false,
				'show_in_quick_edit' => false,
				'show_tagcloud'      => false,
				'query_var'          => false,
				'rewrite'            => self::active() ? array( 'slug' => 'spotlight', 'with_front' => false ) : false,
				'capabilities'       => array( 'assign_terms' => 'manage_categories' ),
			)
		);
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
				<?php foreach ( get_posts( $query ) as $article ) : ?>
					<option value="<?php echo esc_attr( (string) $article->ID ); ?>" <?php selected( $value, $article->ID ); ?>><?php echo esc_html( $article->post_title ); ?></option>
				<?php endforeach; ?></select>
			<?php else : ?>
				<input id="spotlight-<?php echo esc_attr( $key ); ?>" name="spotlight_<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endif; ?></td></tr>
		<?php endforeach; ?>
		<tr><th>掲載場所</th><td><label><input type="checkbox" name="spotlight_featured" value="1" <?php checked( get_term_meta( $id, '_luna_spotlight_featured', true ), 1 ); ?>>トップ・ヘッダーに掲載</label></td></tr>
		<?php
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
