<?php
/** Editorial spotlight archive. */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$feature = get_queried_object();
if ( ! $feature instanceof WP_Term ) {
	get_header();
	get_footer();
	return;
}

$term_id = (int) $feature->term_id;
$main_id = is_callable( array( \LuminousCore\Engine\Spotlight::class, 'main_post_id' ) )
	? \LuminousCore\Engine\Spotlight::main_post_id( $term_id )
	: absint( get_term_meta( $term_id, '_luna_spotlight_main', true ) );
$library = is_callable( array( \LuminousCore\Engine\Spotlight::class, 'library_post_id' ) )
	? \LuminousCore\Engine\Spotlight::library_post_id( $term_id )
	: absint( get_term_meta( $term_id, '_luna_spotlight_library', true ) );
$raw_icon = (string) get_term_meta( $term_id, '_luna_spotlight_icon', true );
$icon     = is_callable( array( \LuminousCore\Engine\Spotlight::class, 'sanitize_icon' ) )
	? ( \LuminousCore\Engine\Spotlight::sanitize_icon( $raw_icon ) ?: 'local_fire_department' )
	: ( '' !== $raw_icon ? $raw_icon : 'local_fire_department' );
$accent      = sanitize_hex_color( (string) get_term_meta( $term_id, '_m3_color', true ) ) ?: '';
$tone        = function_exists( 'luna_frontier_spotlight_tone' ) ? luna_frontier_spotlight_tone( $accent ) : 'brand';
$description = trim( wp_strip_all_tags( (string) $feature->description ) );
$is_archived = 'archived' === get_term_meta( $term_id, '_luna_spotlight_state', true );
$state_label = $is_archived ? __( 'アーカイブ済み', 'node' ) : __( '掲載中', 'node' );

get_header();
?>
<main id="primary" class="site-main m3-archive-layout lf-spotlight-detail" aria-labelledby="lf-spotlight-detail-title">
	<?php
	if ( function_exists( 'node_the_breadcrumbs' ) ) {
		node_the_breadcrumbs();
	}
	?>
	<div class="lf-spotlight-detail__inner">
		<header class="lf-spotlight-heading" data-tone="<?php echo esc_attr( $tone ); ?>" data-accent="<?php echo esc_attr( $accent ); ?>">
			<div class="lf-spotlight-heading__top">
				<span class="lf-spotlight-heading__eyebrow">
					<span class="material-symbols-outlined lf-spotlight-heading__icon" data-icon="<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
					<span>SPOTLIGHT</span>
				</span>
				<span class="lf-spotlight-status<?php echo $is_archived ? ' lf-spotlight-status--archived' : ''; ?>">
					<?php echo esc_html( $state_label ); ?>
				</span>
			</div>
			<h1 id="lf-spotlight-detail-title" class="lf-spotlight-heading__title"><?php echo esc_html( $feature->name ); ?></h1>
			<?php if ( '' !== $description ) : ?>
				<p class="lf-spotlight-heading__description"><?php echo esc_html( $description ); ?></p>
			<?php endif; ?>
			<p class="lf-spotlight-heading__meta">
				<?php
				/* translators: %s: number of posts in the feature. */
				printf( esc_html__( '%s件の記事', 'node' ), esc_html( number_format_i18n( (int) $feature->count ) ) );
				?>
			</p>
		</header>

		<?php
		get_template_part(
			'template-parts/archive/loop',
			null,
			array(
				'spotlight_main' => $main_id,
				'empty_message'  => __( 'この特集に該当する公開記事はまだありません。', 'node' ),
				'feed_label'     => sprintf(
					/* translators: %s: spotlight feature name. */
					__( '%s の記事一覧', 'node' ),
					$feature->name
				),
			)
		);
		?>

		<?php get_template_part( 'template-parts/archive/pagination' ); ?>

		<?php if ( $library && 'node_library' === get_post_type( $library ) && 'publish' === get_post_status( $library ) ) : ?>
			<aside class="lf-spotlight-library" aria-label="<?php esc_attr_e( '関連 Luna Library', 'node' ); ?>">
				<a class="lf-spotlight-library__link" href="<?php echo esc_url( get_permalink( $library ) ); ?>">
					<span class="material-symbols-outlined lf-spotlight-library__icon" data-icon="shelves" aria-hidden="true"></span>
					<span class="lf-spotlight-library__body">
						<span class="lf-spotlight-library__eyebrow">Luna Library</span>
						<span class="lf-spotlight-library__title"><?php echo esc_html( get_the_title( $library ) ); ?></span>
					</span>
					<span class="material-symbols-outlined lf-spotlight-library__arrow" data-icon="arrow_forward" aria-hidden="true"></span>
				</a>
			</aside>
		<?php endif; ?>

		<nav class="lf-spotlight-back" aria-label="<?php esc_attr_e( '特集一覧への戻り導線', 'node' ); ?>">
			<a class="lf-spotlight-back__link" href="<?php echo esc_url( node_get_spotlight_url() ); ?>">
				<span aria-hidden="true">←</span>
				<span><?php esc_html_e( '特集一覧へ', 'node' ); ?></span>
			</a>
		</nav>
	</div>
</main>
<?php get_footer(); ?>
