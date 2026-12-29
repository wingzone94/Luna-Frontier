<?php

declare(strict_types=1);
/**
 * Template part for displaying the shared Table of Contents data in single.php
 */
?>
<?php
$node_article_toc_items = function_exists( 'node_get_article_toc_export_items' )
    ? node_get_article_toc_export_items( get_the_ID() )
    : array();
?>
<script type="application/json" id="m3-article-toc-data">
<?php echo wp_json_encode( $node_article_toc_items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>
</script>
