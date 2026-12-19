<?php
/**
 * The stashed error/success notice banners, shared by every screen that can
 * be landed on right after an admin-post redirect. Extracted (post-`/code-review
 * high`, session `12.2`) after a finder agent confirmed the 401/403 branch
 * (`screen-status-error.php`) had been left without this block entirely —
 * `Brawnbase_Settings_Page::render()` consumes (and deletes) the stashed
 * transient unconditionally before dispatching to any state, so a message
 * set by e.g. a just-failed restore and then landing on this exact branch
 * was silently lost with no way to recover it on a later request. A shared
 * partial makes that omission structurally impossible to repeat on a future
 * fifth screen.
 *
 * `settings_errors()` prints WordPress's *Settings saved* after `options.php`
 * sends the browser back: core calls it by itself only on pages under
 * *Settings*, never on a plugin's own menu page.
 *
 * Expects `$vm` (its shape is on the `@var` below) — reads
 * only the two keys named here; extra keys in $vm are ignored, so this can
 * be included with the same $vm already in scope for the calling screen.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in.
 *
 * @var array{notice: string|null, error: string|null, ...} $vm
 */
?>
<?php if ( null !== $vm['error'] ) : ?>
	<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $vm['error'] ); ?></p></div>
<?php endif; ?>
<?php if ( null !== $vm['notice'] ) : ?>
	<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $vm['notice'] ); ?></p></div>
<?php endif; ?>
<?php settings_errors(); ?>
