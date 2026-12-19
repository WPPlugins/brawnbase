<?php
/**
 * A per-file restore of a backup this site recorded checks the cloud's file list against the site's own inventories.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-archive-manifest-format.php';
require_once __DIR__ . '/class-brawnbase-restore-file-list.php';
require_once __DIR__ . '/class-brawnbase-restore-zip-entry.php';

/**
 * `plans/phase_112.md` `112.1n`. A whole-archive restore of a backup this site
 * recorded hashes each archive against the checksum the site kept when it
 * uploaded it (`112.1`'s F5). A per-file restore (`105.9ae`) never reads a
 * whole archive: it keeps the site's own files and fetches ranges on the word
 * of the cloud's file list, which names every file, its SHA-256 and which
 * live files stay. So the site records one thing more at upload, the SHA-256
 * of each archive's own `manifest.json` (`Brawnbase_Archive_Checksum_Record`),
 * and this class holds the list to it:
 *
 * 1. **Each link's inventory** is fetched by range ({@see self::fetch_tick()})
 *    and written only when it inflates to exactly the bytes the site recorded
 *    ({@see Brawnbase_Restore_Zip_Entry}).
 * 2. **Every list entry** ({@see self::match()}) must be the next file of its
 *    link's inventory with that path, size and SHA-256, and no later link may
 *    replace or delete it; every file of an inventory the list passes over
 *    must be one a later link replaces or deletes ({@see self::drain()} at
 *    the list's end). That is the chain folded as the unpacker and the cloud
 *    fold it, baseline first, a link's `deleted` applied before its files,
 *    a deleted folder taking everything under it. So the list holds exactly
 *    the files the backup restores, and only those: what it keeps and what it
 *    fetches are both checked, and a fetched entry is then checked against
 *    that SHA-256 as it is written.
 *
 * **Streamed, never decoded whole.** The cloud lists in archive order, link
 * by link, and the walker writes each inventory in the same order, one item a
 * line ({@see Brawnbase_Archive_Manifest_Format::inventory_head()}), so the
 * list and the inventory are read side by side with one byte cursor
 * ({@see self::cursor()}), which the run state carries across ticks. What a
 * later link replaces or deletes is looked up in a map of every link's paths
 * after the baseline, built once a tick from those inventories: a few
 * thousand paths for a chain of daily deltas, capped by
 * {@see self::MAX_LATER_PATHS}.
 *
 * **Anything it cannot vouch for falls back to whole archives**, which the
 * restore hashes against the same record: a mismatch here is never a
 * half-restored site, only a slower restore.
 *
 * @phpstan-import-type Entry from Brawnbase_Restore_File_List
 * @phpstan-import-type InventorySpan from Brawnbase_Restore_File_List
 * @phpstan-type Cursor array{link: int, offset: int, matched: int}
 * @phpstan-type InventoryState array{spans: list<InventorySpan>, fetched: int, download: array<string, mixed>|null, cursor: Cursor}
 */
final class Brawnbase_Restore_Inventory_Check {

	/**
	 * The most distinct paths the links after the baseline may name, files
	 * and deletions apart, for the map {@see self::open()} holds in memory: a
	 * bound on a 128M host, not a business value. Past it the restore
	 * downloads whole archives.
	 */
	public const MAX_LATER_PATHS = 50000;

	public const MATCHED = 'matched';

	public const MISMATCH = 'mismatch';

	public const TIMEOUT = 'timeout';

	/**
	 * The handle on the cursor's inventory, opened by {@see self::open()}.
	 *
	 * @var resource|false
	 */
	private $handle = false;

	/**
	 * Which link {@see self::$handle} is on.
	 *
	 * @var int
	 */
	private int $handle_link = -1;

	/**
	 * Built by {@see self::open()}.
	 *
	 * @param string                 $backup_id  The backup being restored.
	 * @param int                    $link_count How many links the chain has.
	 * @param array                  $cursor     Where the last tick left off.
	 * @param array<int|string, int> $written    Each path a link after the baseline writes, with the last such link.
	 * @param array<int|string, int> $deleted    Each path a link after the baseline deletes, with the last such link.
	 * @phpstan-param Cursor $cursor
	 */
	private function __construct(
		private string $backup_id,
		private int $link_count,
		private array $cursor,
		private array $written,
		private array $deleted
	) {}

	/**
	 * The `inventory` part of the check's state, for a list whose header named
	 * every link's inventory.
	 *
	 * @param array $spans Each link's inventory span.
	 * @phpstan-param list<InventorySpan> $spans
	 * @return InventoryState
	 */
	public static function initial_state( array $spans ): array {
		return array(
			'spans'    => $spans,
			'fetched'  => 0,
			'download' => null,
			'cursor'   => array(
				'link'    => 0,
				'offset'  => 0,
				'matched' => -1,
			),
		);
	}

	/**
	 * Fetches and checks the next link's inventory, as far as fits before
	 * `$deadline`: `ready` once every link's is on disk.
	 *
	 * @param array<string, mixed> $state    The restore's run state; `per_file.inventory` is {@see self::initial_state()}'s.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{status: 'ready'|'continue'|'fallback'|'url_stale'|'failed', state: array<string, mixed>, link?: int, reason?: string, download?: array<string, mixed>}
	 */
	public static function fetch_tick( array $state, float $deadline ): array {
		$backup_id = (string) $state['backup_id'];
		$recorded  = is_array( $state['inventories'] ?? null ) ? array_values( $state['inventories'] ) : array();

		/**
		 * The check's inventory state.
		 *
		 * @var InventoryState $inventory
		 */
		$inventory = $state['per_file']['inventory'];

		$link_count = count( $inventory['spans'] );

		while ( $inventory['fetched'] < $link_count ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}

			$link = $inventory['fetched'];
			$span = $inventory['spans'][ $link ];
			$mine = is_array( $recorded[ $link ] ?? null ) ? $recorded[ $link ] : array();
			$hash = is_string( $mine['sha256'] ?? null ) && str_starts_with( $mine['sha256'], 'sha256:' ) ? substr( $mine['sha256'], strlen( 'sha256:' ) ) : null;

			// The record and the chain were matched link for link when the
			// restore started; a record that no longer says is never guessed.
			if ( null === $hash || count( $recorded ) !== $link_count ) {
				return self::fallback( $state, 'inventory_not_recorded' );
			}

			// Nothing is fetched for a span that is not the inventory this site
			// recorded: its size is the recorded one, and its bytes can hold no
			// more than that inventory deflated (`/code-review high`).
			if ( ( $mine['size_bytes'] ?? null ) !== $span['sizeBytes'] || $span['end'] - $span['offset'] > self::largest_span( $span['sizeBytes'] ) ) {
				return self::fallback( $state, 'inventory_span_not_recorded' );
			}

			if ( null === $inventory['download'] ) {
				$local_path = Brawnbase_Restore_Local_Paths::inventory_span_path( $backup_id, $link );

				// The downloader resumes from what is on disk, so bytes an
				// earlier attempt left there are never taken as this span's.
				if ( file_exists( $local_path ) ) {
					wp_delete_file( $local_path );
				}

				$inventory['download'] = array(
					'checksum'          => null,
					'size_bytes'        => $span['end'] - $span['offset'],
					'range_start'       => $span['offset'],
					'download_url'      => '',
					'local_path'        => $local_path,
					'done'              => false,
					'checksum_failures' => 0,
				);
			}

			// Always the chain's URL, which the orchestrator refreshes.
			$inventory['download']['download_url'] = (string) ( $state['files_chain'][ $link ]['download_url'] ?? '' );

			$result                         = Brawnbase_Restore_Downloader::run_tick( $inventory['download'], $deadline );
			$inventory['download']          = $result['state'];
			$state['per_file']['inventory'] = $inventory;

			if ( $result['failed'] && is_string( $result['state']['refused_host'] ?? null ) ) {
				return array(
					'status'   => 'failed',
					'state'    => $state,
					'reason'   => 'files_not_downloaded',
					'download' => $result['state'],
				);
			}

			if ( $result['range_ignored'] || $result['failed'] ) {
				return self::fallback( $state, 'inventory_not_downloaded' );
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

			if ( ! self::write_inventory( $backup_id, $link, $span, $hash ) ) {
				return self::fallback( $state, 'inventory_not_verified' );
			}

			++$inventory['fetched'];
			$inventory['download']          = null;
			$state['per_file']['inventory'] = $inventory;
		}

		return array(
			'status' => $inventory['fetched'] < $link_count ? 'continue' : 'ready',
			'state'  => $state,
		);
	}

	/**
	 * The most bytes a span holding an inventory of `$size_bytes` can take: the
	 * local header with the longest name and extra field the zip format
	 * allows, the data stored or deflated (zlib's own bound, `deflateBound()`:
	 * the size plus 5 bytes a 16 KB block plus 6), and a data descriptor.
	 *
	 * @param int $size_bytes The inventory's recorded size.
	 */
	private static function largest_span( int $size_bytes ): int {
		return 30 + 2 * 65535 + $size_bytes + 5 * ( intdiv( $size_bytes, 16384 ) + 1 ) + 6 + 24;
	}

	/**
	 * Inflates the fetched span into the inventory file, which
	 * {@see Brawnbase_Restore_Zip_Entry} writes only when its local header
	 * names `manifest.json` and its bytes hash to the recorded SHA-256.
	 *
	 * @param string $backup_id The backup being restored.
	 * @param int    $link      The link.
	 * @param array  $span      Its inventory span.
	 * @param string $sha256    The recorded hash, hex.
	 * @phpstan-param InventorySpan $span
	 */
	private static function write_inventory( string $backup_id, int $link, array $span, string $sha256 ): bool {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-swap.php';

		$filesystem = Brawnbase_Restore_Swap::filesystem();

		if ( is_wp_error( $filesystem ) ) {
			return false;
		}

		$fetched = Brawnbase_Restore_Local_Paths::inventory_span_path( $backup_id, $link );
		$handle  = self::open_working_file( $fetched );

		if ( false === $handle ) {
			return false;
		}

		$written = Brawnbase_Restore_Zip_Entry::write(
			$handle,
			0,
			array(
				'path'           => Brawnbase_Archive_Manifest_Format::INVENTORY_NAME,
				'offset'         => $span['offset'],
				'end'            => $span['end'],
				'compressedSize' => $span['compressedSize'],
				'method'         => $span['method'],
				'sizeBytes'      => $span['sizeBytes'],
				'sha256'         => $sha256,
			),
			Brawnbase_Restore_Local_Paths::inventory_path( $backup_id, $link ),
			$filesystem,
			array( Brawnbase_Archive_Manifest_Format::INVENTORY_NAME )
		);

		self::close_working_file( $handle );
		wp_delete_file( $fetched );

		return $written;
	}

	/**
	 * Opens the check for one tick: reads every later link's paths into the
	 * map, and the cursor's inventory. A reason when it cannot be checked.
	 *
	 * @param string $backup_id  The backup being restored.
	 * @param int    $link_count How many links the chain has.
	 * @param array  $cursor     Where the last tick left off.
	 * @param int    $max_later_paths The most distinct paths the map may hold ({@see self::MAX_LATER_PATHS}).
	 * @phpstan-param Cursor $cursor
	 * @return self|string
	 */
	public static function open( string $backup_id, int $link_count, array $cursor, int $max_later_paths = self::MAX_LATER_PATHS ) {
		$written  = array();
		$deleted  = array();
		$distinct = 0;

		for ( $link = 1; $link < $link_count; $link++ ) {
			$handle = self::open_inventory( $backup_id, $link );

			if ( false === $handle ) {
				return 'inventory_unreadable';
			}

			$head = fgets( $handle );

			if ( false === $head || Brawnbase_Archive_Manifest_Format::SCHEMA_VERSION !== Brawnbase_Archive_Manifest_Format::schema_of_inventory_head( rtrim( $head, "\n" ) ) ) {
				self::close_working_file( $handle );

				return 'inventory_unreadable';
			}

			$in_files = true;
			$ended    = false;

			while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- one item a line.
				$line = rtrim( $line, "\n" );

				if ( $in_files && Brawnbase_Archive_Manifest_Format::INVENTORY_DELETED_LINE === $line ) {
					$in_files = false;
					continue;
				}

				if ( ! $in_files && Brawnbase_Archive_Manifest_Format::INVENTORY_END_LINE === $line ) {
					$ended = true;
					break;
				}

				$path = Brawnbase_Archive_Manifest_Format::decode_path( Brawnbase_Archive_Manifest_Format::inventory_item( $line ) );

				if ( null === $path ) {
					self::close_working_file( $handle );

					return 'inventory_unreadable';
				}

				// What the map holds, so a path the deltas touch again, or
				// write in one and delete in another, counts once.
				if ( ! isset( $written[ $path ] ) && ! isset( $deleted[ $path ] ) ) {
					++$distinct;
				}

				if ( $in_files ) {
					$written[ $path ] = $link;
				} else {
					$deleted[ $path ] = $link;
				}

				if ( $distinct > $max_later_paths ) {
					self::close_working_file( $handle );

					return 'inventory_too_large';
				}
			}

			self::close_working_file( $handle );

			if ( ! $ended ) {
				return 'inventory_unreadable';
			}
		}

		return new self( $backup_id, $link_count, $cursor, $written, $deleted );
	}

	/**
	 * Whether `$entry`, read at `$line_offset` in the list, is the next file
	 * the backup restores from its link: {@see self::MATCHED},
	 * {@see self::MISMATCH}, or {@see self::TIMEOUT} with the cursor saved
	 * where it stopped. An entry already matched by a tick that ran out of
	 * time while keeping it is matched again without reading.
	 *
	 * @param array $entry       The list entry.
	 * @param int   $line_offset Where its line starts in the list.
	 * @param float $deadline    A `microtime( true )` value.
	 * @phpstan-param Entry $entry
	 * @return self::MATCHED|self::MISMATCH|self::TIMEOUT
	 */
	public function match( array $entry, int $line_offset, float $deadline ): string {
		if ( $this->cursor['matched'] === $line_offset ) {
			return self::MATCHED;
		}

		// The list is in link order: an entry of a link the cursor has passed
		// is out of order, or listed twice.
		if ( $entry['link'] < $this->cursor['link'] ) {
			return self::MISMATCH;
		}

		while ( true ) {
			if ( microtime( true ) >= $deadline ) {
				return self::TIMEOUT;
			}

			$item = $this->next_item();

			if ( null === $item ) {
				return self::MISMATCH;
			}

			if ( true === $item ) {
				// The cursor's link ended: an entry of that link was never in
				// its inventory.
				if ( $this->cursor['link'] === $entry['link'] ) {
					return self::MISMATCH;
				}

				$this->next_link();
				continue;
			}

			if ( $this->cursor['link'] === $entry['link'] && $item['path'] === $entry['path'] ) {
				if ( $item['sizeBytes'] !== $entry['sizeBytes'] || ! hash_equals( $item['sha256'], $entry['sha256'] ) || $this->replaced_later( $item['path'], $entry['link'] ) ) {
					return self::MISMATCH;
				}

				$this->cursor['matched'] = $line_offset;

				return self::MATCHED;
			}

			// A file the list passed over is restored from a later link, or
			// deleted by one; otherwise the list left it out.
			if ( ! $this->replaced_later( $item['path'], $this->cursor['link'] ) ) {
				return self::MISMATCH;
			}
		}
	}

	/**
	 * At the list's end: every file the inventories still hold must be one a
	 * later link replaces or deletes. {@see self::MATCHED} once every link is
	 * read to its end.
	 *
	 * @param float $deadline A `microtime( true )` value.
	 * @return self::MATCHED|self::MISMATCH|self::TIMEOUT
	 */
	public function drain( float $deadline ): string {
		while ( $this->cursor['link'] < $this->link_count ) {
			if ( microtime( true ) >= $deadline ) {
				return self::TIMEOUT;
			}

			$item = $this->next_item();

			if ( null === $item ) {
				return self::MISMATCH;
			}

			if ( true === $item ) {
				$this->next_link();
				continue;
			}

			if ( ! $this->replaced_later( $item['path'], $this->cursor['link'] ) ) {
				return self::MISMATCH;
			}
		}

		return self::MATCHED;
	}

	/**
	 * Where the check stands, for the run state.
	 *
	 * @return Cursor
	 */
	public function cursor(): array {
		return $this->cursor;
	}

	/**
	 * Closes the inventory this tick read.
	 */
	public function close(): void {
		if ( false !== $this->handle ) {
			self::close_working_file( $this->handle );
		}

		$this->handle      = false;
		$this->handle_link = -1;
	}

	/**
	 * The cursor's next `files` item, decoded: `true` at the end of the
	 * link's files, null for anything the walker never writes (a head of
	 * another schema, a line that is not an item, a missing file).
	 *
	 * @return array{path: string, sizeBytes: int, sha256: string}|true|null
	 */
	private function next_item() {
		if ( $this->handle_link !== $this->cursor['link'] ) {
			$this->close();
			$this->handle = self::open_inventory( $this->backup_id, $this->cursor['link'] );

			if ( false === $this->handle ) {
				return null;
			}

			$this->handle_link = $this->cursor['link'];

			if ( 0 !== $this->cursor['offset'] && 0 !== fseek( $this->handle, $this->cursor['offset'] ) ) {
				return null;
			}
		}

		$handle = $this->handle;

		if ( false === $handle ) {
			return null;
		}

		if ( 0 === $this->cursor['offset'] ) {
			$head   = fgets( $handle );
			$schema = false === $head ? null : Brawnbase_Archive_Manifest_Format::schema_of_inventory_head( rtrim( $head, "\n" ) );

			// Only the schema whose files sit under `wp-content/`, which is
			// what each fetched entry's name is held to.
			if ( Brawnbase_Archive_Manifest_Format::SCHEMA_VERSION !== $schema ) {
				return null;
			}

			$this->cursor['offset'] = (int) ftell( $handle );
		}

		$line = fgets( $handle );

		if ( false === $line ) {
			return null;
		}

		$this->cursor['offset'] = (int) ftell( $handle );
		$line                   = rtrim( $line, "\n" );

		if ( Brawnbase_Archive_Manifest_Format::INVENTORY_DELETED_LINE === $line ) {
			return true;
		}

		$item = Brawnbase_Archive_Manifest_Format::inventory_item( $line );
		$path = Brawnbase_Archive_Manifest_Format::decode_path( $item );

		if (
			null === $path
			|| ! is_array( $item )
			|| ! is_int( $item['sizeBytes'] ?? null )
			|| ! is_string( $item['hash'] ?? null )
			|| 1 !== preg_match( '/^sha256:([0-9a-f]{64})$/', $item['hash'], $matches )
		) {
			return null;
		}

		return array(
			'path'      => $path,
			'sizeBytes' => $item['sizeBytes'],
			'sha256'    => $matches[1],
		);
	}

	/**
	 * Moves the cursor to the next link's first item.
	 */
	private function next_link(): void {
		$this->close();

		$this->cursor['link']  += 1;
		$this->cursor['offset'] = 0;
	}

	/**
	 * Whether a link after `$link` writes `$path`, or deletes it or a folder
	 * holding it, as the unpacker applies a link's `deleted` before its files.
	 *
	 * @param string $path The path, relative to `wp-content`.
	 * @param int    $link The link it is read from.
	 */
	private function replaced_later( string $path, int $link ): bool {
		if ( ( $this->written[ $path ] ?? -1 ) > $link ) {
			return true;
		}

		for ( $folder = $path; '' !== $folder; ) {
			if ( ( $this->deleted[ $folder ] ?? -1 ) > $link ) {
				return true;
			}

			$slash  = strrpos( $folder, '/' );
			$folder = false === $slash ? '' : substr( $folder, 0, $slash );
		}

		return false;
	}

	/**
	 * Opens link `$link`'s inventory for reading.
	 *
	 * @param string $backup_id The backup being restored.
	 * @param int    $link      The link.
	 * @return resource|false
	 */
	private static function open_inventory( string $backup_id, int $link ) {
		return self::open_working_file( Brawnbase_Restore_Local_Paths::inventory_path( $backup_id, $link ) );
	}

	/**
	 * Opens one of this class's working files in the restore's scratch folder
	 * for reading, a line at a time: an inventory, or its span as fetched
	 * (Vote 47's K-A, `plans/phase_112.md` `112.1l`, extended to them by
	 * `112.1n`'s vote). `WP_Filesystem` reads only whole files, and a large
	 * site's inventory runs to tens of MB on a 128M host.
	 *
	 * @param string $path The working file.
	 * @return resource|false
	 */
	private static function open_working_file( string $path ) {
		return @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked by each caller; see the docblock.
	}

	/**
	 * Closes what {@see self::open_working_file()} opened.
	 *
	 * @param resource $handle The working file.
	 */
	private static function close_working_file( $handle ): void {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes what open_working_file() opened; see its docblock.
	}

	/**
	 * Gives up on restoring only what changed, as the check does.
	 *
	 * @param array<string, mixed> $state  The run state.
	 * @param string               $reason Why.
	 * @return array{status: 'fallback', state: array<string, mixed>, reason: string}
	 */
	private static function fallback( array $state, string $reason ): array {
		return Brawnbase_Restore_File_Check::fallback( $state, $reason );
	}
}
