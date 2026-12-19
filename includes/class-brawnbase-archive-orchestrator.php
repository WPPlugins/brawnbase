<?php
/**
 * The full-site archiver's WP-Cron tick — ties the walker, database dumper
 * and uploader together into one resumable state machine.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One call to {@see self::run_tick()} per WP-Cron tick (Phase 12 session
 * `12.5b`, registered by {@see Brawnbase_Archive_Cron}). Every tick does two
 * things, then advances whichever phase of the current run's capture is
 * still in progress — the second half only if the site owner has anything
 * enabled to capture AND a run exists to contribute to:
 *
 * 1. **Checks in** ({@see Brawnbase_Check_In}, `plans/phase_105.md`
 *    `105.9ci`) when the cloud's interval says it is due, when the capture
 *    preference changed, when a settings push is due, and on every tick the
 *    cloud's request or a click owed one. One call reports
 *    the capture preference, which {@see \Modules\SiteBackup\Services\SiteBackupRunCloser}
 *    (session `12.5`, cloud-side) uses to keep a run open long enough for the
 *    very first full-site artifact to attach, and answers the run status
 *    and the settings; until `105.9ci` each was its own call on every tick,
 *    whatever was pending. A tick that is not
 *    due works from the last answer: it skips only the call.
 * 2. **Reconciles local state against the cloud's own idea of which run is
 *    `running`** (the check-in's `run` part) — WHENEVER local state exists,
 *    even if every capture component is currently disabled. Local state
 *    tracks work for THE currently-running remote run; the moment that stops
 *    being true — a different run started, or the tracked one is no longer
 *    `running` at all (finished, failed, or closed by
 *    `run_await_capture_seconds` elapsing without us) — local state and any
 *    partially-built local files for it are abandoned outright, never
 *    carried forward onto a run they no longer belong to. **This
 *    reconciliation is deliberately NOT gated behind "capture is currently
 *    enabled"** (`/code-review high` finding, session `12.5b`): a site owner
 *    who disables every component mid-capture must not leave an orphaned
 *    local zip/dump sitting on disk forever with nothing left to notice the
 *    run it belonged to has since finished.
 *
 * **A capture already under way carries on from the last answer; a new one
 * starts only on a fresh one.** A run the cloud opens drives this site at
 * once, and the driven tick checks in, so a new run never waits for the
 * interval; starting one from an answer minutes old could capture for a run
 * the cloud has since closed.
 *
 * **Phase order is fixed and sequential, never interleaved within a tick:**
 * walk `wp-content` → upload the resulting zip → dump the database → upload
 * the dump → done. A tick advances exactly one phase as far as its own
 * `$deadline` allows; the NEXT tick picks up wherever this one stopped,
 * whether mid-phase or at a phase boundary. Uploading the files artifact
 * begins the moment the walk finishes — not held back until the database
 * dump is also ready — which is what session `12.5`'s own note means by
 * "call `initiate()` as soon as the walk begins [uploading]": each artifact
 * starts its own upload as soon as IT is ready, not once both are.
 *
 * **The database phases are skipped entirely when `capture_components['database']`
 * is off** (`/code-review high` finding, session `12.5b` — three independent
 * review passes caught that this toggle previously had no effect at all,
 * unlike its `plugins`/`themes`/`uploads` siblings, which
 * {@see Brawnbase_Archive_Walker::is_top_level_disabled_component()} already
 * honoured). The check is re-evaluated every tick a database phase would
 * otherwise run, not only at the files→database transition, so disabling it
 * mid-dump is honoured on the very next tick rather than only for a run that
 * has not reached that phase yet.
 */
final class Brawnbase_Archive_Orchestrator {

	use Brawnbase_Archive_Log;

	/**
	 * How long one tick may run before persisting state and yielding back to
	 * WP-Cron — well under a typical shared host's `max_execution_time`
	 * (`docs/adr/0022`'s own "a backup plugin that takes down a shared host
	 * is the category's worst failure mode"), and filterable for a host
	 * known to allow more.
	 */
	private const DEFAULT_TICK_TIME_BUDGET_SECONDS = 20;

	/**
	 * The option that holds the tick's lock (`105.9q`).
	 */
	public const LOCK_OPTION = 'brawnbase_archive_tick_lock';

	/**
	 * Held while a settings push that failed in a way that may pass has been
	 * retried recently (`plans/phase_105.md` `105.9ci`).
	 */
	public const PUSH_RETRY_TRANSIENT = 'brawnbase_settings_push_retry';

	/**
	 * Why a run's upload stopped when WordPress refused the storage address it
	 * was handed (`plans/phase_112.md` `112.1h`): sent as the abandon's reason
	 * (the cloud's `AbandonArchiveUploadRequest`) and, when the files upload
	 * was refused, as the database part's failure (`ArtifactFailureCode`). A
	 * refused upload abandons its session, so the cloud's run closes now; its
	 * files go, and the run is marked finished, so it is never walked again.
	 */
	private const ABANDON_REASON_URL_REFUSED = 'upload_url_refused';

	/**
	 * Why a run captured nothing when WordPress gives the uploads folder as
	 * remote storage (`plans/phase_112.md` `112.5b`): sent as the database
	 * part's failure (`ArtifactFailureCode`), so the owner reads the cause in
	 * the cloud's words instead of a run that never arrived. A backup is
	 * prepared only in the plugin's folder in uploads on this server
	 * (`Brawnbase_Scratch_Directory`), and a database dump never goes to
	 * remote storage.
	 */
	private const FAILURE_UPLOADS_NOT_LOCAL = 'uploads_not_local';

	/**
	 * The single entry point for a tick: {@see Brawnbase_Archive_Cron}'s
	 * WP-Cron hook, the Back up now click and the cloud's drive request
	 * ({@see Brawnbase_Work_Runner}).
	 *
	 * **One tick at a time (`plans/phase_105.md` `105.9q`).** Until three
	 * things could start a tick, WP-Cron's own spawn lock kept them apart in
	 * practice. Now a click, the cloud and a visitor's WP-Cron can arrive
	 * together, and two ticks would walk into one zip and upload one part
	 * twice. A tick that finds the lock held does nothing: the holder is
	 * already advancing the same run. A check-in the cloud's request owed
	 * stays owed for the next tick ({@see Brawnbase_Check_In::owe()}).
	 */
	public static function run_tick(): void {
		require_once __DIR__ . '/class-brawnbase-tick-lock.php';

		$token = Brawnbase_Tick_Lock::acquire( self::LOCK_OPTION );

		if ( null === $token ) {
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
		// `plans/phase_112.md` `112.6`: what clean-file restore left on a
		// site updated from 1.3.1 or earlier.
		require_once __DIR__ . '/class-brawnbase-retired-clean-restore.php';
		Brawnbase_Retired_Clean_Restore::forget();

		// Every step below asks the cloud, which answers a site with no
		// connection only with an error, so a disconnected site's tick asked
		// three times and logged three failures every five minutes
		// (`plans/phase_112.md` `112.7g`). A run in progress keeps its state
		// for the connection to come back to, unless an administrator
		// disconnected the site from it (`105.10` R3, `/code-review high` of
		// `105.9dm`): its files and state go, since no account is left to
		// send them to, and until they go the run keeps the staging folder,
		// and so the name the departed account could know, which this
		// tick's end then draws anew ({@see self::run_tick()}). Its uploads
		// are left to the cloud's sweep, as an abandoned run's are when the
		// cloud cannot be told. The disconnect's mark stays until a
		// connection made since it: a tick that read the connection before
		// the disconnect may store a run after it, and that run is dropped
		// too.
		require_once __DIR__ . '/class-brawnbase-archive-run-state.php';
		require_once __DIR__ . '/class-brawnbase-archive-local-paths.php';

		$connection = Store::get();

		if ( null === $connection ) {
			$departed = Brawnbase_Archive_Run_State::departed();

			if ( null !== $departed ) {
				Brawnbase_Archive_Local_Paths::purge( $departed['site_backup_id'] );
				Brawnbase_Archive_Run_State::clear();
			}

			return;
		}

		Brawnbase_Archive_Run_State::forget_departed( $connection['connected_at'] );

		// `plans/phase_112.md` `112.9` (`docs/adr/0127` d2): a site the cloud
		// says runs somewhere it is not connected at backs up, syncs and
		// reports nothing until an administrator answers.
		if ( Brawnbase_Address_Pause::is_paused() ) {
			return;
		}

		// The check-in runs FIRST, before anything reads a capture component
		// or an exclusion rule. Those are cloud-authoritative as of
		// `docs/adr/0024` decision 3, and its answer carries the settings
		// document when it changed, so a tick that archived first would spend
		// a whole cycle acting on the last tick's configuration. A failure is
		// logged and leaves the mirror as it was, which the archiver keeps
		// working from (`Brawnbase_Settings_Sync`'s graceful degradation).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-check-in.php';

		$check_in = Brawnbase_Check_In::run();

		// A settings push (a changed site-owned value or local observation)
		// is composed against the document's version, and one older than the
		// cloud's is refused as a conflict the settings screen then shows
		// (`docs/adr/0024` decision 4). Until `105.9ci` every tick pulled
		// before it pushed; now a push goes only after a check-in this tick,
		// one made for it if none was due: at once for a new payload, at most
		// every five minutes for one whose last attempt may pass when sent
		// again, and never for one the cloud refused on its merits, which
		// waits for the next check-in due anyway.
		if ( ! is_wp_error( $check_in ) ) {
			$push = Brawnbase_Settings_Sync::pending_push();

			// Not when this tick's check-in found one under way: it has
			// waited once already, and the next tick checks in.
			if ( null !== $push && ! $check_in['made'] && ! isset( $check_in['busy'] ) && ( 'new' === $push || ( 'retry' === $push && Brawnbase_Check_In::once_per_active_interval( self::PUSH_RETRY_TRANSIENT ) ) ) ) {
				$forced = Brawnbase_Check_In::run( true );

				if ( is_wp_error( $forced ) ) {
					// The answer this tick holds stands, and the capture
					// carries on from it; the push waits, paced as that
					// check-in's failure.
					self::log_archive_error( 'check_in', $forced );
					Brawnbase_Settings_Sync::defer_push( $forced );
				} else {
					$check_in = $forced;
				}
			}

			if ( null !== $push && $check_in['made'] ) {
				Brawnbase_Settings_Sync::push();
			}
		}

		if ( is_wp_error( $check_in ) ) {
			self::log_archive_error( 'check_in', $check_in );
		}

		$capture_enabled = self::any_capture_component_enabled();

		self::report_inventory_if_changed();

		$state = Brawnbase_Archive_Run_State::get();

		// Nothing local to reconcile and nothing new to start.
		if ( ! $capture_enabled && null === $state ) {
			return;
		}

		// No answer to reconcile against: a failed call, or a credential
		// without the backup scope, whose check-in leaves the run out. Local
		// state stays for the next tick, as a failed status read left it.
		if ( is_wp_error( $check_in ) || null === $check_in['run'] ) {
			return;
		}

		$run = $check_in['run'];

		$running_id = self::find_running_backup_id( $run, null !== $state ? $state['site_backup_id'] : null );

		if ( null !== $state && $state['site_backup_id'] !== $running_id ) {
			Brawnbase_Archive_Local_Paths::purge( $state['site_backup_id'] );
			Brawnbase_Archive_Run_State::clear();
			$state = null;
		}

		// Phase 27 session `27.1b` — a capture yields to a full-site restore in
		// progress on this site, never the reverse (`docs/adr/0023` §B rule 1). A
		// walk or dump now would read `wp-content` mid-swap or the database
		// mid-import, and every read would still succeed. Anything already
		// captured for this run is abandoned rather than resumed afterwards — it
		// is torn — and the run is remembered so it is never re-walked: the cloud
		// would refuse that archive anyway, since the restore sits inside the
		// run's own window. Needs no network, so it holds while the cloud is down.
		// The cloud learns of the interruption from the restore window this plugin
		// reported, not from here: it discards the upload this left pending, then
		// marks and closes the run. One narrow gap, stated: for the rest of the
		// tick in which the import replaces `wp_options`, the restore's own state
		// reads as absent here — the cloud still refuses what that captures,
		// because the restore's window is open.
		if ( Brawnbase_Restore_Window::capture_must_yield() ) {
			$interrupted_run_id = null !== $state ? $state['site_backup_id'] : $running_id;

			if ( null !== $interrupted_run_id ) {
				Brawnbase_Restore_Window::mark_capture_interrupted( $interrupted_run_id );
			}

			if ( null !== $state ) {
				Brawnbase_Archive_Local_Paths::purge( $state['site_backup_id'] );
				Brawnbase_Archive_Run_State::clear();
			}

			return;
		}

		if ( ! $capture_enabled ) {
			// Disabled: never start or advance new work. Reconciliation above
			// already ran, so state for a run that is no longer `running` was
			// already purged — anything left is a run genuinely still in
			// flight.
			//
			// Phase 27 session `27.5` — ruled: switching capture off IS an
			// instruction to stop, so any upload the plugin was mid-way
			// through reports itself abandoned rather than sitting on a
			// day of the account's allowance for work this site owner has
			// already said not to finish. Best-effort and never blocking
			// (`docs/adr/0015`'s 2026-09-15 Amendment) — a failed report
			// still clears local state; the sweep's TTL is the unconditional
			// backstop either way.
			if ( null !== $state ) {
				self::abandon_in_flight_uploads( $state );
				Brawnbase_Archive_Local_Paths::purge( $state['site_backup_id'] );
				Brawnbase_Archive_Run_State::clear();
			}

			return;
		}

		if ( null === $running_id ) {
			Brawnbase_Restore_Window::forget_interrupted_capture();

			return;
		}

		if ( Brawnbase_Restore_Window::is_capture_interrupted( $running_id ) ) {
			return;
		}

		Brawnbase_Restore_Window::forget_interrupted_capture();

		if ( null === $state ) {
			// Already captured; the run is waiting on the cloud's own work.
			if ( Brawnbase_Archive_Run_State::is_finished( $running_id ) ) {
				return;
			}

			// A new capture only on a fresh answer (the class docblock says why).
			if ( ! $check_in['made'] ) {
				return;
			}

			// `plans/phase_105.md` `105.10` R3: a new name for the staging
			// folder that a run kept from being drawn, before this run's
			// paths are stored. One that a restore tick's lock, or a restore
			// still using the folder, kept from being drawn holds the capture
			// back, rather than stage it under the old name: the tick that
			// frees it draws it as it ends, and the capture starts at a later
			// tick, owed its check-in. A tick is chained once per due redraw,
			// and again by whatever request draws it; a lock or run that
			// stays leaves the capture to WP-Cron's next event and the
			// cloud's drive, never a check-in per spawn. An opcode-cache list
			// alone, which only a web request clears, never holds it back:
			// the redraw goes ahead and the capture stages under the new
			// name, while the list stays in the old folder until a web
			// request drains it (`/code-review high` of `105.9dm`).
			if ( ! Brawnbase_Scratch_Directory::redraw_if_due( self::LOCK_OPTION, true ) ) {
				Brawnbase_Check_In::owe();

				if ( Brawnbase_Scratch_Directory::may_chain_wait() ) {
					require_once __DIR__ . '/class-brawnbase-archive-cron.php';
					require_once __DIR__ . '/class-brawnbase-work-runner.php';

					Brawnbase_Work_Runner::continue_soon( Brawnbase_Archive_Cron::HOOK );
					Brawnbase_Scratch_Directory::mark_waited();
				}

				return;
			}

			$state = Brawnbase_Archive_Run_State::fresh( $running_id, self::should_walk_incrementally( $run ) );
		}

		$deadline = microtime( true ) + self::tick_time_budget_seconds();
		$started  = $state;

		try {
			$state = self::advance_until_deadline( $state, $deadline );
		} catch ( Throwable $e ) {
			// Graceful degradation (`AGENTS.md` § *Core Philosophy*): a
			// filesystem or database failure mid-tick (disk full, a
			// permissions change) must not fatal the wp-cron.php request on
			// every subsequent tick with no backoff — matching
			// `Brawnbase_Cron::run()`'s own posture toward a failed rotation.
			// State is intentionally left as it was before the failed phase's
			// attempt (`advance_until_deadline()` saves only finished phases),
			// so the next tick retries the same unit of work rather than
			// skipping it.
			self::log_archive_message( 'archiver tick failed: ' . $e->getMessage() );

			return;
		}

		if ( null === $state ) {
			Brawnbase_Archive_Run_State::clear();
			Brawnbase_Archive_Run_State::mark_finished( $running_id );

			return;
		}

		Brawnbase_Archive_Run_State::save( $state );

		// `plans/phase_105.md` `105.9dm`: the next tick soon, not at WP-Cron's
		// next five-minute event, whichever request ran this one.
		if ( self::moved( $started, $state, $deadline ) ) {
			require_once __DIR__ . '/class-brawnbase-archive-cron.php';
			require_once __DIR__ . '/class-brawnbase-work-runner.php';

			Brawnbase_Work_Runner::continue_soon( Brawnbase_Archive_Cron::HOOK );
		}
	}

	/**
	 * Whether a tick moved its run, so the next may follow at once
	 * (`plans/phase_105.md` `105.9dm`): it worked until its budget was spent,
	 * and its state changed. Every phase works until the deadline and the
	 * tick carries on into the next phase while it lasts
	 * ({@see self::advance_until_deadline()}), so a tick that ended before
	 * its deadline is waiting: on a cloud call that failed (the uploader
	 * keeps its state for the next tick) or a database read it will try
	 * again (the dumper counts the failure), in the phase it began in or one
	 * it reached. Those keep WP-Cron's five minutes between tries, as `87.2f`
	 * paced them. So does a tick that ended on a failed database read,
	 * however long the read took: one that waited out a lock past the
	 * deadline is a try, and `87.2f`'s tries are a WP-Cron interval apart so
	 * the lock may clear (`/code-review high` on `105.9dm`). So does a failed
	 * database copy's report, which waits for the next tick so a cloud
	 * answering 429 is not asked again at once, however long the tick took.
	 *
	 * @param array<string, mixed> $started  The state the tick began with.
	 * @param array<string, mixed> $state    The state it saved.
	 * @param float                $deadline The tick's `microtime( true )` deadline.
	 */
	private static function moved( array $started, array $state, float $deadline ): bool {
		if ( Brawnbase_Archive_Run_State::PHASE_REPORTING_DATABASE_FAILURE === $state['phase'] || $started === $state ) {
			return false;
		}

		// A read that succeeds sets the dumper's count back to 0, and the
		// table list's is dropped with the state it was kept in, so a count
		// left means the tick ended on the failure.
		$dumper = is_array( $state['dumper'] ?? null ) ? $state['dumper'] : array();

		if ( 0 < (int) ( $dumper['read_failures'] ?? 0 ) || 0 < (int) ( $dumper['table_list_failures'] ?? 0 ) ) {
			return false;
		}

		return microtime( true ) >= $deadline;
	}

	/**
	 * Advances phase after phase until the tick's budget is spent or a phase
	 * stops short of finishing (`plans/phase_105.md` `105.9q`).
	 *
	 * {@see self::advance()} moves one phase and returns. Each tick once ended
	 * there, even when the phase took a second, so a backup of an empty site
	 * needed five ticks five minutes apart: 18 min 41 s on brawnbase.site, with
	 * seconds of work. A phase that returns still in progress has used the
	 * budget or is waiting, and the tick ends as before.
	 *
	 * Each finished phase is saved before the next starts, so a failure in a
	 * later one loses nothing the earlier ones did.
	 *
	 * Only the capture's own phases carry on. Reporting a failed database copy
	 * is a retry of a request the cloud did not take, and waits for the next
	 * tick as it always has (`87.2f`), so a cloud answering 429 is not asked
	 * again at once.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Archive_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array<string, mixed>|null {@see self::advance()}'s own return.
	 */
	private static function advance_until_deadline( array $state, float $deadline ): ?array {
		$phase = $state['phase'];
		$state = self::advance( $state, $deadline );

		while (
			null !== $state
			&& $state['phase'] !== $phase
			&& Brawnbase_Archive_Run_State::PHASE_REPORTING_DATABASE_FAILURE !== $state['phase']
			&& microtime( true ) < $deadline
		) {
			Brawnbase_Archive_Run_State::save( $state );

			$phase = $state['phase'];
			$state = self::advance( $state, $deadline );
		}

		return $state;
	}

	/**
	 * Ends a capture that was under way when the multisite guard began to
	 * apply (`plans/phase_94.md` `94.1`): a network that updated mid-capture.
	 * Its uploads are reported abandoned, so their capacity holds end now,
	 * and its scratch files and state go, as a run the cloud stopped waiting
	 * for does in `run_tick()`. A no-op with no run in progress.
	 */
	public static function discard_run_in_progress(): void {
		$state = Brawnbase_Archive_Run_State::get();

		if ( null === $state ) {
			return;
		}

		self::abandon_in_flight_uploads( $state );
		Brawnbase_Archive_Local_Paths::purge( $state['site_backup_id'] );
		Brawnbase_Archive_Run_State::clear();
	}

	/**
	 * Best-effort, never-blocking report of every upload `$state` still holds
	 * (Phase 27 session `27.5`) — see {@see Brawnbase_Archive_Run_State::in_flight_upload_session_ids()}
	 * for which ids that is and why both upload slots are checked regardless
	 * of the run's current phase. A failure here is logged, never thrown: the
	 * caller is already discarding this state either way, and the cloud's
	 * own TTL sweep reclaims whatever this report did not reach.
	 *
	 * @param array<string, mixed> $state  {@see Brawnbase_Archive_Run_State::get()}'s own shape.
	 * @param string|null          $reason Why, for the owner: {@see self::ABANDON_REASON_URL_REFUSED}, or null to give none.
	 */
	private static function abandon_in_flight_uploads( array $state, ?string $reason = null ): void {
		foreach ( Brawnbase_Archive_Run_State::in_flight_upload_session_ids( $state ) as $upload_session_id ) {
			$result = Brawnbase_Cloud_Client::abandon_archive_upload( $upload_session_id, $reason );

			if ( is_wp_error( $result ) ) {
				self::log_archive_error( 'abandon_archive_upload', $result );
			}
		}
	}

	/**
	 * The current `running` backup's id, if any: the one this site is already
	 * capturing for while the cloud still holds it as running, else the newest.
	 *
	 * **The run in hand is kept (`plans/phase_105.md` `105.9p`).** This once
	 * took the newest running run whatever local work was under way, and
	 * `run_tick()` purges local work for any other run. On brawnbase.site the
	 * hourly sweep started a run inside a manual one, and the manual run's
	 * walked files were thrown away and it stranded for a day. The cloud now
	 * allows one run per site, so two should never be listed; if they are,
	 * the work already done is never what is lost.
	 *
	 * @param array<string, mixed> $run        The check-in's `run` part.
	 * @param string|null          $in_hand_id The run local state is capturing for, if any.
	 */
	private static function find_running_backup_id( array $run, ?string $in_hand_id = null ): ?string {
		$running = array();

		foreach ( (array) ( $run['runningBackupIds'] ?? array() ) as $id ) {
			if ( is_string( $id ) && Brawnbase_Archive_Local_Paths::is_valid_site_backup_id( $id ) ) {
				$running[] = $id;
			}
		}

		if ( null !== $in_hand_id && in_array( $in_hand_id, $running, true ) ) {
			return $in_hand_id;
		}

		return $running[0] ?? null;
	}

	/**
	 * Advances whichever phase `$state['phase']` names by one tick's worth of
	 * work, transitioning to the next phase once the current one reports done.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Archive_Run_State}'s own shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array<string, mixed>|null `null` once both artifacts are confirmed uploaded (or the database phases were skipped) — the caller clears local state entirely on that signal.
	 */
	private static function advance( array $state, float $deadline ): ?array {
		if ( Brawnbase_Archive_Run_State::PHASE_REPORTING_DATABASE_FAILURE !== $state['phase'] && ! Brawnbase_Archive_Local_Paths::is_local() ) {
			return self::refuse_remote_uploads( $state );
		}

		switch ( $state['phase'] ) {
			case Brawnbase_Archive_Run_State::PHASE_WALKING:
				$result = Brawnbase_Archive_Walker::run_tick( $state['site_backup_id'], $state['walker'], $deadline, $state['is_incremental'] );

				if ( $result['done'] ) {
					$state['walker']       = null;
					$state['files_upload'] = Brawnbase_Archive_Uploader::fresh_upload_state(
						Brawnbase_Archive_Local_Paths::zip_path( $state['site_backup_id'] ),
						self::files_contents( $result['contents'] ?? null ),
						$result['inventory'] ?? null,
						null,
						is_string( $result['baseline_digest'] ?? null ) ? $result['baseline_digest'] : null
					);
					$state['phase']        = Brawnbase_Archive_Run_State::PHASE_UPLOADING_FILES;
				} else {
					$state['walker'] = $result['state'];
				}

				return $state;

			case Brawnbase_Archive_Run_State::PHASE_UPLOADING_FILES:
				$baseline_backup_id = $state['is_incremental'] ? Brawnbase_Archive_Baseline::backup_id() : null;

				if ( $state['is_incremental'] && null === $baseline_backup_id && null === ( $state['files_upload']['upload_session_id'] ?? null ) ) {
					// A delta walked before the plugin recorded its baseline's
					// run (an update landed mid-run). Sent naming no run, the
					// cloud refuses it (`ingest_baseline_unnamed`), since it
					// cannot tell which backup the delta was diffed against
					// (`105.9ae`'s close), so it is never sent. A session the
					// older plugin already opened has had its parent chosen;
					// that run finishes as it began.
					self::log_archive_message( "{$state['site_backup_id']}'s incremental walk predates the record of its baseline's run; walking every file again." );

					return self::restart_in_full( $state );
				}

				$result = Brawnbase_Archive_Uploader::run_tick(
					$state['site_backup_id'],
					Brawnbase_Archive_Run_State::KIND_FILES,
					$state['files_upload'],
					$deadline,
					$state['is_incremental'],
					$baseline_backup_id
				);

				if ( ! empty( $result['state']['baseline_refused'] ) ) {
					// The delta was diffed against a baseline the cloud's chain
					// does not end in, so the files it skipped are in no backup
					// (`105.9ae`'s close). The baseline goes, and this same run
					// walks the site again in full: retrying the delta could
					// only be refused again, or, with no baseline to name,
					// chain onto the wrong backup.
					self::log_archive_message( "the cloud refused {$state['site_backup_id']}'s incremental files upload against this site's baseline; walking every file again." );

					return self::restart_in_full( $state );
				}

				$state['files_upload'] = $result['state'];

				if ( $result['failed'] ) {
					// The database would go to the same storage address, so it
					// is reported failed now, with the reason, rather than left
					// for the cloud to call "not received" when its wait ends
					// (`/code-review high` on `112.1h`). Through the report's
					// own phase, so a report that did not reach the cloud is
					// sent again next tick.
					self::abandon_in_flight_uploads( $state, self::ABANDON_REASON_URL_REFUSED );

					if ( ! self::database_capture_enabled() ) {
						Brawnbase_Archive_Local_Paths::purge( (string) $state['site_backup_id'] );

						return null;
					}

					$state['files_upload']     = null;
					$state['database_failure'] = array(
						'reason' => self::ABANDON_REASON_URL_REFUSED,
						'table'  => null,
					);
					$state['phase']            = Brawnbase_Archive_Run_State::PHASE_REPORTING_DATABASE_FAILURE;

					return self::report_database_failure( $state );
				}

				if ( $result['done'] ) {
					// The persisted baseline advances ONLY once the files
					// upload this walk fed is CONFIRMED complete (Phase 12
					// session 12.7) — never at the walk's own finish, which
					// says nothing about whether the resulting zip ever
					// reached the cloud. `Brawnbase_Archive_Baseline::commit()`
					// clears the baseline if the scratch file never
					// materialised or will not copy, so the next walk is full
					// rather than a diff against an older run's manifest.
					Brawnbase_Archive_Baseline::commit(
						Brawnbase_Archive_Local_Paths::next_baseline_manifest_path( $state['site_backup_id'] ),
						! $state['is_incremental'],
						$state['site_backup_id']
					);

					$state['phase'] = Brawnbase_Archive_Run_State::PHASE_DUMPING_DATABASE;
				}

				return $state;

			case Brawnbase_Archive_Run_State::PHASE_DUMPING_DATABASE:
				if ( ! self::database_capture_enabled() ) {
					Brawnbase_Archive_Local_Paths::purge( $state['site_backup_id'] );

					return null;
				}

				$result = Brawnbase_Database_Dumper::run_tick( $state['site_backup_id'], $state['dumper'], $deadline );

				if ( null !== $result['failure'] ) {
					// The dumper retried and gave up (`plans/phase_87.md`
					// `87.2f`). The run's database part is reported failed,
					// with the reason, rather than left for the cloud to close
					// the run without it at the end of its wait.
					$state['dumper']           = null;
					$state['database_failure'] = $result['failure'];
					$state['phase']            = Brawnbase_Archive_Run_State::PHASE_REPORTING_DATABASE_FAILURE;

					return self::report_database_failure( $state );
				}

				if ( $result['done'] ) {
					$state['dumper']          = null;
					$state['database_upload'] = Brawnbase_Archive_Uploader::fresh_upload_state(
						Brawnbase_Archive_Local_Paths::database_dump_path( $state['site_backup_id'] ),
						$result['contents'] ?? null,
						null,
						$result['table_index'] ?? null
					);
					$state['phase']           = Brawnbase_Archive_Run_State::PHASE_UPLOADING_DATABASE;
				} else {
					$state['dumper'] = $result['state'];
				}

				return $state;

			case Brawnbase_Archive_Run_State::PHASE_UPLOADING_DATABASE:
				if ( ! self::database_capture_enabled() ) {
					Brawnbase_Archive_Local_Paths::purge( $state['site_backup_id'] );

					return null;
				}

				// An older build's plain SQL would be stored under the cloud's
				// `.sql.gz` name and type. Dump it again, as gzip.
				if ( ! str_ends_with( (string) ( $state['database_upload']['local_path'] ?? '' ), '.sql.gz' ) ) {
					// Its upload will never finish, so the cloud is told now
					// rather than holding the run open until the session
					// expires (`/code-review high` on `plans/phase_87.md`
					// `87.2f`). Best-effort, as every abandon is.
					$legacy_upload_session = $state['database_upload']['upload_session_id'] ?? null;

					if ( is_string( $legacy_upload_session ) && '' !== $legacy_upload_session ) {
						$abandoned = Brawnbase_Cloud_Client::abandon_archive_upload( $legacy_upload_session );

						if ( is_wp_error( $abandoned ) ) {
							self::log_archive_error( 'abandon_archive_upload', $abandoned );
						}
					}

					$legacy = Brawnbase_Archive_Local_Paths::legacy_database_dump_path( $state['site_backup_id'] );

					if ( file_exists( $legacy ) ) {
						wp_delete_file( $legacy );
					}

					$state['dumper']          = null;
					$state['database_upload'] = null;
					$state['phase']           = Brawnbase_Archive_Run_State::PHASE_DUMPING_DATABASE;

					return $state;
				}

				$result = Brawnbase_Archive_Uploader::run_tick(
					$state['site_backup_id'],
					Brawnbase_Archive_Run_State::KIND_DATABASE,
					$state['database_upload'],
					$deadline
				);

				$state['database_upload'] = $result['state'];

				if ( $result['failed'] ) {
					self::abandon_in_flight_uploads( $state, self::ABANDON_REASON_URL_REFUSED );
					Brawnbase_Archive_Local_Paths::purge( (string) $state['site_backup_id'] );

					return null;
				}

				if ( $result['done'] ) {
					Brawnbase_Archive_Local_Paths::purge( $state['site_backup_id'] );

					return null;
				}

				return $state;

			case Brawnbase_Archive_Run_State::PHASE_REPORTING_DATABASE_FAILURE:
				return self::report_database_failure( $state );

			default:
				return null;
		}
	}


	/**
	 * Ends a run whose working folder is remote storage, in any capture
	 * phase: the default under uploads on a site whose uploads are remote, or
	 * an uploads folder made remote mid-run (`plans/phase_112.md` `112.5b`).
	 * Nothing more is written, an upload in flight is abandoned, and the
	 * cloud is told why through the database failure's own report, which
	 * settles both full-site parts for this reason (`ArtifactFailureCode`), so
	 * the run closes now. A report that did not reach the cloud is sent again
	 * next tick, and the run is never walked again.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Archive_Run_State}'s own shape.
	 * @return array<string, mixed>|null The state to keep for a retry, or `null` once it is done with.
	 */
	private static function refuse_remote_uploads( array $state ): ?array {
		self::log_archive_message( 'not captured: the working folder is not on this server' );
		self::abandon_in_flight_uploads( $state );

		$state['walker']           = null;
		$state['dumper']           = null;
		$state['files_upload']     = null;
		$state['database_upload']  = null;
		$state['database_failure'] = array(
			'reason' => self::FAILURE_UPLOADS_NOT_LOCAL,
			'table'  => null,
		);
		$state['phase']            = Brawnbase_Archive_Run_State::PHASE_REPORTING_DATABASE_FAILURE;

		return self::report_database_failure( $state );
	}

	/**
	 * Tells the cloud this run's database copy failed, then drops the run's
	 * local state. Only the cloud's own answers about this report are final
	 * (the run is unknown, has closed, or the report is malformed); any other
	 * failure keeps the state and is sent again next tick, a credential
	 * mid-rotation included. Either way the cloud does not show the run as
	 * complete: a run that hears nothing records its database as never
	 * received when its wait ends.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Archive_Run_State}'s own shape, holding `database_failure`.
	 * @return array<string, mixed>|null The state to keep for a retry, or `null` once it is done with.
	 */
	private static function report_database_failure( array $state ): ?array {
		$failure = is_array( $state['database_failure'] ?? null ) ? $state['database_failure'] : array();
		$reason  = is_string( $failure['reason'] ?? null ) ? $failure['reason'] : '';
		$table   = is_string( $failure['table'] ?? null ) ? $failure['table'] : null;

		if ( '' !== $reason ) {
			$result = Brawnbase_Cloud_Client::report_database_capture_failure( (string) $state['site_backup_id'], $reason, $table );

			if ( is_wp_error( $result ) ) {
				self::log_archive_error( 'report_database_capture_failure', $result );

				if ( self::worth_retrying( $result ) ) {
					return $state;
				}
			}
		}

		Brawnbase_Archive_Local_Paths::purge( (string) $state['site_backup_id'] );

		return null;
	}

	/**
	 * Whether a failed report may succeed if sent again. A 404 (no such run
	 * for this site), 409 (the run is no longer accepting parts) or 422 (a
	 * report it cannot read) is the cloud's answer about this report, and
	 * resending gets the same one. Anything else — no connection, a server
	 * error, a rate limit, a 401 or 403 while the credential rotates, or the
	 * address pause (held here, or a 409 `site_address_changed`, which is
	 * about the site, not the report) — may clear, and resending is bounded:
	 * the run closes, and reconciliation drops the state.
	 *
	 * @param WP_Error $error The failed request.
	 */
	private static function worth_retrying( WP_Error $error ): bool {
		// A call held by the address pause, or refused as a call from another
		// address (`112.9`), says nothing about this report: it may pass
		// unchanged once an administrator answers.
		if ( Brawnbase_Address_Pause::is_held( $error ) ) {
			return true;
		}

		$data   = $error->get_error_data();
		$status = is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : null;

		return ! in_array( $status, array( 404, 409, 422 ), true );
	}

	/**
	 * What the files archive holds, as the cloud records it with the upload
	 * (`plans/phase_105.md` `105.9g`): the walk's own tally, plus whether the
	 * database will follow. The database answer is the switch as this run
	 * reaches it, so a database copy that does arrive always wins over it on
	 * the cloud's side; it only says why one never came.
	 *
	 * @param mixed $walked The walker's `contents`, or `null` when it kept no record.
	 * @return array<string, mixed>|null
	 */
	private static function files_contents( $walked ): ?array {
		if ( ! is_array( $walked ) ) {
			return null;
		}

		return $walked + array(
			'database' => self::database_capture_enabled() ? Brawnbase_Archive_Walker::PART_INCLUDED : Brawnbase_Archive_Walker::PART_SWITCHED_OFF,
		);
	}

	/**
	 * Whether `brawnbase_capture_components` has at least one component
	 * enabled — the exact question `POST api/site-backup/capture-preference`
	 * asks, per {@see \Modules\SiteBackup\Http\Requests\ReportCapturePreferenceRequest}'s
	 * own docblock.
	 */
	private static function any_capture_component_enabled(): bool {
		return in_array( true, Brawnbase_Settings_Page::capture_components_option(), true );
	}

	/**
	 * Whether the `database` capture-component toggle specifically is on.
	 */
	private static function database_capture_enabled(): bool {
		return ! empty( Brawnbase_Settings_Page::capture_components_option()['database'] );
	}

	/**
	 * Drops the baseline and starts `$state`'s run again as a full walk: the
	 * one safe answer to a delta the cloud cannot chain (`105.9ae`'s close).
	 * The run keeps its `started_at`, so its progress card goes on counting
	 * from when the run began.
	 *
	 * @param array<string, mixed> $state The run being restarted.
	 * @return array<string, mixed>
	 */
	private static function restart_in_full( array $state ): array {
		Brawnbase_Archive_Baseline::clear();

		$restarted = Brawnbase_Archive_Run_State::fresh( $state['site_backup_id'], false );

		if ( is_int( $state['started_at'] ?? null ) ) {
			$restarted['started_at'] = $state['started_at'];
		}

		return $restarted;
	}

	/**
	 * Whether a FRESH walk about to start should diff against
	 * {@see Brawnbase_Archive_Baseline} rather than capture every file
	 * (Phase 12 session 12.7) — decided once, from the SAME check-in answer
	 * this tick already holds (no extra round trip), and never
	 * re-decided mid-walk (`Brawnbase_Archive_Run_State::fresh()`'s own
	 * `$is_incremental` parameter is set exactly once, here).
	 *
	 * **Entitlement is advisory here; the baseline is not.**
	 * `ArchiveIngest::initiate()` re-checks `canWedge('incremental')` itself,
	 * server-side, so a wrong entitlement answer costs at most a larger
	 * upload or a refused delta. Which baseline a delta is diffed against is
	 * what makes it safe: a delta skips every file its baseline lists
	 * unchanged, so a baseline from a run the cloud's chain does not end in
	 * leaves those files in no backup, and a restore deletes them
	 * (`105.9ae`'s close). This diffs only against the chain head's run, and
	 * the cloud refuses a delta naming any other.
	 *
	 * @param array<string, mixed> $run The check-in's `run` part.
	 */
	private static function should_walk_incrementally( array $run ): bool {
		$capabilities = is_array( $run['fullSiteCaptureCapabilities'] ?? null ) ? $run['fullSiteCaptureCapabilities'] : array();

		if ( empty( $capabilities['incremental'] ) ) {
			return false;
		}

		$interval_days = is_numeric( $capabilities['fullBaselineIntervalDays'] ?? null ) ? (int) $capabilities['fullBaselineIntervalDays'] : 7;

		if ( Brawnbase_Archive_Baseline::due_for_full_baseline( $interval_days ) ) {
			return false;
		}

		// `105.9ae`'s close: diff only against the run the cloud's chain ends
		// in. A baseline from any other run, or one that never recorded its
		// run, lists files the chain may not hold, and a delta would skip
		// them for good; it goes, and this walk captures every file. A cloud
		// from before this names no head, and the walk diffs as it always has.
		if ( array_key_exists( 'chainHeadBackupId', $capabilities ) ) {
			$head = is_string( $capabilities['chainHeadBackupId'] ) ? $capabilities['chainHeadBackupId'] : null;

			$baseline = Brawnbase_Archive_Baseline::backup_id();

			// Ids compare case-insensitively, as `ArchiveIngest` compares them.
			if ( null === $head || null === $baseline || strtolower( $baseline ) !== strtolower( $head ) ) {
				Brawnbase_Archive_Baseline::clear();

				return false;
			}
		}

		return true;
	}

	/**
	 * Filterable per-tick time budget, floored at 1 second.
	 */
	private static function tick_time_budget_seconds(): int {
		/**
		 * Filters how long one full-site-archiver WP-Cron tick may run before
		 * persisting its progress and yielding back, in seconds.
		 *
		 * @param int $seconds Default 20.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_archive_tick_time_budget_seconds', self::DEFAULT_TICK_TIME_BUDGET_SECONDS ) );
	}

	/**
	 * Reports this site's component inventory to the cloud's security scan, but
	 * only when it has actually changed (Phase 12 session `12.8b`).
	 *
	 * **Change-gated rather than sent every tick, and that is not merely an
	 * optimisation.** This cron runs every few minutes while a real site's
	 * plugin set changes a handful of times a month, and the cloud rate-limits
	 * this route more tightly than its siblings precisely because each accepted
	 * report enrols fetches against a third-party feed
	 * (`docs/adr/0025` § Consequences). Sending an identical payload hundreds of
	 * times a day would burn that budget and, once exhausted, would block the
	 * ONE report that actually carried a change.
	 *
	 * The gate is a hash of the payload, so an install, an update, a
	 * deactivation-and-delete and a version bump all report immediately, while a
	 * steady state costs nothing at all.
	 *
	 * **The hash is only stored once the cloud has accepted the report.** Storing
	 * it before would mean a failed request — a network blip, an expired
	 * credential — permanently suppressed the retry, leaving the cloud scanning
	 * a stale component set with nothing anywhere indicating why.
	 *
	 * Failures are silent: a site
	 * whose credential predates the `scan:access` scope simply has scanning
	 * unavailable, which is not a backup failure and must not read as one.
	 */
	private static function report_inventory_if_changed(): void {
		// A site that never connected sends nothing anywhere, WordPress.org's
		// checksums request included: Guideline 7, "plugins may not contact
		// external servers without explicit and authorized consent". As
		// `Brawnbase_Signed_Request_Verifier::verify()` refuses, it also reads
		// no plugin headers for a report that has nowhere to go.
		if ( null === Store::get() ) {
			return;
		}

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-component-resolver.php';

		$components = Brawnbase_Archive_Component_Resolver::inventory();

		if ( array() === $components ) {
			return;
		}

		// Phase 13 session `13.1` — piggybacks on this SAME report rather than
		// its own timer or route, exactly like the components list itself:
		// core integrity changes about as often as the plugin/theme set does
		// (a core update). `refresh()` asks WordPress.org at most once a day
		// and keeps its result as pending until the cloud has it, so a failed
		// delivery is sent again on the next tick from that copy
		// (`plans/phase_112.md` `112.7`).
		//
		// Loaded ABOVE the check, never inside it: this plugin has no autoloader,
		// and `should_check()` is itself a call on this class. The require used to
		// sit one line below that call, so it threw "Class not found" and killed
		// every archive tick (found by Phase 27 `27.1b`'s Playground smoke test;
		// guarded by `LazyRequireOrderTest`).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-core-integrity-checker.php';

		if ( Brawnbase_Core_Integrity_Checker::should_check() ) {
			Brawnbase_Core_Integrity_Checker::refresh();
		}

		$core_integrity = Brawnbase_Core_Integrity_Checker::pending();

		$fingerprint = md5( (string) wp_json_encode( $components ) );

		// A pending core-integrity result is sent even when the plugin/theme
		// inventory itself is unchanged.
		if ( get_option( 'brawnbase_scan_inventory_fingerprint' ) === $fingerprint && null === $core_integrity ) {
			return;
		}

		$result = Brawnbase_Cloud_Client::report_inventory( $components, $core_integrity );

		if ( is_wp_error( $result ) ) {
			self::log_archive_error( 'report_inventory', $result );

			// A forbidden response means this site's credential predates the
			// scan-access scope (`docs/adr/0025` decision 7) — a PERMANENT
			// condition for that credential, not a transient failure. Recording the
			// fingerprint anyway stops the plugin re-parsing every plugin
			// header and re-POSTing on every cron tick forever for a request
			// that cannot succeed. It still retries the moment the inventory
			// genuinely changes, and the disconnect handler clears the marker
			// so a reconnect (which is what actually grants the scope) reports
			// immediately. Any OTHER error is left un-fingerprinted so it
			// retries on the next tick. Found by `/code-review high` on session
			// `12.8b`'s own diff.
			$data = $result->get_error_data();

			if ( ! is_array( $data ) || 403 !== ( $data['status'] ?? null ) ) {
				return;
			}
		}

		update_option( 'brawnbase_scan_inventory_fingerprint', $fingerprint, false );

		// Reached only on success or a permanent (403) refusal — matching
		// exactly when the fingerprint above is allowed to move. The pending
		// result is now either delivered or permanently undeliverable for this
		// credential.
		if ( null !== $core_integrity ) {
			Brawnbase_Core_Integrity_Checker::delivered();
		}
	}
}
