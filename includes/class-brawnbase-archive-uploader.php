<?php
/**
 * Drives one artifact's chunked, resumable upload to the Brawnbase cloud.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-handed-over-url.php';

/**
 * The plugin-side half of `docs/adr/0037`'s `initiate → parts → complete`
 * contract, shared by both artifacts the full-site archiver produces (the
 * `wp-content` zip and the database dump) — the two never differ in how they
 * upload, only in what local file they hand this class.
 *
 * **Part bytes go straight to R2, never through `Brawnbase_Cloud_Client`.**
 * `archive_upload_parts()` mints presigned `UploadPart` URLs; this class PUTs
 * to them directly with no `Authorization` header at all, matching
 * `docs/adr/0037` decision 1 (the entire point of presigning is that the
 * archive never crosses the VPS).
 *
 * **The bucket, not this class, is the source of truth for what has already
 * landed.** Every tick asks `archive_upload_parts()` for a batch of NOT-yet-
 * requested part numbers and reads back its `landed` list (`ListParts`
 * against R2 itself) before deciding what actually needs a PUT — so a tick
 * interrupted mid-upload, or one whose presigned URL expired before it got
 * used, costs at most a wasted mint, never a duplicate or corrupted part
 * (`docs/adr/0037` decision 5: a retried part simply overwrites the one
 * before it).
 *
 * **Reads its own local scratch archive with plain PHP filesystem calls, not
 * `WP_Filesystem`** — matches {@see Brawnbase_Archive_Walker}'s own identical
 * note: this is a background capture process with direct filesystem access
 * already, not a user-initiated content edit.
 */
final class Brawnbase_Archive_Uploader {

	use Brawnbase_Archive_Log;

	/**
	 * How many part numbers one tick requests URLs for in a single call.
	 * Deliberately small and independent of the server's own
	 * `max_parts_per_request` ceiling (currently 10) — this class has no
	 * business knowing that literal, and a legitimate producer only ever
	 * needs as many live presigned URLs as it can realistically PUT before
	 * the tick's own deadline, which is usually far fewer than the server's
	 * own cap allows.
	 */
	private const PARTS_PER_BATCH = 3;

	/**
	 * A raw PUT of one part (up to `partSizeBytes`, 64 MiB by default) needs
	 * far longer than a plain JSON call — mirrors
	 * `Brawnbase_Cloud_Http::UPLOAD_TIMEOUT_SECONDS`'s own reasoning, scaled
	 * up for a real multi-megabyte body on a possibly slow shared host.
	 */
	private const PART_UPLOAD_TIMEOUT_SECONDS = 120;

	/** {@see self::put_part()}: the part landed. */
	private const PART_UPLOADED = 'uploaded';

	/** {@see self::put_part()}: it did not, and the next tick tries again. */
	private const PART_RETRY = 'retry';

	/** {@see self::put_part()}: WordPress refused the URL, and would again. */
	private const PART_REFUSED = 'refused';

	/**
	 * The cloud's refusal reasons for a delta it cannot chain, which this
	 * plugin answers by walking the run again in full. Each is one of
	 * `ArchiveIngest::PLUGIN_ACTS_ON`, the cloud's list of reasons it sends
	 * to the plugin, which never renames one a released plugin branches on.
	 *
	 * @var list<string>
	 */
	private const REFUSALS_OF_THE_BASELINE = array(
		'ingest_baseline_not_chain_head',
		'ingest_no_baseline_to_diff_against',
	);

	/**
	 * Builds the initial upload state for a freshly-finished local file —
	 * the one moment this class touches the file's FULL contents in a single
	 * pass (`hash_file()`), for the same reason
	 * {@see Brawnbase_Archive_Walker::finalize()} explains: there is no
	 * cross-tick-resumable digest API in PHP, and `ArchiveIngest::initiate()`
	 * needs one whole-file value.
	 *
	 * `$contents` is what the file holds (`plans/phase_105.md` `105.9g`),
	 * sent with `initiate()` so the cloud records it on the artifact. It is
	 * kept in the upload state, so a re-initiated session sends it again.
	 *
	 * `$inventory` is a files archive's `manifest.json`, its `sha256:<hex>` and
	 * size (`plans/phase_112.md` `112.1n`), recorded beside the archive's
	 * checksum once the upload completes, so a per-file restore can check the
	 * cloud's file list against what this site listed.
	 *
	 * `$table_index` is where each table sits in the database dump
	 * (`plans/phase_105.md` `105.9i4`), kept and sent the same way.
	 *
	 * `$baseline_digest` is the files archive's next baseline, digested
	 * ({@see Brawnbase_Archive_Baseline::digest_of()}, `105.9az`): sent with
	 * `initiate()`, so the cloud checks the chain this archive ends holds
	 * every file it lists.
	 *
	 * @param string                    $local_path  The finished local file to upload.
	 * @param array<string, mixed>|null $contents    What the file holds, or `null` when this run kept no record.
	 * @param array|null                $inventory   The files archive's inventory, or `null` for the database dump.
	 * @param array<string, mixed>|null $table_index The database dump's table index, or `null` for a files archive or a dump that kept none.
	 * @param string|null               $baseline_digest The next baseline's `sha256:<hex>`, or `null` for the database dump or a walk that could not digest it.
	 * @phpstan-param array{sha256: string, size_bytes: int}|null $inventory
	 * @return array{local_path: string, size_bytes: int, checksum: string, upload_session_id: string|null, artifact_id: string|null, part_count: int|null, part_size_bytes: int|null, next_part_number: int, done: bool, contents?: array<string, mixed>|null, inventory?: array{sha256: string, size_bytes: int}|null, diffed_against?: string|null, baseline_refused?: bool, table_index?: array<string, mixed>|null, baseline_digest?: string|null}
	 */
	public static function fresh_upload_state( string $local_path, ?array $contents = null, ?array $inventory = null, ?array $table_index = null, ?string $baseline_digest = null ): array {
		// The archive may have been written earlier in this same request, and
		// PHP 8.2's stat cache would then report its size from before the last
		// write (see `Brawnbase_Restore_Downloader::local_size()`).
		clearstatcache( true, $local_path );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- best-effort only; see Brawnbase_Archive_Walker::finalize()'s identical note.
		}

		return array(
			'local_path'        => $local_path,
			'size_bytes'        => (int) filesize( $local_path ),
			'checksum'          => 'sha256:' . hash_file( 'sha256', $local_path ),
			'upload_session_id' => null,
			'artifact_id'       => null,
			'part_count'        => null,
			'part_size_bytes'   => null,
			'next_part_number'  => 1,
			'done'              => false,
			'contents'          => $contents,
			'inventory'         => $inventory,
			'table_index'       => $table_index,
			'baseline_digest'   => $baseline_digest,
		);
	}

	/**
	 * Advances one artifact's upload by as much work as fits before
	 * `$deadline`.
	 *
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $site_backup_id The run this artifact belongs to.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $kind `ArtifactKind::FullSiteFiles->value` or `ArtifactKind::FullSiteDatabase->value`.
	 * @param array{local_path: string, size_bytes: int, checksum: string, upload_session_id: string|null, artifact_id: string|null, part_count: int|null, part_size_bytes: int|null, next_part_number: int, done: bool, contents?: array<string, mixed>|null, inventory?: array{sha256: string, size_bytes: int}|null, diffed_against?: string|null, baseline_refused?: bool, table_index?: array<string, mixed>|null, baseline_digest?: string|null} $state The uploader's saved state — see {@see self::fresh_upload_state()}.
	 * @param float                                                                                                                                                                                                                                                                                                                                                                                                                                    $deadline A `microtime( true )` value.
	 * @param bool                                                                                                                                                                                                                                                                                                                                                                                                                                     $is_delta Phase 12 session 12.7 — declares this local file is a diff against {@see Brawnbase_Archive_Baseline}, not a full capture. The server re-verifies entitlement and chains the delta only onto `$baseline_backup_id`'s run, refusing it otherwise (`105.9ae`'s close). Always `false` for `ArtifactKind::FullSiteDatabase` — the database is a full dump every run.
	 * @param string|null                                                                                                                                                                                                                                                                                                                                                                                                                              $baseline_backup_id The run the delta was diffed against ({@see Brawnbase_Archive_Baseline::backup_id()}); a refusal of it sets `baseline_refused` on the returned state.
	 * @return array{done: bool, failed: bool, state: array<string, mixed>} `failed` is terminal: WordPress refused the presigned URL the cloud handed over (`plans/phase_112.md` `112.1h`), so the caller abandons the upload rather than asking for the same host again.
	 */
	public static function run_tick( string $site_backup_id, string $kind, array $state, float $deadline, bool $is_delta = false, ?string $baseline_backup_id = null ): array {
		if ( null === $state['upload_session_id'] ) {
			$state = self::open_session( $site_backup_id, $kind, $state, $is_delta, $baseline_backup_id );

			if ( ! empty( $state['baseline_refused'] ) ) {
				// The cloud will not chain this delta: it was diffed against a
				// baseline its chain does not end in. Retrying cannot help; the
				// orchestrator walks the site again in full (`105.9ae`'s close).
				return self::not_done( $state );
			}

			if ( null === $state['upload_session_id'] ) {
				// initiate() failed, or returned a malformed response; try
				// again on the next tick rather than spinning against the
				// same rejection within this one.
				return self::not_done( $state );
			}
		}

		while ( $state['next_part_number'] <= $state['part_count'] && microtime( true ) < $deadline ) {
			$batch = range( $state['next_part_number'], min( $state['next_part_number'] + self::PARTS_PER_BATCH - 1, $state['part_count'] ) );

			$response = Brawnbase_Cloud_Client::archive_upload_parts( $state['upload_session_id'], $batch );

			if ( is_wp_error( $response ) ) {
				if ( self::session_gone( $response ) ) {
					$state['upload_session_id'] = null;
				}

				self::log_archive_error( 'archive_upload_parts', $response );

				return self::not_done( $state );
			}

			$landed = array();

			foreach ( (array) ( $response['landed'] ?? array() ) as $part ) {
				if ( is_array( $part ) && isset( $part['partNumber'] ) ) {
					$landed[ (int) $part['partNumber'] ] = true;
				}
			}

			$urls = is_array( $response['urls'] ?? null ) ? $response['urls'] : array();

			foreach ( $batch as $part_number ) {
				if ( isset( $landed[ $part_number ] ) ) {
					$state['next_part_number'] = $part_number + 1;

					continue;
				}

				// `json_decode( …, true )` normalises numeric JSON-object keys
				// (`"1"`, `"2"`, …) back to PHP int keys, matching
				// `ArchiveIngest::presignParts()`'s own `array<int, string>`
				// return shape one-for-one.
				$url = $urls[ $part_number ] ?? null;

				if ( ! is_string( $url ) || '' === $url ) {
					// The server did not mint a URL for a part number we
					// asked about — stop here rather than silently skipping
					// it; the next tick re-requests the same batch.
					return self::not_done( $state );
				}

				$uploaded = self::put_part( $url, $state['local_path'], $part_number, $state['part_size_bytes'], $state['size_bytes'] );

				if ( self::PART_REFUSED === $uploaded ) {
					return array(
						'done'   => false,
						'failed' => true,
						'state'  => $state,
					);
				}

				if ( self::PART_UPLOADED !== $uploaded ) {
					return self::not_done( $state );
				}

				$state['next_part_number'] = $part_number + 1;

				if ( microtime( true ) >= $deadline ) {
					return self::not_done( $state );
				}
			}
		}

		if ( $state['next_part_number'] <= $state['part_count'] ) {
			return self::not_done( $state );
		}

		$completion = Brawnbase_Cloud_Client::complete_archive_upload( $state['upload_session_id'], $state['checksum'] );

		if ( is_wp_error( $completion ) ) {
			if ( self::session_gone( $completion ) ) {
				$state['upload_session_id'] = null;
				$state['next_part_number']  = 1;
			}

			self::log_archive_error( 'complete_archive_upload', $completion );

			return self::not_done( $state );
		}

		$state['done']        = true;
		$state['artifact_id'] = is_string( $completion['artifactId'] ?? null ) ? $completion['artifactId'] : $state['artifact_id'];

		// `plans/phase_112.md` `112.1` (audit F5): the site's own record of what
		// it uploaded, so a restore can tell this backup's archive from one the
		// cloud substituted. Only once the cloud accepted the upload.
		require_once __DIR__ . '/class-brawnbase-archive-checksum-record.php';
		// With the files archive, its inventory and the backup it was diffed
		// against, which fix the chain a restore of it reads (`112.1n`): the
		// one sent at initiate (`open_session()`). A session an older build
		// opened recorded none, so its parent is not known.
		Brawnbase_Archive_Checksum_Record::record(
			$site_backup_id,
			$kind,
			$state['checksum'],
			self::recorded_inventory( $state['inventory'] ?? null ),
			array_key_exists( 'diffed_against', $state ) ? $state['diffed_against'] : null
		);

		return array(
			'done'   => true,
			'failed' => false,
			'state'  => $state,
		);
	}

	/**
	 * The upload state's inventory, read defensively: a state an older build
	 * saved holds none.
	 *
	 * @param mixed $inventory The state's `inventory`.
	 * @return array{sha256: string, size_bytes: int}|null
	 */
	private static function recorded_inventory( $inventory ): ?array {
		if ( ! is_array( $inventory ) || ! is_string( $inventory['sha256'] ?? null ) || ! is_int( $inventory['size_bytes'] ?? null ) ) {
			return null;
		}

		return array(
			'sha256'     => $inventory['sha256'],
			'size_bytes' => $inventory['size_bytes'],
		);
	}

	/**
	 * Builds a `run_tick()` "not done yet" return value.
	 *
	 * @param array<string, mixed> $state The uploader's current state.
	 * @return array{done: bool, failed: bool, state: array<string, mixed>}
	 */
	private static function not_done( array $state ): array {
		return array(
			'done'   => false,
			'failed' => false,
			'state'  => $state,
		);
	}

	/**
	 * Opens a fresh chunked-upload session for this artifact.
	 *
	 * **Both `partCount` and `partSizeBytes` must be present and positive, or
	 * the session is treated as never having opened** (`/code-review high`
	 * finding, session `12.5b`): `put_part()`'s `$part_size_bytes` parameter is
	 * a non-nullable `int` under this file's own `strict_types=1`, so a
	 * response missing it would otherwise reach a `TypeError` three calls
	 * later; a response missing `partCount` would make the upload `while`
	 * loop's guard below compare against `null`, which PHP evaluates as
	 * `false` — silently skipping every part and falling straight through to
	 * `complete_archive_upload()` having uploaded nothing. Both failure modes
	 * require a genuinely malformed cloud response (the controller today
	 * always sets both from non-nullable DB columns), but validating the
	 * shape here costs nothing and turns either into an ordinary
	 * "retry-next-tick", not a fatal or a false completion.
	 *
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $site_backup_id The run this artifact belongs to.
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                   $kind `ArtifactKind::FullSiteFiles->value` or `ArtifactKind::FullSiteDatabase->value`.
	 * @param array{local_path: string, size_bytes: int, checksum: string, upload_session_id: string|null, artifact_id: string|null, part_count: int|null, part_size_bytes: int|null, next_part_number: int, done: bool, contents?: array<string, mixed>|null, inventory?: array{sha256: string, size_bytes: int}|null, diffed_against?: string|null, baseline_refused?: bool, table_index?: array<string, mixed>|null, baseline_digest?: string|null} $state The uploader's current state.
	 * @param bool                                                                                                                                                                                                                                                                                                                                                                                                                                     $is_delta See {@see self::run_tick()}'s own docblock.
	 * @param string|null                                                                                                                                                                                                                                                                                                                                                                                                                              $baseline_backup_id See {@see self::run_tick()}'s own docblock.
	 * @return array{local_path: string, size_bytes: int, checksum: string, upload_session_id: string|null, artifact_id: string|null, part_count: int|null, part_size_bytes: int|null, next_part_number: int, done: bool, contents?: array<string, mixed>|null, inventory?: array{sha256: string, size_bytes: int}|null, diffed_against?: string|null, baseline_refused?: bool, table_index?: array<string, mixed>|null, baseline_digest?: string|null}
	 */
	private static function open_session( string $site_backup_id, string $kind, array $state, bool $is_delta, ?string $baseline_backup_id = null ): array {
		$response = Brawnbase_Cloud_Client::initiate_archive_upload( $site_backup_id, $kind, $state['size_bytes'], $state['checksum'], $is_delta, is_array( $state['contents'] ?? null ) ? $state['contents'] : null, $baseline_backup_id, is_array( $state['table_index'] ?? null ) ? $state['table_index'] : null, is_string( $state['baseline_digest'] ?? null ) ? $state['baseline_digest'] : null );

		if ( is_wp_error( $response ) ) {
			self::log_archive_error( 'initiate_archive_upload', $response );

			if ( $is_delta && self::refuses_the_baseline( $response ) ) {
				$state['baseline_refused'] = true;
			}

			// An index the cloud will not take (one past its caps, or one it
			// cannot check) never costs the backup its database: the next
			// tick opens the upload without it, as an older build's would.
			if ( null !== ( $state['table_index'] ?? null ) && self::refuses_the_table_index( $response ) ) {
				self::log_archive_message( "initiate_archive_upload refused the database's table index for {$kind}; uploading without it." );
				$state['table_index'] = null;
			}

			return $state;
		}

		$upload_session_id = $response['uploadSessionId'] ?? null;
		$part_count        = $response['partCount'] ?? null;
		$part_size_bytes   = $response['partSizeBytes'] ?? null;

		if (
			! is_string( $upload_session_id ) || '' === $upload_session_id
			|| ! is_numeric( $part_count ) || (int) $part_count < 1
			|| ! is_numeric( $part_size_bytes ) || (int) $part_size_bytes < 1
		) {
			self::log_archive_message( "initiate_archive_upload returned a malformed response for {$kind}." );

			return $state;
		}

		$state['upload_session_id'] = $upload_session_id;
		$state['artifact_id']       = is_string( $response['artifactId'] ?? null ) ? $response['artifactId'] : null;
		$state['part_count']        = (int) $part_count;
		$state['part_size_bytes']   = (int) $part_size_bytes;
		$state['next_part_number']  = 1;

		// The cloud chains the archive onto this run now, at initiate, so this
		// is the parent the site records once the upload completes (`112.1n`),
		// whatever the baseline reads by then. A delta naming no baseline is
		// refused at initiate (`ingest_baseline_unnamed`); a session an older
		// plugin opened before that was chained by the cloud alone: not known.
		$state['diffed_against'] = $is_delta ? $baseline_backup_id : '';

		return $state;
	}

	/**
	 * Whether the cloud refused a delta because there is nothing in its
	 * chain this diff can be added to: the baseline is not its head's run
	 * (`105.9ae`'s close), or it holds no files backup at all.
	 *
	 * @param WP_Error $error What `initiate_archive_upload()` returned.
	 */
	private static function refuses_the_baseline( WP_Error $error ): bool {
		$data   = $error->get_error_data();
		$reason = is_array( $data ) && is_array( $data['body'] ?? null ) ? ( $data['body']['reason'] ?? null ) : null;

		return in_array( $reason, self::REFUSALS_OF_THE_BASELINE, true );
	}

	/**
	 * Whether the cloud refused the initiate for the database dump's table
	 * index (`105.9i4`): a validation refusal naming `table_index` or a key
	 * under it.
	 *
	 * @param WP_Error $error What `initiate_archive_upload()` returned.
	 */
	private static function refuses_the_table_index( WP_Error $error ): bool {
		$data   = $error->get_error_data();
		$errors = is_array( $data ) && 422 === ( $data['status'] ?? null ) && is_array( $data['body'] ?? null ) ? ( $data['body']['errors'] ?? null ) : null;

		if ( ! is_array( $errors ) ) {
			return false;
		}

		foreach ( array_keys( $errors ) as $field ) {
			if ( 'table_index' === $field || str_starts_with( (string) $field, 'table_index.' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reads exactly this part's byte range from the local file and PUTs it
	 * to the presigned URL with an explicit `Content-Length` — `docs/adr/0037`
	 * decision 5's own warning: some HTTP clients switch to chunked
	 * transfer-encoding on a presigned `UploadPart` and break its signature.
	 *
	 * @param string $url               The presigned `UploadPart` URL.
	 * @param string $local_path        The run's local scratch file to read from.
	 * @param int    $part_number       This part's 1-indexed position.
	 * @param int    $part_size_bytes   The session's declared part size (every part but the last is exactly this size).
	 * @param int    $total_size_bytes  The whole local file's size.
	 * @return string {@see self::PART_UPLOADED}, {@see self::PART_RETRY} or {@see self::PART_REFUSED}.
	 */
	private static function put_part( string $url, string $local_path, int $part_number, int $part_size_bytes, int $total_size_bytes ): string {
		$offset = ( $part_number - 1 ) * $part_size_bytes;
		$length = min( $part_size_bytes, $total_size_bytes - $offset );

		if ( $length <= 0 ) {
			return self::PART_RETRY;
		}

		$handle = fopen( $local_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading this run's own local scratch archive; see this class's own docblock.

		if ( false === $handle || 0 !== fseek( $handle, $offset ) ) {
			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}

			return self::PART_RETRY;
		}

		$bytes = fread( $handle, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( false === $bytes || strlen( $bytes ) !== $length ) {
			return self::PART_RETRY;
		}

		// The URL is the cloud's, so WordPress's safe request refuses a host on
		// the site's own network (`plans/phase_112.md` `112.1h`), as 6.9.6
		// does on an older core.
		$response = Brawnbase_Handed_Over_Url::backported_refusal( $url ) ?? wp_safe_remote_request(
			$url,
			array(
				'method'      => 'PUT',
				'headers'     => array(
					'Content-Type'   => 'application/octet-stream',
					'Content-Length' => (string) $length,
				),
				'body'        => $bytes,
				'timeout'     => self::PART_UPLOAD_TIMEOUT_SECONDS,
				'redirection' => Brawnbase_Handed_Over_Url::REDIRECTS,
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( Brawnbase_Handed_Over_Url::is_refused( $url ) ) {
				self::log_archive_message( 'archive part upload refused: WordPress will not send to ' . Brawnbase_Handed_Over_Url::host( $url ) . ', a host on this site\'s own network or on a port it does not allow.' );

				return self::PART_REFUSED;
			}

			self::log_archive_error( 'archive part upload', $response );

			return self::PART_RETRY;
		}

		return 200 === wp_remote_retrieve_response_code( $response ) ? self::PART_UPLOADED : self::PART_RETRY;
	}

	/**
	 * A 404 from either the parts or complete endpoint means `findForSite()`
	 * could not find this upload session any more (`WpSiteArchiveUploadPartsController`'s
	 * own docblock: a compromised credential must not be able to distinguish
	 * "wrong site" from "gone") — most plausibly the abandoned-upload sweep
	 * reclaimed it after its 24-hour TTL elapsed on an extremely slow site.
	 * Either way, the only recovery is a fresh `initiate()`.
	 *
	 * @param WP_Error $error The failed response.
	 */
	private static function session_gone( WP_Error $error ): bool {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) && 404 === $data['status'];
	}
}
