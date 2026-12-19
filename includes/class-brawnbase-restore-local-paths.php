<?php
/**
 * Local working-directory paths for the full-site restore/host-migration
 * downloader (Phase 12 session 12.6).
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';
require_once __DIR__ . '/class-brawnbase-scratch-directory.php';

/**
 * Sibling to {@see Brawnbase_Archive_Local_Paths}, same staging philosophy:
 * downloads live in `Brawnbase_Scratch_Directory`'s protected staging folder
 * under uploads (`plans/phase_112.md` `112.5b`), which every restore keeps as
 * the live site has it through the swap of `wp-content`, so the files
 * artifact being unpacked back INTO `wp-content` never destroys its own
 * download. The unpacked tree and the pre-restore snapshot are in that folder
 * too ({@see self::unpack_staging_dir()}).
 *
 * **Keyed by the BACKUP id, not a separately-minted "restore id".** There is
 * no cloud-side restore-session row to mint one from — session 12.6's own
 * design note (`Modules\SiteBackup\Services\FullSiteRestoreAccessResolver`)
 * is that this whole surface is stateless and re-callable — and only one
 * restore may sensibly be in flight on a site at a time, so the backup being
 * restored is already a unique enough key.
 */
final class Brawnbase_Restore_Local_Paths {

	use Brawnbase_Archive_Log;

	/**
	 * Same filter name convention as {@see Brawnbase_Archive_Local_Paths::root()}.
	 */
	public static function root(): string {
		/**
		 * Filters the full-site restore/migration downloader's local staging directory.
		 *
		 * @param string $path Default: `Brawnbase_Scratch_Directory::base() . 'restore/'`, under uploads (`plans/phase_112.md` `112.5b`).
		 */
		$path = (string) apply_filters( 'brawnbase_restore_working_directory', Brawnbase_Scratch_Directory::base() . 'restore/' );

		return trailingslashit( wp_normalize_path( $path ) );
	}

	/**
	 * Ensures the working directory exists, is this site's own and is
	 * protected — same reasoning as {@see Brawnbase_Archive_Local_Paths::ensure_root()}:
	 * this directory holds a raw, unencrypted downloaded database dump while
	 * a restore is in flight. A restore keeps it through the swap of
	 * `wp-content`, as an excluded path (`Brawnbase_Scratch_Directory`).
	 *
	 * @throws RuntimeException When the folder is a symlink or another account's.
	 */
	public static function ensure_root(): string {
		return Brawnbase_Scratch_Directory::ensure( self::root() );
	}

	/**
	 * Same UUID-shape defence as {@see Brawnbase_Archive_Local_Paths::is_valid_site_backup_id()}.
	 *
	 * @param string $backup_id The candidate id.
	 */
	public static function is_valid_backup_id( string $backup_id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $backup_id );
	}

	/**
	 * One CHAIN LINK's downloaded (still zipped) files archive (Phase 12
	 * session 12.7) — `$index` is the link's position in
	 * `FullSiteRestoreAccess::$files`, baseline at `0`. Each chain link
	 * downloads to its OWN file rather than one shared path, since the
	 * unpacker applies them in order (baseline extracted fully, each
	 * subsequent delta overlaying it) and needs every one on disk at once to
	 * do so.
	 *
	 * @param string $backup_id The backup being restored.
	 * @param int    $index     The chain link's 0-based position, baseline first.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function files_download_path( string $backup_id, int $index ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-files-' . $index . '.zip';
	}

	/**
	 * The run's downloaded database dump.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function database_download_path( string $backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-database.sql';
	}

	/**
	 * The restore's file list, as the cloud sent it (`plans/phase_105.md`
	 * `105.9ae`): NDJSON, read a line at a time, never whole.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function file_list_path( string $backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-file-list.ndjson';
	}

	/**
	 * The files the check found missing or changed, one per line, in the
	 * list's order, for the fetch to read.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function fetch_list_path( string $backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-fetch.ndjson';
	}

	/**
	 * One run of neighbouring entries' bytes, fetched by range from one
	 * archive.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function fetch_run_path( string $backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-fetch-run.bin';
	}

	/**
	 * Link `$index`'s inventory (`plans/phase_112.md` `112.1n`): its
	 * `manifest.json`, fetched by range and written only once it hashes to
	 * what this site recorded, for the check to read a line at a time.
	 *
	 * @param string $backup_id The backup being restored.
	 * @param int    $index     The chain link's 0-based position, baseline first.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function inventory_path( string $backup_id, int $index ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-inventory-' . $index . '.json';
	}

	/**
	 * The bytes of link `$index`'s inventory span as fetched, before they are
	 * inflated and checked into {@see self::inventory_path()}.
	 *
	 * @param string $backup_id The backup being restored.
	 * @param int    $index     The chain link's 0-based position, baseline first.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function inventory_span_path( string $backup_id, int $index ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-inventory-' . $index . '.bin';
	}

	/**
	 * The archive's PHP files, one per line relative to `wp-content`, written
	 * by the unpack and read once the switch has put them in place, for the
	 * web server's opcode cache (`plans/phase_112.md` `112.5c`).
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function php_files_list_path( string $backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $backup_id ) . '-php-files.txt';
	}

	/**
	 * Where the files archive is unpacked before the swap of `wp-content`.
	 *
	 * In the staging folder's own root (`Brawnbase_Scratch_Directory::base()`),
	 * never under {@see self::root()}, which a filter may move elsewhere: every
	 * move of the swap is a rename on `wp-content`'s own device, which the swap
	 * checks the staging folder is on (`Brawnbase_Restore_Swap`). Until 1.2.1
	 * it was a sibling of `wp-content`, in the site root (`plans/phase_112.md`
	 * `112.1g`), and until 1.3.1 a folder at the top of `wp-content`
	 * (`112.5b`).
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 * @throws RuntimeException When the scratch folder cannot be used.
	 */
	public static function unpack_staging_dir( string $backup_id ): string {
		return Brawnbase_Scratch_Directory::ensure( Brawnbase_Scratch_Directory::base() ) . 'restore-unpacked-' . self::require_valid_id( $backup_id );
	}

	/**
	 * Where 1.4.x and 1.5.x's switch put each plugin and theme before core's
	 * `install_package()` installed it (`plans/phase_112.md` `112.6b`).
	 * Nothing is put there since `docs/adr/0129`; read by a 1.5.x journal's
	 * put-back, and {@see self::purge()} removes what such a restore left.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 * @throws RuntimeException When the scratch folder cannot be used.
	 */
	public static function install_packages_dir( string $backup_id ): string {
		return Brawnbase_Scratch_Directory::ensure( Brawnbase_Scratch_Directory::base() ) . 'restore-packages-' . self::require_valid_id( $backup_id );
	}

	/**
	 * Where 1.4.x and 1.5.x unpacked each plugin's or theme's zip from
	 * WordPress.org (`plans/phase_112.md` `112.6c`). Nothing is fetched since
	 * `docs/adr/0129`; a restore such a version began is recovered from it
	 * (`Brawnbase_Restore_Code_Comparison::recover_fetching_phase()`), and
	 * {@see self::purge()} removes what is left.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 * @throws RuntimeException When the scratch folder cannot be used.
	 */
	public static function wporg_packages_dir( string $backup_id ): string {
		return Brawnbase_Scratch_Directory::ensure( Brawnbase_Scratch_Directory::base() ) . 'restore-wporg-' . self::require_valid_id( $backup_id );
	}

	/**
	 * Where the live entries of `wp-content` go during the swap: the
	 * pre-restore snapshot, so a swap that fails is put back rather than a
	 * destroyed site. Beside {@see self::unpack_staging_dir()}, for the same
	 * reason. Deliberately NOT purged by {@see self::purge()}: only the
	 * unpacker removes it, once the swap it guards has succeeded.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 * @throws RuntimeException When the scratch folder cannot be used.
	 */
	public static function safety_snapshot_dir( string $backup_id ): string {
		return Brawnbase_Scratch_Directory::ensure( Brawnbase_Scratch_Directory::base() ) . 'restore-snapshot-' . self::require_valid_id( $backup_id );
	}

	/**
	 * Returns `$backup_id` unchanged, or throws.
	 *
	 * @param string $backup_id The candidate id.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	private static function require_valid_id( string $backup_id ): string {
		if ( ! self::is_valid_backup_id( $backup_id ) ) {
			throw new InvalidArgumentException( esc_html( 'Brawnbase: refusing to build a local path from a non-UUID-shaped backup id.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML; esc_html() here only satisfies the sniff.
		}

		return $backup_id;
	}

	/**
	 * Removes the run's downloaded archives and unpack staging directory —
	 * deliberately NOT the safety snapshot, see
	 * {@see self::safety_snapshot_dir()}'s own docblock.
	 *
	 * **The files chain is reclaimed by name, not by re-deriving how many
	 * links it had** (Phase 12 session 12.7): by the time this runs
	 * (terminal cleanup in {@see Brawnbase_Restore_Orchestrator::run_tick()})
	 * the run state that recorded the chain's length is already gone, and
	 * this run's own id-prefixed files cannot drift from however many links
	 * `files_download_path()` actually created.
	 *
	 * The folder is checked first ({@see self::ensure_root()}), so one that
	 * is a link is refused before anything is deleted through it
	 * (`plans/phase_112.md` `112.3`, `/code-review high`).
	 *
	 * @param string $backup_id The run whose local scratch files to remove.
	 *
	 * @throws RuntimeException When the scratch folder cannot be used.
	 */
	public static function purge( string $backup_id ): void {
		self::require_valid_id( $backup_id );

		$root = self::ensure_root();

		foreach ( Brawnbase_Scratch_Directory::entries_in( $root, $backup_id . '-files-', '.zip' ) as $path ) {
			wp_delete_file( $path );
		}

		// The download and, for a gzip dump, the importer's expanded copy
		// beside it (`Brawnbase_Database_Importer`).
		foreach ( Brawnbase_Scratch_Directory::entries_in( $root, $backup_id . '-database.sql' ) as $path ) {
			wp_delete_file( $path );
		}

		self::remove_per_file_working_files( $backup_id );

		foreach ( Brawnbase_Scratch_Directory::entries_in( $root, $backup_id . '-php-files.txt' ) as $path ) {
			wp_delete_file( $path );
		}

		self::remove_directory_recursive( self::unpack_staging_dir( $backup_id ) );
		self::remove_directory_recursive( self::install_packages_dir( $backup_id ) );
		self::remove_directory_recursive( self::wporg_packages_dir( $backup_id ) );
	}

	/**
	 * Removes a per-file restore's list, its files to fetch, its last run and
	 * its inventories (`plans/phase_105.md` `105.9ae`): at the end of a restore, and when one
	 * falls back to whole archives.
	 *
	 * @param string $backup_id The backup being restored.
	 *
	 * @throws InvalidArgumentException If `$backup_id` is not shaped like a UUID.
	 */
	public static function remove_per_file_working_files( string $backup_id ): void {
		foreach ( array( self::file_list_path( $backup_id ), self::fetch_list_path( $backup_id ), self::fetch_run_path( $backup_id ) ) as $path ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		// Each link's inventory and its fetched span (`112.1n`).
		foreach ( Brawnbase_Scratch_Directory::entries_in( self::ensure_root(), $backup_id . '-inventory-' ) as $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Removes a directory and everything inside it — used for the unpack
	 * staging directory here and for the safety snapshot once
	 * {@see Brawnbase_Restore_Unpacker} confirms it is safe to discard.
	 *
	 * Deliberately hand-rolled rather than `WP_Filesystem`: this is the
	 * archiver's own established exception (background process, direct
	 * filesystem access already, not a user-initiated content edit) applied
	 * to the restore side.
	 *
	 * Never reaches into a folder on another device than `$path`'s (a mount
	 * point carried into a restore's snapshot): it is left, with its parents,
	 * and logged. The swap refuses to move a folder holding a mount where PHP
	 * can read the mount table (`Brawnbase_Restore_Swap`); this holds where it
	 * cannot, under `open_basedir` (`112.1g`, `/code-review high`).
	 *
	 * @param string   $path   The directory to remove.
	 * @param int|null $device `$path`'s top folder's device, passed down the walk.
	 */
	public static function remove_directory_recursive( string $path, ?int $device = null ): void {
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			return;
		}

		$stat = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable is left alone below.

		if ( false === $stat ) {
			return;
		}

		if ( null === $device ) {
			$device = (int) $stat['dev'];
		} elseif ( (int) $stat['dev'] !== $device ) {
			self::log_archive_message( "left {$path} while removing a folder: it is on another device, a mount point." );

			return;
		}

		$items = @scandir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a directory that vanished mid-cleanup (a concurrent process, a permissions change) must not fatal the restore's own cleanup step.

		if ( false === $items ) {
			return;
		}

		foreach ( array_diff( $items, array( '.', '..' ) ) as $item ) {
			$item_path = $path . '/' . $item;

			if ( is_dir( $item_path ) && ! is_link( $item_path ) ) {
				self::remove_directory_recursive( $item_path, $device );
			} else {
				wp_delete_file( $item_path );
			}
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- best-effort cleanup of this run's own scratch directory; a failure here leaves an empty directory behind, not a corrupted site.
		@rmdir( $path );
	}
}
