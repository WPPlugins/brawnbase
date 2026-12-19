<?php
/**
 * One backup's "Restore full site" form, the same in the hero and in its
 * history row (`plans/phase_112.md` `112.7g`), so the two cannot drift.
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Set by the including template.
 *
 * @var array{
 *   backup: array{id: string, date_label: string, vulnerability_warning: string, files_unconfirmed: bool, restore_note: string, keep_offered: bool, made_words: string, replaces_words: string, keep_no_files: bool, full_site_restore_nonce_field: string},
 *   restore_kept: array{words: string, hash: string},
 *   files_warning: array{title: string, body: string},
 *   working: bool,
 *   placement: 'hero'|'row',
 * } $vm
 */
?>
<?php // `docs/adr/0098` d1: where keeping members is offered, the restore dialog below asks which; elsewhere the confirmation stays as it was. ?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-brawnbase-confirm-restore="1"<?php echo '' !== $vm['backup']['vulnerability_warning'] ? ' data-brawnbase-vulnerability-warning="' . esc_attr( $vm['backup']['vulnerability_warning'] ) . '"' : ''; ?> data-brawnbase-restore-note="<?php echo esc_attr( $vm['backup']['restore_note'] ); ?>"<?php echo $vm['backup']['files_unconfirmed'] ? ' data-brawnbase-files-warning-title="' . esc_attr( $vm['files_warning']['title'] ) . '" data-brawnbase-files-warning-body="' . esc_attr( $vm['files_warning']['body'] ) . '"' : ''; ?><?php echo $vm['backup']['keep_offered'] ? ' data-brawnbase-restore-dialog="1" data-brawnbase-restore-made="' . esc_attr( $vm['backup']['made_words'] ) . '" data-brawnbase-restore-replaces="' . esc_attr( $vm['backup']['replaces_words'] ) . '"' . ( $vm['backup']['keep_no_files'] ? ' data-brawnbase-restore-no-files="1"' : '' ) : ''; ?> data-brawnbase-restore-kept="<?php echo esc_attr( $vm['restore_kept']['words'] ); ?>">
	<?php echo wp_kses( $vm['backup']['full_site_restore_nonce_field'], Brawnbase_Settings_Page::hidden_fields_allowed_html() ); ?>
	<input type="hidden" name="action" value="brawnbase_full_site_restore" />
	<input type="hidden" name="backup_id" value="<?php echo esc_attr( $vm['backup']['id'] ); ?>" />
	<input type="hidden" name="kept_rules" value="<?php echo esc_attr( $vm['restore_kept']['hash'] ); ?>" />
	<?php // A row's button is an icon, as its other actions are, so its words name the backup. ?>
	<?php if ( 'row' === $vm['placement'] ) : ?>
		<button type="submit" class="button brawnbase-icon-button" data-brawnbase-tip="<?php esc_attr_e( 'Restore full site: database, uploads, plugins and themes', 'brawnbase' ); ?>"<?php disabled( $vm['working'] ); ?>><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-rotate"></use></svg><span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: the backup's date. */ __( 'Restore full site from %s', 'brawnbase' ), $vm['backup']['date_label'] ) ); ?></span></button>
	<?php else : ?>
		<button type="submit" class="button"<?php disabled( $vm['working'] ); ?>><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-rotate"></use></svg><?php esc_html_e( 'Restore full site', 'brawnbase' ); ?></button>
	<?php endif; ?>
</form>
