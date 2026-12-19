<?php
/**
 * Persists the full-site restore/host-migration orchestrator's resumable
 * state between WP-Cron ticks.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sibling to {@see Brawnbase_Archive_Run_State}, same "one `wp_options` row,
 * autoload = no, every value is a CURSOR" design — the downloaded archive and
 * database dump live on local disk
 * ({@see Brawnbase_Restore_Local_Paths}), this option only remembers where
 * each cursor currently is.
 *
 * @phpstan-type DownloadState array{
 *     checksum: string,
 *     size_bytes: int,
 *     download_url: string,
 *     local_path: string,
 *     done: bool,
 *     checksum_failures: int,
 *     stalled_ticks?: int,
 *     stalled_since?: int,
 *     range_refused?: bool,
 * }
 * @phpstan-type RestoreRunState array{
 *     backup_id: string,
 *     is_host_migration: bool,
 *     old_site_url: string|null,
 *     new_site_url: string,
 *     phase: string,
 *     files_chain: list<DownloadState>,
 *     files_chain_index: int,
 *     database_download: DownloadState|null,
 *     database_import: array<string, mixed>|null,
 *     cloud_restore_key: string|null,
 *     cloud_restore_window_id: string|null,
 *     started_at: int,
 *     keep_activity?: bool,
 *     plugin_files?: array<string, string>,
 *     plugin_versions?: array<string, string>,
 *     backup_plugin_versions?: array<string, string>|null,
 *     keep_plan?: array<string, mixed>,
 *     files_mode?: string,
 *     per_file?: array<string, mixed>,
 *     per_file_fallback?: string,
 *     inventories?: list<array{sha256: string, size_bytes: int}>,
 *     packages?: array<string, array<string, mixed>>,
 *     url_refreshed?: bool,
 * }
 *
 * `files_mode` and `per_file` (`plans/phase_105.md` `105.9ae`): how the files
 * are restored, and the check's and fetch's cursors and counts
 * ({@see Brawnbase_Restore_File_Check::initial_state()}). `per_file_fallback`
 * names why a per-file restore went back to whole archives.
 * `inventories` (`plans/phase_112.md` `112.1n`): each link's inventory as this
 * site recorded it (its SHA-256 and size), which a per-file restore of its own backup checks the
 * cloud's list against; absent for one the administrator confirmed.
 *
 * `url_refreshed` (`plans/phase_105.md` `105.9dm`): the address a download
 * goes on with is a fresh one that has brought no byte yet, so a tick refused
 * on it again waits for WP-Cron's next event before asking for another
 * ({@see Brawnbase_Restore_Orchestrator}'s `with_refresh_noted()`).
 *
 * `keep_activity` is the owner's choice in wp-admin (`docs/adr/0098` d1),
 * set by `Brawnbase_Restore_Orchestrator::start()` and never changed; the
 * plugin versions are read before and after the files swap (d9), and
 * `keep_plan` once, before the import's first tick.
 */
final class Brawnbase_Restore_Run_State {

	public const OPTION_KEY = 'brawnbase_restore_run_state';

	/**
	 * Downloading the `full_site_files` CHAIN (Phase 12 session 12.7) —
	 * baseline plus every delta on top of it, one link at a time in order —
	 * or skipping straight past it if this backup never produced one (a
	 * database-only restore, `files_chain === []`).
	 */
	public const PHASE_DOWNLOADING_FILES = 'downloading_files';

	/**
	 * A restore of only what changed (`plans/phase_105.md` `105.9ae`): the
	 * cloud's file list fetched, then each site file it names copied into the
	 * staging folder and kept when it is byte for byte the backup's
	 * ({@see Brawnbase_Restore_File_Check}). Runs first, in place of
	 * {@see self::PHASE_DOWNLOADING_FILES}, when `files_mode` is `per_file`.
	 */
	public const PHASE_CHECKING_FILES = 'checking_files';

	/**
	 * What the check did not keep, fetched by range or from its whole archive
	 * into the same staging folder ({@see Brawnbase_Restore_File_Fetch}).
	 */
	public const PHASE_FETCHING_FILES = 'fetching_files';

	/**
	 * `files_mode`: the restore checks the site's files and fetches only what
	 * changed. A state with no `files_mode` (a restore started by a plugin
	 * before `105.9ae`) downloads whole archives.
	 */
	public const FILES_MODE_PER_FILE = 'per_file';

	/**
	 * `files_mode`: every archive of the chain downloaded whole and unpacked,
	 * as before `105.9ae`, and what a per-file restore falls back to.
	 */
	public const FILES_MODE_WHOLE_ARCHIVES = 'whole_archives';

	public const PHASE_DOWNLOADING_DATABASE = 'downloading_database';

	/**
	 * The pre-restore safety snapshot + unpack-and-swap step
	 * ({@see Brawnbase_Restore_Unpacker}) — the ONE non-resumable step in
	 * this whole orchestrator, for the identical reason
	 * {@see Brawnbase_Archive_Walker::finalize()} names on the capture side:
	 * a directory swap has no meaningful mid-way suspend point.
	 */
	public const PHASE_UNPACKING_FILES = 'unpacking_files';

	/**
	 * `docs/adr/0129`: after the unpack, before the import, each plugin and
	 * theme folder the backup holds is compared with the site's own
	 * (`Brawnbase_Restore_Code_Comparison`), a bounded number per tick, so the
	 * switch moves only those that differ. The result is the run state's
	 * `code_compared`.
	 */
	public const PHASE_COMPARING_CODE = 'comparing_code';

	/**
	 * Retired by `docs/adr/0129`: 1.4.x and 1.5.x checked each plugin and
	 * theme against WordPress.org here and fetched its copy (`112.6c`). Never
	 * entered now; a run state a plugin update finds in it compares instead
	 * (`Brawnbase_Restore_Orchestrator::recover_fetching_phase()`).
	 */
	public const PHASE_FETCHING_PACKAGES = 'fetching_packages';

	public const PHASE_IMPORTING_DATABASE = 'importing_database';

	/**
	 * `plans/phase_112.md` `112.5c`: the staged files and tables are ready,
	 * and the next tick switches them in, in one short request under core's
	 * `maintenance_mode()` (`Brawnbase_Restore_Switch`). It waits while
	 * another task's `.maintenance` stands.
	 */
	public const PHASE_SWITCHING = 'switching';

	/**
	 * The switch is done and the site is open: the old copies, the snapshot
	 * and the downloads are removed, and the result is written.
	 */
	public const PHASE_CLEANING = 'cleaning';

	// No PHASE_DONE constant — matching Brawnbase_Archive_Run_State's own
	// precedent and reasoning exactly: once every phase this backup's
	// artifacts actually need has completed, this option is deleted outright
	// rather than ever saved with a terminal phase value.

	/**
	 * The option holding the state, for the switch to carry it into the
	 * restored options table (`Brawnbase_Restore_Switch`).
	 */
	public static function option_key(): string {
		return self::OPTION_KEY;
	}

	/**
	 * Reads the current state, or `null` if no restore is currently in progress locally.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get(): ?array {
		$value = get_option( self::OPTION_KEY, null );

		return is_array( $value ) && isset( $value['backup_id'], $value['phase'] ) ? $value : null;
	}

	/**
	 * Persists the orchestrator's current state — the shape documented in
	 * this class's own `RestoreRunState` docblock alias above.
	 *
	 * @param array<string, mixed> $state The current state.
	 */
	public static function save( array $state ): void {
		update_option( self::OPTION_KEY, $state, false );
	}

	/**
	 * Discards local state without touching anything on disk — callers
	 * abandoning a run must also purge its local scratch files themselves;
	 * see {@see Brawnbase_Restore_Local_Paths::purge()}.
	 */
	public static function clear(): void {
		delete_option( self::OPTION_KEY );
	}

	/**
	 * A fresh state for a newly-started restore/migration, from the exact
	 * response shape `GET api/site-backup/backups/{backup}/full-site-download`
	 * returns (`Modules\SiteBackup\Http\Controllers\
	 * WpSiteFullSiteRestoreDownloadController`).
	 *
	 * **`files` is a LIST (Phase 12 session 12.7)** — baseline first, every
	 * delta after it in application order — never a single object any more;
	 * see `Modules\SiteBackup\Public\Data\FullSiteRestoreAccess::$files`'s
	 * own docblock cloud-side. A malformed entry anywhere in the chain fails
	 * this whole call rather than silently dropping to an empty chain: a
	 * chain with a hole in it cannot be applied correctly regardless of
	 * which link is missing, and an empty `files_chain` is indistinguishable
	 * downstream from "this backup never captured files at all" — silently
	 * collapsing the two would mean `advance_unpack()` skips straight past
	 * the files phase, leaving the site's existing files untouched while the
	 * restore still reports success. `/code-review high` (Phase 12.11) found
	 * exactly that: this method used to swallow the distinction internally
	 * (`$chain_valid` tracked but never surfaced to the caller), which is
	 * what "a broken chain is an honest failure, never a partial restore"
	 * promises but did not, until now, actually enforce.
	 *
	 * @param string               $backup_id The backup being restored/migrated.
	 * @param array<string, mixed> $access    The decoded discovery response body.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function fresh( string $backup_id, array $access ) {
		$files_raw   = is_array( $access['files'] ?? null ) ? $access['files'] : array();
		$files_chain = array();

		foreach ( array_values( $files_raw ) as $index => $entry ) {
			$link = self::download_state_from_access( $entry, Brawnbase_Restore_Local_Paths::files_download_path( $backup_id, $index ) );

			if ( null === $link ) {
				return new WP_Error(
					'brawnbase_restore_files_chain_malformed',
					__( 'The files to restore could not be understood. Nothing on this site was changed.', 'brawnbase' )
				);
			}

			$files_chain[] = $link;
		}

		return array(
			'backup_id'               => $backup_id,
			'is_host_migration'       => (bool) ( $access['isHostMigration'] ?? false ),
			// The address the confirmation named, held until the import checks
			// it against the dump's own record; the new one is always this
			// site's own, never the cloud's (`plans/phase_105.md` `105.10`, R1).
			'old_site_url'            => is_string( $access['oldSiteUrl'] ?? null ) ? trim( $access['oldSiteUrl'] ) : null,
			'new_site_url'            => self::own_address(),
			'phase'                   => self::PHASE_DOWNLOADING_FILES,
			'files_chain'             => $files_chain,
			'files_chain_index'       => 0,
			'database_download'       => self::download_state_from_access( $access['database'] ?? null, Brawnbase_Restore_Local_Paths::database_download_path( $backup_id ) ),
			'database_import'         => null,
			// Phase 27 session `27.1b` — this restore's idempotency key and the window
			// the cloud recorded under it, both set by the orchestrator; see
			// Brawnbase_Restore_Window.
			'cloud_restore_key'       => null,
			'cloud_restore_window_id' => null,
			'started_at'              => time(),
			'keep_activity'           => false,
		);
	}

	/**
	 * This site's own address, as the cloud records it at the connection
	 * (`home_url( '/' )` without its trailing slash): the only address a
	 * restore rewrites to (`plans/phase_105.md` `105.10`, R1).
	 */
	public static function own_address(): string {
		return untrailingslashit( home_url( '/' ) );
	}

	/**
	 * Whether two addresses name the same site, as the cloud compares a
	 * site's address (`Modules\WpConnect\Support\SiteAddress::comparable()`):
	 * the scheme, a leading `www.`, a default port and a trailing slash
	 * ignored, the host's letters regardless of case, the path's as written.
	 * The cloud records no change of address that differs only so, so the
	 * address it names can differ from the dump's in just these ways; the
	 * rewrite still runs from the dump's own (R1).
	 *
	 * @param string $one   An address.
	 * @param string $other Another.
	 */
	public static function same_address( string $one, string $other ): bool {
		$one   = self::comparable_address( $one );
		$other = self::comparable_address( $other );

		return '' !== $one && $one === $other;
	}

	/**
	 * An address as {@see self::same_address()} compares it.
	 *
	 * @param string $address An address.
	 */
	private static function comparable_address( string $address ): string {
		$address = trim( $address );
		$parts   = wp_parse_url( $address );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return strtolower( rtrim( $address, '/' ) );
		}

		$host = strtolower( $parts['host'] );

		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		$scheme  = strtolower( $parts['scheme'] ?? '' );
		$port    = $parts['port'] ?? null;
		$default = null === $port || ( 80 === $port && 'https' !== $scheme ) || ( 443 === $port && 'http' !== $scheme );

		return $host . ( $default ? '' : ':' . $port ) . rtrim( $parts['path'] ?? '', '/' );
	}

	/**
	 * Builds one artifact's `DownloadState`, or `null` if the discovery
	 * response carried no such artifact for this backup.
	 *
	 * @param mixed  $artifact    One of the discovery response's `files[]`/`database` entries, or `null`.
	 * @param string $local_path Where this artifact's bytes will be downloaded to.
	 * @return array<string, mixed>|null
	 */
	private static function download_state_from_access( $artifact, string $local_path ): ?array {
		if ( ! is_array( $artifact ) ) {
			return null;
		}

		$checksum     = $artifact['checksum'] ?? null;
		$size_bytes   = $artifact['sizeBytes'] ?? null;
		$download_url = $artifact['downloadUrl'] ?? null;

		if ( ! is_string( $checksum ) || ! is_numeric( $size_bytes ) || ! is_string( $download_url ) || '' === $download_url ) {
			return null;
		}

		return array(
			'checksum'          => $checksum,
			'size_bytes'        => (int) $size_bytes,
			'download_url'      => $download_url,
			'local_path'        => $local_path,
			'done'              => false,
			'checksum_failures' => 0,
		);
	}
}
