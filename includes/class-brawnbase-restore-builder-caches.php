<?php
/**
 * Clears the CSS page builders generate, once a host migration concludes.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';

/**
 * `plans/phase_87.md` `87.2m`: page builders write a page's CSS to files under
 * `wp-content`, with the site's absolute URL in them (a background photo's
 * `url(…)`). A host migration carries those files as they were, so on the new
 * host the pages kept loading their images from the old one, measured on
 * Elementor 4.3.5, Beaver Builder 2.10.2.2, Divi 4.27.7 and 5.9.0 and Spectra
 * 2.20.5. Each builder rebuilds its files when asked to, and every one of them
 * is asked here, as its own URL tools do:
 *
 * - Elementor: Tools → Replace URL ends with the files manager's
 *   `clear_cache()` (`Elementor\Utils::replace_urls()`), which deletes its CSS
 *   files and the post meta naming them.
 * - Beaver Builder: `FLBuilderModel::delete_asset_cache_for_all_posts()`,
 *   which it calls itself on the first admin request after the site's URL
 *   changes. Until an administrator visits, every visitor would get the old
 *   files.
 * - Spectra: its Regenerate Assets setting, a new `__uagb_asset_version`.
 *
 * Divi is not cleared here: the restore's result tells the administrator
 * where Divi clears its own ({@see self::divi_cache_folder()}). Until
 * `plans/phase_112.md` `112.6d` this emptied `wp-content/et-cache/`, as
 * UpdraftPlus 2.26.5.26 does (`restorer.php`, `clear_divi_cache()`), since
 * Divi's own call clears nothing without a signed-in user who may (measured).
 * That is a write into another theme's folder, which round 2 forbids:
 * *"Plugins must never write to WordPress core directories (such as wp-admin,
 * wp-includes), to other plugins' or themes' folders"*. The `wp-content`
 * exception names a plugin's own *"drop-ins or cache files"* and *"storage"*,
 * never another's, and a leader's code never outweighs the sentence.
 *
 * GenerateBlocks 2.5.0 and Stackable 3.20.3 keep their CSS in the page itself,
 * which the import already rewrote.
 *
 * A restore in place is left alone: its files and its database come from the
 * same moment, so the CSS already matches. The builders' own triggers are a
 * changed URL too.
 *
 * It runs in a later request, as a one-off WP-Cron event, for the reason
 * `Brawnbase_Restore_Rewrite_Rules` gives: the restore's own tick loaded the
 * plugins the site had before the import, and the builders' code is what
 * clears their files.
 */
final class Brawnbase_Restore_Builder_Caches {

	use Brawnbase_Archive_Log;

	public const HOOK = 'brawnbase_restore_builder_caches';

	/**
	 * Queues the clearing for the next WP-Cron request.
	 */
	public static function queue(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * The WP-Cron handler: each active builder's generated files, cleared.
	 */
	public static function clear(): void {
		self::rebuild();
	}

	/**
	 * Asks each builder on the site to rebuild its generated files, and logs
	 * what each answered.
	 *
	 * Each builder is asked on its own. One that throws (another plugin's
	 * code, or a folder this request may not read) is logged and the rest
	 * are still asked: WordPress removes a single event before running it,
	 * so a builder skipped here would never be asked again.
	 *
	 * @return array<string, string> Each builder on the site, and what
	 *                               happened to its files.
	 */
	public static function rebuild(): array {
		$outcomes = array();

		foreach ( self::builders() as $name => $clear ) {
			try {
				$outcome = $clear();
			} catch ( Throwable $error ) {
				$outcome = 'failed: ' . $error->getMessage();
			}

			if ( null !== $outcome ) {
				$outcomes[ $name ] = $outcome;
			}
		}

		$described = array();

		foreach ( $outcomes as $name => $outcome ) {
			$described[] = 'cleared' === $outcome ? $name : "{$name} ({$outcome})";
		}

		self::log_archive_message(
			array() === $described
				? 'restore: no page builder with generated files is active on the migrated site.'
				: 'restore: page builders asked to rebuild the migrated site\'s generated CSS on its next visit: ' . implode( ', ', $described ) . '.'
		);

		return $outcomes;
	}

	/**
	 * Each builder's clearing step, by name. A step answers null when its
	 * builder is not on the site, `cleared`, or what stopped it.
	 *
	 * @return array<string, callable(): ?string>
	 */
	private static function builders(): array {
		return array(
			'Elementor'      => static function (): ?string {
				if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->files_manager ) || ! is_object( \Elementor\Plugin::$instance->files_manager ) || ! method_exists( \Elementor\Plugin::$instance->files_manager, 'clear_cache' ) ) {
					return null;
				}

				\Elementor\Plugin::$instance->files_manager->clear_cache();

				return 'cleared';
			},
			// Another plugin's optional code, called only where it exists.
			'Beaver Builder' => static function (): ?string {
				$clear = array( 'FLBuilderModel', 'delete_asset_cache_for_all_posts' );

				if ( ! is_callable( $clear ) ) {
					return null;
				}

				call_user_func( $clear );

				return 'cleared';
			},
			'Spectra'        => static function (): ?string {
				$update = array( 'UAGB_Admin_Helper', 'update_admin_settings_option' );

				if ( ! is_callable( $update ) ) {
					return null;
				}

				call_user_func( $update, '__uagb_asset_version', time() );

				return 'cleared';
			},
		);
	}

	/**
	 * Divi's cache folder, relative to the site's root, when the site has one:
	 * `ET_CORE_CACHE_DIR` where the site sets it, else `wp-content/et-cache`.
	 * Read once a host migration concludes, so a folder that exists then
	 * holds CSS Divi wrote before the migration, which an administrator
	 * clears in Divi's own Theme Options (`plans/phase_112.md` `112.6d`). Its
	 * files are never deleted here: they are another theme's.
	 *
	 * @return string|null Null when the site has no Divi cache folder.
	 */
	public static function divi_cache_folder(): ?string {
		$folder = defined( 'ET_CORE_CACHE_DIR' ) && is_string( ET_CORE_CACHE_DIR ) ? ET_CORE_CACHE_DIR : WP_CONTENT_DIR . '/et-cache';

		// An empty folder (one Divi left after it was cleared, or a site
		// that has since moved off Divi) holds nothing to clear. One this
		// account cannot read is not read: `scandir()` would raise a warning
		// inside the restore tick (`/code-review high`).
		$entries = is_dir( $folder ) && is_readable( $folder ) ? scandir( $folder ) : false;

		if ( false === $entries || array() === array_diff( $entries, array( '.', '..' ) ) ) {
			return null;
		}

		$folder = untrailingslashit( wp_normalize_path( $folder ) );
		$root   = trailingslashit( wp_normalize_path( ABSPATH ) );

		return str_starts_with( $folder, $root ) ? substr( $folder, strlen( $root ) ) : $folder;
	}

	/**
	 * Clears a queued clearing (plugin deactivation).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
