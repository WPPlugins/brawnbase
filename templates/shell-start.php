<?php
/**
 * The plugin's shell (`docs/adr/0088` d1, keystone approved 2026-10-15,
 * `plans/phase_12.md` `12.10a`): the shared page header, then a navigation
 * rail over the main pane. Every screen template renders inside `.brawnbase-main`
 * below; only the screen matching `$vm['active_tab']` starts visible —
 * `assets/js/admin.js` toggles the rest client-side without a reload, and a
 * bare `?tab=` query arg (read server-side in
 * `Brawnbase_Settings_Page::render_connected()`) is the no-JS fallback, so
 * every tab is reachable either way.
 *
 * The rail is navigation and the account's storage pool; the site, its
 * workspace and the plan sit in the header (`partial-page-header.php`, via
 * `$vm['header']`).
 *
 * Escaping happens here, at output time, for every value the calling class
 * computed as plain data — this file (plus the other `templates/*.php`
 * partials) is the ONE place this plugin echoes HTML.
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
 *   active_tab: string,
 *   header: array{tier_name: string, manage_plan_url: string, dashboard_url: string, paused_chip: string, site_address: string, workspace_name: string},
 *   support_url: string,
 *   nav: list<array{tab: string, label: string, icon: string, badge?: string, badge_tone?: string, menu_bubble?: string|null}>,
 *   storage_pool: array{used: string, of: string, pct: int, uncapped: bool, near_limit: bool, billing_label: string, billing_url: string}|null,
 *   notice: string|null,
 *   error: string|null,
 * } $vm
 */
?>
<div class="wrap brawnbase brawnbase-shell">
	<?php require BRAWNBASE_DIR . 'templates/partial-page-header.php'; ?>
	<?php require BRAWNBASE_DIR . 'templates/partial-flash-notices.php'; ?>

	<div class="brawnbase-app">
		<div class="brawnbase-rail">
		<nav class="brawnbase-nav" aria-label="<?php esc_attr_e( 'Brawnbase sections', 'brawnbase' ); ?>">
			<?php foreach ( $vm['nav'] as $brawnbase_item ) : ?>
				<a
					class="brawnbase-nav-item"
					href="<?php echo esc_url( add_query_arg( 'tab', $brawnbase_item['tab'] ) ); ?>"
					data-brawnbase-tab="<?php echo esc_attr( $brawnbase_item['tab'] ); ?>"
					<?php if ( isset( $brawnbase_item['menu_bubble'] ) ) : ?>
						data-brawnbase-menu-bubble="<?php echo esc_attr( $brawnbase_item['menu_bubble'] ); ?>"
					<?php endif; ?>
					<?php echo $brawnbase_item['tab'] === $vm['active_tab'] ? 'aria-current="page"' : ''; ?>
				>
					<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-<?php echo esc_attr( $brawnbase_item['icon'] ); ?>"></use></svg>
					<span><?php echo esc_html( $brawnbase_item['label'] ); ?></span>
					<?php if ( ! empty( $brawnbase_item['badge'] ) ) : ?>
						<span class="brawnbase-nav-badge<?php echo ! empty( $brawnbase_item['badge_tone'] ) ? ' brawnbase-nav-badge-' . esc_attr( $brawnbase_item['badge_tone'] ) : ''; ?>"><?php echo esc_html( $brawnbase_item['badge'] ); ?></span>
					<?php endif; ?>
				</a>
			<?php endforeach; ?>
		</nav>
		<?php // `plans/phase_113.md` `113.1`: the account's one storage pool, on every tab, since backups and assets both fill it. ?>
		<?php if ( null !== $vm['storage_pool'] ) : ?>
			<?php $brawnbase_pool = $vm['storage_pool']; ?>
			<div class="brawnbase-pool">
				<p class="brawnbase-pool-label"><?php esc_html_e( 'Storage pool', 'brawnbase' ); ?></p>
				<p class="brawnbase-pool-figure"><strong><?php echo esc_html( $brawnbase_pool['used'] ); ?></strong> <?php echo esc_html( $brawnbase_pool['of'] ); ?></p>
				<?php if ( ! $brawnbase_pool['uncapped'] ) : ?>
					<div class="brawnbase-progress<?php echo $brawnbase_pool['near_limit'] ? ' brawnbase-progress-warn' : ''; ?>" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: percentage of storage used. */ __( '%d%% of storage used', 'brawnbase' ), $brawnbase_pool['pct'] ) ); ?>"><div class="brawnbase-progress-bar" style="width:<?php echo esc_attr( (string) $brawnbase_pool['pct'] ); ?>%"></div></div>
				<?php endif; ?>
				<p class="brawnbase-meta"><?php esc_html_e( 'Backups and assets share one pool.', 'brawnbase' ); ?></p>
				<?php if ( '' !== $brawnbase_pool['billing_label'] ) : ?>
					<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_pool['billing_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $brawnbase_pool['billing_label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'brawnbase' ); ?></span></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		</div>

		<div class="brawnbase-main" id="brawnbase-main">
