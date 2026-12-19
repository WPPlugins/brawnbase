<?php
/**
 * Persists the full-site archiver's resumable state between WP-Cron ticks.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One `wp_options` row, autoload = no (this state is only ever read from a
 * `wp-cron.php` request, never a normal page load — the same "admin/cron-only"
 * posture `docs/adr/0010` establishes for the credential connection).
 *
 * **Every value stored here is a CURSOR, never accumulated content.** The
 * walker's pending-file list, the archive bytes, and the manifest all live on
 * local disk (`Brawnbase_Archive_Local_Paths`) — this option only remembers
 * WHERE each cursor currently is, which is what keeps its size roughly
 * constant regardless of how large the site being captured is. A design that
 * grew this option with every file walked would eventually blow WP's own
 * `options` table row-size comfort zone on a large agency site.
 *
 * @phpstan-type WalkerState array{
 *     dir_queue: list<string>,
 *     current_dir: string|null,
 *     pending_entries: list<string>,
 *     zip_path: string,
 *     manifest_path: string,
 *     next_baseline_path?: string,
 *     zip?: array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int},
 *     manifest_bytes?: int,
 *     next_baseline_bytes?: int,
 * }
 * @phpstan-type UploadState array{
 *     local_path: string,
 *     size_bytes: int,
 *     checksum: string,
 *     upload_session_id: string|null,
 *     artifact_id: string|null,
 *     part_count: int|null,
 *     part_size_bytes: int|null,
 *     next_part_number: int,
 *     done: bool,
 * }
 * @phpstan-type DumperState array{
 *     tables_remaining: list<string>,
 *     current_table: string|null,
 *     current_table_pk: string|null,
 *     current_cursor: int|string|null,
 *     current_row_bytes?: string,
 *     current_columns?: list<string>,
 *     current_probe?: int,
 *     dump_path: string,
 * }
 * @phpstan-type ArchiveRunState array{
 *     site_backup_id: string,
 *     phase: string,
 *     is_incremental: bool,
 *     walker: WalkerState|null,
 *     files_upload: UploadState|null,
 *     dumper: DumperState|null,
 *     database_upload: UploadState|null,
 *     started_at: int,
 * }
 */
final class Brawnbase_Archive_Run_State {

	public const OPTION_KEY = 'brawnbase_archive_run_state';

	/**
	 * {@see self::mark_finished()}'s one remembered run id.
	 */
	private const FINISHED_OPTION_KEY = 'brawnbase_archive_finished_run_id';

	/**
	 * {@see self::mark_departed()}'s mark: when an administrator last
	 * disconnected the site, until a connection made since then.
	 */
	public const DEPARTED_OPTION_KEY = 'brawnbase_archive_departed_at';

	/**
	 * The walker has not started (or has just been reset for a new run).
	 */
	public const PHASE_WALKING = 'walking';

	public const PHASE_UPLOADING_FILES = 'uploading_files';

	public const PHASE_DUMPING_DATABASE = 'dumping_database';

	public const PHASE_UPLOADING_DATABASE = 'uploading_database';

	/**
	 * The dump gave up after retrying a failed read, and the failure, saved
	 * under `database_failure`, has not reached the cloud yet
	 * (`plans/phase_87.md` `87.2f`).
	 */
	public const PHASE_REPORTING_DATABASE_FAILURE = 'reporting_database_failure';

	// There is deliberately no `PHASE_DONE` constant. Once both artifacts are
	// confirmed uploaded (or the database phases are skipped —
	// {@see Brawnbase_Archive_Orchestrator::advance()}), this option is
	// deleted outright ({@see self::clear()}) rather than ever being saved
	// with a terminal phase value — "done" is represented by the ABSENCE of a
	// row, which is also what lets the very next tick's `null === $state`
	// check treat it identically to a site that has never run a capture.

	/**
	 * Mirrors `Modules\SiteBackup\Public\ArtifactKind::FullSiteFiles->value`
	 * cloud-side. Plain string constants, not a shared enum — the WP plugin
	 * cannot import a namespaced Laravel enum, and these two values are a
	 * wire contract (`InitiateArchiveUploadRequest`'s `kind` field) rather
	 * than plugin-internal vocabulary, so restating them here as named
	 * constants (never as bare string literals at each call site) is the
	 * right amount of DRY for a cross-codebase contract.
	 */
	public const KIND_FILES = 'full_site_files';

	public const KIND_DATABASE = 'full_site_database';

	/**
	 * Reads the current state, or `null` if no capture is currently in
	 * progress locally.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get(): ?array {
		$value = get_option( self::OPTION_KEY, null );

		return is_array( $value ) && isset( $value['site_backup_id'], $value['phase'] ) ? $value : null;
	}

	/**
	 * Persists the archiver's current state — the shape documented in this
	 * class's own `ArchiveRunState` docblock alias above.
	 *
	 * @param array<string, mixed> $state The current state.
	 */
	public static function save( array $state ): void {
		update_option( self::OPTION_KEY, $state, false );
	}

	/**
	 * Discards local state without touching anything on disk — callers that
	 * are ABANDONING a run (its files are stale, or the run it belonged to no
	 * longer exists) must also remove the local working directory themselves;
	 * see {@see Brawnbase_Archive_Local_Paths::purge()}.
	 */
	public static function clear(): void {
		delete_option( self::OPTION_KEY );
	}

	/**
	 * Marks the site as disconnected by an administrator, with the time
	 * (`plans/phase_105.md` `105.10` R3, `/code-review high` of `105.9dm`).
	 * A site whose credential lapsed (expired, or no longer decryptable)
	 * keeps its run for the connection to come back to
	 * (`plans/phase_112.md` `112.7g`); one disconnected on purpose has no
	 * account left to send it to, so a tick that finds it disconnected drops
	 * whatever run it finds ({@see self::departed()}): the one in flight now,
	 * and one a tick that read the connection before the disconnect stores
	 * after it, which a mark naming the run in flight would miss.
	 */
	public static function mark_departed(): void {
		update_option( self::DEPARTED_OPTION_KEY, time(), false );
	}

	/**
	 * The run in flight, while {@see self::mark_departed()}'s mark stands,
	 * otherwise null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function departed(): ?array {
		$state = self::get();

		return null !== $state && false !== get_option( self::DEPARTED_OPTION_KEY ) ? $state : null;
	}

	/**
	 * Forgets {@see self::mark_departed()}'s mark once the site is connected
	 * again, and its run, if the account it connected to still has it open,
	 * goes on. Only a connection made at or after the disconnect clears it:
	 * a tick that read the connection before the disconnect still holds the
	 * one it ended.
	 *
	 * @param int $connected_at When the connection the caller read was made (`Brawnbase\Connection\Store::get()`).
	 */
	public static function forget_departed( int $connected_at ): void {
		$mark = get_option( self::DEPARTED_OPTION_KEY );

		if ( false !== $mark && $connected_at >= (int) $mark ) {
			delete_option( self::DEPARTED_OPTION_KEY );
		}
	}

	/**
	 * Forgets {@see self::mark_departed()}'s mark as a connection is made,
	 * whatever the clock read at the disconnect: a clock stepped back since
	 * would leave {@see self::forget_departed()} holding it, and a later
	 * lapse of the new connection would then drop the run that
	 * `plans/phase_112.md` `112.7g` keeps (`/code-review high` of
	 * `plans/phase_105.md` `105.9dm`).
	 */
	public static function forget_departed_now(): void {
		delete_option( self::DEPARTED_OPTION_KEY );
	}

	/**
	 * Remembers the run this site has finished capturing, so it is never
	 * captured again while the cloud still lists it as `running`.
	 *
	 * The local state is deleted when a capture finishes (both parts
	 * uploaded, the database skipped, or its failure reported), and the
	 * next tick reads a missing state as "nothing started yet". A run can
	 * stay `running` after that, waiting for its content export, and every
	 * tick until it closed walked `wp-content` and dumped the database
	 * again for the same run: a second copy of each part, uploaded into a
	 * run that already had one (found during `plans/phase_87.md` `87.2f`).
	 * One id, replaced by the next run's; a different running run is never
	 * suppressed.
	 *
	 * @param string $site_backup_id The run just finished.
	 */
	public static function mark_finished( string $site_backup_id ): void {
		update_option( self::FINISHED_OPTION_KEY, $site_backup_id, false );
	}

	/**
	 * Whether `$site_backup_id` is the run this site last finished capturing.
	 *
	 * @param string $site_backup_id The currently `running` run.
	 */
	public static function is_finished( string $site_backup_id ): bool {
		return get_option( self::FINISHED_OPTION_KEY, '' ) === $site_backup_id;
	}

	/**
	 * A fresh state for a newly-discovered `site_backup_id`, with every
	 * cursor at its starting position.
	 *
	 * @param string $site_backup_id  The run to track.
	 * @param bool   $is_incremental  Whether this run's walker diffs against
	 *                                {@see Brawnbase_Archive_Baseline} rather
	 *                                than capturing every file (Phase 12
	 *                                session 12.7) — decided ONCE here, by
	 *                                the orchestrator, before the walk's
	 *                                first tick; never re-decided mid-run.
	 * @return array<string, mixed>
	 */
	public static function fresh( string $site_backup_id, bool $is_incremental = false ): array {
		return array(
			'site_backup_id'  => $site_backup_id,
			'phase'           => self::PHASE_WALKING,
			'is_incremental'  => $is_incremental,
			'walker'          => null,
			'files_upload'    => null,
			'dumper'          => null,
			'database_upload' => null,
			'started_at'      => time(),
		);
	}

	/**
	 * Every chunked-upload session id `$state` still names — Phase 27 session
	 * `27.5`'s shared answer to "what is this run holding right now", used
	 * both by the orchestrator (capture switched off mid-run) and by
	 * `uninstall.php` (the plugin is being removed) to decide what to report
	 * abandoned before local state is discarded.
	 *
	 * Pure and WordPress-free on purpose: it is the one piece of this
	 * decision worth a real unit test, independent of whether the resulting
	 * HTTP call is ever made (`tests/bootstrap.php`'s own stated policy —
	 * every WordPress-API-touching class is Playground-verified, not
	 * PHPUnit).
	 *
	 * **Both `files_upload` and `database_upload` are checked, never only
	 * the run's CURRENT phase.** A files upload that has already completed
	 * stays in `$state['files_upload']` while the phase moves on to dumping
	 * the database — calling abandon on its (already-settled) session id is
	 * harmless (the cloud's own idempotency check leaves a `Completed`
	 * session untouched), and skipping it here would risk missing a session
	 * that is genuinely still `Pending` if the two phases' upload states are
	 * ever restructured later.
	 *
	 * @param array<string, mixed>|null $state {@see self::get()}'s own shape, or null when no capture is in progress.
	 * @return list<string>
	 */
	public static function in_flight_upload_session_ids( ?array $state ): array {
		if ( null === $state ) {
			return array();
		}

		$ids = array();

		foreach ( array( 'files_upload', 'database_upload' ) as $key ) {
			$upload = $state[ $key ] ?? null;
			$id     = is_array( $upload ) ? ( $upload['upload_session_id'] ?? null ) : null;

			if ( is_string( $id ) && '' !== $id ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}
}
