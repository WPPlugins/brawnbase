<?php
/**
 * Shared failure-logging for the full-site archiver's own classes.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extracted from {@see Brawnbase_Archive_Orchestrator} and
 * {@see Brawnbase_Archive_Uploader} (`/code-review high` finding, session
 * `12.5b`), which had each independently copied the same `WP_DEBUG_LOG`-gated
 * `error_log()` shape `Brawnbase_Cron::run()` already established. Scoped to
 * this session's own new files only — `class-brawnbase-cron.php` and
 * `class-brawnbase-plugin.php` carry pre-existing copies of the identical
 * pattern that predate this session and are left as a separately-scoped
 * cleanup rather than folded in here, to keep this diff's blast radius to the
 * files it actually owns.
 */
trait Brawnbase_Archive_Log {

	/**
	 * Logs a failed call, when `WP_DEBUG_LOG` is on — matching
	 * `Brawnbase_Cron::run()`'s own failure-logging convention.
	 *
	 * @param string   $call  What failed (a cloud-client method name, or a short description).
	 * @param WP_Error $error The failure.
	 */
	private static function log_archive_error( string $call, WP_Error $error ): void {
		self::log_archive_message( "{$call} failed: " . $error->get_error_message() );
	}

	/**
	 * Logs a failure that has no `WP_Error` to carry — a caught exception, or
	 * an anomaly detected locally rather than reported by the cloud.
	 *
	 * @param string $message A short, already-composed description.
	 */
	private static function log_archive_message( string $message ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$message = self::without_staging_secret( $message );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG_LOG-gated, matching Brawnbase_Cron::run()'s own failure-logging convention.
			error_log( 'Brawnbase: ' . $message );
		}
	}

	/**
	 * `$message` with the staging folder's secret left out
	 * (`plans/phase_112.md` `112.6d`). Core's default debug log is
	 * `wp-content/debug.log`, which a web server may serve, and on a server
	 * that does not read the staging folder's `.htaccess` (nginx) the secret
	 * in its name is all that keeps it from direct access. Round 2: *"If the
	 * data is not meant to be public, it must be protected from direct
	 * access."* Applied here, where every line the plugin logs is written, so
	 * no caller's path, its own or inside a `WP_Error`'s message, can carry
	 * it. A warning PHP itself raises on a failed file call is written by PHP,
	 * not here, and can still name the folder.
	 *
	 * @param string $message The line to log.
	 */
	private static function without_staging_secret( string $message ): string {
		if ( ! class_exists( 'Brawnbase_Scratch_Directory', false ) ) {
			return $message;
		}

		return (string) preg_replace( '/(' . preg_quote( Brawnbase_Scratch_Directory::PREFIX, '/' ) . ')[0-9a-f]{16}/', '$1…', $message );
	}
}
