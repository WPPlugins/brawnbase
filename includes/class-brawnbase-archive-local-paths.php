<?php
/**
 * Local working-directory paths for the full-site archiver.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-scratch-directory.php';

/**
 * Staged in `Brawnbase_Scratch_Directory`'s protected folder under
 * `wp-content` (`plans/phase_112.md` `112.1`, audit F4; it was
 * `get_temp_dir()` until then). The walker recurses through the whole of
 * `wp-content`, so a working directory beneath it would grow the very tree
 * it is capturing; that folder is one of `Brawnbase_Archive_Exclusions`'
 * built-in rules, so the walker never enters it, and the walker also skips
 * this root by its real path wherever a filter moves it.
 */
final class Brawnbase_Archive_Local_Paths {

	/**
	 * The working directory root. Filterable so a host with a constrained or
	 * unwritable system temp directory can point this at its own writable
	 * location — the same escape hatch `sitebackup.working_directory`
	 * provides cloud-side, for the identical reason.
	 */
	public static function root(): string {
		/**
		 * Filters the full-site archiver's local staging directory.
		 *
		 * @param string $path Default: `Brawnbase_Scratch_Directory::base() . 'archive/'`, under uploads (`plans/phase_112.md` `112.5`, review round 2).
		 */
		$path = (string) apply_filters( 'brawnbase_archive_working_directory', Brawnbase_Scratch_Directory::base() . 'archive/' );

		return trailingslashit( wp_normalize_path( $path ) );
	}

	/**
	 * Whether the working directory, as its filter leaves it, is a folder on
	 * this server's disk: never remote storage, which would receive the
	 * site's raw database dump (`plans/phase_112.md` `112.5b`).
	 */
	public static function is_local(): bool {
		return Brawnbase_Scratch_Directory::is_local( self::root() );
	}

	/**
	 * Ensures the working directory exists, is this site's own and protected
	 * from directory listing and execution (`Brawnbase_Scratch_Directory::ensure()`),
	 * and returns its path: it holds a raw, unencrypted copy of the site's own
	 * database dump while a capture is in flight.
	 *
	 * @throws RuntimeException When the folder is a symlink or another account's.
	 */
	public static function ensure_root(): string {
		return Brawnbase_Scratch_Directory::ensure( self::root() );
	}

	/**
	 * Whether `$site_backup_id` is shaped like a real UUID.
	 *
	 * `/code-review high` finding, session `12.5b`: `zip_path()`/
	 * `manifest_path()`/`database_dump_path()` used to interpolate the id
	 * straight into a filesystem path with no shape check at all — harmless
	 * today, since every caller's id ultimately traces back to
	 * `SiteBackup::id` (a real Laravel UUID column) via `GET api/site-backup/status`,
	 * but defence-in-depth against a malformed or corrupted value costs
	 * nothing here and this is the one place every path this class hands out
	 * passes through. Not anchored to a specific UUID version (v4 vs v7) —
	 * only the general `8-4-4-4-12` hex shape, since this class has no
	 * business assuming which the cloud side uses.
	 *
	 * @param string $site_backup_id The candidate id.
	 */
	public static function is_valid_site_backup_id( string $site_backup_id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $site_backup_id );
	}

	/**
	 * The run's local scratch archive of `wp-content`.
	 *
	 * @param string $site_backup_id The run this capture belongs to.
	 *
	 * @throws InvalidArgumentException If `$site_backup_id` is not shaped like a UUID.
	 */
	public static function zip_path( string $site_backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $site_backup_id ) . '-files.zip';
	}

	/**
	 * The run's central-directory scratch file: one binary record per entry
	 * `Brawnbase_Zip_Append_Writer` has appended to {@see self::zip_path()},
	 * copied into the archive and deleted once the walk finishes.
	 *
	 * @param string $site_backup_id The run this capture belongs to.
	 *
	 * @throws InvalidArgumentException If `$site_backup_id` is not shaped like a UUID.
	 */
	public static function zip_directory_path( string $site_backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $site_backup_id ) . '-files.zipdir';
	}

	/**
	 * The run's accumulated NDJSON manifest scratch file — one line per file
	 * the walker has added so far, assembled into `manifest.json` and deleted
	 * once the walk finishes ({@see Brawnbase_Archive_Walker::finalize()}).
	 *
	 * @param string $site_backup_id The run this capture belongs to.
	 *
	 * @throws InvalidArgumentException If `$site_backup_id` is not shaped like a UUID.
	 */
	public static function manifest_path( string $site_backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $site_backup_id ) . '-manifest.ndjson';
	}

	/**
	 * The JSON copy of a manifest scratch file that the final tick writes
	 * beside it before zipping it
	 * (`Brawnbase_Archive_Walker::write_manifest_json()`), and
	 * {@see self::purge()} removes: one name for both.
	 *
	 * @param string $ndjson_path The manifest scratch file ({@see self::manifest_path()}).
	 */
	public static function json_copy_of( string $ndjson_path ): string {
		$json_path = preg_replace( '/\.ndjson$/', '.json', $ndjson_path );

		return is_string( $json_path ) ? $json_path : $ndjson_path . '.json';
	}

	/**
	 * The run's local scratch database dump.
	 *
	 * @param string $site_backup_id The run this capture belongs to.
	 *
	 * @throws InvalidArgumentException If `$site_backup_id` is not shaped like a UUID.
	 */
	public static function database_dump_path( string $site_backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $site_backup_id ) . '-database.sql.gz';
	}

	/**
	 * Where a plugin build older than the gzip dump (`plans/phase_87.md`
	 * `87.2b`) wrote its plain SQL. A run that build started is restarted, and
	 * this file, a plaintext copy of the whole database, is removed with it.
	 *
	 * @param string $site_backup_id The run this capture belongs to.
	 *
	 * @throws InvalidArgumentException If `$site_backup_id` is not shaped like a UUID.
	 */
	public static function legacy_database_dump_path( string $site_backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $site_backup_id ) . '-database.sql';
	}

	/**
	 * This run's OWN "next baseline" scratch file (Phase 12 session 12.7) —
	 * every file the walk visited, changed or not, streamed here regardless
	 * of whether the walk is running incrementally. Distinct from a
	 * `site_backup_id`-KEYED path in one important way: once the run's
	 * files upload is confirmed complete,
	 * {@see Brawnbase_Archive_Baseline::commit()} COPIES this file's content
	 * to a fixed, never-purged location — this path itself is still purged
	 * with the rest of the run's scratch files once that copy has happened.
	 *
	 * @param string $site_backup_id The run this capture belongs to.
	 *
	 * @throws InvalidArgumentException If `$site_backup_id` is not shaped like a UUID.
	 */
	public static function next_baseline_manifest_path( string $site_backup_id ): string {
		return self::ensure_root() . self::require_valid_id( $site_backup_id ) . '-next-baseline.ndjson';
	}

	/**
	 * Returns `$site_backup_id` unchanged, or throws.
	 *
	 * @param string $site_backup_id The candidate id.
	 *
	 * @throws InvalidArgumentException If `$site_backup_id` is not shaped like a UUID.
	 */
	private static function require_valid_id( string $site_backup_id ): string {
		if ( ! self::is_valid_site_backup_id( $site_backup_id ) ) {
			throw new InvalidArgumentException( esc_html( 'Brawnbase: refusing to build a local path from a non-UUID-shaped site_backup_id.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML; esc_html() here only satisfies the sniff.
		}

		return $site_backup_id;
	}

	/**
	 * Removes every local file this class ever hands out a path for, for the
	 * given run — called once a run's artifacts have both been confirmed
	 * uploaded, or when a run is abandoned in favour of a newer one. Where
	 * the working folder is remote storage nothing was written, and its paths
	 * are not read (`plans/phase_112.md` `112.5b`).
	 *
	 * @param string $site_backup_id The run whose local scratch files to remove.
	 */
	public static function purge( string $site_backup_id ): void {
		if ( ! self::is_local() ) {
			return;
		}

		$paths = array(
			self::zip_path( $site_backup_id ),
			self::zip_directory_path( $site_backup_id ),
			self::manifest_path( $site_backup_id ),
			// Its JSON copy, left by a tick that died between writing and
			// zipping it (`112.7`'s guidelines pass).
			self::json_copy_of( self::manifest_path( $site_backup_id ) ),
			self::database_dump_path( $site_backup_id ),
			self::legacy_database_dump_path( $site_backup_id ),
			self::next_baseline_manifest_path( $site_backup_id ),
		);

		foreach ( $paths as $path ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}
}
