<?php
/**
 * One vulnerability on the Security tab, with what WordPress can do about it
 * from here (`plans/phase_105.md` `105.9cm`, approved 2026-12-09).
 *
 * An update is started only by the administrator's click below, and run by
 * WordPress's own updater; the backup the click starts comes first, and this
 * open tab sends the update once it has landed (`admin.js`,
 * `data-brawnbase-plugin-update`). Every other state names who can update the
 * plugin and where. `Brawnbase_Plugin_Update` decides the state.
 *
 * Core's own auto-update can also update it (`105.9cm2`): the row offers core's
 * per-plugin toggle, which `admin.js` posts as core's `toggle-auto-updates`,
 * and draws what core's updater did with the last backup before it.
 *
 * An update's outcome shows the cloud's pictures of the site's page from
 * before and after it (`105.9cm3`, `partial-update-pictures.php`).
 *
 * Expects `$vm`: `finding` (a row of `screen-security.php`'s `findings`) and
 * `links` (its `update_links`).
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in: one
 * of `screen-security.php`'s `findings` and its `update_links`, shaped there.
 *
 * @var array{finding: array<string, mixed>, links: array{action_url: string, action: string, nonce_field: string, backup_url: string, plugins_url: string, check_url: string}} $vm
 */

$brawnbase_finding = $vm['finding'];
$brawnbase_links   = $vm['links'];
$brawnbase_update  = $brawnbase_finding['update'];
$brawnbase_state   = $brawnbase_update['state'];
$brawnbase_new_tab = __( '(opens in a new tab)', 'brawnbase' );
$brawnbase_name    = $brawnbase_finding['component_label'];
$brawnbase_fixed   = $brawnbase_update['fixed_in'];
$brawnbase_target  = $brawnbase_update['target_version'];
$brawnbase_from    = $brawnbase_update['from_version'];
$brawnbase_restore = '' !== $brawnbase_update['backup_id'] ? $brawnbase_links['backup_url'] . '#brawnbase-backup-' . rawurlencode( $brawnbase_update['backup_id'] ) : $brawnbase_links['backup_url'];
// An auto-update waits for no backup: with none landed before it, the
// button opens the backups rather than naming one that does not exist.
$brawnbase_restore_label = '' === $brawnbase_update['backup_id'] && 'automatic' === $brawnbase_update['via'] ? __( 'Open backups', 'brawnbase' ) : __( 'Restore the backup from before this update', 'brawnbase' );
$brawnbase_auto          = $brawnbase_update['auto_update'];
$brawnbase_auto_rows     = array( 'offer', 'not_offered', 'incompatible', 'update_failed', 'backup_failed', 'put_back' );

// The row's heading and chip: the advisory, or the update in hand.
$brawnbase_title = $brawnbase_finding['title'];
$brawnbase_meta  = $brawnbase_name . ' · ' . $brawnbase_finding['installed_version'];
$brawnbase_chip  = array( 'brawnbase-severity-' . $brawnbase_finding['severity'], $brawnbase_finding['severity_label'] );

if ( 'awaiting_starter' === $brawnbase_state ) {
	$brawnbase_title = __( 'Another administrator started this update', 'brawnbase' );
	$brawnbase_meta  = $brawnbase_name . ' · ' . $brawnbase_from . ' → ' . $brawnbase_target;
} elseif ( 'backing_up' === $brawnbase_state ) {
	$brawnbase_title = __( 'Backing up before the update', 'brawnbase' );
	$brawnbase_meta  = $brawnbase_name . ' · ' . $brawnbase_from . ' → ' . $brawnbase_target;
} elseif ( 'updating' === $brawnbase_state ) {
	/* translators: %s: the version WordPress is updating the plugin to. */
	$brawnbase_title = sprintf( __( 'Updating to %s', 'brawnbase' ), $brawnbase_target );
	$brawnbase_meta  = $brawnbase_name . ' · ' . $brawnbase_from . ' → ' . $brawnbase_target;
} elseif ( 'updated' === $brawnbase_state ) {
	$brawnbase_title = 'automatic' === $brawnbase_update['via']
		/* translators: %s: the version WordPress's auto-update installed. */
		? sprintf( __( 'WordPress auto-updated it to %s', 'brawnbase' ), $brawnbase_target )
		/* translators: %s: the version the plugin was updated to. */
		: sprintf( __( 'Updated to %s', 'brawnbase' ), $brawnbase_target );
	$brawnbase_meta = $brawnbase_name . ' · ' . $brawnbase_from . ' → ' . $brawnbase_target . ' · ' . $brawnbase_update['at'];
	$brawnbase_chip = array( 'brawnbase-status-completed', __( 'Fixed', 'brawnbase' ) );
} elseif ( 'not_put_back' === $brawnbase_state ) {
	/* translators: %s: the version that failed. */
	$brawnbase_title = sprintf( __( '%s failed its check, and WordPress could not restore the old version', 'brawnbase' ), $brawnbase_target );
	$brawnbase_meta  = $brawnbase_name . ' · ' . $brawnbase_from . ' → ' . $brawnbase_target . ' · ' . $brawnbase_update['at'];
} elseif ( 'put_back' === $brawnbase_state ) {
	$brawnbase_titles = array(
		/* translators: %s: the version that failed. */
		'home_fatal'        => __( '%s caused a PHP fatal error on the home page', 'brawnbase' ),
		/* translators: %s: the version that failed. */
		'admin_fatal'       => __( '%s caused a PHP fatal error in wp-admin', 'brawnbase' ),
		/* translators: %s: the version that failed. */
		'home_http'         => __( 'With %s, the home page failed to load', 'brawnbase' ),
		/* translators: %s: the version that failed. */
		'admin_http'        => __( 'With %s, wp-admin failed to load', 'brawnbase' ),
		/* translators: %s: the version that failed. */
		'home_unreachable'  => __( 'With %s, the home page stopped answering WordPress’s check', 'brawnbase' ),
		/* translators: %s: the version that failed. */
		'admin_unreachable' => __( 'With %s, wp-admin stopped answering WordPress’s check', 'brawnbase' ),
		/* translators: %s: the version that could not be checked. */
		'unfinished'        => __( 'The check of %s did not finish', 'brawnbase' ),
	);
	/* translators: %s: the version that failed. */
	$brawnbase_title = sprintf( $brawnbase_titles[ $brawnbase_update['check'] ] ?? __( 'The update to %s failed', 'brawnbase' ), $brawnbase_target );
	/* translators: 1: the plugin's name, 2: the version WordPress restored. */
	$brawnbase_meta = sprintf( __( '%1$s · back on %2$s', 'brawnbase' ), $brawnbase_name, $brawnbase_from );
}

/* translators: %s: the first version with the fix. */
$brawnbase_fixed_words = sprintf( __( 'Fixed in %s.', 'brawnbase' ), $brawnbase_fixed );

// Why an update did not run, by the check that stopped it before it began.
$brawnbase_not_updated = array(
	'before_home_fatal'        => __( 'The home page already shows a PHP fatal error, so WordPress could not check the update and nothing was updated.', 'brawnbase' ),
	'before_admin_fatal'       => __( 'wp-admin already shows a PHP fatal error, so WordPress could not check the update and nothing was updated.', 'brawnbase' ),
	'before_home_http'         => __( 'The home page already fails to load, so WordPress could not check the update and nothing was updated.', 'brawnbase' ),
	'before_admin_http'        => __( 'wp-admin already fails to load, so WordPress could not check the update and nothing was updated.', 'brawnbase' ),
	'before_home_unreachable'  => __( 'WordPress could not load the home page from this server to check the update, so nothing was updated. You can update it on the Plugins screen, without the check.', 'brawnbase' ),
	'before_admin_unreachable' => __( 'WordPress could not load wp-admin from this server to check the update, so nothing was updated. You can update it on the Plugins screen, without the check.', 'brawnbase' ),
	'target_changed'           => __( 'WordPress.org now offers a different version from the one this update was started for, so nothing was updated.', 'brawnbase' ),
	'interrupted'              => __( 'The update stopped before it finished. The plugin is still on its old version, so nothing changed.', 'brawnbase' ),
	'file_mods_off'            => __( 'File changes were turned off on this site before the update could run, so nothing changed.', 'brawnbase' ),
);

// Why the backup before the update was not enough to update after it.
$brawnbase_backup_not_whole = array(
	'backup_no_site_files' => __( 'The backup before the update holds no copy of the site’s files, so nothing was updated.', 'brawnbase' ),
	'backup_incomplete'    => __( 'The backup before the update missed part of the site, so nothing was updated.', 'brawnbase' ),
);
$brawnbase_error_id         = 'brawnbase-update-error-' . sanitize_html_class( $brawnbase_finding['component_slug'] );

// The row Brawnbase's dashboard links to: the one carrying the plugin's update,
// or what is left of it when an update left no plugin (`not_put_back`).
$brawnbase_anchor = ( '' !== $brawnbase_update['plugin_file'] || 'not_put_back' === $brawnbase_state ) && 'covered' !== $brawnbase_state && '' !== $brawnbase_finding['component_slug'] ? 'brawnbase-plugin-' . $brawnbase_finding['component_slug'] : '';
?>
<div class="brawnbase-finding-row"<?php echo '' !== $brawnbase_anchor ? ' id="' . esc_attr( $brawnbase_anchor ) . '"' : ''; ?><?php echo 'updating' === $brawnbase_state ? ' data-brawnbase-plugin-update="' . esc_attr( $brawnbase_update['plugin_file'] ) . '"' : ''; ?><?php echo 'backing_up' === $brawnbase_state || ( 'awaiting_starter' === $brawnbase_state && ! empty( $brawnbase_update['backup_running'] ) ) ? ' data-brawnbase-backup-running' : ''; ?>>
	<span class="brawnbase-status-chip <?php echo esc_attr( $brawnbase_chip[0] ); ?>"><?php echo esc_html( $brawnbase_chip[1] ); ?></span>
	<div class="brawnbase-finding-body">
		<p class="brawnbase-finding-title">
			<?php if ( in_array( $brawnbase_state, array( 'backing_up', 'updating' ), true ) ) : ?>
				<svg class="brawnbase-icon brawnbase-spin" aria-hidden="true"><use href="#brawnbase-icon-loader"></use></svg>
			<?php endif; ?>
			<?php echo esc_html( $brawnbase_title ); ?>
		</p>
		<p class="brawnbase-finding-meta"><?php echo esc_html( $brawnbase_meta ); ?></p>

		<?php if ( 'offer' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php
				echo esc_html( $brawnbase_fixed_words );

				if ( $brawnbase_target !== $brawnbase_fixed ) {
					/* translators: %s: the newest version on WordPress.org. */
					echo ' ' . esc_html( sprintf( __( 'WordPress.org’s newest is %s.', 'brawnbase' ), $brawnbase_target ) );
				}

				if ( '' !== $brawnbase_update['last_backup'] ) {
					/* translators: %s: when the last backup ran, e.g. "Today, 5:00 PM". */
					echo ' ' . esc_html( sprintf( __( 'Last backup: %s.', 'brawnbase' ), $brawnbase_update['last_backup'] ) );
				}
				?>
			</p>
			<p class="brawnbase-finding-fix brawnbase-meta"><?php esc_html_e( 'Brawnbase backs up the whole site first. Then WordPress updates the plugin and checks that the home page and wp-admin still load; if either fails, WordPress restores this version.', 'brawnbase' ); ?></p>
		<?php elseif ( 'covered' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix"><?php echo esc_html( $brawnbase_fixed_words . ' ' . __( 'This plugin’s update is on its row above.', 'brawnbase' ) ); ?></p>
		<?php elseif ( 'awaiting_starter' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix"><?php esc_html_e( 'It starts in their tab once the backup is safe. Until then, nothing changes on your site. If they have closed their tab, update from this one instead.', 'brawnbase' ); ?></p>
		<?php elseif ( 'backing_up' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix"><?php esc_html_e( 'Keep this tab open: the update starts here once the backup is safe. If you close it, the update waits until you come back to this tab, and nothing changes on your site.', 'brawnbase' ); ?></p>
		<?php elseif ( 'updating' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix" data-brawnbase-plugin-update-status role="status"><?php esc_html_e( 'The backup is safe. WordPress is updating the plugin, then checking that the home page and wp-admin load. Keep this tab open; it takes a minute or two.', 'brawnbase' ); ?></p>
		<?php elseif ( 'updated' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php
				if ( 'home_checked' === $brawnbase_update['check'] ) {
					esc_html_e( 'WordPress’s own check found no PHP fatal error on the home page. It checks no other page, and a cached copy of the home page can pass it, so open the site and wp-admin to check them too.', 'brawnbase' );
				} elseif ( 'inactive' === $brawnbase_update['check'] ) {
					esc_html_e( 'The plugin is not active, so the update could not affect the home page or wp-admin, and WordPress did not need to check them.', 'brawnbase' );
				} elseif ( 'unchecked' === $brawnbase_update['check'] && 'automatic' === $brawnbase_update['via'] ) {
					esc_html_e( 'The server stopped WordPress’s auto-update before it could check the home page. Open the site and wp-admin to check them.', 'brawnbase' );
				} elseif ( 'unchecked' === $brawnbase_update['check'] ) {
					esc_html_e( 'The server stopped the request before WordPress could check that the home page and wp-admin load. Open both to check them.', 'brawnbase' );
				} else {
					esc_html_e( 'The home page and wp-admin loaded with no PHP errors.', 'brawnbase' );
				}
				?>
			</p>
		<?php elseif ( 'not_put_back' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php
				if ( '' === $brawnbase_update['backup_id'] && 'automatic' === $brawnbase_update['via'] ) {
					esc_html_e( 'No backup finished before this auto-update. Restore the latest backup that holds the site as it was: the site may not load until you do.', 'brawnbase' );
				} else {
					esc_html_e( 'Restore the backup from before this update now: the site may not load until you do.', 'brawnbase' );
				}
				?>
			</p>
			<?php if ( '' !== $brawnbase_update['error'] ) : ?>
				<details class="brawnbase-update-error">
					<summary><?php esc_html_e( 'See the error', 'brawnbase' ); ?></summary>
					<pre id="<?php echo esc_attr( $brawnbase_error_id ); ?>"><?php echo esc_html( $brawnbase_update['error'] ); ?></pre>
				</details>
			<?php endif; ?>
		<?php elseif ( 'update_failed' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php
				if ( isset( $brawnbase_not_updated[ $brawnbase_update['check'] ] ) ) {
					echo esc_html( $brawnbase_not_updated[ $brawnbase_update['check'] ] );
				} else {
					echo esc_html(
						'' !== $brawnbase_update['error']
							/* translators: %s: WordPress's reason, in its own words. */
							? sprintf( __( 'WordPress did not update the plugin, so nothing changed: %s', 'brawnbase' ), $brawnbase_update['error'] )
							: __( 'WordPress did not update the plugin, so nothing changed.', 'brawnbase' )
					);
				}

				if ( str_ends_with( $brawnbase_update['check'], '_unreachable' ) ) {
					echo ' <a href="' . esc_url( $brawnbase_links['plugins_url'] ) . '">' . esc_html__( 'Open Plugins', 'brawnbase' ) . '</a>';
				}
				?>
			</p>
			<?php if ( isset( $brawnbase_not_updated[ $brawnbase_update['check'] ] ) && '' !== $brawnbase_update['error'] ) : ?>
				<details class="brawnbase-update-error">
					<summary><?php esc_html_e( 'See the error', 'brawnbase' ); ?></summary>
					<pre id="<?php echo esc_attr( $brawnbase_error_id ); ?>"><?php echo esc_html( $brawnbase_update['error'] ); ?></pre>
				</details>
			<?php endif; ?>
		<?php elseif ( 'put_back' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php
				/* translators: %s: the version WordPress restored. */
				echo esc_html( sprintf( __( 'WordPress restored %s. The vulnerability is still open.', 'brawnbase' ), $brawnbase_from ) );
				?>
			</p>
			<p class="brawnbase-finding-fix brawnbase-meta"><?php esc_html_e( 'The full restore also restores the database, for an update that changed it before failing.', 'brawnbase' ); ?></p>
			<?php if ( '' !== $brawnbase_update['error'] ) : ?>
				<details class="brawnbase-update-error">
					<summary><?php esc_html_e( 'See the error', 'brawnbase' ); ?></summary>
					<pre id="<?php echo esc_attr( $brawnbase_error_id ); ?>"><?php echo esc_html( $brawnbase_update['error'] ); ?></pre>
				</details>
			<?php endif; ?>
		<?php elseif ( 'backup_failed' === $brawnbase_state && isset( $brawnbase_backup_not_whole[ $brawnbase_update['check'] ] ) ) : ?>
			<p class="brawnbase-finding-fix"><?php echo esc_html( $brawnbase_backup_not_whole[ $brawnbase_update['check'] ] ); ?></p>
			<?php if ( '' !== $brawnbase_update['error'] ) : ?>
				<details class="brawnbase-update-error">
					<summary><?php esc_html_e( 'See why', 'brawnbase' ); ?></summary>
					<pre id="<?php echo esc_attr( $brawnbase_error_id ); ?>"><?php echo esc_html( $brawnbase_update['error'] ); ?></pre>
				</details>
			<?php endif; ?>
		<?php elseif ( 'backup_failed' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php
				echo esc_html(
					'' !== $brawnbase_update['error']
						/* translators: %s: the Brawnbase cloud's reason, in its own words. */
						? sprintf( __( 'The backup before the update failed, so nothing was updated: %s', 'brawnbase' ), $brawnbase_update['error'] )
						: __( 'The backup before the update failed, so nothing was updated.', 'brawnbase' )
				);
				?>
			</p>
		<?php elseif ( 'not_offered' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php echo esc_html( $brawnbase_fixed_words . ' ' . __( 'WordPress has not offered this version for this site yet.', 'brawnbase' ) ); ?>
				<a href="<?php echo esc_url( $brawnbase_links['check_url'] ); ?>"><?php esc_html_e( 'Check again', 'brawnbase' ); ?></a>
			</p>
		<?php elseif ( 'incompatible' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php
				/* translators: 1: the first version with the fix, 2: WordPress.org's newest version, 3: what it needs, e.g. "PHP 8.3". */
				echo esc_html( sprintf( __( 'Fixed in %1$s, but version %2$s needs %3$s, which this site does not run yet.', 'brawnbase' ), $brawnbase_fixed, $brawnbase_target, $brawnbase_update['requires'] ) );
				?>
			</p>
		<?php elseif ( 'vendor' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix">
				<?php echo esc_html( $brawnbase_fixed_words . ' ' . __( 'This plugin updates from its vendor, not WordPress.org, so update it on the Plugins screen.', 'brawnbase' ) ); ?>
				<a href="<?php echo esc_url( $brawnbase_links['plugins_url'] ); ?>"><?php esc_html_e( 'Open Plugins', 'brawnbase' ); ?></a>
			</p>
		<?php elseif ( 'no_rights' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix"><?php echo esc_html( $brawnbase_fixed_words . ' ' . __( 'Ask someone who can update plugins on this site to update it.', 'brawnbase' ) ); ?></p>
		<?php elseif ( 'file_mods_off' === $brawnbase_state ) : ?>
			<p class="brawnbase-finding-fix"><?php echo esc_html( $brawnbase_fixed_words . ' ' . __( 'This site turns off plugin updates in wp-admin (DISALLOW_FILE_MODS), so update it where your host or developer deploys code.', 'brawnbase' ) ); ?></p>
		<?php else : ?>
			<p class="brawnbase-finding-fix">
				<?php
				echo esc_html(
					'' !== $brawnbase_fixed
						/* translators: %s: the version to upgrade to. */
						? sprintf( __( 'Fix available — upgrade to %s', 'brawnbase' ), $brawnbase_fixed )
						: __( 'No fixed version published yet', 'brawnbase' )
				);
				?>
			</p>
		<?php endif; ?>

		<?php
		if ( null !== $brawnbase_update['pictures'] ) {
			Brawnbase_Settings_Page::render_template(
				'partial-update-pictures',
				array(
					'report_id' => $brawnbase_update['report_id'],
					'pictures'  => $brawnbase_update['pictures'],
				)
			);
		}
		?>

		<?php if ( 'none' !== $brawnbase_auto['toggle'] && in_array( $brawnbase_state, $brawnbase_auto_rows, true ) ) : ?>
			<p class="brawnbase-finding-fix brawnbase-meta brawnbase-auto-update">
				<?php if ( 'forced_on' === $brawnbase_auto['toggle'] ) : ?>
					<?php esc_html_e( 'This site’s code turns on WordPress’s auto-updates for this plugin: WordPress updates it by itself (it checks twice a day), and Brawnbase backs up the whole site as soon as it learns a release fixes a known vulnerability.', 'brawnbase' ); ?>
				<?php elseif ( 'forced_off' === $brawnbase_auto['toggle'] ) : ?>
					<?php esc_html_e( 'This site’s code turns off WordPress’s auto-updates for this plugin.', 'brawnbase' ); ?>
				<?php else : ?>
					<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_auto['url'] ); ?>" data-brawnbase-auto-update="<?php echo esc_attr( $brawnbase_update['plugin_file'] ); ?>" data-wp-action="<?php echo 'on' === $brawnbase_auto['toggle'] ? 'disable' : 'enable'; ?>"><?php echo 'on' === $brawnbase_auto['toggle'] ? esc_html__( 'Turn off auto-updates', 'brawnbase' ) : esc_html__( 'Turn on auto-updates', 'brawnbase' ); ?></a>
					<?php esc_html_e( 'With WordPress’s auto-updates on, WordPress updates this plugin by itself (it checks twice a day), and Brawnbase backs up the whole site as soon as it learns a release fixes a known vulnerability.', 'brawnbase' ); ?>
					<span class="brawnbase-auto-update-status" data-brawnbase-auto-update-status role="status"></span>
				<?php endif; ?>
			</p>
		<?php endif; ?>

		<?php if ( array() !== $brawnbase_finding['reference_links'] || array() !== $brawnbase_finding['cve_ids'] ) : ?>
			<p class="brawnbase-finding-refs">
				<?php foreach ( $brawnbase_finding['cve_ids'] as $brawnbase_cve_id ) : ?>
					<span class="brawnbase-finding-cve"><?php echo esc_html( $brawnbase_cve_id ); ?></span>
				<?php endforeach; ?>
				<?php foreach ( $brawnbase_finding['reference_links'] as $brawnbase_reference_link ) : ?>
					<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_reference_link['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $brawnbase_reference_link['label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
				<?php endforeach; ?>
			</p>
		<?php endif; ?>
	</div>

	<?php if ( in_array( $brawnbase_state, array( 'offer', 'backup_failed', 'update_failed' ), true ) || ( 'awaiting_starter' === $brawnbase_state && current_user_can( 'update_plugins' ) ) ) : ?>
		<form class="brawnbase-actions" method="post" action="<?php echo esc_url( $brawnbase_links['action_url'] ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $brawnbase_links['action'] ); ?>">
			<input type="hidden" name="plugin" value="<?php echo esc_attr( $brawnbase_update['plugin_file'] ); ?>">
			<?php echo wp_kses( $brawnbase_links['nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
			<button type="submit" class="button <?php echo 'offer' === $brawnbase_state ? 'button-primary' : ''; ?>">
				<?php
				echo esc_html(
					'offer' === $brawnbase_state
						/* translators: %s: the version WordPress will install. */
						? sprintf( __( 'Back up and update to %s', 'brawnbase' ), $brawnbase_target )
						: ( 'awaiting_starter' === $brawnbase_state ? __( 'Update from this tab instead', 'brawnbase' ) : __( 'Try again', 'brawnbase' ) )
				);
				?>
			</button>
		</form>
	<?php elseif ( in_array( $brawnbase_state, array( 'updated', 'put_back', 'not_put_back' ), true ) ) : ?>
		<div class="brawnbase-actions">
			<a class="button<?php echo 'updated' !== $brawnbase_state ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $brawnbase_restore ); ?>"><?php echo esc_html( $brawnbase_restore_label ); ?></a>
		</div>
	<?php endif; ?>
</div>
