<?php
/**
 * Unpacks a downloaded full-site files archive and swaps it into `wp-content`.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-path-safety.php';
require_once __DIR__ . '/class-brawnbase-archive-manifest-format.php';
require_once __DIR__ . '/class-brawnbase-archive-exclusions.php';
require_once __DIR__ . '/class-brawnbase-scratch-directory.php';
require_once __DIR__ . '/class-brawnbase-restore-local-paths.php';
require_once __DIR__ . '/class-brawnbase-restore-swap.php';
require_once __DIR__ . '/class-brawnbase-restore-opcache.php';

/**
 * The step that puts a backup's files in place. The unpacking is the restore's
 * one non-resumable step ({@see Brawnbase_Restore_Run_State::PHASE_UNPACKING_FILES});
 * the swap after it resumes from its journal (`plans/phase_112.md` `112.1g`).
 *
 * ## The sequence
 *
 * 1. Extract EVERY zip in `$zip_paths`, IN ORDER, into one unpacked tree in
 *    the staging folder under `uploads/brawnbase/`
 *    ({@see Brawnbase_Restore_Local_Paths::unpack_staging_dir()}), never into
 *    `wp-content` itself, so a failed or interrupted unpack never leaves the
 *    site half replaced. **Phase 12 session 12.7**: `$zip_paths` is a CHAIN,
 *    baseline first: the first extraction populates the tree fully, and each
 *    later one first applies that link's OWN recorded `deleted` paths
 *    ({@see self::apply_deletions()}), then OVERLAYS its files. Each link is
 *    read in its own schema ({@see Brawnbase_Archive_Manifest_Format}), so a
 *    chain may start from a baseline an older plugin captured. A scratch
 *    folder or an `uploads/brawnbase/` an archive carries is never restored.
 *    A restore of only what changed fills the tree itself, over several ticks,
 *    and takes the steps below ({@see self::ready_staged()}).
 * 2. Give the tree the live `wp-content`'s permissions.
 * 3. Write the archive's PHP files to a list beside the downloads
 *    ({@see Brawnbase_Restore_Local_Paths::php_files_list_path()}), for the
 *    opcode cache once the files are in place.
 *
 * The site stays open throughout, and nothing it reads changes. The swap of
 * `wp-content`'s entries runs later, in the restore's one short closed
 * request, beside the database's rename (`Brawnbase_Restore_Switch`,
 * `plans/phase_112.md` `112.5c`); once the site is open again,
 * {@see self::after_switch()} puts the kept paths below a moved folder back
 * from the snapshot and keeps what is left of it as a `-kept-` copy the
 * person deletes ({@see Brawnbase_Restore_Swap::keep_snapshot()}).
 *
 * **The running plugin keeps its version.** This orchestrator's later phases
 * (the database import, then a fresh WP-Cron dispatch) load classes from
 * `BRAWNBASE_DIR`, and a backup captured with another plugin version would
 * otherwise swap in other code mid-run, which can fatal and strand the run
 * with its files restored and its database never imported. A site's installed
 * Brawnbase version is managed through updates, never as a side effect of
 * restoring a backup. Since `112.1g` the plugin's folder is never moved at
 * all, rather than moved back from the snapshot after the swap.
 *
 * **The database and the files switch together** (`112.5c`): the swap and the
 * tables' rename run in one request, so a database that fails to import
 * leaves the files as they were too.
 */
final class Brawnbase_Restore_Unpacker {

	use Brawnbase_Archive_Log;

	/**
	 * Memory a decoded inventory takes per byte of its JSON, the string read
	 * included: `json_decode()` of a 19.4 MB inventory of 100,000 entries and
	 * 20,000 deletions took 73.5 MB (3.8 per byte) on PHP 8.5, measured
	 * 2026-12-11, plus the string itself, rounded up.
	 */
	private const INVENTORY_MEMORY_FACTOR = 5;

	/**
	 * Unpacks every zip in `$zip_paths`, IN ORDER, into the staging folder,
	 * ready for the switch. Nothing in `wp-content` changes.
	 *
	 * @param string             $backup_id      The backup being restored — used to derive every local path this method touches.
	 * @param array<int, string> $zip_paths      The already-downloaded, checksum-verified files chain, baseline first (Phase 12 session 12.7).
	 * @param callable|null      $keep_from_live Called with the unpacked folder once every link is extracted; returns paths, in the exclusion rules' form, to leave as the site has them. A restore that keeps members passes it (`docs/adr/0098` d2, d9): which plugins' folders it keeps depends on the versions the backup's own files hold.
	 * @return array{kept: list<string>}|WP_Error The paths `$keep_from_live` named, or why the files cannot be restored; nothing on the site changed.
	 */
	public static function unpack( string $backup_id, array $zip_paths, ?callable $keep_from_live = null ) {
		$filesystem = self::begin( $backup_id );

		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		$staging = Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id );

		Brawnbase_Restore_Local_Paths::remove_directory_recursive( $staging );

		$php_paths = array();

		foreach ( array_values( $zip_paths ) as $index => $zip_path ) {
			// The baseline (index 0) never carries a `deleted` list of its
			// own — nothing preceded it in the chain to remove anything FROM.
			if ( ! self::extract( $zip_path, $staging, $index > 0, $php_paths ) ) {
				Brawnbase_Restore_Local_Paths::remove_directory_recursive( $staging );

				return self::not_unpacked();
			}
		}

		return self::make_ready( $backup_id, $filesystem, $keep_from_live, array_keys( $php_paths ) );
	}

	/**
	 * Makes a staging folder that already holds every restored file ready for
	 * the switch, as {@see self::unpack()} does the one it fills: a restore of
	 * only what changed (`plans/phase_105.md` `105.9ae`) fills it over several
	 * ticks, with the site's matching files kept
	 * ({@see Brawnbase_Restore_File_Check}) and the rest fetched
	 * ({@see Brawnbase_Restore_File_Fetch}). Nothing in `wp-content` changes.
	 * Either way the same files reach the plugins' and themes' check against
	 * WordPress.org and the switch.
	 *
	 * @param string        $backup_id      The backup being restored.
	 * @param callable|null $keep_from_live {@see self::unpack()}.
	 * @param callable|null $php_paths      Called once the staging folder is known to hold the restore, after the time limit is lifted: the PHP files it holds, relative to `wp-content`, which leave the opcode cache once they are in place; it, or its answer, `null` to drop every PHP file the swap moves in instead ({@see self::forget_restored_code()}).
	 * @return array{kept: list<string>}|WP_Error {@see self::unpack()}.
	 */
	public static function ready_staged( string $backup_id, ?callable $keep_from_live = null, ?callable $php_paths = null ) {
		$filesystem = self::begin( $backup_id );

		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		if ( ! is_dir( Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id ) ) ) {
			self::log_archive_message( "there is no restored wp-content to switch in for {$backup_id}; wp-content was not touched." );

			return new WP_Error( 'brawnbase_restore_nothing_staged', __( 'The restored files were not found to put in place. Nothing on this site was changed.', 'brawnbase' ) );
		}

		$paths = null === $php_paths ? null : $php_paths();

		return self::make_ready( $backup_id, $filesystem, $keep_from_live, is_array( $paths ) ? array_values( array_filter( $paths, 'is_string' ) ) : null );
	}

	/**
	 * What both ways of filling the staging folder start with: PHP's time
	 * limit lifted, WordPress's direct filesystem, no swap unfinished and no
	 * snapshot unresolved.
	 *
	 * @param string $backup_id The backup being restored.
	 * @return WP_Filesystem_Base|WP_Error
	 */
	private static function begin( string $backup_id ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- best-effort only; see Brawnbase_Archive_Walker::finalize()'s identical note. Unpacking a whole wp-content tree is this class's own one non-resumable step.
		}

		$filesystem = Brawnbase_Restore_Swap::filesystem();

		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		if ( null !== Brawnbase_Restore_Swap::journal() ) {
			return new WP_Error( 'brawnbase_restore_swap_unfinished', __( 'An earlier restore\'s files are still being moved into place. Nothing on this site was changed. Contact support.', 'brawnbase' ) );
		}

		// Never overwrite a snapshot left behind by a PREVIOUS attempt for this
		// same backup id: it may be the only copy of what `wp-content` held.
		if ( is_dir( Brawnbase_Restore_Local_Paths::safety_snapshot_dir( $backup_id ) ) ) {
			self::log_archive_message( "refusing to overwrite an existing pre-restore snapshot for {$backup_id}; resolve it manually before retrying." );

			return new WP_Error( 'brawnbase_restore_snapshot_exists', __( 'An earlier restore of this backup left a copy of this site\'s files. Nothing on this site was changed. Once you have checked that you do not need it, delete it under "A restore left a copy of your files" on the Backup tab, then restore again.', 'brawnbase' ) );
		}

		return $filesystem;
	}

	/**
	 * The failure both ways of filling the staging folder end in.
	 */
	private static function not_unpacked(): WP_Error {
		return new WP_Error( 'brawnbase_restore_not_unpacked', __( 'The restored files could not be unpacked. Nothing on this site was changed.', 'brawnbase' ) );
	}

	/**
	 * Steps 2 and 3 of this class's docblock, on a staging folder that holds
	 * every restored file.
	 *
	 * @param string                  $backup_id      The backup being restored.
	 * @param WP_Filesystem_Base      $filesystem     WordPress's direct filesystem.
	 * @param callable|null           $keep_from_live {@see self::unpack()}.
	 * @param array<int, string>|null $php_paths      The PHP files the staging folder holds, or `null` when they are not known: no list is left, and the opcode cache drops every PHP file the swap moves in.
	 * @return array{kept: list<string>}|WP_Error
	 */
	private static function make_ready( string $backup_id, WP_Filesystem_Base $filesystem, ?callable $keep_from_live, ?array $php_paths ) {
		$staging = Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id );

		// A scratch folder is never restored (`112.1g`, Vote 25's condition 4):
		// another site's archive may carry its own, and this site's stays.
		// Nor is the folder named for the plugin under uploads (`112.5b`,
		// brawnbase-ef's condition 3), at its usual place or at this site's.
		foreach ( Brawnbase_Scratch_Directory::entries_in( $staging, Brawnbase_Scratch_Directory::LEGACY_PREFIX ) as $foreign_scratch ) {
			Brawnbase_Restore_Local_Paths::remove_directory_recursive( $foreign_scratch );
		}

		foreach ( array_unique( array_filter( array( 'uploads/' . Brawnbase_Scratch_Directory::UPLOADS_FOLDER, Brawnbase_Scratch_Directory::folder_under_content() ) ) ) as $plugin_uploads ) {
			$staged_copy = $staging . '/' . $plugin_uploads;

			if ( is_link( $staged_copy ) || is_file( $staged_copy ) ) {
				wp_delete_file( $staged_copy );
			} else {
				Brawnbase_Restore_Local_Paths::remove_directory_recursive( $staged_copy );
			}
		}

		$kept = null === $keep_from_live ? array() : array_values( array_filter( (array) $keep_from_live( $staging ), 'is_string' ) );

		self::match_live_permissions( $filesystem, $staging );

		// The archive's PHP files, for the opcode cache once they are in place
		// ({@see self::forget_restored_code()}): a file, since a site with
		// tens of thousands of them would pass a small `max_allowed_packet`
		// in an option.
		$list = Brawnbase_Restore_Local_Paths::php_files_list_path( $backup_id );

		if ( null === $php_paths ) {
			wp_delete_file( $list );
		} elseif ( ! $filesystem->put_contents( $list, implode( "\n", $php_paths ) ) ) {
			Brawnbase_Restore_Local_Paths::remove_directory_recursive( $staging );

			return self::not_unpacked();
		}

		return array( 'kept' => $kept );
	}

	/**
	 * Once the switch has moved the files and the site is open again: the
	 * paths the kept rules match below a moved folder are put back from the
	 * snapshot, the snapshot is kept under a name of its own as a copy a
	 * person deletes on the Backup tab, or removed when nothing was replaced,
	 * and the journal is forgotten. Kept as UpdraftPlus keeps its `-old`
	 * folders until its *Delete Old Directories* (owner, 2026-12-15: *"Keep
	 * all"*, uploads included, `plans/phase_112.md` `112.14`): something
	 * added since the backup inside a folder the restore replaced (a language
	 * file, a font) is still there to take back. Its
	 * walk of the snapshot grows with the old `wp-content`'s folders, which is
	 * why it runs here and never in the closed request. Run again by the next
	 * tick when one dies here, so each step may find its work done.
	 *
	 * @param array<string, mixed> $journal The swapped journal ({@see Brawnbase_Restore_Swap::journal()}).
	 */
	public static function after_switch( array $journal ): void {
		global $wp_filesystem;

		$snapshot = (string) $journal['snapshot'];

		// A journal 1.5.x planned (`112.6b`): core's temporary backups of the
		// plugins and themes it installed over go, with the plugin's own
		// remover, which stops at links (`docs/adr/0129` § 1). A journal this
		// version planned has none: the site's old copies are in the snapshot.
		$replaced = array();

		foreach ( $journal['moves'] as $move ) {
			if ( isset( $move[2] ) && in_array( $move[1], (array) ( $journal['replacing'] ?? array() ), true ) ) {
				$replaced[] = array( $move[1], $move[2] );
			}
		}

		if ( array() !== $replaced ) {
			Brawnbase_Restore_Item_Installer::forget( $replaced );
		}

		// The kept paths go back first, so the copy holds only what the
		// restore replaced. A kept path that did not go back, or what a request
		// made while files moved (`Brawnbase_Restore_Swap::push_aside()`),
		// stays in it too. Only empty folders are removed, so nothing is
		// followed through a link.
		self::keep_excluded_paths( $snapshot, $journal['kept_rules'] );

		if ( $wp_filesystem instanceof WP_Filesystem_Base && is_dir( $snapshot ) && ! is_link( $snapshot ) && ! Brawnbase_Restore_Swap::remove_empty_folders( $wp_filesystem, $snapshot ) ) {
			Brawnbase_Restore_Swap::keep_snapshot( $wp_filesystem, $snapshot );
		}

		Brawnbase_Restore_Swap::clear();
	}

	/**
	 * Drops the restored PHP files from the web server's opcode cache, from
	 * the list {@see self::make_ready()} wrote, or, with none, every PHP file
	 * under each entry the swap moved in.
	 *
	 * @param string               $backup_id The backup restored.
	 * @param array<string, mixed> $journal   The swapped journal.
	 */
	public static function forget_restored_code( string $backup_id, array $journal ): void {
		$list = Brawnbase_Restore_Local_Paths::php_files_list_path( $backup_id );

		if ( ! is_file( $list ) ) {
			self::forget_moved_code( $journal );

			return;
		}

		$lines = file( $list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

		self::forget_compiled_code( false === $lines ? array() : $lines );
	}

	/**
	 * {@see self::forget_compiled_code()} for a resumed swap, which no longer
	 * holds the archive's list: every PHP file under each entry the swap moved
	 * in, through core's own `wp_opcache_invalidate_directory()`, which lists
	 * through the direct `$wp_filesystem` the swap set up.
	 *
	 * @param array<string, mixed> $journal The swapped journal.
	 */
	private static function forget_moved_code( array $journal ): void {
		$staging = (string) $journal['staging'];
		$paths   = array();

		foreach ( $journal['moves'] as $move ) {
			if ( str_starts_with( $move[0], $staging . '/' ) ) {
				$paths[] = $move[1];
			}
		}

		Brawnbase_Restore_Opcache::forget( array(), $paths );
	}

	/**
	 * Tells PHP's opcode cache that every PHP file the archive wrote into
	 * `wp-content` changed, through core's own `wp_opcache_invalidate()`,
	 * forced as core's own walk forces it, as core's `move_dir()` does for a
	 * folder it moves (`plans/phase_112.md` `112.1e`, Vote 25). On a host that
	 * does not check file times (`opcache.validate_timestamps` off), the cache
	 * otherwise went on running the replaced plugins' and themes' compiled
	 * code, so a restore after a compromise kept serving the compromised code
	 * until PHP restarted. Forced, because a restored file can carry the time
	 * of the one it replaces (a backdoor stamped with the original's), and an
	 * unforced invalidation skips a script whose time matches.
	 *
	 * The paths are the archive's own PHP entries, gathered while extracting,
	 * so nothing is listed again and the paths the restore kept from the live
	 * site (unchanged, and possibly large) are never visited. Core's
	 * `wp_opcache_invalidate_directory()` is not called: it lists through
	 * `$wp_filesystem`, which a cron tick has not set up, and reads every
	 * entry's owner, group, size and time. Run last, once the snapshot is
	 * kept under its own name and the journal cleared, so nothing here can
	 * leave a swapped restore looking unswapped.
	 *
	 * The cache cleared must be the web server's: a tick run from the command
	 * line (`DISABLE_WP_CRON` with `wp cron event run`) has a cache of its own,
	 * so the paths go to `Brawnbase_Restore_Opcache`, which clears them on a
	 * web request (`112.1g`, Vote 25's condition 5).
	 *
	 * @param array<int, string> $php_paths Paths relative to `wp-content`.
	 */
	private static function forget_compiled_code( array $php_paths ): void {
		if ( array() === $php_paths ) {
			return;
		}

		$content = trailingslashit( WP_CONTENT_DIR );

		Brawnbase_Restore_Opcache::forget(
			array_map(
				static function ( string $relative ) use ( $content ): string {
					return $content . $relative;
				},
				$php_paths
			),
			array()
		);
	}

	/**
	 * Gives the unpacked tree the permissions of the `wp-content` it is about
	 * to replace, before the swap (`plans/phase_105.md` `105.9p`): every
	 * directory the live `wp-content`'s mode, every file the live
	 * `wp-content/index.php`'s, falling back to `FS_CHMOD_DIR`/`FS_CHMOD_FILE`
	 * and then 0755/0644 when either cannot be read, as core's upgrader does.
	 *
	 * The staging folder is made by `wp_mkdir_p()`, which copies the mode of
	 * the folder above it. On cPanel that is the document root, often `0750`
	 * with the web server's group, so the restored `wp-content` was unreadable
	 * to the web server: on brawnbase.site the theme, every plugin's assets
	 * and this plugin's own scripts all answered 404 after a restore, until 59
	 * folders were set to 0755 by hand. Symlinks are left alone: a mode set
	 * through one lands on what it points at.
	 *
	 * @param WP_Filesystem_Base $filesystem The direct filesystem.
	 * @param string             $staging    The unpacked tree.
	 */
	private static function match_live_permissions( WP_Filesystem_Base $filesystem, string $staging ): void {
		$dir_mode  = self::mode_of( WP_CONTENT_DIR, defined( 'FS_CHMOD_DIR' ) ? (int) FS_CHMOD_DIR : 0755 );
		$file_mode = self::mode_of( WP_CONTENT_DIR . '/index.php', defined( 'FS_CHMOD_FILE' ) ? (int) FS_CHMOD_FILE : 0644 );

		$entries = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $staging, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $entries as $entry ) {
			if ( ! $entry instanceof SplFileInfo || $entry->isLink() ) {
				continue;
			}

			// Best-effort per entry, through WordPress's own direct `chmod()`.
			$filesystem->chmod( $entry->getPathname(), $entry->isDir() ? $dir_mode : $file_mode );
		}
	}

	/**
	 * The permission bits of `$path`, or `$fallback` when it cannot be read.
	 *
	 * @param string $path     The file or folder.
	 * @param int    $fallback The mode to use instead.
	 */
	private static function mode_of( string $path, int $fallback ): int {
		$perms = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file is the fallback case, not an error.

		return false === $perms ? $fallback : $perms & 0777;
	}

	/**
	 * Moves every path the kept rules match below a folder the swap moved from
	 * the pre-restore snapshot back into the restored `wp-content`, in place of
	 * any copy the archive held. A capture leaves those paths out, so without
	 * this the snapshot's removal deleted them: another backup plugin's
	 * archives, a page cache, a debug log (`plans/phase_87.md` `87.2b`, once the
	 * defaults began excluding them). What was never backed up is never
	 * replaced, on a restore in place and, for the target's own caches and
	 * backups, on a host migration. A kept path at the top of `wp-content` was
	 * never moved (`Brawnbase_Restore_Swap`), so it is not in the snapshot.
	 *
	 * The snapshot's own `recreated/` folder is skipped: it mirrors nothing in
	 * `wp-content`, so a rule with a wildcard that matched inside it would have
	 * made a `wp-content/recreated/` (`plans/phase_112.md` `112.7g`).
	 *
	 * Moved with WordPress's direct `move()`, on the snapshot's own device
	 * (`112.1g`), never copied. A path that does not move back leaves the
	 * snapshot kept under a new name and logged, rather than deleted with it.
	 *
	 * @param string             $snapshot The pre-restore snapshot.
	 * @param array<int, string> $rules    The kept rules.
	 * @param string             $relative The folder being walked, relative to `wp-content` (`''` for the root).
	 * @return bool Whether every kept path is back in place.
	 */
	private static function keep_excluded_paths( string $snapshot, array $rules, string $relative = '' ): bool {
		if ( array() === $rules || ! is_dir( $snapshot ) ) {
			return true;
		}

		$entries = @scandir( '' === $relative ? $snapshot : $snapshot . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable folder is skipped; see the docblock.

		if ( false === $entries ) {
			return true;
		}

		$kept = true;

		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			if ( '' === $relative && Brawnbase_Restore_Swap::RECREATED_FOLDER === $entry ) {
				continue;
			}

			$path   = '' === $relative ? $entry : $relative . '/' . $entry;
			$source = $snapshot . '/' . $path;

			if ( Brawnbase_Archive_Exclusions::is_excluded( 'wp-content/' . $path, $rules ) ) {
				$kept = self::move_into_place( $source, WP_CONTENT_DIR . '/' . $path ) && $kept;
			} elseif ( is_dir( $source ) && ! is_link( $source ) ) {
				$kept = self::keep_excluded_paths( $snapshot, $rules, $path ) && $kept;
			}
		}

		return $kept;
	}

	/**
	 * Puts one kept path in place of whatever the restore wrote there.
	 *
	 * @param string $source Its pre-restore location, in the snapshot.
	 * @param string $target Its location in the restored `wp-content`.
	 */
	private static function move_into_place( string $source, string $target ): bool {
		global $wp_filesystem;

		if ( is_dir( $target ) && ! is_link( $target ) ) {
			Brawnbase_Restore_Local_Paths::remove_directory_recursive( $target );
		} elseif ( file_exists( $target ) || is_link( $target ) ) {
			wp_delete_file( $target );
		}

		if ( $wp_filesystem instanceof WP_Filesystem_Base && wp_mkdir_p( dirname( $target ) ) && $wp_filesystem->move( $source, $target ) ) {
			return true;
		}

		self::log_archive_message( "could not keep {$target} through the restore; its pre-restore copy stays in the restore's snapshot." );

		return false;
	}

	/**
	 * Extracts one link's site files into `$destination`, creating it if
	 * necessary, and returns its decoded inventory.
	 *
	 * Entry by entry, by each entry's RAW name, rather than
	 * `ZipArchive::extractTo()`: libzip reads a name without the UTF-8 flag as
	 * CP437 and `extractTo()` writes the converted name, so a file whose name
	 * is not UTF-8 came back under a different name (`plans/phase_87.md`
	 * `87.2b`). From schema 3 each site file's name carries the `wp-content/`
	 * prefix, which is cut here; the inventory itself is never written to
	 * disk, so it can neither be served from `wp-content` nor collide with a
	 * site file. Only regular files are written, whatever an entry's external
	 * attributes claim.
	 *
	 * A delta's deletions are applied BEFORE its files are written. The two
	 * never name the same path (a deleted path is one the delta's walk did
	 * not find), and the order matters when a path changed kind between
	 * captures: a file that became a folder must be gone before the folder's
	 * files land, and a folder that became a file must be emptied, and so
	 * removed ({@see self::remove_emptied_parents()}), before the file is
	 * written. Deleting afterwards made such a restore fail outright
	 * (`plans/phase_87.md` `87.2b`).
	 *
	 * Returns false when the archive cannot be read, holds an unsafe name, or
	 * has no readable inventory: the walker adds the inventory last, so its
	 * absence means a truncated or unrelated file. Files already written for
	 * this link stay in the staging directory, which the caller removes.
	 *
	 * @param string              $zip_path        The archive to extract.
	 * @param string              $destination     Where to extract it to.
	 * @param bool                $apply_deletions Whether this link is a delta, whose `deleted` paths apply.
	 * @param array<string, true> $php_paths Gathers each PHP file written, relative to `$destination`, for {@see self::forget_compiled_code()}.
	 */
	private static function extract( string $zip_path, string $destination, bool $apply_deletions, array &$php_paths ): bool {
		if ( ! file_exists( $zip_path ) ) {
			return false;
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $zip_path ) ) {
			return false;
		}

		try {
			$schema = self::inventory_schema( $zip );

			if ( null === $schema ) {
				self::log_archive_message( "refusing to extract {$zip_path}: it has no readable " . Brawnbase_Archive_Manifest_Format::INVENTORY_NAME . '.' );

				return false;
			}

			// A newer plugin's layout is not this one's to guess at.
			if ( $schema > Brawnbase_Archive_Manifest_Format::SCHEMA_VERSION ) {
				self::log_archive_message( "refusing to extract {$zip_path}: its manifest schema {$schema} is newer than this plugin reads; update the plugin first." );

				return false;
			}

			if ( ! self::is_zip_safe_to_extract( $zip ) ) {
				self::log_archive_message( "refusing to extract {$zip_path}: it contains an unsafe entry name (path traversal or an absolute path)." );

				return false;
			}

			$prefix = Brawnbase_Archive_Manifest_Format::content_prefix( $schema );

			wp_mkdir_p( $destination );

			// Only a delta's inventory is decoded whole: its `deleted` list is
			// at the end, and a delta lists only what changed.
			if ( $apply_deletions ) {
				if ( ! self::inventory_fits_in_memory( $zip ) ) {
					self::log_archive_message( "refusing to extract {$zip_path}: its manifest is too large to read within this server's PHP memory_limit; the restore was not applied." );

					return false;
				}

				$inventory = json_decode( (string) $zip->getFromName( Brawnbase_Archive_Manifest_Format::INVENTORY_NAME ), true );

				if ( ! is_array( $inventory ) || ! self::apply_deletions( $destination, $inventory, $zip_path ) ) {
					self::log_archive_message( "could not apply the deletions recorded in {$zip_path}; the restore was not applied." );

					return false;
				}
			}

			for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is PHP's own native property name, not ours to rename.
				$name = (string) $zip->getNameIndex( $i, ZipArchive::FL_ENC_RAW );

				if ( Brawnbase_Archive_Manifest_Format::INVENTORY_NAME === $name ) {
					continue;
				}

				// A schema-3 archive holds nothing else at its root; anything
				// that is there is not a site file, and is not restored.
				if ( '' !== $prefix && ! str_starts_with( $name, $prefix ) ) {
					continue;
				}

				$relative = substr( $name, strlen( $prefix ) );

				if ( ! self::extract_entry( $zip, $i, trailingslashit( $destination ) . $relative ) ) {
					self::log_archive_message( "could not extract an entry of {$zip_path}; the restore was not applied." );

					return false;
				}

				if ( str_ends_with( strtolower( $relative ), '.php' ) ) {
					$php_paths[ $relative ] = true;
				}
			}

			return true;
		} finally {
			$zip->close();
		}
	}

	/**
	 * Whether a delta's inventory can be decoded whole in the memory PHP has
	 * left (`113.6`'s review). Read past it, the tick dies on `memory_limit`
	 * at the same entry every time and the restore never ends; refused, it
	 * ends with its reason. No limit (`-1`) fits anything.
	 *
	 * @param ZipArchive $zip The open archive.
	 */
	private static function inventory_fits_in_memory( ZipArchive $zip ): bool {
		$stat = $zip->statName( Brawnbase_Archive_Manifest_Format::INVENTORY_NAME );

		if ( ! is_array( $stat ) ) {
			return false;
		}

		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return $limit <= 0 || $stat['size'] * self::INVENTORY_MEMORY_FACTOR <= $limit - memory_get_usage( true );
	}

	/**
	 * The schema the archive's inventory declares, from its first bytes, or
	 * `null` when it has none.
	 *
	 * @param ZipArchive $zip The open archive.
	 */
	private static function inventory_schema( ZipArchive $zip ): ?int {
		$stream = $zip->getStream( Brawnbase_Archive_Manifest_Format::INVENTORY_NAME );

		if ( false === $stream ) {
			return null;
		}

		$head = fread( $stream, Brawnbase_Archive_Manifest_Format::HEAD_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return false === $head ? null : Brawnbase_Archive_Manifest_Format::schema_of_head( $head );
	}

	/**
	 * Streams one entry to `$target`, never holding it whole in memory.
	 *
	 * @param ZipArchive $zip    The open archive.
	 * @param int        $index  The entry's index.
	 * @param string     $target Where to write it.
	 */
	private static function extract_entry( ZipArchive $zip, int $index, string $target ): bool {
		$input = $zip->getStreamIndex( $index );

		if ( false === $input ) {
			return false;
		}

		$output = wp_mkdir_p( dirname( $target ) ) ? @fopen( $target, 'wb' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked below; see this class's own docblock for why direct filesystem calls are the right choice here.

		if ( false === $output ) {
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return false;
		}

		$copied = stream_copy_to_stream( $input, $output );
		$stat   = $zip->statIndex( $index );

		fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$closed = fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		// A short copy is a full disk or a corrupt entry: libzip reports a
		// CRC mismatch only as a read error, never as an exception.
		return $closed && false !== $copied && is_array( $stat ) && $copied === $stat['size'];
	}

	/**
	 * Validates every entry name in `$zip` BEFORE anything is extracted —
	 * neither `ZipArchive::extractTo()` nor {@see self::extract()}'s own
	 * per-entry writes validate a name, and this archive was captured by a WordPress site this platform treats as
	 * SEMI-TRUSTED (`AGENTS.md` § *Core Philosophy*: "a connected WordPress
	 * site holds a scoped credential, never a raw identity claim the
	 * platform accepts on faith"), extracted into the staging folder under
	 * uploads ({@see Brawnbase_Restore_Local_Paths::unpack_staging_dir()}).
	 * Found by `/code-review high`: without this check, a
	 * maliciously-crafted entry name (`../../wp-config.php`, or an absolute
	 * path) could write outside the staging directory during extraction,
	 * before the swap step this class exists to gate ever runs.
	 *
	 * Matches the cloud side's own `BackupArchiveReader` class (Laravel,
	 * `modules/SiteBackup/Services/` — a different codebase/runtime, so
	 * named here in prose rather than `{@see}`) and its reason for never
	 * extracting un-validated. This class needs a FULL-TREE
	 * extraction (the whole unpacked tree is swapped in before the import), so
	 * it validates every entry up front rather than reading
	 * entries one at a time the way that sibling class does.
	 *
	 * @param ZipArchive $zip The already-opened archive to validate.
	 */
	private static function is_zip_safe_to_extract( ZipArchive $zip ): bool {
		for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is PHP's own native property name, not ours to rename.
			// The raw name is the one written to disk ({@see self::extract()});
			// libzip's CP437 reading of it is checked too, as any reader that
			// relies on the default sees that one.
			foreach ( array( $zip->getNameIndex( $i, ZipArchive::FL_ENC_RAW ), $zip->getNameIndex( $i ) ) as $name ) {
				if ( false === $name || self::is_unsafe_zip_entry_name( $name ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * True if `$name` could write outside the extraction destination.
	 * Delegates to {@see Brawnbase_Path_Safety::is_unsafe_relative_path()} —
	 * extracted (`/code-review high` finding, Phase 13 session 13.3) once
	 * clean-file restore, since removed (`plans/phase_112.md` `112.6`), had
	 * shipped a hand-copied duplicate of it.
	 *
	 * @param string $name One zip entry's stored name.
	 */
	private static function is_unsafe_zip_entry_name( string $name ): bool {
		return Brawnbase_Path_Safety::is_unsafe_relative_path( $name );
	}

	/**
	 * Applies one chain link's own recorded deletions — the paths its
	 * `manifest.json` names under `deleted`, i.e. every file the SOURCE site
	 * no longer had when THIS delta was captured (`Brawnbase_Archive_Walker`'s
	 * own docblock, Phase 12 session 12.7). `$inventory` is the link's own,
	 * read from its zip by {@see self::extract()}, which runs this before
	 * writing the link's files. An inventory with no `deleted` list
	 * (schema 1) deletes nothing.
	 *
	 * @param string       $staging   The unpack staging directory, already holding this link's freshly-extracted files.
	 * @param array<mixed> $inventory This link's decoded `manifest.json`.
	 * @param string       $zip_path  The link's own zip path — used only for logging.
	 */
	private static function apply_deletions( string $staging, array $inventory, string $zip_path ): bool {
		$deleted = is_array( $inventory['deleted'] ?? null ) ? $inventory['deleted'] : array();

		foreach ( $deleted as $item ) {
			$relative_path = Brawnbase_Archive_Manifest_Format::decode_path( $item );

			if ( null === $relative_path ) {
				continue;
			}

			// The identical path-traversal check {@see self::is_unsafe_zip_entry_name()}
			// applies to zip entry names — a deletion entry is exactly as
			// untrusted, since it too originates from a semi-trusted site's
			// own archive. A malicious or corrupted deletion naming a path
			// outside the staging tree must refuse the WHOLE restore, never
			// silently skip just that one entry.
			if ( self::is_unsafe_zip_entry_name( $relative_path ) ) {
				self::log_archive_message( "refusing to apply an unsafe deletion entry from {$zip_path}: {$relative_path}" );

				return false;
			}

			$absolute = trailingslashit( $staging ) . $relative_path;

			if ( is_dir( $absolute ) && ! is_link( $absolute ) ) {
				Brawnbase_Restore_Local_Paths::remove_directory_recursive( $absolute );
			} elseif ( file_exists( $absolute ) || is_link( $absolute ) ) {
				wp_delete_file( $absolute );
			}

			self::remove_emptied_parents( $staging, dirname( $absolute ) );
		}

		return true;
	}

	/**
	 * Removes `$directory` and each parent above it that a deletion left
	 * empty, stopping at `$staging`. No capture records an empty folder, so a
	 * fresh full restore never has one, and a chain's must not either: a
	 * deleted plugin's files would otherwise leave its folder behind.
	 *
	 * @param string $staging   The unpack staging directory, never removed.
	 * @param string $directory The deleted path's parent.
	 */
	private static function remove_emptied_parents( string $staging, string $directory ): void {
		global $wp_filesystem;

		$root = untrailingslashit( $staging );

		while ( str_starts_with( $directory, $root . '/' ) && is_dir( $directory ) && ! is_link( $directory ) && array() === array_diff( (array) scandir( $directory ), array( '.', '..' ) ) ) {
			// WordPress's direct `rmdir()`, set up before the unpack
			// (`112.1g`). An empty folder that cannot be removed is left; the
			// restore is still correct.
			if ( ! $wp_filesystem instanceof WP_Filesystem_Base || ! $wp_filesystem->rmdir( $directory ) ) {
				return;
			}

			$directory = dirname( $directory );
		}
	}
}
