<?php
/**
 * An update's pictures of the site's page, from before and after it
 * (`plans/phase_105.md` `105.9cm3`), on its row of the Security tab. The
 * Brawnbase cloud takes them, of the site's public page, signed out, and
 * keeps them as long as the backup from before the update; this only shows
 * them, each linking to the whole picture. A picture still being taken is
 * followed by `admin.js` (`data-brawnbase-pictures-pending`), which draws
 * this partial again from `wp_ajax_brawnbase_update_pictures`.
 *
 * Expects `$vm`: `report_id` (the outcome's id) and `pictures`
 * (`Brawnbase_Plugin_Update::pictures()`' pair).
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The view model `Brawnbase_Settings_Page::render_template()` passes in.
 *
 * @var array{report_id: string, pictures: array{before: array{status: string, failure: string, url: string}|null, after: array{status: string, failure: string, url: string}|null}} $vm
 */

$brawnbase_pictures = $vm['pictures'];
$brawnbase_pending  = in_array( 'pending', array( $brawnbase_pictures['before']['status'] ?? '', $brawnbase_pictures['after']['status'] ?? '' ), true );
$brawnbase_failures = array(
	'timed_out'      => __( 'The page did not load in time.', 'brawnbase' ),
	'unavailable'    => __( 'The screenshot service was unavailable. It was tried again, then given up.', 'brawnbase' ),
	'not_configured' => __( 'Screenshots are not available yet.', 'brawnbase' ),
	'daily_limit'    => __( 'This site reached its screenshots for the day.', 'brawnbase' ),
	'too_late'       => __( 'The update had already run, so a screenshot then would not show your site before it.', 'brawnbase' ),
);
$brawnbase_sides    = array(
	'before' => array(
		'label' => __( 'Before', 'brawnbase' ),
		'alt'   => __( 'The site’s page before the update', 'brawnbase' ),
		'none'  => array( __( 'No before', 'brawnbase' ), __( 'The backup before this update was not one taken for it, so there is no screenshot from before.', 'brawnbase' ) ),
	),
	'after'  => array(
		'label' => __( 'After', 'brawnbase' ),
		'alt'   => __( 'The site’s page after the update', 'brawnbase' ),
		'none'  => array( __( 'No after', 'brawnbase' ), __( 'Nothing was installed, so there is nothing new to show.', 'brawnbase' ) ),
	),
);
$brawnbase_new_tab  = __( '(opens in a new tab)', 'brawnbase' );
?>
<div class="brawnbase-update-pictures" data-brawnbase-update-pictures="<?php echo esc_attr( $vm['report_id'] ); ?>"<?php echo $brawnbase_pending ? ' data-brawnbase-pictures-pending' : ''; ?>>
	<?php foreach ( $brawnbase_sides as $brawnbase_side => $brawnbase_words ) : ?>
		<?php
		$brawnbase_picture = $brawnbase_pictures[ $brawnbase_side ];
		$brawnbase_status  = null === $brawnbase_picture ? 'none' : $brawnbase_picture['status'];

		if ( 'none' === $brawnbase_status ) {
			list( $brawnbase_short, $brawnbase_detail ) = $brawnbase_words['none'];
		} elseif ( 'pending' === $brawnbase_status ) {
			$brawnbase_short  = __( 'Taking it…', 'brawnbase' );
			$brawnbase_detail = '';
		} elseif ( 'removed' === $brawnbase_status ) {
			$brawnbase_short  = __( 'Removed', 'brawnbase' );
			$brawnbase_detail = __( 'Screenshots are kept as long as the backup from before the update.', 'brawnbase' );
		} elseif ( 'failed' === $brawnbase_status ) {
			$brawnbase_short  = __( 'Not taken', 'brawnbase' );
			$brawnbase_detail = $brawnbase_failures[ $brawnbase_picture['failure'] ] ?? '';
		} else {
			$brawnbase_short  = '';
			$brawnbase_detail = '';
		}
		?>
		<figure class="brawnbase-update-picture">
			<?php if ( 'taken' === $brawnbase_status ) : ?>
				<a href="<?php echo esc_url( $brawnbase_picture['url'] ); ?>" target="_blank" rel="noopener noreferrer">
					<img src="<?php echo esc_url( $brawnbase_picture['url'] ); ?>" alt="<?php echo esc_attr( $brawnbase_words['alt'] ); ?>" loading="lazy" decoding="async">
					<span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span>
				</a>
			<?php else : ?>
				<span class="brawnbase-update-picture-empty"><?php echo esc_html( $brawnbase_short ); ?></span>
			<?php endif; ?>
			<figcaption>
				<?php echo esc_html( $brawnbase_words['label'] ); ?>
				<?php if ( '' !== $brawnbase_detail ) : ?>
					<span class="brawnbase-update-picture-detail"><?php echo esc_html( $brawnbase_detail ); ?></span>
				<?php endif; ?>
			</figcaption>
		</figure>
	<?php endforeach; ?>
</div>
