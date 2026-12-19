<?php
/**
 * "Multisite support is coming soon" — the only screen the plugin
 * draws on a network, connected or not (`plans/phase_94.md` `94.1`,
 * `docs/adr/0102` d1). `12.10a`'s layout and state card, in the same no-shell
 * page `screen-unreachable.php` uses; no new visual language.
 *
 * A network that connected before the guard shipped also gets the card's
 * Disconnect action, and a line saying its connection is kept.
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
 *   state: array{tag: string, icon: string, class: string, title: string, desc: string, detail?: string},
 *   disconnect_nonce_field: string|null,
 *   support_url: string,
 *   notice: string|null,
 *   error: string|null,
 * } $vm
 */
?>
<div class="wrap brawnbase brawnbase-connect-wrap">
	<?php require BRAWNBASE_DIR . 'templates/partial-page-header.php'; ?>
	<?php require BRAWNBASE_DIR . 'templates/partial-flash-notices.php'; ?>

	<?php
	Brawnbase_Settings_Page::render_template(
		'partial-state-card',
		null === $vm['disconnect_nonce_field']
			? $vm['state']
			: array_merge( $vm['state'], array( 'disconnect_nonce_field' => $vm['disconnect_nonce_field'] ) )
	);
	?>
	</div>
</div>
