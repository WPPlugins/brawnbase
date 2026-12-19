<?php
/**
 * Writes one archive entry, read from its own bytes, after checking it against the backup's manifest.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A per-file restore (`plans/phase_105.md` `105.9ae`) fetches each changed
 * file's span of its archive, `[offset, end)` as the cloud's file list gives
 * it (`docs/adr/0037` § *Amendment: a restore's file list*), never the whole
 * archive, so `ZipArchive` cannot open what it holds. This class reads the
 * entry the way the zip format lays it out: the 30-byte local header at the
 * span's start, the name and extra field it sizes, then `compressedSize` bytes
 * of data, stored or deflated.
 *
 * **Nothing is written unless it is exactly the backup's file.** The data is
 * inflated into a file beside the target, hashed as it is written, and renamed
 * into place only when its length and SHA-256 equal the list's, which come from
 * the archive's own manifest. A span cut short, a header that names another
 * method, an encrypted entry or a stream that does not inflate are each refused
 * the same way, and the caller fetches the bytes again or the archive whole.
 *
 * Every read stays inside the span: a header whose name and extra field, or
 * whose data, would run past `end` is refused before anything is read from
 * beyond it.
 *
 * **The local header must name the file** (`plans/phase_112.md` `112.1n`): a
 * span the list points at another entry of the archive is refused by its
 * name before its bytes are read, as well as by their hash after.
 */
final class Brawnbase_Restore_Zip_Entry {

	/**
	 * A local file header's fixed part, before its name and extra field.
	 */
	private const LOCAL_HEADER_BYTES = 30;

	private const LOCAL_HEADER_SIGNATURE = 0x04034b50;

	/**
	 * The zip format's own bound on a name: its length is two bytes.
	 */
	private const MAX_NAME_BYTES = 65535;

	private const METHOD_STORED = 0;

	private const METHOD_DEFLATE = 8;

	/**
	 * General-purpose flag bit 0: the entry is encrypted.
	 */
	private const FLAG_ENCRYPTED = 0x0001;

	/**
	 * How much compressed data one read takes. Small, since deflate expands
	 * by up to 1032 to 1: 8 KB inflates to at most about 8 MB in memory, well
	 * inside a shared host's `memory_limit` beside WordPress itself; 64 KB
	 * could take 66 MB (`113.6`'s security pass, finding C).
	 */
	private const READ_CHUNK_BYTES = 8192;

	/**
	 * Writes the entry whose span starts at `$position` in `$handle` to
	 * `$target`, when it is exactly the file the list describes.
	 *
	 * @param resource             $handle   An open, seekable handle on bytes holding the span.
	 * @param int                  $position Where the span starts in `$handle`.
	 * @param array<string, mixed> $entry    One normalised list entry ({@see Brawnbase_Restore_File_List::entry()}).
	 * @param string               $target   Where the file goes.
	 * @param WP_Filesystem_Base   $filesystem WordPress's filesystem, which moves the verified file into place.
	 * @param array                $names    The names the entry's local header may carry.
	 * @phpstan-param list<string> $names
	 */
	public static function write( $handle, int $position, array $entry, string $target, WP_Filesystem_Base $filesystem, array $names ): bool {
		$span = (int) $entry['end'] - (int) $entry['offset'];

		if ( $span < self::LOCAL_HEADER_BYTES || 0 !== fseek( $handle, $position ) ) {
			return false;
		}

		// The fixed header and as much of the name as the span holds, in one
		// read: the name is checked before any data is (`112.1n`).
		$header = fread( $handle, min( $span, self::LOCAL_HEADER_BYTES + self::MAX_NAME_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- the restore's own working file; see Brawnbase_Restore_Unpacker's note on direct filesystem calls.

		if ( false === $header || strlen( $header ) < self::LOCAL_HEADER_BYTES ) {
			return false;
		}

		/**
		 * The local header's fields, little-endian.
		 *
		 * @var array{signature: int, version: int, flags: int, method: int, time: int, date: int, crc: int, compressed: int, uncompressed: int, name_length: int, extra_length: int}|false $fields
		 */
		$fields = unpack( 'Vsignature/vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vname_length/vextra_length', substr( $header, 0, self::LOCAL_HEADER_BYTES ) );

		if (
			false === $fields
			|| self::LOCAL_HEADER_SIGNATURE !== $fields['signature']
			|| 0 !== ( $fields['flags'] & self::FLAG_ENCRYPTED )
			|| (int) $entry['method'] !== $fields['method']
			|| ! in_array( $fields['method'], array( self::METHOD_STORED, self::METHOD_DEFLATE ), true )
		) {
			return false;
		}

		$data_offset = self::LOCAL_HEADER_BYTES + $fields['name_length'] + $fields['extra_length'];
		$data_length = (int) $entry['compressedSize'];

		$name = substr( $header, self::LOCAL_HEADER_BYTES, $fields['name_length'] );

		if (
			$data_offset + $data_length > $span
			|| $fields['name_length'] < 1
			|| strlen( $name ) !== $fields['name_length']
			|| ! in_array( $name, $names, true )
			|| 0 !== fseek( $handle, $position + $data_offset )
		) {
			return false;
		}

		return self::inflate_to( $handle, $data_length, self::METHOD_DEFLATE === $fields['method'], $entry, $target, $filesystem );
	}

	/**
	 * Inflates `$length` bytes from `$handle` into a file beside `$target`,
	 * then renames it into place when it matches the entry.
	 *
	 * @param resource             $handle   Positioned at the entry's data.
	 * @param int                  $length   The compressed data's length.
	 * @param bool                 $deflated Whether the data is deflated rather than stored.
	 * @param array<string, mixed> $entry    The list entry.
	 * @param string               $target   Where the file goes.
	 * @param WP_Filesystem_Base   $filesystem WordPress's filesystem.
	 */
	private static function inflate_to( $handle, int $length, bool $deflated, array $entry, string $target, WP_Filesystem_Base $filesystem ): bool {
		if ( ! wp_mkdir_p( dirname( $target ) ) ) {
			return false;
		}

		$partial = $target . '.brawnbase-part';
		$output  = @fopen( $partial, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- checked below; the restore's own staging tree.

		if ( false === $output ) {
			return false;
		}

		$inflater = null;

		if ( $deflated ) {
			$inflater = inflate_init( ZLIB_ENCODING_RAW );

			if ( false === $inflater ) {
				fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				wp_delete_file( $partial );

				return false;
			}
		}

		$hash    = hash_init( 'sha256' );
		$written = 0;
		$left    = $length;
		$ok      = true;

		while ( $ok && $left > 0 ) {
			$chunk = fread( $handle, min( self::READ_CHUNK_BYTES, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

			if ( false === $chunk || '' === $chunk ) {
				$ok = false;
				break;
			}

			$left -= strlen( $chunk );
			$bytes = null !== $inflater ? @inflate_add( $inflater, $chunk, 0 === $left ? ZLIB_FINISH : ZLIB_SYNC_FLUSH ) : $chunk; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a corrupt stream is a refusal, checked below.

			if ( false === $bytes ) {
				$ok = false;
				break;
			}

			// Never more than the file the list describes: a stream that
			// inflates past it is refused before it fills the disk.
			$ok = self::emit( $output, $hash, $bytes, $written ) && $written <= (int) $entry['sizeBytes'];
		}

		if ( $ok && 0 === $length && null !== $inflater ) {
			$bytes = @inflate_add( $inflater, '', ZLIB_FINISH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
			$ok    = false !== $bytes && self::emit( $output, $hash, $bytes, $written );
		}

		$closed = fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$ok     = $ok && $closed && 0 === $left
			&& $written === (int) $entry['sizeBytes']
			&& hash_equals( (string) $entry['sha256'], hash_final( $hash ) );

		// WordPress's own move, as every other move of the restore since
		// `112.1g` (`plans/phase_112.md`), keeping rename()'s rules: a file
		// replaces a file or a link, never a folder, and the move itself never
		// overwrites, since WP_Filesystem_Direct::move() would first delete
		// whatever stands there, a folder's whole tree included (`112.1l`).
		if ( $ok && is_dir( $target ) && ! is_link( $target ) ) {
			$ok = false;
		} elseif ( $ok && ( file_exists( $target ) || is_link( $target ) ) ) {
			wp_delete_file( $target );
		}

		if ( $ok && $filesystem->move( $partial, $target ) ) {
			return true;
		}

		wp_delete_file( $partial );

		return false;
	}

	/**
	 * Writes and hashes one piece of the inflated file.
	 *
	 * @param resource    $output  The partial file.
	 * @param HashContext $hash    The running SHA-256.
	 * @param string      $bytes   The piece.
	 * @param int         $written The bytes written so far, updated.
	 */
	private static function emit( $output, HashContext $hash, string $bytes, int &$written ): bool {
		if ( '' === $bytes ) {
			return true;
		}

		hash_update( $hash, $bytes );

		$count = fwrite( $output, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		if ( false === $count || strlen( $bytes ) !== $count ) {
			return false;
		}

		$written += $count;

		return true;
	}
}
