<?php
/**
 * Closes the shell opened by `shell-start.php`, with the page's own footer
 * (`plans/phase_113.md` `113.5b`); WordPress's stays below it.
 *
 * Expects `$vm` (its shape is on the `@var` below)
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in.
 *
 * @var array{support_url: string} $vm
 */
?>
		</div>
	</div>

	<div class="brawnbase-footer">
		<span><?php esc_html_e( 'Brawnbase for WordPress', 'brawnbase' ); ?></span>
		<?php if ( '' !== $vm['support_url'] ) : ?>
			<span><?php esc_html_e( 'Need a hand?', 'brawnbase' ); ?> <?php $brawnbase_support_url = $vm['support_url']; ?><?php require BRAWNBASE_DIR . 'templates/partial-support-link.php'; ?></span>
		<?php endif; ?>
	</div>
	</div>
</div>
