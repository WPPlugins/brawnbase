<?php
/**
 * The "forget this connection" form — shared by every screen that offers a
 * disconnect escape hatch. Extracted (post-`/code-review high`, session
 * `12.2`) after a finder agent found it copy-pasted three times
 * (`screen-status-error.php`, `screen-unreachable.php`, `screen-settings.php`).
 * Every one of them confirms before it disconnects (`113.5`).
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
 * @var array{disconnect_nonce_field: string} $vm
 */
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-brawnbase-confirm-delete="<?php esc_attr_e( 'Disconnect this site from Brawnbase? Backups, security checks and the Asset Library stop on this site until you connect it again. Backups already taken stay in your Brawnbase account.', 'brawnbase' ); ?>">
	<?php echo wp_kses( $vm['disconnect_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
	<input type="hidden" name="action" value="brawnbase_disconnect" />
	<?php submit_button( __( 'Disconnect this site', 'brawnbase' ), 'delete', 'brawnbase-disconnect', false ); ?>
</form>
