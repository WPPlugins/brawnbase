<?php
/**
 * Streaming, resumable walker over `wp-content` for the full-site archiver.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-archive-manifest-format.php';

/**
 * Builds a zip of `wp-content` (minus whatever `brawnbase_capture_components`/
 * `brawnbase_exclusion_rules` exclude) plus a `manifest.json` describing every
 * file it added — one call to {@see self::run_tick()} per WP-Cron tick,
 * bounded by `$deadline` (a `microtime( true )` value) so a single tick never
 * holds a shared host's PHP worker open indefinitely (`docs/adr/0022`'s own
 * consequence: *"a backup plugin that takes down a shared host is the
 * category's worst failure mode"*).
 *
 * **Incremental capture (Phase 12 session 12.7).** When `$is_incremental` is
 * true, every visited file is HASHED and compared against
 * {@see Brawnbase_Archive_Baseline}'s persisted map
 * ({@see Brawnbase_Archive_Manifest_Diff::is_unchanged()}); only a changed or
 * new file is added to the zip. **The WALK itself is not cheaper** —
 * traversal and hashing still cover every file, matching the plan's own
 * scope ("hash-per-file against the previous artifact's manifest") — the
 * saving is entirely in bytes zipped and later uploaded. A `false` value
 * (the ordinary case for a full baseline, or any site the orchestrator has
 * not entitled to incremental capture) hashes every file too, but with an
 * EMPTY baseline map, so {@see Brawnbase_Archive_Manifest_Diff::is_unchanged()}
 * never matches and every file is added — this is deliberately the SAME code
 * path as before this session, not a special case, so a full baseline walk
 * cannot silently diverge from incremental behaviour by having its own
 * separate branch to drift out of sync.
 *
 * Every visited file — changed or not — is ALSO streamed into a second NDJSON
 * scratch file (`next_baseline_path`), regardless of `$is_incremental`: this
 * becomes the persisted baseline the NEXT run diffs against once
 * {@see Brawnbase_Archive_Baseline::commit()} adopts it, which only happens
 * once the resulting files upload is confirmed complete
 * ({@see Brawnbase_Archive_Orchestrator}). A failed or abandoned run never
 * corrupts the next run's diff.
 *
 * **What is, and is not, resumable across ticks.** Every cursor this class
 * needs — which directory it is in, which entries in that directory remain,
 * which directories are still queued — is plain, `wp_options`-serialisable
 * state ({@see Brawnbase_Archive_Run_State}), so a tick that is interrupted
 * by the deadline picks up exactly where it left off. `finalize()`'s own
 * docblock explains the one step that is not.
 *
 * **Never buffers a whole file in memory, and writes each byte once.**
 * {@see Brawnbase_Zip_Append_Writer} streams each source file into the
 * archive in chunks and appends it exactly once; `ZipArchive`, which this
 * class used until `plans/phase_87.md` `87.2c`, rewrote the whole archive on
 * every flush (that class's docblock has the measurement). `hash_file()`
 * streams too — the only things this
 * class accumulates across an unbounded number of files are the two NDJSON
 * manifest streams, and both are appended to disk one line at a time rather
 * than held as a PHP array, so this class's own memory footprint stays flat
 * regardless of how large the site being captured is. The one exception,
 * scoped deliberately (see {@see self::run_tick()}'s own parameter docblock),
 * is the BASELINE lookup map itself when running incrementally — held whole
 * in memory for the duration of one tick, reloaded fresh on the next.
 *
 * **Every direct filesystem call here is deliberate.** This class runs from
 * a `wp-cron.php` request, streaming files this plugin itself does not own
 * (the whole of `wp-content`) into a scratch archive nothing but this run
 * will ever read — `WP_Filesystem` exists for user-initiated content edits
 * with an FTP-credential fallback, neither of which applies to a background
 * capture process with direct filesystem access already (the same
 * conventional exception the rest of this codebase already documents for
 * comparable local scratch-file writes).
 */
final class Brawnbase_Archive_Walker {

	use Brawnbase_Archive_Log;

	/**
	 * The `wp-content` folders a capture switch can leave out, each its own
	 * part of what a backup holds (`plans/phase_105.md` `105.9g`).
	 */
	private const FOLDER_PARTS = array( 'plugins', 'themes', 'uploads' );

	/**
	 * Everything else in `wp-content`, as one part.
	 */
	private const PART_OTHERS = 'others';

	/**
	 * The parts whose plugins or themes are counted, besides their files.
	 */
	private const COUNTED_ITEM_PARTS = array( 'plugins', 'themes' );

	/**
	 * A part this backup holds.
	 */
	public const PART_INCLUDED = 'included';

	/**
	 * A part this backup left out because its switch was off.
	 */
	public const PART_SWITCHED_OFF = 'switched_off';


	/**
	 * Advances the walk by as much work as fits before `$deadline`.
	 *
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                                                   $site_backup_id The run this capture belongs to.
	 * @param array{dir_queue: list<string>, current_dir: string|null, pending_entries: list<string>, zip_path: string, manifest_path: string, next_baseline_path: string, zip?: array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int}, manifest_bytes?: int, next_baseline_bytes?: int, switched_off?: list<string>, tally?: array<string, array{files: int, bytes: int}>, tally_items?: array<string, array<string, true>>}|null $state The walker's saved state, or `null` to start a fresh walk.
	 * @param float                                                                                                                                                                                                                                                                                                                                                                                                                                                                    $deadline A `microtime( true )` value; stop and persist state once reached.
	 * @param bool                                                                                                                                                                                                                                                                                                                                                                                                                                                                     $is_incremental Whether to diff against {@see Brawnbase_Archive_Baseline}'s persisted manifest rather than capturing every file. Decided ONCE, by the orchestrator, before the first tick of a fresh walk — never changes mid-walk.
	 * @return array{done: bool, state: array<string, mixed>|null, inventory?: array{sha256: string, size_bytes: int}|null, baseline_digest?: string|null, contents?: array{incremental: bool, parts: array<string, array{state: string, files?: int, bytes?: int, deleted?: int, items?: int|null}>}|null} `inventory`, once done: the archive's `manifest.json`, its `sha256:<hex>` and size (`plans/phase_112.md` `112.1n`). `baseline_digest`, once done: the next baseline's digest, which the cloud checks the chain against (`105.9az`).
	 */
	public static function run_tick( string $site_backup_id, ?array $state, float $deadline, bool $is_incremental = false ): array {
		// A walk paused by a plugin build older than the append-only writer has
		// a `ZipArchive`-built archive and no writer state; it starts over, as
		// does one whose manifest streams lost committed lines.
		if ( null === $state || ! isset( $state['zip'], $state['manifest_bytes'], $state['next_baseline_bytes'] ) || ! self::cut_back_manifests( $state ) ) {
			$state = self::initial_state( $site_backup_id );
		}

		Brawnbase_Archive_Component_Resolver::reset_cache();

		// Loaded ONCE per tick, not once per file — a tick is one PHP
		// process/request, so nothing here can be cached across ticks
		// regardless (see this class's own docblock). An empty map when
		// `$is_incremental` is false is what makes the per-file branch below
		// a single code path for both modes rather than two that could drift.
		$baseline_map = $is_incremental ? Brawnbase_Archive_Baseline::load() : array();

		// Computed once per tick, not once per file/directory visited
		// (`/code-review high` finding, session `12.5b`) — neither the
		// merged exclusion-rule set nor the staging directory's resolved
		// real path can change mid-tick, so recomputing them on every
		// `should_skip()` call was pure repeated work on a large `wp-content`
		// tree.
		$exclusion_rules   = Brawnbase_Archive_Exclusions::active_rules();
		$real_staging_root = realpath( Brawnbase_Archive_Local_Paths::root() );

		$stored_extensions = Brawnbase_Zip_Append_Writer::stored_extensions();

		while ( microtime( true ) < $deadline ) {
			if ( array() === $state['pending_entries'] ) {
				if ( array() === $state['dir_queue'] ) {
					$finished = self::finalize( $state, $baseline_map, $is_incremental );
					$parts    = $finished['parts'];

					return array(
						'done'            => true,
						'state'           => null,
						'inventory'       => $finished['inventory'],
						// The cloud checks the chain against it (`105.9az`).
						'baseline_digest' => $finished['baseline_digest'],
						// What the archive holds, per part (`plans/phase_105.md`
						// `105.9g`). `null` for a walk resumed from a build that
						// kept no record of the folders it skipped: what it left
						// out cannot be told from the archive, so nothing is said.
						'contents'        => null !== $parts && isset( $state['switched_off'] )
							? array(
								'incremental' => $is_incremental,
								'parts'       => array_merge( $parts, array_fill_keys( $state['switched_off'], array( 'state' => self::PART_SWITCHED_OFF ) ) ),
							)
							: null,
					);
				}

				$state['current_dir']     = array_pop( $state['dir_queue'] );
				$state['pending_entries'] = self::list_directory_entries( $state['current_dir'] );

				continue;
			}

			$entry = array_shift( $state['pending_entries'] );

			$relative_path = '' === $state['current_dir'] ? $entry : $state['current_dir'] . '/' . $entry;
			$absolute_path = WP_CONTENT_DIR . '/' . $relative_path;

			if ( self::is_top_level_disabled_component( $state['current_dir'], $entry ) ) {
				// Recorded as it happens: a folder this walk never entered is
				// not one whose files were deleted (`finalize()`).
				if ( isset( $state['switched_off'] ) && ! in_array( $entry, $state['switched_off'], true ) ) {
					$state['switched_off'][] = $entry;
				}

				continue;
			}

			if ( self::should_skip( $relative_path, $absolute_path, $exclusion_rules, $real_staging_root ) ) {
				continue;
			}

			if ( is_dir( $absolute_path ) ) {
				$state['dir_queue'][] = $relative_path;

				continue;
			}

			if ( ! is_file( $absolute_path ) || ! is_readable( $absolute_path ) ) {
				continue;
			}

			list( $component, $version ) = Brawnbase_Archive_Component_Resolver::resolve( $relative_path );
			$size_bytes                  = (int) filesize( $absolute_path );
			$hash                        = 'sha256:' . hash_file( 'sha256', $absolute_path );

			if ( Brawnbase_Archive_Manifest_Diff::is_unchanged( $baseline_map, $relative_path, $size_bytes, $hash ) ) {
				$state['next_baseline_bytes'] += self::append_manifest_entry( $state['next_baseline_path'], $relative_path, $size_bytes, $hash, $component, $version );

				continue;
			}

			$zip_state = Brawnbase_Zip_Append_Writer::add_file( $state['zip'], $absolute_path, Brawnbase_Archive_Manifest_Format::entry_name( $relative_path ), $stored_extensions );

			if ( null === $zip_state ) {
				// The file vanished or became unreadable since it was listed.
				continue;
			}

			$state['zip']             = $zip_state;
			$state['manifest_bytes'] += self::append_manifest_entry( $state['manifest_path'], $relative_path, $size_bytes, $hash, $component, $version );
			if ( isset( $state['tally'], $state['tally_items'] ) ) {
				list( $state['tally'], $state['tally_items'] ) = self::count_written( $state['tally'], $state['tally_items'], $relative_path, $size_bytes, $is_incremental );
			}
			$state['next_baseline_bytes'] += self::append_manifest_entry( $state['next_baseline_path'], $relative_path, $size_bytes, $hash, $component, $version );
		}

		return array(
			'done'  => false,
			'state' => $state,
		);
	}

	/**
	 * Builds the initial walker state for a fresh run, discarding any
	 * leftover zip/manifest from a previous, unrelated run's local files.
	 *
	 * @param string $site_backup_id The run this capture belongs to.
	 * @return array{dir_queue: list<string>, current_dir: string|null, pending_entries: list<string>, zip_path: string, manifest_path: string, next_baseline_path: string, zip: array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int}, manifest_bytes: int, next_baseline_bytes: int, switched_off: list<string>, tally: array<string, array{files: int, bytes: int}>, tally_items: array<string, array<string, true>>}
	 */
	private static function initial_state( string $site_backup_id ): array {
		$manifest_path      = Brawnbase_Archive_Local_Paths::manifest_path( $site_backup_id );
		$next_baseline_path = Brawnbase_Archive_Local_Paths::next_baseline_manifest_path( $site_backup_id );

		foreach ( array( $manifest_path, $next_baseline_path ) as $scratch_path ) {
			if ( file_exists( $scratch_path ) ) {
				wp_delete_file( $scratch_path );
			}
		}

		$zip_path = Brawnbase_Archive_Local_Paths::zip_path( $site_backup_id );

		return array(
			'dir_queue'           => array( '' ),
			'current_dir'         => null,
			'pending_entries'     => array(),
			'zip_path'            => $zip_path,
			'manifest_path'       => $manifest_path,
			'next_baseline_path'  => $next_baseline_path,
			// Truncates any leftover archive from an unrelated earlier run.
			'zip'                 => Brawnbase_Zip_Append_Writer::begin( $zip_path, Brawnbase_Archive_Local_Paths::zip_directory_path( $site_backup_id ) ),
			// The manifest streams' committed lengths, kept like the zip's so a
			// tick that dies after appending lines it never saved cannot list a
			// file twice (`cut_back_manifests()`).
			'manifest_bytes'      => 0,
			'next_baseline_bytes' => 0,
			// The top-level folders this walk skipped because their switch was off.
			'switched_off'        => array(),
			// Each part's files and bytes as they went into the archive, and the
			// plugins and themes they belong to (`count_written()`), saved with
			// `manifest_bytes` so a replayed tick counts a file once.
			'tally'               => array(),
			'tally_items'         => array(),
		);
	}

	/**
	 * Cuts both NDJSON manifest streams back to their committed lengths. A tick
	 * that appended lines and then died before its state was saved is replayed
	 * from the earlier state, as the zip writer's own entries are, so those
	 * lines would otherwise be written twice.
	 *
	 * @param array{manifest_path: string, next_baseline_path: string, manifest_bytes: int, next_baseline_bytes: int} $state The walker's saved state.
	 * @return bool False when a stream is shorter than its committed length (its lines were lost) or the length is negative (corrupt state): the walk must start over.
	 */
	private static function cut_back_manifests( array $state ): bool {
		$streams = array(
			$state['manifest_path']      => $state['manifest_bytes'],
			$state['next_baseline_path'] => $state['next_baseline_bytes'],
		);

		foreach ( $streams as $path => $committed ) {
			clearstatcache( true, $path );
			$size = file_exists( $path ) ? (int) filesize( $path ) : 0;

			if ( $committed < 0 || $size < $committed ) {
				return false;
			}

			if ( $size === $committed ) {
				continue;
			}

			$handle = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- this run's own local scratch file; see this class's own docblock.
			$cut    = false !== $handle && ftruncate( $handle, $committed );

			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}

			if ( ! $cut ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Lists one directory's immediate children (relative to `wp-content`).
	 *
	 * @param string $relative_dir The directory to list, relative to `wp-content` (`''` for `wp-content` itself).
	 * @return list<string>
	 */
	private static function list_directory_entries( string $relative_dir ): array {
		$absolute = '' === $relative_dir ? WP_CONTENT_DIR : WP_CONTENT_DIR . '/' . $relative_dir;
		$entries  = @scandir( $absolute ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a directory that vanished or became unreadable mid-walk (a plugin deactivated and deleted concurrently, a permissions change) must not fatal a multi-hour capture; it is simply skipped, same posture as the unreadable-file check below.

		if ( false === $entries ) {
			return array();
		}

		return array_values( array_diff( $entries, array( '.', '..' ) ) );
	}

	/**
	 * Whether `$entry` is one of the three component-toggleable top-level
	 * `wp-content` directories AND its `brawnbase_capture_components` toggle
	 * is off. Only applies at the `wp-content` root itself — `$current_dir`
	 * being `''` is exactly that.
	 *
	 * **Deliberately the three folder components, not a loop over every
	 * `CAPTURE_COMPONENT_KEYS` entry** (`/code-review high` finding, session
	 * `12.5b`): `database` gates a whole SEPARATE phase this class never runs
	 * ({@see Brawnbase_Archive_Orchestrator::advance()}'s own `database`
	 * check).
	 *
	 * @param string|null $current_dir The directory currently being listed, relative to `wp-content`.
	 * @param string      $entry       The directory entry under consideration.
	 */
	private static function is_top_level_disabled_component( ?string $current_dir, string $entry ): bool {
		if ( '' !== $current_dir ) {
			return false;
		}

		$component_for_directory = array(
			'plugins' => 'plugins',
			'themes'  => 'themes',
			'uploads' => 'uploads',
		);

		if ( ! isset( $component_for_directory[ $entry ] ) ) {
			return false;
		}

		$enabled = Brawnbase_Settings_Page::capture_components_option();

		return empty( $enabled[ $component_for_directory[ $entry ] ] );
	}

	/**
	 * Exclusion-rule and self-protection checks shared by files and
	 * directories alike.
	 *
	 * @param string             $relative_to_content The candidate path, relative to `wp-content`.
	 * @param string             $absolute_path       The candidate path's absolute filesystem location.
	 * @param array<int, string> $exclusion_rules    The merged default + site-owned rules, computed once per {@see self::run_tick()} call.
	 * @param string|false       $real_staging_root   `realpath()` of the archiver's own staging directory, computed once per {@see self::run_tick()} call.
	 */
	private static function should_skip( string $relative_to_content, string $absolute_path, array $exclusion_rules, $real_staging_root ): bool {
		$relative_to_root = 'wp-content/' . $relative_to_content;

		if ( Brawnbase_Archive_Exclusions::is_excluded( $relative_to_root, $exclusion_rules ) ) {
			return true;
		}

		// This plugin's own staging directory ({@see Brawnbase_Archive_Local_Paths})
		// is placed outside `wp-content` by default, but a host that filters
		// `brawnbase_archive_working_directory` back inside it must not have
		// the archiver try to zip its own half-written output into itself.
		$real_target = realpath( $absolute_path );

		if ( false !== $real_staging_root && false !== $real_target && ( $real_target === $real_staging_root || str_starts_with( $real_target, $real_staging_root . DIRECTORY_SEPARATOR ) ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Appends one file's entry to an NDJSON manifest scratch file — used for
	 * BOTH `manifest_path` (only changed/new files) and `next_baseline_path`
	 * (every visited file, Phase 12 session 12.7), which is why the entry
	 * shape carries no "was this changed" flag of its own: which stream a
	 * given call writes to already answers that.
	 *
	 * @param string      $manifest_path       The NDJSON scratch file to append to.
	 * @param string      $relative_to_content The file's path relative to `wp-content`.
	 * @param int         $size_bytes          The file's current size.
	 * @param string      $hash                The file's current `sha256:<hex>` hash.
	 * @param string      $component           {@see Brawnbase_Archive_Component_Resolver::resolve()}'s own first return value.
	 * @param string|null $version        {@see Brawnbase_Archive_Component_Resolver::resolve()}'s own second return value.
	 * @return int The bytes appended, which the caller adds to the stream's committed length.
	 *
	 * @throws RuntimeException If the line was not written whole (a full disk): a torn line would be committed.
	 */
	private static function append_manifest_entry( string $manifest_path, string $relative_to_content, int $size_bytes, string $hash, string $component, ?string $version ): int {
		$entry = Brawnbase_Archive_Manifest_Format::encode_path( $relative_to_content ) + array(
			'sizeBytes' => $size_bytes,
			'hash'      => $hash,
			'component' => $component,
			'version'   => $version,
		);

		$line = wp_json_encode( $entry ) . "\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- appends one manifest line to this run's own local scratch file; see this class's own docblock.
		if ( strlen( $line ) !== file_put_contents( $manifest_path, $line, FILE_APPEND | LOCK_EX ) ) {
			throw new RuntimeException( esc_html( 'Brawnbase: unable to append to the archive manifest.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		return strlen( $line );
	}

	/**
	 * Assembles the final `manifest.json` (streamed from the accumulated
	 * NDJSON scratch file, never held whole in memory - the same reasoning
	 * as the rest of this class) and adds it as the archive's last entry.
	 *
	 * **This is the one non-resumable step in the whole walk**, and
	 * deliberately so: assembling + closing the zip here touches every byte
	 * of the manifest in one pass, with no cross-tick suspend point. Raising
	 * the time limit here (best-effort; some hosts disable `set_time_limit()`)
	 * is the honest trade-off: every OTHER part of this capture - the part
	 * actually proportional to "how many files does this site have," which
	 * is where a shared host's own execution-time ceiling really bites -
	 * stays fully resumable; this one step is proportional only to the
	 * manifest's own size, which is small relative to the archive itself.
	 * It is repeatable, though: run again from the same state (a tick that
	 * finished here but died before the orchestrator saved the result), it
	 * writes the same archive, because the zip writer cuts its files back to
	 * their committed lengths and nothing it reads is deleted here.
	 *
	 * **`$baseline_map` is what turns "which paths did this walk visit" into
	 * `deleted`** (Phase 12 session 12.7): every key in `$baseline_map` that
	 * `next_baseline_path` never mentions is a path the PREVIOUS run knew
	 * about and this one did not find — genuinely removed on the source
	 * site, not merely unchanged. Computed here rather than during the walk
	 * itself, because "what never showed up" can only be known once the walk
	 * is genuinely complete.
	 *
	 * Does NOT compute the resulting archive's size/checksum or touch
	 * {@see Brawnbase_Archive_Run_State}. Both artifacts this whole archiver
	 * produces (this one and {@see Brawnbase_Database_Dumper}'s dump) hand a
	 * finished local file to the identical "start uploading it" transition,
	 * so that transition - including the whole-file checksum
	 * `ArchiveIngest::initiate()` needs - is
	 * {@see Brawnbase_Archive_Orchestrator}'s job, done once, not duplicated
	 * per producer. Committing the walk's OWN "next baseline" scratch file
	 * into {@see Brawnbase_Archive_Baseline}'s persisted location is
	 * likewise the orchestrator's job, and only once the files upload this
	 * walk feeds is confirmed complete — never here, where nothing has been
	 * uploaded yet.
	 *
	 * @param array{zip_path: string, manifest_path: string, next_baseline_path: string, zip: array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int}, manifest_bytes: int, next_baseline_bytes: int} $state The walker's own final state (dir_queue/pending_entries both drained).
	 * @param array<string, array{sizeBytes: int, hash: string}>                                                                                                                                                                                        $baseline_map The map this tick loaded at its own start.
	 * @param bool                                                                                                                                                                                                                                      $is_incremental Whether this walk captured only what changed since the baseline.
	 * @return array{parts: array<string, array{state: string, files: int, bytes: int, deleted: int, items: int|null}>|null, inventory: array{sha256: string, size_bytes: int}|null, baseline_digest: string|null} `parts`: each part the archive holds (`plans/phase_105.md` `105.9g`), counted as each file went in, or `null` for a walk resumed from a build that did not count. `inventory`: `manifest.json` as the archive holds it, its `sha256:<hex>` and size, or null when it could not be read. `baseline_digest`: {@see Brawnbase_Archive_Baseline::digest_of()} of the next baseline (`105.9az`).
	 *
	 * @throws RuntimeException If manifest.json cannot be added or the archive cannot be finished.
	 */
	private static function finalize( array $state, array $baseline_map, bool $is_incremental = false ): array {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- best-effort only; disabled on some hosts, in which case this step simply runs under whatever ceiling the host already enforces.
		}

		$switched_off  = self::switched_off_folders( $state );
		$deleted_paths = self::without_switched_off_folders(
			Brawnbase_Archive_Manifest_Diff::deleted_paths( $baseline_map, self::visited_paths( $state['next_baseline_path'] ) ),
			$switched_off
		);

		// After the diff above, which must see only what this walk visited.
		self::carry_forward_switched_off_folders( $state, $baseline_map, $switched_off );

		$manifest_json_path = self::write_manifest_json( $state['manifest_path'], $deleted_paths );

		$zip_state = Brawnbase_Zip_Append_Writer::add_file( $state['zip'], $manifest_json_path, Brawnbase_Archive_Manifest_Format::INVENTORY_NAME );

		if ( null === $zip_state ) {
			throw new RuntimeException( esc_html( 'Brawnbase: unable to add manifest.json to the archive.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		Brawnbase_Zip_Append_Writer::finish( $zip_state );

		// The site's own record of what this archive lists (`plans/phase_112.md`
		// `112.1n`): a per-file restore checks the cloud's file list against it.
		// One that cannot be read is never recorded as if it were.
		$hash      = hash_file( 'sha256', $manifest_json_path );
		$inventory = false === $hash ? null : array(
			'sha256'     => 'sha256:' . $hash,
			'size_bytes' => (int) filesize( $manifest_json_path ),
		);

		wp_delete_file( $manifest_json_path );

		// The NDJSON streams are deliberately NOT deleted here. A tick that
		// finishes the archive but dies before the orchestrator saves the
		// result runs this method again from the same state; with
		// `manifest_path` gone, `cut_back_manifests()` would find it short and
		// walk the whole site again rather than resume. `next_baseline_path`
		// survives until the orchestrator commits it. Both go with the run's
		// `Brawnbase_Archive_Local_Paths::purge()`.

		// What this run leaves the site with once its upload is confirmed,
		// the switched-off folders' carried entries included, digested for the
		// cloud's chain check (`plans/phase_105.md` `105.9az`). Without one the
		// cloud checks nothing for this backup, so the log says why.
		$baseline_digest = Brawnbase_Archive_Baseline::digest_of( $state['next_baseline_path'] );

		if ( null === $baseline_digest ) {
			self::log_archive_message( 'the next baseline lists a file this site could not hash or a line it could not read, so this backup sends no digest and the cloud does not check its chain.' );
		}

		return array(
			'parts'           => self::parts_of( $state, $deleted_paths, $is_incremental ),
			'inventory'       => $inventory,
			'baseline_digest' => $baseline_digest,
		);
	}

	/**
	 * The top-level folders this walk left out because their switch was off.
	 * A walk resumed from a build that kept no record falls back to the
	 * folders switched off now, the nearest answer there is.
	 *
	 * @param array<string, mixed> $state The walker's final state.
	 * @return list<string>
	 */
	private static function switched_off_folders( array $state ): array {
		if ( isset( $state['switched_off'] ) && is_array( $state['switched_off'] ) ) {
			return array_values( array_filter( $state['switched_off'], 'is_string' ) );
		}

		return array_values(
			array_filter(
				self::FOLDER_PARTS,
				static fn ( string $folder ): bool => self::is_top_level_disabled_component( '', $folder )
			)
		);
	}

	/**
	 * Copies the baseline's entries for each folder this walk left out into
	 * the next baseline, unchanged.
	 *
	 * Without them the next baseline forgot the folder: a file deleted there
	 * while its switch was off was then in neither the next run's files nor
	 * its `deleted`, so replaying the chain brought it back, and switching
	 * the folder on again re-uploaded all of it (`/code-review high` on
	 * `105.9g`). Kept, the folder reads as it was at the last capture until a
	 * walk enters it again and diffs against it.
	 *
	 * Appended past `next_baseline_bytes`, which this state does not advance,
	 * so a replay of this step after a tick that died is cut back by
	 * `cut_back_manifests()` and written once.
	 *
	 * @param array<string, mixed>                               $state        The walker's final state.
	 * @param array<string, array{sizeBytes: int, hash: string}> $baseline_map The previous run's manifest, keyed by path.
	 * @param array<int, string>                                 $switched_off The folders left out.
	 */
	private static function carry_forward_switched_off_folders( array $state, array $baseline_map, array $switched_off ): void {
		if ( array() === $switched_off || array() === $baseline_map ) {
			return;
		}

		foreach ( $baseline_map as $path => $known ) {
			$path = (string) $path;

			if ( ! in_array( self::part_of( $path ), $switched_off, true ) ) {
				continue;
			}

			list( $component, $version ) = Brawnbase_Archive_Component_Resolver::resolve( $path );
			self::append_manifest_entry( (string) $state['next_baseline_path'], $path, (int) $known['sizeBytes'], (string) $known['hash'], $component, $version );
		}
	}

	/**
	 * Counts one file into its part as it goes into the archive
	 * (`plans/phase_105.md` `105.9g`): files and bytes, and on a whole
	 * capture the plugin or theme it belongs to. The caller skips a state
	 * from a build that did not count, which then reports nothing.
	 *
	 * @param array<string, array{files: int, bytes: int}> $tally               Files and bytes so far, by part.
	 * @param array<string, array<string, true>>           $tally_items         The plugins and themes seen so far, by part.
	 * @param string                                       $relative_to_content The file's path relative to `wp-content`.
	 * @param int                                          $size_bytes          Its size.
	 * @param bool                                         $is_incremental      Whether this walk captures only what changed.
	 * @return array{0: array<string, array{files: int, bytes: int}>, 1: array<string, array<string, true>>} The two counts, with this file in them.
	 */
	private static function count_written( array $tally, array $tally_items, string $relative_to_content, int $size_bytes, bool $is_incremental ): array {
		$part = self::part_of( $relative_to_content );

		$tally[ $part ]           = $tally[ $part ] ?? array(
			'files' => 0,
			'bytes' => 0,
		);
		$tally[ $part ]['files'] += 1;
		$tally[ $part ]['bytes'] += $size_bytes;

		$item = $is_incremental ? null : self::item_of( $part, $relative_to_content );

		if ( null !== $item ) {
			$tally_items[ $part ][ $item ] = true;
		}

		return array( $tally, $tally_items );
	}

	/**
	 * Each part the archive holds, from the counts kept as files went in and
	 * the deletions this delta lists; `null` when this walk did not count.
	 *
	 * @param array<string, mixed> $state          The walker's final state.
	 * @param array<int, string>   $deleted_paths  What this delta lists as deleted.
	 * @param bool                 $is_incremental Whether the counts are changes, which leaves the plugin and theme counts out.
	 * @return array<string, array{state: string, files: int, bytes: int, deleted: int, items: int|null}>|null
	 */
	private static function parts_of( array $state, array $deleted_paths, bool $is_incremental ): ?array {
		if ( ! isset( $state['tally'], $state['tally_items'] ) || ! is_array( $state['tally'] ) || ! is_array( $state['tally_items'] ) ) {
			return null;
		}

		$parts = array();

		foreach ( $state['tally'] as $part => $counted ) {
			$parts[ (string) $part ]          = self::empty_part();
			$parts[ (string) $part ]['files'] = (int) ( $counted['files'] ?? 0 );
			$parts[ (string) $part ]['bytes'] = (int) ( $counted['bytes'] ?? 0 );
		}

		foreach ( $deleted_paths as $deleted_path ) {
			$part = self::part_of( $deleted_path );

			$parts[ $part ]             = $parts[ $part ] ?? self::empty_part();
			$parts[ $part ]['deleted'] += 1;
		}

		foreach ( array_keys( $parts ) as $part ) {
			$parts[ $part ]['items'] = ! $is_incremental && in_array( $part, self::COUNTED_ITEM_PARTS, true )
				? count( (array) ( $state['tally_items'][ $part ] ?? array() ) )
				: null;
		}

		return $parts;
	}

	/**
	 * `$deleted_paths` without the files of a folder this walk left out
	 * because its switch was off.
	 *
	 * An incremental walk that skips `uploads` never visits a file in it, so
	 * the set difference listed every upload as deleted since the baseline,
	 * and a restore applies a delta's `deleted` list
	 * ({@see Brawnbase_Restore_Unpacker}): switching *Uploads* off and then
	 * restoring the latest backup removed every upload from the site (found
	 * during `plans/phase_105.md` `105.9g`). A folder left out is unknown to
	 * this delta, not empty, so the chain's earlier copy stands.
	 *
	 * @param array<int, string> $deleted_paths Paths the baseline had that this walk did not find.
	 * @param array<int, string> $switched_off  The folders this walk left out ({@see self::switched_off_folders()}).
	 * @return list<string>
	 */
	private static function without_switched_off_folders( array $deleted_paths, array $switched_off ): array {
		if ( array() === $switched_off ) {
			return array_values( $deleted_paths );
		}

		return array_values(
			array_filter(
				$deleted_paths,
				static fn ( string $path ): bool => ! in_array( self::part_of( $path ), $switched_off, true )
			)
		);
	}

	/**
	 * Every path recorded in `$next_baseline_path` — i.e. every file THIS
	 * walk actually visited, changed or not.
	 *
	 * @param string $next_baseline_path This run's own "next baseline" NDJSON scratch file.
	 * @return list<string>
	 */
	private static function visited_paths( string $next_baseline_path ): array {
		if ( ! file_exists( $next_baseline_path ) ) {
			return array();
		}

		$handle = fopen( $next_baseline_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming this run's own local scratch file; see this class's own docblock.

		if ( false === $handle ) {
			return array();
		}

		$paths = array();

		while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$line = trim( $line );

			if ( '' === $line ) {
				continue;
			}

			$path = Brawnbase_Archive_Manifest_Format::decode_path( json_decode( $line, true ) );

			if ( null !== $path ) {
				$paths[] = $path;
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $paths;
	}

	/**
	 * Streams the NDJSON scratch file into a single `manifest.json` document
	 * (`{"schemaVersion":3,"generatedAt":"...","files":[...],"deleted":[...]}`,
	 * one item a line, laid out per
	 * {@see Brawnbase_Archive_Manifest_Format::inventory_head()}),
	 * one line at a time — never holding more than one FILE entry in memory
	 * regardless of the manifest's total size. `$deleted_paths` is held whole
	 * (a plain list of strings, typically small relative to the file count)
	 * and written as its own trailing JSON array.
	 *
	 * @param string             $ndjson_path   The run's accumulated NDJSON manifest scratch file (changed/new files only).
	 * @param array<int, string> $deleted_paths Paths the previous baseline had that this walk did not find.
	 *
	 * @throws RuntimeException If either scratch file cannot be opened.
	 */
	private static function write_manifest_json( string $ndjson_path, array $deleted_paths ): string {
		$json_path = Brawnbase_Archive_Local_Paths::json_copy_of( $ndjson_path );

		$write = fopen( $json_path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming this run's own local scratch files; see this class's own docblock.

		if ( false === $write ) {
			throw new RuntimeException( esc_html( 'Brawnbase: unable to assemble manifest.json.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		$head = Brawnbase_Archive_Manifest_Format::inventory_head( gmdate( 'c' ) ) . "\n";

		fwrite( $write, $head ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$first = true;

		// A site whose walk excluded/found nothing changed never created the
		// NDJSON scratch file at all — an empty `"files":[]` is the correct
		// manifest for that capture, not an error.
		if ( file_exists( $ndjson_path ) ) {
			$read = fopen( $ndjson_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( false === $read ) {
				fclose( $write ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

				throw new RuntimeException( esc_html( 'Brawnbase: unable to assemble manifest.json.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
			}

			while ( false !== ( $line = fgets( $read ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				$line = trim( $line );

				if ( '' === $line ) {
					continue;
				}

				// One item a line: each after the first ends the line before it.
				$line  = ( $first ? '' : ",\n" ) . $line;
				$first = false;

				fwrite( $write, $line ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}

			fclose( $read ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		$deleted = array_map(
			static fn ( string $path ): string => (string) wp_json_encode( Brawnbase_Archive_Manifest_Format::encode_deleted_path( $path ) ),
			array_values( $deleted_paths )
		);

		$tail = ( $first ? '' : "\n" ) . Brawnbase_Archive_Manifest_Format::INVENTORY_DELETED_LINE . "\n" . ( array() === $deleted ? '' : implode( ",\n", $deleted ) . "\n" ) . Brawnbase_Archive_Manifest_Format::INVENTORY_END_LINE;

		fwrite( $write, $tail ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $write ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $json_path;
	}

	/**
	 * A part this walk captured, before anything is counted into it.
	 *
	 * @return array{state: string, files: int, bytes: int, deleted: int, items: int|null}
	 */
	private static function empty_part(): array {
		return array(
			'state'   => self::PART_INCLUDED,
			'files'   => 0,
			'bytes'   => 0,
			'deleted' => 0,
			'items'   => null,
		);
	}

	/**
	 * Which part a path relative to `wp-content` belongs to: one of the three
	 * folders a switch can leave out, or `others` for everything else in
	 * `wp-content` (`languages`, `mu-plugins`, a cache a site keeps), the
	 * name UpdraftPlus gives the same set.
	 *
	 * @param string $relative_to_content A path relative to `wp-content`.
	 */
	private static function part_of( string $relative_to_content ): string {
		$top = explode( '/', $relative_to_content, 2 )[0];

		return in_array( $top, self::FOLDER_PARTS, true ) && str_contains( $relative_to_content, '/' ) ? $top : self::PART_OTHERS;
	}

	/**
	 * The plugin or theme a file belongs to, for the count of each: the
	 * folder under `plugins/` or `themes/`, or a single-file plugin's own
	 * file. `null` for any other part, and for the `index.php` WordPress
	 * keeps in those folders, which is no plugin.
	 *
	 * @param string $part                A part from {@see self::part_of()}.
	 * @param string $relative_to_content The file's path relative to `wp-content`.
	 */
	private static function item_of( string $part, string $relative_to_content ): ?string {
		if ( ! in_array( $part, self::COUNTED_ITEM_PARTS, true ) ) {
			return null;
		}

		$segments = explode( '/', $relative_to_content );

		if ( count( $segments ) > 2 ) {
			return $segments[1];
		}

		return 'plugins' === $part && str_ends_with( $segments[1], '.php' ) && 'index.php' !== $segments[1] ? $segments[1] : null;
	}
}
