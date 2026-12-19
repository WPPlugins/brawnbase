<?php
/**
 * Fired when the plugin is deleted (not merely deactivated) from the
 * WordPress admin's Plugins screen.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Per ADR-0010, `brawnbase_connection` is a SHARED option — owned by the
 * connection state, not by any single plugin. Only delete it if no OTHER
 * Brawnbase plugin directory remains present; otherwise this uninstall
 * would sever a connection a sibling plugin still relies on. This
 * plugin's OWN options (notification email, last-alerted-failure marker)
 * are always safe to delete regardless — they belong to this plugin alone.
 */
function brawnbase_uninstall(): void {
	$this_plugin_dir_name = basename( __DIR__ );
	$plugins_root         = dirname( __DIR__ );
	$sibling_present      = false;

	// Read with `scandir()`, never `glob()`: a pattern built from a plugins
	// folder whose path holds `[` matches nothing, and the shared connection
	// a sibling still uses would be deleted (`plans/phase_112.md` `112.3`).
	require_once __DIR__ . '/includes/class-brawnbase-scratch-directory.php';

	$candidates = Brawnbase_Scratch_Directory::entries_in( $plugins_root, 'brawnbase-', '', true );

	foreach ( $candidates as $dir ) {
		if ( basename( $dir ) !== $this_plugin_dir_name ) {
			$sibling_present = true;
			break;
		}
	}

	// Phase 27 session `27.5` (`docs/adr/0015`'s 2026-09-15 Amendment) — MUST
	// run before the connection is deleted below: reporting an upload
	// abandoned needs this site's own bearer token, and there is no token
	// once `brawnbase_connection` is gone. Best-effort and never blocking —
	// a failure here still lets the uninstall proceed, and the cloud's own
	// `sitebackup.ingest.session_ttl_seconds` sweep reclaims whatever this
	// report did not reach.
	require_once __DIR__ . '/includes/class-brawnbase-archive-run-state.php';

	$in_flight_archive_state = Brawnbase_Archive_Run_State::get();
	$in_flight_upload_ids    = Brawnbase_Archive_Run_State::in_flight_upload_session_ids( $in_flight_archive_state );

	if ( array() !== $in_flight_upload_ids ) {
		// `brawnbase.php`'s own guarded constant is never loaded here — WordPress
		// runs this file standalone, without the plugin's main bootstrap — so it
		// is redefined identically (same override path via `wp-config.php`).
		if ( ! defined( 'BRAWNBASE_API_BASE' ) ) {
			define( 'BRAWNBASE_API_BASE', 'https://app.brawnbase.com' );
		}

		// `lib/brawnbase-connection/connection.php` itself is NOT required here
		// — its whole point is resolving the NEWEST of several sibling plugins'
		// bundled copies, deferred to a `plugins_loaded` hook that fires during
		// normal WP boot. Uninstall runs from an already-booted admin request,
		// well after `plugins_loaded` has fired, so that hook would never run
		// and `Brawnbase\Connection\Store` would never load. This plugin's OWN
		// bundled copy of the same autoloader is what `Store` actually needs,
		// and reaching it directly is correct here: an uninstall only ever acts
		// on its own plugin's local state, never another plugin's.
		require_once __DIR__ . '/lib/brawnbase-connection/src/autoload.php';
		require_once __DIR__ . '/includes/class-brawnbase-cloud-client.php';

		// The address pause's HTTP API filters, which the plugin's boot hooks
		// and this file runs without: the report says where this site runs,
		// and a paused copy sends nothing, so uninstalling a copy never
		// abandons the live site's upload (`plans/phase_113.md` `113.6`'s
		// security pass, finding D).
		require_once __DIR__ . '/includes/class-brawnbase-address-pause.php';
		Brawnbase_Address_Pause::register();

		foreach ( $in_flight_upload_ids as $upload_session_id ) {
			Brawnbase_Cloud_Client::abandon_archive_upload( $upload_session_id );
		}
	}

	if ( ! $sibling_present ) {
		delete_option( 'brawnbase_connection' );
		// Why the last connection ended (`Store::forget_because()`), shared with it.
		delete_option( 'brawnbase_connection_lost' );
	}

	// `brawnbase_notification_email` is dead since session `12.2` (replaced by
	// the array-valued `brawnbase_notification_recipients` below) — deleted
	// here too in case an upgrade landed between the two and never got the
	// chance to migrate it away (`Brawnbase_Legacy_Migrator` only runs on
	// activation, not on every version bump).
	delete_option( 'brawnbase_notification_email' );
	delete_option( 'brawnbase_notification_recipients' );
	// Retired with the page-load failure email (`plans/phase_87.md` `87.2g`),
	// still deleted for a site that stored it before.
	delete_option( 'brawnbase_last_alerted_failure' );
	// The four other `12.1b`-designed, site-owned settings (session `12.2`).
	delete_option( 'brawnbase_exclusion_rules' );
	delete_option( 'brawnbase_capture_components' );
	delete_option( 'brawnbase_storage_threshold' );
	delete_option( 'brawnbase_restore_scope_default' );

	// The cached cloud settings document (session 12.8, ADR-0024). Local
	// cache of an authoritative copy that lives in Brawnbase — deleting it
	// here loses nothing, and leaving it behind would let a future reconnect
	// under a DIFFERENT account briefly render the previous account's
	// configuration before its first sync.
	delete_option( 'brawnbase_settings_document' );

	// `plans/phase_105.md` `105.9ci`: the last check-in's answer, when the
	// next is due, a check-in owed, its lock and the drive's throttles. Left
	// behind, a reinstall's first check-in would send a version from the
	// credential before, and a held throttle would skip its first read.
	delete_option( 'brawnbase_check_in' );
	delete_option( 'brawnbase_check_in_owed' );
	delete_option( 'brawnbase_check_in_lock' );
	delete_option( 'brawnbase_check_in_attempted' );
	delete_transient( 'brawnbase_drive_check_in' );
	delete_transient( 'brawnbase_image_cdn_drive_read' );
	delete_transient( 'brawnbase_settings_push_retry' );

	// `plans/phase_105.md` `105.9cm`: plugin updates waiting for their backup,
	// their outcomes and which were reported, and core's upgrader locks
	// (`WP_Upgrader::create_lock()` writes `<name>.lock`) held around them.
	delete_option( 'brawnbase_plugin_update_pending' );
	delete_option( 'brawnbase_plugin_update_outcomes' );
	delete_option( 'brawnbase_plugin_update_reported' );
	delete_option( 'brawnbase_plugin_update_backlog' );
	// `105.9cm2`: core's automatic updates begun and not yet reported.
	delete_option( 'brawnbase_plugin_update_automatic' );
	delete_option( 'brawnbase_plugin_update_state.lock' );
	delete_option( 'brawnbase_plugin_update.lock' );

	// Session `12.8b`. Same reasoning as the disconnect handler's own deletion:
	// a stale "already reported" marker surviving a reinstall would suppress the
	// first inventory report, and the cloud never dispatches a scan for a site
	// that has no inventory.
	delete_option( 'brawnbase_scan_inventory_fingerprint' );

	// When the core files were last checked against WordPress.org's
	// checksums (Phase 13 session `13.1`), which a reinstall must not
	// inherit any more than the marker above.
	require_once __DIR__ . '/includes/class-brawnbase-core-integrity-checker.php';
	Brawnbase_Core_Integrity_Checker::forget_everything();

	// `plans/phase_26.md` `26.3d`: the remembered pause, which only ever
	// explains what the cloud already decided.
	delete_option( 'brawnbase_containment' );

	// `plans/phase_112.md` `112.12`: the admin menu's Security count.
	delete_option( 'brawnbase_security_issue_count' );

	// `plans/phase_112.md` `112.9`: an address pause and its daily re-read.
	delete_option( 'brawnbase_address_pause' );
	wp_clear_scheduled_hook( 'brawnbase_address_pause_check' );

	// What clean-file restore stored before `plans/phase_112.md` `112.6`
	// removed it (1.3.1 and earlier), for a site uninstalled before its first
	// archive tick on this version cleared it.
	require_once __DIR__ . '/includes/class-brawnbase-retired-clean-restore.php';
	Brawnbase_Retired_Clean_Restore::forget();

	// `plans/phase_112.md` `112.1`: the checksums of the backups this site
	// uploaded, which a restore compares against. They describe a connection
	// that has gone.
	delete_option( 'brawnbase_archive_checksum_record' );

	// `plans/phase_113.md` `113.4`: each person's mark of the newest roadmap
	// announcement they opened the tab on (`Brawnbase_Roadmap::SEEN_META_KEY`).
	delete_metadata( 'user', 0, 'brawnbase_roadmap_seen', '', true );
	// The changelog as read for the installed version (`Brawnbase_Roadmap::CHANGELOG_OPTION`).
	delete_option( 'brawnbase_changelog' );

	// `docs/adr/0083` Amendment 2: the cached copies of each image, which name
	// no credential but are of no use to anything once the plugin has gone.
	require_once __DIR__ . '/includes/class-brawnbase-dam-delivery.php';
	Brawnbase_Dam_Delivery::forget_everything();

	// Amendment 3: the Image CDN's switch and signing key. Deactivating already
	// told the cloud, and a call that failed is sent by a site that comes back,
	// which finds nothing remembered. Its retention deletes the sizes.
	Brawnbase_Image_Cdn::forget();

	// `Brawnbase_Cloud_Read_Identity`: which user the cloud read core content as.
	delete_option( 'brawnbase_cloud_read_user' );

	// Coordination state for `Brawnbase_Credential_Rotator`'s single-flight
	// lock. Normally released in that method's own `finally`, so this only
	// matters if the plugin is deleted while a rotation is mid-flight or after
	// one died — but an option nothing will ever read again is exactly what an
	// uninstall exists to remove.
	delete_option( 'brawnbase_rotation_lock' );

	// The signing-key cache (`105.9j`): its refresh time and the key set go
	// together, or a reinstall would trust a leftover set as fresh.
	delete_option( 'brawnbase_signing_keys_refresh_after' );
	delete_option( 'brawnbase_signing_keys_refresh_claim' );
	delete_option( 'brawnbase_signing_keys_unknown_kid_claim' );
	delete_option( 'brawnbase_signing_keys_unknown_kid_fetched_at' );
	delete_transient( 'brawnbase_signing_keys' );
	delete_transient( 'brawnbase_signing_keys_failed' );

	// `plans/phase_87.md` `87.2l`: a restore that stopped mid-import can leave
	// the options swap's two scratch tables, each a whole copy of a site's
	// options; a backup never carries them, so nothing else would ever remove
	// them.
	require_once __DIR__ . '/includes/class-brawnbase-restore-scratch-tables.php';
	Brawnbase_Restore_Scratch_Tables::drop();

	// `plans/phase_112.md` `112.5c`: a restore's staged tables (a backup's
	// database, imported beside the live one) and the old copies its switch
	// set aside are never site data, and no backup carries them.
	require_once __DIR__ . '/includes/class-brawnbase-restore-staged-tables.php';
	require_once __DIR__ . '/includes/class-brawnbase-restore-switch.php';
	Brawnbase_Restore_Staged_Tables::drop_staged();
	Brawnbase_Restore_Staged_Tables::drop_old();
	delete_option( Brawnbase_Restore_Switch::RECORD_OPTION );
	delete_option( Brawnbase_Restore_Switch::CARRIED_OPTION );
	delete_option( Brawnbase_Restore_Switch::WRITERS_OPTION );

	// Session `12.5b` — the full-site archiver's resumable-walk cursor
	// ({@see Brawnbase_Archive_Run_State}). Whatever local capture it was
	// mid-way through becomes orphaned the moment the plugin producing it is
	// gone, so its own scratch files are removed too — via
	// {@see Brawnbase_Archive_Local_Paths::purge()} itself, not a
	// hand-duplicated copy of its path logic, so a host that filtered
	// `brawnbase_archive_working_directory` to somewhere non-default is still
	// cleaned up correctly.
	require_once __DIR__ . '/includes/class-brawnbase-archive-local-paths.php';

	$archive_state = get_option( 'brawnbase_archive_run_state' );

	if (
		is_array( $archive_state )
		&& isset( $archive_state['site_backup_id'] )
		&& is_string( $archive_state['site_backup_id'] )
		&& Brawnbase_Archive_Local_Paths::is_valid_site_backup_id( $archive_state['site_backup_id'] )
	) {
		brawnbase_uninstall_without_refusal( array( 'Brawnbase_Archive_Local_Paths', 'purge' ), $archive_state['site_backup_id'] );
	}

	delete_option( 'brawnbase_archive_run_state' );
	delete_option( 'brawnbase_archive_finished_run_id' );
	// `plans/phase_105.md` `105.9dm`: when an administrator disconnected the site.
	delete_option( 'brawnbase_archive_departed_at' );
	// `105.9q`: the archive tick's lock, left behind by a tick killed mid-run.
	delete_option( 'brawnbase_archive_tick_lock' );

	// Session `12.7`'s persisted incremental-capture baseline
	// ({@see Brawnbase_Archive_Baseline}) — a fixed-name file OUTSIDE any
	// run's own scratch space, so `purge()` above never reaches it. Removed
	// via its own class for the identical reason the archive state is: a
	// filtered working directory must still be cleaned up correctly.
	require_once __DIR__ . '/includes/class-brawnbase-archive-baseline.php';

	Brawnbase_Archive_Baseline::clear();

	// Session `12.6`'s full-site restore orchestrator ({@see Brawnbase_Restore_Run_State})
	// was never cleaned up here — its resumable state, its tick lock and its last
	// result all outlived the plugin (found Phase 27, session `27.1b`). A restore
	// that was mid-way when the plugin is deleted can never resume, so its
	// downloaded archives and staging directory go too — through
	// {@see Brawnbase_Restore_Local_Paths::purge()} itself, which is exactly what
	// the orchestrator runs when a restore concludes, for the same
	// filtered-working-directory reason as the archive state above.
	require_once __DIR__ . '/includes/class-brawnbase-restore-local-paths.php';

	$restore_state = get_option( 'brawnbase_restore_run_state' );

	if (
		is_array( $restore_state )
		&& isset( $restore_state['backup_id'] )
		&& is_string( $restore_state['backup_id'] )
		&& Brawnbase_Restore_Local_Paths::is_valid_backup_id( $restore_state['backup_id'] )
	) {
		brawnbase_uninstall_without_refusal( array( 'Brawnbase_Restore_Local_Paths', 'purge' ), $restore_state['backup_id'] );
	}

	delete_option( 'brawnbase_restore_run_state' );
	delete_option( 'brawnbase_restore_tick_lock' );
	delete_option( 'brawnbase_last_full_site_restore_result' );
	// `plans/phase_112.md` `112.1g`: the swap's journal and the paths a
	// command-line tick left for the web server's opcode cache.
	delete_option( 'brawnbase_restore_swap_journal' );
	delete_option( 'brawnbase_restore_opcache_pending' );
	// `plans/phase_113.md` `113.1`: the copies the Backup screen was deleting,
	// and those whose deletion gave up.
	delete_option( 'brawnbase_removing_leftover_copies' );
	delete_option( 'brawnbase_failed_leftover_copies' );

	// What a content restore stored, up to 1.5.0 (`plans/phase_112.md`
	// `112.7g`): its state, the options of its id map, which its state names,
	// how the last one ended, and its tick's lock.
	$content_restore_state = get_option( 'brawnbase_content_restore' );

	if ( is_array( $content_restore_state ) && is_array( $content_restore_state['map_options'] ?? null ) ) {
		foreach ( $content_restore_state['map_options'] as $content_restore_map_option ) {
			if ( is_string( $content_restore_map_option ) && str_starts_with( $content_restore_map_option, 'brawnbase_content_restore_map_' ) ) {
				delete_option( $content_restore_map_option );
			}
		}
	}

	delete_option( 'brawnbase_content_restore' );
	delete_option( 'brawnbase_content_restore_result' );
	delete_option( 'brawnbase_content_restore_lock' );

	// Phase 27 session `27.1b` ({@see Brawnbase_Restore_Window}). A pending close
	// report means nothing once the plugin that would retry it is gone — the
	// cloud's own `stale_at` ceiling ends that window — and a leftover
	// interrupted-run marker would suppress a capture after a reinstall.
	delete_option( 'brawnbase_pending_restore_window_closes' );
	delete_option( 'brawnbase_archive_interrupted_run_id' );

	// `plans/phase_112.md` `112.7`'s guidelines pass: what the plugin wrote
	// beside WordPress's own data, so the readme's *"removes what the plugin
	// stored on your WordPress site"* holds. The signed requests' nonce
	// claims (one per request; pruned only by the plugin's ticks), the Asset
	// Library's marks on posts and attachments, the removals deleted posts
	// still wait on with their lock, and the cloud site the marks were
	// confirmed for, and the id a restore gave each post, attachment and term
	// it put back.
	require_once __DIR__ . '/includes/class-brawnbase-signed-request-verifier.php';
	Brawnbase_Signed_Request_Verifier::forget_nonce_claims();

	delete_option( 'brawnbase_dam_usage_kinds' );
	delete_option( 'brawnbase_dam_usage_pending_removals' );
	delete_option( 'brawnbase_dam_usage_removals_lock' );
	delete_option( 'brawnbase_dam_usage_site' );
	delete_option( 'brawnbase_dam_usage_sweep' );

	foreach ( array( '_brawnbase_dam_asset_id', '_brawnbase_dam_usage_pending', '_brawnbase_dam_usage_site', '_brawnbase_dam_usage_unconfirmed', '_brawnbase_dam_checksum', '_brawnbase_source_id' ) as $brawnbase_meta_key ) {
		delete_metadata( 'post', 0, $brawnbase_meta_key, '', true );
	}

	delete_metadata( 'term', 0, '_brawnbase_source_id', '', true );

	// `112.1`, `112.5b`: the staging folder under uploads/brawnbase/, with
	// whatever an interrupted run left there (a raw database dump among it),
	// the folder named for the plugin once empty, and the options naming
	// them; a snapshot stays (`Brawnbase_Scratch_Directory::remove()`). A
	// symlink in a folder's place is left alone. What earlier versions left in
	// wp-content, get_temp_dir() or the site root is never touched (`112.6d`).
	// Last of all (`112.3`): every call above reads the folder's name, and a
	// read once its option is gone picks a new name and saves it, an option an
	// uninstall would leave behind.
	Brawnbase_Scratch_Directory::remove();
}

/**
 * Runs one cleanup step, going on when it refuses the scratch folder.
 *
 * `plans/phase_112.md` `112.3`, `/code-review high`: the purges reach their
 * paths through `Brawnbase_Scratch_Directory::ensure()`, which throws for a
 * folder that is a symlink or another account's. An uninstall stopped there
 * would leave every option after it, and the folder itself, which
 * `Brawnbase_Scratch_Directory::remove()` deals with last (a symlink it
 * leaves alone).
 *
 * @param callable $step The cleanup step.
 * @param mixed    ...$args Its arguments.
 */
function brawnbase_uninstall_without_refusal( callable $step, ...$args ): void {
	try {
		$step( ...$args );
	} catch ( RuntimeException $refused ) {
		unset( $refused );
	}
}

brawnbase_uninstall();
