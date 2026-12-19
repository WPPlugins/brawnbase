<?php
/**
 * Asset Library screen, rebuilt to the owner's canvas (`plans/phase_113.md`
 * `113.2`): the page's heading and its way into the dashboard's library, the
 * Image CDN's card and hotlink protection's (`plans/phase_105.md` `105.8g`,
 * `plans/phase_74.md` `74.3m`, both drawn by `partial-image-cdn.php`), and how
 * to use the library on this site. The real picker is the native `wp.media`
 * "Brawnbase Library" tab ({@see Brawnbase_Dam_Picker}, shipped `4.10b`),
 * which opens as a modal from "Add Media" elsewhere in wp-admin, so it has no
 * page of its own to embed here.
 *
 * Expects `$vm` (its shape is on the `@var` below) — `paused`
 * is `Brawnbase_Containment::paused_view_model()`: uploads and new library
 * access stop while the site is paused (`12.10a`).
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in.
 *
 * @var array{active: bool, paused: array<string, mixed>|null, image_cdn: array<string, mixed>|null, library: array{url: string, pool: string}} $vm
 */

$brawnbase_new_tab = __( '(opens in a new tab)', 'brawnbase' );
?>
<section class="brawnbase-screen brawnbase-assets<?php echo $vm['active'] ? ' is-active' : ''; ?>" data-brawnbase-screen="media-library">
	<?php if ( null !== $vm['paused'] ) : ?>
		<?php Brawnbase_Settings_Page::render_template( 'partial-paused-card', $vm['paused'] ); ?>
	<?php endif; ?>

	<div class="brawnbase-page-head">
		<div class="brawnbase-page-head-text">
			<h2 class="brawnbase-page-title"><?php esc_html_e( 'Asset Library', 'brawnbase' ); ?></h2>
			<p class="brawnbase-meta"><?php esc_html_e( 'Faster images on this site, and one library of files for every site you connect.', 'brawnbase' ); ?></p>
		</div>
		<a class="button" href="<?php echo esc_url( $vm['library']['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Asset Library in Brawnbase', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
	</div>

	<div class="brawnbase-cdn-holder" data-brawnbase-image-cdn<?php echo null === $vm['image_cdn'] ? ' data-brawnbase-image-cdn-unread' : ''; ?>>
		<?php if ( null !== $vm['image_cdn'] ) : ?>
			<?php Brawnbase_Settings_Page::render_template( 'partial-image-cdn', $vm['image_cdn'] ); ?>
		<?php endif; ?>
	</div>
	<p class="screen-reader-text" role="status" data-brawnbase-image-cdn-status></p>
	<div class="brawnbase-cdn-note is-warn" role="alert" data-brawnbase-image-cdn-error hidden>
		<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
		<p></p>
	</div>

	<section class="brawnbase-postbox brawnbase-library" aria-labelledby="brawnbase-library-title">
		<div class="brawnbase-library-head">
			<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-image"></use></svg>
			<h2 class="brawnbase-postbox-title" id="brawnbase-library-title"><?php esc_html_e( 'Use your library on this site', 'brawnbase' ); ?></h2>
			<?php if ( '' !== $vm['library']['pool'] ) : ?>
				<span class="brawnbase-meta brawnbase-library-pool"><?php echo esc_html( $vm['library']['pool'] ); ?></span>
			<?php endif; ?>
		</div>
		<p class="brawnbase-library-lead"><?php esc_html_e( 'Your assets live in your Brawnbase workspace, not on any one site. Upload once, insert on any connected site, and see where each file is live before you delete it.', 'brawnbase' ); ?></p>
		<ol class="brawnbase-library-steps">
			<li><span class="brawnbase-step-number" aria-hidden="true">1</span><span><?php esc_html_e( 'Open any post or page in the editor.', 'brawnbase' ); ?></span></li>
			<li><span class="brawnbase-step-number" aria-hidden="true">2</span><span><?php esc_html_e( 'Add an image to bring up the media picker.', 'brawnbase' ); ?></span></li>
			<li><span class="brawnbase-step-number" aria-hidden="true">3</span><span>
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: the picker tab's name, "Brawnbase Library". */
					__( 'Choose the %s tab.', 'brawnbase' ),
					'<strong>' . esc_html__( 'Brawnbase Library', 'brawnbase' ) . '</strong>'
				),
				array( 'strong' => array() )
			);
			?>
			</span></li>
		</ol>
		<div class="brawnbase-actions">
			<?php if ( null === $vm['paused'] ) : ?>
				<?php // Not while paused: the library it invites you to try is closed until the pause lifts. ?>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>"><?php esc_html_e( 'Open a new post to try it', 'brawnbase' ); ?></a>
			<?php endif; ?>
			<a class="button" href="<?php echo esc_url( $vm['library']['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upload in Brawnbase', 'brawnbase' ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
		</div>
	</section>
</section>
