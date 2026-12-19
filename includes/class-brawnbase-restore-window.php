<?php
/**
 * Reports a full-site restore's window to the Brawnbase cloud, and tells the
 * archiver when to stand aside for one.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';
require_once __DIR__ . '/class-brawnbase-restore-run-state.php';

/**
 * Phase 27 session `27.1b` — this plugin's half of "a backup yields to a
 * restore, never the reverse" (`docs/adr/0023` §B, amended 2026-09-13).
 *
 * A full-site restore rewrites `wp-content` and imports the database across
 * WP-Cron ticks the cloud never sees. Two things can read the site while it
 * does: this plugin's own archiver, on the same box, and the cloud's content
 * capture, over REST. Either would produce an archive mixing before- and
 * after-restore state while every request succeeded. So this class does two
 * jobs, and neither may ever stand in front of the restore itself:
 *
 * 1. **Reports the restore's window to the cloud** — opened by
 *    {@see Brawnbase_Restore_Orchestrator::start()} before any tick writes to
 *    the site, closed by the restore's own key once it concludes. The cloud
 *    discards any capture whose own window overlapped it. A report that does not
 *    land is retried, never waited on: an open is re-attempted on every restore
 *    tick until it lands, and a close is queued and retried — within bounds, see
 *    {@see self::close()} — until it does.
 * 2. **Tells the archiver to stand aside** while a restore is in progress
 *    locally, and never to re-walk the run it was interrupted in. This half
 *    needs no network, which is what keeps the two apart on this box even while
 *    the cloud is unreachable.
 *
 * **Its own options survive the restore they describe** (third `/code-review
 * high` pass). The database import drops and re-creates `wp_options` from the
 * backup, which would erase a queued close and the interrupted-capture marker
 * part-way through a restore. {@see self::carry()} and {@see self::restore_carried()}
 * bracket every restore tick so both are written back afterwards.
 *
 * Every cloud call is passed in as a callable rather than made here, so this
 * decision logic is unit-testable without a live connection — the same split
 * that keeps the orchestrators' phase machines Playground-verified while their
 * option-level logic is tested.
 */
final class Brawnbase_Restore_Window {

	use Brawnbase_Archive_Log;

	/**
	 * Close reports that have not landed yet, as `{key, queued_at}` entries. A
	 * LIST, not one entry: a second restore can conclude while an earlier close
	 * is still failing, and dropping either would leave its window refusing this
	 * site's backups until the cloud's own ceiling.
	 */
	private const PENDING_CLOSES_OPTION = 'brawnbase_pending_restore_window_closes';

	/**
	 * How a restore can end, as the cloud's close route takes it.
	 */
	public const OUTCOMES = array( 'completed', 'failed' );

	/**
	 * Why a full-site restore failed, as the cloud's close route takes it: one
	 * code per failure {@see Brawnbase_Restore_Orchestrator} can end with, so the
	 * dashboard can say what happened from a fixed list rather than free text a
	 * semi-trusted site wrote (`105.9q`, owner 2026-11-14).
	 */
	public const FAILURE_REASONS = array(
		'unrecognised_state',
		'files_not_downloaded',
		'database_not_downloaded',
		'members_not_kept',
		'files_not_unpacked',
		'database_members_not_kept',
		'database_members_not_set_aside',
		'database_unreadable',
		'database_statements_failed',
		// The staging import's and the switch's own (`plans/phase_105.md`
		// `105.10`, issue `wp-plugin/restore-switch-failure-reasons`), and
		// the address check's (R1): sent once the cloud's
		// `FullSiteRestoreFailure` holds them.
		'database_not_staged',
		'address_not_recorded',
		'database_prefix_differs',
		'switch_interrupted',
		'files_not_moved',
		'root_not_writable',
		'too_many_tables',
		'too_many_moves',
		'keys_cannot_follow',
		'theme_missing',
		'tables_not_switched',
	);

	/**
	 * The backup run the archiver abandoned because a restore began while it
	 * was capturing. Re-walking that run after the restore would upload an
	 * archive the cloud is bound to refuse, since the restore sits inside the
	 * run's own window.
	 */
	private const INTERRUPTED_CAPTURE_OPTION = 'brawnbase_archive_interrupted_run_id';

	/**
	 * How long a close keeps being retried before it is dropped, from the moment
	 * it first failed. Matches the cloud's default ceiling for an unclosed
	 * full-site window (`sitebackup.restore_overlap.full_site_window_seconds`):
	 * past it the cloud has already stopped counting the window, so a close can
	 * achieve nothing — and a retry that can never succeed, such as one refused
	 * for a revoked credential, must not repeat for as long as the plugin is
	 * installed. Filterable for a cloud configured with a different ceiling.
	 */
	private const DEFAULT_CLOSE_RETRY_MAX_AGE_SECONDS = 86400;

	/**
	 * Refusals a retry can never turn into a success, because the request itself
	 * is wrong — dropped at once rather than retried to the age bound. 401 and
	 * 403 are deliberately absent: reconnecting the site can make the very same
	 * close succeed.
	 */
	private const UNRETRYABLE_STATUSES = array( 400, 422 );

	/**
	 * Opens the cloud window, returning its id — or null when the report did not
	 * land, which the caller retries on its next tick.
	 *
	 * @param callable $send Posts the open report and returns the decoded body or a `WP_Error`.
	 */
	public static function open( callable $send ): ?string {
		$response = $send();

		if ( is_wp_error( $response ) ) {
			self::log_archive_error( 'open_full_site_restore_window', $response );

			return null;
		}

		$window_id = is_array( $response ) ? ( $response['restoreRunId'] ?? null ) : null;

		return is_string( $window_id ) && '' !== $window_id ? $window_id : null;
	}

	/**
	 * Closes a restore's window by its key, queueing the key for retry if the
	 * report does not land.
	 *
	 * **By key, never by window id** (`/code-review high`, second pass). The id
	 * arrives only in the open report's response, which can be lost after the
	 * cloud has recorded the window; a restore that concluded before a retried
	 * open re-found its id would then leave that window refusing this site's
	 * backups until the cloud's ceiling. The key exists before the open is sent.
	 *
	 * A 404 is done, not a failure: the cloud has nothing open under that key for
	 * this site. A 400 or 422 is dropped, since the request itself is wrong.
	 * Anything else — a network failure, a 5xx, a 429, a 401 — is retried, until
	 * {@see self::flush_pending_closes()} ages it out.
	 *
	 * The outcome, and a failure's reason, ride with a close that is retried, so
	 * the cloud hears how the restore ended even when the first report did not
	 * land (`105.9q`).
	 *
	 * @param string|null $restore_key The key the restore's window was opened under, or null if it never had one.
	 * @param callable    $send        Posts the close report for one key, its outcome and reason, and returns the decoded body or a `WP_Error`.
	 * @param string|null $outcome     `completed` or `failed`, or null when unknown.
	 * @param string|null $reason      One of {@see self::FAILURE_REASONS} when `$outcome` is `failed`, else null.
	 */
	public static function close( ?string $restore_key, callable $send, ?string $outcome = null, ?string $reason = null ): void {
		if ( null === $restore_key || '' === $restore_key ) {
			return;
		}

		$reason = self::reason_for( $outcome, $reason );

		$response = $send( $restore_key, $outcome, $reason );

		if ( ! is_wp_error( $response ) ) {
			self::forget_close( $restore_key );

			return;
		}

		$status = self::status_of( $response );

		if ( 404 === $status ) {
			self::forget_close( $restore_key );

			return;
		}

		self::log_archive_error( 'close_full_site_restore_window', $response );

		if ( in_array( $status, self::UNRETRYABLE_STATUSES, true ) ) {
			self::forget_close( $restore_key );

			return;
		}

		self::queue_close( $restore_key, $outcome, $reason );
	}

	/**
	 * Retries every close that has not landed yet, dropping any that has been
	 * failing for longer than the cloud's own ceiling.
	 *
	 * @param callable $send See {@see self::close()}.
	 */
	public static function flush_pending_closes( callable $send ): void {
		$oldest_allowed = time() - self::close_retry_max_age_seconds();

		foreach ( self::pending_entries() as $entry ) {
			if ( $entry['queued_at'] < $oldest_allowed ) {
				self::log_archive_message( 'Dropped a restore window close that never landed: the cloud has already ended that window at its own ceiling.' );
				self::forget_close( $entry['key'] );

				continue;
			}

			self::close( $entry['key'], $send, $entry['outcome'], $entry['reason'] );
		}
	}

	/**
	 * The restore keys still waiting for a close report to land.
	 *
	 * @return list<string>
	 */
	public static function pending_closes(): array {
		$keys = array();

		foreach ( self::pending_entries() as $entry ) {
			$keys[] = $entry['key'];
		}

		return $keys;
	}

	/**
	 * Snapshots this class's own options before a restore tick that may replace
	 * `wp_options` wholesale.
	 *
	 * @return array{pending: list<array{key: string, queued_at: int, outcome: string|null, reason: string|null}>, interrupted: string|null}
	 */
	public static function carry(): array {
		$interrupted = get_option( self::INTERRUPTED_CAPTURE_OPTION, '' );

		return array(
			'pending'     => self::pending_entries(),
			'interrupted' => is_string( $interrupted ) && '' !== $interrupted ? $interrupted : null,
		);
	}

	/**
	 * Writes back what {@see self::carry()} snapshotted, after the tick.
	 *
	 * MERGES rather than overwrites, so a close queued during the tick survives
	 * too. Reads live values, so a caller whose tick replaced `wp_options` must
	 * flush the object cache first, as {@see Brawnbase_Restore_Orchestrator}
	 * does: against a stale cache, `update_option()` skips the write while the
	 * row itself is gone.
	 *
	 * @param array{pending: list<array{key: string, queued_at: int, outcome: string|null, reason: string|null}>, interrupted: string|null} $carried The snapshot.
	 */
	public static function restore_carried( array $carried ): void {
		$merged = self::pending_entries();
		$known  = array();

		foreach ( $merged as $entry ) {
			$known[ $entry['key'] ] = true;
		}

		foreach ( $carried['pending'] as $entry ) {
			if ( ! isset( $known[ $entry['key'] ] ) ) {
				$merged[]               = $entry;
				$known[ $entry['key'] ] = true;
			}
		}

		self::save_entries( $merged );

		if ( null === $carried['interrupted'] ) {
			return;
		}

		if ( get_option( self::INTERRUPTED_CAPTURE_OPTION, '' ) !== $carried['interrupted'] ) {
			update_option( self::INTERRUPTED_CAPTURE_OPTION, $carried['interrupted'], false );
		}
	}

	/**
	 * Whether the archiver must stand aside: a full-site restore is in progress
	 * on this site, so a walk or dump now would read it mid-swap or mid-import.
	 */
	public static function capture_must_yield(): bool {
		return null !== Brawnbase_Restore_Run_State::get();
	}

	/**
	 * Records that a restore interrupted the archiver's capture of this run.
	 *
	 * @param string $site_backup_id The run whose capture was abandoned.
	 */
	public static function mark_capture_interrupted( string $site_backup_id ): void {
		update_option( self::INTERRUPTED_CAPTURE_OPTION, $site_backup_id, false );
	}

	/**
	 * Whether `$site_backup_id` is the run a restore interrupted.
	 *
	 * @param string $site_backup_id The currently `running` run.
	 */
	public static function is_capture_interrupted( string $site_backup_id ): bool {
		return get_option( self::INTERRUPTED_CAPTURE_OPTION, '' ) === $site_backup_id;
	}

	/**
	 * Forgets the interrupted run — called once the cloud reports a different
	 * run, or none, so the marker cannot suppress a later run's capture.
	 */
	public static function forget_interrupted_capture(): void {
		delete_option( self::INTERRUPTED_CAPTURE_OPTION );
	}

	/**
	 * The stored close entries, skipping any malformed one.
	 *
	 * @return list<array{key: string, queued_at: int, outcome: string|null, reason: string|null}>
	 */
	private static function pending_entries(): array {
		return self::entries_from( get_option( self::PENDING_CLOSES_OPTION, array() ) );
	}

	/**
	 * What {@see self::carry()} returned, read back from where the restore's
	 * switch kept it (`plans/phase_112.md` `112.5c`), or null when it is not
	 * that shape.
	 *
	 * @param mixed $value The stored snapshot.
	 * @return array{pending: list<array{key: string, queued_at: int, outcome: string|null, reason: string|null}>, interrupted: string|null}|null
	 */
	public static function carried_from( $value ): ?array {
		if ( ! is_array( $value ) || ! is_array( $value['pending'] ?? null ) ) {
			return null;
		}

		return array(
			'pending'     => self::entries_from( $value['pending'] ),
			'interrupted' => is_string( $value['interrupted'] ?? null ) && '' !== $value['interrupted'] ? $value['interrupted'] : null,
		);
	}

	/**
	 * The well-formed queued closes in a stored list.
	 *
	 * @param mixed $value The stored list.
	 * @return list<array{key: string, queued_at: int, outcome: string|null, reason: string|null}>
	 */
	private static function entries_from( $value ): array {
		$entries = array();

		foreach ( is_array( $value ) ? $value : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['key'] ?? null ) && '' !== $entry['key'] && is_int( $entry['queued_at'] ?? null ) ) {
				$outcome   = in_array( $entry['outcome'] ?? null, self::OUTCOMES, true ) ? $entry['outcome'] : null;
				$entries[] = array(
					'key'       => $entry['key'],
					'queued_at' => $entry['queued_at'],
					'outcome'   => $outcome,
					'reason'    => self::reason_for( $outcome, is_string( $entry['reason'] ?? null ) ? $entry['reason'] : null ),
				);
			}
		}

		return $entries;
	}

	/**
	 * A failure's reason as the close may send it: one of the fixed codes, and
	 * only for a restore that failed.
	 *
	 * @param string|null $outcome How the restore ended.
	 * @param string|null $reason  The reason given.
	 */
	private static function reason_for( ?string $outcome, ?string $reason ): ?string {
		return 'failed' === $outcome && in_array( $reason, self::FAILURE_REASONS, true ) ? $reason : null;
	}

	/**
	 * Queues a close for retry, once — keeping its original `queued_at`, so the
	 * age bound counts from the first failure, not the latest.
	 *
	 * @param string      $restore_key The restore whose close did not land.
	 * @param string|null $outcome     How the restore ended, sent again with each retry.
	 * @param string|null $reason      Why it failed, sent again with each retry.
	 */
	private static function queue_close( string $restore_key, ?string $outcome, ?string $reason ): void {
		$entries = self::pending_entries();

		foreach ( $entries as $entry ) {
			if ( $entry['key'] === $restore_key ) {
				return;
			}
		}

		$entries[] = array(
			'key'       => $restore_key,
			'queued_at' => time(),
			'outcome'   => $outcome,
			'reason'    => $reason,
		);

		self::save_entries( $entries );
	}

	/**
	 * Removes a close from the retry list.
	 *
	 * @param string $restore_key The restore whose close has landed or been dropped.
	 */
	private static function forget_close( string $restore_key ): void {
		$remaining = array();

		foreach ( self::pending_entries() as $entry ) {
			if ( $entry['key'] !== $restore_key ) {
				$remaining[] = $entry;
			}
		}

		self::save_entries( $remaining );
	}

	/**
	 * Persists the retry list, deleting the option outright when it is empty.
	 *
	 * @param list<array{key: string, queued_at: int, outcome: string|null, reason: string|null}> $entries The entries to keep.
	 */
	private static function save_entries( array $entries ): void {
		if ( array() === $entries ) {
			delete_option( self::PENDING_CLOSES_OPTION );

			return;
		}

		update_option( self::PENDING_CLOSES_OPTION, $entries, false );
	}

	/**
	 * The HTTP status a failed report carried, or null for a transport failure.
	 *
	 * @param WP_Error $error The failed response.
	 */
	private static function status_of( WP_Error $error ): ?int {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) && is_int( $data['status'] ) ? $data['status'] : null;
	}

	/**
	 * Filterable retry age bound, floored at one second.
	 */
	private static function close_retry_max_age_seconds(): int {
		/**
		 * Filters how long a full-site restore window's close keeps being retried
		 * after it first fails, in seconds.
		 *
		 * @param int $seconds Default 86400 — the cloud's default window ceiling.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_window_close_max_age_seconds', self::DEFAULT_CLOSE_RETRY_MAX_AGE_SECONDS ) );
	}
}
