<?php
/**
 * Compares this site's own WordPress CORE files against WordPress.org's
 * published checksums.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-fresh-option.php';

/**
 * Phase 13 session `13.1`. Runs entirely WP-side because `docs/adr/0022`
 * deliberately EXCLUDES WordPress core from the full-site archive's own
 * scope ("re-downloadable from wordpress.org") — `12.5`'s manifest never
 * carries a core file hash, so there is nothing for the cloud to compare.
 *
 * Uses WordPress core's OWN bundled `get_core_checksums()`
 * (`wp-admin/includes/update.php` — the same function `wp core
 * verify-checksums`/the auto-updater's own integrity check calls), so this
 * class never builds its own HTTP client or hardcodes the checksums
 * endpoint. `get_core_checksums( $version, $locale )` returns a
 * `path => md5hex` map, or `false` if WordPress.org has nothing published
 * for that exact version/locale pair — this class sends NOTHING to the
 * cloud in that case, rather than reporting a false "clean" (matches the
 * "premium plugin reports uncovered, never clean" principle applied to a
 * core-side gap instead).
 *
 * **Bounded.** Every file it hashes for `modified`/`missing` is one
 * WordPress.org named in the checksums response. The one directory walk is
 * over core's own two folders, `wp-admin/` and `wp-includes/`, never
 * `wp-content/`, and it hashes only the files the checksums do NOT list
 * (`added`, `plans/phase_87.md` `87.2e`): an extra file there is what
 * Wordfence (`scansEnabled_coreUnknown`, on by default) and Sucuri Security
 * both report, since nothing but core belongs in either folder.
 */
final class Brawnbase_Core_Integrity_Checker {

	/**
	 * Default: once per day. Hashing every core file (order of ~1,500-3,000,
	 * depending on version/locale) on every archive-orchestrator cron tick
	 * (every few minutes) would be real, avoidable CPU cost on a shared host
	 * for a check whose answer essentially never changes between core
	 * updates.
	 */
	private const DEFAULT_CHECK_INTERVAL_SECONDS = DAY_IN_SECONDS;

	private const OPTION_LAST_CHECKED = 'brawnbase_core_integrity_last_checked_at';

	/**
	 * When WordPress last replaced its own files, as a Unix time with
	 * microseconds ({@see self::due_now()}, {@see self::should_check()}).
	 */
	private const OPTION_CORE_REPLACED_AT = 'brawnbase_core_integrity_core_replaced_at';

	/**
	 * The option core holds while it replaces its own files:
	 * `Core_Upgrader::upgrade()` takes it before the download and releases it
	 * after `upgrader_process_complete`, and core's own
	 * `wp_delete_all_temp_backups()` waits on it (*"Check if there is a lock
	 * … in which case there is a chance an update is running"*).
	 */
	private const CORE_UPDATE_LOCK_OPTION = 'core_updater.lock';

	/**
	 * How long core's lock holds before core takes it as abandoned:
	 * `Core_Upgrader::upgrade()` asks for *"`create_lock( 'core_updater',
	 * 15 * MINUTE_IN_SECONDS )`"*, and `WP_Upgrader::create_lock()` replaces
	 * a lock older than that.
	 */
	private const CORE_UPDATE_LOCK_SECONDS = 15 * MINUTE_IN_SECONDS;

	/**
	 * The last result not yet delivered to the cloud, kept so a failed
	 * delivery is sent again on the next tick without asking WordPress.org
	 * again (`plans/phase_112.md` `112.7`).
	 */
	private const OPTION_PENDING = 'brawnbase_core_integrity_pending';

	/**
	 * WordPress.org's core checksum list also names the plugin and themes
	 * core bundles, which update on their own schedule or are deleted, so a
	 * site running another Akismet read as "modified core files": 28 of them
	 * on WordPress 7.1.3 with Akismet 5.3 (`plans/phase_87.md` `87.2b`), each
	 * counted toward containment. Files inside a plugin's or theme's
	 * own folder are skipped; plugin files are checked against their own
	 * release by the cloud. Core's own files beside them
	 * (`wp-content/index.php`, `plugins/index.php`, `themes/index.php`,
	 * `plugins/hello.php`) are still checked, a common place to plant code.
	 * A translated package's list also names its `wp-content/languages/`
	 * files, 89 of them in German 7.1, which WordPress updates as language
	 * packs between its own releases: skipped too. That includes the
	 * `.l10n.php` files WordPress loads as PHP, so code planted in one is not
	 * reported: the package's list cannot tell it from an updated pack.
	 * WP-CLI's `core verify-checksums` skips all of `wp-content/`.
	 */
	private const UPDATED_APART_PATTERN = '#^wp-content/(?:(?:plugins|themes)/[^/]+|languages)/#';

	/**
	 * Core's own folders, walked for files WordPress.org does not list
	 * (`87.2e`). Never `wp-content/`, where plugins, themes, uploads and caches
	 * legitimately add files. The checks compare `wp-includes` as
	 * WordPress.org names it, so a site that renamed `WPINC` has no such
	 * folder to walk.
	 */
	private const ADDED_FILE_FOLDERS = array( 'wp-admin', 'wp-includes' );

	/**
	 * The core file that lists every file a core update deletes
	 * (`$_old_files`, plus `$_old_requests_files`), read as data. A file at one of those
	 * paths may have been left behind by an earlier version's update, the case
	 * Wordfence reports as "Old WordPress core file not removed during
	 * update" at low severity, so it is reported apart. Its path proves
	 * nothing about its bytes, so the cloud counts it when PHP can run it,
	 * until it has checked the file's md5 against the releases before the one
	 * that deleted it (`plans/phase_87.md` `87.2i`, `87.2j`).
	 */
	private const UPDATE_CORE_FILE = 'wp-admin/includes/update-core.php';

	/**
	 * The release that deleted `$_old_requests_files`' paths. Unlike
	 * `$_old_files`, that list carries no version comments; its docblock in
	 * `update-core.php` says `@since 6.2.0`, when core moved to Requests 2,
	 * and WordPress.org's checksums agree: `wp-includes/Requests/Auth.php` is
	 * in 6.1.9 and not in 6.2 (checked 2026-10-20). A fixed fact about a
	 * past release, so it never needs to change.
	 */
	private const OLD_REQUESTS_FILES_REMOVED_IN = '6.2';

	/**
	 * A version comment in `$_old_files` (`// 2.5`, `// 4.9.2`,
	 * `// 6.7 - directories`): the paths after it, up to the next one, are
	 * the files that release's update deletes, so that release is the first
	 * without them. Other comments there (`// Added back in 4.9 …`,
	 * `// Don't delete, yet: …`) start with a word and do not match.
	 */
	private const VERSION_COMMENT_PATTERN = '#^//\s*(\d+\.\d+(?:\.\d+)?)\b#';

	/**
	 * Whether a day has passed since the last check asked WordPress.org for
	 * its checksums ({@see self::refresh()}), in a request that started after
	 * WordPress last replaced its own files.
	 *
	 * A request holds the `$wp_version` it loaded at its start. In the
	 * request that updated core it still names the replaced release:
	 * `update_core()` loads the new `wp-includes/version.php` into its own
	 * scope only (its comment: *"DO NOT globalize any variables imported from
	 * `version-current.php` in this function"*), and a WP-Cron auto-update
	 * runs Brawnbase's tick in that same request. So does any request already
	 * running when core was replaced. A check in either would compare the new
	 * files with the old release's checksums and flag nearly every one; the
	 * first request that starts later reads the new version. While core holds
	 * its update lock, it may be replacing its files, so no request checks.
	 *
	 * The day is cut short, too, when an update started after the last check
	 * and stopped partway: one that runs out of time or memory while
	 * `update_core()` copies its files fires no `upgrader_process_complete`,
	 * and leaves its lock behind, which core takes as abandoned once it is
	 * {@see self::CORE_UPDATE_LOCK_SECONDS} old. One that ends, well or not,
	 * releases its lock: one whose download failed changed no file.
	 */
	public static function should_check(): bool {
		$last_checked = (int) get_option( self::OPTION_LAST_CHECKED, 0 );

		/**
		 * Filters how often the core-integrity check may run, in seconds.
		 *
		 * @param int $seconds Default one day.
		 */
		$interval = max( 1, (int) apply_filters( 'brawnbase_core_integrity_check_interval_seconds', self::DEFAULT_CHECK_INTERVAL_SECONDS ) );

		if ( ( time() - $last_checked ) < $interval && ! self::core_update_stopped_since( $last_checked ) ) {
			return false;
		}

		return ! self::core_moved_under_this_request();
	}

	/**
	 * Records that a check asked WordPress.org for its checksums, so the next
	 * one waits a day ({@see self::refresh()}).
	 */
	public static function mark_checked(): void {
		update_option( self::OPTION_LAST_CHECKED, time(), false );
	}

	/**
	 * Makes the next tick run the check, after WordPress changed its own
	 * files ({@see Brawnbase_Plugin::handle_upgrader_process_complete()}).
	 *
	 * The last result describes files that are no longer there: a file core
	 * put back still reads as changed, and keeps a review open, until the
	 * check runs again. Only the day's gate is cleared; a result still waiting
	 * for the cloud stays, and the next check replaces it. The check waits for
	 * a request that started after this moment, which reads the new version
	 * ({@see self::should_check()}).
	 */
	public static function due_now(): void {
		update_option( self::OPTION_CORE_REPLACED_AT, microtime( true ), false );
		delete_option( self::OPTION_LAST_CHECKED );
	}

	/**
	 * When this request started, as PHP recorded it before WordPress loaded
	 * its version (`REQUEST_TIME_FLOAT`, set for the web server and the
	 * command line alike).
	 */
	private static function request_started_at(): float {
		return isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
	}

	/**
	 * Whether a core update that started since `$since` left its lock behind
	 * and core would now take that lock as abandoned ({@see self::should_check()}).
	 *
	 * Every tick inside the day asks this, and it reads the lock from the
	 * database, one primary-key read: a cached copy can say the lock is missing
	 * while it is there, because a tick that found it missing writes that into
	 * core's `notoptions` list, and the write can land just after core's
	 * `INSERT IGNORE` (`WP_Upgrader::create_lock()`). A stopped update never
	 * calls `release_lock()`, so nothing would correct that copy. On a
	 * persistent object cache, while the lock is missing, each read also writes
	 * `notoptions` twice: once to drop the entry, once by `get_option()` adding
	 * it back, as core does for every missing option it is asked for. The lock
	 * is a whole second; one taken in the second the last check was recorded
	 * counts as after it, and the check it makes due records a later one.
	 *
	 * @param int $since A Unix time.
	 */
	private static function core_update_stopped_since( int $since ): bool {
		$locked_at = (int) Brawnbase_Fresh_Option::read( self::CORE_UPDATE_LOCK_OPTION );

		return 0 < $locked_at && $locked_at >= $since && $locked_at <= time() - self::CORE_UPDATE_LOCK_SECONDS;
	}

	/**
	 * Whether core may be replacing its files now, or has replaced them since
	 * this request started and loaded its `$wp_version`
	 * ({@see self::should_check()}).
	 *
	 * Both are read from the database: another request writes them, and
	 * `get_option()` would answer from what this request read before the
	 * check, a missing option included.
	 */
	private static function core_moved_under_this_request(): bool {
		if ( (int) Brawnbase_Fresh_Option::read( self::CORE_UPDATE_LOCK_OPTION ) > time() - self::CORE_UPDATE_LOCK_SECONDS ) {
			return true;
		}

		return self::request_started_at() <= (float) Brawnbase_Fresh_Option::read( self::OPTION_CORE_REPLACED_AT );
	}

	/**
	 * Runs the check and records it, at most once a day
	 * ({@see self::should_check()}), keeping a result to deliver as pending.
	 *
	 * Readme.txt promises WordPress.org is asked "Once a day", so the check is
	 * recorded before it asks, never when the cloud receives its result: a
	 * check cut short by the host's time or memory limit while hashing still
	 * waits a day, and a delivery that fails is sent again from the pending
	 * copy on the next tick, so a tampered core file found today is not held
	 * back for a day, and WordPress.org is not asked again on every tick while
	 * the cloud is unreachable.
	 *
	 * No answer from WordPress.org (`get_core_checksums()` returns false for
	 * any failed request as well as for a version it has no checksums for)
	 * keeps a pending result while it still describes this WordPress version
	 * and its package's language, and drops one that describes others. A site disconnected
	 * while the check ran keeps nothing of it: the disconnect's
	 * {@see self::forget()} ran first. Nor does a check that core began or
	 * finished an update under: it may have hashed some files of each
	 * release, or compared them with the old one's checksums. That check is
	 * due again, and waits for the update to end ({@see self::should_check()}).
	 * Core's hook cannot be what re-arms it: an update that runs out of time
	 * or memory while `update_core()` copies its files, or that stops after
	 * copying the new `update-core.php`, never fires
	 * `upgrader_process_complete`, and leaves files of two releases behind.
	 */
	public static function refresh(): void {
		self::mark_checked();

		$result = self::check();

		if ( null === Store::get() ) {
			self::forget();

			return;
		}

		if ( self::core_moved_under_this_request() ) {
			delete_option( self::OPTION_LAST_CHECKED );

			return;
		}

		if ( null !== $result ) {
			update_option( self::OPTION_PENDING, $result, false );

			return;
		}

		$pending = self::pending();

		if ( null !== $pending && ( (string) get_bloginfo( 'version' ) !== $pending['wp_version'] || self::package_locale() !== $pending['locale'] ) ) {
			delete_option( self::OPTION_PENDING );
		}
	}

	/**
	 * The last check's result, until the cloud has it ({@see self::delivered()}).
	 *
	 * @return array{wp_version: string, locale: string, modified_paths: list<string>, missing_paths: list<string>, added_files: list<array{path: string, sha256: string|null}>, leftover_files: list<array{path: string, sha256: string|null, md5: string|null, removed_in: string|null}>, truncated: bool}|null As {@see self::check()} returned it.
	 */
	public static function pending(): ?array {
		$pending = get_option( self::OPTION_PENDING );

		if ( ! is_array( $pending ) ) {
			return null;
		}

		/**
		 * Only {@see self::refresh()} writes it, with what `check()` returned.
		 *
		 * @var array{wp_version: string, locale: string, modified_paths: list<string>, missing_paths: list<string>, added_files: list<array{path: string, sha256: string|null}>, leftover_files: list<array{path: string, sha256: string|null, md5: string|null, removed_in: string|null}>, truncated: bool} $pending
		 */
		return $pending;
	}

	/**
	 * The cloud has the pending result, or refused it for good (a 403).
	 */
	public static function delivered(): void {
		delete_option( self::OPTION_PENDING );
	}

	/**
	 * Deletes what this class stores about the connection: on a disconnect,
	 * so the next connection gets a check at once. When core last replaced
	 * its files stays: it describes the site, and a request that started
	 * before then still holds the old `$wp_version` whoever is connected.
	 */
	public static function forget(): void {
		delete_option( self::OPTION_LAST_CHECKED );
		delete_option( self::OPTION_PENDING );
	}

	/**
	 * Deletes everything this class stores on the site, on uninstall.
	 */
	public static function forget_everything(): void {
		self::forget();
		delete_option( self::OPTION_CORE_REPLACED_AT );
	}

	/**
	 * The language of the WordPress package whose files are on this site, which
	 * names its checksum list, as `Core_Upgrader::check_files()` names it:
	 * *"get_core_checksums( $wp_version, $wp_local_package ?? 'en_US' )"*. Never
	 * the site's language: an English package shown in another language holds
	 * the English files, and WordPress.org answers no checksums at all for a
	 * language it builds no package in.
	 */
	public static function package_locale(): string {
		global $wp_local_package;

		return is_string( $wp_local_package ?? null ) && '' !== $wp_local_package ? $wp_local_package : 'en_US';
	}

	/**
	 * Runs the comparison, asking WordPress.org for the checksums. Records
	 * nothing: {@see self::refresh()} is the daily caller.
	 *
	 * `added_files` and `leftover_files` carry each file's sha256, the key a
	 * "this change is mine" mark holds, so a later change to the file opens
	 * it again (null for a file over
	 * `brawnbase_core_integrity_max_hashed_bytes`). A left-over file also
	 * carries its md5, the hash WordPress.org's core checksums use, and
	 * `removed_in`, the release whose update deletes it (null when
	 * `update-core.php` names none), so the cloud can check its bytes
	 * against the releases before that one (`87.2j`). `truncated` also
	 * means a folder or a file could not be read: the lists may be short, so
	 * the cloud must not treat them as complete.
	 *
	 * @return array{wp_version: string, locale: string, modified_paths: list<string>, missing_paths: list<string>, added_files: list<array{path: string, sha256: string|null}>, leftover_files: list<array{path: string, sha256: string|null, md5: string|null, removed_in: string|null}>, truncated: bool}|null Null when WordPress.org has no checksums for this exact version/locale.
	 */
	public static function check(): ?array {
		$version = (string) get_bloginfo( 'version' );
		$locale  = self::package_locale();

		if ( ! function_exists( 'get_core_checksums' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		$checksums = get_core_checksums( $version, $locale );

		if ( ! is_array( $checksums ) ) {
			return null;
		}

		/**
		 * Filters the maximum number of paths each list (modified, missing,
		 * added, left over) carries in a single push — a defensive ceiling shared with the cloud's own
		 * request validation (`config('sitescan.core_integrity.max_reported_
		 * paths')`), never trusted as the only bound.
		 *
		 * @param int $max_paths Default 500.
		 */
		$max_paths = max( 1, (int) apply_filters( 'brawnbase_core_integrity_max_reported_paths', 500 ) );

		$modified  = array();
		$missing   = array();
		$truncated = false;

		foreach ( $checksums as $relative_path => $expected_md5 ) {
			if ( ! is_string( $relative_path ) || ! is_string( $expected_md5 ) ) {
				continue;
			}

			if ( 1 === preg_match( self::UPDATED_APART_PATTERN, $relative_path ) ) {
				continue;
			}

			$absolute_path = ABSPATH . $relative_path;

			if ( ! is_file( $absolute_path ) ) {
				$truncated = self::record_path( $missing, $max_paths, $relative_path ) || $truncated;

				continue;
			}

			$actual_md5 = md5_file( $absolute_path );

			if ( false !== $actual_md5 && strtolower( $actual_md5 ) !== strtolower( $expected_md5 ) ) {
				$truncated = self::record_path( $modified, $max_paths, $relative_path ) || $truncated;
			}
		}

		/**
		 * Filters the largest added file the check hashes, in bytes. A larger
		 * one (a host's growing `error_log`, a stray backup zip) is reported
		 * with a null hash rather than read in full on every daily check: it
		 * still counts, and cannot be marked "this change is mine", since a
		 * mark keyed on the path alone would excuse whatever the file
		 * becomes.
		 *
		 * @param int $max_bytes Default 8 MiB.
		 */
		$max_hashed_bytes = max( 0, (int) apply_filters( 'brawnbase_core_integrity_max_hashed_bytes', 8 * MB_IN_BYTES ) );

		$added     = array();
		$leftover  = array();
		$complete  = true;
		$old_files = self::files_core_updates_delete( $checksums );

		foreach ( self::ADDED_FILE_FOLDERS as $folder ) {
			foreach ( self::files_under( $folder, $complete ) as $relative_path ) {
				if ( isset( $checksums[ $relative_path ] ) ) {
					continue;
				}

				$removed_in   = self::release_that_deletes( $relative_path, $old_files );
				$is_left_over = false !== $removed_in;

				// A full list hashes nothing more: a folder flooded with
				// planted files must not cost a hash per file every day. A
				// full list of either kind makes the report incomplete: the
				// cloud counts a left-over file PHP can run until its content
				// is checked (`87.2i`, `87.2j`), so a cut list may hide one.
				if ( count( $is_left_over ? $leftover : $added ) >= $max_paths ) {
					$truncated = true;

					continue;
				}

				$size   = filesize( ABSPATH . $relative_path );
				$hashes = false === $size || $size > $max_hashed_bytes
					? array(
						'sha256' => null,
						'md5'    => null,
					)
					: self::hash_once( ABSPATH . $relative_path );

				// A file this check could not read is one it cannot vouch
				// for: the report says it is incomplete rather than leaving
				// the file out without a word.
				if ( false === $size || null === $hashes ) {
					$complete = false;

					continue;
				}

				$entry = array(
					'path'   => $relative_path,
					'sha256' => $hashes['sha256'],
				);

				if ( false === $removed_in ) {
					$added[] = $entry;

					continue;
				}

				$leftover[] = $entry + array(
					'md5'        => $hashes['md5'],
					'removed_in' => $removed_in,
				);
			}
		}

		return array(
			'wp_version'     => $version,
			'locale'         => $locale,
			'modified_paths' => $modified,
			'missing_paths'  => $missing,
			'added_files'    => $added,
			'leftover_files' => $leftover,
			'truncated'      => $truncated || ! $complete,
		);
	}

	/**
	 * A file's sha256 (what a "this change is mine" mark holds) and md5 (what
	 * WordPress.org's core checksums use), from ONE read, so both always
	 * describe the same bytes: two reads could hash two versions of a file
	 * that rewrites itself between them (`87.2j` review). Null when it
	 * cannot be read.
	 *
	 * @param string $absolute_path The file.
	 * @return array{sha256: string, md5: string}|null
	 */
	private static function hash_once( string $absolute_path ): ?array {
		$handle = @fopen( $absolute_path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read as bytes, never included; an unreadable file is reported as an incomplete check, not a warning.

		if ( false === $handle ) {
			return null;
		}

		$sha256 = hash_init( 'sha256' );
		$md5    = hash_init( 'md5' );

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- the same read-only stream.

			if ( false === $chunk ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the same read-only stream.

				return null;
			}

			hash_update( $sha256, $chunk );
			hash_update( $md5, $chunk );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the same read-only stream.

		return array(
			'sha256' => hash_final( $sha256 ),
			'md5'    => hash_final( $md5 ),
		);
	}

	/**
	 * Every regular file under one of core's folders, relative to `ABSPATH`,
	 * in a stable order. A symlinked folder is not followed, so a link cannot
	 * pull a second tree, or a loop, into the walk; a symlinked file is
	 * listed (removal refuses it by name). A folder that cannot be read sets
	 * `$complete` to false and the walk goes on: a planted file behind an
	 * unreadable sibling must never make the rest read as clean.
	 *
	 * @param string $folder   One of {@see self::ADDED_FILE_FOLDERS}.
	 * @param bool   $complete Set to false when any folder could not be read.
	 * @return list<string>
	 */
	private static function files_under( string $folder, bool &$complete ): array {
		$root = ABSPATH . $folder;

		if ( ! is_dir( $root ) ) {
			return array();
		}

		$paths   = array();
		$pending = array( '' );

		while ( array() !== $pending ) {
			$relative = (string) array_pop( $pending );
			$entries  = @scandir( $root . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable folder is recorded as an incomplete walk, never a warning on every check.

			if ( false === $entries ) {
				$complete = false;

				continue;
			}

			foreach ( $entries as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}

				$child    = $relative . '/' . $name;
				$absolute = $root . $child;

				if ( is_dir( $absolute ) ) {
					if ( ! is_link( $absolute ) ) {
						$pending[] = $child;
					}

					continue;
				}

				if ( is_file( $absolute ) ) {
					$paths[] = $folder . $child;
				}
			}
		}

		sort( $paths, SORT_STRING );

		return $paths;
	}

	/**
	 * The paths a core update deletes, read from core's own
	 * {@see self::UPDATE_CORE_FILE} as DATA: its `$_old_files` and the values
	 * of `$_old_requests_files`, taken from the file's string literals by
	 * `token_get_all()`, each with the release that deletes it. Only when that file matches WordPress.org's checksum
	 * for this version: a changed copy is a finding in its own right, and no
	 * list then means every extra file counts, which fails toward reporting.
	 *
	 * **Never loaded.** `require_once` would define `update_core()` from this
	 * version's file, and a core auto-update in the same WP-Cron request then
	 * `require_once`s the NEW file it just copied over, which PHP skips, so
	 * the old `update_core()` would run the update.
	 *
	 * @param array<array-key, mixed> $checksums WordPress.org's `path => md5` list for this version.
	 * @return array<string, string|null> Each path (a folder ends in `/` or not) => the release whose update deletes it, null when the file names none.
	 */
	private static function files_core_updates_delete( array $checksums ): array {
		$expected = $checksums[ self::UPDATE_CORE_FILE ] ?? null;
		$path     = ABSPATH . self::UPDATE_CORE_FILE;

		if ( ! is_string( $expected ) || ! is_file( $path ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading core's own file as data, never including it.
		$source = file_get_contents( $path );

		if ( false === $source || strtolower( md5( $source ) ) !== strtolower( $expected ) ) {
			return array();
		}

		return self::old_file_literals( $source );
	}

	/**
	 * Every path string assigned to `$_old_files` or `$_old_requests_files`
	 * in `update-core.php`'s source: the string literals between each
	 * assignment and its closing `;`, each mapped to the release named by the
	 * last version comment before it ({@see self::VERSION_COMMENT_PATTERN}),
	 * or for `$_old_requests_files` to {@see self::OLD_REQUESTS_FILES_REMOVED_IN}.
	 * That includes `$_old_requests_files`' keys (class names such as
	 * `Requests_Auth`), which never match a path under `wp-admin/` or
	 * `wp-includes/`, so they need no filtering. A path listed twice (deleted,
	 * added back, deleted again) keeps the later release: every release
	 * before it is a candidate, so it covers the earlier one.
	 *
	 * @param string $source The file's bytes.
	 * @return array<string, string|null>
	 */
	private static function old_file_literals( string $source ): array {
		$tokens        = array_values(
			array_filter(
				token_get_all( $source ),
				static fn ( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_DOC_COMMENT ), true )
			)
		);
		$paths         = array();
		$collected     = false;
		$release       = null;
		$release_fixed = null;
		$count         = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( $collected ) {
				if ( ';' === $token ) {
					$collected = false;
				} elseif ( is_array( $token ) && T_COMMENT === $token[0] ) {
					if ( 1 === preg_match( self::VERSION_COMMENT_PATTERN, $token[1], $matches ) && null === $release_fixed ) {
						$release = $matches[1];
					}
				} elseif ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
					$path = substr( $token[1], 1, -1 );

					if ( '' !== $path ) {
						$paths[ $path ] = array_key_exists( $path, $paths ) ? self::later_release( $paths[ $path ], $release ) : $release;
					}
				}

				continue;
			}

			if ( is_array( $token ) && T_VARIABLE === $token[0] && in_array( $token[1], array( '$_old_files', '$_old_requests_files' ), true ) && '=' === ( $tokens[ $i + 1 ] ?? null ) ) {
				$collected     = true;
				$release_fixed = '$_old_requests_files' === $token[1] ? self::OLD_REQUESTS_FILES_REMOVED_IN : null;
				$release       = $release_fixed;
				++$i;
			}
		}

		return $paths;
	}

	/**
	 * The release whose update deletes `$relative_path`, when it is one of
	 * the files a core update deletes or inside a folder one deletes
	 * (`wp-includes/SimplePie/Cache/`, written with or without its trailing
	 * slash): that release's version, null when `update-core.php` names
	 * none, or false when it is not left over at all. Two matching entries
	 * keep the later release, for the reason {@see self::old_file_literals()}
	 * gives.
	 *
	 * @param string                     $relative_path A path relative to `ABSPATH`.
	 * @param array<string, string|null> $old_files    From {@see self::files_core_updates_delete()}.
	 * @return string|null|false
	 */
	private static function release_that_deletes( string $relative_path, array $old_files ) {
		$found = false;

		foreach ( $old_files as $old_file => $release ) {
			$folder = rtrim( (string) $old_file, '/' );

			if ( $relative_path !== $folder && ! str_starts_with( $relative_path, $folder . '/' ) ) {
				continue;
			}

			$found = false === $found ? $release : self::later_release( $found, $release );
		}

		return $found;
	}

	/**
	 * The later of two releases, a named one over none.
	 *
	 * @param string|null $first  A release, or null for none.
	 * @param string|null $second A release, or null for none.
	 */
	private static function later_release( ?string $first, ?string $second ): ?string {
		if ( null === $first || null === $second ) {
			return $first ?? $second;
		}

		return version_compare( $second, $first, '>' ) ? $second : $first;
	}

	/**
	 * Appends `$relative_path` to `$paths` if there is still room under
	 * `$max_paths`, shared by the modified/missing branches above so the
	 * ceiling behaves identically for both.
	 *
	 * @param string[] $paths         Mutated in place.
	 * @param int      $max_paths     The reporting ceiling.
	 * @param string   $relative_path The path to append.
	 * @return bool Whether `$max_paths` was reached (i.e. this path was DROPPED, not recorded).
	 *
	 * @phpstan-param list<string> $paths
	 * @phpstan-param-out list<string> $paths
	 */
	private static function record_path( array &$paths, int $max_paths, string $relative_path ): bool {
		if ( count( $paths ) >= $max_paths ) {
			return true;
		}

		$paths[] = $relative_path;

		return false;
	}
}
