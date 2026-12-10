<?php
declare(strict_types=1);

// JS（floating-actions.js / expressive-toc.js）と適用条件を一致させ、固定ページ等での不要生成・レイアウトシフトを防ぐ。
$is_single_post = is_singular( 'post' );
$node_has_public_toc = $is_single_post
	&& function_exists( 'node_get_article_toc_items' )
	&& node_get_article_toc_items( get_queried_object_id() );
?>
<div class="m3-action-stack<?php echo $is_single_post ? ' is-singular' : ''; ?>">
    <?php if ( $is_single_post ) : ?>
    <!-- Mobile Action Pull Tab (Collapsible Toggle) -->
    <button type="button"
            id="m3-action-pull-tab"
            class="m3-action-pull-tab"
            aria-label="<?php esc_attr_e( '追従ボタンを折りたたむ', 'node' ); ?>"
            aria-expanded="true"
            aria-controls="m3-back-to-top m3-toc-trigger">
        <span class="m3-action-pull-tab__icon material-symbols-outlined" data-icon="expand_less" aria-hidden="true"></span>
    </button>
    <?php endif; ?>

    <!-- 1. Back to Top -->
    <button type="button" aria-label="最上部へ戻る" id="m3-back-to-top" class="m3-fab m3-fab--extended m3-fab--mobile-hidden">
        <span class="material-symbols-outlined" data-icon="arrow_upward" aria-hidden="true"></span>
        <span class="m3-fab-text">TOP</span>
        <span class="m3-fab-label-top">最上部へ戻る</span>
    </button>

    <?php if ( $is_single_post ) : ?>
    <!-- 2. TOC Trigger -->
    <button type="button" aria-label="目次を表示" id="m3-toc-trigger" class="m3-fab m3-fab--extended m3-fab--mobile-hidden<?php echo $node_has_public_toc ? ' toc-ready' : ''; ?>">
        <span class="material-symbols-outlined" data-icon="list" aria-hidden="true"></span>
        <span class="m3-fab-text">目次</span>
        <span class="m3-fab-label-top">目次を表示</span>
    </button>
    <?php endif; ?>
</div>
