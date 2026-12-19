<?php
/**
 * "Connected, but the cloud rejected the credential" — a 401/403 from the
 * status call, distinct from `screen-unreachable.php`'s network-level
 * failure: no amount of refreshing fixes this, the credential itself is
 * revoked, expired, or missing a scope.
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
 *   state: array{tag: string, icon: string, class: string, title: string, desc: string},
 *   message: string,
 *   disconnect_nonce_field: string,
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
		array_merge(
			$vm['state'],
			array(
				'detail'                 => $vm['message'],
				'disconnect_nonce_field' => $vm['disconnect_nonce_field'],
			)
		)
	);
	?>
	</div>
</div>
