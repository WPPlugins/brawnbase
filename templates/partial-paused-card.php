<?php
/**
 * A paused site, on any screen whose action the pause refuses (Backup, the
 * Asset Library): what is paused, what still works, and where to review it.
 * `plans/phase_12.md` `12.10a` draws it; `plans/phase_26.md` `26.3d` wires it.
 * The words are `Brawnbase_Containment::paused_view_model()`'s, which are
 * `26.1c`'s approved copy, so this card and the dashboard's notice agree.
 *
 * Expects `$vm` (its shape is on the `@var` below). Restores stay where they are (the
 * backup history's own buttons), since a pause leaves them working.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in.
 *
 * @var array{title: string, body: string, paused_label: string,
 * paused_items: list<string>, working_label: string, working_items: list<string>,
 * review_label: string, review_url: string} $vm
 */
?>
<div class="brawnbase-paused-card" role="status">
	<div class="brawnbase-paused-head">
		<div class="brawnbase-hero-icon" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-pause"></use></svg></div>
		<div class="brawnbase-hero-body">
			<h2><?php echo esc_html( $vm['title'] ); ?></h2>
			<p><?php echo esc_html( $vm['body'] ); ?></p>
		</div>
	</div>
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
	<div class="brawnbase-actions">
		<?php if ( '' !== $vm['review_url'] ) : ?>
			<a class="button button-primary" href="<?php echo esc_url( $vm['review_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $vm['review_label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg></a>
		<?php endif; ?>
	</div>
</div>
