<?php
/** Editorial spotlight archive. */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$feature = get_queried_object();
$main_id = (int) get_term_meta( $feature->term_id, '_luna_spotlight_main', true );
$library = (int) get_term_meta( $feature->term_id, '_luna_spotlight_library', true );
$icon = get_term_meta( $feature->term_id, '_luna_spotlight_icon', true ) ?: 'local_fire_department';
get_header();
?>
<main id="primary" class="site-main m3-archive-layout">
	<nav aria-label="パンくずリスト"><a href="<?php echo esc_url( home_url( '/' ) ); ?>">ホーム</a> / <a href="<?php echo esc_url( node_get_spotlight_url() ); ?>">SPOTLIGHT</a> / <?php echo esc_html( $feature->name ); ?></nav>
	<header class="lf-spotlight-heading" data-accent="<?php echo esc_attr( sanitize_hex_color( get_term_meta( $feature->term_id, '_m3_color', true ) ) ?: '' ); ?>">
		<p>SPOTLIGHT <span class="material-symbols-outlined" data-icon="<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span></p>
		<h1><?php echo esc_html( $feature->name ); ?></h1>
		<p><?php echo esc_html( wp_strip_all_tags( $feature->description ) ); ?></p>
		<p><?php echo esc_html( 'archived' === get_term_meta( $feature->term_id, '_luna_spotlight_state', true ) ? 'アーカイブ済み' : '掲載中' ); ?> · <?php echo esc_html( number_format_i18n( $feature->count ) ); ?>件の記事</p>
	</header>
	<?php get_template_part( 'template-parts/archive/loop', null, array( 'spotlight_main' => $main_id ) ); ?>
	<?php get_template_part( 'template-parts/archive/pagination' ); ?>
	<?php if ( $library && 'node_library' === get_post_type( $library ) && 'publish' === get_post_status( $library ) ) : ?>
		<p>Luna Library · <a href="<?php echo esc_url( get_permalink( $library ) ); ?>"><?php echo esc_html( get_the_title( $library ) ); ?></a></p>
	<?php endif; ?>
	<a href="<?php echo esc_url( node_get_spotlight_url() ); ?>">特集一覧へ</a>
</main>
<?php get_footer(); ?>
