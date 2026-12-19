<?php
/**
 * Chunked, resumable download of one full-site restore artifact.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-handed-over-url.php';

/**
 * The download-side counterpart to {@see Brawnbase_Archive_Uploader} — same
 * tick-and-persist shape, opposite direction, and DELIBERATELY simpler:
 * `Modules\SiteBackup\Services\FullSiteRestoreAccessResolver`'s own docblock
 * records why the download side needs no multipart-session lifecycle at all
 * (restore has no quota to enforce and must never be gated), so this class
 * fetches ordinary HTTP `Range` chunks against ONE re-mintable presigned GET
 * URL rather than the upload side's begin/presign/complete dance.
 *
 * **Resumability is derived from the LOCAL FILE'S OWN SIZE, never from a
 * stored byte counter** — the same "read back from the authoritative source,
 * never trust a mirror" posture `ArchiveIngest::landedParts()`'s docblock
 * states for the upload side. A tick killed mid-write leaves a local file of
 * some real size; the next tick simply asks the filesystem how much is there
 * and resumes the `Range` request from exactly that offset, so there is
 * nothing to reconcile and nothing that can drift.
 *
 * **Never trusts the server's response code blindly.** A `Range` request MAY
 * come back `200` (the full body) instead of `206` (a partial one) if
 * whatever is serving the presigned URL does not honour `Range` for some
 * reason — handled explicitly below rather than assumed away, because
 * silently appending a full-body response to a partially-downloaded file
 * would produce a corrupt archive that still "completes".
 */
final class Brawnbase_Restore_Downloader {

	use Brawnbase_Archive_Log;

	/**
	 * How many bytes one `Range` request asks for. Bounded so a single tick's
	 * response body — buffered in memory, since `wp_safe_remote_get()`'s own
	 * `stream` mode always OVERWRITES its destination file rather than
	 * appending, which is unusable for a resumable download — stays a small,
	 * predictable size regardless of the artifact's total size.
	 */
	private const RANGE_CHUNK_BYTES = 20 * 1024 * 1024;

	/**
	 * A `Range` GET of up to {@see self::RANGE_CHUNK_BYTES} needs materially
	 * longer than an ordinary JSON call on a possibly slow connection —
	 * mirrors {@see Brawnbase_Archive_Uploader::PART_UPLOAD_TIMEOUT_SECONDS}'s
	 * own reasoning for the equivalent upload-side chunk.
	 */
	private const RANGE_TIMEOUT_SECONDS = 120;

	/**
	 * How many times {@see self::finish_if_verified()} may discard a
	 * checksum-mismatched download and restart it from byte zero before
	 * `run_tick()` reports a terminal failure instead of trying again.
	 *
	 * **This bounds only the checksum-mismatch loop.** A transient
	 * `wp_safe_remote_get()` error or an unexpected status return `not_done`
	 * and are bounded instead by {@see self::STALL_SECONDS} and
	 * {@see self::STALL_TICKS}, which count only ticks that add no byte: a
	 * slow or flaky shared host legitimately needs many WP-Cron ticks to work
	 * through a multi-gigabyte download, and any byte it adds starts the
	 * count again, so a restore that was always going to succeed, just
	 * slowly, is never cut off. A checksum that keeps failing is a different signal —
	 * `finish_if_verified()`'s own docblock already calls it "this class
	 * cannot vouch for" the bytes — repeating identically past a small number
	 * of attempts means the source is not going to start matching, and
	 * `/code-review high` (Phase 12.11) found that this class retried it
	 * forever with no operator-visible failure state at all.
	 */
	private const MAX_CHECKSUM_FAILURES = 3;

	/**
	 * How long a download may add no byte before {@see self::run_tick()}
	 * gives it up (`plans/phase_105.md` `105.10`, the 1.6.1 security pass's
	 * N-1). Before it, a download whose URL failed every time (the site
	 * disconnected, the backup deleted or expired mid-restore, storage
	 * answering 500) was retried every tick forever, and every backup
	 * yields to an open restore ({@see Brawnbase_Restore_Window::capture_must_yield()}),
	 * so the site took no backup again and its administrator had no way to
	 * stop it. An hour rides out a storage or cloud outage; the plugin's own
	 * bound on its own progress, not a copy of any cloud timer.
	 */
	private const STALL_SECONDS = 60 * 60;

	/**
	 * How many ticks in a row must add no byte, as well as
	 * {@see self::STALL_SECONDS} passing, before a download is given up: a
	 * site whose WP-Cron runs rarely is never failed by the clock alone, on
	 * the first tick after a quiet night.
	 */
	private const STALL_TICKS = 10;

	/**
	 * Advances one artifact's download by as much work as fits before `$deadline`.
	 *
	 * **A window of an archive** (`plans/phase_105.md` `105.9ae`): a state
	 * with `range_start` fetches `size_bytes` bytes from that offset, and one
	 * whose `checksum` is null is done once exactly that many bytes are on
	 * disk, since what it holds is checked entry by entry
	 * ({@see Brawnbase_Restore_Zip_Entry}). A server answering such a request
	 * with the whole object (`200`) cannot serve windows at all: that is
	 * `range_ignored`, and the caller downloads the archive whole instead.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own `DownloadState` shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{done: bool, failed: bool, state: array<string, mixed>, url_stale: bool, range_ignored: bool} `url_stale` tells the orchestrator to re-fetch a fresh presigned URL via the discovery endpoint before the next tick. `failed` is terminal — the orchestrator must stop retrying and report failure.
	 */
	public static function run_tick( array $state, float $deadline ): array {
		// Given up already: a later caller (a per-file restore falling back to
		// whole archives) never downloads it again only to fail again.
		if ( (int) ( $state['checksum_failures'] ?? 0 ) >= self::MAX_CHECKSUM_FAILURES ) {
			return self::result( $state, failed: true );
		}

		$before = self::local_size( $state['local_path'] );
		$result = self::advance( $state, $deadline );

		if ( $result['done'] || $result['failed'] ) {
			return $result;
		}

		$result['state'] = self::counted( $result['state'], $before );

		// Judged after this tick's own try, never on an earlier tick's word
		// alone: an outage that ended since is given its chance.
		if ( self::is_stalled( $result['state'] ) ) {
			self::log_archive_message( 'restore download added no byte in ' . (int) $result['state']['stalled_ticks'] . ' ticks since ' . gmdate( 'c', (int) $result['state']['stalled_since'] ) . ', giving up.' );

			return self::result( $result['state'], failed: true );
		}

		return $result;
	}

	/**
	 * Whether `$state`'s download has added no byte for {@see self::STALL_TICKS}
	 * ticks in a row and for {@see self::STALL_SECONDS}.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own `DownloadState` shape.
	 */
	private static function is_stalled( array $state ): bool {
		return (int) ( $state['stalled_ticks'] ?? 0 ) >= self::STALL_TICKS
			&& isset( $state['stalled_since'] )
			&& time() - (int) $state['stalled_since'] >= self::STALL_SECONDS;
	}

	/**
	 * `$state`, at any depth, without the count {@see self::counted()} keeps,
	 * so a caller asking whether a tick changed anything sees no change on a
	 * tick that only counted itself.
	 *
	 * @param array<array-key, mixed> $state A download state, or a state holding some.
	 * @return array<array-key, mixed>
	 */
	public static function without_stall_count( array $state ): array {
		unset( $state['stalled_ticks'], $state['stalled_since'] );

		foreach ( $state as $key => $value ) {
			if ( is_array( $value ) ) {
				$state[ $key ] = self::without_stall_count( $value );
			}
		}

		return $state;
	}

	/**
	 * `$state` with this tick counted: a tick that changed the local file's
	 * size (bytes added, or a mismatched download discarded to start again)
	 * clears the count, and one that did not adds to it.
	 *
	 * @param array<string, mixed> $state  The state the tick returned.
	 * @param int                  $before The local file's size before the tick.
	 * @return array<string, mixed>
	 */
	private static function counted( array $state, int $before ): array {
		if ( self::local_size( $state['local_path'] ) !== $before ) {
			unset( $state['stalled_ticks'], $state['stalled_since'] );

			return $state;
		}

		$state['stalled_ticks']   = (int) ( $state['stalled_ticks'] ?? 0 ) + 1;
		$state['stalled_since'] ??= time();

		return $state;
	}

	/**
	 * One tick's work, for {@see self::run_tick()}.
	 *
	 * @param array<string, mixed> $state    {@see Brawnbase_Restore_Run_State}'s own `DownloadState` shape.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{done: bool, failed: bool, state: array<string, mixed>, url_stale: bool, range_ignored: bool}
	 */
	private static function advance( array $state, float $deadline ): array {
		$downloaded = self::local_size( $state['local_path'] );
		$is_window  = array_key_exists( 'range_start', $state );
		$start      = max( 0, (int) ( $state['range_start'] ?? 0 ) );

		if ( $downloaded >= $state['size_bytes'] ) {
			return self::finish_if_verified( $state );
		}

		while ( $downloaded < $state['size_bytes'] && microtime( true ) < $deadline ) {
			$range_end = $start + min( $downloaded + self::RANGE_CHUNK_BYTES, $state['size_bytes'] ) - 1;
			$from      = $start + $downloaded;

			// Never more of the answer than the range asked for (`113.6`'s
			// security pass, finding C): the body is held in memory, so a
			// whole object answered by storage that ignores `Range` is cut
			// here, at one chunk, and refused below when it is larger
			// (`105.10`, N-1: a 200 the size of the archive ended each tick
			// on `memory_limit` at the same point, forever).
			$most = $range_end - $from + 1;

			// The URL is the cloud's, so WordPress's safe request refuses a
			// host on the site's own network (`plans/phase_112.md` `112.1h`),
			// as 6.9.6 does on an older core.
			$response = Brawnbase_Handed_Over_Url::backported_refusal( $state['download_url'] ) ?? wp_safe_remote_get(
				$state['download_url'],
				array(
					'timeout'             => self::RANGE_TIMEOUT_SECONDS,
					'redirection'         => Brawnbase_Handed_Over_Url::REDIRECTS,
					'headers'             => array( 'Range' => "bytes={$from}-{$range_end}" ),
					'limit_response_size' => $most,
				)
			);

			if ( is_wp_error( $response ) ) {
				// A refused URL is refused again on every try, and a fresh one
				// from the same cloud names the same host: stop, with a reason.
				if ( Brawnbase_Handed_Over_Url::is_refused( $state['download_url'] ) ) {
					self::log_archive_message( 'restore download refused: WordPress will not fetch from ' . Brawnbase_Handed_Over_Url::host( $state['download_url'] ) . ', a host on this site\'s own network or on a port it does not allow.' );

					// Named for the administrator's message; never the URL.
					$state['refused_host'] = Brawnbase_Handed_Over_Url::host( $state['download_url'] );

					return self::result( $state, failed: true );
				}

				self::log_archive_error( 'restore range download', $response );

				return self::not_done( $state, url_stale: false );
			}

			$status = wp_remote_retrieve_response_code( $response );
			$body   = wp_remote_retrieve_body( $response );

			if ( 206 === $status ) {
				if ( ! self::append( $state['local_path'], $body ) ) {
					return self::not_done( $state, url_stale: false );
				}
			} elseif ( 200 === $status && 0 === $downloaded && $is_window ) {
				self::log_archive_message( "restore range download got the whole object for a window at offset {$start}; this archive is downloaded whole instead." );

				return self::not_done( $state, url_stale: false, range_ignored: true );
			} elseif ( 200 === $status && 0 === $downloaded ) {
				// The server ignored `Range` and returned the whole object —
				// acceptable only as the FIRST write, treated as a
				// single-shot download rather than the first of many chunks,
				// and only where the whole object fits in the one chunk this
				// request may hold. A larger one is answered the same way on
				// every try, so it is given up, with a reason in the log.
				if ( (int) $state['size_bytes'] > self::RANGE_CHUNK_BYTES ) {
					self::log_archive_message( 'restore download got the whole object for an artifact of ' . (int) $state['size_bytes'] . ' bytes; storage that ignores Range cannot serve it in chunks, giving up.' );

					// Named for the administrator's message (the orchestrator's
					// `refused_download_message()`).
					$state['range_refused'] = true;

					return self::result( $state, failed: true );
				}

				if ( ! self::write_fresh( $state['local_path'], $body ) ) {
					return self::not_done( $state, url_stale: false );
				}
			} else {
				// A stale/expired presigned URL, or an unexpected status for
				// a resume in progress (a `200` here would mean silently
				// re-downloading from byte zero into an already-partial
				// file, which this class refuses to do) — either way, the
				// current URL cannot be trusted and the orchestrator must
				// mint a fresh one before the next tick.
				self::log_archive_message( "restore range download returned unexpected status {$status} at offset {$downloaded}." );

				return self::not_done( $state, url_stale: true );
			}

			$downloaded = self::local_size( $state['local_path'] );
		}

		if ( $downloaded >= $state['size_bytes'] ) {
			return self::finish_if_verified( $state );
		}

		return self::not_done( $state, url_stale: false );
	}

	/**
	 * The local file is exactly the expected size — verify its checksum
	 * before trusting it. A mismatch discards the file and restarts the
	 * download from byte zero rather than ever unpacking or importing bytes
	 * this class cannot vouch for — up to {@see self::MAX_CHECKSUM_FAILURES}
	 * times, past which this reports a terminal failure instead of trying
	 * again identically forever.
	 *
	 * @param array<string, mixed> $state {@see Brawnbase_Restore_Run_State}'s own `DownloadState` shape.
	 * @return array{done: bool, failed: bool, state: array<string, mixed>, url_stale: bool, range_ignored: bool}
	 */
	private static function finish_if_verified( array $state ): array {
		$verified = null === ( $state['checksum'] ?? null )
			? self::local_size( $state['local_path'] ) === (int) $state['size_bytes']
			: self::checksum_matches( $state['local_path'], (string) $state['checksum'] );

		if ( $verified ) {
			$state['done'] = true;

			return self::result( $state, done: true );
		}

		self::log_archive_message( "downloaded artifact failed checksum verification: {$state['local_path']}" );

		if ( file_exists( $state['local_path'] ) ) {
			wp_delete_file( $state['local_path'] );
		}

		$state['checksum_failures'] = ( $state['checksum_failures'] ?? 0 ) + 1;

		if ( $state['checksum_failures'] >= self::MAX_CHECKSUM_FAILURES ) {
			self::log_archive_message( "downloaded artifact failed checksum verification {$state['checksum_failures']} times in a row, giving up: {$state['local_path']}" );

			return self::result( $state, failed: true );
		}

		return self::not_done( $state, url_stale: false );
	}

	/**
	 * Whether `$local_path`'s content hashes to `$checksum`.
	 *
	 * @param string $local_path The downloaded file to verify.
	 * @param string $checksum   `sha256:<hex>` — {@see Modules\SiteBackup\Public\Data\RestoreArtifactAccess}'s own format.
	 */
	private static function checksum_matches( string $local_path, string $checksum ): bool {
		if ( ! file_exists( $local_path ) ) {
			return false;
		}

		$prefix = 'sha256:';

		if ( ! str_starts_with( $checksum, $prefix ) ) {
			return false;
		}

		$actual = hash_file( 'sha256', $local_path );

		// False for a file this request cannot read, which is not a match.
		return false !== $actual && hash_equals( substr( $checksum, strlen( $prefix ) ), $actual );
	}

	/**
	 * The local file's current size, or `0` if it does not exist yet.
	 *
	 * @param string $local_path The file to measure.
	 */
	private static function local_size( string $local_path ): int {
		// PHP 8.2's stat cache survives an append: `filesize()` kept answering
		// the size from before the last chunk, so a tick that fetched several
		// chunks re-requested and re-appended the same range. Measured on the
		// plugin's minimum PHP (`plans/phase_87.md` `87.2`, wp-env, 8.2.34): a
		// 67 MB download grew to 240 MB and failed its checksum three times,
		// so no restore over one chunk could ever finish there. PHP 8.3+
		// clears the cache on write, which is why it passed everywhere else.
		clearstatcache( true, $local_path );

		return file_exists( $local_path ) ? (int) filesize( $local_path ) : 0;
	}

	/**
	 * Appends `$bytes` to `$local_path`, creating it if necessary.
	 *
	 * @param string $local_path The file to append to.
	 * @param string $bytes      The bytes to append.
	 */
	private static function append( string $local_path, string $bytes ): bool {
		Brawnbase_Restore_Local_Paths::ensure_root();

		$handle = fopen( $local_path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- this run's own local scratch download; see Brawnbase_Archive_Uploader's identical note for why direct filesystem calls are the right choice here.

		if ( false === $handle ) {
			return false;
		}

		$written = fwrite( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return false !== $written && strlen( $bytes ) === $written;
	}

	/**
	 * Writes `$bytes` to `$local_path` fresh, overwriting any existing content.
	 *
	 * @param string $local_path The file to write.
	 * @param string $bytes      The bytes to write.
	 */
	private static function write_fresh( string $local_path, string $bytes ): bool {
		Brawnbase_Restore_Local_Paths::ensure_root();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- this run's own local scratch download; see Brawnbase_Archive_Uploader's identical note.
		return false !== file_put_contents( $local_path, $bytes );
	}

	/**
	 * Builds a `run_tick()` "not done yet, but not failed either" return value.
	 *
	 * @param array<string, mixed> $state         The downloader's current state.
	 * @param bool                 $url_stale     Whether the caller should re-fetch a fresh presigned URL before the next tick.
	 * @param bool                 $range_ignored Whether the server answered a window's request with the whole object.
	 * @return array{done: bool, failed: bool, state: array<string, mixed>, url_stale: bool, range_ignored: bool}
	 */
	private static function not_done( array $state, bool $url_stale, bool $range_ignored = false ): array {
		return self::result( $state, url_stale: $url_stale, range_ignored: $range_ignored );
	}

	/**
	 * Every `run_tick()` result, built in one place.
	 *
	 * @param array<string, mixed> $state         The downloader's current state.
	 * @param bool                 $done          Whether the download is complete and verified.
	 * @param bool                 $failed        Whether it is given up.
	 * @param bool                 $url_stale     Whether the caller should re-fetch a fresh presigned URL.
	 * @param bool                 $range_ignored Whether the server answered a window's request with the whole object.
	 * @return array{done: bool, failed: bool, state: array<string, mixed>, url_stale: bool, range_ignored: bool}
	 */
	private static function result( array $state, bool $done = false, bool $failed = false, bool $url_stale = false, bool $range_ignored = false ): array {
		return array(
			'done'          => $done,
			'failed'        => $failed,
			'state'         => $state,
			'url_stale'     => $url_stale,
			'range_ignored' => $range_ignored,
		);
	}
}
