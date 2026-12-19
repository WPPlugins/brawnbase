<?php
/**
 * The full-site restore/host-migration WP-Cron tick — ties the downloader,
 * unpacker and database importer together into one resumable state machine.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-window.php';
require_once __DIR__ . '/class-brawnbase-restore-site-identity.php';
require_once __DIR__ . '/class-brawnbase-restore-rewrite-rules.php';
require_once __DIR__ . '/class-brawnbase-restore-builder-caches.php';
require_once __DIR__ . '/class-brawnbase-restore-scratch-tables.php';
require_once __DIR__ . '/class-brawnbase-restore-activity-keeper.php';
require_once __DIR__ . '/class-brawnbase-restore-swap.php';
require_once __DIR__ . '/class-brawnbase-restore-unpacker.php';
require_once __DIR__ . '/class-brawnbase-restore-staged-tables.php';
require_once __DIR__ . '/class-brawnbase-restore-switch.php';
require_once __DIR__ . '/class-brawnbase-restore-file-check.php';
require_once __DIR__ . '/class-brawnbase-restore-file-fetch.php';

/**
 * Sibling to {@see Brawnbase_Archive_Orchestrator}, same phase-machine shape,
 * one crucial difference in HOW a run starts: the archiver discovers a
 * `running` backup on every tick by polling `status()`; a restore is a
 * deliberate, explicit action (never inferred), so this class does nothing
 * at all until {@see self::start()} has been called — from the settings
 * page's own "Restore full site" / "Migrate from another site" actions
 * (`Brawnbase_Settings_Page`).
 *
 * **Phase order is fixed: download the files CHAIN → download database →
 * unpack the files → check the plugins and themes against WordPress.org
 * (`112.6c`) → import the database → switch → done.** A restore of only what
 * changed (`plans/phase_105.md` `105.9ae`, `files_mode` `per_file`), for a
 * backup this site has no record of or one whose whole chain it can check
 * against its own inventories (`plans/phase_112.md` `112.1n`), replaces the
 * first phase with two: check the site's files against the cloud's file list,
 * keeping each one that is the backup's ({@see Brawnbase_Restore_File_Check}),
 * then fetch the rest ({@see Brawnbase_Restore_File_Fetch}); the unpack step
 * then only makes the staging folder ready. Either of the two may fall back to
 * the whole-archive phases, and then the restore runs exactly as before.
 * Either download
 * phase is SKIPPED when this backup never produced that artifact (a site may
 * capture files without a database dump, or vice versa, per `12.5b`'s own
 * per-component toggles) — `Modules\SiteBackup\Services\
 * FullSiteRestoreAccessResolver` already refuses to hand back a discovery
 * response with BOTH artifacts empty/null, so at least one of the two phases
 * below always has real work.
 *
 * **The files download is a CHAIN, not one artifact (Phase 12 session
 * 12.7).** Incremental capture means a backup's `full_site_files` artifact
 * may be a delta chained onto older ones; `full-site-download` resolves the
 * WHOLE chain server-side (baseline first) and this class downloads every
 * link in order, then unpacks them in the SAME order — baseline extracted
 * fully, each subsequent delta overlaid on top, applying its own recorded
 * deletions (`Brawnbase_Restore_Unpacker::unpack()`'s own
 * docblock). A chain of length one (the ordinary case for a site that has
 * never earned incremental capture, or one still on its first baseline)
 * behaves identically to the single-artifact download this class had before
 * this session.
 *
 * **The database import is rewritten with the OLD → NEW site URL only for a
 * host migration** (`$state['is_host_migration']`) — restoring a site's own
 * backup in place never rewrites anything, since the URL baked into that
 * backup's own database dump already matches the site restoring it.
 *
 * **The restore's window is reported to the cloud (Phase 27 session `27.1b`).**
 * {@see self::start()} opens it before any tick can write to the site, and the
 * terminal branch of {@see self::run_tick_within_lock()} closes it — see
 * {@see Brawnbase_Restore_Window}. Neither report can delay or refuse the
 * restore: an open that does not land is retried on every tick, and a close
 * that does not land is queued and retried from this same schedule, including
 * once no restore is running.
 */
final class Brawnbase_Restore_Orchestrator {

	use Brawnbase_Archive_Log;

	private const DEFAULT_TICK_TIME_BUDGET_SECONDS = 20;

	private const RESULT_OPTION_KEY = 'brawnbase_last_full_site_restore_result';

	/**
	 * The option holding the tick's lock (`Brawnbase_Tick_Lock`, shared with
	 * the archive tick since `105.9q`).
	 */
	private const LOCK_OPTION = 'brawnbase_restore_tick_lock';

	/**
	 * Starts a new restore/migration — the entry point
	 * {@see Brawnbase_Settings_Page}'s own form handlers call.
	 *
	 * **Keeping members is chosen here, in wp-admin, and never after**
	 * (`docs/adr/0098` d1): it is recorded in the run state and no cloud
	 * response carries or changes it. It is refused, never quietly dropped,
	 * where it cannot apply (d10): on a network, for a backup of another
	 * site, and for a backup with no database. Dropping it would restore
	 * everything, which is more than the owner asked for.
	 *
	 * **The archive is checked against this site's own record**
	 * (`plans/phase_112.md` `112.1`, audit F5; `Brawnbase_Archive_Checksum_Record`):
	 * a backup this site recorded must be served with the checksums it
	 * recorded, or the restore is refused; an archive it has no record of is
	 * started only when the administrator ticked the labelled confirmation
	 * (`$accept_unverified`), and otherwise answers
	 * `brawnbase_restore_unverified` with where it came from and when, for the
	 * confirmation to name.
	 *
	 * **What the restore keeps from the live site is fixed here** (audit F11):
	 * the exclusion rules in force now are recorded in the run's state, and no
	 * later tick re-reads them, so a rule the cloud syncs during the restore
	 * cannot make it keep a live path. `$kept_rules_hash` is the hash of the
	 * rules the confirmation showed ({@see self::kept_rules_hash()}); when it
	 * no longer matches, the restore is refused rather than keep paths the
	 * administrator was not shown.
	 *
	 * **A rewrite of the site's address is confirmed and pinned**
	 * (`plans/phase_105.md` `105.10`, R1): when the cloud answers that the
	 * backup is moved here from another address, the confirmation names that
	 * address and this site's own, even for a backup this site recorded, and
	 * `$confirmed_source` must be the address it showed. The import later
	 * rewrites only when the dump records that same address
	 * ({@see self::advance_import()}), and always to this site's own.
	 *
	 * **A tick confirms only the page it was given on** (`plans/phase_105.md`
	 * `105.10`'s security pass, F1): the cloud is asked again here, so its
	 * second answer may differ from the one the page showed. A tick given on
	 * the address-change page, for a backup this site verified
	 * (`$confirmed_unverified` false), never accepts an archive this site has
	 * no record of, and a tick that confirmed an address change
	 * (`$confirmed_source`) never starts a restore that changes none. Either
	 * is refused with `brawnbase_restore_answer_changed`, changing nothing.
	 *
	 * @param string      $backup_id         The backup to restore in place, or migrate FROM.
	 * @param bool        $keep_activity     Whether to keep the site's members and their activity.
	 * @param bool        $accept_unverified Whether the administrator ticked the confirmation: for an archive this site has no record of, or a rewrite of its address.
	 * @param string|null $kept_rules_hash   The hash of the kept-path rules the confirmation showed, or null to fix the rules in force without comparing.
	 * @param string|null $confirmed_source  The address the confirmation said the backup is moved from, or null when it named none.
	 * @param bool        $confirmed_unverified Whether the page the tick was given on said this site has no record of the archive.
	 */
	public static function start( string $backup_id, bool $keep_activity = false, bool $accept_unverified = false, ?string $kept_rules_hash = null, ?string $confirmed_source = null, bool $confirmed_unverified = false ): true|WP_Error {
		// `plans/phase_94.md` `94.1`: never started on a network, whoever
		// calls. A restore already running is left to finish (the guard's
		// class docblock says why).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-multisite-guard.php';

		if ( Brawnbase_Multisite_Guard::applies() ) {
			return Brawnbase_Multisite_Guard::refusal();
		}

		if ( null !== Brawnbase_Restore_Run_State::get() ) {
			return new WP_Error( 'brawnbase_restore_in_progress', __( 'A full-site restore is already in progress. Wait for it to finish before starting another.', 'brawnbase' ) );
		}

		if ( $keep_activity && is_multisite() ) {
			return new WP_Error( 'brawnbase_restore_keep_unavailable', __( 'Keeping members is not available on a multisite network. Nothing on this site was changed.', 'brawnbase' ) );
		}

		$access = Brawnbase_Cloud_Client::full_site_restore_access( $backup_id );

		if ( is_wp_error( $access ) ) {
			return $access;
		}

		// `files` is a LIST (Phase 12 session 12.7) — empty, never null, when
		// this backup produced no `full_site_files` artifact at all.
		if ( empty( $access['files'] ) && null === ( $access['database'] ?? null ) ) {
			return new WP_Error( 'brawnbase_restore_no_archive', __( 'That backup has no restorable full-site archive.', 'brawnbase' ) );
		}

		if ( $keep_activity && ( ! empty( $access['isHostMigration'] ) || ! is_array( $access['database'] ?? null ) ) ) {
			return new WP_Error( 'brawnbase_restore_keep_unavailable', __( 'Keeping members is available only when restoring this site\'s own backup with its database. Nothing on this site was changed.', 'brawnbase' ) );
		}

		require_once __DIR__ . '/class-brawnbase-archive-checksum-record.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-sync.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-page.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-exclusions.php';

		$verdict = Brawnbase_Archive_Checksum_Record::verdict( $backup_id, $access );

		if ( Brawnbase_Archive_Checksum_Record::MISMATCH === $verdict ) {
			return new WP_Error( 'brawnbase_restore_checksum_mismatch', __( 'Refused: the archive Brawnbase served for this backup is not the one this site uploaded. Nothing on this site was changed. Contact support.', 'brawnbase' ) );
		}

		// `plans/phase_105.md` `105.10`, R1: a rewrite of the site's address
		// replaces a string in every value of the database, so it is never
		// applied on the cloud's word alone. It rewrites only from the address
		// the dump itself records to this site's own (advance_import()), and
		// starts only after the administrator has seen both, even on a backup
		// this site recorded; the address they confirmed is pinned in the run.
		$rewrites = ! empty( $access['isHostMigration'] );
		$from     = is_string( $access['oldSiteUrl'] ?? null ) ? trim( $access['oldSiteUrl'] ) : '';

		if ( $rewrites && '' === $from ) {
			return new WP_Error( 'brawnbase_restore_address_unknown', __( 'Brawnbase did not say which address this backup was taken at, so it was not restored. Nothing on this site was changed.', 'brawnbase' ) );
		}

		if ( ( Brawnbase_Archive_Checksum_Record::UNVERIFIED === $verdict || $rewrites ) && ! $accept_unverified ) {
			return new WP_Error(
				'brawnbase_restore_unverified',
				__( 'This backup was not verified by this site. Confirm it to restore it.', 'brawnbase' ),
				array(
					'backup_id'   => $backup_id,
					'source'      => $rewrites ? $from : home_url( '/' ),
					'migration'   => $rewrites,
					'verified'    => Brawnbase_Archive_Checksum_Record::VERIFIED === $verdict,
					'target'      => $rewrites ? Brawnbase_Restore_Run_State::own_address() : null,
					'captured_at' => is_string( $access['capturedAt'] ?? null ) ? $access['capturedAt'] : null,
				)
			);
		}

		if ( $accept_unverified && ( ( Brawnbase_Archive_Checksum_Record::UNVERIFIED === $verdict && ! $confirmed_unverified ) || ( ! $rewrites && null !== $confirmed_source ) ) ) {
			return new WP_Error( 'brawnbase_restore_answer_changed', __( 'What Brawnbase says about this backup has changed since this page loaded. Nothing on this site was changed. Review it and start the restore again.', 'brawnbase' ) );
		}

		if ( $rewrites && ( null === $confirmed_source || ! Brawnbase_Restore_Run_State::same_address( $confirmed_source, $from ) ) ) {
			return new WP_Error( 'brawnbase_restore_address_changed', __( 'The address this backup is moved from has changed since this page loaded. Nothing on this site was changed. Review it and start the restore again.', 'brawnbase' ) );
		}

		$kept_rules = Brawnbase_Archive_Exclusions::active_rules();

		if ( null !== $kept_rules_hash && ! hash_equals( self::kept_rules_hash( $kept_rules ), $kept_rules_hash ) ) {
			return new WP_Error( 'brawnbase_restore_kept_rules_changed', __( 'The paths a restore keeps have changed since this page loaded. Nothing on this site was changed. Review them and start the restore again.', 'brawnbase' ) );
		}

		// `plans/phase_112.md` `112.5b`: the run stages in the uploads folder,
		// which must be on this server's disk. It is resolved once, now, and
		// held until the run ends: the database import replaces the options
		// `wp_upload_dir()` reads, so asked again after it the folder could be
		// another than the one holding the run's files. Held before the checks
		// and the paths below read it, so a hold an earlier run left is never
		// used, and released on every refusal after it; no restore is running
		// here (above), so none is released from under one. No tick releases
		// a hold while no restore runs, and one that finds a running state with
		// no hold takes it (`run_tick_within_lock()`).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-scratch-directory.php';

		// `105.10` R3: a new name for the folder that a run kept from
		// being drawn, before this run resolves it. While a tick's lock keeps
		// it from being drawn, the restore is not staged under the old name
		// (`/code-review high` of `105.9dm`); the tick draws it as it ends.
		if ( ! Brawnbase_Scratch_Directory::redraw_if_due() ) {
			return new WP_Error( 'brawnbase_restore_staging_busy', __( 'Brawnbase is finishing other work on this site. Nothing on this site was changed. Start the restore again in a few minutes.', 'brawnbase' ) );
		}

		try {
			Brawnbase_Scratch_Directory::hold();
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'brawnbase_restore_uploads_remote', __( 'This site\'s uploads folder is not a folder on this server\'s disk (another plugin may keep uploads in remote storage), so a full-site restore has nowhere to stage its files. Nothing on this site was changed.', 'brawnbase' ) );
		}

		// `plans/phase_112.md` `112.1g`: a restore that replaces files needs the
		// direct filesystem, no unresolved swap, the staging folder and every
		// entry it moves on wp-content's own disk. Said at the click, before
		// anything downloads; the swap checks again at its tick.
		if ( ! empty( $access['files'] ) ) {
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-swap.php';

			$swappable = Brawnbase_Restore_Swap::preflight( $kept_rules );

			if ( is_wp_error( $swappable ) ) {
				Brawnbase_Scratch_Directory::release();

				return $swappable;
			}
		}

		// `plans/phase_112.md` `112.5c`: the switch closes the site with core's
		// own `.maintenance`, in the site root, and renames the tables and
		// moves the folders in one request, each capped. Said at the click.
		$switchable = Brawnbase_Restore_Switch::preflight();

		if ( is_wp_error( $switchable ) ) {
			Brawnbase_Scratch_Directory::release();

			return $switchable;
		}

		$state = Brawnbase_Restore_Run_State::fresh( $backup_id, $access );

		if ( is_wp_error( $state ) ) {
			Brawnbase_Scratch_Directory::release();

			return $state;
		}

		$state['keep_activity'] = $keep_activity;
		$state['kept_rules']    = $kept_rules;
		$state['verified']      = Brawnbase_Archive_Checksum_Record::VERIFIED === $verdict;

		// A backup this site recorded is restored only from bytes it uploaded
		// (`plans/phase_112.md` `112.1`, audit F5). A whole archive is hashed
		// against the checksum the site recorded. A per-file restore keeps the
		// site's own files and fetches ranges as the cloud's list says, so it
		// runs only where the site can check that list against what it listed
		// itself: the whole chain and every archive's inventory, recorded at
		// upload (`112.1n`, `Brawnbase_Restore_Inventory_Check`). An archive
		// uploaded before then has neither, and its chain restores from whole
		// archives (`112.1l`). A
		// backup the administrator confirmed without this site's record has
		// nothing to check against, and rests on the cloud's word, as the
		// confirmation told them.
		$inventories = $state['verified'] && array() !== $state['files_chain']
			? Brawnbase_Archive_Checksum_Record::inventories( $backup_id, array_map( static fn ( array $link ): string => (string) ( $link['checksum'] ?? '' ), array_values( $state['files_chain'] ) ) )
			: null;

		if ( array() !== $state['files_chain'] && ( ! $state['verified'] || null !== $inventories ) && self::restores_only_what_changed() ) {
			$state['files_mode'] = Brawnbase_Restore_Run_State::FILES_MODE_PER_FILE;
			$state['phase']      = Brawnbase_Restore_Run_State::PHASE_CHECKING_FILES;
			$state['per_file']   = Brawnbase_Restore_File_Check::initial_state();

			if ( null !== $inventories ) {
				$state['inventories'] = $inventories;
			}
		}

		if ( $keep_activity ) {
			// Read before the files swap replaces the plugins (d9).
			$state['plugin_files']    = self::installed_plugin_files();
			$state['plugin_versions'] = self::plugin_versions_in( WP_PLUGIN_DIR, $state['plugin_files'] );
		}

		// Before any tick can write to the site. Recording, never permission: a
		// report that does not land leaves the window id null for the next tick to
		// retry under the SAME key, and the restore proceeds either way
		// (`docs/adr/0023` §B rule 1).
		$state['cloud_restore_key']       = self::new_restore_key();
		$state['cloud_restore_window_id'] = self::open_cloud_window( $state['cloud_restore_key'], $backup_id );

		Brawnbase_Restore_Run_State::save( $state );
		delete_option( self::RESULT_OPTION_KEY );

		return true;
	}

	/**
	 * The hash of a set of kept-path rules, as a confirmation form carries it
	 * ({@see self::start()}). The rules alone: they decide what a restore
	 * keeps. A path they keep that appears or goes between the page load and
	 * the click changes nothing the confirmation offered, since backups leave
	 * it out by the same rules, and core, cache plugins and the first logged
	 * notice make such paths at any moment (`wp-content/upgrade`,
	 * `wp-content/cache`, `wp-content/debug.log`), so hashing them refused
	 * restores for nothing (`plans/phase_112.md` `112.7e`).
	 *
	 * @param string[] $rules The rules.
	 */
	public static function kept_rules_hash( array $rules ): string {
		return hash( 'sha256', (string) wp_json_encode( array_values( $rules ) ) );
	}

	/**
	 * The rules this restore keeps live paths by: those fixed when the
	 * administrator started it ({@see self::start()}). A restore started by a
	 * build older than `112.1` recorded none and reads the rules in force, as
	 * it always did.
	 *
	 * @param array<string, mixed> $state The run's state.
	 * @return list<string>
	 */
	private static function kept_rules( array $state ): array {
		if ( is_array( $state['kept_rules'] ?? null ) ) {
			return array_values( array_filter( $state['kept_rules'], 'is_string' ) );
		}

		return Brawnbase_Archive_Exclusions::active_rules();
	}

	/**
	 * The single entry point the plugin's own WP-Cron hook calls.
	 *
	 * Guarded by `Brawnbase_Tick_Lock` for the WHOLE method body, not
	 * only the unpack-and-swap phase: `advance_unpack()`'s rename-based swap
	 * is genuinely the destructive step, but `run_tick()`'s own
	 * clear-then-purge on a terminal outcome is what a second, overlapping
	 * tick would race against it — a losing tick's `purge()` can delete the
	 * very staging directory a winning tick's swap is mid-rename into. WP-Cron
	 * gives no mutual exclusion between two page-load-triggered dispatches of
	 * the same hook, and `advance()` can run for the full tick-time-budget
	 * (default 20s, filterable higher), which is ample overlap window on any
	 * site taking more than one hit during that span.
	 */
	public static function run_tick(): void {
		require_once __DIR__ . '/class-brawnbase-tick-lock.php';

		// `105.9q`: the shared, atomic and owned lock (`Brawnbase_Tick_Lock`). The
		// cloud's request every 30 seconds made overlapping arrivals routine, and a
		// tick can run past the three budgets this lock once lasted: one range
		// download alone may take 120 seconds.
		$token = Brawnbase_Tick_Lock::acquire( self::LOCK_OPTION );

		if ( null === $token ) {
			// A concurrent tick holds the lock and is already advancing this
			// same restore. Not an error — matching
			// Brawnbase_Credential_Rotator::rotate()'s own precedent — the
			// next WP-Cron dispatch will simply find nothing to do once the
			// lock holder finishes.
			return;
		}

		try {
			self::run_tick_within_lock();
		} finally {
			Brawnbase_Tick_Lock::release( self::LOCK_OPTION, $token );
		}

		// `105.10` R3: a redraw of the staging folder's name that this tick's
		// lock put off is drawn now the lock is free, and a folder a redraw
		// left behind is emptied (`/code-review high` of `105.9dm`).
		require_once __DIR__ . '/class-brawnbase-scratch-directory.php';
		Brawnbase_Scratch_Directory::at_tick_end();

		// `105.9dm`: the next tick is spawned only now the lock is free.
		require_once __DIR__ . '/class-brawnbase-work-runner.php';

		Brawnbase_Work_Runner::spawn_if_pending();
	}

	/**
	 * The tick body, always called with the lock held.
	 */
	private static function run_tick_within_lock(): void {
		// Phase 27 session `27.1b` — a close that did not land when its restore
		// concluded is retried here, whether or not a restore is running now:
		// until it lands, the cloud keeps refusing this site's backups.
		Brawnbase_Restore_Window::flush_pending_closes( array( 'Brawnbase_Cloud_Client', 'close_full_site_restore_window' ) );

		// `plans/phase_112.md` `112.1g`: a web request's tick clears what a
		// command-line tick's swap left for the web server's opcode cache.
		require_once __DIR__ . '/class-brawnbase-restore-opcache.php';
		Brawnbase_Restore_Opcache::drain();

		// `112.5c`: a switch whose request stopped is put back or finished
		// before anything else reads the site.
		Brawnbase_Restore_Switch::recover_holding_lock();

		$state = Brawnbase_Restore_Run_State::get();

		if ( null === $state ) {
			return;
		}

		// `112.5b`: a running restore with no held staging folder (one 1.3.1
		// started before this version replaced it) takes it now.
		if ( null === Brawnbase_Scratch_Directory::held() && Brawnbase_Restore_Run_State::PHASE_CLEANING !== $state['phase'] ) {
			try {
				Brawnbase_Scratch_Directory::hold();
			} catch ( RuntimeException $e ) {
				// An uploads folder gone remote mid-run: the tick's first
				// staging call refuses it, and the failure is logged below.
				unset( $e );
			}
		}

		// An open that did not land at start() (or a restore started by a plugin
		// build older than this one) is retried before this tick writes anything.
		// A key minted here is saved even if the open fails again, so every retry
		// presents the same key and a lost response can never leave two windows.
		if ( null === ( $state['cloud_restore_window_id'] ?? null ) ) {
			if ( ! is_string( $state['cloud_restore_key'] ?? null ) ) {
				$state['cloud_restore_key'] = self::new_restore_key();
			}

			$state['cloud_restore_window_id'] = self::open_cloud_window( $state['cloud_restore_key'], is_string( $state['backup_id'] ?? null ) ? $state['backup_id'] : null );

			Brawnbase_Restore_Run_State::save( $state );
		}

		// `112.5c`: each live table's counter, read once at the restore's first
		// tick, so the switch can count every row visitors added from then
		// on: during the download and unpack as well as the import.
		if ( ! is_array( $state['live_counters'] ?? null ) ) {
			$state['live_counters'] = Brawnbase_Restore_Staged_Tables::live_counters();
			Brawnbase_Restore_Run_State::save( $state );
		}

		$deadline = microtime( true ) + self::tick_time_budget_seconds();
		$failure  = null;
		$started  = $state;
		$on_disk  = self::download_sizes( $state );

		try {
			$outcome = self::advance_downloads_until_deadline( $state, $deadline );
		} catch ( Throwable $e ) {
			$failure = $e;
		}

		if ( null !== $failure ) {
			// Graceful degradation, matching Brawnbase_Archive_Orchestrator's own
			// posture: the next tick retries from the state this one began with,
			// rather than abandoning a restore over one transient failure. Until
			// the switch, nothing the site reads has changed (`112.5c`).
			self::log_archive_message( 'restore tick failed: ' . $failure->getMessage() );

			return;
		}

		if ( 'continue' === $outcome['status'] ) {
			$next = self::with_refresh_noted( $started, $on_disk, $outcome['state'] );

			Brawnbase_Restore_Run_State::save( $next );

			// `plans/phase_105.md` `105.9dm`: the cloud never drives a restore,
			// so without the Backup screen open its next tick waited for
			// WP-Cron's next five-minute event.
			if ( self::moved( $started, $on_disk, $next, $deadline ) ) {
				require_once __DIR__ . '/class-brawnbase-restore-cron.php';
				require_once __DIR__ . '/class-brawnbase-work-runner.php';

				Brawnbase_Work_Runner::continue_soon( Brawnbase_Restore_Cron::HOOK );
			}

			return;
		}

		$backup_id = $state['backup_id'];

		// Stored before anything below, while the run state still stands: from
		// the moment the state is cleared the Backup screen stops showing the
		// restore as running, and from the moment the close lands the dashboard
		// shows it ended, so the result must already be there for both. Written
		// after them, a screen read in between showed neither, and a request
		// stopped there (a host's time limit) never stored it (`plans/phase_105.md`
		// `105.10`, the backup harness's `switch-dies`). A request stopped before
		// the clear concludes again on the next tick and writes the same result.
		update_option(
			self::RESULT_OPTION_KEY,
			array(
				'backup_id'     => $backup_id,
				'success'       => 'done' === $outcome['status'],
				'message'       => $outcome['message'],
				'completed_at'  => time(),
				// `docs/adr/0098` d6: what was kept, held back and set aside.
				'keep_activity' => ! empty( $state['keep_activity'] ),
				'report'        => is_array( $outcome['report'] ?? null ) ? $outcome['report'] : null,
				// `112.5c`: rows visitors added while the import ran, which the
				// switch replaced, by table.
				'replaced'      => is_array( $outcome['replaced'] ?? null ) ? $outcome['replaced'] : array(),
				// `112.6b`: each plugin and theme, and what was left as it was.
				'files'         => is_array( $outcome['files'] ?? null ) ? $outcome['files'] : array(),
				// `112.6d`: Divi's cache folder, which a migration leaves for
				// the administrator to clear in Divi, never deleted here.
				'divi_cache'    => ! empty( $state['is_host_migration'] ) && 'done' === $outcome['status'] ? Brawnbase_Restore_Builder_Caches::divi_cache_folder() : null,
				// `plans/phase_112.md` `112.1g` (V6), shown by `113.1`: a restore
				// never replaces the running plugin's folder
				// (`Brawnbase_Restore_Swap::held_paths()`), so the site keeps
				// this version, whatever the backup had.
				'kept_version'  => defined( 'BRAWNBASE_VERSION' ) ? (string) BRAWNBASE_VERSION : '',
			),
			false
		);

		Brawnbase_Restore_Run_State::clear();
		Brawnbase_Restore_Local_Paths::purge( $backup_id );

		// `112.5c`: a restore that failed before its switch leaves its staged
		// tables; one that switched, the old copies (dropped by the cleaning
		// step already when it got that far). Neither is ever site data.
		Brawnbase_Restore_Staged_Tables::drop_staged();
		Brawnbase_Restore_Staged_Tables::drop_old();
		delete_option( Brawnbase_Restore_Switch::RECORD_OPTION );
		delete_option( Brawnbase_Restore_Switch::CARRIED_OPTION );
		Brawnbase_Restore_Switch::release_recorded_writers();

		// The kept rows a restore that keeps members held, and an options
		// copy a 1.3.x restore left (`87.2l`).
		Brawnbase_Restore_Scratch_Tables::drop();

		// The run's files are purged, so the staging folder is resolved again
		// from now on, from the restored site's uploads folder (`112.5b`).
		Brawnbase_Scratch_Directory::release();

		// `plans/phase_105.md` `105.10` R3: the restored site is a new start,
		// so the folder takes a new name, which no backup has held.
		if ( 'done' === $outcome['status'] ) {
			Brawnbase_Scratch_Directory::redraw( Brawnbase_Restore_Switch::LOCK_OPTION );
		}

		// Closed only once the restore has truly concluded, successfully or not —
		// the local state above is already gone, so the archiver may resume. By
		// KEY, which this restore held before its open was ever sent, so a window
		// whose open response was lost still closes.
		Brawnbase_Restore_Window::close(
			$state['cloud_restore_key'] ?? null,
			array( 'Brawnbase_Cloud_Client', 'close_full_site_restore_window' ),
			'done' === $outcome['status'] ? 'completed' : 'failed',
			$outcome['reason'] ?? null
		);

		// Whatever the restore wrote, the next request rebuilds the rewrite
		// rules and `.htaccess` from the restored site's own plugins
		// (`plans/phase_87.md` `87.2l`).
		Brawnbase_Restore_Rewrite_Rules::queue();

		// The import replaced WP-Cron's schedule with the backup's (`105.9p`).
		// The plugin's recurring events put themselves back on the next admin
		// or WP-Cron request (`Brawnbase_Plugin::ensure_cron_scheduled()`); the
		// Image CDN's are not among them, so they go back here as the carried
		// switch needs them, and a site that is on reads the cloud on the next
		// tick, re-encrypting its key under the restored salts.
		require_once __DIR__ . '/class-brawnbase-image-cdn.php';
		Brawnbase_Image_Cdn::after_restore();

		// The restored posts report their library images again (`112.7g`).
		require_once __DIR__ . '/class-brawnbase-dam-usage-scanner.php';
		Brawnbase_Dam_Usage_Scanner::after_restore();

		// After a host migration, page builders rebuild the CSS files that
		// still name the old site's URL (`plans/phase_87.md` `87.2m`). Only
		// after one that succeeded: a failed import leaves a database the
		// builders' own code should not be run against.
		if ( ! empty( $state['is_host_migration'] ) && 'done' === $outcome['status'] ) {
			Brawnbase_Restore_Builder_Caches::queue();
		}
	}

	/**
	 * A fresh idempotency key for one restore's cloud window — 32 lowercase hex
	 * characters, the shape the cloud validates.
	 */
	private static function new_restore_key(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Opens (or, on a retry, re-finds) this restore's cloud window.
	 *
	 * @param string      $restore_key This restore's idempotency key.
	 * @param string|null $backup_id   The backup being restored (`105.9q`: the dashboard names it).
	 */
	private static function open_cloud_window( string $restore_key, ?string $backup_id ): ?string {
		return Brawnbase_Restore_Window::open(
			static function () use ( $restore_key, $backup_id ) {
				return Brawnbase_Cloud_Client::open_full_site_restore_window( $restore_key, $backup_id );
			}
		);
	}

	/**
	 * The last restore/migration's outcome, for the settings page to render
	 * — never trusted for longer than needed, since a run's own state
	 * ({@see Brawnbase_Restore_Run_State::get()}) is the source of truth for
	 * whether one is CURRENTLY in progress.
	 *
	 * @return array{backup_id: string, success: bool, message: string, completed_at: int, keep_activity: bool, report: array<string, mixed>|null, replaced: array<string, int>, files: list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}>, divi_cache: string|null, kept_version: string}|null
	 */
	public static function last_result(): ?array {
		$value = get_option( self::RESULT_OPTION_KEY, null );

		if ( ! is_array( $value ) || ! is_string( $value['backup_id'] ?? null ) || ! is_bool( $value['success'] ?? null ) ) {
			return null;
		}

		return array(
			'backup_id'     => $value['backup_id'],
			'success'       => $value['success'],
			'message'       => is_string( $value['message'] ?? null ) ? $value['message'] : '',
			'completed_at'  => is_int( $value['completed_at'] ?? null ) ? $value['completed_at'] : 0,
			'keep_activity' => true === ( $value['keep_activity'] ?? null ),
			'report'        => is_array( $value['report'] ?? null ) ? $value['report'] : null,
			'replaced'      => self::replaced_result( $value['replaced'] ?? null ),
			'files'         => Brawnbase_Restore_Swap::report_rows( $value['files'] ?? null ),
			'divi_cache'    => is_string( $value['divi_cache'] ?? null ) && '' !== $value['divi_cache'] ? $value['divi_cache'] : null,
			// Empty for a result stored before `113.1`.
			'kept_version'  => is_string( $value['kept_version'] ?? null ) ? $value['kept_version'] : '',
		);
	}

	/**
	 * The rows visitors added while the import ran, which the switch
	 * replaced, by table (`plans/phase_112.md` `112.5c`): each a positive
	 * count under a table's name.
	 *
	 * @param mixed $value The stored `replaced`.
	 * @return array<string, int>
	 */
	private static function replaced_result( $value ): array {
		$replaced = array();

		foreach ( is_array( $value ) ? $value : array() as $table => $count ) {
			if ( is_string( $table ) && is_int( $count ) && $count > 0 ) {
				$replaced[ $table ] = $count;
			}
		}

		return $replaced;
	}

	/**
	 * Advances one step, then keeps downloading while the tick's budget lasts
	 * (`plans/phase_105.md` `105.9q`).
	 *
	 * {@see self::advance()} does one step and returns: one link of the files
	 * chain however small, and a whole tick just to move from the files to the
	 * database. Measured on brawnbase.site, a chain of four archives (14.5 MB,
	 * 451 KB, 207 bytes, 105 KB) took four ticks five minutes apart. Only the
	 * downloads repeat here: they touch nothing on the site but the plugin's
	 * working directory. The unpack and the switch keep a tick of their own.
	 *
	 * `$state` follows every step saved, so a failure in a later step retries
	 * from there and loses no finished download.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape; updated to the last state saved.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance_downloads_until_deadline( array &$state, float $deadline ): array {
		$outcome = self::advance( $state, $deadline );

		while (
			'continue' === $outcome['status']
			&& self::is_download_phase( $outcome['state']['phase'] )
			&& self::finished_a_step( $state, $outcome['state'] )
			&& microtime( true ) < $deadline
		) {
			$state = $outcome['state'];
			Brawnbase_Restore_Run_State::save( $state );

			$outcome = self::advance( $state, $deadline );
		}

		return $outcome;
	}

	/**
	 * Whether a tick moved the restore, so the next may follow at once
	 * (`plans/phase_105.md` `105.9dm`), when its state or a download's bytes
	 * on disk changed: it finished a step ({@see self::finished_a_step()}),
	 * a download grew on disk, the import moved (it ends a tick early only
	 * after preparing the members to keep, a step of its own, and never to
	 * wait), it worked until its budget was spent, or it was given a fresh
	 * address for a link whose own had expired, and that one was not itself
	 * a fresh address that brought no byte. A download that grew and then
	 * stopped early moved too: a presigned URL that expired partway is
	 * refreshed at once, so the next tick carries on with the new one; and
	 * so does a link refused at its first byte, as every link is once the
	 * restore has run past the hour its addresses were minted for
	 * (`/code-review high` on `105.9dm`, twice). A tick that ended early on
	 * the step it began with, with no byte more on disk and no new address
	 * to try, is waiting on a download or a check it will try again, and
	 * keeps WP-Cron's five minutes between tries: an address refused again
	 * at once, though fresh, is refreshed once a tick, never in a loop
	 * against the cloud ({@see self::with_refresh_noted()}).
	 *
	 * @param array<string, mixed> $started  The state the tick began with.
	 * @param array<string, int>   $on_disk  {@see self::download_sizes()} as the tick began.
	 * @param array<string, mixed> $state    The state it saved.
	 * @param float                $deadline The tick's `microtime( true )` deadline.
	 */
	private static function moved( array $started, array $on_disk, array $state, float $deadline ): bool {
		$now_on_disk = self::download_sizes( $state );

		// A download's count of ticks that added no byte changes on exactly
		// the ticks that did not move (`105.10`, N-1), so it is no change.
		if ( Brawnbase_Restore_Downloader::without_stall_count( $started ) === Brawnbase_Restore_Downloader::without_stall_count( $state ) && $now_on_disk === $on_disk ) {
			return false;
		}

		return self::finished_a_step( $started, $state )
			|| self::grew( $on_disk, $now_on_disk )
			|| Brawnbase_Restore_Run_State::PHASE_IMPORTING_DATABASE === $state['phase']
			|| microtime( true ) >= $deadline
			|| ( self::download_urls( $started ) !== self::download_urls( $state ) && empty( $started['url_refreshed'] ) );
	}

	/**
	 * The state a tick saves, marked with whether the address it downloads
	 * from is a fresh one that has brought no byte yet: set when the tick
	 * was given a new address, cleared once a step finishes or a download
	 * grows. {@see self::moved()} chains the next tick after a refresh only
	 * when the address refused was not such a one, so an address refused at
	 * once however often it is refreshed waits WP-Cron's five minutes between
	 * tries (`plans/phase_105.md` `105.9dm`).
	 *
	 * @param array<string, mixed> $started The state the tick began with.
	 * @param array<string, int>   $on_disk {@see self::download_sizes()} as the tick began.
	 * @param array<string, mixed> $state   The state it ended with.
	 * @return array<string, mixed>
	 */
	private static function with_refresh_noted( array $started, array $on_disk, array $state ): array {
		if ( self::download_urls( $started ) !== self::download_urls( $state ) ) {
			$state['url_refreshed'] = true;
		} elseif ( self::finished_a_step( $started, $state ) || self::grew( $on_disk, self::download_sizes( $state ) ) ) {
			unset( $state['url_refreshed'] );
		}

		return $state;
	}

	/**
	 * The address of each link of the files chain and of the database dump:
	 * a refresh ({@see self::refresh_files_chain_url()},
	 * {@see self::refresh_database_download_url()}) changes one. The
	 * per-file check and fetch download from the chain's addresses.
	 *
	 * @param array<string, mixed> $state The restore run state.
	 * @return list<string>
	 */
	private static function download_urls( array $state ): array {
		$downloads   = is_array( $state['files_chain'] ?? null ) ? array_values( $state['files_chain'] ) : array();
		$downloads[] = $state['database_download'] ?? null;
		$urls        = array();

		foreach ( $downloads as $download ) {
			$urls[] = is_array( $download ) ? (string) ( $download['download_url'] ?? '' ) : '';
		}

		return $urls;
	}

	/**
	 * Whether any download has more bytes on disk than it had.
	 *
	 * @param array<string, int> $before {@see self::download_sizes()} as the tick began.
	 * @param array<string, int> $after  The same as it ended.
	 */
	private static function grew( array $before, array $after ): bool {
		foreach ( $after as $path => $size ) {
			if ( $size > ( $before[ $path ] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The size on disk of each download the restore has under way, by its
	 * path. A download keeps its progress in its file, not in the run state
	 * ({@see Brawnbase_Restore_Downloader::run_tick()}), so a tick that spent
	 * its budget partway through a large archive changes only these.
	 *
	 * @param array<string, mixed> $state The restore run state.
	 * @return array<string, int>
	 */
	private static function download_sizes( array $state ): array {
		$downloads   = is_array( $state['files_chain'] ?? null ) ? $state['files_chain'] : array();
		$downloads[] = $state['database_download'] ?? null;
		$downloads[] = $state['per_file']['inventory']['download'] ?? null;
		$downloads[] = $state['per_file']['run']['download'] ?? null;
		$sizes       = array();

		foreach ( $downloads as $download ) {
			if ( ! is_array( $download ) || ! empty( $download['done'] ) || ! is_string( $download['local_path'] ?? null ) ) {
				continue;
			}

			clearstatcache( true, $download['local_path'] );
			$sizes[ $download['local_path'] ] = file_exists( $download['local_path'] ) ? (int) filesize( $download['local_path'] ) : 0;
		}

		return $sizes;
	}

	/**
	 * Whether `$phase` only downloads into the plugin's working directory.
	 *
	 * @param mixed $phase A run state's phase.
	 */
	private static function is_download_phase( $phase ): bool {
		return Brawnbase_Restore_Run_State::PHASE_DOWNLOADING_FILES === $phase
			|| Brawnbase_Restore_Run_State::PHASE_DOWNLOADING_DATABASE === $phase
			// `105.9ae`: these write only to the staging folder and the
			// plugin's working directory, never to the live site.
			|| Brawnbase_Restore_Run_State::PHASE_CHECKING_FILES === $phase
			|| Brawnbase_Restore_Run_State::PHASE_FETCHING_FILES === $phase;
	}

	/**
	 * Whether a step moved to another phase or finished a link of the files
	 * chain. A step that did neither used the budget or is waiting.
	 *
	 * @param array<string, mixed> $before The state the step began with.
	 * @param array<string, mixed> $after  The state it returned.
	 */
	private static function finished_a_step( array $before, array $after ): bool {
		return $before['phase'] !== $after['phase']
			|| (int) ( $after['files_chain_index'] ?? 0 ) > (int) ( $before['files_chain_index'] ?? 0 );
	}

	/**
	 * Advances whichever phase `$state['phase']` names by one tick's worth of work.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance( array $state, float $deadline ): array {
		switch ( $state['phase'] ) {
			case Brawnbase_Restore_Run_State::PHASE_CHECKING_FILES:
				return self::advance_check( $state, $deadline );

			case Brawnbase_Restore_Run_State::PHASE_FETCHING_FILES:
				return self::advance_file_fetch( $state, $deadline );

			case Brawnbase_Restore_Run_State::PHASE_DOWNLOADING_FILES:
				return self::advance_files_chain_download( $state, $deadline );

			case Brawnbase_Restore_Run_State::PHASE_DOWNLOADING_DATABASE:
				return self::advance_database_download( $state, $deadline );

			case Brawnbase_Restore_Run_State::PHASE_UNPACKING_FILES:
				return self::advance_unpack( $state );

			case Brawnbase_Restore_Run_State::PHASE_COMPARING_CODE:
				return self::advance_compare( $state, $deadline );

			case Brawnbase_Restore_Run_State::PHASE_FETCHING_PACKAGES:
				return self::recover_fetching_phase( $state );

			case Brawnbase_Restore_Run_State::PHASE_IMPORTING_DATABASE:
				return self::advance_import( $state, $deadline );

			case Brawnbase_Restore_Run_State::PHASE_SWITCHING:
				return self::advance_switch( $state );

			case Brawnbase_Restore_Run_State::PHASE_CLEANING:
				return self::advance_cleaning( $state );

			default:
				return array(
					'status'  => 'failed',
					'reason'  => 'unrecognised_state',
					'message' => __( 'The restore reached an unrecognised state and was stopped.', 'brawnbase' ),
				);
		}
	}

	/**
	 * Advances the `full_site_files` CHAIN download (Phase 12 session
	 * 12.7) — one link at a time, in order, `files_chain_index` tracking
	 * which. `files_chain === []` (no full-site-files artifact for this
	 * backup at all) skips straight to the database phase, same as the
	 * pre-12.7 single-artifact `null` case did.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance_files_chain_download( array $state, float $deadline ): array {
		$index = $state['files_chain_index'];
		$chain = $state['files_chain'];

		if ( $index >= count( $chain ) ) {
			$state['phase'] = Brawnbase_Restore_Run_State::PHASE_DOWNLOADING_DATABASE;

			return array(
				'status' => 'continue',
				'state'  => $state,
			);
		}

		$result                         = Brawnbase_Restore_Downloader::run_tick( $chain[ $index ], $deadline );
		$state['files_chain'][ $index ] = $result['state'];

		if ( $result['failed'] ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'files_not_downloaded',
				'message' => self::refused_download_message( $result['state'] ) ?? __( 'The restored files could not be downloaded and verified. Nothing on this site was changed.', 'brawnbase' ),
			);
		}

		if ( $result['url_stale'] ) {
			$refreshed = self::refresh_files_chain_url( $state, $index );

			if ( is_wp_error( $refreshed ) ) {
				$ended = self::refresh_failure( $refreshed, 'files_not_downloaded' );

				if ( null !== $ended ) {
					return $ended;
				}
			} else {
				$state = $refreshed;
			}
		}

		if ( $result['done'] ) {
			$state['files_chain_index'] = $index + 1;
		}

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Checks the site's files against the backup's (`105.9ae`).
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'failed', reason: string, message: string}
	 */
	private static function advance_check( array $state, float $deadline ): array {
		$result = Brawnbase_Restore_File_Check::run_tick( $state, $deadline );

		// Fetching the inventories (`112.1n`) stops as the fetch of files does.
		if ( 'failed' === $result['status'] ) {
			return array(
				'status'  => 'failed',
				'reason'  => $result['reason'] ?? 'files_not_downloaded',
				'message' => self::refused_download_message( $result['download'] ?? array() ) ?? __( 'The restored files could not be downloaded and verified. Nothing on this site was changed.', 'brawnbase' ),
			);
		}

		if ( 'fallback' === $result['status'] ) {
			return self::to_whole_archives( $result['state'], $result['reason'] ?? 'unknown' );
		}

		$state = $result['state'];

		if ( 'url_stale' === $result['status'] && isset( $result['link'] ) ) {
			$refreshed = self::refresh_files_chain_url( $state, $result['link'] );

			if ( is_wp_error( $refreshed ) ) {
				$ended = self::refresh_failure( $refreshed, 'files_not_downloaded' );

				if ( null !== $ended ) {
					return $ended;
				}
			} else {
				$state = $refreshed;
			}
		}

		if ( 'done' === $result['status'] ) {
			$state['phase'] = Brawnbase_Restore_Run_State::PHASE_FETCHING_FILES;
		}

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Fetches what the check did not keep (`105.9ae`).
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'failed', reason: string, message: string}
	 */
	private static function advance_file_fetch( array $state, float $deadline ): array {
		$result = Brawnbase_Restore_File_Fetch::run_tick( $state, $deadline );

		if ( 'failed' === $result['status'] ) {
			return array(
				'status'  => 'failed',
				'reason'  => $result['reason'] ?? 'files_not_downloaded',
				'message' => $result['message'] ?? self::refused_download_message( $result['download'] ?? array() ) ?? __( 'The restored files could not be downloaded and verified. Nothing on this site was changed.', 'brawnbase' ),
			);
		}

		if ( 'fallback' === $result['status'] ) {
			return self::to_whole_archives( $result['state'], $result['reason'] ?? 'unknown' );
		}

		$state = $result['state'];

		if ( 'url_stale' === $result['status'] && isset( $result['link'] ) ) {
			$refreshed = self::refresh_files_chain_url( $state, $result['link'] );

			if ( is_wp_error( $refreshed ) ) {
				$ended = self::refresh_failure( $refreshed, 'files_not_downloaded' );

				if ( null !== $ended ) {
					return $ended;
				}
			} else {
				$state = $refreshed;
			}
		}

		if ( 'done' === $result['status'] ) {
			$state['phase'] = Brawnbase_Restore_Run_State::PHASE_DOWNLOADING_DATABASE;
		}

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Gives up on restoring only what changed: the staging folder and the
	 * per-file working files are removed, and the restore downloads whole
	 * archives, as before `105.9ae`. Archives the fetch already downloaded
	 * whole are kept: they are the same files, verified the same way.
	 *
	 * @param array<string, mixed> $state  {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param string               $reason Why, kept in the state for the record.
	 * @return array{status: 'continue', state: array<string, mixed>}
	 */
	private static function to_whole_archives( array $state, string $reason ): array {
		$backup_id = (string) $state['backup_id'];

		Brawnbase_Restore_Local_Paths::remove_directory_recursive( Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id ) );

		Brawnbase_Restore_Local_Paths::remove_per_file_working_files( $backup_id );

		unset( $state['per_file'] );

		$state['files_mode']        = Brawnbase_Restore_Run_State::FILES_MODE_WHOLE_ARCHIVES;
		$state['per_file_fallback'] = $reason;
		$state['phase']             = Brawnbase_Restore_Run_State::PHASE_DOWNLOADING_FILES;
		$state['files_chain_index'] = 0;

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Whether a new restore that may check the site's files and fetch only what
	 * changed ({@see self::start()} says which may) does. On by default.
	 */
	private static function restores_only_what_changed(): bool {
		/**
		 * Filters whether a full-site restore keeps the site's files that
		 * already match the backup and fetches only the rest
		 * (`plans/phase_105.md` `105.9ae`). False downloads every archive
		 * whole, as before. A backup this site recorded without its archives'
		 * inventories restores whole archives whatever this returns
		 * (`plans/phase_112.md` `112.1n`).
		 *
		 * @param bool $per_file Default true.
		 */
		return (bool) apply_filters( 'brawnbase_restore_only_what_changed', true );
	}

	/**
	 * Advances the database download — unchanged in shape from before
	 * `12.7`, split into its own method once the files side stopped sharing
	 * this one's generic `$key` parameterisation.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance_database_download( array $state, float $deadline ): array {
		if ( null === $state['database_download'] ) {
			$state['phase'] = Brawnbase_Restore_Run_State::PHASE_UNPACKING_FILES;

			return array(
				'status' => 'continue',
				'state'  => $state,
			);
		}

		$result                     = Brawnbase_Restore_Downloader::run_tick( $state['database_download'], $deadline );
		$state['database_download'] = $result['state'];

		if ( $result['failed'] ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'database_not_downloaded',
				'message' => self::refused_download_message( $result['state'] ) ?? __( 'The restored database could not be downloaded and verified. Nothing on this site was changed.', 'brawnbase' ),
			);
		}

		if ( $result['url_stale'] ) {
			$refreshed = self::refresh_database_download_url( $state );

			if ( is_wp_error( $refreshed ) ) {
				$ended = self::refresh_failure( $refreshed, 'database_not_downloaded' );

				if ( null !== $ended ) {
					return $ended;
				}
			} else {
				$state = $refreshed;
			}
		}

		if ( $result['done'] ) {
			// `plans/phase_105.md` `105.10` (`/code-review high` finding): a
			// restore in place stages the dump's tables under the names it
			// records, and the site reads only its own prefix's, which
			// wp-config.php sets and no restore changes. A dump under another
			// prefix would restore nothing the site reads while reporting
			// success, so it is refused here, before the files are swapped.
			// Letters are compared regardless of case: a server that folds
			// table names to lower case lists `WP_`'s tables as `wp_`.
			if ( empty( $state['is_host_migration'] ) && is_string( $state['database_download']['local_path'] ?? null ) ) {
				/**
				 * WordPress's database object.
				 *
				 * @var wpdb $wpdb
				 */
				global $wpdb;

				require_once BRAWNBASE_DIR . 'includes/class-brawnbase-database-importer.php';

				$recorded_prefix = Brawnbase_Database_Importer::recorded_prefix( $state['database_download']['local_path'] );

				if ( null !== $recorded_prefix && 0 !== strcasecmp( $recorded_prefix, $wpdb->prefix ) ) {
					return array(
						'status'  => 'failed',
						'reason'  => 'database_prefix_differs',
						'message' => __( 'Nothing on this site was changed: this backup\'s database uses another table prefix than this site\'s, so restoring it would change nothing the site reads.', 'brawnbase' ),
					);
				}
			}

			// Keeping members merges rows into tables named by the prefix the
			// dump records. One under another prefix, or none, cannot be kept,
			// and restoring everything instead would restore more than the
			// owner chose, so it is refused here, before the files are
			// swapped, while nothing on the site has changed (d10).
			if ( ! empty( $state['keep_activity'] ) && is_string( $state['database_download']['local_path'] ?? null ) ) {
				/**
				 * WordPress's database object.
				 *
				 * @var wpdb $wpdb
				 */
				global $wpdb;

				require_once BRAWNBASE_DIR . 'includes/class-brawnbase-database-importer.php';

				if ( Brawnbase_Database_Importer::recorded_prefix( $state['database_download']['local_path'] ) !== $wpdb->prefix ) {
					return array(
						'status'  => 'failed',
						'reason'  => 'members_not_kept',
						'message' => __( 'Nothing on this site was changed: this backup\'s database uses another table prefix, so its members could not be kept. To restore it, run the restore again and choose Restore everything.', 'brawnbase' ),
					);
				}
			}

			// `plans/phase_105.md` `105.10`, R1: a rewrite runs only from the
			// address the dump itself records, and only when that is the
			// address the confirmation named; it always rewrites to this
			// site's own. Pinned here, before the files are swapped, so a dump
			// that records another address, or none, changes nothing.
			if ( ! empty( $state['is_host_migration'] ) ) {
				require_once BRAWNBASE_DIR . 'includes/class-brawnbase-database-importer.php';

				$recorded = is_string( $state['database_download']['local_path'] ?? null )
					? Brawnbase_Database_Importer::recorded_home_url( $state['database_download']['local_path'] )
					: null;

				if ( null === $recorded || ! is_string( $state['old_site_url'] ?? null ) || ! Brawnbase_Restore_Run_State::same_address( $recorded, $state['old_site_url'] ) ) {
					return array(
						'status'  => 'failed',
						'reason'  => 'address_not_recorded',
						'message' => __( 'Nothing on this site was changed: the backup\'s database does not record the address this restore was to move it from. Take a new backup of the site you are moving, then move it again.', 'brawnbase' ),
					);
				}

				$state['rewrite_from'] = $recorded;
				$state['rewrite_to']   = Brawnbase_Restore_Run_State::own_address();
			}

			$state['phase'] = Brawnbase_Restore_Run_State::PHASE_UNPACKING_FILES;
		}

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * The administrator's message for a download WordPress refused to fetch
	 * (`plans/phase_112.md` `112.1h`), naming the host so they know what to
	 * ask their host about; null for any other failure. The reason sent to the
	 * cloud stays `files_not_downloaded` or `database_not_downloaded` (Vote
	 * 36's V2a).
	 *
	 * @param array<string, mixed> $download {@see Brawnbase_Restore_Downloader}'s state.
	 */
	private static function refused_download_message( array $download ): ?string {
		if ( ! empty( $download['range_refused'] ) ) {
			return __( 'The backup could not be downloaded: the storage it is kept in sent the whole archive at once instead of in parts, and an archive this large cannot be fetched that way. Nothing on this site was changed.', 'brawnbase' );
		}

		if ( ! is_string( $download['refused_host'] ?? null ) ) {
			return null;
		}

		return sprintf(
			/* translators: %s: the host name the backup was to be downloaded from. */
			__( 'The backup could not be downloaded: WordPress will not fetch it from %s, a host on this site\'s own network or on a port it does not allow. Ask your host to let WordPress reach it. Nothing on this site was changed.', 'brawnbase' ),
			$download['refused_host']
		);
	}

	/**
	 * Logs a refresh's error, and ends the restore when that error will be the
	 * same on every try: this site is no longer connected, or the backup's
	 * chain no longer matches this restore (`refresh_files_chain_url()` calls
	 * that *"the honest failure"*). Before `105.10`'s fix of N-1 both were only
	 * logged, and the restore was retried forever while every backup yielded
	 * to it. Any other error is retried, until the downloader's own stall
	 * bound gives the download up.
	 *
	 * @param WP_Error $error  The refresh's error.
	 * @param string   $reason The failure's reason: `files_not_downloaded` or `database_not_downloaded`.
	 * @return array{status: 'failed', reason: string, message: string}|null
	 */
	private static function refresh_failure( WP_Error $error, string $reason ): ?array {
		self::log_archive_error( 'full_site_restore_access refresh', $error );

		$messages = array(
			'brawnbase_not_connected'            => __( 'The restore stopped because this site is no longer connected to Brawnbase. Nothing on this site was changed. Connect it again, then start the restore again.', 'brawnbase' ),
			'brawnbase_restore_access_malformed' => __( 'The restore stopped because the backup changed while it was being restored. Nothing on this site was changed. Start the restore again.', 'brawnbase' ),
		);

		if ( ! isset( $messages[ $error->get_error_code() ] ) ) {
			return null;
		}

		return array(
			'status'  => 'failed',
			'reason'  => $reason,
			'message' => $messages[ $error->get_error_code() ],
		);
	}

	/**
	 * Re-fetches a fresh presigned download URL for one FILES chain link.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param int                  $index The chain link whose URL to refresh.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function refresh_files_chain_url( array $state, int $index ) {
		$access = Brawnbase_Cloud_Client::full_site_restore_access( $state['backup_id'] );

		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$files        = is_array( $access['files'] ?? null ) ? array_values( $access['files'] ) : array();
		$download_url = isset( $files[ $index ] ) && is_array( $files[ $index ] ) ? ( $files[ $index ]['downloadUrl'] ?? null ) : null;

		if ( ! is_string( $download_url ) || '' === $download_url ) {
			// A shorter (or differently-shaped) chain than the one this
			// restore started with — the chain itself may have changed
			// server-side mid-restore (a prune, however unlikely given
			// `BackupChainProtection`). Refusing to guess which link the
			// caller meant is the honest failure here, matching this whole
			// surface's "never a partial restore" contract.
			return new WP_Error( 'brawnbase_restore_access_malformed', 'full_site_restore_access returned a files chain that no longer matches this restore on refresh.' );
		}

		$state['files_chain'][ $index ]['download_url'] = $download_url;

		return $state;
	}

	/**
	 * Re-fetches a fresh presigned download URL for the database artifact.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function refresh_database_download_url( array $state ) {
		$access = Brawnbase_Cloud_Client::full_site_restore_access( $state['backup_id'] );

		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$download_url = is_array( $access['database'] ?? null ) ? ( $access['database']['downloadUrl'] ?? null ) : null;

		if ( ! is_string( $download_url ) || '' === $download_url ) {
			return new WP_Error( 'brawnbase_restore_access_malformed', 'full_site_restore_access returned no database download URL on refresh.' );
		}

		$state['database_download']['download_url'] = $download_url;

		return $state;
	}

	/**
	 * Advances the unpack phase: the backup's files into the staging folder,
	 * ready for the switch. Nothing in `wp-content` changes (`112.5c`).
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance_unpack( array $state ): array {
		if ( array() === $state['files_chain'] ) {
			$state['phase'] = self::after_unpack( $state );

			return array(
				'status' => 'continue',
				'state'  => $state,
			);
		}

		$per_file  = Brawnbase_Restore_Run_State::FILES_MODE_PER_FILE === ( $state['files_mode'] ?? null );
		$zip_paths = array_map(
			static function ( array $download_state ): string {
				return $download_state['local_path'];
			},
			$state['files_chain']
		);

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-sync.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-page.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-exclusions.php';

		// Keeping members (`docs/adr/0098` d9): the backup's plugin versions
		// are read from its own files once they are unpacked, and decide which
		// plugins' folders the live site keeps.
		$backup_versions = null;
		$keep_folders    = null;

		if ( ! empty( $state['keep_activity'] ) ) {
			$plugin_files = is_array( $state['plugin_files'] ?? null ) ? $state['plugin_files'] : array();
			$live         = is_array( $state['plugin_versions'] ?? null ) ? $state['plugin_versions'] : array();

			$keep_folders = static function ( string $staging ) use ( &$backup_versions, $plugin_files, $live ): array {
				$backup_versions = self::staged_plugin_versions( $staging, $plugin_files );

				return Brawnbase_Restore_Activity_Keeper::kept_folders( Brawnbase_Restore_Activity_Keeper::plan( true, $live, $backup_versions ) );
			};
		}

		// `105.9ae`: a restore of only what changed already holds every file
		// in the staging folder, kept or fetched.
		$unpacked = $per_file
			? Brawnbase_Restore_Unpacker::ready_staged( $state['backup_id'], $keep_folders, static fn (): ?array => Brawnbase_Restore_File_Check::restored_php_paths( $state ) )
			: Brawnbase_Restore_Unpacker::unpack( $state['backup_id'], $zip_paths, $keep_folders );

		if ( is_wp_error( $unpacked ) ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'files_not_unpacked',
				'message' => $unpacked->get_error_message(),
			);
		}

		$state['backup_plugin_versions'] = $backup_versions;
		$state['kept_from_live']         = $unpacked['kept'];
		$state['phase']                  = self::after_unpack( $state );

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * The phase after the unpack: the plugins and themes compared with the
	 * site's where the backup has files (`docs/adr/0129`), else what follows.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape.
	 */
	private static function after_unpack( array $state ): string {
		return array() === $state['files_chain'] ? self::after_compare( $state ) : Brawnbase_Restore_Run_State::PHASE_COMPARING_CODE;
	}

	/**
	 * The phase after the plugins and themes are compared: the import, or the
	 * switch when the backup has no database.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape.
	 */
	private static function after_compare( array $state ): string {
		return null === $state['database_download'] ? Brawnbase_Restore_Run_State::PHASE_SWITCHING : Brawnbase_Restore_Run_State::PHASE_IMPORTING_DATABASE;
	}

	/**
	 * Compares the backup's plugin and theme folders with the site's, one at a
	 * time until the tick's deadline, each saved as it finishes
	 * (`Brawnbase_Restore_Code_Comparison`), so the switch moves only those
	 * that differ. Nothing is requested and nothing the site reads changes.
	 * A folder is counted as begun before it is compared, so one whose
	 * request dies is begun twice at most, then moved without a comparison.
	 * Only a folder the site also has is read, so the reading is bounded by
	 * the site's own plugin and theme folders, which the click's preflight
	 * counts against the switch's moves cap; a folder the site lacks differs
	 * unread. The switch checks its plan against the cap again
	 * ({@see Brawnbase_Restore_Switch::max_moves()}).
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}
	 */
	private static function advance_compare( array $state, float $deadline ): array {
		require_once __DIR__ . '/class-brawnbase-restore-code-comparison.php';

		$staging = Brawnbase_Restore_Local_Paths::unpack_staging_dir( (string) $state['backup_id'] );

		if ( ! is_array( $state['code_compared'] ?? null ) ) {
			$state['code_compared'] = Brawnbase_Restore_Code_Comparison::listing(
				$staging,
				array_values( array_merge( self::kept_rules( $state ), array_filter( (array) ( $state['kept_from_live'] ?? array() ), 'is_string' ) ) )
			);

			Brawnbase_Restore_Run_State::save( $state );
		}

		$key = Brawnbase_Restore_Code_Comparison::next( $state['code_compared'] );

		while ( null !== $key ) {
			$entry = $state['code_compared'][ $key ];
			++$entry['attempts'];
			$state['code_compared'][ $key ] = $entry;
			Brawnbase_Restore_Run_State::save( $state );

			$state['code_compared'][ $key ] = Brawnbase_Restore_Code_Comparison::check( $entry, $staging );
			Brawnbase_Restore_Run_State::save( $state );

			$key = Brawnbase_Restore_Code_Comparison::next( $state['code_compared'] );

			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}

		if ( null === $key ) {
			$state['phase'] = self::after_compare( $state );
		}

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * A restore 1.5.x began, stopped while it checked plugins and themes with
	 * WordPress.org: it compares them with the site's instead and goes on,
	 * never stuck (`docs/adr/0129`, `Brawnbase_Restore_Code_Comparison::recover_fetching_phase()`).
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape, in `fetching_packages`.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'failed', reason: string, message: string}
	 */
	private static function recover_fetching_phase( array $state ): array {
		require_once __DIR__ . '/class-brawnbase-restore-code-comparison.php';

		$recovered = Brawnbase_Restore_Code_Comparison::recover_fetching_phase( $state );

		if ( is_wp_error( $recovered ) ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'files_not_unpacked',
				'message' => $recovered->get_error_message(),
			);
		}

		$state          = $recovered;
		$state['phase'] = Brawnbase_Restore_Run_State::PHASE_COMPARING_CODE;

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Advances the database-import phase: the dump into staged tables, and for
	 * a restore that keeps members, the live site's members merged into them,
	 * all while the site runs (`112.5c`). Nothing the site reads changes until
	 * the switch; an import that stops drops its staged tables.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance_import( array $state, float $deadline ): array {
		// The pair the download pinned from the dump's own record (R1), never
		// the cloud's answer: a run that reaches here without it rewrites
		// nothing, and a migration then fails before its first statement.
		$rewrite_from = $state['is_host_migration'] && is_string( $state['rewrite_from'] ?? null ) ? $state['rewrite_from'] : null;
		$rewrite_to   = $state['is_host_migration'] && is_string( $state['rewrite_to'] ?? null ) ? $state['rewrite_to'] : null;

		if ( $state['is_host_migration'] && ( null === $rewrite_from || null === $rewrite_to ) ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'address_not_recorded',
				'message' => __( 'Nothing on this site was changed: the backup\'s database does not record the address this restore was to move it from. Take a new backup of the site you are moving, then move it again.', 'brawnbase' ),
			);
		}

		// Decided once, before the import's first tick, and saved with the
		// run (`docs/adr/0098` d9): which plugins' activity is kept.
		if ( ! is_array( $state['keep_plan'] ?? null ) ) {
			$state['keep_plan'] = Brawnbase_Restore_Activity_Keeper::plan(
				! empty( $state['keep_activity'] ),
				is_array( $state['plugin_versions'] ?? null ) ? $state['plugin_versions'] : array(),
				is_array( $state['backup_plugin_versions'] ?? null ) ? $state['backup_plugin_versions'] : null
			);
		}

		$result = Brawnbase_Database_Importer::run_tick(
			$state['database_download']['local_path'],
			$state['database_import'],
			$deadline,
			$rewrite_from,
			$rewrite_to,
			$state['keep_plan']
		);

		$state['database_import'] = $result['state'];

		if ( ! $result['done'] ) {
			return array(
				'status' => 'continue',
				'state'  => $state,
			);
		}

		// A restore that keeps members stopped before the dump's first
		// statement (`docs/adr/0098` d10: what cannot be kept is refused,
		// never quietly restored).
		if ( 'keep_refused' === ( $result['error'] ?? null ) ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'prefix' === ( $result['reason'] ?? null ) ? 'database_members_not_kept' : 'database_members_not_set_aside',
				'message' => 'prefix' === ( $result['reason'] ?? null )
					? __( 'Nothing on this site was changed: this backup\'s database uses another table prefix, so its members could not be kept. To restore it, run the restore again and choose Restore everything.', 'brawnbase' )
					: __( 'Nothing on this site was changed: the site\'s members could not be set aside to keep. Run the restore again, or choose Restore everything.', 'brawnbase' ),
			);
		}

		if ( 'not_staged' === ( $result['error'] ?? null ) ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'database_not_staged',
				'message' => sprintf(
					/* translators: %s: a database table's name. */
					__( 'Nothing on this site was changed: the database refused part of the backup, at the table %s. Check that the database has room for a second copy of the site\'s tables, then run the restore again.', 'brawnbase' ),
					(string) ( $result['table'] ?? '' )
				),
			);
		}

		// The dump itself could not be read (a gzip dump that will not expand:
		// corrupt, truncated, or no disk left for its expanded copy).
		if ( isset( $result['error'] ) ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'database_unreadable',
				'message' => __( 'Nothing on this site was changed: the database backup could not be read.', 'brawnbase' ),
			);
		}

		// Kept rows the merge could not put back: switching would lose them.
		$failed = (int) ( $result['failed_statements'] ?? 0 );

		if ( $failed > 0 ) {
			return array(
				'status'  => 'failed',
				'reason'  => 'database_statements_failed',
				'report'  => $result['report'] ?? null,
				'message' => sprintf(
					/* translators: %d: how many kept rows could not be copied into the restored database. */
					_n(
						'Nothing on this site was changed: %d of the members\' rows to keep could not be copied into the restored database.',
						'Nothing on this site was changed: %d of the members\' rows to keep could not be copied into the restored database.',
						$failed,
						'brawnbase'
					),
					$failed
				),
			);
		}

		$state['import_report'] = $result['report'] ?? null;
		$state['staged_tables'] = $result['staged'] ?? array();
		$state['phase']         = Brawnbase_Restore_Run_State::PHASE_SWITCHING;

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * The switch: the staged files and tables in, in one short request under
	 * core's own maintenance mode (`Brawnbase_Restore_Switch`, `112.5c`).
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @return array{status: 'continue', state: array<string, mixed>}|array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance_switch( array $state ): array {
		// This restore's switch already ran: it reopened the site in a request
		// that stopped before the state moved on, or it is still putting its
		// tables back. Running it again would plan the folders afresh over the
		// snapshot it took.
		$record = get_option( Brawnbase_Restore_Switch::RECORD_OPTION );

		if ( is_array( $record ) && ( $record['backup_id'] ?? null ) === $state['backup_id'] ) {
			if ( Brawnbase_Restore_Switch::STAGE_REOPENED !== ( $record['stage'] ?? null ) ) {
				return array(
					'status' => 'continue',
					'state'  => $state,
				);
			}

			$state['phase'] = Brawnbase_Restore_Run_State::PHASE_CLEANING;

			return array(
				'status' => 'continue',
				'state'  => $state,
			);
		}

		$switched = Brawnbase_Restore_Switch::run( $state, self::kept_rules( $state ) );

		if ( 'waiting' === $switched['status'] ) {
			return array(
				'status' => 'continue',
				'state'  => $state,
			);
		}

		if ( 'failed' === $switched['status'] ) {
			return array(
				'status'  => 'failed',
				'reason'  => $switched['reason'],
				'message' => $switched['message'],
			);
		}

		$state['phase']   = Brawnbase_Restore_Run_State::PHASE_CLEANING;
		$state['outcome'] = array(
			'status'   => 'done',
			'report'   => $state['import_report'] ?? null,
			'replaced' => $switched['replaced'],
			'files'    => $switched['files'],
			'message'  => $state['is_host_migration']
				? __( 'Host migration completed.', 'brawnbase' )
				: __( 'Full-site restore completed.', 'brawnbase' ),
		);

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Once the site is open again: the old copies dropped and the foreign keys'
	 * own names put back, the kept paths returned and the snapshot kept as a
	 * `-kept-` copy the person deletes,
	 * then the restore's conclusion. Each step may find its work done.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own shape.
	 * @return array{status: 'done'|'failed', message: string, reason?: string|null, report?: array<string, mixed>|null, replaced?: array<string, int>, files?: array<int, array<string, mixed>>}
	 */
	private static function advance_cleaning( array $state ): array {
		Brawnbase_Restore_Staged_Tables::drop_old();
		Brawnbase_Restore_Staged_Tables::restore_constraint_names();

		$journal = Brawnbase_Restore_Swap::journal();

		if ( null !== $journal && Brawnbase_Restore_Swap::STATE_SWAPPED === $journal['state'] && ! is_wp_error( Brawnbase_Restore_Swap::filesystem() ) ) {
			Brawnbase_Restore_Unpacker::after_switch( $journal );
		}

		$outcome = is_array( $state['outcome'] ?? null ) ? $state['outcome'] : array();

		// A switch the recovery finished records no outcome of its own.
		if ( array() === $outcome ) {
			$record  = get_option( Brawnbase_Restore_Switch::RECORD_OPTION );
			$outcome = array(
				'status'   => 'done',
				'report'   => $state['import_report'] ?? null,
				'replaced' => is_array( $record['result']['replaced'] ?? null ) ? $record['result']['replaced'] : array(),
				'files'    => is_array( $record['result']['files'] ?? null ) ? $record['result']['files'] : array(),
				'message'  => ! empty( $state['is_host_migration'] )
					? __( 'Host migration completed.', 'brawnbase' )
					: __( 'Full-site restore completed.', 'brawnbase' ),
			);
		}

		// A switch the recovery put back records no words of its own.
		$words = Brawnbase_Restore_Switch::outcome_words( $outcome );

		if ( null !== $words ) {
			$outcome['message'] = $words;
		}

		return array(
			'status'   => 'failed' === ( $outcome['status'] ?? null ) ? 'failed' : 'done',
			'reason'   => is_string( $outcome['reason'] ?? null ) ? $outcome['reason'] : null,
			'message'  => is_string( $outcome['message'] ?? null ) ? $outcome['message'] : __( 'Full-site restore completed.', 'brawnbase' ),
			'report'   => is_array( $outcome['report'] ?? null ) ? $outcome['report'] : null,
			'replaced' => is_array( $outcome['replaced'] ?? null ) ? $outcome['replaced'] : array(),
			'files'    => is_array( $outcome['files'] ?? null ) ? $outcome['files'] : array(),
		);
	}

	/**
	 * This site's installed plugins, as `folder/main-file.php` by folder, for
	 * each folder the keep map names (d9).
	 *
	 * @return array<string, string>
	 */
	private static function installed_plugin_files(): array {
		$named = array();

		foreach ( Brawnbase_Restore_Keep_Map::groups() as $group ) {
			$named = array_merge( $named, $group['plugin_folders'] );
		}

		return array_intersect_key( Brawnbase_Restore_Activity_Keeper::installed_plugin_files(), array_flip( $named ) );
	}

	/**
	 * Each plugin's version as its main file's header says, read from
	 * `$plugins_dir`; a plugin whose file is missing there is left out.
	 *
	 * @param string                $plugins_dir A plugins folder.
	 * @param array<string, string> $files       {@see self::installed_plugin_files()}.
	 * @return array<string, string>
	 */
	private static function plugin_versions_in( string $plugins_dir, array $files ): array {
		$versions = array();

		foreach ( $files as $folder => $file ) {
			$path = trailingslashit( $plugins_dir ) . $file;

			if ( ! is_file( $path ) ) {
				continue;
			}

			$versions[ $folder ] = (string) get_plugin_data( $path, false, false )['Version'];
		}

		return $versions;
	}

	/**
	 * The backup's plugin versions, from the unpacked files before they are
	 * swapped in, or null when the plugins folder is not inside `wp-content`
	 * (a custom `WP_PLUGIN_DIR`), where the backup's copy is not where the
	 * plugins are read from.
	 *
	 * @param string                $staging The unpacked `wp-content`.
	 * @param array<string, string> $files   {@see self::installed_plugin_files()}.
	 * @return array<string, string>|null
	 */
	private static function staged_plugin_versions( string $staging, array $files ): ?array {
		$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$plugins = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

		if ( ! str_starts_with( $plugins, $content ) ) {
			return null;
		}

		return self::plugin_versions_in( trailingslashit( $staging ) . substr( $plugins, strlen( $content ) ), $files );
	}

	/**
	 * Filterable per-tick time budget, floored at 1 second.
	 */
	private static function tick_time_budget_seconds(): int {
		/**
		 * Filters how long one full-site-restore WP-Cron tick may run before
		 * persisting its progress and yielding back, in seconds.
		 *
		 * @param int $seconds Default 20.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_tick_time_budget_seconds', self::DEFAULT_TICK_TIME_BUDGET_SECONDS ) );
	}
}
