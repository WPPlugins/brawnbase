<?php
/**
 * Reads a full-site restore's file list, the cloud's NDJSON, one line at a time.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-path-safety.php';
require_once __DIR__ . '/class-brawnbase-archive-manifest-format.php';

/**
 * `GET api/site-backup/backups/{backup}/full-site-files`
 * (`docs/adr/0037` § *Amendment: a restore's file list*, `plans/phase_105.md`
 * `105.9ab`): a header line naming the chain and the fetch values, then one
 * line per file the restore writes, in archive order.
 *
 * **The cloud is semi-trusted, so every field is checked here and nothing
 * else reads a line raw.** A header that does not describe the chain this
 * restore downloads, or a line that is not a file this restore can write
 * safely, makes the list unusable, and the restore downloads whole archives
 * instead, as before the list existed: never slower than today, never a
 * half-checked site.
 *
 * **Each link may name its inventory** (`plans/phase_112.md` `112.1n`): the
 * span of the archive's own `manifest.json`, which a restore of a backup this
 * site recorded fetches by range and hashes against its own record, then
 * checks every line of the list against ({@see Brawnbase_Restore_Inventory_Check}).
 *
 * @phpstan-type InventorySpan array{offset: int, end: int, compressedSize: int, method: int, sizeBytes: int}
 * @phpstan-type Header array{file_count: int, bytes: int, join_gap_bytes: int, whole_link_percent: int, inventories: list<InventorySpan>|null}
 * @phpstan-type Entry array{path: string, sizeBytes: int, sha256: string, link: int, offset: int, end: int, compressedSize: int, method: int}
 */
final class Brawnbase_Restore_File_List {

	/**
	 * The list format this plugin reads.
	 */
	public const FORMAT_VERSION = 1;

	/**
	 * The longest line read: one entry is a path (core's longest is 4,096
	 * bytes, base64 a third more) and a few numbers, so 1 MB holds any real
	 * one, and a line with no end is never read into memory whole.
	 */
	public const LINE_MAX_BYTES = 1048576;

	/**
	 * The header, checked against the chain the restore downloads: the same
	 * number of links, each with the same checksum and size, in the same
	 * order. Null when it is not a header this plugin reads.
	 *
	 * @param mixed                                           $line  The first line, decoded.
	 * @param list<array{checksum: mixed, size_bytes: mixed}> $chain The run's `files_chain`.
	 * @return Header|null
	 */
	public static function header( $line, array $chain ): ?array {
		if ( ! is_array( $line ) || self::FORMAT_VERSION !== ( $line['version'] ?? null ) || ! is_array( $line['links'] ?? null ) ) {
			return null;
		}

		$links = array_values( $line['links'] );

		if ( count( $links ) !== count( $chain ) ) {
			return null;
		}

		$inventories = array();
		$every_link  = true;

		foreach ( $links as $index => $link ) {
			if (
				! is_array( $link )
				|| ! is_string( $link['checksum'] ?? null )
				|| $link['checksum'] !== $chain[ $index ]['checksum']
				|| ! is_int( $link['sizeBytes'] ?? null )
				|| $link['sizeBytes'] !== (int) $chain[ $index ]['size_bytes']
			) {
				return null;
			}

			$span = self::inventory_span( $link['inventory'] ?? null, $link['sizeBytes'] );

			// One link without its inventory leaves the list without any: the
			// check needs every link's.
			if ( null === $span ) {
				$every_link = false;
			} else {
				$inventories[] = $span;
			}
		}

		$file_count = $line['fileCount'] ?? null;
		$bytes      = $line['bytes'] ?? null;
		$gap        = $line['joinGapBytes'] ?? null;
		$percent    = $line['wholeLinkPercent'] ?? null;

		if ( ! is_int( $file_count ) || $file_count < 0 || ! is_int( $bytes ) || $bytes < 0 || ! is_int( $gap ) || $gap < 0 || ! is_int( $percent ) || $percent < 1 || $percent > 100 ) {
			return null;
		}

		return array(
			'file_count'         => $file_count,
			'bytes'              => $bytes,
			'join_gap_bytes'     => $gap,
			'whole_link_percent' => $percent,
			'inventories'        => $every_link && array() !== $inventories ? $inventories : null,
		);
	}

	/**
	 * A link's inventory span, or null when it names none this restore can
	 * read: inside the archive, stored or deflated.
	 *
	 * @param mixed $span         The link's `inventory`.
	 * @param int   $archive_size The archive's size.
	 * @return InventorySpan|null
	 */
	private static function inventory_span( $span, int $archive_size ): ?array {
		if ( ! is_array( $span ) ) {
			return null;
		}

		$offset     = $span['offset'] ?? null;
		$end        = $span['end'] ?? null;
		$compressed = $span['compressedSize'] ?? null;
		$method     = $span['method'] ?? null;
		$size       = $span['sizeBytes'] ?? null;

		if (
			! is_int( $offset ) || $offset < 0
			|| ! is_int( $end ) || $end <= $offset || $end > $archive_size
			|| ! is_int( $compressed ) || $compressed < 0 || $compressed > $end - $offset
			|| ! is_int( $method )
			|| ! is_int( $size ) || $size < 0
		) {
			return null;
		}

		return array(
			'offset'         => $offset,
			'end'            => $end,
			'compressedSize' => $compressed,
			'method'         => $method,
			'sizeBytes'      => $size,
		);
	}

	/**
	 * One file line, normalised, or null when it is not a file this restore
	 * can write safely: a path that could leave the staging folder, a span
	 * outside its archive, a hash that is not SHA-256.
	 *
	 * @param mixed                                           $line  One line, decoded.
	 * @param list<array{checksum: mixed, size_bytes: mixed}> $chain The run's `files_chain`.
	 * @return Entry|null
	 */
	public static function entry( $line, array $chain ): ?array {
		if ( ! is_array( $line ) ) {
			return null;
		}

		$path = Brawnbase_Archive_Manifest_Format::decode_path( $line );

		// A NUL byte makes PHP's file functions throw rather than fail, so a
		// path holding one would stop every tick instead of falling back.
		if ( null === $path || str_contains( $path, "\0" ) || Brawnbase_Path_Safety::is_unsafe_relative_path( $path ) ) {
			return null;
		}

		$size       = $line['sizeBytes'] ?? null;
		$sha256     = $line['sha256'] ?? null;
		$link       = $line['link'] ?? null;
		$offset     = $line['offset'] ?? null;
		$end        = $line['end'] ?? null;
		$compressed = $line['compressedSize'] ?? null;
		$method     = $line['method'] ?? null;

		if (
			! is_int( $size ) || $size < 0
			|| ! is_string( $sha256 ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $sha256 )
			|| ! is_int( $link ) || ! isset( $chain[ $link ] )
			|| ! is_int( $offset ) || $offset < 0
			|| ! is_int( $end ) || $end <= $offset || $end > (int) $chain[ $link ]['size_bytes']
			|| ! is_int( $compressed ) || $compressed < 0
			|| ! is_int( $method )
		) {
			return null;
		}

		return array(
			'path'           => $path,
			'sizeBytes'      => $size,
			'sha256'         => $sha256,
			'link'           => $link,
			'offset'         => $offset,
			'end'            => $end,
			'compressedSize' => $compressed,
			'method'         => $method,
		);
	}

	/**
	 * Reads the next line from `$handle` and decodes it. Null at the end of
	 * the file; false for a line that is not JSON or is longer than
	 * {@see self::LINE_MAX_BYTES}.
	 *
	 * @param resource $handle An open handle on an NDJSON file.
	 * @return mixed
	 * @phpstan-impure Each call reads the handle's next line.
	 */
	public static function read_line( $handle ) {
		// `fgets()` reads one byte fewer than its length: room for a line of
		// the cap and its newline.
		$line = fgets( $handle, self::LINE_MAX_BYTES + 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- the restore's own working file.

		if ( false === $line ) {
			return null;
		}

		// A line cut at the cap, not at its end: never decoded, and never
		// read into memory whole (`113.6`'s security pass, finding C).
		if ( ! str_ends_with( $line, "\n" ) && ! feof( $handle ) ) {
			return false;
		}

		$decoded = json_decode( $line, true );

		return null === $decoded ? false : $decoded;
	}

	/**
	 * One entry as the fetch list stores it: a line of JSON, path encoded as
	 * the manifest encodes it, so a name that is not UTF-8 survives.
	 *
	 * @param array $entry A normalised entry.
	 * @phpstan-param Entry $entry
	 */
	public static function encode( array $entry ): string {
		$path = Brawnbase_Archive_Manifest_Format::is_utf8( $entry['path'] )
			? array( 'path' => $entry['path'] )
			: array( 'pathBase64' => base64_encode( $entry['path'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the manifest's own encoding of a name that is not UTF-8, as Brawnbase_Archive_Manifest_Format::encode_path() writes it.

		unset( $entry['path'] );

		return (string) wp_json_encode( $path + $entry ) . "\n";
	}
}
