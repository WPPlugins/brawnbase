<?php
/**
 * One connection/account state card — shared markup for all four states
 * `12.1b` designed (connected, unreachable, expired, undecryptable — plus
 * the live 401/403 "invalid credential" case, which reuses this same
 * structure). Extracted (post-`/code-review high`, session `12.2`) after a
 * finder agent confirmed `screen-status-error.php` and `screen-unreachable.php`
 * had each hand-rolled a copy of this markup, and one of them claimed to
 * "reuse" `screen-connect.php`'s state-card treatment in its own docblock
 * without actually sharing any code — real drift the docblock's claim
 * papered over rather than prevented.
 *
 * Expects `$vm` (its shape is on the `@var` below)
 * — one entry from `Brawnbase_Settings_Page::state_card_definitions()` — plus,
 * optionally, what to do about it, drawn inside the card (`12.10a`):
 * `detail` (the cloud's own message), `retry_url`, `disconnect_nonce_field`.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in.
 *
 * @var array{tag: string, icon: string, class: string, title: string, desc: string, detail?: string, retry_url?: string, disconnect_nonce_field?: string} $vm
 */
?>
<div class="brawnbase-state-card brawnbase-state-<?php echo esc_attr( $vm['class'] ); ?>">
	<div class="brawnbase-state-icon" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-<?php echo esc_attr( $vm['icon'] ); ?>"></use></svg></div>
	<div class="brawnbase-state-body">
		<span class="brawnbase-state-tag brawnbase-status-chip"><?php echo esc_html( $vm['tag'] ); ?></span>
		<h2><?php echo esc_html( $vm['title'] ); ?></h2>
		<p><?php echo esc_html( $vm['desc'] ); ?></p>
		<?php if ( isset( $vm['detail'] ) && '' !== $vm['detail'] ) : ?>
			<p class="brawnbase-meta"><?php echo esc_html( $vm['detail'] ); ?></p>
		<?php endif; ?>
		<?php if ( isset( $vm['retry_url'] ) || isset( $vm['disconnect_nonce_field'] ) ) : ?>
			<div class="brawnbase-actions">
				<?php if ( isset( $vm['retry_url'] ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $vm['retry_url'] ); ?>"><?php esc_html_e( 'Retry now', 'brawnbase' ); ?></a>
				<?php endif; ?>
				<?php if ( isset( $vm['disconnect_nonce_field'] ) ) : ?>
					<?php Brawnbase_Settings_Page::render_template( 'partial-disconnect-form', array( 'disconnect_nonce_field' => $vm['disconnect_nonce_field'] ) ); ?>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>
</div>
