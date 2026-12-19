<?php
/**
 * What a full-site restore keeps from the live site (`plans/phase_112.md`
 * `112.1`, audit F11): the paths on this site its rules keep, one per line
 * (`112.7e`), then any rule no single read resolves, as written. Shared by
 * the restore dialog and the unrecorded-archive confirmation so the copies
 * cannot drift.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Set by the including template.
 *
 * @var array{restore_kept: array{lead: string, paths: list<string>, patterns: string, words: string, hash: string}} $vm
 */
?>
<div class="brawnbase-meta brawnbase-restore-kept">
	<p><?php echo esc_html( $vm['restore_kept']['lead'] ); ?></p>
	<?php if ( array() !== $vm['restore_kept']['paths'] ) : ?>
		<ul class="brawnbase-restore-kept-paths">
			<?php foreach ( $vm['restore_kept']['paths'] as $brawnbase_kept_path ) : ?>
				<li><code><?php echo esc_html( $brawnbase_kept_path ); ?></code></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php if ( '' !== $vm['restore_kept']['patterns'] ) : ?>
		<p><?php echo esc_html( $vm['restore_kept']['patterns'] ); ?></p>
	<?php endif; ?>
</div>
