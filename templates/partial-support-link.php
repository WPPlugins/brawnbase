<?php
/**
 * The "Get help" link into the dashboard's new-ticket dialog
 * (`plans/phase_21.md` `21.5a`), shared by the header and the failed-backup
 * and failed-restore lines so the copies cannot drift.
 *
 * The including template sets `$brawnbase_support_url`, a non-empty URL from
 * `Brawnbase_Settings_Page::support_url()`; it decides whether to include
 * this at all.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Set by the including template.
 *
 * @var string $brawnbase_support_url
 */
?>
<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_support_url ); ?>" target="_blank" rel="noopener noreferrer" data-brawnbase-support-link><?php esc_html_e( 'Get help', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'brawnbase' ); ?></span></a>
