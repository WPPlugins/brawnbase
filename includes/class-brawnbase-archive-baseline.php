<?php
/**
 * The persisted "last known full-site-files state" incremental capture diffs against.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-archive-manifest-format.php';

/**
 * Unlike {@see Brawnbase_Archive_Run_State} — a per-RUN resumability cursor,
 * deleted the instant that run finishes — this survives across runs. It is
 * the plugin's own record of "what the last successful full-site-files
 * capture actually contained," rebuilt fresh after every successful run
 * (baseline or delta) and read at the START of the next one to decide what
 * changed.
 *
 * **Reloaded from disk on every read, never cached in memory across
 * requests.** Each WP-Cron tick is its own PHP process, so nothing survives
 * between ticks regardless — this is a known, accepted cost for a long walk
 * (re-reading the same file every ~20 seconds), not solved speculatively
 * here. Revisit only if real profiling shows it matters
 * (`docs/research/capacity-planning-server-topology.md`'s own precedent for
 * deferring unbenchmarked tuning).
 *
 * **Tied to the run it came from (`plans/phase_105.md` `105.9ae`'s close).**
 * A delta holds only what changed since this manifest, and the cloud chains
 * it onto its newest completed files backup. When those are two different
 * runs, every file this manifest lists and the chain lacks is in no backup,
 * and a restore deletes it from the site: on brawnbase.site, LiteSpeed
 * Cache, whose 321 files this manifest listed and no backup held. So the
 * run whose confirmed upload wrote it is recorded beside it
 * ({@see self::backup_id()}), the status the cloud sends names its chain
 * head, and the orchestrator diffs only when the two agree; the cloud
 * refuses a delta whose baseline is not its head's run either way.
 */
final class Brawnbase_Archive_Baseline {

	private const OPTION_KEY = 'brawnbase_archive_baseline_meta';

	/**
	 * The persisted manifest's own path — a FIXED name, not keyed by any
	 * `site_backup_id`, so {@see Brawnbase_Archive_Local_Paths::purge()}'s
	 * per-run cleanup never touches it.
	 */
	public static function manifest_path(): string {
		return Brawnbase_Archive_Local_Paths::root() . 'baseline-manifest.ndjson';
	}

	/**
	 * Whether a persisted baseline manifest exists at all.
	 */
	public static function exists(): bool {
		return file_exists( self::manifest_path() );
	}

	/**
	 * Whether a fresh full walk is due — no baseline exists yet, or the
	 * configured interval has elapsed since the last one.
	 *
	 * @param int $interval_days `SiteBackupPlanSettings::$full_baseline_interval_days`, as reported by `status()`'s `fullSiteCaptureCapabilities.fullBaselineIntervalDays`.
	 */
	public static function due_for_full_baseline( int $interval_days ): bool {
		if ( ! self::exists() ) {
			return true;
		}

		$last = self::last_full_baseline_at();

		return null === $last || ( time() - $last ) >= ( $interval_days * DAY_IN_SECONDS );
	}

	/**
	 * When the last FULL (non-incremental) baseline walk completed, or
	 * `null` if none has ever been recorded.
	 */
	public static function last_full_baseline_at(): ?int {
		$meta  = get_option( self::OPTION_KEY, array() );
		$value = is_array( $meta ) ? ( $meta['last_full_baseline_at'] ?? null ) : null;

		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Loads the persisted manifest into a lookup map keyed by path — the
	 * exact shape {@see Brawnbase_Archive_Manifest_Diff} expects.
	 *
	 * @return array<string, array{sizeBytes: int, hash: string}>
	 */
	public static function load(): array {
		return self::load_from( self::manifest_path() );
	}

	/**
	 * The digest the cloud checks this run's backup against
	 * (`plans/phase_105.md` `105.9az`): one SHA-256 over every file
	 * `$ndjson_path` lists and its SHA-256, which is what this run leaves the
	 * site with once its upload is confirmed. The cloud folds the chain the
	 * backup ends, as a restore would, and hashes the same list; a mismatch
	 * marks the backup and makes the next backup copy every file.
	 *
	 * **The format, which `Modules\SiteBackup\Support\BaselineDigest` in the
	 * cloud keeps byte for byte:** the paths (raw bytes, relative to
	 * `wp-content`) sorted by byte value; for each, the path, a NUL byte, the
	 * 64 lowercase hex digits of its SHA-256 and a newline; the SHA-256 of
	 * all of that, written `sha256:<hex>`. A path listed twice counts once,
	 * its last line, as {@see self::load()} and so the next walk read it.
	 *
	 * **It claims nothing it cannot vouch for:** a line it cannot read, or a
	 * hash that is not a SHA-256 (a file that became unreadable between
	 * listing and hashing writes a bare `sha256:`), returns `null`, since the
	 * archive's manifest may list that file and a digest without it would
	 * mark a whole backup failed. Read in one pass into one map of path to
	 * hex, the smallest it can be, since the walk's last tick already holds
	 * the previous baseline.
	 *
	 * @param string $ndjson_path This run's own "next baseline" scratch file.
	 * @return string|null `sha256:<hex>`, or `null` when the file is missing or a line cannot be vouched for.
	 */
	public static function digest_of( string $ndjson_path ): ?string {
		$hashes   = array();
		$unusable = false;

		$read = self::each_line(
			$ndjson_path,
			static function ( string $line ) use ( &$hashes, &$unusable ): void {
				$entry = json_decode( $line, true );
				$path  = Brawnbase_Archive_Manifest_Format::decode_path( $entry );

				if ( null === $path || ! is_string( $entry['hash'] ?? null ) || 1 !== preg_match( '/^sha256:([0-9a-f]{64})$/', $entry['hash'], $matches ) ) {
					$unusable = true;

					return;
				}

				$hashes[ $path ] = $matches[1];
			}
		);

		if ( ! $read || $unusable ) {
			return null;
		}

		$paths = array_map( 'strval', array_keys( $hashes ) );
		sort( $paths, SORT_STRING );

		$context = hash_init( 'sha256' );

		foreach ( $paths as $path ) {
			hash_update( $context, $path . "\0" . $hashes[ $path ] . "\n" );
		}

		return 'sha256:' . hash_final( $context );
	}

	/**
	 * Loads a manifest stream into a lookup map keyed by path.
	 *
	 * @param string $path The NDJSON file to read.
	 * @return array<string, array{sizeBytes: int, hash: string}>
	 */
	private static function load_from( string $path ): array {
		$map = array();

		self::each_line(
			$path,
			static function ( string $line ) use ( &$map ): void {
				$entry = json_decode( $line, true );
				$path  = Brawnbase_Archive_Manifest_Format::decode_path( $entry );

				if ( null !== $path && isset( $entry['sizeBytes'], $entry['hash'] ) ) {
					$map[ $path ] = array(
						'sizeBytes' => (int) $entry['sizeBytes'],
						'hash'      => (string) $entry['hash'],
					);
				}
			}
		);

		return $map;
	}

	/**
	 * Hands each non-blank line of a manifest stream to `$each`, trimmed: the
	 * one reader of this plugin's own baseline files.
	 *
	 * @param string                 $path The NDJSON file to read.
	 * @param callable(string): void $each Called with each line.
	 * @return bool Whether the file could be read.
	 */
	private static function each_line( string $path, callable $each ): bool {
		if ( ! file_exists( $path ) ) {
			return false;
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- this plugin's own persisted local scratch file; see Brawnbase_Archive_Walker's identical note for why direct filesystem calls are the right choice here.

		if ( false === $handle ) {
			return false;
		}

		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$line = trim( $line );

			if ( '' !== $line ) {
				$each( $line );
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return true;
	}

	/**
	 * Replaces the persisted baseline with `$ndjson_path`'s content — called
	 * ONLY once a run's full-site-files upload is confirmed complete, never
	 * speculatively. A failed or abandoned run must never corrupt the next
	 * run's diff by advancing this early.
	 *
	 * @param string $ndjson_path This run's OWN "next baseline" scratch file — every visited file, changed or not (see {@see Brawnbase_Archive_Walker}'s own docblock for why this is a separate stream from the delta's manifest).
	 * @param bool   $was_full_baseline Whether this run walked in full-baseline mode — advances {@see self::last_full_baseline_at()} only when true.
	 * A scratch file that is missing or fails to copy clears the baseline
	 * instead: the manifest left behind came from an earlier run, and
	 * recording this run's id beside it would let the next walk diff against
	 * files this run's chain may not hold (`105.9ae`'s close). The next walk
	 * is then full, which is always safe.
	 *
	 * @param string $site_backup_id The run whose upload was just confirmed: what {@see self::backup_id()} reports from now on.
	 */
	public static function commit( string $ndjson_path, bool $was_full_baseline, string $site_backup_id ): void {
		if ( ! file_exists( $ndjson_path ) || ! copy( $ndjson_path, self::manifest_path() ) ) {
			self::clear();

			return;
		}

		$meta = array(
			'last_full_baseline_at' => $was_full_baseline ? time() : self::last_full_baseline_at(),
			'backup_id'             => $site_backup_id,
		);

		update_option( self::OPTION_KEY, $meta, false );
	}

	/**
	 * The run whose confirmed files upload wrote the persisted manifest, or
	 * `null` for one written before the plugin recorded it (every baseline
	 * from before `105.9ae`'s close), which is never diffed against.
	 */
	public static function backup_id(): ?string {
		$meta  = get_option( self::OPTION_KEY, array() );
		$value = is_array( $meta ) ? ( $meta['backup_id'] ?? null ) : null;

		return is_string( $value ) && Brawnbase_Archive_Local_Paths::is_valid_site_backup_id( $value ) ? $value : null;
	}

	/**
	 * Discards the persisted baseline entirely — the safe fallback whenever
	 * local state can no longer be trusted (the tracked run was abandoned,
	 * reconciliation finds it belongs to a stale run). The next walk simply
	 * starts fresh as a full baseline, which is always correct, only ever
	 * more expensive than a diff would have been.
	 */
	public static function clear(): void {
		if ( file_exists( self::manifest_path() ) ) {
			wp_delete_file( self::manifest_path() );
		}

		delete_option( self::OPTION_KEY );
	}
}
