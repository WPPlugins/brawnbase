<?php
/**
 * A per-file restore's first step: fetch the list, then keep each site file that already matches the backup.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-file-list.php';
require_once __DIR__ . '/class-brawnbase-restore-inventory-check.php';

/**
 * `plans/phase_105.md` `105.9ae` (the approved pitch, version 3): a full-site
 * restore checks the site's own files before it downloads anything, and keeps
 * each one that is byte for byte the backup's.
 *
 * **What keeps a file, and only that.** Each site file the list names is
 * copied into the restore's staging folder and the COPY is hashed as it is
 * written; the file is kept only when that SHA-256 equals the list's, which
 * the cloud read from the backup's own manifest. A file of another size is
 * marked changed without being read; a matching size or date never keeps one;
 * a symlink is never followed. The site never reports a hash of its own, and
 * MD5 is never used. What is not kept goes on the fetch list
 * ({@see Brawnbase_Restore_Local_Paths::fetch_list_path()}) for
 * {@see Brawnbase_Restore_File_Fetch}.
 *
 * **Resumable within the tick's budget**: the state holds byte cursors into
 * the list and the fetch list, so a tick killed mid-file redoes that file and
 * appends nothing twice; and a file the tick's time runs out in is carried to
 * the next tick part copied, its SHA-256 context with it (`partial`), so no
 * file is too large for a host's time limit.
 *
 * **A backup this site recorded is checked against its own inventories**
 * (`plans/phase_112.md` `112.1n`): before a file is kept or listed to fetch,
 * {@see Brawnbase_Restore_Inventory_Check} holds its list entry to the
 * inventory this site recorded the SHA-256 of when it uploaded the archive,
 * and at the list's end that nothing the backup restores was left out. A
 * backup the administrator confirmed without this site's record has no
 * inventory to check, and rests on the cloud's word, as they were told.
 *
 * **A check that cannot finish falls back to whole archives** (`fallback`):
 * no list for this backup, a list that does not describe the chain being
 * restored, a line that is not a file the restore can write safely, a list
 * that ends short of its header's count, or a staging folder that cannot be
 * written. Nothing is swapped until every file is checked, so the site is
 * never restored half-compared.
 *
 * @phpstan-import-type Header from Brawnbase_Restore_File_List
 * @phpstan-type Partial array{list_offset: int, copied: int, hash: string}
 * @phpstan-import-type InventoryState from Brawnbase_Restore_Inventory_Check
 * @phpstan-type CheckState array{listed: bool, list_attempts: int, file_count: int, list_bytes: int, join_gap_bytes: int, whole_link_percent: int, list_offset: int, checked: int, checked_bytes: int, kept: int, kept_bytes: int, fetch_size: int, to_fetch: int, need: array<int, int>, whole: array<int, bool>, fetch_total: int, fetch_offset: int, fetched_bytes: int, run: array<string, mixed>|null, partial: Partial|null, inventory?: InventoryState}
 * @phpstan-type Outcome array{status: 'continue'|'done'|'fallback'|'url_stale'|'failed', state: array<string, mixed>, reason?: string, link?: int, download?: array<string, mixed>}
 */
final class Brawnbase_Restore_File_Check {

	use Brawnbase_Archive_Log;

	/**
	 * How many times a list that did not arrive is asked for again before the
	 * restore downloads whole archives instead.
	 */
	private const MAX_LIST_ATTEMPTS = 3;

	/**
	 * How much of a site file one read copies.
	 */
	private const COPY_CHUNK_BYTES = 1048576;

	/**
	 * The `per_file` part of a fresh run state.
	 *
	 * @return CheckState
	 */
	public static function initial_state(): array {
		return array(
			'listed'             => false,
			'list_attempts'      => 0,
			'file_count'         => 0,
			'list_bytes'         => 0,
			'join_gap_bytes'     => 0,
			'whole_link_percent' => 100,
			'list_offset'        => 0,
			'checked'            => 0,
			'checked_bytes'      => 0,
			'kept'               => 0,
			'kept_bytes'         => 0,
			'fetch_size'         => 0,
			'to_fetch'           => 0,
			'need'               => array(),
			'whole'              => array(),
			'fetch_total'        => 0,
			'fetch_offset'       => 0,
			'fetched_bytes'      => 0,
			'run'                => null,
			'partial'            => null,
		);
	}

	/**
	 * Checks as many files as fit before `$deadline`.
	 *
	 * @param array<string, mixed> $state    The restore's run state ({@see Brawnbase_Restore_Run_State}).
	 * @param float                $deadline A `microtime( true )` value.
	 * @return Outcome
	 */
	public static function run_tick( array $state, float $deadline ): array {
		$backup_id = (string) $state['backup_id'];
		$chain     = self::chain( $state );

		if ( empty( $state['per_file']['listed'] ) ) {
			$listed = self::fetch_list( $state, $backup_id, $chain );

			if ( 'listed' !== $listed['status'] ) {
				return $listed;
			}

			$state = $listed['state'];
		}

		$inventory = null;

		if ( isset( $state['per_file']['inventory'] ) ) {
			$fetched = Brawnbase_Restore_Inventory_Check::fetch_tick( $state, $deadline );

			if ( 'ready' !== $fetched['status'] ) {
				return $fetched;
			}

			$state     = $fetched['state'];
			$inventory = Brawnbase_Restore_Inventory_Check::open( $backup_id, count( $chain ), $state['per_file']['inventory']['cursor'] );

			if ( is_string( $inventory ) ) {
				return self::fallback( $state, $inventory );
			}
		}

		/**
		 * The check's state.
		 *
		 * @var CheckState $check
		 */
		$check   = $state['per_file'];
		$staging = Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id );
		$list    = self::open_list( $backup_id );
		$fetch   = @fopen( Brawnbase_Restore_Local_Paths::fetch_list_path( $backup_id ), 'c+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- as above.

		if ( false === $list || false === $fetch ) {
			self::close( $list, $fetch );
			$inventory?->close();

			return self::fallback( $state, 'working_files_unavailable' );
		}

		// Cut back to what the last saved state counted, so a tick killed
		// after an append but before its save never lists a file twice.
		$committed = max( 0, $check['fetch_size'] );

		ftruncate( $fetch, $committed );
		fseek( $fetch, $committed );
		fseek( $list, $check['list_offset'] );

		$outcome = null;

		while ( microtime( true ) < $deadline ) {
			$line_offset = (int) ftell( $list );
			$line        = Brawnbase_Restore_File_List::read_line( $list );

			if ( null === $line ) {
				$drained = null === $inventory ? Brawnbase_Restore_Inventory_Check::MATCHED : $inventory->drain( $deadline );

				if ( Brawnbase_Restore_Inventory_Check::TIMEOUT === $drained ) {
					break;
				}

				$outcome = Brawnbase_Restore_Inventory_Check::MATCHED === $drained
					? self::finish( $state, $check )
					: self::fallback( $state, 'list_not_the_backup' );
				break;
			}

			$entry = Brawnbase_Restore_File_List::entry( $line, $chain );

			if ( null === $entry ) {
				$outcome = self::fallback( $state, 'list_entry_unusable' );
				break;
			}

			// Before anything is kept or listed to fetch: the entry is the
			// backup's own, as this site listed it (`112.1n`).
			$matched = null === $inventory ? Brawnbase_Restore_Inventory_Check::MATCHED : $inventory->match( $entry, $line_offset, $deadline );

			if ( Brawnbase_Restore_Inventory_Check::TIMEOUT === $matched ) {
				break;
			}

			if ( Brawnbase_Restore_Inventory_Check::MISMATCH === $matched ) {
				$outcome = self::fallback( $state, 'list_not_the_backup' );
				break;
			}

			$partial = is_array( $check['partial'] ) && $check['partial']['list_offset'] === $line_offset ? $check['partial'] : null;
			$kept    = self::keep( $entry, $staging, $partial, $deadline );

			if ( is_array( $kept ) ) {
				// The tick's time ran out part way through this file: the next
				// tick carries on from here.
				$kept['list_offset'] = $line_offset;
				$check['partial']    = $kept;
				break;
			}

			$check['partial'] = null;

			if ( 'error' === $kept ) {
				$outcome = self::fallback( $state, 'staging_not_written' );
				break;
			}

			if ( 'kept' === $kept ) {
				++$check['kept'];
				$check['kept_bytes'] += $entry['sizeBytes'];
			} else {
				$encoded = Brawnbase_Restore_File_List::encode( $entry );

				if ( strlen( $encoded ) !== fwrite( $fetch, $encoded ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					$outcome = self::fallback( $state, 'staging_not_written' );
					break;
				}

				++$check['to_fetch'];
				$check['need'][ $entry['link'] ] = ( $check['need'][ $entry['link'] ] ?? 0 ) + ( $entry['end'] - $entry['offset'] );
			}

			++$check['checked'];
			$check['checked_bytes'] += $entry['sizeBytes'];
			$check['list_offset']    = (int) ftell( $list );
			$check['fetch_size']     = (int) ftell( $fetch );
		}

		self::close( $list, $fetch );

		if ( null !== $inventory ) {
			$check['inventory']['cursor'] = $inventory->cursor();
			$inventory->close();
		}

		if ( null !== $outcome ) {
			return $outcome;
		}

		$state['per_file'] = $check;

		return array(
			'status' => 'continue',
			'state'  => $state,
		);
	}

	/**
	 * Asks the cloud for the list and reads its header.
	 *
	 * @param array<string, mixed>                            $state     The run state.
	 * @param string                                          $backup_id The backup.
	 * @param list<array{checksum: mixed, size_bytes: mixed}> $chain     The chain.
	 * @return array{status: 'listed'|'continue'|'fallback', state: array<string, mixed>, reason?: string}
	 */
	private static function fetch_list( array $state, string $backup_id, array $chain ): array {
		$path   = Brawnbase_Restore_Local_Paths::file_list_path( $backup_id );
		$result = Brawnbase_Cloud_Client::full_site_restore_file_list( $backup_id, $path );

		if ( is_wp_error( $result ) ) {
			if ( 'brawnbase_restore_file_list_unavailable' === $result->get_error_code() ) {
				return self::fallback( $state, 'list_unavailable' );
			}

			self::log_archive_error( 'full_site_restore_file_list', $result );

			$state['per_file']['list_attempts'] = (int) ( $state['per_file']['list_attempts'] ?? 0 ) + 1;

			return $state['per_file']['list_attempts'] >= self::MAX_LIST_ATTEMPTS
				? self::fallback( $state, 'list_not_fetched' )
				: array(
					'status' => 'continue',
					'state'  => $state,
				);
		}

		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked below.
		$header = false === $handle ? null : Brawnbase_Restore_File_List::header( Brawnbase_Restore_File_List::read_line( $handle ), $chain );
		$offset = false === $handle ? 0 : (int) ftell( $handle );

		if ( false !== $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( null === $header ) {
			return self::fallback( $state, 'list_not_this_chain' );
		}

		// A backup this site recorded is checked against its own inventories
		// (`112.1n`), so a list that does not say where they are is not used.
		$verified = is_array( $state['inventories'] ?? null );

		if ( $verified && null === $header['inventories'] ) {
			return self::fallback( $state, 'list_without_inventories' );
		}

		// A staging folder left by an earlier attempt holds files this check
		// has not vouched for.
		$staging = Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id );
		Brawnbase_Restore_Local_Paths::remove_directory_recursive( $staging );

		$fetch_list = Brawnbase_Restore_Local_Paths::fetch_list_path( $backup_id );

		if ( file_exists( $fetch_list ) ) {
			wp_delete_file( $fetch_list );
		}

		if ( ! wp_mkdir_p( $staging ) ) {
			return self::fallback( $state, 'staging_not_written' );
		}

		$state['per_file'] = array_merge(
			self::initial_state(),
			array(
				'listed'             => true,
				'file_count'         => $header['file_count'],
				'list_bytes'         => $header['bytes'],
				'join_gap_bytes'     => $header['join_gap_bytes'],
				'whole_link_percent' => $header['whole_link_percent'],
				'list_offset'        => $offset,
			)
		);

		if ( $verified ) {
			$state['per_file']['inventory'] = Brawnbase_Restore_Inventory_Check::initial_state( $header['inventories'] );
		}

		return array(
			'status' => 'listed',
			'state'  => $state,
		);
	}

	/**
	 * Copies one site file into the staging folder and keeps the copy when its
	 * SHA-256 is the list's. A file the tick's time runs out in is returned
	 * part copied, for the next tick to carry on with.
	 *
	 * @param array{path: string, sizeBytes: int, sha256: string} $entry    The list entry.
	 * @param string                                              $staging  The staging folder.
	 * @param array{copied: int, hash: string}|null               $partial  Where an earlier tick left this file, if it did.
	 * @param float                                               $deadline A `microtime( true )` value.
	 * @return 'kept'|'fetch'|'error'|array{copied: int, hash: string} `error` when the staging folder cannot be written.
	 */
	private static function keep( array $entry, string $staging, ?array $partial, float $deadline ) {
		$live = trailingslashit( WP_CONTENT_DIR ) . $entry['path'];

		clearstatcache( true, $live );

		if ( is_link( $live ) || ! is_file( $live ) || filesize( $live ) !== $entry['sizeBytes'] ) {
			return 'fetch';
		}

		$hash = null === $partial ? hash_init( 'sha256' ) : self::restored_hash( $partial['hash'] );

		// A carried context that does not revive is never trusted, and neither
		// are the bytes copied under it: the copy starts again from byte 0
		// (Vote 47's K-E, `plans/phase_112.md` `112.1l`).
		if ( null === $hash ) {
			$partial = null;
			$hash    = hash_init( 'sha256' );
		}

		$input = @fopen( $live, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an unreadable site file is fetched instead.

		if ( false === $input || ( null !== $partial && 0 !== fseek( $input, $partial['copied'] ) ) ) {
			if ( false !== $input ) {
				fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}

			return 'fetch';
		}

		$target = trailingslashit( $staging ) . $entry['path'];
		$output = wp_mkdir_p( dirname( $target ) ) ? @fopen( $target, null === $partial ? 'wb' : 'cb' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked below.

		if ( false === $output ) {
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			return 'error';
		}

		$written = 0;
		$failed  = false;

		// Carrying on: the copy so far is cut back to what was hashed.
		if ( null !== $partial ) {
			ftruncate( $output, max( 0, $partial['copied'] ) );
			fseek( $output, $partial['copied'] );
			$written = $partial['copied'];
		}

		while ( $written < $entry['sizeBytes'] ) {
			if ( microtime( true ) >= $deadline ) {
				fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

				return array(
					'copied' => $written,
					'hash'   => base64_encode( serialize( $hash ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- PHP's own SHA-256 context, carried to the next tick in this run's state; it is never read from anywhere else.
				);
			}

			$chunk = fread( $input, self::COPY_CHUNK_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			// Nothing read before the size the file had is a failed read (a
			// file shrinking under the check, a stalled mount), never a wait.
			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			// The copy's own bytes are what is hashed, so what is kept is
			// exactly what was checked, whatever the live file does meanwhile.
			$count = fwrite( $output, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

			if ( strlen( $chunk ) !== $count ) {
				$failed = true;
				break;
			}

			hash_update( $hash, $chunk );
			$written += $count;
		}

		fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$closed = fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( $failed || ! $closed ) {
			wp_delete_file( $target );

			return 'error';
		}

		if ( $written === $entry['sizeBytes'] && hash_equals( $entry['sha256'], hash_final( $hash ) ) ) {
			return 'kept';
		}

		wp_delete_file( $target );

		return 'fetch';
	}

	/**
	 * A SHA-256 context an earlier tick carried, or null when it does not
	 * restore to one.
	 *
	 * @param string $carried What {@see self::keep()} returned for it.
	 */
	private static function restored_hash( string $carried ): ?HashContext {
		$bytes = base64_decode( $carried, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see keep().

		if ( false === $bytes ) {
			return null;
		}

		$context = @unserialize( $bytes, array( 'allowed_classes' => array( HashContext::class ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- only a HashContext is allowed, and only one this run wrote into its own state.

		return $context instanceof HashContext ? $context : null;
	}

	/**
	 * The list is read to its end: it must hold exactly what its header
	 * says, or it was cut short on its way here and the swap would delete
	 * every file it never reached. Then each link the fetch needs most of is
	 * marked to download whole, as today.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @param array                $check The check's state.
	 * @phpstan-param CheckState $check
	 * @return Outcome
	 */
	private static function finish( array $state, array $check ): array {
		if ( $check['checked'] !== $check['file_count'] || $check['checked_bytes'] !== $check['list_bytes'] ) {
			return self::fallback( $state, 'list_incomplete' );
		}

		$chain = self::chain( $state );
		$total = 0;

		foreach ( $check['need'] as $link => $bytes ) {
			$size = (int) $chain[ $link ]['size_bytes'];

			// Past the cloud's share, one download of the archive is cheaper
			// than its pieces (`sitebackup.restore_file_list.whole_link_percent`).
			if ( $size > 0 && $bytes * 100 > $size * $check['whole_link_percent'] ) {
				$check['whole'][ $link ] = true;
				$total                  += $size;
			} else {
				$total += $bytes;
			}
		}

		$check['fetch_total'] = $total;
		$state['per_file']    = $check;

		self::log_archive_message( "restore check: {$check['kept']} of {$check['checked']} files kept; {$check['to_fetch']} to fetch." );

		return array(
			'status' => 'done',
			'state'  => $state,
		);
	}

	/**
	 * Every PHP file the list restores, relative to `wp-content`, for the swap
	 * to drop from the opcode cache (`plans/phase_112.md` `112.1l`), as the
	 * whole-archive restore drops every PHP file it unpacked: a kept file is
	 * moved in too, and a cache that has drifted from the disk must not
	 * outlive the restore. Read from the list rather than by walking the
	 * folders the swap moved in, uploads included. Null when the list does not
	 * read back as the check counted it, so the swap walks instead.
	 *
	 * @param array<string, mixed> $state The restore's run state.
	 * @return list<string>|null
	 */
	public static function restored_php_paths( array $state ): ?array {
		$list = self::open_list( (string) $state['backup_id'] );

		if ( false === $list ) {
			return null;
		}

		$chain = self::chain( $state );
		$paths = array();
		$count = 0;

		try {
			// The header first, then one entry a line.
			if ( null === Brawnbase_Restore_File_List::read_line( $list ) ) {
				return null;
			}

			while ( null !== ( $line = Brawnbase_Restore_File_List::read_line( $list ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- one line a pass, as the check reads it.
				$entry = Brawnbase_Restore_File_List::entry( $line, $chain );

				if ( null === $entry ) {
					return null;
				}

				++$count;

				if ( str_ends_with( strtolower( $entry['path'] ), '.php' ) ) {
					$paths[] = $entry['path'];
				}
			}

			// A read that failed or a list cut short reads as the end: only a
			// list holding every file the check counted is trusted.
			return (int) ( $state['per_file']['file_count'] ?? -1 ) === $count ? $paths : null;
		} finally {
			self::close( $list, false );
		}
	}

	/**
	 * Opens the file list, the restore's own working file in the scratch
	 * folder, for reading (Vote 47's K-A, `112.1l`).
	 *
	 * @param string $backup_id The backup being restored.
	 * @return resource|false
	 */
	private static function open_list( string $backup_id ) {
		return @fopen( Brawnbase_Restore_Local_Paths::file_list_path( $backup_id ), 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked by each caller; the restore's own working file.
	}

	/**
	 * Gives up on the per-file restore: the caller downloads whole archives.
	 *
	 * @param array<string, mixed> $state  The run state.
	 * @param string               $reason Why, for the log.
	 * @return array{status: 'fallback', state: array<string, mixed>, reason: string}
	 */
	public static function fallback( array $state, string $reason ): array {
		self::log_archive_message( "restore of only what changed stopped ({$reason}); downloading whole archives instead." );

		return array(
			'status' => 'fallback',
			'state'  => $state,
			'reason' => $reason,
		);
	}

	/**
	 * The run's chain, as the list reader checks against it.
	 *
	 * @param array<string, mixed> $state The run state.
	 * @return list<array{checksum: mixed, size_bytes: mixed}>
	 */
	public static function chain( array $state ): array {
		$chain = array();

		foreach ( is_array( $state['files_chain'] ?? null ) ? array_values( $state['files_chain'] ) : array() as $link ) {
			$chain[] = array(
				'checksum'   => is_array( $link ) ? ( $link['checksum'] ?? null ) : null,
				'size_bytes' => is_array( $link ) ? ( $link['size_bytes'] ?? null ) : null,
			);
		}

		return $chain;
	}

	/**
	 * Closes whichever handles opened.
	 *
	 * @param resource|false $list_handle  The list.
	 * @param resource|false $fetch_handle The fetch list.
	 */
	private static function close( $list_handle, $fetch_handle ): void {
		foreach ( array( $list_handle, $fetch_handle ) as $handle ) {
			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}
}
