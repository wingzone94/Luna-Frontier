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
					'state' => get_term_meta( $term->term_id, self::STATE, true ),
				);
			}
		}
		return $result;
	}
}
