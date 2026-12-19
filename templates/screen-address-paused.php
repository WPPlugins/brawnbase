<?php
/**
 * A site paused because the cloud says it runs somewhere it is not connected
 * at (`plans/phase_112.md` `112.9`, `docs/adr/0127` d3): both addresses and
 * the administrator's three answers, as the approved pitch draws them, built
 * on the containment pause's card (`partial-paused-card.php`) and its styles.
 *
 * Shown in place of the dashboard while paused: every screen behind it would
 * only ask the cloud for what the pause holds back.
 *
 * Expects `$vm` (`Brawnbase_Address_Pause::view_model()`, plus the two nonce
 * fields and the flash messages).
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
 *   title: string, body: string,
 *   connected_label: string, connected: string, here_label: string, here: string,
 *   environment_hint: string, leads_with_copy: bool,
 *   moved_title: string, moved_body: string, moved_label: string, moved_url: string,
 *   copy_title: string, copy_body: string, copy_label: string,
 *   keep_label: string, keep_note: string, keep_action: string,
 *   paused_label: string, paused_items: list<string>,
 *   working_label: string, working_items: list<string>,
 *   disconnect_nonce_field: string, keep_nonce_field: string,
 *   notice: string|null, error: string|null,
 * } $vm
 */

$brawnbase_choices = array( 'moved', 'copy' );

if ( $vm['leads_with_copy'] ) {
	$brawnbase_choices = array( 'copy', 'moved' );
}
?>
<div class="wrap brawnbase brawnbase-connect-wrap">
	<?php require BRAWNBASE_DIR . 'templates/partial-page-header.php'; ?>
	<?php require BRAWNBASE_DIR . 'templates/partial-flash-notices.php'; ?>

	<div class="brawnbase-paused-card brawnbase-address-paused" role="status">
		<div class="brawnbase-paused-head">
			<div class="brawnbase-hero-icon" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-pause"></use></svg></div>
			<div class="brawnbase-hero-body">
				<h2><?php echo esc_html( $vm['title'] ); ?></h2>
				<p><?php echo esc_html( $vm['body'] ); ?></p>
			</div>
		</div>

		<dl class="brawnbase-address-pair">
			<dt><?php echo esc_html( $vm['connected_label'] ); ?></dt>
			<dd><?php echo esc_html( $vm['connected'] ); ?></dd>
			<dt><?php echo esc_html( $vm['here_label'] ); ?></dt>
			<dd><?php echo esc_html( $vm['here'] ); ?></dd>
		</dl>

		<?php if ( '' !== $vm['environment_hint'] ) : ?>
			<p class="brawnbase-address-hint"><svg class="brawnbase-icon brawnbase-icon-primary" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg><?php echo esc_html( $vm['environment_hint'] ); ?></p>
		<?php endif; ?>

		<div class="brawnbase-address-choices">
			<?php foreach ( $brawnbase_choices as $brawnbase_index => $brawnbase_choice ) : ?>
				<div class="brawnbase-paused-list">
					<?php if ( 'moved' === $brawnbase_choice ) : ?>
						<p><?php echo esc_html( $vm['moved_title'] ); ?></p>
						<span><?php echo esc_html( $vm['moved_body'] ); ?></span>
						<a class="<?php echo esc_attr( 0 === $brawnbase_index ? 'button button-primary' : 'button' ); ?>" href="<?php echo esc_url( $vm['moved_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $vm['moved_label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg></a>
					<?php else : ?>
						<p><?php echo esc_html( $vm['copy_title'] ); ?></p>
						<span><?php echo esc_html( $vm['copy_body'] ); ?></span>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="brawnbase_disconnect">
							<?php echo wp_kses( $vm['disconnect_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
							<button type="submit" class="<?php echo esc_attr( 0 === $brawnbase_index ? 'button button-primary' : 'button' ); ?>"><?php echo esc_html( $vm['copy_label'] ); ?></button>
						</form>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>

		<form class="brawnbase-address-keep" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $vm['keep_action'] ); ?>">
			<?php echo wp_kses( $vm['keep_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
			<button type="submit" class="button-link"><?php echo esc_html( $vm['keep_label'] ); ?></button>
			<span class="brawnbase-meta">· <?php echo esc_html( $vm['keep_note'] ); ?></span>
		</form>

		<div class="brawnbase-paused-lists">
			<div class="brawnbase-paused-list">
				<p class="brawnbase-meta"><?php echo esc_html( $vm['paused_label'] ); ?></p>
				<ul>
					<?php foreach ( $vm['paused_items'] as $brawnbase_item ) : ?>
						<li><svg class="brawnbase-icon brawnbase-icon-warning" aria-hidden="true"><use href="#brawnbase-icon-pause"></use></svg><?php echo esc_html( $brawnbase_item ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="brawnbase-paused-list">
				<p class="brawnbase-meta"><?php echo esc_html( $vm['working_label'] ); ?></p>
				<ul>
					<?php foreach ( $vm['working_items'] as $brawnbase_item ) : ?>
						<li><svg class="brawnbase-icon brawnbase-icon-primary" aria-hidden="true"><use href="#brawnbase-icon-check-circle"></use></svg><?php echo esc_html( $brawnbase_item ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
	</div>
</div>
