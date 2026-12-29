<?php
/**
 * Editor-curated official YouTube trailers for Library details.
 *
 * @package Node_Library
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Node_Library_Trailers {
	private const META_KEY = '_node_library_trailer_ids';
	private const LIMIT    = 3;

	public static function init(): void {
		add_action( 'add_meta_boxes_node_library', array( self::class, 'add_box' ) );
		add_action( 'save_post_node_library', array( self::class, 'save' ), 20 );
		add_action( 'node_library_single_after_stores', array( self::class, 'render' ), 5 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function add_box(): void {
		add_meta_box(
			'node-library-trailers',
			__( '紹介映像・トレーラー', 'node-library' ),
			array( self::class, 'render_box' ),
			'node_library',
			'normal'
		);
	}

	public static function render_box( WP_Post $post ): void {
		$ids  = self::get_ids( $post->ID );
		$urls = array_map( array( self::class, 'watch_url' ), $ids );
		wp_nonce_field( 'node_library_save_trailers', 'node_library_trailers_nonce' );
		?>
		<p><label for="node-library-trailer-urls"><?php esc_html_e( '公式YouTube動画のURL', 'node-library' ); ?></label></p>
		<textarea id="node-library-trailer-urls" name="node_library_trailer_urls" rows="4" class="widefat" aria-describedby="node-library-trailer-help"><?php echo esc_textarea( implode( "\n", $urls ) ); ?></textarea>
		<p class="description" id="node-library-trailer-help"><?php esc_html_e( '1行に1本、最大3本。入力順で表示します。未入力の作品には表示しません。', 'node-library' ); ?></p>
		<?php
	}

	public static function save( int $post_id ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$nonce = $_POST['node_library_trailers_nonce'] ?? null;
		$urls  = $_POST['node_library_trailer_urls'] ?? null;
		if ( ! is_string( $nonce ) || ! is_string( $urls ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $nonce ) ), 'node_library_save_trailers' ) ) {
			return;
		}

		$urls = trim( wp_unslash( $urls ) );
		if ( '' === $urls ) {
			delete_post_meta( $post_id, self::META_KEY );
		} else {
			$ids = array();
			foreach ( preg_split( '/\R/', $urls ) as $line ) {
				$id = self::extract_id( trim( $line ) );
				if ( null !== $id && ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
				if ( self::LIMIT === count( $ids ) ) {
					break;
				}
			}
			// A nonempty submission with no supported URLs must not erase existing trailers.
			if ( ! $ids ) {
				return;
			}
			update_post_meta( $post_id, self::META_KEY, $ids );
		}

		if ( function_exists( 'node_library_queue_related_cache_invalidation' ) ) {
			node_library_queue_related_cache_invalidation( $post_id );
		}
	}

	public static function extract_id( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] ?? '' );
		$path = $parts['path'] ?? '';
		$id   = null;
		if ( 'youtu.be' === $host && preg_match( '~\A/([A-Za-z0-9_-]{11})/?\z~', $path, $match ) ) {
			$id = $match[1];
		} elseif ( in_array( $host, array( 'youtube.com', 'www.youtube.com', 'm.youtube.com' ), true ) ) {
			if ( '/watch' === $path ) {
				parse_str( $parts['query'] ?? '', $query );
				$id = $query['v'] ?? null;
			} elseif ( preg_match( '~\A/(?:embed|shorts|live)/([A-Za-z0-9_-]{11})/?\z~', $path, $match ) ) {
				$id = $match[1];
			}
		}
		return self::valid_id( $id ) ? $id : null;
	}

	private static function valid_id( $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{11}\z/', $id );
	}

	private static function get_ids( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::META_KEY, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$valid = array_filter( $stored, array( self::class, 'valid_id' ) );
		return array_slice( array_values( array_unique( $valid ) ), 0, self::LIMIT );
	}

	private static function watch_url( string $id ): string {
		return 'https://www.youtube.com/watch?v=' . $id;
	}

	public static function enqueue(): void {
		if ( is_singular( 'node_library' ) && ! post_password_required() && self::get_ids( get_queried_object_id() ) ) {
			wp_enqueue_style( 'node-library-trailers', NODE_LIBRARY_URL . 'assets/css/trailers.css', array(), NODE_LIBRARY_VERSION );
		}
	}

	public static function render( int $post_id ): void {
		if ( ! is_singular( 'node_library' ) || get_queried_object_id() !== $post_id || post_password_required( $post_id ) ) {
			return;
		}
		$ids = self::get_ids( $post_id );
		if ( ! $ids ) {
			return;
		}
		?>
		<section class="node-library-single__features node-library-trailers" aria-labelledby="node-library-trailers-title">
			<header class="node-library-single__section-heading">
				<h2 id="node-library-trailers-title"><?php esc_html_e( '紹介映像・トレーラー', 'node-library' ); ?></h2>
			</header>
			<ol class="node-library-trailers__list">
				<?php foreach ( $ids as $index => $id ) : ?>
					<?php
					/* translators: %s: Trailer number. */
					$title = sprintf( __( '公式トレーラー %s', 'node-library' ), number_format_i18n( $index + 1 ) );
					/* translators: %s: Trailer number. */
					$link = sprintf( __( 'トレーラー %s を YouTube で見る', 'node-library' ), number_format_i18n( $index + 1 ) );
					?>
					<li>
						<iframe src="<?php echo esc_url( 'https://www.youtube-nocookie.com/embed/' . $id ); ?>" title="<?php echo esc_attr( $title ); ?>" loading="lazy" width="560" height="315" referrerpolicy="strict-origin-when-cross-origin" allow="encrypted-media; picture-in-picture; fullscreen" allowfullscreen></iframe>
						<a href="<?php echo esc_url( self::watch_url( $id ) ); ?>"><?php echo esc_html( $link ); ?></a>
					</li>
				<?php endforeach; ?>
			</ol>
		</section>
		<?php
	}
}
