<?php
/**
 * The steps of a backup or full-site restore in progress, on the Backup
 * screen's running card (`plans/phase_105.md` `105.9q`): each step done, now
 * or to come, the current one's numbers, and the time so far. The poll draws
 * it again every few seconds (`ajax_poll_status()`, `admin.js`).
 *
 * Expects `$vm` (its shape is on the `@var` below), from
 * `Brawnbase_Work_Progress::view_model()`.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in.
 *
 * @var array{steps: list<array{label: string, detail: string, state: string}>, bar: array{done: int, total: int, label: string}|null, elapsed: string, leave: string, unreachable: string} $vm
 */
$brawnbase_step_states = array(
	'done' => __( 'done', 'brawnbase' ),
	'now'  => __( 'in progress', 'brawnbase' ),
	'todo' => __( 'to come', 'brawnbase' ),
);
?>
<ol class="brawnbase-steps">
	<?php foreach ( $vm['steps'] as $brawnbase_step ) : ?>
		<li class="brawnbase-step is-<?php echo esc_attr( $brawnbase_step['state'] ); ?>"<?php echo 'now' === $brawnbase_step['state'] ? ' aria-current="step" data-brawnbase-step-now="' . esc_attr( $brawnbase_step['label'] ) . '"' : ''; ?>>
			<span class="brawnbase-step-dot" aria-hidden="true"></span>
			<?php // Name, a dash, then the figures, as the dashboard's card draws them (owner, 2026-11-14, option D): a right-hand column left them far from their step across a wide card. The dash is drawn only; a screen reader hears the name, the figures, then the state. ?>
			<span class="brawnbase-step-label">
				<?php echo esc_html( $brawnbase_step['label'] ); ?>
				<?php if ( '' !== $brawnbase_step['detail'] ) : ?>
					<span class="brawnbase-step-detail"><span aria-hidden="true"> — </span><span class="screen-reader-text">, </span><?php echo esc_html( $brawnbase_step['detail'] ); ?></span>
				<?php endif; ?>
				<span class="screen-reader-text"><?php echo esc_html( $brawnbase_step_states[ $brawnbase_step['state'] ] ?? '' ); ?></span>
			</span>
		</li>
	<?php endforeach; ?>
</ol>
<?php if ( null !== $vm['bar'] ) : ?>
	<progress class="brawnbase-progress" max="<?php echo esc_attr( (string) $vm['bar']['total'] ); ?>" value="<?php echo esc_attr( (string) $vm['bar']['done'] ); ?>" aria-label="<?php echo esc_attr( $vm['bar']['label'] ); ?>"></progress>
<?php endif; ?>
<p class="brawnbase-steps-foot">
	<?php if ( '' !== $vm['elapsed'] ) : ?>
		<span class="brawnbase-steps-elapsed"><?php echo esc_html( $vm['elapsed'] ); ?></span>
	<?php endif; ?>
	<?php echo esc_html( $vm['leave'] ); ?>
</p>
<?php if ( '' !== $vm['unreachable'] ) : ?>
	<p class="brawnbase-hero-warning"><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert-triangle"></use></svg><span><?php echo esc_html( $vm['unreachable'] ); ?></span></p>
<?php endif; ?>
