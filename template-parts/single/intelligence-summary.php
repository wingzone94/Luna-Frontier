<?php
/** Article Intelligence Summary. */
defined( 'ABSPATH' ) || exit;
?>
<details class="lf-intelligence-summary" id="m3-ai-summary" open>
	<summary class="lf-intelligence-summary__head">
		<span class="material-symbols-outlined lf-intelligence-summary__icon" data-icon="auto_awesome" aria-hidden="true"></span>
		<span class="lf-system-label">Intelligence Summary</span>
	</summary>
	<div class="lf-intelligence-summary__body">
		<p class="lf-intelligence-summary__text"><?php echo esc_html( wp_strip_all_tags( $args['summary'] ) ); ?></p>
		<p class="lf-intelligence-summary__credit">by Gemini</p>
	</div>
</details>
