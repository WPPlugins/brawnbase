<?php
/**
 * The "not connected yet" state — covers three real reasons (fresh install,
 * an expired credential, an undecryptable one) with one shared CTA + manual
 * code-paste fallback, differing only in the state card at the top. Matches
 * `12.1b`'s four-connection-state design language (replacing bare
 * `notice` divs) for the three of those four states that share this no-shell
 * "not yet connected" page; `screen-unreachable.php` and
 * `screen-status-error.php` cover the other two (connected, but the cloud
 * didn't answer / rejected the credential).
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
 * @var array{
 *   state: array{tag: string, icon: string, class: string, title: string, desc: string}|null,
 *   consent_url: string,
 *   exchange_nonce_field: string,
 *   notice: string|null,
 *   error: string|null,
 * } $vm
 */
?>
<div class="wrap brawnbase brawnbase-connect-wrap">
	<?php require BRAWNBASE_DIR . 'templates/partial-page-header.php'; ?>
	<?php require BRAWNBASE_DIR . 'templates/partial-flash-notices.php'; ?>

	<?php if ( null !== $vm['state'] ) : ?>
		<?php Brawnbase_Settings_Page::render_template( 'partial-state-card', $vm['state'] ); ?>
	<?php endif; ?>

	<div class="brawnbase-postbox">
		<div class="brawnbase-postbox-hndle"><h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-plug"></use></svg><?php esc_html_e( 'Connect this site', 'brawnbase' ); ?></h2></div>
		<div class="brawnbase-postbox-inside">
			<p class="description"><?php esc_html_e( 'Connect this site to your Brawnbase account to enable automatic backups, one-click restore, and the Brawnbase asset library.', 'brawnbase' ); ?></p>
			<p class="brawnbase-actions"><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $vm['consent_url'] ); ?>"><?php esc_html_e( 'Connect your Brawnbase account', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg></a></p>

			<details class="brawnbase-manual-connect">
				<summary><h2><?php esc_html_e( 'Trouble connecting automatically?', 'brawnbase' ); ?></h2></summary>
				<p class="description"><?php esc_html_e( "If approving didn't bring you back here automatically, paste the connection code shown on the Brawnbase page below.", 'brawnbase' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="brawnbase-actions">
					<?php echo wp_kses( $vm['exchange_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
					<input type="hidden" name="action" value="brawnbase_exchange" />
					<label for="brawnbase_code" class="screen-reader-text"><?php esc_html_e( 'Connection code', 'brawnbase' ); ?></label>
					<input type="text" id="brawnbase_code" name="brawnbase_code" class="regular-text code" autocomplete="off" required="required" placeholder="<?php esc_attr_e( 'Connection code', 'brawnbase' ); ?>" />
					<?php submit_button( __( 'Connect', 'brawnbase' ), 'secondary', 'submit', false ); ?>
				</form>
			</details>
		</div>
	</div>
	</div>
</div>
