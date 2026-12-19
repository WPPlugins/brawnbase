<?php
/**
 * Roadmap & what's new, rebuilt to the owner's canvas (`plans/phase_113.md`
 * `113.4`, the owner's rulings of 2026-11-30): what Brawnbase has shipped,
 * is building and has planned, as three columns with a filter, and what
 * changed in this plugin, from its own changelog.
 *
 * Every card is a published announcement from the cloud's feed
 * (`Brawnbase_Cloud_Client::product_updates_feed()`), staff-authored and
 * shared with the dashboard's *What's New* (`docs/adr/0013` decision 3),
 * never one this template invents. A card names what is shipped or planned
 * and never offers to sell it (WordPress.org's guideline 5). An in-progress
 * or planned card carries no date: a target that slips is a broken promise.
 *
 * *Suggest a feature* opens a support request for this site in Brawnbase,
 * the same destination as *Get help*; Brawnbase has no feature board.
 *
 * Three states, never collapsed: the feed could not be read (`unavailable`),
 * it answered with nothing published, or it has announcements. The
 * changelog is local and shows in all three.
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
 *     active: bool,
 *     unavailable: bool,
 *     total: int,
 *     newest: int,
 *     published: list<int>,
 *     columns: list<array{kind: string, title: string, empty: string, items: list<array{area: string, title: string, body: string, link: string|null, date: string}>}>,
 *     suggest_url: string,
 *     changelog: list<array{version: string, entries: list<array{tag: string, text: string}>}>|null,
 *     version: array{version: string, update_version: string, update_url: string},
 * } $vm
 */

$brawnbase_new_tab  = __( '(opens in a new tab)', 'brawnbase' );
$brawnbase_tag_text = array(
	'new'      => __( 'New', 'brawnbase' ),
	'improved' => __( 'Improved', 'brawnbase' ),
	'fixed'    => __( 'Fixed', 'brawnbase' ),
	'changed'  => __( 'Changed', 'brawnbase' ),
);
// A gain is green. A change the owner must know about that is not a gain (a limit, a removal, a changed default) wears the notice tone, never New's.
$brawnbase_tag_tone = array(
	'new'      => 'brawnbase-status-completed',
	'improved' => 'brawnbase-tone-neutral',
	'fixed'    => 'brawnbase-tone-neutral',
	'changed'  => 'brawnbase-status-incomplete',
);
?>
<section class="brawnbase-screen brawnbase-roadmap<?php echo $vm['active'] ? ' is-active' : ''; ?>" data-brawnbase-screen="roadmap" data-brawnbase-roadmap-newest="<?php echo esc_attr( (string) $vm['newest'] ); ?>">
	<div class="brawnbase-page-head">
		<div class="brawnbase-page-head-text">
			<h2 class="brawnbase-page-title"><?php esc_html_e( 'Roadmap & what\'s new', 'brawnbase' ); ?></h2>
			<p class="brawnbase-meta"><?php esc_html_e( 'What\'s shipped and what\'s really coming: an honest list, not everything we\'ve considered.', 'brawnbase' ); ?></p>
		</div>
		<?php if ( '' !== $vm['suggest_url'] ) : ?>
			<a class="button" href="<?php echo esc_url( $vm['suggest_url'] ); ?>" target="_blank" rel="noopener noreferrer"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-sparkle"></use></svg><?php esc_html_e( 'Suggest a feature', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
		<?php endif; ?>
	</div>

	<?php if ( $vm['unavailable'] ) : ?>
		<div class="brawnbase-postbox">
			<div class="brawnbase-empty-panel">
				<div class="brawnbase-empty-icon" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-map"></use></svg></div>
				<h2><?php esc_html_e( 'Nothing to show right now', 'brawnbase' ); ?></h2>
				<p><?php esc_html_e( "Brawnbase couldn't be reached for the latest roadmap. Nothing about your site has changed — this will refresh the next time the page loads.", 'brawnbase' ); ?></p>
			</div>
		</div>
	<?php elseif ( 0 === $vm['total'] ) : ?>
		<div class="brawnbase-postbox">
			<div class="brawnbase-empty-panel">
				<div class="brawnbase-empty-icon" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-map"></use></svg></div>
				<h2><?php esc_html_e( 'The first roadmap update is on its way', 'brawnbase' ); ?></h2>
				<p><?php esc_html_e( 'Brawnbase posts what\'s shipped and what\'s next right here, as it happens. In the meantime, tell us what would help your site most.', 'brawnbase' ); ?></p>
				<p class="brawnbase-roadmap-empty-actions">
					<?php if ( '' !== $vm['suggest_url'] ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( $vm['suggest_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Suggest a feature', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
					<?php endif; ?>
					<a class="button" href="#brawnbase-whats-new"><?php esc_html_e( 'Read the changelog', 'brawnbase' ); ?></a>
				</p>
			</div>
		</div>
	<?php else : ?>
		<?php // Native radios, as the Backup tab's history filter: the arrow keys move between them and a screen reader names the group. `admin.css` hides the columns the checked radio leaves out. ?>
		<fieldset class="brawnbase-segmented brawnbase-roadmap-filter" data-brawnbase-roadmap-filter>
			<legend class="screen-reader-text"><?php esc_html_e( 'Show', 'brawnbase' ); ?></legend>
			<label><input type="radio" name="brawnbase-roadmap-filter" value="all" checked /><span><?php esc_html_e( 'All', 'brawnbase' ); ?> <span class="brawnbase-roadmap-count"><?php echo esc_html( number_format_i18n( $vm['total'] ) ); ?></span></span></label>
			<?php foreach ( $vm['columns'] as $brawnbase_column ) : ?>
				<label><input type="radio" name="brawnbase-roadmap-filter" value="<?php echo esc_attr( $brawnbase_column['kind'] ); ?>" /><span><?php echo esc_html( $brawnbase_column['title'] ); ?> <span class="brawnbase-roadmap-count"><?php echo esc_html( number_format_i18n( count( $brawnbase_column['items'] ) ) ); ?></span></span></label>
			<?php endforeach; ?>
		</fieldset>

		<div class="brawnbase-roadmap-board">
			<?php foreach ( $vm['columns'] as $brawnbase_column ) : ?>
				<section class="brawnbase-roadmap-column brawnbase-roadmap-column-<?php echo esc_attr( $brawnbase_column['kind'] ); ?>" data-brawnbase-roadmap-column="<?php echo esc_attr( $brawnbase_column['kind'] ); ?>" aria-labelledby="brawnbase-roadmap-<?php echo esc_attr( $brawnbase_column['kind'] ); ?>">
					<div class="brawnbase-roadmap-column-head">
						<span class="brawnbase-roadmap-dot" aria-hidden="true"></span>
						<h3 id="brawnbase-roadmap-<?php echo esc_attr( $brawnbase_column['kind'] ); ?>"><?php echo esc_html( $brawnbase_column['title'] ); ?></h3>
						<span class="brawnbase-meta brawnbase-roadmap-count"><?php echo esc_html( number_format_i18n( count( $brawnbase_column['items'] ) ) ); ?></span>
					</div>
					<?php if ( array() === $brawnbase_column['items'] ) : ?>
						<p class="brawnbase-meta brawnbase-roadmap-column-empty"><?php echo esc_html( $brawnbase_column['empty'] ); ?></p>
					<?php endif; ?>
					<?php foreach ( $brawnbase_column['items'] as $brawnbase_item ) : ?>
						<article class="brawnbase-roadmap-card">
							<?php if ( '' !== $brawnbase_item['area'] || '' !== $brawnbase_item['date'] ) : ?>
								<div class="brawnbase-roadmap-card-meta">
									<?php if ( '' !== $brawnbase_item['area'] ) : ?>
										<span class="brawnbase-status-chip brawnbase-tone-neutral"><?php echo esc_html( $brawnbase_item['area'] ); ?></span>
									<?php endif; ?>
									<?php if ( '' !== $brawnbase_item['date'] ) : ?>
										<span class="brawnbase-meta brawnbase-roadmap-date"><?php echo esc_html( $brawnbase_item['date'] ); ?></span>
									<?php endif; ?>
								</div>
							<?php endif; ?>
							<h4 class="brawnbase-roadmap-title"><?php echo esc_html( $brawnbase_item['title'] ); ?></h4>
							<p class="brawnbase-meta"><?php echo esc_html( $brawnbase_item['body'] ); ?></p>
							<?php if ( null !== $brawnbase_item['link'] ) : ?>
								<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_item['link'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
							<?php endif; ?>
						</article>
					<?php endforeach; ?>
				</section>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<section class="brawnbase-postbox brawnbase-whats-new" id="brawnbase-whats-new" aria-labelledby="brawnbase-whats-new-title" tabindex="-1">
		<div class="brawnbase-whats-new-head">
			<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-sparkle"></use></svg>
			<h3 class="brawnbase-postbox-title" id="brawnbase-whats-new-title"><?php esc_html_e( 'What\'s new in this plugin', 'brawnbase' ); ?></h3>
			<?php // WordPress's own update check says a newer version exists, never why (`113.1`'s version chip). ?>
			<?php if ( '' === $vm['version']['update_version'] ) : ?>
				<span class="brawnbase-status-chip brawnbase-tone-accent"><?php esc_html_e( 'You\'re up to date', 'brawnbase' ); ?></span>
			<?php elseif ( '' !== $vm['version']['update_url'] ) : ?>
				<a class="brawnbase-status-chip brawnbase-status-incomplete brawnbase-whats-new-update" href="<?php echo esc_url( $vm['version']['update_url'] ); ?>">
					<?php
					/* translators: %s: the newer version number, e.g. 1.4.0. */
					echo esc_html( sprintf( __( 'Update to %s', 'brawnbase' ), $vm['version']['update_version'] ) );
					?>
				</a>
			<?php else : ?>
				<span class="brawnbase-status-chip brawnbase-status-incomplete">
					<?php
					/* translators: %s: the newer version number, e.g. 1.4.0. */
					echo esc_html( sprintf( __( '%s is available', 'brawnbase' ), $vm['version']['update_version'] ) );
					?>
				</span>
			<?php endif; ?>
		</div>
		<div class="brawnbase-postbox-inside brawnbase-postbox-inside-flush">
			<?php if ( empty( $vm['changelog'] ) ) : ?>
				<p class="brawnbase-meta brawnbase-whats-new-unread"><?php esc_html_e( 'This plugin\'s changelog can\'t be shown here. WordPress\'s Plugins screen lists it under View details.', 'brawnbase' ); ?></p>
			<?php else : ?>
				<?php foreach ( $vm['changelog'] as $brawnbase_release ) : ?>
					<div class="brawnbase-whats-new-row">
						<p class="brawnbase-whats-new-version">
							<?php echo esc_html( $brawnbase_release['version'] ); ?>
							<?php if ( $brawnbase_release['version'] === $vm['version']['version'] ) : ?>
								<span class="brawnbase-meta"><?php esc_html_e( 'Installed', 'brawnbase' ); ?></span>
							<?php endif; ?>
						</p>
						<ul class="brawnbase-whats-new-entries">
							<?php foreach ( $brawnbase_release['entries'] as $brawnbase_entry ) : ?>
								<li>
									<?php if ( isset( $brawnbase_tag_text[ $brawnbase_entry['tag'] ] ) ) : ?>
										<span class="brawnbase-status-chip <?php echo esc_attr( $brawnbase_tag_tone[ $brawnbase_entry['tag'] ] ); ?>"><?php echo esc_html( $brawnbase_tag_text[ $brawnbase_entry['tag'] ] ); ?></span>
									<?php endif; ?>
									<span><?php echo esc_html( $brawnbase_entry['text'] ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
	</section>
</section>
