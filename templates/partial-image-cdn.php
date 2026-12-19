<?php
/**
 * The Image CDN card, as `plans/phase_105.md` `105.8g` drew its states and
 * `plans/phase_113.md` `113.2` redrew it to the owner's canvas: every state of
 * serving a site's own images from the CDN (`docs/adr/0083` Amendments 3 and
 * 4). `Brawnbase_Image_Cdn_Card` builds `$vm` from the cloud's answer, and
 * `assets/js/admin.js` works the switches and the retry, putting this whole
 * template back in its holder each time.
 *
 * The plugin never spends: `action` only ever links to the dashboard, where
 * usage billing and the cap sit behind `billing.manage` (Amendment 4, ruling 3).
 * `retry` asks this site to look again, so it is a button.
 *
 * `hotlink` is hotlink protection's switch (`plans/phase_74.md` `74.3m`), this
 * site's own, drawn as a card of its own under the CDN's (`113.2`); the other
 * sites it allows are set in Billing, which it links to.
 *
 * Expects `$vm` (its shape is on the `@var` below). A count that could not be
 * read reaches this template as `figure` *—* with no `bar`, never as a zero
 * (`plans/phase_74.md` decision 3).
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
 *   chip: array{label: string, tone: string},
 *   on: bool,
 *   locked: bool,
 *   disclosed: bool,
 *   error?: string,
 *   preflight?: array{images: string, sizes: string, included: string, past: string},
 *   plans?: array{text: string, label: string, url: string},
 *   usage?: array{
 *     figure: string,
 *     figure_of: string,
 *     resets: string,
 *     bar?: array{included_pct: int, included_label: string, billed_pct: int|null, billed_rate?: string, billed_cap?: string, own_label: string, label: string},
 *     left?: array{count: string, then: string},
 *     share?: string,
 *     note?: array{text: string, warn: bool, link?: array{label: string, url: string}},
 *     action?: array{label: string, url: string, primary: bool},
 *     retry?: array{label: string, primary: bool},
 *     stats?: array{kept: string, saving?: string},
 *   },
 *   hotlink?: array{on: bool, locked: bool, refused: string|null, allow: array{label: string, url: string}},
 * } $vm
 */

$brawnbase_usage   = $vm['usage'] ?? null;
$brawnbase_bar     = $brawnbase_usage['bar'] ?? null;
$brawnbase_note    = $brawnbase_usage['note'] ?? null;
$brawnbase_stats   = $brawnbase_usage['stats'] ?? null;
$brawnbase_hot     = $vm['hotlink'] ?? null;
$brawnbase_new_tab = __( '(opens in a new tab)', 'brawnbase' );
// The canvas's one bar while nothing is billed; the three labelled zones once usage billing is part of the month.
$brawnbase_zones = null !== $brawnbase_bar && null !== $brawnbase_bar['billed_pct'];
?>
<section class="brawnbase-postbox brawnbase-cdn" aria-labelledby="brawnbase-cdn-title">
	<div class="brawnbase-feature-head">
		<span class="brawnbase-feature-icon brawnbase-feature-icon-accent" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-bolt"></use></svg></span>
		<div class="brawnbase-feature-text">
			<div class="brawnbase-feature-title-row">
				<h2 class="brawnbase-feature-title" id="brawnbase-cdn-title"><?php esc_html_e( 'Image CDN', 'brawnbase' ); ?></h2>
				<span class="brawnbase-status-chip brawnbase-status-<?php echo esc_attr( $vm['chip']['tone'] ); ?>" data-brawnbase-cdn-chip>
					<?php if ( 'success' === $vm['chip']['tone'] ) : ?>
						<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-check"></use></svg>
					<?php endif; ?>
					<?php echo esc_html( $vm['chip']['label'] ); ?>
				</span>
			</div>
			<p><?php esc_html_e( 'Every image loads as WebP or AVIF at the size each screen needs. Your originals stay in your uploads folder and use none of your storage.', 'brawnbase' ); ?></p>
		</div>
		<div class="brawnbase-feature-control">
			<span class="brawnbase-feature-control-label" id="brawnbase-cdn-switch-label"><?php esc_html_e( 'Serve every image from the CDN', 'brawnbase' ); ?></span>
			<label class="brawnbase-switch">
				<input type="checkbox" name="brawnbase_image_cdn" value="1" aria-labelledby="brawnbase-cdn-switch-label"<?php checked( $vm['on'] ); ?><?php disabled( $vm['locked'] ); ?>>
				<span class="brawnbase-switch-track"></span>
				<span class="brawnbase-switch-thumb"></span>
			</label>
		</div>
	</div>

	<div class="brawnbase-cdn-body">
		<?php if ( isset( $vm['error'] ) ) : ?>
			<div class="brawnbase-cdn-note is-warn" role="alert">
				<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-alert"></use></svg>
				<div class="brawnbase-cdn-note-body"><p><?php echo esc_html( $vm['error'] ); ?></p></div>
			</div>
		<?php endif; ?>

		<?php if ( isset( $vm['preflight'] ) ) : ?>
			<div class="brawnbase-cdn-panel brawnbase-cdn-preflight">
				<h3 class="brawnbase-eyebrow"><?php esc_html_e( 'Before you turn it on', 'brawnbase' ); ?></h3>
				<dl class="brawnbase-cdn-stats">
					<div><dt class="brawnbase-meta"><?php esc_html_e( 'images on this site', 'brawnbase' ); ?></dt><dd><?php echo esc_html( $vm['preflight']['images'] ); ?></dd></div>
					<div><dt class="brawnbase-meta"><?php esc_html_e( 'sizes, roughly, if every size of every image were viewed', 'brawnbase' ); ?></dt><dd><?php echo esc_html( $vm['preflight']['sizes'] ); ?></dd></div>
					<div><dt class="brawnbase-meta"><?php esc_html_e( 'new sizes included each month', 'brawnbase' ); ?></dt><dd><?php echo esc_html( $vm['preflight']['included'] ); ?></dd></div>
				</dl>
				<p class="brawnbase-meta"><?php esc_html_e( 'Only sizes a visitor actually needs are counted.', 'brawnbase' ); ?> <?php echo esc_html( $vm['preflight']['past'] ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( isset( $vm['plans'] ) ) : ?>
			<div class="brawnbase-cdn-note">
				<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-lock"></use></svg>
				<div class="brawnbase-cdn-note-body">
					<p><?php echo esc_html( $vm['plans']['text'] ); ?></p>
					<div class="brawnbase-actions"><a class="button button-primary" href="<?php echo esc_url( $vm['plans']['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $vm['plans']['label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a></div>
				</div>
			</div>
		<?php endif; ?>

		<?php if ( null !== $brawnbase_usage ) : ?>
			<div class="brawnbase-cdn-grid<?php echo null !== $brawnbase_stats ? ' has-figures' : ''; ?>">
				<div class="brawnbase-cdn-panel brawnbase-cdn-usage">
					<div class="brawnbase-cdn-panel-head">
						<h3 class="brawnbase-eyebrow"><?php esc_html_e( 'New image sizes this month', 'brawnbase' ); ?></h3>
						<?php if ( '' !== $brawnbase_usage['resets'] ) : ?>
							<span class="brawnbase-meta"><?php echo esc_html( $brawnbase_usage['resets'] ); ?></span>
						<?php endif; ?>
					</div>
					<p class="brawnbase-figure"><?php echo esc_html( $brawnbase_usage['figure'] ) . ( '' !== $brawnbase_usage['figure_of'] ? ' <span class="brawnbase-figure-of">' . esc_html( $brawnbase_usage['figure_of'] ) . '</span>' : '' ); ?></p>

					<?php if ( null !== $brawnbase_bar && ! $brawnbase_zones ) : ?>
						<div class="brawnbase-cdn-meter" aria-hidden="true"><i style="width:<?php echo esc_attr( (string) $brawnbase_bar['included_pct'] ); ?>%"></i></div>
						<div class="brawnbase-cdn-meter-foot">
							<?php if ( isset( $brawnbase_usage['left'] ) ) : ?>
								<span><b><?php echo esc_html( $brawnbase_usage['left']['count'] ); ?></b> <?php echo esc_html( $brawnbase_usage['left']['then'] ); ?></span>
							<?php endif; ?>
							<span><?php echo esc_html( $brawnbase_bar['own_label'] ); ?></span>
						</div>
					<?php elseif ( $brawnbase_zones ) : ?>
						<div class="brawnbase-cdn-zones has-billing" role="group" aria-label="<?php echo esc_attr( $brawnbase_bar['label'] ); ?>">
							<div class="brawnbase-cdn-zone">
								<div class="brawnbase-cdn-bar brawnbase-cdn-bar-included"><i style="width:<?php echo esc_attr( (string) $brawnbase_bar['included_pct'] ); ?>%"></i></div>
								<span class="brawnbase-cdn-zone-label"><b><?php esc_html_e( 'Included', 'brawnbase' ); ?></b><?php echo esc_html( $brawnbase_bar['included_label'] ); ?></span>
							</div>
							<div class="brawnbase-cdn-zone">
								<div class="brawnbase-cdn-bar brawnbase-cdn-bar-billed"><i style="width:<?php echo esc_attr( (string) $brawnbase_bar['billed_pct'] ); ?>%"></i></div>
								<span class="brawnbase-cdn-zone-label"><b><?php echo esc_html( $brawnbase_bar['billed_rate'] ?? '' ); ?></b><?php echo esc_html( $brawnbase_bar['billed_cap'] ?? '' ); ?></span>
							</div>
							<div class="brawnbase-cdn-zone">
								<div class="brawnbase-cdn-bar brawnbase-cdn-bar-own"></div>
								<span class="brawnbase-cdn-zone-label"><b><?php esc_html_e( 'Then your own server', 'brawnbase' ); ?></b><?php echo esc_html( $brawnbase_bar['own_label'] ); ?></span>
							</div>
						</div>
					<?php endif; ?>

					<?php if ( isset( $brawnbase_usage['share'] ) ) : ?>
						<p class="brawnbase-meta"><?php echo esc_html( $brawnbase_usage['share'] ); ?></p>
					<?php endif; ?>
				</div>

				<?php if ( null !== $brawnbase_stats ) : ?>
					<dl class="brawnbase-cdn-figures">
						<div class="brawnbase-cdn-figure">
							<dt><?php esc_html_e( 'Sizes kept so far', 'brawnbase' ); ?></dt>
							<dd class="brawnbase-cdn-figure-value"><?php echo esc_html( $brawnbase_stats['kept'] ); ?></dd>
							<dd class="brawnbase-meta"><?php esc_html_e( 'Served from the CDN cache', 'brawnbase' ); ?></dd>
						</div>
						<?php if ( isset( $brawnbase_stats['saving'] ) ) : ?>
							<div class="brawnbase-cdn-figure">
								<dt><?php esc_html_e( 'Smaller', 'brawnbase' ); ?></dt>
								<dd class="brawnbase-cdn-figure-value"><?php echo esc_html( $brawnbase_stats['saving'] ); ?></dd>
								<dd class="brawnbase-meta"><?php esc_html_e( 'Than the originals, on average', 'brawnbase' ); ?></dd>
							</div>
						<?php endif; ?>
					</dl>
				<?php endif; ?>
			</div>

			<?php if ( null !== $brawnbase_note ) : ?>
				<div class="brawnbase-cdn-note<?php echo $brawnbase_note['warn'] ? ' is-warn' : ''; ?>">
					<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-<?php echo $brawnbase_note['warn'] ? 'alert' : 'info'; ?>"></use></svg>
					<div class="brawnbase-cdn-note-body">
						<p>
							<?php echo esc_html( $brawnbase_note['text'] ); ?>
							<?php if ( isset( $brawnbase_note['link'] ) ) : ?>
								<a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_note['link']['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $brawnbase_note['link']['label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a>
							<?php endif; ?>
						</p>
						<?php if ( isset( $brawnbase_usage['action'] ) ) : ?>
							<div class="brawnbase-actions"><a class="button<?php echo $brawnbase_usage['action']['primary'] ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $brawnbase_usage['action']['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $brawnbase_usage['action']['label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a></div>
						<?php endif; ?>
						<?php if ( isset( $brawnbase_usage['retry'] ) ) : ?>
							<div class="brawnbase-actions"><button type="button" class="button<?php echo $brawnbase_usage['retry']['primary'] ? ' button-primary' : ''; ?>" data-brawnbase-image-cdn-retry><?php echo esc_html( $brawnbase_usage['retry']['label'] ); ?></button></div>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>
		<?php endif; ?>
	</div>

	<?php if ( null !== $brawnbase_stats || $vm['disclosed'] ) : ?>
		<div class="brawnbase-feature-foot">
			<svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-info"></use></svg>
			<p>
				<?php if ( null !== $brawnbase_stats ) : ?>
					<?php esc_html_e( 'A size is one image at one width. It counts once, the first time a visitor needs it, and that first view can take a second or two longer. Keeping and serving it after that is part of your plan.', 'brawnbase' ); ?>
				<?php endif; ?>
				<?php if ( $vm['disclosed'] ) : ?>
					<?php esc_html_e( "While this is on, Brawnbase fetches image files from this site to convert them. Turn it off and every image goes back to your site's own URLs.", 'brawnbase' ); ?>
				<?php endif; ?>
			</p>
		</div>
	<?php endif; ?>
</section>

<?php if ( null !== $brawnbase_hot ) : ?>
	<section class="brawnbase-postbox brawnbase-hotlink" aria-labelledby="brawnbase-cdn-hotlink-title">
		<div class="brawnbase-feature-head">
			<span class="brawnbase-feature-icon" aria-hidden="true"><svg class="brawnbase-icon"><use href="#brawnbase-icon-link"></use></svg></span>
			<div class="brawnbase-feature-text">
				<h2 class="brawnbase-feature-title" id="brawnbase-cdn-hotlink-title"><?php esc_html_e( 'Hotlink protection', 'brawnbase' ); ?></h2>
				<p id="brawnbase-cdn-hotlink-help"><?php esc_html_e( 'Refuse images embedded on other websites. Your own pages, links from email and apps, and social previews still load, and refused requests don’t count toward your traffic limit.', 'brawnbase' ); ?></p>
				<?php if ( null !== $brawnbase_hot['refused'] ) : ?>
					<p class="brawnbase-meta"><?php echo esc_html( $brawnbase_hot['refused'] ); ?></p>
				<?php endif; ?>
				<p><a class="brawnbase-link" href="<?php echo esc_url( $brawnbase_hot['allow']['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $brawnbase_hot['allow']['label'] ); ?><svg class="brawnbase-icon" aria-hidden="true"><use href="#brawnbase-icon-external"></use></svg><span class="screen-reader-text"><?php echo esc_html( $brawnbase_new_tab ); ?></span></a></p>
			</div>
			<div class="brawnbase-feature-control">
				<span class="brawnbase-feature-control-label" id="brawnbase-cdn-hotlink-label"><?php esc_html_e( 'Refuse embeds', 'brawnbase' ); ?></span>
				<label class="brawnbase-switch">
					<input type="checkbox" name="brawnbase_image_cdn_hotlink" value="1" aria-labelledby="brawnbase-cdn-hotlink-label" aria-describedby="brawnbase-cdn-hotlink-help"<?php checked( $brawnbase_hot['on'] ); ?><?php disabled( $brawnbase_hot['locked'] ); ?>>
					<span class="brawnbase-switch-track"></span>
					<span class="brawnbase-switch-thumb"></span>
				</label>
			</div>
		</div>
	</section>
<?php endif; ?>
