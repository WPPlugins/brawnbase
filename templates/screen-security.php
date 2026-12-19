<?php
/**
 * Security screen, rebuilt to the owner's canvas (`plans/phase_113.md`
 * `113.3`): the report's verdict and its count chip, four tiles
 * (vulnerabilities, file integrity, coverage, the plan's cadence), what needs
 * a look (advisories, the file fixes waiting, changed files), every component
 * the site runs, and how the checks work. Its states and their wording date
 * from Phase 12 (`12.8c`) and are kept.
 *
 * Three distinct hero states, never collapsed: `ok` ("no known issues",
 * earned only when the cloud's own `isVerifiedClean()` says so — see
 * `Modules\SiteScan\Public\Data\SiteScanReport`), `warn` (real findings),
 * and `unscanned` (never scanned, or scanned but the corpus behind it is
 * stale) — a never-scanned site has zero findings for the same reason a
 * genuinely clean one does, and this screen must not say the same thing for
 * both. A fourth state, `unavailable`, covers the cloud read itself failing
 * (including a credential predating `scan:access`) and suppresses the tiles,
 * the table and the explanation rather than rendering them empty: "every
 * reported component has a source of truth" is a claim, not a blank.
 *
 * A finding links WordPress.org's notice for its fix, never a vulnerability
 * vendor's advisory, and names its CVE numbers as plain text; the feed is
 * credited once, above the table (`docs/adr/0025` Amendment 2026-10-31).
 *
 * The canvas's *Check now* is not drawn: a check runs on the plan's schedule
 * and the cloud takes none from the site (owner, 2026-11-29; `plans/phase_105.md`
 * `105.9cl` adds one). *This change is mine* stays in Brawnbase, behind
 * *Review in Brawnbase*: it stops a file counting toward a pause, so a site
 * credential never records one (owner, 2026-11-29).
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
 *   hero_state: 'ok'|'warn'|'unscanned'|'unavailable',
 *   hero_heading: string,
 *   hero_body: string,
 *   hero_chip: array{label: string, tone: string}|null,
 *   stats: list<array{label: string, icon: string, tone: string, value: string, meta: string, note: array{label: string, tier: string}|null}>|null,
 *   findings: list<array{
 *     severity: 'critical'|'high'|'medium'|'low'|'none',
 *     severity_label: string,
 *     title: string,
 *     component_label: string,
 *     installed_version: string,
 *     component_type: string,
 *     component_slug: string,
 *     fixed_in: string|null,
 *     reference_links: list<array{label: string, url: string}>,
 *     cve_ids: list<string>,
 *     update: array{state: 'none'|'offer'|'covered'|'awaiting_starter'|'backing_up'|'updating'|'updated'|'put_back'|'not_put_back'|'update_failed'|'backup_failed'|'not_offered'|'incompatible'|'vendor'|'no_rights'|'file_mods_off', plugin_file: string, fixed_in: string, from_version: string, target_version: string, requires: string, last_backup: string, at: string, error: string, check: string, backup_id: string, via: string, report_id: string, pictures: array{before: array{status: string, failure: string, url: string}|null, after: array{status: string, failure: string, url: string}|null}|null, auto_update: array{toggle: string, url: string}, backup_running?: bool},
 *   }>,
 *   update_links: array{action_url: string, action: string, nonce_field: string, backup_url: string, plugins_url: string, check_url: string},
 *   findings_count: int,
 *   corpus_stale: bool,
 *   cadence_long_label: string|null,
 *   cadence_phrase: string|null,
 *   integrity_status: 'locked'|'active'|null,
 *   integrity_findings: list<array{path: string, component_label: string, tone: string, change_label: string, explanation: string, changes_url: string|null, fix: array{kind: 'core'|'plugin_update'|'plugin_upload'|'path_only'|'none', update_url: string|null, download_url: string|null, upload_url: string|null, version: string|null}}>,
 *   components: list<array{name: string, type_label: string, version: string, vulnerability: array{label: string, tone: string, detail: string}, integrity: array{label: string, tone: string, detail: string}|null}>,
 *   components_shown: int,
 *   components_integrity: bool,
 *   review_url: string,
 *   changes: array{path: string, component_label: string, diff_html: string, error: string, close_url: string}|null,
 * } $vm
 */

$brawnbase_hero_icon = 'warn' === $vm['hero_state'] ? 'shield-alert' : ( 'ok' === $vm['hero_state'] ? 'shield-check' : 'info' );
$brawnbase_new_tab   = __( '(opens in a new tab)', 'brawnbase' );
$brawnbase_tones     = array(
	'ok'      => 'brawnbase-tone-ok',
	'warn'    => 'brawnbase-tone-warn',
	'neutral' => 'brawnbase-tone-neutral',
);
$brawnbase_total     = count( $vm['components'] );
$brawnbase_table     = 'unavailable' !== $vm['hero_state'] && array() !== $vm['components'];
?>
<section class="brawnbase-screen brawnbase-security<?php echo $vm['active'] ? ' is-active' : ''; ?>" data-brawnbase-screen="security">

	<?php // `113.3`: *View changes* for one file, at the top, so the click lands on it. ?>
	<?php if ( null !== $vm['changes'] ) : ?>
		<div class="brawnbase-postbox brawnbase-changes" id="brawnbase-changes" tabindex="-1">
			<div class="brawnbase-history-head">
				<div>
					<h2 class="brawnbase-history-title">
						<?php
						echo '' !== $vm['changes']['path']
							? esc_html(
								sprintf(
									/* translators: %s: the file's path. */
									__( 'Changes to %s', 'brawnbase' ),
									$vm['changes']['path']
								)
							)
							: esc_html__( 'View changes', 'brawnbase' );
						?>
					</h2>
					<?php if ( '' !== $vm['changes']['component_label'] ) : ?>
						<p class="brawnbase-meta">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: the component the file belongs to, e.g. "WordPress core". */
								__( '%s, compared with its official release on WordPress.org, checked against its published checksum.', 'brawnbase' ),
								$vm['changes']['component_label']
							)
						);
						?>
						</p>
					<?php endif; ?>
				</div>
				<a class="button" href="<?php echo esc_url( $vm['changes']['close_url'] ); ?>"><?php esc_html_e( 'Close', 'brawnbase' ); ?></a>
			</div>
			<div class="brawnbase-postbox-inside">
				<?php if ( '' !== $vm['changes']['error'] ) : ?>
					<p class="brawnbase-gate-row"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg><span><?php echo esc_html( $vm['changes']['error'] ); ?></span></p>
				<?php else : ?>
					<?php // WordPress's own diff table (`wp_text_diff()`), as its revisions screen shows one. ?>
					<div class="brawnbase-diff"><?php echo wp_kses_post( $vm['changes']['diff_html'] ); ?></div>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php // Not yet checked (or unavailable) is information, not danger: neutral, never the red "not protected" treatment. ?>
	<div class="brawnbase-hero brawnbase-security-hero brawnbase-hero-<?php echo 'ok' === $vm['hero_state'] ? 'ok' : ( 'warn' === $vm['hero_state'] ? 'warn' : 'neutral' ); ?>">
		<div class="brawnbase-hero-icon" aria-hidden="true">
			<svg class="brawnbase-icon"><use href="#brawnbase-icon-<?php echo esc_attr( $brawnbase_hero_icon ); ?>"></use></svg>
		</div>
		<div class="brawnbase-hero-body">
			<h2 class="brawnbase-hero-title">
				<span><?php echo esc_html( $vm['hero_heading'] ); ?></span>
				<?php if ( null !== $vm['hero_chip'] ) : ?>
					<span class="brawnbase-status-chip <?php echo 'ok' === $vm['hero_chip']['tone'] ? 'brawnbase-status-completed' : 'brawnbase-status-failed'; ?>"><?php echo esc_html( $vm['hero_chip']['label'] ); ?></span>
				<?php endif; ?>
			</h2>
			<p><?php echo esc_html( $vm['hero_body'] ); ?></p>
		</div>
	</div>

	<?php if ( null !== $vm['stats'] ) : ?>
		<dl class="brawnbase-tiles">
			<?php foreach ( $vm['stats'] as $brawnbase_tile ) : ?>
				<div class="brawnbase-tile">
					<dt class="brawnbase-tile-label">
						<span class="brawnbase-tile-icon <?php echo esc_attr( $brawnbase_tones[ $brawnbase_tile['tone'] ] ?? 'brawnbase-tone-neutral' ); ?>" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-<?php echo esc_attr( $brawnbase_tile['icon'] ); ?>"></use></svg></span>
						<?php echo esc_html( $brawnbase_tile['label'] ); ?>
					</dt>
					<dd class="brawnbase-tile-value"><?php echo esc_html( $brawnbase_tile['value'] ); ?></dd>
					<dd class="brawnbase-meta"><?php echo esc_html( $brawnbase_tile['meta'] ); ?></dd>
					<?php if ( null !== $brawnbase_tile['note'] ) : ?>
						<dd class="brawnbase-tile-note">
							<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-lock"></use></svg>
							<span>
								<?php echo esc_html( $brawnbase_tile['note']['label'] ); ?>
								<?php if ( '' !== $brawnbase_tile['note']['tier'] ) : ?>
									<span class="brawnbase-tier-badge-inline"><?php echo esc_html( $brawnbase_tile['note']['tier'] ); ?></span>
								<?php endif; ?>
							</span>
						</dd>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</dl>
	<?php endif; ?>

	<?php if ( array() !== $vm['findings'] ) : ?>
		<div class="brawnbase-postbox">
			<div class="brawnbase-history-head">
				<div>
					<h2 class="brawnbase-history-title"><?php esc_html_e( 'Vulnerabilities', 'brawnbase' ); ?></h2>
					<p class="brawnbase-meta"><?php esc_html_e( 'Known issues in the versions this site runs, most severe first.', 'brawnbase' ); ?></p>
				</div>
				<span class="brawnbase-status-chip brawnbase-status-failed"><?php echo esc_html( number_format_i18n( $vm['findings_count'] ) ); ?></span>
			</div>
			<div class="brawnbase-postbox-inside brawnbase-postbox-inside-flush">
				<?php foreach ( $vm['findings'] as $brawnbase_finding ) : ?>
					<?php // `105.9cm`: the row and what WordPress can do about it from here. ?>
					<?php
					Brawnbase_Settings_Page::render_template(
						'partial-finding-row',
						array(
							'finding' => $brawnbase_finding,
							'links'   => $vm['update_links'],
						)
					);
					?>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( 'active' === $vm['integrity_status'] && array() !== $vm['integrity_findings'] ) : ?>
		<div class="brawnbase-postbox">
			<div class="brawnbase-history-head">
				<div>
					<h2 class="brawnbase-history-title"><?php esc_html_e( 'Changed files', 'brawnbase' ); ?></h2>
					<p class="brawnbase-meta"><?php esc_html_e( 'Files that differ from their official release, and where to restore WordPress\'s own copy. Mark one as your own change in Brawnbase.', 'brawnbase' ); ?></p>
				</div>
				<a class="brawnbase-link" href="<?php echo esc_url( $vm['review_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Review in Brawnbase', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
			</div>
			<div class="brawnbase-postbox-inside brawnbase-postbox-inside-flush">
				<?php foreach ( $vm['integrity_findings'] as $brawnbase_index => $brawnbase_finding ) : ?>
					<?php $brawnbase_path_id = 'brawnbase-integrity-path-' . (int) $brawnbase_index; ?>
					<div class="brawnbase-finding-row">
						<span class="brawnbase-status-chip brawnbase-severity-<?php echo esc_attr( 'caution' === $brawnbase_finding['tone'] ? 'medium' : 'critical' ); ?>"><?php echo esc_html( $brawnbase_finding['change_label'] ); ?></span>
						<div class="brawnbase-finding-body">
							<p class="brawnbase-finding-title brawnbase-path" id="<?php echo esc_attr( $brawnbase_path_id ); ?>"><?php echo esc_html( $brawnbase_finding['path'] ); ?></p>
							<p class="brawnbase-finding-meta"><?php echo esc_html( $brawnbase_finding['component_label'] ); ?></p>
							<p class="brawnbase-finding-fix"><?php echo esc_html( $brawnbase_finding['explanation'] ); ?></p>
							<?php
							// `plans/phase_112.md` `112.6`: WordPress's own screen fixes the file; this plugin writes nothing into core or another plugin's folder.
							$brawnbase_fix = $brawnbase_finding['fix'];
							?>
							<?php if ( 'core' === $brawnbase_fix['kind'] ) : ?>
								<p class="brawnbase-finding-fix" data-brawnbase-fix="core">
									<?php esc_html_e( 'Re-install WordPress from Dashboard → Updates. It restores every core file from the official release and deletes files left over from older versions.', 'brawnbase' ); ?>
									<?php if ( null !== $brawnbase_fix['update_url'] ) : ?>
										<a href="<?php echo esc_url( $brawnbase_fix['update_url'] ); ?>" aria-describedby="<?php echo esc_attr( $brawnbase_path_id ); ?>"><?php esc_html_e( 'Open Updates', 'brawnbase' ); ?></a>
									<?php else : ?>
										<?php esc_html_e( 'Ask someone who can update WordPress on this site to do it.', 'brawnbase' ); ?>
									<?php endif; ?>
								</p>
							<?php elseif ( 'plugin_update' === $brawnbase_fix['kind'] ) : ?>
								<p class="brawnbase-finding-fix" data-brawnbase-fix="plugin_update">
									<?php esc_html_e( 'A newer version is available. Updating replaces the plugin’s whole folder with the copy from WordPress.org.', 'brawnbase' ); ?>
									<?php if ( null !== $brawnbase_fix['update_url'] ) : ?>
										<a href="<?php echo esc_url( $brawnbase_fix['update_url'] ); ?>" aria-describedby="<?php echo esc_attr( $brawnbase_path_id ); ?>"><?php esc_html_e( 'Open Updates', 'brawnbase' ); ?></a>
									<?php else : ?>
										<?php esc_html_e( 'Ask someone who can update plugins on this site to do it.', 'brawnbase' ); ?>
									<?php endif; ?>
								</p>
							<?php elseif ( 'plugin_upload' === $brawnbase_fix['kind'] ) : ?>
								<p class="brawnbase-finding-fix" data-brawnbase-fix="plugin_upload">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: the plugin's installed version. */
											__( 'Download version %s from WordPress.org, upload it under Plugins → Add New Plugin → Upload Plugin, and choose “Replace current with uploaded”. That replaces the plugin’s whole folder with the copy from WordPress.org.', 'brawnbase' ),
											(string) $brawnbase_fix['version']
										)
									);
									?>
									<a href="<?php echo esc_url( (string) $brawnbase_fix['download_url'] ); ?>" aria-describedby="<?php echo esc_attr( $brawnbase_path_id ); ?>"><?php esc_html_e( 'Download', 'brawnbase' ); ?></a>
									<?php if ( null !== $brawnbase_fix['upload_url'] ) : ?>
										<a href="<?php echo esc_url( $brawnbase_fix['upload_url'] ); ?>" aria-describedby="<?php echo esc_attr( $brawnbase_path_id ); ?>"><?php esc_html_e( 'Upload Plugin', 'brawnbase' ); ?></a>
									<?php else : ?>
										<?php esc_html_e( 'Ask someone who can install plugins on this site to upload it.', 'brawnbase' ); ?>
									<?php endif; ?>
								</p>
							<?php endif; ?>
						</div>
						<?php if ( null !== $brawnbase_finding['changes_url'] ) : ?>
							<div class="brawnbase-actions">
								<a class="button" href="<?php echo esc_url( $brawnbase_finding['changes_url'] ); ?>" aria-describedby="<?php echo esc_attr( $brawnbase_path_id ); ?>"><?php esc_html_e( 'View changes', 'brawnbase' ); ?></a>
							</div>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( $brawnbase_table ) : ?>
		<div class="brawnbase-postbox brawnbase-history brawnbase-components" data-brawnbase-components="<?php echo esc_attr( (string) $vm['components_shown'] ); ?>">
			<div class="brawnbase-history-head">
				<div>
					<h2 class="brawnbase-history-title"><?php esc_html_e( 'Components', 'brawnbase' ); ?></h2>
					<p class="brawnbase-meta"><?php esc_html_e( 'What was checked, and against what.', 'brawnbase' ); ?></p>
				</div>
			</div>
			<div class="brawnbase-postbox-inside brawnbase-postbox-inside-flush">
				<?php // `widefat` without `wp-list-table`, as the backup history (`12.10a`); below 782px `admin.css` draws each row as a card. ?>
				<table class="widefat brawnbase-table brawnbase-components-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Component', 'brawnbase' ); ?></th>
							<th scope="col" class="brawnbase-col-type"><?php esc_html_e( 'Type', 'brawnbase' ); ?></th>
							<th scope="col" class="brawnbase-col-version"><?php esc_html_e( 'Version', 'brawnbase' ); ?></th>
							<th scope="col" class="brawnbase-col-vulnerability"><?php esc_html_e( 'Vulnerabilities', 'brawnbase' ); ?></th>
							<?php if ( $vm['components_integrity'] ) : ?>
								<th scope="col" class="brawnbase-col-integrity"><?php esc_html_e( 'File integrity', 'brawnbase' ); ?></th>
							<?php endif; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $vm['components'] as $brawnbase_index => $brawnbase_component ) : ?>
							<tr<?php echo $brawnbase_index >= $vm['components_shown'] ? ' data-brawnbase-component-extra' : ''; ?>>
								<th scope="row" class="brawnbase-component-name"><?php echo esc_html( $brawnbase_component['name'] ); ?></th>
								<td class="brawnbase-meta"><?php echo esc_html( $brawnbase_component['type_label'] ); ?></td>
								<td class="brawnbase-version-cell"><?php echo esc_html( $brawnbase_component['version'] ); ?></td>
								<td>
									<span class="brawnbase-state-chip <?php echo esc_attr( $brawnbase_tones[ $brawnbase_component['vulnerability']['tone'] ] ?? 'brawnbase-tone-neutral' ); ?>">
										<?php if ( 'ok' === $brawnbase_component['vulnerability']['tone'] ) : ?>
											<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-check"></use></svg>
										<?php endif; ?>
										<?php echo esc_html( $brawnbase_component['vulnerability']['label'] ); ?>
									</span>
									<?php if ( '' !== $brawnbase_component['vulnerability']['detail'] ) : ?>
										<span class="brawnbase-meta brawnbase-state-detail"><?php echo esc_html( $brawnbase_component['vulnerability']['detail'] ); ?></span>
									<?php endif; ?>
								</td>
								<?php if ( $vm['components_integrity'] ) : ?>
									<td>
										<?php if ( null !== $brawnbase_component['integrity'] ) : ?>
											<span class="brawnbase-state-chip <?php echo esc_attr( $brawnbase_tones[ $brawnbase_component['integrity']['tone'] ] ?? 'brawnbase-tone-neutral' ); ?>">
												<?php if ( 'ok' === $brawnbase_component['integrity']['tone'] ) : ?>
													<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-check"></use></svg>
												<?php endif; ?>
												<?php echo esc_html( $brawnbase_component['integrity']['label'] ); ?>
											</span>
											<?php if ( '' !== $brawnbase_component['integrity']['detail'] ) : ?>
												<span class="brawnbase-meta brawnbase-state-detail"><?php echo esc_html( $brawnbase_component['integrity']['detail'] ); ?></span>
											<?php endif; ?>
										<?php endif; ?>
									</td>
								<?php endif; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php // Every row is in the page; `admin.js` folds those past the canvas's count behind *Show all*, so without it every component shows. ?>
			<div class="brawnbase-history-foot">
				<p class="brawnbase-meta" data-brawnbase-components-count data-brawnbase-components-all="<?php echo esc_attr( sprintf( /* translators: %s: how many components the site runs. */ _n( 'Showing %s component', 'Showing all %s components', $brawnbase_total, 'brawnbase' ), number_format_i18n( $brawnbase_total ) ) ); ?>">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: how many components the site runs. */
						_n( 'Showing %s component', 'Showing all %s components', $brawnbase_total, 'brawnbase' ),
						number_format_i18n( $brawnbase_total )
					)
				);
				?>
				</p>
				<?php if ( $brawnbase_total > $vm['components_shown'] ) : ?>
					<button type="button" class="button" hidden data-brawnbase-components-show-all data-brawnbase-components-some="<?php echo esc_attr( sprintf( /* translators: 1: how many components are listed, 2: how many the site runs. */ __( 'Showing %1$s of %2$s components', 'brawnbase' ), number_format_i18n( $vm['components_shown'] ), number_format_i18n( $brawnbase_total ) ) ); ?>">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: how many components the site runs. */
							__( 'Show all %s', 'brawnbase' ),
							number_format_i18n( $brawnbase_total )
						)
					);
					?>
					</button>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php // Wherever the headline has issues to name, so a changed file alone never hides it (`113.5b`). ?>
	<?php if ( $vm['corpus_stale'] && 'warn' === $vm['hero_state'] ) : ?>
		<p class="description brawnbase-corpus-stale-note">
			<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg>
			<?php esc_html_e( 'The vulnerability data behind these results hasn’t refreshed recently — a fresh check is due shortly.', 'brawnbase' ); ?>
		</p>
	<?php endif; ?>

	<?php if ( 'unavailable' !== $vm['hero_state'] && null !== $vm['cadence_long_label'] ) : ?>
		<div class="brawnbase-postbox brawnbase-how-checks">
			<div>
				<h2 class="brawnbase-history-title"><?php esc_html_e( 'How checks work', 'brawnbase' ); ?></h2>
				<p class="brawnbase-meta">
					<?php
					// The canvas's sentence, with the plan's own cadence; an older cloud sent no phrase.
					$brawnbase_when = $vm['cadence_phrase'] ?? __( 'on your plan’s schedule', 'brawnbase' );
					echo esc_html(
						'active' === $vm['integrity_status']
							/* translators: %s: how often checks run, such as "every day". */
							? sprintf( __( 'Brawnbase compares each component and version against a public vulnerability database %s, and compares files with their official release where a source exists.', 'brawnbase' ), $brawnbase_when )
							/* translators: %s: how often checks run, such as "every day". */
							: sprintf( __( 'Brawnbase compares each component and version against a public vulnerability database %s.', 'brawnbase' ), $brawnbase_when )
					);
					?>
				</p>
			</div>
			<div>
				<ul class="brawnbase-how-checks-list">
					<li><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-check"></use></svg><?php echo esc_html( $vm['cadence_long_label'] ); ?></li>
					<?php if ( 'active' === $vm['integrity_status'] ) : ?>
						<li><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-check"></use></svg><?php esc_html_e( 'File integrity against official releases', 'brawnbase' ); ?></li>
					<?php endif; ?>
				</ul>
			</div>
		</div>
	<?php endif; ?>
</section>
