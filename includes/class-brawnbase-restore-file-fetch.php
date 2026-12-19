<?php
/**
 * A per-file restore's second step: fetch each file the check did not keep, by range or from its whole archive.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-file-list.php';
require_once __DIR__ . '/class-brawnbase-restore-file-check.php';
require_once __DIR__ . '/class-brawnbase-restore-zip-entry.php';
require_once __DIR__ . '/class-brawnbase-restore-swap.php';

/**
 * `plans/phase_105.md` `105.9ae`: what {@see Brawnbase_Restore_File_Check}
 * did not keep is fetched straight from storage, never through Brawnbase's
 * servers (`docs/adr/0037`).
 *
 * **By range, neighbours joined.** The fetch list is in archive order, so a
 * changed plugin's files sit side by side; entries of one archive whose spans
 * are within `joinGapBytes` of each other are fetched as one run with
 * {@see Brawnbase_Restore_Downloader}'s ranged reads, then each entry is
 * written by {@see Brawnbase_Restore_Zip_Entry}, which refuses anything that
 * is not exactly the backup's file.
 *
 * **Whole, past the cloud's share.** An archive the check needs more than
 * `wholeLinkPercent` of is downloaded whole and checksum-verified, as today,
 * and its entries read from the local copy. So is an archive whose storage
 * ignores `Range`, and one whose run failed twice: a truncated or tampered
 * range is refused, fetched once more, then replaced by the whole archive.
 *
 * Resumable: the state holds a byte cursor into the fetch list and the run in
 * progress, whose bytes on disk are the downloader's own resume point.
 *
 * **Stopped, not retried, when it would fail again** (`plans/phase_112.md`
 * `112.1l`): a storage host WordPress refuses (`112.1h`) is refused for the
 * whole archive too, and a tick that cannot use WordPress's filesystem cannot
 * write a file, as the swap of a whole-archive restore cannot move one, which
 * ends its restore as `files_not_unpacked`, the reason this one gives too;
 * either ends the restore with its reason (`failed`).
 *
 * @phpstan-type Outcome array{status: 'continue'|'done'|'fallback'|'url_stale'|'failed', state: array<string, mixed>, link?: int, reason?: string, message?: string, download?: array<string, mixed>}
 */
final class Brawnbase_Restore_File_Fetch {

	use Brawnbase_Archive_Log;

	/**
	 * The most bytes one run spans. A single entry larger than this is a run
	 * of its own, downloaded in the downloader's chunks.
	 */
	private const RUN_MAX_BYTES = 64 * 1024 * 1024;

	/**
	 * How many times one run is fetched before its archive is downloaded whole.
	 */
	private const MAX_RUN_ATTEMPTS = 2;

	/**
	 * This tick's WordPress filesystem, asked for once by {@see self::run_tick()}
	 * (`112.1l`): asking core for the method writes a probe file into
	 * wp-content each time, so once per fetched file would be per-item work.
	 *
	 * @var WP_Filesystem_Base|null
	 */
	private static ?WP_Filesystem_Base $filesystem = null;

	/**
	 * This tick's staging folder, with its trailing slash, found once by
	 * {@see self::run_tick()}: making sure of the scratch folder checks its
	 * owner and writes a probe file there each time.
	 *
	 * @var string
	 */
	private static string $staging = '';

	/**
	 * Whether this tick's list was checked against the site's own
	 * inventories, set by {@see self::run_tick()}.
	 *
	 * @var bool
	 */
	private static bool $verified = false;

	/**
	 * Fetches as much as fits before `$deadline`.
	 *
	 * @param array<string, mixed> $state    The restore's run state.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return Outcome
	 */
	public static function run_tick( array $state, float $deadline ): array {
		$backup_id  = (string) $state['backup_id'];
		$chain      = Brawnbase_Restore_File_Check::chain( $state );
		$filesystem = Brawnbase_Restore_Swap::filesystem();

		if ( is_wp_error( $filesystem ) ) {
			return self::failed( $state, 'files_not_unpacked', $filesystem->get_error_message() );
		}

		$fetch = self::open_fetch_list( $backup_id );

		if ( false === $fetch ) {
			// Nothing to fetch leaves no fetch list behind only when the check
			// kept every file.
			return 0 === (int) ( $state['per_file']['to_fetch'] ?? 0 )
				? self::done( $state )
				: Brawnbase_Restore_File_Check::fallback( $state, 'fetch_list_unavailable' );
		}

		self::$filesystem = $filesystem;
		self::$staging    = trailingslashit( Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id ) );
		self::$verified   = is_array( $state['inventories'] ?? null );

		try {
			while ( microtime( true ) < $deadline ) {
				$step = null === ( $state['per_file']['run'] ?? null )
					? self::next( $state, $fetch, $chain, $deadline )
					: self::advance_run( $state, $fetch, $chain, $deadline );

				if ( 'next' !== $step['status'] ) {
					return $step;
				}

				$state = $step['state'];
			}
		} finally {
			self::close_fetch_list( $fetch );
		}

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Takes the next entry: written from its whole archive when that link is
	 * whole, else the start of a run.
	 *
	 * @param array<string, mixed>                            $state    The run state.
	 * @param resource                                        $fetch    The fetch list.
	 * @param list<array{checksum: mixed, size_bytes: mixed}> $chain    The chain.
	 * @param float                                           $deadline A `microtime( true )` value.
	 * @return array{status: 'next'|'continue'|'done'|'fallback'|'url_stale'|'failed', state: array<string, mixed>, link?: int, reason?: string, message?: string, download?: array<string, mixed>}
	 */
	private static function next( array $state, $fetch, array $chain, float $deadline ): array {
		$offset = (int) $state['per_file']['fetch_offset'];

		fseek( $fetch, $offset );

		$line = Brawnbase_Restore_File_List::read_line( $fetch );

		if ( null === $line ) {
			return self::done( $state );
		}

		$entry = Brawnbase_Restore_File_List::entry( $line, $chain );

		if ( null === $entry ) {
			return Brawnbase_Restore_File_Check::fallback( $state, 'fetch_list_unreadable' );
		}

		$link = $entry['link'];

		if ( ! empty( $state['per_file']['whole'][ $link ] ) ) {
			$whole = self::whole_link( $state, $link, $deadline );

			if ( 'ready' !== $whole['status'] ) {
				return $whole;
			}

			$state = $whole['state'];

			if ( ! self::write_from( (string) $state['files_chain'][ $link ]['local_path'], $entry['offset'], $entry ) ) {
				return Brawnbase_Restore_File_Check::fallback( $state, 'archive_entry_not_verified' );
			}

			$state['per_file']['fetch_offset'] = (int) ftell( $fetch );

			return array(
				'status' => 'next',
				'state'  => $state,
			);
		}

		$state['per_file']['run'] = self::plan_run( $state, $fetch, $chain, $entry, $offset );

		$run_path = Brawnbase_Restore_Local_Paths::fetch_run_path( (string) $state['backup_id'] );

		if ( file_exists( $run_path ) ) {
			wp_delete_file( $run_path );
		}

		return array(
			'status' => 'next',
			'state'  => $state,
		);
	}

	/**
	 * A run starting at `$first`: it and every following entry of the same
	 * archive whose span starts within the join gap of the run's end, up to
	 * {@see self::RUN_MAX_BYTES}.
	 *
	 * @param array<string, mixed>                            $state  The run state.
	 * @param resource                                        $fetch  The fetch list, just past `$first`'s line.
	 * @param list<array{checksum: mixed, size_bytes: mixed}> $chain  The chain.
	 * @param array{link: int, offset: int, end: int}         $first  The run's first entry.
	 * @param int                                             $offset `$first`'s line in the fetch list.
	 * @return array<string, mixed>
	 */
	private static function plan_run( array $state, $fetch, array $chain, array $first, int $offset ): array {
		$start  = $first['offset'];
		$end    = $first['end'];
		$count  = 1;
		$needed = $first['end'] - $first['offset'];
		$next   = (int) ftell( $fetch );
		$gap    = (int) $state['per_file']['join_gap_bytes'];

		while ( true ) {
			$line = Brawnbase_Restore_File_List::read_line( $fetch );

			if ( null === $line ) {
				break;
			}

			$entry = Brawnbase_Restore_File_List::entry( $line, $chain );

			if (
				null === $entry
				|| $entry['link'] !== $first['link']
				|| $entry['offset'] < $end
				|| $entry['offset'] - $end > $gap
				|| $entry['end'] - $start > self::RUN_MAX_BYTES
			) {
				break;
			}

			$end     = $entry['end'];
			$needed += $entry['end'] - $entry['offset'];
			$next    = (int) ftell( $fetch );
			++$count;
		}

		return array(
			'link'     => $first['link'],
			'needed'   => $needed,
			'start'    => $start,
			'from'     => $offset,
			'next'     => $next,
			'count'    => $count,
			'written'  => 0,
			'attempts' => 0,
			'download' => array(
				'checksum'          => null,
				'size_bytes'        => $end - $start,
				'range_start'       => $start,
				'download_url'      => '',
				'local_path'        => Brawnbase_Restore_Local_Paths::fetch_run_path( (string) $state['backup_id'] ),
				'done'              => false,
				'checksum_failures' => 0,
			),
		);
	}

	/**
	 * Downloads the run's bytes, then writes its entries.
	 *
	 * @param array<string, mixed>                            $state    The run state.
	 * @param resource                                        $fetch    The fetch list.
	 * @param list<array{checksum: mixed, size_bytes: mixed}> $chain    The chain.
	 * @param float                                           $deadline A `microtime( true )` value.
	 * @return array{status: 'next'|'continue'|'done'|'fallback'|'url_stale'|'failed', state: array<string, mixed>, link?: int, reason?: string, message?: string, download?: array<string, mixed>}
	 */
	private static function advance_run( array $state, $fetch, array $chain, float $deadline ): array {
		/**
		 * The run in progress.
		 *
		 * @var array{link: int, needed: int, start: int, from: int, next: int, count: int, written: int, attempts: int, download: array<string, mixed>} $run
		 */
		$run  = $state['per_file']['run'];
		$link = $run['link'];

		if ( empty( $run['download']['done'] ) ) {
			// Always the chain's URL, which the orchestrator refreshes.
			$run['download']['download_url'] = (string) $state['files_chain'][ $link ]['download_url'];

			$result          = Brawnbase_Restore_Downloader::run_tick( $run['download'], $deadline );
			$run['download'] = $result['state'];

			if ( self::is_refused( $result ) ) {
				return self::failed( $state, 'files_not_downloaded', null, $result['state'] );
			}

			if ( $result['range_ignored'] || $result['failed'] ) {
				return self::to_whole( $state, $link );
			}

			$state['per_file']['run'] = $run;

			if ( $result['url_stale'] ) {
				return array(
					'status' => 'url_stale',
					'state'  => $state,
					'link'   => $link,
				);
			}

			if ( ! $result['done'] ) {
				return array(
					'status' => 'continue',
					'state'  => $state,
				);
			}
		}

		fseek( $fetch, $run['from'] );

		for ( $index = 0; $index < $run['count']; $index++ ) {
			$entry = Brawnbase_Restore_File_List::entry( Brawnbase_Restore_File_List::read_line( $fetch ), $chain );

			if ( null === $entry ) {
				return Brawnbase_Restore_File_Check::fallback( $state, 'fetch_list_unreadable' );
			}

			if ( $index < $run['written'] ) {
				continue;
			}

			if ( microtime( true ) >= $deadline ) {
				$state['per_file']['run'] = $run;

				return array(
					'status' => 'continue',
					'state'  => $state,
				);
			}

			if ( ! self::write_from( (string) $run['download']['local_path'], $entry['offset'] - $run['start'], $entry ) ) {
				self::log_archive_message( "a fetched range of archive {$link} did not hold the backup's file; fetching it again." );

				++$run['attempts'];

				if ( $run['attempts'] >= self::MAX_RUN_ATTEMPTS ) {
					return self::to_whole( $state, $link );
				}

				wp_delete_file( (string) $run['download']['local_path'] );

				$run['download']['done']  = false;
				$run['written']           = 0;
				$state['per_file']['run'] = $run;

				return array(
					'status' => 'next',
					'state'  => $state,
				);
			}

			++$run['written'];
		}

		wp_delete_file( (string) $run['download']['local_path'] );

		// The entries' own spans, never the gaps joined between them, so the
		// figure counts against the total the check set.
		$state['per_file']['fetched_bytes'] = (int) $state['per_file']['fetched_bytes'] + (int) $run['needed'];
		$state['per_file']['fetch_offset']  = $run['next'];
		$state['per_file']['run']           = null;

		return array(
			'status' => 'next',
			'state'  => $state,
		);
	}

	/**
	 * Downloads archive `$link` whole (or finds it already downloaded), as
	 * the whole-archive restore does.
	 *
	 * @param array<string, mixed> $state    The run state.
	 * @param int                  $link     The archive.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'ready'|'continue'|'fallback'|'url_stale'|'failed', state: array<string, mixed>, link?: int, reason?: string, message?: string, download?: array<string, mixed>}
	 */
	private static function whole_link( array $state, int $link, float $deadline ): array {
		if ( ! empty( $state['files_chain'][ $link ]['done'] ) ) {
			return array(
				'status' => 'ready',
				'state'  => $state,
			);
		}

		$result                        = Brawnbase_Restore_Downloader::run_tick( $state['files_chain'][ $link ], $deadline );
		$state['files_chain'][ $link ] = $result['state'];

		if ( self::is_refused( $result ) ) {
			return self::failed( $state, 'files_not_downloaded', null, $result['state'] );
		}

		if ( $result['failed'] ) {
			return Brawnbase_Restore_File_Check::fallback( $state, 'archive_not_downloaded' );
		}

		if ( $result['url_stale'] ) {
			return array(
				'status' => 'url_stale',
				'state'  => $state,
				'link'   => $link,
			);
		}

		if ( ! $result['done'] ) {
			return array(
				'status' => 'continue',
				'state'  => $state,
			);
		}

		$state['per_file']['fetched_bytes'] = (int) $state['per_file']['fetched_bytes'] + (int) $state['files_chain'][ $link ]['size_bytes'];

		return array(
			'status' => 'ready',
			'state'  => $state,
		);
	}

	/**
	 * Gives up on ranges for archive `$link`: it is downloaded whole, and the
	 * run's entries are written from that copy.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @param int                  $link  The archive.
	 * @return array{status: 'next', state: array<string, mixed>}
	 */
	private static function to_whole( array $state, int $link ): array {
		$run = $state['per_file']['run'];

		if ( is_array( $run ) && file_exists( (string) $run['download']['local_path'] ) ) {
			wp_delete_file( (string) $run['download']['local_path'] );
		}

		self::log_archive_message( "archive {$link} is downloaded whole instead of by range." );

		// The archive's whole size now stands in the total for what its
		// ranges would have needed.
		$state['per_file']['whole'][ $link ] = true;
		$state['per_file']['run']            = null;
		$state['per_file']['fetch_total']    = (int) $state['per_file']['fetch_total'] - (int) ( $state['per_file']['need'][ $link ] ?? 0 ) + (int) $state['files_chain'][ $link ]['size_bytes'];

		return array(
			'status' => 'next',
			'state'  => $state,
		);
	}

	/**
	 * Writes one entry into the staging folder from bytes on disk.
	 *
	 * @param string               $path     The file holding the entry's span.
	 * @param int                  $position Where the span starts in it.
	 * @param array<string, mixed> $entry    The list entry.
	 */
	private static function write_from( string $path, int $position, array $entry ): bool {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked below.

		if ( false === $handle ) {
			return false;
		}

		$ok = null !== self::$filesystem && Brawnbase_Restore_Zip_Entry::write( $handle, $position, $entry, self::$staging . $entry['path'], self::$filesystem, self::entry_names( (string) $entry['path'] ) );

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $ok;
	}

	/**
	 * The names a fetched entry's local header may carry (`plans/phase_112.md`
	 * `112.1n`): its path under `wp-content/`, the only layout an inventory
	 * the site recorded can have; or, for a backup the administrator
	 * confirmed without this site's record, also the bare path a schema 1 or
	 * 2 archive stored it under, since nothing on this site says which.
	 *
	 * @param string $path The entry's path, relative to `wp-content`.
	 * @return list<string>
	 */
	private static function entry_names( string $path ): array {
		$prefixed = Brawnbase_Archive_Manifest_Format::entry_name( $path );

		return self::$verified ? array( $prefixed ) : array( $prefixed, $path );
	}

	/**
	 * Whether a download stopped because WordPress refused its host
	 * (`plans/phase_112.md` `112.1h`): refused again on every try, and the
	 * whole archive names the same host.
	 *
	 * @param array{failed: bool, state: array<string, mixed>} $result {@see Brawnbase_Restore_Downloader::run_tick()}'s answer.
	 */
	private static function is_refused( array $result ): bool {
		return $result['failed'] && is_string( $result['state']['refused_host'] ?? null );
	}

	/**
	 * Ends the restore with its reason (`112.1l`): what stopped the fetch would
	 * stop it again on every try. Nothing on the site has changed yet.
	 *
	 * @param array<string, mixed>      $state    The run state.
	 * @param string                    $reason   One of `Brawnbase_Restore_Window::FAILURE_REASONS`.
	 * @param string|null               $message  What the administrator reads, or null for the orchestrator's own.
	 * @param array<string, mixed>|null $download The download WordPress refused, which names its host.
	 * @return array{status: 'failed', state: array<string, mixed>, reason: string, message?: string, download?: array<string, mixed>}
	 */
	private static function failed( array $state, string $reason, ?string $message = null, ?array $download = null ): array {
		$failed = array(
			'status' => 'failed',
			'state'  => $state,
			'reason' => $reason,
		);

		if ( null !== $message ) {
			$failed['message'] = $message;
		}

		if ( null !== $download ) {
			$failed['download'] = $download;
		}

		return $failed;
	}

	/**
	 * Opens the fetch list, the restore's own working file in the scratch
	 * folder, for reading (Vote 47's K-A, `plans/phase_112.md` `112.1l`).
	 *
	 * @param string $backup_id The backup being restored.
	 * @return resource|false
	 */
	private static function open_fetch_list( string $backup_id ) {
		return @fopen( Brawnbase_Restore_Local_Paths::fetch_list_path( $backup_id ), 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked by each caller; the restore's own working file.
	}

	/**
	 * Closes what {@see self::open_fetch_list()} opened.
	 *
	 * @param resource $fetch The fetch list.
	 */
	private static function close_fetch_list( $fetch ): void {
		fclose( $fetch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * The download's figures as they stand: what finished, plus what has
	 * arrived of the run or whole archive in progress, of the total.
	 *
	 * @param array<string, mixed> $state The restore's run state.
	 * @return array{done: int, total: int}
	 */
	public static function progress( array $state ): array {
		$check = is_array( $state['per_file'] ?? null ) ? $state['per_file'] : array();
		$done  = (int) ( $check['fetched_bytes'] ?? 0 );
		$run   = $check['run'] ?? null;

		if ( is_array( $run ) && is_string( $run['download']['local_path'] ?? null ) && file_exists( $run['download']['local_path'] ) ) {
			$done += min( (int) filesize( $run['download']['local_path'] ), (int) ( $run['needed'] ?? 0 ) );
		}

		foreach ( array_keys( array_filter( (array) ( $check['whole'] ?? array() ) ) ) as $link ) {
			$archive = $state['files_chain'][ $link ] ?? null;

			if ( is_array( $archive ) && empty( $archive['done'] ) && is_string( $archive['local_path'] ?? null ) && file_exists( $archive['local_path'] ) ) {
				$done += (int) filesize( $archive['local_path'] );
			}
		}

		$total = (int) ( $check['fetch_total'] ?? 0 );

		return array(
			'done'  => min( $done, $total ),
			'total' => $total,
		);
	}

	/**
	 * Every file is in the staging folder.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return array{status: 'done', state: array<string, mixed>}
	 */
	private static function done( array $state ): array {
		$state['per_file']['fetched_bytes'] = max( (int) ( $state['per_file']['fetched_bytes'] ?? 0 ), (int) ( $state['per_file']['fetch_total'] ?? 0 ) );

		return array(
			'status' => 'done',
			'state'  => $state,
		);
	}
}
