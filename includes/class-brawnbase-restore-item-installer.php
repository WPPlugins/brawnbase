<?php
/**
 * Reads a backup's copy of one plugin or theme as core reads a package, and
 * puts back a restore 1.5.x began through core's upgrader.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-local-paths.php';

/**
 * `docs/adr/0129` (`plans/phase_112.md` `112.11b`). A full-site restore puts
 * each plugin and theme folder back by moving the backup's own files into
 * place (`Brawnbase_Restore_Swap`), never through core's upgrader: WordPress.org,
 * 2026-12-10, *"Using the site’s own backed-up copies, an administrator
 * initiating the restore, or the WordPress upgrader classes does not change
 * that restriction."* What stays here:
 *
 * - **The package check** ({@see self::check()}), ADR-0129 § 4: before a
 *   folder moves, core's own `check_package()` reads it, as it reads an
 *   uploaded plugin or theme, so a migration onto an older PHP never moves in
 *   code the server cannot run. It reads; it installs nothing.
 * - **The version read** ({@see self::live_version()}) for the result's
 *   from → to.
 * - **A restore 1.5.x began** (`112.6b`, `WP_Upgrader::install_package()`
 *   with `temp_backup`) whose journal still records install moves after the
 *   plugin updates: put back with core's `restore_temp_backup()`
 *   ({@see self::put_back()}), and its temporary backups let go of
 *   ({@see self::forget()}) with the plugin's own remover, which stops at
 *   links, never core's `delete_temp_backup()`, whose recursive delete
 *   follows a link inside a folder (`Project Issues/preexisting-issues.md`
 *   `wp-plugin/core-delete-follows-links`). Kept until no such journal can
 *   exist (ADR-0129 § 4).
 */
final class Brawnbase_Restore_Item_Installer {

	public const KIND_PLUGIN = 'plugin';

	public const KIND_THEME = 'theme';

	/**
	 * Core's folder under `upgrade-temp-backup/` for each kind
	 * (`WP_Upgrader::move_to_temp_backup_dir()`'s `dir`).
	 */
	public const TEMP_BACKUP_DIRS = array(
		self::KIND_PLUGIN => 'plugins',
		self::KIND_THEME  => 'themes',
	);

	/**
	 * The folder core's upgraders keep each kind in: `WP_PLUGIN_DIR`, and
	 * `wp-content/themes`. Where core's temporary backups of a 1.5.x restore
	 * came from, and where a theme the restored site uses is looked for.
	 *
	 * @param string $kind {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 */
	public static function root( string $kind ): string {
		return untrailingslashit( wp_normalize_path( self::KIND_THEME === $kind ? WP_CONTENT_DIR . '/themes' : WP_PLUGIN_DIR ) );
	}

	/**
	 * Core's `check_package()` on the backup's copy, as core reads an uploaded
	 * plugin or theme: a plugin needs a file with a plugin header, a theme a
	 * `style.css` with a theme header and a template, and either refuses a
	 * *Requires PHP* or *Requires at least* this server does not meet.
	 *
	 * @param string $staged The backup's copy of the folder.
	 * @param string $kind   {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 * @return array{version: string}|WP_Error Its version, or core's refusal.
	 */
	public static function check( string $staged, string $kind ): array|WP_Error {
		$upgrader = self::upgrader( $kind );
		$upgrader->install_strings();

		$checked = $upgrader->check_package( trailingslashit( wp_normalize_path( $staged ) ) );

		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		return array(
			'version' => (string) ( self::KIND_THEME === $kind ? ( $upgrader->new_theme_data['Version'] ?? '' ) : ( $upgrader->new_plugin_data['Version'] ?? '' ) ),
		);
	}

	/**
	 * The version the live copy's header names, or '' when it has none.
	 *
	 * @param string $live The live folder.
	 * @param string $kind {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 */
	public static function live_version( string $live, string $kind ): string {
		if ( self::KIND_THEME === $kind ) {
			return is_file( $live . '/style.css' ) ? (string) get_file_data( $live . '/style.css', array( 'Version' => 'Version' ) )['Version'] : '';
		}

		$file = self::plugin_file( $live );

		return '' === $file ? '' : (string) get_plugin_data( $live . '/' . $file, false, false )['Version'];
	}

	/**
	 * Whether core holds the live folder in its temporary backup: it moved it
	 * there and nothing has put it back yet.
	 *
	 * @param string $live The live folder.
	 * @param string $kind {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 */
	public static function has_temp_backup( string $live, string $kind ): bool {
		$backup = self::temp_backup_path( $live, $kind );

		return is_dir( $backup ) || is_link( $backup );
	}

	/**
	 * Where core keeps its temporary backup of a live folder
	 * (`WP_Upgrader::move_to_temp_backup_dir()`).
	 *
	 * @param string $live The live folder.
	 * @param string $kind {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 */
	public static function temp_backup_path( string $live, string $kind ): string {
		return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/upgrade-temp-backup/' . self::TEMP_BACKUP_DIRS[ $kind ] . '/' . basename( $live );
	}

	/**
	 * Puts the live folder back from core's temporary backup, with core's
	 * `restore_temp_backup()`, which removes what was installed in its place.
	 *
	 * @param string $live The live folder.
	 * @param string $kind {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 * @return true|WP_Error
	 */
	public static function put_back( string $live, string $kind ): true|WP_Error {
		$result = self::upgrader( $kind )->restore_temp_backup( array( self::temp_backup( $live, $kind ) ) );

		return true === $result ? true : ( is_wp_error( $result ) ? $result : new WP_Error( 'brawnbase_restore_put_back', basename( $live ) ) );
	}

	/**
	 * Lets go of core's temporary backups of the folders a finished 1.5.x
	 * restore replaced, with the plugin's own remover, which deletes a link
	 * inside one as a link and never empties the folder it points to. Core's
	 * `delete_temp_backup()` deletes through `WP_Filesystem_Direct::delete()`,
	 * which lists with `dirlist()`, marks each entry by `is_dir()`, which
	 * follows links, and recurses into them (`class-wp-filesystem-direct.php`,
	 * 7.1.5), so a plugin holding `data -> /srv/shared` would have
	 * `/srv/shared` emptied (`docs/adr/0129` § 1, *Snapshot cleanup is
	 * link-safe*). A temporary backup that is itself a link is removed as one.
	 *
	 * @param array<int, array{0: string, 1: string}> $items Each live folder and its kind.
	 */
	public static function forget( array $items ): void {
		foreach ( $items as $item ) {
			if ( ! isset( self::TEMP_BACKUP_DIRS[ $item[1] ] ) || ! self::has_temp_backup( $item[0], $item[1] ) ) {
				continue;
			}

			$backup = self::temp_backup_path( $item[0], $item[1] );

			if ( is_link( $backup ) ) {
				wp_delete_file( $backup );

				continue;
			}

			Brawnbase_Restore_Local_Paths::remove_directory_recursive( $backup );
		}
	}

	/**
	 * `install_package()`'s `temp_backup` for a live folder, as core's own
	 * update passes it.
	 *
	 * @param string $live The live folder.
	 * @param string $kind {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 * @return array{slug: string, src: string, dir: string}
	 */
	private static function temp_backup( string $live, string $kind ): array {
		return array(
			'slug' => basename( $live ),
			'src'  => self::KIND_THEME === $kind ? WP_CONTENT_DIR . '/themes' : WP_PLUGIN_DIR,
			'dir'  => self::TEMP_BACKUP_DIRS[ $kind ],
		);
	}

	/**
	 * The path of {@see self::plugin_file()}, or '' when the folder has none.
	 *
	 * @param string $folder The folder.
	 */
	public static function plugin_file_path( string $folder ): string {
		$file = self::plugin_file( $folder );

		return '' === $file ? '' : $folder . '/' . $file;
	}

	/**
	 * The first PHP file at a plugin folder's top with a plugin header, as
	 * `check_package()` looks for one, or '' when there is none.
	 *
	 * @param string $folder The folder.
	 */
	private static function plugin_file( string $folder ): string {
		$files = glob( addcslashes( $folder, '[]*?\\' ) . '/*.php' );

		foreach ( false === $files ? array() : $files as $file ) {
			$header = get_plugin_data( $file, false, false );

			if ( '' !== (string) $header['Name'] ) {
				return basename( $file );
			}
		}

		return '';
	}

	/**
	 * Core's upgrader for the kind, with the skin core's automatic updater
	 * runs in the background with.
	 *
	 * @param string $kind {@see self::KIND_PLUGIN} or {@see self::KIND_THEME}.
	 * @return Plugin_Upgrader|Theme_Upgrader
	 */
	private static function upgrader( string $kind ) {
		if ( ! class_exists( 'Plugin_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		$upgrader = self::KIND_THEME === $kind ? new Theme_Upgrader( new Automatic_Upgrader_Skin() ) : new Plugin_Upgrader( new Automatic_Upgrader_Skin() );

		// `check_package()` and `restore_temp_backup()` read their messages
		// from `$this->strings`, which `init()` fills.
		$upgrader->init();

		return $upgrader;
	}
}
