<?php
/**
 * Settings screen — per-field ownership badges, now THREE owners rather than
 * `12.1b`'s two (`docs/adr/0024` decision 1, session `12.8`):
 *
 *  - `plan`  — schedule and retention. Read-only, "Managed by plan", changed
 *              by upgrading.
 *  - `cloud` — exclusion rules and what-to-capture. Read-only HERE, "Managed
 *              in Brawnbase", changed in the dashboard. Deliberately NOT the
 *              "Managed by plan" pill: that label sends a customer to a
 *              billing page which cannot change these, which is a dead end.
 *  - `site`  — notification recipients + storage warning. Editable here.
 *
 * Drawn to the owner's canvas artboard *Settings* (`plans/phase_113.md`
 * `113.5`). The artboard's *Restore defaults* card is not drawn: a restore has
 * no default scope to choose since full-site restore became the one kind
 * (`113.4b`).
 *
 * The conflict banner shows only after a real 409 from a real push that lost
 * a race (`$vm['sync_conflict']`).
 *
 * Ownership is resolved in the view model from whatever the CLOUD declared for
 * that key, and reaches this template as a plain `*_readonly` boolean — so the
 * owner vocabulary itself lives in exactly one place (`Brawnbase_Settings_Sync`)
 * rather than being restated as a string comparison here. A key whose owner
 * changes server-side changes how this screen renders with no plugin release.
 *
 * Every control works with NO JavaScript: real inputs with real names round-trip
 * through the ordinary Settings API POST. A recipient typed in the add field is
 * saved with the form whether or not *Add* was pressed, and clearing a chip's
 * text removes it. `assets/js/admin.js` only adds the chip add/remove buttons'
 * behaviour, inline email validation and the save bar's unsaved-changes line.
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
 *   active: bool,
 *   tier_frequency: string,
 *   tier_retention: string,
 *   manage_plan_url: string,
 *   settings_fields_markup: string,
 *   exclusion_rules: list<string>,
 *   capture_components: array<string, array{label: string, checked: bool}>,
 *   exclusion_rules_readonly: bool,
 *   capture_components_readonly: bool,
 *   cloud_settings_url: string,
 *   sync_conflict: bool,
 *   settings_url: string,
 *   notification_recipients: list<string>,
 *   storage_threshold: string,
 *   storage_threshold_options: list<array{value: string, label: string}>,
 *   disconnect_nonce_field: string,
 * } $vm
 */
?>
<section class="brawnbase-screen brawnbase-settings<?php echo $vm['active'] ? ' is-active' : ''; ?>" data-brawnbase-screen="settings">

	<?php $brawnbase_new_tab = __( '(opens in a new tab)', 'brawnbase' ); ?>

	<div class="brawnbase-page-head">
		<div class="brawnbase-page-head-text">
			<h2 class="brawnbase-page-title"><?php esc_html_e( 'Settings', 'brawnbase' ); ?></h2>
			<p class="brawnbase-meta"><?php esc_html_e( 'How this site is backed up, what gets captured, and who hears about it.', 'brawnbase' ); ?></p>
		</div>
	</div>

	<?php if ( $vm['sync_conflict'] ) : ?>
		<?php // Rendered only after a real 409 (`docs/adr/0024` decision 5). What lost the race is the send, not the save: the site's own values are kept here and sent again at the next check-in (`Brawnbase_Settings_Sync::pending_push()`), so the banner says that. ?>
		<?php // `inline`: WordPress moves every other `.notice` to the top of the page, where this one would show on every tab. It is about this tab only. ?>
		<div class="notice notice-warning inline" role="status">
			<p>
				<strong><?php esc_html_e( 'The settings in Brawnbase changed while this site was sending yours.', 'brawnbase' ); ?></strong>
				<?php esc_html_e( 'Your changes are saved on this site and are sent again at the next check-in. The settings below that are edited in Brawnbase show their current values.', 'brawnbase' ); ?>
			</p>
		</div>
	<?php endif; ?>

	<div class="brawnbase-postbox brawnbase-settings-legend">
		<span class="brawnbase-settings-legend-label"><?php esc_html_e( 'Where each setting lives:', 'brawnbase' ); ?></span>
		<span class="brawnbase-settings-legend-item"><span class="brawnbase-owner-pill brawnbase-owner-cloud"><?php esc_html_e( 'Set by your plan', 'brawnbase' ); ?></span><span class="brawnbase-meta"><?php esc_html_e( 'change by switching plans', 'brawnbase' ); ?></span></span>
		<span class="brawnbase-settings-legend-item"><span class="brawnbase-owner-pill brawnbase-owner-brawnbase"><?php esc_html_e( 'Edit in Brawnbase', 'brawnbase' ); ?></span><span class="brawnbase-meta"><?php esc_html_e( 'set for this site in your dashboard', 'brawnbase' ); ?></span></span>
		<span class="brawnbase-settings-legend-item"><span class="brawnbase-owner-pill brawnbase-owner-site"><?php esc_html_e( 'Editable here', 'brawnbase' ); ?></span><span class="brawnbase-meta"><?php esc_html_e( 'saved on this page', 'brawnbase' ); ?></span></span>
	</div>

	<form class="brawnbase-settings-form" method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" data-brawnbase-settings-form>
		<?php echo wp_kses( $vm['settings_fields_markup'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>

		<div class="brawnbase-postbox">
			<div class="brawnbase-postbox-hndle">
				<h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-clock"></use></svg><?php esc_html_e( 'Backup schedule & retention', 'brawnbase' ); ?></h2>
				<span class="brawnbase-owner-pill brawnbase-owner-cloud"><?php esc_html_e( 'Set by your plan', 'brawnbase' ); ?></span>
			</div>
			<div class="brawnbase-settings-tiles">
				<div class="brawnbase-settings-tile">
					<div>
						<p class="brawnbase-settings-eyebrow"><?php esc_html_e( 'Frequency', 'brawnbase' ); ?></p>
						<p class="brawnbase-settings-value"><?php echo esc_html( $vm['tier_frequency'] ); ?></p>
					</div>
					<a class="brawnbase-link" href="<?php echo esc_url( $vm['manage_plan_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Change plan', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
				</div>
				<div class="brawnbase-settings-tile">
					<div>
						<p class="brawnbase-settings-eyebrow"><?php esc_html_e( 'Retention', 'brawnbase' ); ?></p>
						<p class="brawnbase-settings-value"><?php echo esc_html( $vm['tier_retention'] ); ?></p>
						<p class="brawnbase-meta"><?php esc_html_e( 'How far back you can restore', 'brawnbase' ); ?></p>
					</div>
					<a class="brawnbase-link" href="<?php echo esc_url( $vm['manage_plan_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Change plan', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
				</div>
			</div>
		</div>

		<div class="brawnbase-postbox">
			<div class="brawnbase-postbox-hndle">
				<h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-database"></use></svg><?php esc_html_e( 'What to capture', 'brawnbase' ); ?></h2>
				<?php if ( $vm['capture_components_readonly'] ) : ?>
					<span class="brawnbase-owner-pill brawnbase-owner-brawnbase"><?php esc_html_e( 'Edit in Brawnbase', 'brawnbase' ); ?></span>
				<?php else : ?>
					<span class="brawnbase-owner-pill brawnbase-owner-site"><?php esc_html_e( 'Editable here', 'brawnbase' ); ?></span>
				<?php endif; ?>
			</div>

			<div class="brawnbase-settings-row">
				<div class="brawnbase-settings-label">
					<h3 id="brawnbase-exclusions-label"><?php esc_html_e( 'Exclusion rules', 'brawnbase' ); ?></h3>
					<p class="brawnbase-meta"><?php esc_html_e( 'Files and folders left out of every backup.', 'brawnbase' ); ?></p>
				</div>
				<?php if ( $vm['exclusion_rules_readonly'] ) : ?>
					<?php // Read-only (`docs/adr/0024` decision 3): plain code chips with no inputs at all, since a disabled input reads as a control someone should be able to re-enable. The link names where it is edited. ?>
					<a class="brawnbase-link" href="<?php echo esc_url( $vm['cloud_settings_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Edit rules in Brawnbase', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
					<div class="brawnbase-settings-rules">
						<?php if ( array() === $vm['exclusion_rules'] ) : ?>
							<p class="brawnbase-meta"><?php esc_html_e( 'No exclusions: everything is captured.', 'brawnbase' ); ?></p>
						<?php else : ?>
							<p class="brawnbase-settings-eyebrow">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: how many exclusion rules there are. */
										_n( '%s rule', '%s rules', count( $vm['exclusion_rules'] ), 'brawnbase' ),
										number_format_i18n( count( $vm['exclusion_rules'] ) )
									)
								);
								?>
							</p>
							<ul aria-labelledby="brawnbase-exclusions-label">
								<?php foreach ( $vm['exclusion_rules'] as $brawnbase_rule ) : ?>
									<li><code><?php echo esc_html( $brawnbase_rule ); ?></code></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<div class="brawnbase-settings-full">
						<div class="brawnbase-chip-field" data-brawnbase-chip-field="exclusion_rules" data-brawnbase-placeholder="<?php esc_attr_e( 'wp-content/cache/*', 'brawnbase' ); ?>">
							<?php // A hidden empty entry guarantees `brawnbase_exclusion_rules` is present in $_POST even when every chip is removed — otherwise an unchecked/emptied array field is simply absent from $_POST, options.php never calls the sanitize callback, and the previously-saved value silently survives instead of being cleared. sanitize_exclusion_rules() already drops empty strings, so this is a no-op whenever real chips exist. ?>
							<input type="hidden" name="brawnbase_exclusion_rules[]" value="" />
							<?php foreach ( $vm['exclusion_rules'] as $brawnbase_rule ) : ?>
								<span class="brawnbase-chip">
									<input type="text" class="brawnbase-chip-input" name="brawnbase_exclusion_rules[]" value="<?php echo esc_attr( $brawnbase_rule ); ?>" size="<?php echo esc_attr( (string) strlen( $brawnbase_rule ) ); ?>" aria-label="<?php esc_attr_e( 'Exclusion rule', 'brawnbase' ); ?>" />
									<button type="button" class="brawnbase-chip-remove" aria-label="<?php /* translators: %s: an exclusion rule. */ echo esc_attr( sprintf( __( 'Remove %s', 'brawnbase' ), $brawnbase_rule ) ); ?>">&times;</button>
								</span>
							<?php endforeach; ?>
							<button type="button" class="brawnbase-chip-add"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-plus"></use></svg><?php esc_html_e( 'Add path', 'brawnbase' ); ?></button>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<div class="brawnbase-settings-row">
				<div class="brawnbase-settings-label">
					<h3 id="brawnbase-components-label"><?php esc_html_e( 'Included in full-site runs', 'brawnbase' ); ?></h3>
					<p class="brawnbase-meta"><?php esc_html_e( 'What each full-site backup copies.', 'brawnbase' ); ?></p>
				</div>
				<?php if ( $vm['capture_components_readonly'] ) : ?>
					<?php // Read-only, same reasoning as exclusion rules above. Included/excluded is stated in words rather than shown as a dead toggle. ?>
					<ul class="brawnbase-settings-components" aria-labelledby="brawnbase-components-label">
						<?php foreach ( $vm['capture_components'] as $brawnbase_component ) : ?>
							<li class="<?php echo $brawnbase_component['checked'] ? 'is-included' : 'is-excluded'; ?>">
								<svg class="brawnbase-icon" aria-hidden="true"><use href="<?php echo $brawnbase_component['checked'] ? '#brawnbase-icon-check' : '#brawnbase-icon-minus'; ?>"></use></svg>
								<span class="brawnbase-settings-component"><?php echo esc_html( $brawnbase_component['label'] ); ?></span>
								<span class="brawnbase-meta"><?php echo $brawnbase_component['checked'] ? esc_html__( 'Included', 'brawnbase' ) : esc_html__( 'Excluded', 'brawnbase' ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<div class="brawnbase-settings-components" role="group" aria-labelledby="brawnbase-components-label">
						<?php // See the exclusion-rules hidden input above for why this sentinel is required — otherwise unchecking every toggle drops the field from $_POST entirely and the prior value survives unchanged. ?>
						<input type="hidden" name="brawnbase_capture_components[]" value="" />
						<?php foreach ( $vm['capture_components'] as $brawnbase_key => $brawnbase_component ) : ?>
							<label class="brawnbase-toggle-item">
								<span class="brawnbase-switch">
									<input type="checkbox" name="brawnbase_capture_components[]" value="<?php echo esc_attr( $brawnbase_key ); ?>" <?php checked( $brawnbase_component['checked'] ); ?> />
									<span class="brawnbase-switch-track"></span><span class="brawnbase-switch-thumb"></span>
								</span>
								<?php echo esc_html( $brawnbase_component['label'] ); ?>
							</label>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>

		<div class="brawnbase-postbox">
			<div class="brawnbase-postbox-hndle">
				<h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-mail"></use></svg><?php esc_html_e( 'Notifications', 'brawnbase' ); ?></h2>
				<span class="brawnbase-owner-pill brawnbase-owner-site"><?php esc_html_e( 'Editable here', 'brawnbase' ); ?></span>
			</div>

			<div class="brawnbase-settings-row">
				<div class="brawnbase-settings-label">
					<h3><?php esc_html_e( 'Recipients', 'brawnbase' ); ?></h3>
					<p class="brawnbase-meta"><?php esc_html_e( 'Emailed, along with your Brawnbase account, when a backup fails or is incomplete.', 'brawnbase' ); ?></p>
				</div>
				<div class="brawnbase-settings-control">
					<div class="brawnbase-chip-field" data-brawnbase-chip-field="notification_recipients" data-brawnbase-chip-type="email">
						<?php // See the exclusion-rules hidden input above for why this sentinel is required. ?>
						<input type="hidden" name="brawnbase_notification_recipients[]" value="" />
						<?php foreach ( $vm['notification_recipients'] as $brawnbase_email ) : ?>
							<span class="brawnbase-chip">
								<input type="email" class="brawnbase-chip-input" name="brawnbase_notification_recipients[]" value="<?php echo esc_attr( $brawnbase_email ); ?>" size="<?php echo esc_attr( (string) strlen( $brawnbase_email ) ); ?>" aria-label="<?php esc_attr_e( 'Recipient email', 'brawnbase' ); ?>" />
								<button type="button" class="brawnbase-chip-remove" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: an email address. */ __( 'Remove %s', 'brawnbase' ), $brawnbase_email ) ); ?>">&times;</button>
							</span>
						<?php endforeach; ?>
						<div class="brawnbase-settings-add">
							<label class="screen-reader-text" for="brawnbase-add-recipient"><?php esc_html_e( 'Add a recipient email', 'brawnbase' ); ?></label>
							<input type="email" id="brawnbase-add-recipient" name="brawnbase_notification_recipients[]" value="" placeholder="<?php esc_attr_e( 'name@example.com', 'brawnbase' ); ?>" autocomplete="off" />
							<button type="button" class="button" data-brawnbase-add><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-plus"></use></svg><?php esc_html_e( 'Add', 'brawnbase' ); ?></button>
						</div>
					</div>
				</div>
			</div>

			<div class="brawnbase-settings-row">
				<div class="brawnbase-settings-label">
					<h3><?php esc_html_e( 'Storage warning', 'brawnbase' ); ?></h3>
					<p class="brawnbase-meta" id="brawnbase-threshold-help"><?php esc_html_e( 'From this point, the storage meter and the Backup/Restore page warn you.', 'brawnbase' ); ?></p>
				</div>
				<div class="brawnbase-settings-select">
					<label for="brawnbase-storage-threshold"><?php esc_html_e( 'Warn me', 'brawnbase' ); ?></label>
					<select id="brawnbase-storage-threshold" name="brawnbase_storage_threshold" aria-describedby="brawnbase-threshold-help">
						<?php foreach ( $vm['storage_threshold_options'] as $brawnbase_option ) : ?>
							<option value="<?php echo esc_attr( $brawnbase_option['value'] ); ?>" <?php selected( $vm['storage_threshold'], $brawnbase_option['value'] ); ?>><?php echo esc_html( $brawnbase_option['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
		</div>

		<div class="brawnbase-savebar">
			<?php // `hidden` until `admin.js` can tell: without it the line would claim "No unsaved changes" after an edit. ?>
			<p class="brawnbase-savebar-status" role="status" hidden data-brawnbase-clean="<?php esc_attr_e( 'No unsaved changes', 'brawnbase' ); ?>" data-brawnbase-dirty="<?php esc_attr_e( 'You have unsaved changes', 'brawnbase' ); ?>"></p>
			<div class="brawnbase-savebar-actions">
				<a class="button brawnbase-savebar-discard" href="<?php echo esc_url( $vm['settings_url'] ); ?>"><?php esc_html_e( 'Discard', 'brawnbase' ); ?></a>
				<?php submit_button( __( 'Save settings', 'brawnbase' ), 'primary', 'submit', false ); ?>
			</div>
		</div>
	</form>

	<div class="brawnbase-postbox brawnbase-settings-danger">
		<div class="brawnbase-postbox-hndle">
			<h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-link-off"></use></svg><?php esc_html_e( 'Connection', 'brawnbase' ); ?></h2>
			<span class="brawnbase-status-chip brawnbase-status-success brawnbase-postbox-aside"><?php esc_html_e( 'Connected', 'brawnbase' ); ?></span>
		</div>
		<div class="brawnbase-settings-row brawnbase-settings-row-center">
			<div class="brawnbase-settings-label">
				<h3><?php esc_html_e( 'Disconnect this site', 'brawnbase' ); ?></h3>
				<p class="brawnbase-meta"><?php esc_html_e( 'Unlinks this site from your Brawnbase workspace. You confirm before anything changes.', 'brawnbase' ); ?></p>
			</div>
			<?php Brawnbase_Settings_Page::render_template( 'partial-disconnect-form', array( 'disconnect_nonce_field' => $vm['disconnect_nonce_field'] ) ); ?>
		</div>
	</div>
</section>
