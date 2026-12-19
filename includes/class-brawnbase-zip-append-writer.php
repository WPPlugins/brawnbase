<?php
/**
 * An append-only zip writer for the full-site archiver.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes one standard zip across many requests, appending each entry exactly
 * once.
 *
 * **Why not `ZipArchive`.** libzip never appends in place: every `close()` of
 * an archive that was reopened writes a complete new copy to a temporary file
 * and renames it over the old one. The walker closed and reopened its archive
 * every few files, so each flush rewrote everything zipped so far and the
 * bytes written grew with the square of the file count. Measured in
 * `plans/phase_87.md` `87.2c`: adding a one-byte file to a 16 MB archive wrote
 * 16 MB. A 1 GB uploads folder followed by the site's plugin and theme files
 * wrote enough to fill a 170 GB disk. On a customer's host that is terabytes
 * of writes per backup, and twice the archive's size free at every flush.
 *
 * **How this stays a standard zip.** Each file's local header and its data
 * (raw deflate, or stored as it is: see below, streamed in chunks) are
 * appended once. The CRC and sizes are
 * known only afterwards, so they are patched into that local header in place;
 * this writer owns its file, so no data descriptor is needed. Each entry's
 * central-directory record is appended to a side file as it is written, and
 * {@see self::finish()} appends that file and the end-of-central-directory
 * records once. ZIP64 records are used where a size, an offset or the entry
 * count needs them (APPNOTE 6.3.10 §4.3.14, §4.5.3). Both readers, the
 * plugin's restore and the cloud, use `ZipArchive`, which reads either form.
 *
 * **Resumable.** The state records how many bytes of each file are
 * committed. Every call truncates both files back to those counts first, so
 * a request that died halfway through an entry leaves nothing torn behind,
 * and a call repeated with the same state (a tick that finished its work
 * but died before saving) writes the same bytes again. A file found SHORTER
 * than its count was lost, and is refused rather than padded. Neither file
 * is deleted here: the run's purge (`Brawnbase_Archive_Local_Paths::purge()`)
 * removes both.
 *
 * **Already-compressed files are stored, not deflated** (method 0,
 * `plans/phase_105.md` `105.9i4`): images, video, audio, archives, web fonts
 * and PDFs, by extension ({@see self::stored_extensions()}). Deflate saves
 * almost nothing on them and costs this host's CPU; stored, one file of a
 * backup is a byte range the cloud can serve, preview, resume and seek with
 * nothing unpacked at the edge (`docs/adr/0037`). Every reader takes both
 * methods: `ZipArchive` in the whole restore, `Brawnbase_Restore_Zip_Entry`
 * in the per-file one, and the cloud's own reader.
 *
 * Plain PHP apart from `esc_html()` and `apply_filters()`, which
 * `tests/bootstrap.php` stubs, so `tests/Unit` reads what it writes with a
 * real `ZipArchive`.
 */
final class Brawnbase_Zip_Append_Writer {

	/**
	 * Bytes read from a source file per step: bounds memory whatever the
	 * file's size.
	 */
	private const READ_CHUNK_BYTES = 1048576;

	/**
	 * At or above this many uncompressed bytes an entry is written with ZIP64
	 * sizes. Below 4 GiB on purpose: deflate can make an incompressible file
	 * slightly LARGER, and the local header's size fields are fixed before
	 * the compressed size is known.
	 */
	private const ZIP64_ENTRY_THRESHOLD = 0xF0000000;

	private const UINT32_MAX = 0xFFFFFFFF;

	private const UINT16_MAX = 0xFFFF;

	private const METHOD_STORED = 0;

	private const METHOD_DEFLATE = 8;

	/**
	 * Types whose bytes are already compressed, stored as they are. Raw
	 * images, plain text and anything unlisted are still deflated.
	 */
	private const STORED_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'mp4', 'webm', 'mp3', 'm4a', 'ogg', 'zip', 'gz', 'woff2', 'pdf' );

	private const VERSION_DEFAULT = 20;

	private const VERSION_ZIP64 = 45;

	/**
	 * General-purpose flag bit 11: the entry name is UTF-8.
	 */
	private const FLAG_UTF8_NAME = 0x0800;

	/**
	 * 1980-01-01 00:00:00 UTC, the earliest moment MS-DOS time can hold.
	 * Entry times are written in UTC (`gmdate()`), whatever default timezone
	 * another plugin has set, so this always reads back as that date.
	 */
	private const DOS_EPOCH = 315532800;

	/**
	 * Starts a new archive, discarding anything at either path.
	 *
	 * @param string $zip_path       The archive to write.
	 * @param string $directory_path Scratch file for the central-directory records.
	 * @return array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int}
	 *
	 * @throws RuntimeException If either file cannot be created.
	 */
	public static function begin( string $zip_path, string $directory_path ): array {
		foreach ( array( $zip_path, $directory_path ) as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- this run's own local scratch file; see the walker's docblock.
			if ( false === file_put_contents( $path, '' ) ) {
				throw new RuntimeException( esc_html( 'Brawnbase: unable to create the archive scratch files.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
			}
		}

		return array(
			'zip_path'        => $zip_path,
			'directory_path'  => $directory_path,
			'committed_bytes' => 0,
			'directory_bytes' => 0,
			'entries'         => 0,
		);
	}

	/**
	 * Appends one file as one entry.
	 *
	 * @param array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int} $state       The writer's state.
	 * @param string                                                                                                    $source_path The file to add.
	 * @param string                                                                                                    $entry_name  Its path inside the archive.
	 * @param list<string>|null                                                                                         $stored_extensions {@see self::stored_extensions()}, read once by a caller adding many files; `null` reads it here.
	 * @return array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int}|null The new state, or `null` when the source could not be read (nothing was written).
	 *
	 * @throws RuntimeException If the archive cannot be written (a full disk, a permissions change).
	 */
	public static function add_file( array $state, string $source_path, string $entry_name, ?array $stored_extensions = null ): ?array {
		$size  = @filesize( $source_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that vanished since the walker listed it is skipped, not fatal.
		$input = false === $size ? false : @fopen( $source_path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- as above; streaming a file this plugin does not own.

		if ( false === $input ) {
			return null;
		}

		$zip       = self::open_at( $state['zip_path'], $state['committed_bytes'] );
		$directory = self::open_at( $state['directory_path'], $state['directory_bytes'] );

		try {
			$offset       = $state['committed_bytes'];
			$method       = self::method_for( $entry_name, $stored_extensions ?? self::stored_extensions() );
			$zip64_entry  = $size >= self::ZIP64_ENTRY_THRESHOLD;
			$utf8_name    = 1 === preg_match( '//u', $entry_name );
			$flags        = $utf8_name ? self::FLAG_UTF8_NAME : 0;
			$version      = $zip64_entry ? self::VERSION_ZIP64 : self::VERSION_DEFAULT;
			$dos          = self::dos_time( (int) @filemtime( $source_path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable mtime becomes 1980-01-01.
			$local_extra  = $zip64_entry ? pack( 'vvPP', 0x0001, 16, 0, 0 ) : '';
			$header_bytes = 30 + strlen( $entry_name ) + strlen( $local_extra );

			// Sizes and CRC are patched in below, once the data is written.
			self::write(
				$zip,
				pack( 'VvvvvvVVVvv', 0x04034b50, $version, $flags, $method, $dos[0], $dos[1], 0, $zip64_entry ? self::UINT32_MAX : 0, $zip64_entry ? self::UINT32_MAX : 0, strlen( $entry_name ), strlen( $local_extra ) ) . $entry_name . $local_extra
			);

			list( $crc, $compressed, $uncompressed ) = self::write_data( $input, $zip, self::METHOD_DEFLATE === $method );

			if ( $zip64_entry ) {
				self::write_at( $zip, $offset + 14, pack( 'V', $crc ) );
				self::write_at( $zip, $offset + 30 + strlen( $entry_name ) + 4, pack( 'PP', $uncompressed, $compressed ) );
			} else {
				if ( $compressed >= self::UINT32_MAX || $uncompressed >= self::UINT32_MAX ) {
					// The file grew past the threshold after it was measured.
					throw new RuntimeException( esc_html( 'Brawnbase: a file grew past 4 GiB while it was being archived.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
				}

				self::write_at( $zip, $offset + 14, pack( 'VVV', $crc, $compressed, $uncompressed ) );
			}

			// The central-directory record. ZIP64 extra fields carry exactly the
			// values whose 32-bit field holds 0xFFFFFFFF, in APPNOTE's order.
			$zip64_fields = '';
			$cd_size      = $uncompressed;
			$cd_csize     = $compressed;
			$cd_offset    = $offset;

			if ( $uncompressed >= self::UINT32_MAX || $zip64_entry ) {
				$zip64_fields .= pack( 'P', $uncompressed );
				$cd_size       = self::UINT32_MAX;
			}

			if ( $compressed >= self::UINT32_MAX || $zip64_entry ) {
				$zip64_fields .= pack( 'P', $compressed );
				$cd_csize      = self::UINT32_MAX;
			}

			if ( $offset >= self::UINT32_MAX ) {
				$zip64_fields .= pack( 'P', $offset );
				$cd_offset     = self::UINT32_MAX;
			}

			$cd_extra   = '' === $zip64_fields ? '' : pack( 'vv', 0x0001, strlen( $zip64_fields ) ) . $zip64_fields;
			$cd_version = '' === $zip64_fields ? $version : self::VERSION_ZIP64;
			$record     = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, $cd_version, $cd_version, $flags, $method, $dos[0], $dos[1], $crc, $cd_csize, $cd_size, strlen( $entry_name ), strlen( $cd_extra ), 0, 0, 0, 0, $cd_offset ) . $entry_name . $cd_extra;

			self::write( $directory, $record );

			$state['committed_bytes'] = $offset + $header_bytes + $compressed;
			$state['directory_bytes'] = $state['directory_bytes'] + strlen( $record );
			$state['entries']         = $state['entries'] + 1;
		} finally {
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $state;
	}

	/**
	 * Appends the central directory and the end records, completing the zip.
	 * Repeatable with the same state; the directory scratch file is kept
	 * for that reason (see the class docblock).
	 *
	 * @param array{zip_path: string, directory_path: string, committed_bytes: int, directory_bytes: int, entries: int} $state The writer's state.
	 *
	 * @throws RuntimeException If the archive cannot be written.
	 */
	public static function finish( array $state ): void {
		$zip       = self::open_at( $state['zip_path'], $state['committed_bytes'] );
		$directory = self::open_at( $state['directory_path'], $state['directory_bytes'] );

		try {
			rewind( $directory );

			$cd_offset = $state['committed_bytes'];
			$copied    = stream_copy_to_stream( $directory, $zip );

			if ( $copied !== $state['directory_bytes'] ) {
				throw new RuntimeException( esc_html( 'Brawnbase: unable to write the archive\'s central directory.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
			}

			$cd_size = $state['directory_bytes'];
			$entries = $state['entries'];
			$zip64   = $entries >= self::UINT16_MAX || $cd_size >= self::UINT32_MAX || $cd_offset >= self::UINT32_MAX;

			if ( $zip64 ) {
				$record_offset = $cd_offset + $cd_size;

				self::write( $zip, pack( 'VPvvVVPPPP', 0x06064b50, 44, self::VERSION_ZIP64, self::VERSION_ZIP64, 0, 0, $entries, $entries, $cd_size, $cd_offset ) );
				self::write( $zip, pack( 'VVPV', 0x07064b50, 0, $record_offset, 1 ) );
			}

			self::write(
				$zip,
				pack(
					'VvvvvVVv',
					0x06054b50,
					0,
					0,
					$zip64 ? self::UINT16_MAX : $entries,
					$zip64 ? self::UINT16_MAX : $entries,
					$zip64 ? self::UINT32_MAX : $cd_size,
					$zip64 ? self::UINT32_MAX : $cd_offset,
					0
				)
			);
		} finally {
			fclose( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * Whether `$entry_name` is written stored or deflated: stored when its
	 * extension, case aside, is one `$stored_extensions` lists. The name's
	 * last segment is found by byte, not with `basename()`, whose result
	 * depends on the host's locale for a multibyte name.
	 *
	 * @param string             $entry_name        The entry's path inside the archive.
	 * @param array<int, string> $stored_extensions Lowercase extensions, without the dot.
	 */
	private static function method_for( string $entry_name, array $stored_extensions ): int {
		$slash = strrpos( $entry_name, '/' );
		$base  = false === $slash ? $entry_name : substr( $entry_name, $slash + 1 );
		$dot   = strrpos( $base, '.' );

		if ( false === $dot ) {
			return self::METHOD_DEFLATE;
		}

		return in_array( strtolower( substr( $base, $dot + 1 ) ), $stored_extensions, true ) ? self::METHOD_STORED : self::METHOD_DEFLATE;
	}

	/**
	 * The extensions stored rather than deflated, filterable for a site
	 * whose media is something else again. Read once per walker tick, not
	 * per file: the filter's answer does not change within a request.
	 *
	 * @return list<string> Lowercase, without a leading dot or spaces.
	 */
	public static function stored_extensions(): array {
		/**
		 * Filters which file extensions a full-site archive stores as they
		 * are rather than deflating, lowercase and without the dot. Stored
		 * files cost no compression on this host and can be previewed and
		 * downloaded one by one from the cloud with nothing unpacked.
		 *
		 * @param list<string> $extensions Default: common image, video, audio, archive, web font and PDF types.
		 */
		$filtered = apply_filters( 'brawnbase_archive_stored_extensions', self::STORED_EXTENSIONS );

		/**
		 * Whatever a callback returned. PHPStan types `apply_filters()` by the
		 * hook's documented parameter, but another plugin's callback can
		 * return anything, so each check below stays.
		 *
		 * @var mixed $extensions
		 */
		$extensions = $filtered;

		if ( ! is_array( $extensions ) ) {
			return self::STORED_EXTENSIONS;
		}

		$normalised = array();

		foreach ( $extensions as $extension ) {
			// A leading dot, stray spaces and capitals are how a person writes one.
			$extension = is_string( $extension ) ? strtolower( ltrim( trim( $extension ), '.' ) ) : '';

			if ( '' !== $extension ) {
				$normalised[] = $extension;
			}
		}

		return $normalised;
	}

	/**
	 * Streams `$input` into `$output`, as raw deflate or as it is.
	 *
	 * @param resource $input   The source file.
	 * @param resource $output  The archive, positioned at the entry's data.
	 * @param bool     $deflate Whether to deflate it; a stored entry is copied byte for byte.
	 * @return array{0: int, 1: int, 2: int} CRC-32, bytes written, uncompressed bytes.
	 *
	 * @throws RuntimeException If compression, a read or a write fails.
	 */
	private static function write_data( $input, $output, bool $deflate ): array {
		$deflater = $deflate ? deflate_init( ZLIB_ENCODING_RAW ) : null;
		$crc      = hash_init( 'crc32b' );

		if ( false === $deflater ) {
			throw new RuntimeException( esc_html( 'Brawnbase: zlib is unavailable.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		$written      = 0;
		$uncompressed = 0;

		while ( ! feof( $input ) ) {
			$chunk = fread( $input, self::READ_CHUNK_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $chunk ) {
				throw new RuntimeException( esc_html( 'Brawnbase: a file could not be read while it was being archived.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
			}

			if ( '' === $chunk ) {
				continue;
			}

			hash_update( $crc, $chunk );
			$uncompressed += strlen( $chunk );
			$written      += self::write( $output, null === $deflater ? $chunk : (string) deflate_add( $deflater, $chunk, ZLIB_NO_FLUSH ) );
		}

		if ( null !== $deflater ) {
			$written += self::write( $output, (string) deflate_add( $deflater, '', ZLIB_FINISH ) );
		}

		return array( (int) hexdec( hash_final( $crc ) ), $written, $uncompressed );
	}

	/**
	 * Opens `$path` for writing positioned at `$committed`, cutting off
	 * anything past it that an interrupted request left behind.
	 *
	 * @param string $path      The file.
	 * @param int    $committed Its committed length.
	 * @return resource
	 *
	 * @throws RuntimeException If it is missing or shorter than `$committed` (its committed bytes were lost: padding it would write zeros into the archive), `$committed` is negative (corrupt state), or it cannot be opened or truncated.
	 */
	private static function open_at( string $path, int $committed ) {
		clearstatcache( true, $path );
		$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file is reported below.

		if ( false === $size || $committed < 0 || $size < $committed ) {
			throw new RuntimeException( esc_html( 'Brawnbase: an archive scratch file is missing or shorter than its committed length.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		$handle = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- this run's own local scratch file.

		if ( false === $handle || ! ftruncate( $handle, $committed ) || 0 !== fseek( $handle, $committed ) ) {
			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}

			throw new RuntimeException( esc_html( 'Brawnbase: unable to open the archive for writing.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		return $handle;
	}

	/**
	 * Writes all of `$bytes` at the handle's position.
	 *
	 * @param resource $handle The file.
	 * @param string   $bytes  What to write.
	 * @return int How many bytes were written.
	 *
	 * @throws RuntimeException On a short write (a full disk).
	 */
	private static function write( $handle, string $bytes ): int {
		if ( '' === $bytes ) {
			return 0;
		}

		$written = fwrite( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		if ( false === $written || strlen( $bytes ) !== $written ) {
			throw new RuntimeException( esc_html( 'Brawnbase: a write to the archive failed; the disk may be full.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		return $written;
	}

	/**
	 * Overwrites bytes at `$position`, then returns to the end of the file.
	 *
	 * @param resource $handle   The file.
	 * @param int      $position Where to write.
	 * @param string   $bytes    What to write.
	 *
	 * @throws RuntimeException If the seek or the write fails.
	 */
	private static function write_at( $handle, int $position, string $bytes ): void {
		if ( 0 !== fseek( $handle, $position ) ) {
			throw new RuntimeException( esc_html( 'Brawnbase: unable to patch an archive entry\'s header.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		self::write( $handle, $bytes );
		fseek( $handle, 0, SEEK_END );
	}

	/**
	 * A Unix timestamp as MS-DOS time and date, clamped to the format's 1980 epoch.
	 *
	 * @param int $timestamp Seconds since the Unix epoch.
	 * @return array{0: int, 1: int} DOS time, DOS date.
	 */
	private static function dos_time( int $timestamp ): array {
		list( $year, $month, $day, $hour, $minute, $second ) = array_map( 'intval', explode( ' ', gmdate( 'Y n j G i s', max( $timestamp, self::DOS_EPOCH ) ) ) );

		return array(
			( $hour << 11 ) | ( $minute << 5 ) | intdiv( $second, 2 ),
			( ( $year - 1980 ) << 9 ) | ( $month << 5 ) | $day,
		);
	}
}
