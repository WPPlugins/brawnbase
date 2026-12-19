<?php
/**
 * Where WordPress's own screens fix a file the integrity check flagged.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_112.md` `112.6`. WordPress.org's review, rounds 1 and 2:
 * *"Plugins must never write to WordPress core directories (such as wp-admin,
 * wp-includes), to other plugins' or themes' folders"*. So the plugin repairs
 * nothing itself: the Security tab names, for each flagged file, the core
 * screen that puts WordPress.org's copy back, and the administrator acts
 * there. Every link is to a screen, never to a core action URL
 * (`update.php?action=…`, `update-core.php?action=do-core-reinstall`) or a
 * nonce this plugin builds, and nothing here makes a request.
 *
 * What each screen does, read in core's source at 6.9 (*Requires at least*)
 * and 7.1.5 (*Tested up to*), the same at both:
 *
 * - `wp-admin/update-core.php` shows *"Re-install version %s"* when the site
 *   is current and *"Update to version %s"* otherwise. Either runs
 *   `update_core()`, which copies every core file from the release and then
 *   removes each path in `$_old_files`: a changed, missing or left-over core
 *   file is fixed there. It also lists plugin updates.
 * - `Plugin_Upgrader::upgrade()` runs with `'clear_destination' => true`, and
 *   `Plugin_Upgrader::install()` with `'clear_destination' =>
 *   $parsed_args['overwrite_package']`, which core's *"Replace current with
 *   uploaded"* (`Plugin_Installer_Skin`) sets. Both empty the plugin's folder
 *   before copying WordPress.org's: a changed, missing or added file in a
 *   WordPress.org plugin is fixed by updating it, or, with no newer version,
 *   by uploading the zip of its installed version on
 *   `plugin-install.php?tab=upload`.
 * - No core screen removes a file core does not ship from `wp-admin/` or
 *   `wp-includes/` (`update_core()` removes only `$_old_files`), so an added
 *   core file is shown by its path alone.
 * - `update_core()` never copies `wp-content` (`$skip = array( 'wp-content',
 *   … )`), so a changed or missing core file there (`wp-content/index.php`,
 *   `plugins/index.php`, `themes/index.php`, `plugins/hello.php`, which
 *   `Brawnbase_Core_Integrity_Checker` still checks) is shown by its path
 *   alone too.
 *
 * Linking to a screen the administrator cannot use helps nobody, so each link
 * is offered only to someone holding the capability core's screen checks
 * (`update_core`, `update_plugins`, `upload_plugins`; all three are refused
 * when `DISALLOW_FILE_MODS` is set).
 */
final class Brawnbase_File_Fix_Links {

	/**
	 * WordPress.org's address for a plugin's zip at one version, as
	 * `downloads.wordpress.org/plugin/<slug>.<version>.zip`: the same host the
	 * plugin's checksums come from (`Brawnbase_Core_Integrity_Checker`).
	 */
	private const PLUGIN_DOWNLOAD_BASE_URL = 'https://downloads.wordpress.org/plugin/';

	/**
	 * A WordPress.org plugin slug: lowercase letters, digits and hyphens.
	 */
	private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

	/**
	 * A plugin version, as WordPress.org tags them.
	 */
	private const VERSION_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z.+-]*$/';

	/**
	 * Where `update_core()` copies nothing, so *Re-install* fixes no core file.
	 */
	private const CORE_UPDATE_SKIPPED_PREFIX = 'wp-content/';

	/**
	 * The fix for one integrity finding, with the cloud's shape
	 * (`path`, `componentType`, `componentSlug`, `change`).
	 *
	 * - `core`: re-install or update WordPress; `update_url` when the user may.
	 * - `plugin_update`: a newer version is out; `update_url` when the user may.
	 * - `plugin_upload`: no newer version; `download_url` (the installed
	 *   version's zip) and `upload_url` when the user may upload plugins.
	 * - `path_only`: an added core file, which no core screen removes, or a
	 *   changed or missing one under `wp-content/`, which none puts back.
	 * - `none`: a component or change this build does not know (a newer
	 *   cloud), a plugin no longer installed here, or one whose `Update URI`
	 *   names a host other than WordPress.org.
	 *
	 * @param array<string, mixed> $finding One `integrity.findings` row from the cloud payload.
	 * @return array{kind: 'core'|'plugin_update'|'plugin_upload'|'path_only'|'none', update_url: string|null, download_url: string|null, upload_url: string|null, version: string|null}
	 */
	public static function for_finding( array $finding ): array {
		$type   = (string) ( $finding['componentType'] ?? '' );
		$change = (string) ( $finding['change'] ?? '' );

		if ( 'core' === $type ) {
			$path = (string) ( $finding['path'] ?? '' );

			if ( 'added' === $change || ( in_array( $change, array( 'modified', 'missing' ), true ) && str_starts_with( $path, self::CORE_UPDATE_SKIPPED_PREFIX ) ) ) {
				return self::fix( 'path_only' );
			}

			if ( in_array( $change, array( 'modified', 'missing', 'leftover' ), true ) ) {
				return self::fix( 'core', current_user_can( 'update_core' ) ? admin_url( 'update-core.php' ) : null );
			}

			return self::fix( 'none' );
		}

		if ( 'plugin' !== $type || ! in_array( $change, array( 'modified', 'missing', 'added' ), true ) ) {
			return self::fix( 'none' );
		}

		$slug = (string) ( $finding['componentSlug'] ?? '' );

		if ( 1 !== preg_match( self::SLUG_PATTERN, $slug ) ) {
			return self::fix( 'none' );
		}

		$plugin_file = self::installed_plugin_file( $slug );

		if ( null === $plugin_file || ! self::is_wordpress_org_copy( $plugin_file, $slug ) ) {
			return self::fix( 'none' );
		}

		if ( self::has_update( $plugin_file ) ) {
			return self::fix( 'plugin_update', current_user_can( 'update_plugins' ) ? admin_url( 'update-core.php' ) : null );
		}

		$version = (string) ( self::installed_plugins()[ $plugin_file ]['Version'] ?? '' );

		if ( 1 !== preg_match( self::VERSION_PATTERN, $version ) ) {
			return self::fix( 'none' );
		}

		return array(
			'kind'         => 'plugin_upload',
			'update_url'   => null,
			'download_url' => self::PLUGIN_DOWNLOAD_BASE_URL . $slug . '.' . $version . '.zip',
			'upload_url'   => current_user_can( 'upload_plugins' ) ? admin_url( 'plugin-install.php?tab=upload' ) : null,
			'version'      => $version,
		);
	}

	/**
	 * A fix with no download.
	 *
	 * @param 'core'|'plugin_update'|'path_only'|'none' $kind       The fix.
	 * @param string|null                               $update_url Core's Updates screen, when the user may use it.
	 * @return array{kind: 'core'|'plugin_update'|'path_only'|'none', update_url: string|null, download_url: null, upload_url: null, version: null}
	 */
	private static function fix( string $kind, ?string $update_url = null ): array {
		return array(
			'kind'         => $kind,
			'update_url'   => $update_url,
			'download_url' => null,
			'upload_url'   => null,
			'version'      => null,
		);
	}

	/**
	 * The plugin file of the installed plugin in folder `$slug`, or null.
	 *
	 * @param string $slug The plugin's folder.
	 */
	private static function installed_plugin_file( string $slug ): ?string {
		foreach ( array_keys( self::installed_plugins() ) as $plugin_file ) {
			if ( dirname( (string) $plugin_file ) === $slug ) {
				return (string) $plugin_file;
			}
		}

		return null;
	}

	/**
	 * Whether the plugin in `$slug` is WordPress.org's, as WordPress.org's
	 * update API decides it from the `Update URI` header (core 5.8's dev note,
	 * *Introducing "Update URI" plugin header*): *"If the value of this new
	 * field matches any URI other than https://wordpress.org/plugins/{$slug}/
	 * or w.org/plugin/{$slug}, WordPress will not attempt to update it"*, and
	 * *"If the header has any other value, the API will not return any result.
	 * It will ignore the plugin for update purposes."* A plugin that names
	 * another host only shares its folder's name with a WordPress.org plugin,
	 * so neither WordPress.org's zip nor core's Updates screen puts its files
	 * back.
	 *
	 * @param string $plugin_file The plugin file, relative to the plugins folder.
	 * @param string $slug        The plugin's folder.
	 */
	private static function is_wordpress_org_copy( string $plugin_file, string $slug ): bool {
		$update_uri = (string) ( self::installed_plugins()[ $plugin_file ]['UpdateURI'] ?? '' );

		return '' === $update_uri
			|| in_array( $update_uri, array( 'https://wordpress.org/plugins/' . $slug . '/', 'w.org/plugin/' . $slug ), true );
	}

	/**
	 * Whether core's last update check found a newer version of the plugin:
	 * the `update_plugins` site transient core's own Updates screen reads.
	 * Read, never refreshed, so nothing is requested here.
	 *
	 * @param string $plugin_file The plugin file, relative to the plugins folder.
	 */
	private static function has_update( string $plugin_file ): bool {
		$updates = get_site_transient( 'update_plugins' );

		return is_object( $updates )
			&& isset( $updates->response )
			&& is_array( $updates->response )
			&& isset( $updates->response[ $plugin_file ] );
	}

	/**
	 * Core's `get_plugins()`: every installed plugin's header, cached by core
	 * in the `plugins` group. The Security tab runs on an admin screen, where
	 * `wp-admin/includes/plugin.php` is already loaded.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function installed_plugins(): array {
		return function_exists( 'get_plugins' ) ? get_plugins() : array();
	}
}
