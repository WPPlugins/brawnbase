<?php
/**
 * "Connected, but the cloud didn't answer just now" — a real network-level
 * failure (timeout, DNS, refused connection), distinct from
 * `screen-status-error.php`'s 401/403 case, which is a credential problem
 * no retry will fix. `data-brawnbase-status-retry` starts `admin.js`'s
 * `initUnreachableRetry()`, which reads the status again by itself and
 * reloads onto the screen the first answer draws (`plans/phase_105.md`
 * `105.9de`); the status-error card carries no such attribute.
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
 *   disconnect_nonce_field: string,
 *   support_url: string,
 *   notice: string|null,
 *   error: string|null,
 * } $vm
 */
?>
<div class="wrap brawnbase brawnbase-connect-wrap" data-brawnbase-status-retry>
	<?php require BRAWNBASE_DIR . 'templates/partial-page-header.php'; ?>
	<?php require BRAWNBASE_DIR . 'templates/partial-flash-notices.php'; ?>

	<?php
	Brawnbase_Settings_Page::render_template(
		'partial-state-card',
		array_merge(
			$vm['state'],
			array(
				// Carries the card's messages, as its own reload does.
				'retry_url'              => add_query_arg( Brawnbase_Settings_Page::STATUS_RETRY_ARG, wp_create_nonce( Brawnbase_Settings_Page::STATUS_RETRY_ARG ), Brawnbase_Settings_Page::page_url() ),
				'disconnect_nonce_field' => $vm['disconnect_nonce_field'],
			)
		)
	);
	?>
	</div>
</div>
