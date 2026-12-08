<?php
declare(strict_types=1);

get_header();
?>

<main id="primary" class="site-main article-view m3-reveal m3-page-enter">
    <?php 
    // SEO: パンくずリスト
    node_the_breadcrumbs();
    
    while (have_posts()) : the_post();
        $current_multipage = max( 1, (int) get_query_var( 'page' ) );
        $is_primary_page   = ( 1 === $current_multipage );
        $article_spoiler   = function_exists( 'luminous_article_has_spoiler' ) && luminous_article_has_spoiler( get_the_ID() );
        $age_gate          = $article_spoiler && luminous_requires_age_gate( get_the_ID() );
    ?>

        <article id="post-<?php the_ID(); ?>" <?php post_class('m3-article'); ?> data-m3-multipage="<?php echo esc_attr( (string) $current_multipage ); ?>">
            <?php node_print_the_header(); ?>
            <?php get_template_part( 'template-parts/single/hero', null, array( 'article_spoiler' => $article_spoiler ) ); ?>
            <?php
            if ( function_exists( 'node_library_render_cero_warning' ) ) {
                node_library_render_cero_warning( get_the_ID() );
            }
            ?>

            <?php
            if ( $article_spoiler ) {
                luminous_article_spoiler_start( get_the_ID(), $age_gate );
            }
            $ai_summary = luminous_get_ai_summary( get_the_ID() );
            $tone_color = get_post_meta( get_the_ID(), '_node_ai_tone_color', true );
            $keywords   = get_post_meta( get_the_ID(), '_node_ai_keywords', true );
            $ai_args    = array(
                'summary'    => $ai_summary,
                'mode'       => 'single',
                'article_spoiler' => $article_spoiler,
                'tone_color' => $tone_color,
                'keywords'   => is_array( $keywords ) ? $keywords : array(),
            );
            if ( ! empty( $ai_summary ) && $is_primary_page ) {
                get_template_part( 'template-parts/ai-summary', null, $ai_args );
            }

            // プラグイン等からの拡張表示（Luna Library等）
            luminous_after_article_header( get_the_ID() );
            ?>

            <div class="m3-article__body m3-reveal">
                <?php get_template_part( 'template-parts/single/inline-toc' ); ?>
                <?php node_render_follow_up( get_the_ID() ); ?>
                <?php the_content(); ?>
            </div>

            <div class="m3-article__body-footer-clear"></div>

            <?php get_template_part( 'template-parts/single/pagination' ); ?>

            <?php if ( $article_spoiler ) : ?></div><?php endif; ?>
            <?php get_template_part( 'template-parts/single/footer' ); ?>
            <?php
            $spotlights = get_the_terms( get_the_ID(), 'luna_spotlight' );
            if ( is_array( $spotlights ) && class_exists( '\LuminousCore\Engine\Spotlight' ) ) {
                foreach ( $spotlights as $spotlight ) {
                    if ( \LuminousCore\Engine\Spotlight::public_term( $spotlight ) ) {
                        $url = get_term_link( $spotlight );
                        if ( ! is_wp_error( $url ) ) {
                            echo '<p>SPOTLIGHT · <a href="' . esc_url( $url ) . '">' . esc_html( $spotlight->name ) . '</a></p>';
                        }
                    }
                }
            }
            ?>
            <?php node_print_the_footer(); ?>

        </article>

        <?php if ( ! function_exists( 'node_is_native_app' ) || ! node_is_native_app() ) : ?>
        <?php get_template_part( 'template-parts/single/related' ); ?>

        <?php if ( comments_open() || get_comments_number() ) : ?>
            <div class="lf-comments-layout">
            <section id="comments-section" class="m3-comments-section m3-reveal" aria-label="<?php esc_attr_e( 'コメント', 'node' ); ?>">
                <?php comments_template(); ?>
            </section>
            </div>
        <?php endif; ?>
        <?php endif; ?>

        <?php get_template_part( 'template-parts/single/toc' ); ?>

    <?php endwhile; ?>
</main>

<?php get_footer(); ?>
