<?php
/**
 * Backup & restore screen: the status card with its stats strip, the
 * backup history (its filter, each row's actions, *Show all* and the
 * details panel), the last full-site restore beside migration, and what's
 * captured (the portability report). `plans/phase_113.md` `113.1` built it
 * to the owner's canvas, on `plans/phase_12.md` `12.10a`'s restyle onto
 * `docs/adr/0088`.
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
 *   hero_state: 'ok'|'warn'|'partial'|'unprotected'|'running'|'restoring',
 *   progress: array{steps: list<array{label: string, detail: string, state: string}>, elapsed: string, leave: string, unreachable: string}|null,
 *   last_backup_label: string,
 *   last_backup_size: string,
 *   last_failure_label: string,
 *   support_url: string,
 *   last_incomplete_label: string,
 *   last_incomplete_missing: string,
 *   partial_words: string,
 *   run_nonce_field: string,
 *   nothing_to_restore: bool,
 *   storage_used_figure: string,
 *   storage_of_label: string,
 *   storage_pct: int,
 *   tier_frequency: string,
 *   tier_retention: string,
 *   portability_stats: list<array{label: string, count: int}>,
 *   portability_gaps: list<array{subject: string, reason: string, notCaptured?: bool}>,
 *   portability_gaps_summary: string,
 *   backups: list<array{keep_offered: bool, made_words: string, keep_no_files: bool, replaces_words: string, id: string, date_label: string, type_label: string, chain_label: string, chain: string, files_url: string, kept: bool, lock_url: string, size_label: string, status: string, status_label: string, reasons: list<string>, reason_short: string, restore_note: string, finished: bool, has_report: bool, has_full_site_archive: bool, download_nonce_field: string, full_site_restore_nonce_field: string, vulnerability_warning: string, files_unconfirmed: bool}>,
 *   backups_total: int,
 *   backups_showing_all: bool,
 *   can_keep_backups: bool,
 *   show_all_url: string,
 *   last_backup_chain: string,
 *   all_rows_healthy: bool,
 *   last_restore: array{label: string, time: string, state: 'running'|'completed'|'failed'}|null,
 *   storage_near_limit: bool,
 *   deletion_url: string,
 *   full_site_restore_nonce_field: string,
 *   migrate_note: string,
 *   last_full_site_restore_result: array{success: bool, message: string, completed_label: string, signed_out: bool, kept: array{kept: list<string>, from_backup: list<string>, dropped: list<array{login: string, email: string, roles: string}>, set_aside: string, orphans: list<string>}|null, replaced: array{title: string, tables: list<string>}|null, files: array{loads: list<string>, restored: list<string>, replaced: list<string>, set_aside: list<string>, refused: list<string>, kept: list<string>, added: list<string>, left: list<string>, plugins_url: string, themes_url: string, backup_files_url: string}|null, divi_cache: string|null, kept_version: string}|null,
 *   leftover_copies: list<array{path: string, key: string, removing: bool, failed: bool}>,
 *   leftover_nonce_field: string,
 *   paused: array<string, mixed>|null,
 *   restore_dialog: array{flagged: bool, kept_now: list<string>, unknown_tables: list<string>, security_url: string, nonce_field: string, site_closes: string}|null,
 *   restore_kept: array{lead: string, paths: list<string>, patterns: string, words: string, hash: string},
 *   files_warning: array{title: string, body: string},
 *   unverified_restore: array{backup_id: string, keep_activity: bool, migration: bool, verified: bool, source_address: string, target: string, source: string, captured_label: string, nonce_field: string}|null,
 *   hero_restore: array<string, mixed>|null,
 * } $vm
 */

$brawnbase_hero_icon = array(
	'unprotected' => 'shield-alert',
	'partial'     => 'shield-alert',
	'running'     => 'loader',
	'restoring'   => 'loader',
	'warn'        => 'shield-alert',
	'ok'          => 'shield-check',
)[ $vm['hero_state'] ];

$brawnbase_status_icons = array(
	'completed'          => 'check-circle',
	'completed_over_cap' => 'info',
	'incomplete'         => 'alert',
	'failed'             => 'x-circle',
	'running'            => 'loader',
);

$brawnbase_working    = in_array( $vm['hero_state'], array( 'running', 'restoring' ), true );
$brawnbase_new_tab    = __( '(opens in a new tab)', 'brawnbase' );
$brawnbase_shown_rows = count( $vm['backups'] );
?>
<?php // `data-brawnbase-backup-running` starts `admin.js`'s polling, which must run while the paused card hides the hero too; a full-site restore polls the same way (`105.9p`). ?>
<section class="brawnbase-screen<?php echo $vm['active'] ? ' is-active' : ''; ?>" data-brawnbase-screen="backup"<?php echo $brawnbase_working ? ' data-brawnbase-backup-running' : ''; ?>>

	<p class="screen-reader-text" aria-live="polite" data-brawnbase-work-announce></p>

	<?php if ( null !== $vm['paused'] ) : ?>
		<?php Brawnbase_Settings_Page::render_template( 'partial-paused-card', $vm['paused'] ); ?>
	<?php else : ?>
	<div class="brawnbase-overview">
	<div class="brawnbase-hero brawnbase-hero-<?php echo esc_attr( $vm['hero_state'] ); ?>">
		<div class="brawnbase-hero-icon" aria-hidden="true">
			<svg class="brawnbase-icon<?php echo $brawnbase_working ? ' brawnbase-spin' : ''; ?>"><use href="#brawnbase-icon-<?php echo esc_attr( $brawnbase_hero_icon ); ?>"></use></svg>
		</div>
		<div class="brawnbase-hero-body">
			<?php if ( 'restoring' === $vm['hero_state'] ) : ?>
				<h2><?php esc_html_e( 'Restoring your site…', 'brawnbase' ); ?></h2>
				<?php // `105.9q`: the steps, which the poll draws again (`data-brawnbase-work-progress`); a screen reader hears only a change of step (`data-brawnbase-work-announce`), never the clock. ?>
				<div class="brawnbase-work-progress" data-brawnbase-work-progress>
					<?php if ( null !== $vm['progress'] ) : ?>
						<?php Brawnbase_Settings_Page::render_template( 'partial-work-progress', $vm['progress'] ); ?>
					<?php endif; ?>
				</div>
			<?php elseif ( 'running' === $vm['hero_state'] ) : ?>
				<h2><?php esc_html_e( 'Backing up…', 'brawnbase' ); ?></h2>
				<div class="brawnbase-work-progress" data-brawnbase-work-progress>
					<?php if ( null !== $vm['progress'] ) : ?>
						<?php Brawnbase_Settings_Page::render_template( 'partial-work-progress', $vm['progress'] ); ?>
					<?php endif; ?>
				</div>
			<?php elseif ( 'unprotected' === $vm['hero_state'] ) : ?>
				<h2><?php esc_html_e( 'Not protected yet', 'brawnbase' ); ?></h2>
				<p><?php echo esc_html( '' !== $vm['partial_words'] ? $vm['partial_words'] : __( 'No backup has completed yet, so there is nothing to restore.', 'brawnbase' ) ); ?></p>
			<?php elseif ( 'partial' === $vm['hero_state'] ) : ?>
				<h2><?php esc_html_e( 'Partly protected', 'brawnbase' ); ?></h2>
				<p><?php echo esc_html( $vm['partial_words'] ); ?></p>
			<?php else : ?>
				<h2 class="brawnbase-hero-title">
					<span><?php esc_html_e( 'Your site is protected', 'brawnbase' ); ?></span>
					<?php // Only what the listed runs show: none of them failed or is missing a part. ?>
					<?php if ( 'ok' === $vm['hero_state'] && $vm['all_rows_healthy'] ) : ?>
						<span class="brawnbase-status-chip brawnbase-status-completed"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-check"></use></svg><?php esc_html_e( 'Recent backups healthy', 'brawnbase' ); ?></span>
					<?php endif; ?>
				</h2>
				<p>
				<?php
				echo esc_html(
					'' !== $vm['last_backup_chain']
						? sprintf(
							/* translators: 1: human-readable date label, 2: "Full" or "Incremental", 3: backup size in human-readable form. */
							__( 'Last complete backup %1$s · %2$s · %3$s', 'brawnbase' ),
							$vm['last_backup_label'],
							$vm['last_backup_chain'],
							$vm['last_backup_size']
						)
						: sprintf(
							/* translators: 1: human-readable date label, 2: backup size in human-readable form. */
							__( 'Last complete backup %1$s · %2$s', 'brawnbase' ),
							$vm['last_backup_label'],
							$vm['last_backup_size']
						)
				);
				?>
				</p>
				<?php if ( $vm['nothing_to_restore'] ) : ?>
					<p><?php esc_html_e( 'It has no copy of your database or files, so it cannot be restored. Choose what to back up on the Settings tab.', 'brawnbase' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<?php // A failed attempt is named whatever the site holds, as the dashboard's hero does (`87.2g`); only a site with a complete backup is told it can still restore one. ?>
			<?php if ( in_array( $vm['hero_state'], array( 'warn', 'unprotected', 'partial' ), true ) && '' !== $vm['last_failure_label'] ) : ?>
				<p class="brawnbase-hero-warning">
					<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
					<span>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: human-readable date label of the failed attempt. */
							__( 'The last attempt failed (%s).', 'brawnbase' ),
							$vm['last_failure_label']
						)
					);
					if ( 'warn' === $vm['hero_state'] ) {
						echo ' ' . esc_html__( 'Your most recent successful backup is still available to restore.', 'brawnbase' );
					}
					?>
					<?php if ( '' !== $vm['support_url'] ) : ?>
						<?php $brawnbase_support_url = $vm['support_url']; ?>
						<?php require BRAWNBASE_DIR . 'templates/partial-support-link.php'; ?>
					<?php endif; ?>
					</span>
				</p>
			<?php endif; ?>
			<?php if ( in_array( $vm['hero_state'], array( 'warn', 'unprotected', 'partial' ), true ) && '' !== $vm['last_incomplete_label'] ) : ?>
				<p class="brawnbase-hero-warning">
					<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
					<span>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: what the backup is missing, e.g. "its database", 2: human-readable date label of that backup. */
							__( 'The last backup is missing %1$s (%2$s).', 'brawnbase' ),
							$vm['last_incomplete_missing'],
							$vm['last_incomplete_label']
						)
					);
					if ( 'warn' === $vm['hero_state'] ) {
						echo ' ' . esc_html__( 'Your most recent complete backup is still available to restore.', 'brawnbase' );
					}
					?>
					</span>
				</p>
			<?php endif; ?>
		</div>
		<div class="brawnbase-actions">
			<?php if ( null !== $vm['hero_restore'] ) : ?>
				<?php
				Brawnbase_Settings_Page::render_template(
					'partial-full-site-restore-form',
					array(
						'backup'        => $vm['hero_restore'],
						'restore_kept'  => $vm['restore_kept'],
						'files_warning' => $vm['files_warning'],
						'working'       => $brawnbase_working,
						'placement'     => 'hero',
					)
				);
				?>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php echo wp_kses( $vm['run_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
				<input type="hidden" name="action" value="brawnbase_run" />
				<?php // A backup yields to a restore (`docs/adr/0023` §B rule 1), so it is off while one runs too. ?>
				<button type="submit" class="button button-primary"<?php disabled( $brawnbase_working ); ?>><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-archive"></use></svg><?php esc_html_e( 'Back up now', 'brawnbase' ); ?></button>
			</form>
		</div>
	</div>
		<?php // The canvas's strip: what the plan does, and what this site has used and done. ?>
	<dl class="brawnbase-stats">
		<div class="brawnbase-stat">
			<dt><?php esc_html_e( 'Schedule', 'brawnbase' ); ?></dt>
			<dd class="brawnbase-stat-value"><?php echo esc_html( $vm['tier_frequency'] ); ?></dd>
			<dd class="brawnbase-meta"><?php esc_html_e( 'Automatic, plus manual anytime', 'brawnbase' ); ?></dd>
		</div>
		<div class="brawnbase-stat">
			<dt><?php esc_html_e( 'Retention', 'brawnbase' ); ?></dt>
			<dd class="brawnbase-stat-value"><?php echo esc_html( $vm['tier_retention'] ); ?></dd>
			<dd class="brawnbase-meta">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: how many backups the site has, failed ones included. */
					_n( '%s backup on record', '%s backups on record', $vm['backups_total'], 'brawnbase' ),
					number_format_i18n( $vm['backups_total'] )
				)
			);
			?>
			</dd>
		</div>
		<div class="brawnbase-stat">
			<dt><?php esc_html_e( 'Storage', 'brawnbase' ); ?></dt>
			<dd class="brawnbase-stat-value"><?php echo esc_html( $vm['storage_used_figure'] ); ?></dd>
			<dd class="brawnbase-meta"><?php echo esc_html( $vm['storage_of_label'] ); ?></dd>
			<?php if ( $vm['storage_near_limit'] ) : ?>
				<dd class="brawnbase-stat-warning">
					<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
					<span>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: the percentage of storage used. */
							__( '%d%% used: close to your limit.', 'brawnbase' ),
							$vm['storage_pct']
						)
					);
					?>
					</span>
				</dd>
			<?php endif; ?>
		</div>
		<div class="brawnbase-stat">
			<dt><?php esc_html_e( 'Last restore', 'brawnbase' ); ?></dt>
			<?php if ( null === $vm['last_restore'] ) : ?>
				<dd class="brawnbase-stat-value"><?php esc_html_e( 'None yet', 'brawnbase' ); ?></dd>
				<dd class="brawnbase-meta"><?php esc_html_e( 'Restore is never gated, on any plan', 'brawnbase' ); ?></dd>
			<?php else : ?>
				<dd class="brawnbase-stat-value"><?php echo esc_html( $vm['last_restore']['label'] ); ?></dd>
				<?php
				$brawnbase_restore_outcome = array(
					'running'   => array( 'running', __( 'Started', 'brawnbase' ) ),
					'completed' => array( 'ok', __( 'Completed', 'brawnbase' ) ),
					'failed'    => array( 'failed', __( 'Did not finish', 'brawnbase' ) ),
				)[ $vm['last_restore']['state'] ];
				?>
				<dd class="brawnbase-stat-outcome brawnbase-stat-outcome-<?php echo esc_attr( $brawnbase_restore_outcome[0] ); ?>"><?php echo esc_html( $brawnbase_restore_outcome[1] ); ?><?php echo '' !== $vm['last_restore']['time'] ? '<span class="brawnbase-stat-time"> · ' . esc_html( $vm['last_restore']['time'] ) . '</span>' : ''; ?></dd>
			<?php endif; ?>
		</div>
	</dl>
	</div>
	<?php endif; ?>

	<?php // `plans/phase_112.md` `112.1` (audit F5): an archive this site has no record of is restored only after this confirmation, never refused, never applied silently. ?>
	<?php if ( null !== $vm['unverified_restore'] ) : ?>
		<?php $brawnbase_unverified = $vm['unverified_restore']; ?>
		<div class="brawnbase-postbox brawnbase-unverified-restore" data-brawnbase-unverified-restore="1">
			<?php // `plans/phase_105.md` `105.10`, R1: a restore that moves the site's address is confirmed too, naming both addresses, even for a backup this site recorded. ?>
			<div class="brawnbase-postbox-hndle"><h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-shield-alert"></use></svg><?php echo esc_html( $brawnbase_unverified['verified'] ? __( 'This restore changes your site\'s address', 'brawnbase' ) : __( 'This backup was not verified by this site', 'brawnbase' ) ); ?></h2></div>
			<div class="brawnbase-postbox-inside">
				<?php if ( ! $brawnbase_unverified['verified'] ) : ?>
				<p><?php esc_html_e( 'This site keeps a record of every backup it uploads, and has none for this one: it was taken before the site kept a record, or it comes from another site. Restore it only if you know where it came from.', 'brawnbase' ); ?></p>
				<?php endif; ?>
				<?php if ( $brawnbase_unverified['migration'] ) : ?>
				<p><?php esc_html_e( 'This backup was taken at another address. Restoring it replaces that address with this site\'s own everywhere in the backup\'s database. Continue only if you moved the site from that address.', 'brawnbase' ); ?></p>
				<?php endif; ?>
				<dl class="brawnbase-unverified-facts">
					<dt><?php esc_html_e( 'From', 'brawnbase' ); ?></dt>
					<dd><?php echo esc_html( $brawnbase_unverified['source'] ); ?></dd>
					<?php if ( $brawnbase_unverified['migration'] ) : ?>
					<dt><?php esc_html_e( 'To', 'brawnbase' ); ?></dt>
					<dd><?php echo esc_html( $brawnbase_unverified['target'] ); ?></dd>
					<?php endif; ?>
					<dt><?php esc_html_e( 'Taken', 'brawnbase' ); ?></dt>
					<dd><?php echo esc_html( $brawnbase_unverified['captured_label'] ); ?></dd>
				</dl>
				<?php require BRAWNBASE_DIR . 'templates/partial-restore-kept.php'; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php echo wp_kses( $brawnbase_unverified['nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
					<input type="hidden" name="action" value="brawnbase_full_site_restore" />
					<input type="hidden" name="backup_id" value="<?php echo esc_attr( $brawnbase_unverified['backup_id'] ); ?>" />
					<input type="hidden" name="kept_rules" value="<?php echo esc_attr( $vm['restore_kept']['hash'] ); ?>" />
					<?php if ( $brawnbase_unverified['migration'] ) : ?>
						<input type="hidden" name="confirmed_source" value="<?php echo esc_attr( $brawnbase_unverified['source_address'] ); ?>" />
					<?php endif; ?>
					<?php if ( ! $brawnbase_unverified['verified'] ) : ?>
						<input type="hidden" name="confirmed_unverified" value="1" />
					<?php endif; ?>
					<?php if ( $brawnbase_unverified['keep_activity'] ) : ?>
						<input type="hidden" name="restore_mode" value="keep" />
					<?php endif; ?>
					<p>
						<label>
							<input type="checkbox" name="accept_unverified" value="1" required />
							<?php echo esc_html( $brawnbase_unverified['verified'] ? __( 'I moved this site from that address, and I want to restore this backup with its address changed.', 'brawnbase' ) : __( 'I understand this backup was not verified by this site, and I want to restore it.', 'brawnbase' ) ); ?>
						</label>
					</p>
					<div class="brawnbase-actions">
						<a class="button" href="<?php echo esc_url( Brawnbase_Settings_Page::page_url() ); ?>"><?php esc_html_e( 'Cancel', 'brawnbase' ); ?></a>
						<?php submit_button( __( 'Restore full site', 'brawnbase' ), 'primary brawnbase-button-destructive', 'submit', false ); ?>
					</div>
				</form>
			</div>
		</div>
	<?php endif; ?>

	<?php // `plans/phase_112.md` `112.1g` (V7): copies a restore left, which only a person deletes, and only while no restore runs. ?>
	<?php if ( array() !== $vm['leftover_copies'] && ! $brawnbase_working ) : ?>
		<div class="brawnbase-postbox brawnbase-leftover-copies" data-brawnbase-leftover-copies="1">
			<div class="brawnbase-postbox-hndle"><h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-archive"></use></svg><?php esc_html_e( 'A restore left a copy of your files', 'brawnbase' ); ?></h2></div>
			<div class="brawnbase-postbox-inside">
				<p><?php esc_html_e( 'A restore kept what this site had before it in these folders: it finished and kept the files it replaced, was interrupted, could not restore something, set aside something made while it ran, or moved aside plugins, themes and must-use plugins added since the backup. Brawnbase never deletes them on its own, since one can be the only copy of those files. Once you have checked that the site works, delete them here.', 'brawnbase' ); ?></p>
				<ul class="brawnbase-leftover-list">
					<?php foreach ( $vm['leftover_copies'] as $brawnbase_copy ) : ?>
						<li>
							<code><?php echo esc_html( $brawnbase_copy['path'] ); ?></code>
							<?php if ( $brawnbase_copy['removing'] ) : ?>
								<span class="brawnbase-status-chip brawnbase-status-running"><svg class="brawnbase-icon brawnbase-spin" aria-hidden="true"><use href="#brawnbase-icon-loader"></use></svg><?php esc_html_e( 'Deleting…', 'brawnbase' ); ?></span>
							<?php else : ?>
								<?php if ( $brawnbase_copy['failed'] ) : ?>
								<span class="brawnbase-meta brawnbase-leftover-failed"><?php esc_html_e( 'The last delete could not remove every file in it. Delete it again, or remove the folder through your host\'s file manager.', 'brawnbase' ); ?></span>
								<?php endif; ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-brawnbase-confirm-delete="<?php echo esc_attr( sprintf( /* translators: %s: a folder's path. */ __( 'Delete %s? It cannot be undone, and it may be the only copy of what this site had before the restore.', 'brawnbase' ), $brawnbase_copy['path'] ) ); ?>">
								<?php echo wp_kses( $vm['leftover_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
								<input type="hidden" name="action" value="brawnbase_remove_leftover_copy" />
								<input type="hidden" name="copy" value="<?php echo esc_attr( $brawnbase_copy['key'] ); ?>" />
								<button type="submit" class="button brawnbase-button-destructive-outline" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: a folder's path. */ __( 'Delete the copy in %s', 'brawnbase' ), $brawnbase_copy['path'] ) ); ?>"><?php esc_html_e( 'Delete', 'brawnbase' ); ?></button>
							</form>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
	<?php endif; ?>

	<div class="brawnbase-postbox brawnbase-history" id="brawnbase-backup-history" data-brawnbase-history>
		<div class="brawnbase-history-head">
			<div>
				<h2 class="brawnbase-history-title"><?php esc_html_e( 'Backup history', 'brawnbase' ); ?></h2>
				<p class="brawnbase-meta"><?php esc_html_e( 'Restore is never gated: every backup, on every plan.', 'brawnbase' ); ?></p>
			</div>
			<?php if ( array() !== $vm['backups'] ) : ?>
				<div class="brawnbase-history-tools">
					<?php // Native radios, so the arrow keys move between them and a screen reader names the group; `admin.js` hides the rows the choice leaves out. ?>
					<fieldset class="brawnbase-segmented" data-brawnbase-history-filter>
						<legend class="screen-reader-text"><?php esc_html_e( 'Show backups', 'brawnbase' ); ?></legend>
						<label><input type="radio" name="brawnbase-history-filter" value="all" checked /><span><?php esc_html_e( 'All', 'brawnbase' ); ?></span></label>
						<label><input type="radio" name="brawnbase-history-filter" value="full" /><span><?php esc_html_e( 'Full', 'brawnbase' ); ?></span></label>
						<label><input type="radio" name="brawnbase-history-filter" value="incremental" /><span><?php esc_html_e( 'Incremental', 'brawnbase' ); ?></span></label>
					</fieldset>
					<?php // `105.9v`: deleting backups stays in Brawnbase, behind a person's password; a taken-over admin deleting every backup is the ransomware pattern. ?>
					<a class="brawnbase-link" href="<?php echo esc_url( $vm['deletion_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Delete backups in Brawnbase', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
				</div>
			<?php endif; ?>
		</div>
		<?php if ( array() === $vm['backups'] ) : ?>
			<div class="brawnbase-empty-panel">
				<div class="brawnbase-empty-icon" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-archive"></use></svg></div>
				<h2><?php esc_html_e( 'No backups yet', 'brawnbase' ); ?></h2>
				<?php if ( null === $vm['paused'] ) : ?>
					<p><?php esc_html_e( 'The first automatic backup runs on your plan\'s schedule. Back up now to be protected today.', 'brawnbase' ); ?></p>
				<?php endif; ?>
			</div>
		<?php else : ?>
			<div class="brawnbase-history-body">
			<div class="brawnbase-history-main">
			<div class="brawnbase-postbox-inside brawnbase-postbox-inside-flush">
				<?php // `widefat` without `wp-list-table`: core's responsive list-table rules assume a primary column and row toggles this table has never had, and stacked its cells into a broken column at 782px (`12.10a`). Below 782px `admin.css` draws each row as a card. ?>
				<table class="widefat brawnbase-table brawnbase-history-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Date', 'brawnbase' ); ?></th>
							<th scope="col">
								<?php esc_html_e( 'Type', 'brawnbase' ); ?>
								<?php // `plans/phase_112.md` `112.8`: a description opens by click, tap or keyboard, like a row's "Why?", never on hover alone. ?>
								<button type="button" class="button-link brawnbase-th-hint" popovertarget="brawnbase-type-hint"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg><span class="screen-reader-text"><?php esc_html_e( 'What Full and Incremental mean', 'brawnbase' ); ?></span></button>
								<div id="brawnbase-type-hint" class="brawnbase-popover" popover role="dialog" aria-labelledby="brawnbase-type-hint-title" aria-describedby="brawnbase-type-hint-body">
									<p id="brawnbase-type-hint-title" class="brawnbase-popover-title"><?php esc_html_e( 'Full and Incremental', 'brawnbase' ); ?></p>
									<p id="brawnbase-type-hint-body" class="brawnbase-popover-body"><?php esc_html_e( 'Full holds every file. Incremental holds only what changed since the backup before it, and restores on top of that one.', 'brawnbase' ); ?></p>
									<button type="button" class="button-link brawnbase-popover-close" popovertarget="brawnbase-type-hint" popovertargetaction="hide"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-x"></use></svg><span class="screen-reader-text"><?php esc_html_e( 'Close', 'brawnbase' ); ?></span></button>
								</div>
							</th>
							<th scope="col" class="brawnbase-col-size"><?php esc_html_e( 'Size', 'brawnbase' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'brawnbase' ); ?></th>
							<th scope="col" class="brawnbase-col-actions"><?php esc_html_e( 'Actions', 'brawnbase' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $vm['backups'] as $brawnbase_index => $brawnbase_backup ) : ?>
							<tr id="<?php echo esc_attr( 'brawnbase-backup-' . $brawnbase_backup['id'] ); ?>" data-brawnbase-row="<?php echo esc_attr( $brawnbase_backup['id'] ); ?>" data-brawnbase-report="<?php echo $brawnbase_backup['has_report'] ? 'content' : ( $brawnbase_backup['finished'] ? 'none' : 'unfinished' ); ?>" data-brawnbase-chain="<?php echo esc_attr( $brawnbase_backup['chain'] ); ?>" data-brawnbase-holds="<?php echo esc_attr( $brawnbase_backup['made_words'] ); ?>">
								<td class="brawnbase-col-date">
									<span class="brawnbase-row-date"><?php echo esc_html( $brawnbase_backup['date_label'] ); ?></span>
									<span class="brawnbase-meta"><?php echo esc_html( $brawnbase_backup['type_label'] ); ?></span>
								</td>
								<td>
									<?php if ( 'full' === $brawnbase_backup['chain'] ) : ?>
										<span class="brawnbase-chain-badge brawnbase-chain-full"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-layers"></use></svg><?php echo esc_html( $brawnbase_backup['chain_label'] ); ?></span>
									<?php elseif ( '' !== $brawnbase_backup['chain'] ) : ?>
										<span class="brawnbase-chain-badge brawnbase-chain-<?php echo esc_attr( $brawnbase_backup['chain'] ); ?>"><?php echo esc_html( $brawnbase_backup['chain_label'] ); ?></span>
									<?php else : ?>
										<span class="brawnbase-chain-badge"><?php echo esc_html( $brawnbase_backup['chain_label'] ); ?></span>
									<?php endif; ?>
								</td>
								<td class="brawnbase-col-size"><?php echo esc_html( $brawnbase_backup['size_label'] ); ?></td>
								<td>
									<span class="brawnbase-status-chip brawnbase-status-<?php echo esc_attr( $brawnbase_backup['status'] ); ?>">
										<?php if ( isset( $brawnbase_status_icons[ $brawnbase_backup['status'] ] ) ) : ?>
											<svg class="brawnbase-icon<?php echo 'running' === $brawnbase_backup['status'] ? ' brawnbase-spin' : ''; ?>" aria-hidden="true"><use href="#brawnbase-icon-<?php echo esc_attr( $brawnbase_status_icons[ $brawnbase_backup['status'] ] ); ?>"></use></svg>
										<?php endif; ?>
										<?php echo esc_html( $brawnbase_backup['status_label'] ); ?>
									</span>
									<?php if ( $brawnbase_backup['kept'] ) : ?>
										<span class="brawnbase-meta brawnbase-row-reason brawnbase-row-locked"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-lock"></use></svg><?php esc_html_e( 'Locked: kept past your plan’s history', 'brawnbase' ); ?></span>
									<?php endif; ?>
									<?php if ( array() !== $brawnbase_backup['reasons'] || '' !== $brawnbase_backup['reason_short'] ) : ?>
										<?php
										// `plans/phase_112.md` `112.8`: the cloud's sentences open from a "Why?" button, by click, tap or keyboard,
										// as `@wordpress/ui`'s Popover does, never on hover alone: WordPress's Tooltip is not for descriptions.
										// With no short line (a failed row, whose chip says it), "Why?" sits beside the chip, not under it.
										$brawnbase_why_id     = 'brawnbase-why-' . $brawnbase_backup['id'];
										$brawnbase_why_beside = '' === $brawnbase_backup['reason_short'] ? ' brawnbase-row-why-beside' : '';
										?>
										<span class="brawnbase-meta brawnbase-row-reason brawnbase-row-why<?php echo esc_attr( $brawnbase_why_beside ); ?>">
											<?php if ( '' !== $brawnbase_backup['reason_short'] ) : ?>
												<span class="brawnbase-row-reason-short"><?php echo esc_html( $brawnbase_backup['reason_short'] ); ?></span>
											<?php endif; ?>
											<?php if ( array() !== $brawnbase_backup['reasons'] ) : ?>
												<button type="button" class="button-link brawnbase-why-button" popovertarget="<?php echo esc_attr( $brawnbase_why_id ); ?>"><?php esc_html_e( 'Why?', 'brawnbase' ); ?><span class="screen-reader-text"> <?php echo esc_html( sprintf( /* translators: %s: the backup's date. */ __( 'The backup of %s', 'brawnbase' ), $brawnbase_backup['date_label'] ) ); ?></span></button>
											<?php endif; ?>
										</span>
									<?php endif; ?>
									<?php if ( array() !== $brawnbase_backup['reasons'] ) : ?>
										<?php
										// Each sentence is the dialog's description, so a screen reader hears the reason on opening it, not only its title.
										$brawnbase_why_body_ids = array();
										foreach ( array_keys( $brawnbase_backup['reasons'] ) as $brawnbase_reason_index ) {
											$brawnbase_why_body_ids[] = $brawnbase_why_id . '-body-' . $brawnbase_reason_index;
										}
										?>
										<div id="<?php echo esc_attr( $brawnbase_why_id ); ?>" class="brawnbase-popover" popover role="dialog" aria-labelledby="<?php echo esc_attr( $brawnbase_why_id . '-title' ); ?>" aria-describedby="<?php echo esc_attr( implode( ' ', $brawnbase_why_body_ids ) ); ?>">
											<p id="<?php echo esc_attr( $brawnbase_why_id . '-title' ); ?>" class="brawnbase-popover-title">
												<?php
												echo esc_html(
													'failed' === $brawnbase_backup['status']
														/* translators: %s: the backup's date. */
														? sprintf( __( 'Why the backup of %s failed', 'brawnbase' ), $brawnbase_backup['date_label'] )
														/* translators: %s: the backup's date. */
														: sprintf( __( 'Why the backup of %s is incomplete', 'brawnbase' ), $brawnbase_backup['date_label'] )
												);
												?>
											</p>
											<?php foreach ( $brawnbase_backup['reasons'] as $brawnbase_reason_index => $brawnbase_reason ) : ?>
												<p id="<?php echo esc_attr( $brawnbase_why_id . '-body-' . $brawnbase_reason_index ); ?>" class="brawnbase-popover-body"><?php echo esc_html( $brawnbase_reason ); ?></p>
											<?php endforeach; ?>
											<button type="button" class="button-link brawnbase-popover-close" popovertarget="<?php echo esc_attr( $brawnbase_why_id ); ?>" popovertargetaction="hide"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-x"></use></svg><span class="screen-reader-text"><?php esc_html_e( 'Close', 'brawnbase' ); ?></span></button>
										</div>
									<?php endif; ?>
									<?php if ( $brawnbase_backup['files_unconfirmed'] ) : ?>
										<?php // `105.9az`: the cloud's chain check found its files do not match what this site listed. ?>
										<span class="brawnbase-meta brawnbase-row-reason brawnbase-row-files-unconfirmed" data-brawnbase-files-unconfirmed="1"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg><?php esc_html_e( 'Files not confirmed complete', 'brawnbase' ); ?></span>
									<?php endif; ?>
								</td>
								<td class="brawnbase-col-actions">
									<div class="brawnbase-row-actions">
										<?php if ( $brawnbase_backup['has_full_site_archive'] ) : ?>
											<?php
											Brawnbase_Settings_Page::render_template(
												'partial-full-site-restore-form',
												array(
													'backup'        => $brawnbase_backup,
													'restore_kept'  => $vm['restore_kept'],
													'files_warning' => $vm['files_warning'],
													'working'       => $brawnbase_working,
													'placement'     => 'row',
												)
											);
											?>
										<?php endif; ?>
										<button type="button" class="button brawnbase-icon-button" data-brawnbase-details="<?php echo esc_attr( (string) $brawnbase_index ); ?>" aria-controls="brawnbase-backup-details" aria-expanded="false" data-brawnbase-tip="<?php esc_attr_e( 'Backup details', 'brawnbase' ); ?>"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-filetext"></use></svg><span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: the backup's date. */ __( 'Details of the backup from %s', 'brawnbase' ), $brawnbase_backup['date_label'] ) ); ?></span></button>
										<?php if ( $brawnbase_backup['kept'] ) : ?>
											<?php // Unlocking is on every plan: only a person does it, in Brawnbase, behind their password. ?>
											<a class="button brawnbase-icon-button" href="<?php echo esc_url( $brawnbase_backup['lock_url'] ); ?>" target="_blank" rel="noopener noreferrer" data-brawnbase-tip="<?php esc_attr_e( 'Locked. Unlock in Brawnbase', 'brawnbase' ); ?>"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-lock"></use></svg><span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: the backup's date. */ __( 'Unlock the backup of %s in Brawnbase', 'brawnbase' ), $brawnbase_backup['date_label'] ) ); ?> <?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
										<?php elseif ( $vm['can_keep_backups'] && $brawnbase_backup['finished'] ) : ?>
											<a class="button brawnbase-icon-button" href="<?php echo esc_url( $brawnbase_backup['lock_url'] ); ?>" target="_blank" rel="noopener noreferrer" data-brawnbase-tip="<?php esc_attr_e( 'Lock in Brawnbase, so retention keeps it', 'brawnbase' ); ?>"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-lock-open"></use></svg><span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: the backup's date. */ __( 'Lock the backup of %s in Brawnbase', 'brawnbase' ), $brawnbase_backup['date_label'] ) ); ?> <?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
										<?php endif; ?>
										<?php if ( $brawnbase_backup['has_report'] ) : ?>
											<?php // Without JavaScript the details panel never opens, so the report it downloads is a row action instead. ?>
											<noscript>
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
													<?php echo wp_kses( $brawnbase_backup['download_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
													<input type="hidden" name="action" value="brawnbase_download_report" />
													<input type="hidden" name="backup_id" value="<?php echo esc_attr( $brawnbase_backup['id'] ); ?>" />
													<button type="submit" class="button brawnbase-icon-button"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-download"></use></svg><span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: the backup's date. */ __( 'Download the report of the backup from %s', 'brawnbase' ), $brawnbase_backup['date_label'] ) ); ?></span></button>
												</form>
											</noscript>
										<?php endif; ?>
										<?php if ( $brawnbase_backup['finished'] ) : ?>
											<a class="button brawnbase-icon-button" href="<?php echo esc_url( $brawnbase_backup['files_url'] ); ?>" target="_blank" rel="noopener noreferrer" data-brawnbase-tip="<?php esc_attr_e( 'Download files in Brawnbase', 'brawnbase' ); ?>"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: the backup's date. */ __( 'Download files from the backup of %s in Brawnbase', 'brawnbase' ), $brawnbase_backup['date_label'] ) ); ?> <?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
										<?php endif; ?>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<div class="brawnbase-history-foot">
				<p class="brawnbase-meta" data-brawnbase-history-count>
				<?php
				echo esc_html(
					$brawnbase_shown_rows < $vm['backups_total']
						? sprintf(
							/* translators: 1: how many backups are listed, 2: how many the site has. */
							__( 'Showing the newest %1$s of %2$s backups', 'brawnbase' ),
							number_format_i18n( $brawnbase_shown_rows ),
							number_format_i18n( $vm['backups_total'] )
						)
						: sprintf(
							/* translators: %s: how many backups the site has. */
							_n( 'Showing %s backup', 'Showing all %s backups', $vm['backups_total'], 'brawnbase' ),
							number_format_i18n( $vm['backups_total'] )
						)
				);
				?>
				</p>
				<?php if ( $brawnbase_shown_rows < $vm['backups_total'] && ! $vm['backups_showing_all'] ) : ?>
					<a class="button" href="<?php echo esc_url( $vm['show_all_url'] ); ?>">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: how many backups the site has. */
							__( 'Show all %s backups', 'brawnbase' ),
							number_format_i18n( $vm['backups_total'] )
						)
					);
					?>
					</a>
				<?php endif; ?>
			</div>
			</div>
			<?php // One panel for every row, filled by `admin.js` from the row and the report it reads when it opens (`113.1`, the owner's ruling: the dashboard's asset panel, with previous and next). ?>
			<aside class="brawnbase-details" id="brawnbase-backup-details" aria-labelledby="brawnbase-details-title" data-brawnbase-details-panel hidden tabindex="-1">
				<div class="brawnbase-details-head">
					<h3 id="brawnbase-details-title" class="brawnbase-details-title" data-brawnbase-details-field="date"></h3>
					<div class="brawnbase-details-nav">
						<button type="button" class="button brawnbase-icon-button" data-brawnbase-details-step="-1"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-chevron-left"></use></svg><span class="screen-reader-text"><?php esc_html_e( 'Newer backup', 'brawnbase' ); ?></span></button>
						<span class="brawnbase-meta" data-brawnbase-details-field="position"></span>
						<button type="button" class="button brawnbase-icon-button" data-brawnbase-details-step="1"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-chevron-right"></use></svg><span class="screen-reader-text"><?php esc_html_e( 'Older backup', 'brawnbase' ); ?></span></button>
						<button type="button" class="button brawnbase-icon-button" data-brawnbase-details-close><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-x"></use></svg><span class="screen-reader-text"><?php esc_html_e( 'Close details', 'brawnbase' ); ?></span></button>
					</div>
				</div>
				<dl class="brawnbase-details-facts">
					<dt><?php esc_html_e( 'Started by', 'brawnbase' ); ?></dt><dd data-brawnbase-details-field="trigger"></dd>
					<dt><?php esc_html_e( 'Type', 'brawnbase' ); ?></dt><dd data-brawnbase-details-field="chain"></dd>
					<dt><?php esc_html_e( 'Size', 'brawnbase' ); ?></dt><dd data-brawnbase-details-field="size"></dd>
					<dt><?php esc_html_e( 'Status', 'brawnbase' ); ?></dt><dd data-brawnbase-details-field="status"></dd>
				</dl>
				<p data-brawnbase-details-field="holds"></p>
				<h4 class="brawnbase-details-heading"><?php esc_html_e( 'Content captured', 'brawnbase' ); ?></h4>
				<p class="brawnbase-meta" data-brawnbase-details-report-state aria-live="polite"></p>
				<ul class="brawnbase-portability-stats brawnbase-details-counts" data-brawnbase-details-counts></ul>
				<ul class="brawnbase-portability-gaps" data-brawnbase-details-notes></ul>
				<div class="brawnbase-details-actions" data-brawnbase-details-actions></div>
			</aside>
			</div>
			<template data-brawnbase-details-strings data-loading="<?php esc_attr_e( 'Reading the backup report…', 'brawnbase' ); ?>" data-failed="<?php esc_attr_e( 'The backup report could not be read just now. Try again in a moment.', 'brawnbase' ); ?>" data-none="<?php esc_attr_e( 'This backup has no report: it did not finish.', 'brawnbase' ); ?>" data-no-content="<?php esc_attr_e( 'This backup has no content report: its content export did not finish. Its full-site archive is complete, so it restores as a full site.', 'brawnbase' ); ?>" data-new-tab="<?php echo esc_attr( $brawnbase_new_tab ); ?>" data-not-captured="<?php esc_attr_e( 'Not captured:', 'brawnbase' ); ?>" data-gap="<?php /* translators: 1: the content type not captured, 2: why it was not captured. */ esc_attr_e( '%1$s — %2$s', 'brawnbase' ); ?>" data-position="<?php /* translators: 1: the backup's place in the list, 2: how many are listed. */ esc_attr_e( '%1$s of %2$s', 'brawnbase' ); ?>"></template>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden data-brawnbase-report-download data-label="<?php esc_attr_e( 'Download report', 'brawnbase' ); ?>">
				<?php echo wp_kses( $vm['backups'][0]['download_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
				<input type="hidden" name="action" value="brawnbase_download_report" />
				<input type="hidden" name="backup_id" value="" />
			</form>
		<?php endif; ?>
	</div>

	<div class="brawnbase-two-col<?php echo null === $vm['last_full_site_restore_result'] ? ' brawnbase-two-col-single' : ''; ?>">
		<?php if ( null !== $vm['last_full_site_restore_result'] ) : ?>
		<div class="brawnbase-postbox">
			<div class="brawnbase-postbox-hndle"><h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-rotate"></use></svg><?php esc_html_e( 'Last full-site restore', 'brawnbase' ); ?></h2></div>
			<div class="brawnbase-postbox-inside">
				<?php
				// The last restore's outcome, inline in the card it belongs to. It was
				// a `.notice`, which WordPress moves to the top of the page, so it
				// showed on every tab for as long as the result was stored (`12.10a`).
				?>
				<p class="brawnbase-result-line">
					<span class="brawnbase-status-chip brawnbase-status-<?php echo esc_attr( $vm['last_full_site_restore_result']['success'] ? 'completed' : 'failed' ); ?>">
						<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-<?php echo esc_attr( $vm['last_full_site_restore_result']['success'] ? 'check-circle' : 'x-circle' ); ?>"></use></svg>
						<?php echo $vm['last_full_site_restore_result']['success'] ? esc_html__( 'Last restore completed', 'brawnbase' ) : esc_html__( 'Last restore failed', 'brawnbase' ); ?>
					</span>
					<?php // The date always; the message only on a failure, where it says why. On success it only repeats the pill. ?>
					<span class="brawnbase-meta"><?php echo esc_html( $vm['last_full_site_restore_result']['completed_label'] ); ?></span>
					<?php if ( ! $vm['last_full_site_restore_result']['success'] && '' !== $vm['last_full_site_restore_result']['message'] ) : ?>
						<span class="brawnbase-meta"><?php echo esc_html( $vm['last_full_site_restore_result']['message'] ); ?></span>
					<?php endif; ?>
					<?php if ( ! $vm['last_full_site_restore_result']['success'] && '' !== $vm['support_url'] ) : ?>
						<?php $brawnbase_support_url = $vm['support_url']; ?>
						<?php require BRAWNBASE_DIR . 'templates/partial-support-link.php'; ?>
					<?php endif; ?>
				</p>
				<?php $brawnbase_replaced = $vm['last_full_site_restore_result']['replaced']; ?>
				<?php // `plans/phase_112.md` `112.5c`: only when visitors added rows while the restore prepared, which the switch replaced. ?>
				<?php if ( null !== $brawnbase_replaced ) : ?>
					<div class="brawnbase-restore-flag brawnbase-restore-replaced" role="note">
						<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
						<div>
							<p><strong><?php echo esc_html( $brawnbase_replaced['title'] ); ?></strong></p>
							<ul>
								<?php foreach ( $brawnbase_replaced['tables'] as $brawnbase_replaced_table ) : ?>
									<li><?php echo esc_html( $brawnbase_replaced_table ); ?></li>
								<?php endforeach; ?>
							</ul>
						</div>
					</div>
				<?php endif; ?>
				<?php // `plans/phase_112.md` `112.6d`: a restore never deletes another theme's files, so Divi's saved styles are the administrator's to clear, in Divi. ?>
				<?php if ( null !== $vm['last_full_site_restore_result']['divi_cache'] ) : ?>
					<div class="brawnbase-restore-flag brawnbase-restore-replaced" role="note">
						<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
						<div>
							<?php /* translators: %s: Divi's cache folder, such as wp-content/et-cache. */ ?>
							<p><strong><?php echo esc_html( sprintf( __( 'Divi\'s saved page styles in %s were made before this migration.', 'brawnbase' ), $vm['last_full_site_restore_result']['divi_cache'] ) ); ?></strong></p>
							<p><?php esc_html_e( 'A restore never deletes another theme\'s files, so clear them in Divi, which makes them again: in Divi 5, Divi → Theme Options, then Clear CSS Cache at the top right; in Divi 4, Divi → Theme Options → Builder → Advanced, then Clear beside Static CSS File Generation.', 'brawnbase' ); ?></p>
						</div>
					</div>
				<?php endif; ?>
				<?php $brawnbase_files = $vm['last_full_site_restore_result']['files']; ?>
				<?php // `docs/adr/0129` and its 2026-12-15 amendment (`plans/phase_112.md` `112.14`): every entry the backup holds in wp-content is restored from its own files; what was added since is moved aside. ?>
				<?php if ( null !== $brawnbase_files ) : ?>
					<?php if ( array() !== $brawnbase_files['loads'] ) : ?>
						<div class="brawnbase-restore-flag brawnbase-restore-replaced" role="note">
							<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
							<div>
								<p><strong><?php esc_html_e( 'WordPress runs these files by itself, without activating them, and the restore left them as they are:', 'brawnbase' ); ?></strong></p>
								<ul>
									<?php foreach ( $brawnbase_files['loads'] as $brawnbase_line ) : ?>
										<li><?php echo esc_html( $brawnbase_line ); ?></li>
									<?php endforeach; ?>
								</ul>
								<p><?php esc_html_e( 'The backup does not have them, or a migration kept this server\'s own, so the restore did not change them. If you do not recognise one, ask your host to remove it.', 'brawnbase' ); ?></p>
							</div>
						</div>
					<?php endif; ?>
					<div class="brawnbase-restore-result">
						<?php if ( array() !== $brawnbase_files['restored'] ) : ?>
							<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'Plugins and themes restored from the backup', 'brawnbase' ); ?></h3>
							<ul class="brawnbase-restore-list">
								<?php foreach ( $brawnbase_files['restored'] as $brawnbase_line ) : ?>
									<li><?php echo esc_html( $brawnbase_line ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( array() !== $brawnbase_files['replaced'] ) : ?>
							<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'Other files restored from the backup', 'brawnbase' ); ?></h3>
							<ul class="brawnbase-restore-list">
								<?php foreach ( $brawnbase_files['replaced'] as $brawnbase_line ) : ?>
									<li><?php echo esc_html( $brawnbase_line ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( ( array() !== $brawnbase_files['restored'] || array() !== $brawnbase_files['replaced'] ) && array() !== $vm['leftover_copies'] ) : ?>
							<p data-brawnbase-previous-copies><?php esc_html_e( 'This site\'s previous copies of the files the restore replaced are kept in the copy listed under "A restore left a copy of your files" on this tab, which you can delete once you have checked that the site works.', 'brawnbase' ); ?></p>
						<?php endif; ?>
						<?php if ( array() !== $brawnbase_files['set_aside'] ) : ?>
							<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'Added since the backup, so moved aside', 'brawnbase' ); ?></h3>
							<ul class="brawnbase-restore-list">
								<?php foreach ( $brawnbase_files['set_aside'] as $brawnbase_line ) : ?>
									<li><?php echo esc_html( $brawnbase_line ); ?></li>
								<?php endforeach; ?>
							</ul>
							<?php if ( array() !== $vm['leftover_copies'] ) : ?>
								<p><?php esc_html_e( 'The backup does not have these, so the restore moved them out of WordPress\'s folders, as the site was at the backup. Nothing was deleted: they are in the copy listed under "A restore left a copy of your files" on this tab, which you can delete once you have checked that the site works.', 'brawnbase' ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( array() !== $brawnbase_files['refused'] ) : ?>
							<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'Not restored, so this site\'s own stays', 'brawnbase' ); ?></h3>
							<ul class="brawnbase-restore-list">
								<?php foreach ( $brawnbase_files['refused'] as $brawnbase_line ) : ?>
									<li><?php echo esc_html( $brawnbase_line ); ?></li>
								<?php endforeach; ?>
							</ul>
							<p><?php esc_html_e( 'Each is left for the reason beside it: WordPress\'s own check of the backup\'s copy refused it, or it is a link. To restore one, install it again from where you got it, or download the backup\'s copy and ask your host to place it.', 'brawnbase' ); ?></p>
							<p><a href="<?php echo esc_url( $brawnbase_files['backup_files_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open this backup\'s files in Brawnbase', 'brawnbase' ); ?></a></p>
						<?php endif; ?>
						<?php if ( array() !== $brawnbase_files['kept'] ) : ?>
							<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'Kept as this site has them, by the paths you keep', 'brawnbase' ); ?></h3>
							<ul class="brawnbase-restore-list">
								<?php foreach ( $brawnbase_files['kept'] as $brawnbase_line ) : ?>
									<li><?php echo esc_html( $brawnbase_line ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( array() !== $brawnbase_files['added'] ) : ?>
							<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'On this site but not in the backup, left as they are', 'brawnbase' ); ?></h3>
							<ul class="brawnbase-restore-list">
								<?php foreach ( $brawnbase_files['added'] as $brawnbase_line ) : ?>
									<li><?php echo esc_html( $brawnbase_line ); ?></li>
								<?php endforeach; ?>
							</ul>
							<p><?php esc_html_e( 'The backup does not have these, so the restore left them as this site has them. A plugin or theme among them is a link, which the restore never moves, and is not active once the backup\'s database is restored: delete it on WordPress\'s own screens if you do not want it.', 'brawnbase' ); ?></p>
							<p>
								<a href="<?php echo esc_url( $brawnbase_files['plugins_url'] ); ?>"><?php esc_html_e( 'Open Plugins', 'brawnbase' ); ?></a>
								<a href="<?php echo esc_url( $brawnbase_files['themes_url'] ); ?>"><?php esc_html_e( 'Open Themes', 'brawnbase' ); ?></a>
							</p>
						<?php endif; ?>
						<?php if ( array() !== $brawnbase_files['left'] ) : ?>
							<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'In the backup but not restored, left as this site has them', 'brawnbase' ); ?></h3>
							<ul class="brawnbase-restore-list">
								<?php foreach ( $brawnbase_files['left'] as $brawnbase_line ) : ?>
									<li><?php echo esc_html( $brawnbase_line ); ?></li>
								<?php endforeach; ?>
							</ul>
							<p><?php esc_html_e( 'Each is left for the reason beside it.', 'brawnbase' ); ?></p>
							<p><a href="<?php echo esc_url( $brawnbase_files['backup_files_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open this backup\'s files in Brawnbase', 'brawnbase' ); ?></a></p>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<?php $brawnbase_kept = $vm['last_full_site_restore_result']['kept']; ?>
				<?php // `docs/adr/0098` d6: what a restore that kept members did, as approved in `plans/phase_87.md` `87.2n`. ?>
				<?php if ( null !== $brawnbase_kept ) : ?>
					<div class="brawnbase-restore-result">
						<div class="brawnbase-restore-result-columns">
							<div>
								<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'Kept from before the restore', 'brawnbase' ); ?></h3>
								<ul class="brawnbase-restore-list">
									<?php foreach ( $brawnbase_kept['kept'] as $brawnbase_line ) : ?>
										<li><?php echo esc_html( $brawnbase_line ); ?></li>
									<?php endforeach; ?>
								</ul>
							</div>
							<div>
								<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'From the backup', 'brawnbase' ); ?></h3>
								<ul class="brawnbase-restore-list">
									<?php foreach ( $brawnbase_kept['from_backup'] as $brawnbase_line ) : ?>
										<li><?php echo esc_html( $brawnbase_line ); ?></li>
									<?php endforeach; ?>
								</ul>
							</div>
						</div>
						<?php if ( array() !== $brawnbase_kept['dropped'] ) : ?>
							<div class="brawnbase-restore-flag" role="note">
								<p class="brawnbase-restore-heading">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: how many accounts. */
											_n( '%s account was not kept', '%s accounts were not kept', count( $brawnbase_kept['dropped'] ), 'brawnbase' ),
											number_format_i18n( count( $brawnbase_kept['dropped'] ) )
										)
									);
									?>
								</p>
								<p><?php esc_html_e( 'These accounts were not kept, because they gained access to manage the site after this backup was made. If one is yours, add it again in Users.', 'brawnbase' ); ?></p>
								<ul class="brawnbase-restore-list">
									<?php foreach ( $brawnbase_kept['dropped'] as $brawnbase_account ) : ?>
										<li><strong><?php echo esc_html( $brawnbase_account['login'] ); ?></strong><?php echo '' !== $brawnbase_account['email'] ? ' (' . esc_html( $brawnbase_account['email'] ) . ')' : ''; ?><?php echo '' !== $brawnbase_account['roles'] ? ', ' . esc_html( $brawnbase_account['roles'] ) : ''; ?></li>
									<?php endforeach; ?>
								</ul>
							</div>
						<?php endif; ?>
						<?php if ( array() !== $brawnbase_kept['orphans'] ) : ?>
							<div>
								<h3 class="brawnbase-restore-heading"><?php esc_html_e( 'Kept, but pointing at content this backup does not have', 'brawnbase' ); ?></h3>
								<?php foreach ( $brawnbase_kept['orphans'] as $brawnbase_line ) : ?>
									<p><?php echo esc_html( $brawnbase_line ); ?></p>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
						<?php if ( '' !== $brawnbase_kept['set_aside'] ) : ?>
							<p><?php echo esc_html( $brawnbase_kept['set_aside'] ); ?></p>
						<?php endif; ?>
						<p class="brawnbase-meta"><?php esc_html_e( 'Application passwords on kept accounts were removed.', 'brawnbase' ); ?></p>
					</div>
				<?php endif; ?>
				<?php if ( $vm['last_full_site_restore_result']['signed_out'] ) : ?>
					<div class="brawnbase-restore-flag brawnbase-restore-replaced" role="note">
						<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg>
						<p><?php esc_html_e( 'Everyone was signed out by the restore, so everyone signs in again, you included.', 'brawnbase' ); ?></p>
					</div>
				<?php endif; ?>
				<?php if ( '' !== $vm['last_full_site_restore_result']['kept_version'] ) : ?>
					<p class="brawnbase-meta" data-brawnbase-kept-version><?php echo esc_html( $vm['last_full_site_restore_result']['kept_version'] ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>
		<div class="brawnbase-postbox">
			<div class="brawnbase-postbox-hndle"><h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-arrow-right"></use></svg><?php esc_html_e( 'Migrate from another site', 'brawnbase' ); ?></h2></div>
			<div class="brawnbase-postbox-inside">
				<p class="brawnbase-migrate-intro"><?php esc_html_e( 'Move another connected site onto this one. Its database, uploads, plugins and themes replace this site\'s, premium and custom ones included, from its backup\'s own files. A plugin or theme only this site has is moved aside into a copy you can delete, and this site\'s own must-use plugins stay. You confirm before anything runs.', 'brawnbase' ); ?></p>
				<?php // Phase 13 session 13.2: no data-brawnbase-vulnerability-warning attribute on THIS form, deliberately — its backup_id is a free-text field the admin types in at submit time, so there is no known backup to have fetched a warning for when this page rendered. The forms in the history table act on a KNOWN backup and carry the attribute. ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="brawnbase-migrate-form" data-brawnbase-confirm-restore="1" data-brawnbase-restore-note="<?php echo esc_attr( $vm['migrate_note'] ); ?>" data-brawnbase-restore-kept="<?php echo esc_attr( $vm['restore_kept']['words'] ); ?>">
					<?php echo wp_kses( $vm['full_site_restore_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
					<input type="hidden" name="action" value="brawnbase_full_site_restore" />
					<input type="hidden" name="kept_rules" value="<?php echo esc_attr( $vm['restore_kept']['hash'] ); ?>" />
					<label for="brawnbase-migrate-backup-id" class="brawnbase-field-label"><?php esc_html_e( 'Backup ID', 'brawnbase' ); ?></label>
					<div class="brawnbase-migrate-row">
						<input type="text" id="brawnbase-migrate-backup-id" name="backup_id" class="regular-text" required aria-describedby="brawnbase-migrate-hint"<?php disabled( $brawnbase_working ); ?> />
						<button type="submit" class="button"<?php disabled( $brawnbase_working ); ?>><?php esc_html_e( 'Review migration', 'brawnbase' ); ?></button>
					</div>
					<p class="brawnbase-meta" id="brawnbase-migrate-hint"><?php esc_html_e( 'Find it in Brawnbase, on the other site\'s backup.', 'brawnbase' ); ?></p>
				</form>
			</div>
		</div>
	</div>

	<?php if ( array() !== $vm['portability_stats'] || array() !== $vm['portability_gaps'] ) : ?>
		<div class="brawnbase-postbox">
			<div class="brawnbase-postbox-hndle">
				<h2 class="brawnbase-postbox-title"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-filetext"></use></svg><?php esc_html_e( "What's captured", 'brawnbase' ); ?></h2>
				<span class="brawnbase-postbox-aside brawnbase-meta"><?php esc_html_e( 'Content types in the latest backup', 'brawnbase' ); ?></span>
			</div>
			<div class="brawnbase-postbox-inside">
				<?php if ( array() !== $vm['portability_stats'] ) : ?>
					<ul class="brawnbase-portability-stats">
						<?php foreach ( $vm['portability_stats'] as $brawnbase_stat ) : ?>
							<li class="brawnbase-portability-stat"><span class="brawnbase-stat-count"><?php echo esc_html( number_format_i18n( (int) $brawnbase_stat['count'] ) ); ?></span><span class="brawnbase-stat-label"><?php echo esc_html( $brawnbase_stat['label'] ); ?></span></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( array() !== $vm['portability_gaps'] ) : ?>
					<details class="brawnbase-capture-notes">
						<summary>
							<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg>
							<strong>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: how many notes. */
									_n( '%s note about this capture', '%s notes about this capture', count( $vm['portability_gaps'] ), 'brawnbase' ),
									number_format_i18n( count( $vm['portability_gaps'] ) )
								)
							);
							?>
							</strong>
							<span class="brawnbase-meta"><?php echo esc_html( $vm['portability_gaps_summary'] ); ?></span>
							<svg class="brawnbase-icon brawnbase-capture-chevron" aria-hidden="true"><use href="#brawnbase-icon-chevron-right"></use></svg>
						</summary>
						<ul class="brawnbase-portability-gaps">
							<?php foreach ( $vm['portability_gaps'] as $brawnbase_gap ) : ?>
								<li class="brawnbase-portability-gap">
									<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg>
									<span>
										<?php // A type left out is headed "Not captured"; one captured in part, or without a count up front, is named with its reason alone. Absent means left out, as the dashboard reads it. ?>
										<?php if ( false !== ( $brawnbase_gap['notCaptured'] ?? true ) ) : ?>
											<strong><?php esc_html_e( 'Not captured:', 'brawnbase' ); ?></strong>
											<?php
											echo esc_html(
												sprintf(
													/* translators: 1: the content type not captured, 2: why it was not captured. */
													__( '%1$s — %2$s', 'brawnbase' ),
													$brawnbase_gap['subject'],
													$brawnbase_gap['reason']
												)
											);
											?>
										<?php else : ?>
											<strong><?php echo esc_html( $brawnbase_gap['subject'] ); ?>:</strong>
											<?php echo esc_html( $brawnbase_gap['reason'] ); ?>
										<?php endif; ?>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php
	// `docs/adr/0098` d1, d6, d7, approved in `plans/phase_87.md` `87.2n`: one
	// dialog for every "Restore full site" that offers keeping members.
	// `admin.js` fills it from the row's form and opens it.
	?>
	<?php if ( null !== $vm['restore_dialog'] ) : ?>
		<?php $brawnbase_dialog = $vm['restore_dialog']; ?>
		<dialog class="brawnbase-restore-dialog" id="brawnbase-restore-dialog" aria-labelledby="brawnbase-restore-dialog-title" data-brawnbase-restore-flagged="<?php echo $brawnbase_dialog['flagged'] ? '1' : '0'; ?>">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php echo wp_kses( $brawnbase_dialog['nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
				<input type="hidden" name="action" value="brawnbase_full_site_restore" />
				<input type="hidden" name="backup_id" value="" data-brawnbase-restore-field="backup_id" />
				<input type="hidden" name="kept_rules" value="<?php echo esc_attr( $vm['restore_kept']['hash'] ); ?>" />
				<div class="brawnbase-restore-dialog-head">
					<h2 id="brawnbase-restore-dialog-title" class="brawnbase-restore-dialog-title"><?php esc_html_e( 'Restore this backup', 'brawnbase' ); ?></h2>
					<p class="brawnbase-meta" data-brawnbase-restore-field="made"></p>
				</div>
				<?php if ( $brawnbase_dialog['flagged'] ) : ?>
					<div class="brawnbase-restore-flag" role="note">
						<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-shield-alert"></use></svg>
						<p><strong><?php esc_html_e( 'Brawnbase found changes on this site that may not be yours.', 'brawnbase' ); ?></strong> <?php esc_html_e( 'Restore everything to restore the database as it was at the backup, with every file the backup holds in wp-content: uploads, plugins, themes, must-use plugins and drop-ins. A plugin, theme or must-use plugin added since the backup is moved aside into a copy you can delete: the result lists each one, to check.', 'brawnbase' ); ?> <a href="<?php echo esc_url( $brawnbase_dialog['security_url'] ); ?>"><?php esc_html_e( 'See what was found', 'brawnbase' ); ?></a></p>
					</div>
				<?php endif; ?>
				<p class="brawnbase-restore-flag" role="note" data-brawnbase-restore-field="vulnerability" hidden></p>
				<?php // `105.9az`: filled from the row's form when its files failed the cloud's chain check. ?>
				<p class="brawnbase-restore-flag" role="note" data-brawnbase-restore-field="files" hidden><strong data-brawnbase-restore-field="files-title"></strong> <span data-brawnbase-restore-field="files-body"></span></p>
				<fieldset class="brawnbase-restore-choices">
					<legend class="brawnbase-restore-heading"><?php esc_html_e( 'What should this restore keep?', 'brawnbase' ); ?></legend>
					<label class="brawnbase-restore-choice">
						<input type="radio" name="restore_mode" value="keep" />
						<span>
							<span class="brawnbase-restore-choice-title"><?php esc_html_e( 'Restore content, keep members and their activity', 'brawnbase' ); ?></span>
							<span class="brawnbase-meta"><?php esc_html_e( 'Pages, posts, design and settings are restored from the backup, with every file it holds in wp-content. Members, comments, orders and course progress stay as they are now.', 'brawnbase' ); ?></span>
						</span>
					</label>
					<label class="brawnbase-restore-choice">
						<input type="radio" name="restore_mode" value="everything" />
						<span>
							<span class="brawnbase-restore-choice-title"><?php esc_html_e( 'Restore everything', 'brawnbase' ); ?></span>
							<span class="brawnbase-meta"><?php esc_html_e( 'The whole database is restored from the backup, members and everything they did since included, with every file it holds in wp-content.', 'brawnbase' ); ?></span>
						</span>
					</label>
				</fieldset>
				<div class="brawnbase-restore-panel" data-brawnbase-restore-panel="keep">
					<div>
						<p class="brawnbase-restore-heading"><?php esc_html_e( 'Kept as it is now', 'brawnbase' ); ?></p>
						<p><?php echo esc_html( implode( ' · ', $brawnbase_dialog['kept_now'] ) ); ?></p>
					</div>
					<div>
						<p class="brawnbase-restore-heading"><?php esc_html_e( 'Back to the backup', 'brawnbase' ); ?></p>
						<p><?php esc_html_e( 'Pages, posts, courses and lessons · Design and settings · The uploads, plugins and themes it holds', 'brawnbase' ); ?></p>
					</div>
					<div>
						<p class="brawnbase-restore-heading"><?php esc_html_e( 'Never kept, whichever you choose', 'brawnbase' ); ?></p>
						<p><?php esc_html_e( 'Accounts that gained access to manage the site after this backup · Application passwords · Sign-ins: everyone signs in again, you included', 'brawnbase' ); ?></p>
					</div>
					<div class="brawnbase-restore-caution">
						<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
						<p>
							<span data-brawnbase-restore-field="no-files" hidden><?php esc_html_e( 'This backup has no copy of your files, so your plugins, themes and uploads stay as they are now, and what your plugins recorded comes back as it was in the backup.', 'brawnbase' ); ?></span>
							<span data-brawnbase-restore-field="versions"><?php esc_html_e( 'A plugin that changed version since this backup keeps nothing: what it recorded comes back as it was in the backup, and the result says which.', 'brawnbase' ); ?></span>
							<?php if ( array() !== $brawnbase_dialog['unknown_tables'] ) : ?>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: a list of database table names. */
										_n( 'Brawnbase doesn\'t know one table on this site, %s, so it comes back as it was too.', 'Brawnbase doesn\'t know these tables on this site, so they come back as they were too: %s.', count( $brawnbase_dialog['unknown_tables'] ), 'brawnbase' ),
										implode( ', ', $brawnbase_dialog['unknown_tables'] )
									)
								);
								?>
							<?php endif; ?>
						</p>
					</div>
				</div>
				<p class="brawnbase-restore-panel brawnbase-restore-replaces" data-brawnbase-restore-panel="everything" data-brawnbase-restore-field="note" hidden></p>
				<?php // `plans/phase_112.md` `112.1` (audit F11): fixed when the restore starts, true of both choices. ?>
				<?php require BRAWNBASE_DIR . 'templates/partial-restore-kept.php'; ?>
				<?php // `plans/phase_112.md` `112.5c`: true of both choices, so outside either panel. Every backup this dialog restores has a database (`docs/adr/0098` d10). ?>
				<p class="brawnbase-restore-closes">
					<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-lock"></use></svg>
					<span><?php echo esc_html( $brawnbase_dialog['site_closes'] ); ?></span>
				</p>
				<div class="brawnbase-restore-dialog-foot">
					<p class="brawnbase-meta"><?php esc_html_e( 'To keep a copy of the site as it is now, back up first.', 'brawnbase' ); ?></p>
					<button type="button" class="button" data-brawnbase-restore-cancel><?php esc_html_e( 'Cancel', 'brawnbase' ); ?></button>
					<button type="submit" class="button button-primary" data-brawnbase-restore-submit="keep"><?php esc_html_e( 'Restore and keep members', 'brawnbase' ); ?></button>
					<button type="submit" class="button button-primary brawnbase-button-destructive" data-brawnbase-restore-submit="everything" hidden><?php esc_html_e( 'Restore everything', 'brawnbase' ); ?></button>
				</div>
			</form>
		</dialog>
	<?php endif; ?>
</section>
