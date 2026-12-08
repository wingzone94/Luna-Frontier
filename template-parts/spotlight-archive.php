<?php
/**
 * Editorial spotlight archive at /spotlight/.
 *
 * @package LunaFrontier
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$lf_features = function_exists( 'node_get_spotlight_categories' ) ? node_get_spotlight_categories() : array();
$lf_groups = array();
foreach ( $lf_features as $lf_feature ) {
	$lf_groups[ $lf_feature['state'] ?? 'published' ][] = $lf_feature;
}

get_header();
?>
<main id="primary" class="site-main lf-spotlight-archive" aria-labelledby="lf-spotlight-title">
	<nav class="lf-spotlight-archive__breadcrumbs" aria-label="<?php esc_attr_e( 'パンくずリスト', 'node' ); ?>">
		<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'ホーム', 'node' ); ?></a>
		<span aria-hidden="true">/</span>
		<span aria-current="page">SPOTLIGHT</span>
	</nav>
	<header class="lf-spotlight-archive__header">
		<p class="lf-spotlight-archive__eyebrow">SPOTLIGHT ARCHIVE</p>
		<h1 id="lf-spotlight-title"><?php esc_html_e( 'スポットライトアーカイブ', 'node' ); ?></h1>
		<p class="lf-spotlight-archive__intro"><?php esc_html_e( '気になるテーマを、もっと深く。', 'node' ); ?></p>
	</header>

	<?php if ( $lf_features ) : ?>
			<?php foreach ( array( 'published' => '現在掲載中の特集', 'archived' => '過去の特集' ) as $lf_state => $lf_heading ) :
				if ( empty( $lf_groups[ $lf_state ] ) ) {
					continue;
				}
				?>
			<section class="lf-spotlight-archive__collection">
				<div class="lf-spotlight-archive__section-header">
					<h2><?php echo esc_html( $lf_heading ); ?></h2>
					<p><?php esc_html_e( 'テーマから探す', 'node' ); ?></p>
				</div>
				<div class="lf-spotlight-archive__grid">
		<?php foreach ( $lf_groups[ $lf_state ] as $lf_index => $lf_feature ) : ?>
			<?php
			$lf_description = trim( wp_strip_all_tags( (string) ( $lf_feature['description'] ?? '' ) ) );
			?>


			<article class="lf-spotlight-archive__feature" data-accent="<?php echo esc_attr( sanitize_hex_color( $lf_feature['color'] ?? '' ) ?: '' ); ?>">
				<a class="lf-spotlight-archive__link" href="<?php echo esc_url( $lf_feature['url'] ); ?>" aria-labelledby="lf-spotlight-feature-<?php echo esc_attr( $lf_state . '-' . $lf_index ); ?>">
					<div class="lf-spotlight-archive__text">
						<span class="material-symbols-outlined" data-icon="<?php echo esc_attr( $lf_feature['icon'] ?? 'local_fire_department' ); ?>" aria-hidden="true"></span>
						<h3 id="lf-spotlight-feature-<?php echo esc_attr( $lf_state . '-' . $lf_index ); ?>"><?php echo esc_html( $lf_feature['name'] ); ?></h3>
						<?php if ( '' !== $lf_description ) : ?>
							<p class="lf-spotlight-archive__description"><?php echo esc_html( $lf_description ); ?></p>
						<?php endif; ?>
						<div class="lf-spotlight-archive__meta">
							<span><?php
								/* translators: %s: number of posts in the feature. */
								printf( esc_html__( '%s件の記事', 'node' ), esc_html( number_format_i18n( (int) ( $lf_feature['count'] ?? 0 ) ) ) );
							?></span>
							<span class="lf-spotlight-archive__action"><?php esc_html_e( '特集を読む', 'node' ); ?><span aria-hidden="true"> →</span></span>
						</div>
					</div>
				</a>
			</article>
		<?php endforeach; ?>
				</div>
			</section>
			<?php endforeach; ?>
	<?php else : ?>
		<div class="lf-spotlight-archive__empty">
			<p><?php esc_html_e( '現在、掲載中の特集はありません。', 'node' ); ?></p>
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'ホームへ戻る', 'node' ); ?></a>
		</div>
	<?php endif; ?>
</main>
<?php get_footer(); ?>
