<?php
/**
 * Clears the code a restore replaced from the web server's opcode cache.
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
 * `plans/phase_112.md` `112.1g` (Vote 25's condition 5, Vote 35 V5). After a
 * restore puts files in place, the PHP files it replaced must leave the opcode
 * cache, or a host that does not check file times (`opcache.validate_timestamps`
 * off) goes on running the old compiled code, a compromised plugin included,
 * until PHP restarts. Core's `wp_opcache_invalidate()` clears only the cache
 * of the process that calls it. A tick a web request runs (a visitor's
 * WP-Cron, the restore's own loopback) clears the web server's, which every
 * PHP-FPM worker shares. A tick run from the command line
 * (`DISABLE_WP_CRON` with `wp cron event run`) has a cache of its own.
 *
 * So a command-line tick writes the files' paths to one file in the scratch
 * folder (never an option, which a site with tens of thousands of PHP files
 * would push past a small `max_allowed_packet`), names it in
 * {@see self::OPTION}, and sends one non-blocking request to
 * `admin-ajax.php`. Every wp-admin request, that one included, drains it on
 * `admin_init` ({@see self::drain()}): the option is deleted first, then the
 * paths are cleared. `admin-ajax.php` runs `admin_init` and then stops at its
 * unknown action, so no other plugin's due WP-Cron job runs (as a `wp-cron.php`
 * request would, on the very sites that run WP-Cron from the command line,
 * `/code-review high`), and no secret is needed: anyone draining the list only
 * clears the cache sooner. Where a host refuses loopback requests, the next
 * restore tick a web request runs, or the next wp-admin page, drains it.
 *
 * The list stays in the staging folder it was written to. A redraw of the
 * folder's name (`plans/phase_105.md` `105.10` R3) never waits for it, since
 * on a site run from the command line no one may open wp-admin for weeks:
 * the folder the old name named is emptied of everything but the list, and
 * a drain or a later command-line tick still finds the list there
 * ({@see self::pending_list()}, `/code-review high` of `105.9dm`).
 *
 * Folders a resumed swap moved in are walked for their PHP files in the tick,
 * never in a person's request.
 */
final class Brawnbase_Restore_Opcache {

	use Brawnbase_Archive_Log;

	/** `{file: string}`: the scratch file listing the paths, one per line. */
	public const OPTION = 'brawnbase_restore_opcache_pending';

	/** The unknown `admin-ajax.php` action the loopback asks for, so the request ends after `admin_init`. */
	public const LOOPBACK_ACTION = 'brawnbase_restore_opcache';

	/** The list's file name, in a staging folder. */
	public const LIST_NAME = 'restore-opcache-pending.txt';

	/**
	 * Drops `$files`, and every PHP file under `$directories`, from the web
	 * server's opcode cache: now in a web request, or through {@see self::OPTION}
	 * from the command line.
	 *
	 * @param array<int, string> $files       Absolute paths of PHP files.
	 * @param array<int, string> $directories Absolute paths whose PHP files are dropped.
	 */
	public static function forget( array $files, array $directories ): void {
		$files = array_merge( $files, self::php_files_under( $directories ) );

		if ( array() === $files ) {
			return;
		}

		if ( ! self::is_command_line() ) {
			self::invalidate( $files );

			return;
		}

		global $wp_filesystem;

		// A list another tick left waiting is added to where it is, in the
		// folder an earlier name named too, so its paths are never orphaned.
		$list = self::pending_list() ?? self::list_path();

		// Through WordPress's direct filesystem, which the swap set up in this
		// tick; a list another tick left waiting keeps its paths.
		$written = null !== $list && $wp_filesystem instanceof WP_Filesystem_Base && $wp_filesystem->put_contents(
			$list,
			( $wp_filesystem->exists( $list ) ? (string) $wp_filesystem->get_contents( $list ) : '' ) . implode( "\n", $files ) . "\n"
		);

		if ( ! $written || ! ( update_option( self::OPTION, array( 'file' => $list ), false ) || get_option( self::OPTION ) === array( 'file' => $list ) ) ) {
			self::log_archive_message( 'could not hand the restored PHP files to the web server\'s opcode cache; restart PHP to be sure it runs the restored code.' );

			return;
		}

		self::send_loopback( add_query_arg( 'action', self::LOOPBACK_ACTION, admin_url( 'admin-ajax.php' ) ) );
	}

	/**
	 * Sends one non-blocking request to this site's `admin-ajax.php`, as
	 * core's `spawn_cron()` sends its own.
	 *
	 * @param string $url This site's URL to request, with its query.
	 */
	private static function send_loopback( string $url ): void {
		wp_remote_get(
			$url,
			array(
				// Core's spawn uses 0.01s; this gives the request a second to be
				// sent, TLS included. Requests' cURL transport rounds up to 1
				// anyway; its streams transport does not.
				'timeout'   => 1,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as core's spawn_cron() applies it.
			)
		);
	}

	/**
	 * Clears the listed paths, in a web request: on `admin_init` (the loopback
	 * and every wp-admin page) and on a restore tick. The option is deleted
	 * before the paths are read, so two requests never both clear them.
	 */
	public static function drain(): void {
		if ( self::is_command_line() ) {
			return;
		}

		$list = self::pending_list();

		if ( ! is_array( get_option( self::OPTION ) ) ) {
			return;
		}

		delete_option( self::OPTION );

		if ( null === $list || ! is_file( $list ) || is_link( $list ) ) {
			return;
		}

		$paths = file( $list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

		wp_delete_file( $list );

		self::invalidate( false === $paths ? array() : array_values( array_unique( $paths ) ) );
	}

	/**
	 * The list {@see self::OPTION} names, when it is this site's own: named
	 * {@see self::LIST_NAME}, in one of this site's staging folders, the
	 * current one or one an earlier name named
	 * ({@see Brawnbase_Scratch_Directory::is_staging_folder()}). The option is
	 * the only thing a drain trusts, and only for a file there.
	 */
	public static function pending_list(): ?string {
		$pending = get_option( self::OPTION );
		$list    = is_array( $pending ) ? ( $pending['file'] ?? null ) : null;

		if ( ! is_string( $list ) || self::LIST_NAME !== basename( $list ) || ! Brawnbase_Scratch_Directory::is_staging_folder( dirname( $list ) ) ) {
			return null;
		}

		return $list;
	}

	/**
	 * The list's place in the current staging folder, or `null` when the
	 * folder cannot be used.
	 */
	private static function list_path(): ?string {
		try {
			return Brawnbase_Scratch_Directory::ensure( Brawnbase_Scratch_Directory::base() ) . self::LIST_NAME;
		} catch ( RuntimeException $e ) {
			return null;
		}
	}

	/**
	 * Every PHP file under `$directories` (or the path itself, for a file).
	 *
	 * @param array<int, string> $directories Absolute paths.
	 * @return array<int, string>
	 */
	private static function php_files_under( array $directories ): array {
		$files = array();

		foreach ( $directories as $directory ) {
			if ( is_file( $directory ) ) {
				if ( 'php' === strtolower( pathinfo( $directory, PATHINFO_EXTENSION ) ) ) {
					$files[] = $directory;
				}

				continue;
			}

			if ( is_link( $directory ) || ! is_dir( $directory ) ) {
				continue;
			}

			$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) );

			foreach ( $entries as $entry ) {
				if ( $entry instanceof SplFileInfo && $entry->isFile() && 'php' === strtolower( $entry->getExtension() ) ) {
					$files[] = $entry->getPathname();
				}
			}
		}

		return $files;
	}

	/**
	 * Drops each file, forced as core's own walk forces it: a restored file can
	 * carry the time of the one it replaces, and an unforced invalidation skips
	 * a script whose time matches.
	 *
	 * A path with no file is skipped: the list names every PHP file in the
	 * backup, and one the restore left as the site has it (a single-file
	 * plugin deleted since the backup, `docs/adr/0129`) is not there to drop.
	 * PHP's `opcache_invalidate()` answers false for a path it cannot resolve,
	 * which read as a refusal and logged "restart PHP" for nothing
	 * (`plans/phase_112.md` `112.8`'s run, 2026-12-15).
	 *
	 * @param array<int, string> $files Absolute paths of PHP files.
	 */
	private static function invalidate( array $files ): void {
		$refused = 0;

		foreach ( $files as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}

			// Loaded where its function is called, as review round 2 asks
			// (`plans/phase_112.md` `112.6d`).
			if ( ! function_exists( 'wp_opcache_invalidate' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			if ( ! wp_opcache_invalidate( $file, true ) ) {
				++$refused;
			}
		}

		// False also means no opcode cache at all, which needs nothing; with one
		// on, it is PHP refusing (`opcache.restrict_api` naming another script),
		// said once, never read as cleared (Vote 35, brawnbase-5a's amendment).
		if ( 0 < $refused && function_exists( 'opcache_get_status' ) && filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN ) ) {
			self::log_archive_message( "PHP refused to drop {$refused} restored file(s) from its opcode cache; restart PHP to be sure it runs the restored code." );
		}
	}

	/**
	 * Whether this request runs under PHP's command-line interface, whose
	 * opcode cache is not the web server's.
	 */
	private static function is_command_line(): bool {
		/**
		 * Filters whether the restore treats this request as the command line
		 * (`plans/phase_112.md` `112.1g`), for a host whose web server runs PHP
		 * under another interface name.
		 *
		 * @param bool $is_command_line Whether `PHP_SAPI` is `cli`.
		 */
		return (bool) apply_filters( 'brawnbase_restore_opcache_is_command_line', 'cli' === PHP_SAPI );
	}
}
