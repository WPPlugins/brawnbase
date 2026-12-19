<?php
/**
 * One-time upgrade path from this plugin's pre-rename identity, `brawnbase-backup`.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `docs/adr/0021` (session `12.0`) — "the rename is a real migration, not a
 * directory move… session 12.0 owns that upgrade path." Reads options/cron
 * under the OLD `brawnbase_backup_*` naming directly — this does NOT depend
 * on that plugin's PHP still being loadable, since options and scheduled
 * cron events are just rows this plugin can read on its own. Every step is
 * a no-op once its own OLD key/event is already gone, so calling this on
 * every activation (deactivate/reactivate, or a second `activate()` after
 * the first already migrated) is safe.
 *
 * The shared `brawnbase_connection` option (`docs/adr/0010`) needs no
 * migration step at all — its name never changed, so the stored credential
 * is already read correctly by this plugin as-is; "the connection
 * survives" falls out of that, not out of any code here.
 *
 * A dedicated class, not a method on `Brawnbase_Plugin`, matching this
 * directory's own one-class-per-concern convention (`Brawnbase_Cron`,
 * `Brawnbase_Credential_Rotator`, `Brawnbase_Dam_Usage_Scanner`, …) —
 * `Brawnbase_Plugin`'s own docblock scopes it to wiring hooks, not owning
 * migration-specific business logic.
 *
 * **Removal trigger:** delete this file (and its one call site in
 * `Brawnbase_Plugin::activate()`) once this plugin's WordPress.org
 * submission (`12.10`) has been live long enough that no realistically-
 * upgrading site could still be running the pre-rename `brawnbase-backup`
 * build — there is no telemetry today that would surface "legacy option
 * sighted" automatically, so this is a human call, not an automated one.
 */
final class Brawnbase_Legacy_Migrator {

	/**
	 * Runs every migration step. Called once from `Brawnbase_Plugin::activate()`.
	 */
	public static function migrate(): void {
		// The old plugin's three persisted options — the exact set
		// `wp-plugins/brawnbase-backup/uninstall.php` (pre-rename) deleted,
		// so this list stays authoritative against that same source rather
		// than being independently re-derived. New keys match
		// `Brawnbase_Settings_Page`'s current (private) OPTION_* constants
		// and `Brawnbase_Credential_Rotator::LOCK_OPTION` — duplicated here
		// as literals rather than widening their visibility for a
		// migration only this class needs.
		//
		// The notification-email target changed shape in session `12.2`
		// (single string `brawnbase_notification_email` → array-valued
		// `brawnbase_notification_recipients`, multiple recipients per
		// `12.1b`'s design) — this migrates the pre-rename plugin's value
		// directly into the CURRENT option/shape, skipping the
		// now-dead intermediate key entirely. Writing a real site's
		// configured address into a key nothing reads (`/code-review high`
		// finding) would have silently dropped their notification
		// preference on upgrade with no error surfaced anywhere.
		self::migrate_notification_email();

		// The page-load failure email that read these is retired: the cloud
		// tells the notification recipients now (`plans/phase_87.md` `87.2g`,
		// owner ruling 2026-10-18 on `wedge/plugin-failure-mail`), so its
		// last-alerted marker is deleted under either name, never migrated.
		delete_option( 'brawnbase_backup_last_alerted_failure' );
		delete_option( 'brawnbase_last_alerted_failure' );

		// The rotation lock is a short-TTL (120s) cross-process mutex, never
		// meaningful to preserve across a plugin swap — deleted outright
		// rather than migrated, so it doesn't sit orphaned in `wp_options`
		// forever under a key nothing will ever read again.
		delete_option( 'brawnbase_backup_rotation_lock' );

		// The old plugin's recurring rotation schedule and any pending
		// retry — unscheduled rather than migrated in place, so nothing
		// keeps firing under a hook name this plugin no longer registers a
		// callback for. `Brawnbase_Cron::schedule()` (called right after
		// this method returns, from `Brawnbase_Plugin::activate()`)
		// schedules the CURRENT hook name fresh, which is what "cron
		// survives, no duplicate schedules" means here — a valid schedule
		// exists under the one hook name this plugin now uses, not a
		// preserved timestamp under the old one. Both were always
		// scheduled with the default empty args array, so
		// `wp_clear_scheduled_hook()` (an exact-args match) correctly
		// clears them.
		wp_clear_scheduled_hook( 'brawnbase_backup_credential_rotation' );
		wp_clear_scheduled_hook( 'brawnbase_backup_credential_rotation_retry' );

		// Unlike the two hooks above, `Brawnbase_Dam_Usage_Scanner` schedules
		// this one with REAL per-chunk args (`[$post_id, $add, $remove]`),
		// so `wp_clear_scheduled_hook()`'s exact-args matching would miss
		// every pending chunk. `wp_unschedule_hook()` clears every event
		// for a hook regardless of args — the right tool here. Any
		// in-flight reconcile diff this drops is a display-only "used on N
		// sites" stat (never data the restore/backup path depends on) that
		// self-heals the next time the affected post is saved.
		wp_unschedule_hook( 'brawnbase_backup_dam_usage_reconcile' );

		// If the pre-rename plugin is still present in `active_plugins` (a
		// site that had it installed before upgrading to this one), it must
		// not keep running alongside this one — two plugins independently
		// scheduling cron against the same shared connection under
		// different hook names is exactly the duplicate-schedule risk this
		// migration exists to close. `deactivate_plugins()` is always
		// available here: it (like `is_plugin_active()`) is defined in
		// `wp-admin/includes/plugin.php`, which WP core has already loaded
		// by the time any `register_activation_hook` callback runs.
		$legacy_plugin_file = 'brawnbase-backup/brawnbase-backup.php';

		if ( is_plugin_active( $legacy_plugin_file ) ) {
			deactivate_plugins( $legacy_plugin_file );
		}
	}

	/**
	 * Migrates the pre-rename plugin's single-address
	 * `brawnbase_backup_notification_email` directly into the current
	 * array-valued `brawnbase_notification_recipients` (session `12.2`) — a
	 * one-element array, since the old shape only ever held one address. A
	 * no-op once the old key is gone (idempotent) and never overwrites an
	 * already-set current option (`add_option()` only writes when the key
	 * doesn't exist yet).
	 */
	private static function migrate_notification_email(): void {
		$value = get_option( 'brawnbase_backup_notification_email', null );

		if ( null === $value ) {
			return;
		}

		if ( is_string( $value ) && '' !== $value ) {
			add_option( 'brawnbase_notification_recipients', array( $value ), '', false );
		}

		delete_option( 'brawnbase_backup_notification_email' );
	}
}
