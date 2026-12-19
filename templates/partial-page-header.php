<?php
/**
 * The page chrome every screen opens with: the icon sprite, the header bar
 * (the mark and the page's one `<h1>`, then the site, the plan and a way into
 * Brawnbase once connected), and the frame every screen sits in, which opens
 * with the `wp-header-end` marker. WordPress moves every `.notice` to just
 * after that marker, so notices always sit under the header and above the
 * screen (`docs/adr/0088` d1: notices stay WordPress's). The including
 * template closes the frame (`plans/phase_113.md` `113.5b`).
 *
 * Shared by `shell-start.php` and the three not-connected screens. Reads
 * `$vm['header']` when the calling screen sets it:
 *
 * array{
 *   tier_name: string,
 *   manage_plan_url: string,
 *   dashboard_url: string,
 *   paused_chip: string,
 *   site_address: string,
 *   workspace_name: string,
 * }|null
 *
 * `paused_chip` is non-empty while the site is paused (`12.10a`), so the pause
 * shows on every tab, not only the screens whose actions it refuses.
 *
 * `$vm['support_url']`, when the calling screen sets it, is the "Get help"
 * link (`plans/phase_21.md` `21.5a`). It sits apart from `header` because
 * the two error screens set it without one: a connection is still stored
 * there, and a person stuck on one is who most needs it.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$brawnbase_header      = isset( $vm['header'] ) && is_array( $vm['header'] ) ? $vm['header'] : null;
$brawnbase_support_url = isset( $vm['support_url'] ) && is_string( $vm['support_url'] ) ? $vm['support_url'] : '';
?>
<?php require BRAWNBASE_DIR . 'templates/partial-icon-sprite.php'; ?>
<?php $brawnbase_version = Brawnbase_Settings_Page::version_chip(); ?>
<div class="brawnbase-header">
	<div class="brawnbase-header-inner">
	<div class="brawnbase-header-start">
		<h1 class="brawnbase-brand"><span class="brawnbase-rail-mark" aria-hidden="true"></span><span class="brawnbase-wordmark" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Brawnbase', 'brawnbase' ); ?></span></h1>
		<?php // `plans/phase_113.md` `113.1`: the running version, and whether WordPress's update check found a newer one. ?>
		<span class="brawnbase-version" data-brawnbase-version>
			<code><?php echo esc_html( 'v' . $brawnbase_version['version'] ); ?></code>
			<?php if ( '' === $brawnbase_version['update_version'] ) : ?>
				<span class="brawnbase-version-state brawnbase-version-latest"><?php esc_html_e( 'Latest', 'brawnbase' ); ?></span>
			<?php elseif ( '' !== $brawnbase_version['update_url'] ) : ?>
				<a class="brawnbase-version-state brawnbase-version-update" href="<?php echo esc_url( $brawnbase_version['update_url'] ); ?>"><?php echo esc_html( sprintf( /* translators: %s: a version number, e.g. "1.3.1". */ __( 'Update to %s', 'brawnbase' ), $brawnbase_version['update_version'] ) ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-chevron-right"></use></svg></a>
			<?php else : ?>
				<span class="brawnbase-version-state brawnbase-version-update"><?php echo esc_html( sprintf( /* translators: %s: a version number, e.g. "1.3.1". */ __( '%s available', 'brawnbase' ), $brawnbase_version['update_version'] ) ); ?></span>
			<?php endif; ?>
		</span>
	</div>
	<?php // `113.5b`: which site this is and where it is connected, as the canvas's header says. ?>
	<?php if ( null !== $brawnbase_header ) : ?>
		<p class="brawnbase-header-site">
			<strong><?php echo esc_html( $brawnbase_header['site_address'] ); ?></strong>
			<span class="brawnbase-header-connected">
			<?php
			echo wp_kses(
				'' === $brawnbase_header['workspace_name']
					? __( 'Connected to Brawnbase', 'brawnbase' )
					: sprintf(
						/* translators: %s: the name of the Brawnbase workspace the site is connected to. */
						__( 'Connected to <strong>%s</strong> workspace', 'brawnbase' ),
						esc_html( $brawnbase_header['workspace_name'] )
					),
				array( 'strong' => array() )
			);
			?>
			</span>
		</p>
	<?php endif; ?>
	<?php if ( null !== $brawnbase_header || '' !== $brawnbase_support_url ) : ?>
		<div class="brawnbase-header-aside">
			<?php if ( null !== $brawnbase_header ) : ?>
				<?php if ( '' !== $brawnbase_header['paused_chip'] ) : ?>
					<span class="brawnbase-status-chip brawnbase-status-paused"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-pause"></use></svg><?php echo esc_html( $brawnbase_header['paused_chip'] ); ?></span>
				<?php endif; ?>
				<?php if ( '' !== $brawnbase_header['tier_name'] ) : ?>
					<span class="brawnbase-chip-static brawnbase-plan-chip"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-shield-check"></use></svg>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: the plan's name, e.g. "Free" or "Integrity+". */
								__( '%s plan', 'brawnbase' ),
								$brawnbase_header['tier_name']
							)
						);
						?>
					</span>
					<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_header['manage_plan_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage plan', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'brawnbase' ); ?></span></a>
				<?php endif; ?>
				<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_header['dashboard_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in Brawnbase', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'brawnbase' ); ?></span></a>
			<?php endif; ?>
			<?php if ( '' !== $brawnbase_support_url ) : ?>
				<?php require BRAWNBASE_DIR . 'templates/partial-support-link.php'; ?>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	</div>
</div>
<div class="brawnbase-frame">
<hr class="wp-header-end" />
