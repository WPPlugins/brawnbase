<?php
/**
 * Regenerates WordPress's rewrite rules, and its `.htaccess` block, once a
 * full-site restore or host migration concludes.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';

/**
 * `plans/phase_87.md` `87.2l`: a restore never writes the root `.htaccess`
 * (`87.2`), so after a host migration a plugin's own block in it was missing.
 * MemberPress's file lock is one: with it on, a members-only download was
 * served to anyone on the new host. Carrying the old block would not be right
 * either, since MemberPress writes the docroot's absolute path into it.
 *
 * WordPress's own instructions for a moved site are to update `.htaccess`
 * from Settings → Permalinks (developer.wordpress.org, "Moving WordPress"),
 * and UpdraftPlus 1.26.11 calls `save_mod_rewrite_rules()` after every
 * database restore (`restorer.php`). This does what that Save button does,
 * `flush_rewrite_rules( true )`: the rules and the `.htaccess` block are
 * rebuilt from what the restored site's own plugins register.
 *
 * It runs in a later request, as a one-off WP-Cron event, never in the
 * restore's own tick: that tick loaded the plugins the site had BEFORE the
 * import, and UpdraftPlus's own comment says that is how a hard flush loses
 * the rules of plugins that were not active at the start. On the next
 * request, every plugin the restored database activates is loaded and has
 * registered its post types and its `mod_rewrite_rules` filter.
 *
 * WordPress writes only its own `# BEGIN WordPress` block, and only on Apache
 * (`got_mod_rewrite()`, or an `.htaccess` that already carries that block,
 * for a host that runs WP-Cron from the command line); a multisite network's
 * `.htaccess` is left alone by core itself. Anything else in the file is
 * untouched, as before.
 *
 * The event is handled only while Brawnbase is active, which the restored
 * database has it: the backup was taken by this plugin, running on that
 * site.
 */
final class Brawnbase_Restore_Rewrite_Rules {

	use Brawnbase_Archive_Log;

	public const HOOK = 'brawnbase_restore_rewrite_rules';

	/**
	 * Queues the regeneration for the next WP-Cron request.
	 */
	public static function queue(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * The WP-Cron handler: what Settings → Permalinks → Save does.
	 */
	public static function regenerate(): void {
		// A WP-Cron request loads neither admin include, and a hard flush's
		// `save_mod_rewrite_rules()` needs both. Each is loaded only when its
		// function is missing, and that function is called on the next line,
		// never behind another's answer, as WordPress.org's review asks
		// (review round 2, `plans/phase_112.md` `112.5`, `112.6d`).
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$htaccess = get_home_path() . '.htaccess';

		if ( ! function_exists( 'got_mod_rewrite' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		// A host that runs WP-Cron from the command line (`DISABLE_WP_CRON`
		// and `wp cron event run`) has no web server for core to detect, so
		// `got_mod_rewrite()` is false and nothing would be written. An
		// `.htaccess` that already holds WordPress's own block is a site that
		// uses it (`/code-review high` on `87.2l`).
		$uses_htaccess = got_mod_rewrite() || self::htaccess_has_wordpress_block( $htaccess );
		$assume_apache = static function (): bool {
			return true;
		};

		if ( $uses_htaccess ) {
			add_filter( 'got_rewrite', $assume_apache );
		}

		try {
			flush_rewrite_rules( true );
		} finally {
			remove_filter( 'got_rewrite', $assume_apache );
		}

		self::log_archive_message(
			$uses_htaccess
				? 'restore: rewrite rules and the .htaccess block rebuilt from the site\'s active plugins.'
				: 'restore: rewrite rules rebuilt from the site\'s active plugins; it has no .htaccess for WordPress to write (not Apache).'
		);
	}

	/**
	 * Whether the site's `.htaccess` already carries WordPress's own markers.
	 *
	 * @param string $htaccess The site's `.htaccess` path.
	 */
	private static function htaccess_has_wordpress_block( string $htaccess ): bool {
		if ( ! is_readable( $htaccess ) ) {
			return false;
		}

		return false !== strpos( (string) file_get_contents( $htaccess ), '# BEGIN WordPress' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file read, not a remote one.
	}

	/**
	 * Clears a queued regeneration (plugin deactivation).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
