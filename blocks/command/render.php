<?php
/**
 * Front-end wrapper for the command block's saved text.
 *
 * @package Luminous_Core
 */

$environment = $attributes['environment'];

if ( 'other' === $environment ) {
	$environment = __( 'その他', 'node' );
}
$markup = new WP_HTML_Tag_Processor( $content );
if ( $markup->next_tag( array( 'tag_name' => 'pre', 'class_name' => 'lf-command__body' ) ) ) {
	// The scrolling area needs a tab stop even when the copy script is unavailable.
	$markup->set_attribute( 'tabindex', '0' );
	$markup->set_attribute( 'aria-label', __( 'コマンド本文', 'node' ) );
}
?>
<div <?php echo get_block_wrapper_attributes( array( 'class' => 'lf-command' ) ); ?>>
	<div class="lf-command__header">
		<span class="lf-command__environment"><?php echo esc_html( $environment ); ?></span>
		<button
			type="button"
			class="lf-command__copy"
			aria-label="<?php esc_attr_e( 'コマンドをコピー', 'node' ); ?>"
			title="<?php esc_attr_e( 'コマンドをコピー', 'node' ); ?>"
			data-copied="<?php esc_attr_e( 'コマンドをコピーしました。', 'node' ); ?>"
			data-copy-failed="<?php esc_attr_e( 'コピーできませんでした。コマンド本文を手動でコピーしてください。', 'node' ); ?>"
			hidden
		><span class="lf-command__copy-icon" aria-hidden="true"></span></button>
	</div>
	<div class="lf-command__status" role="status" aria-atomic="true"></div>
	<?php echo $markup->get_updated_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Saved block HTML is filtered when WordPress saves the post. ?>
</div>
