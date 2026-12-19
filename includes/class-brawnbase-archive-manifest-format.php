<?php
/**
 * The full-site files archive's layout, shared by capture and restore.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Where a full-site files archive keeps its inventory and the site's files,
 * and how a path is written into that inventory.
 *
 * **Schema 3 (`plans/phase_87.md` `87.2b`) puts every site file under
 * `wp-content/` in the zip.** Until then the files sat at the zip root beside
 * the archive's own `manifest.json`, so a site file at
 * `wp-content/manifest.json` was either overwritten by it (the `ZipArchive`
 * walker) or left out of the backup (`87.2c`'s stopgap). Under the prefix no
 * site file can share the inventory's name. Paths INSIDE the manifest stay
 * relative to `wp-content`, as in every earlier schema, so what a reader
 * keys by does not change; only the entry name in the zip does. Readers
 * still accept schemas 1 and 2, whose files are at the root: a restore chain
 * can start from a baseline an older plugin captured.
 *
 * **A path that is not UTF-8 is written as `pathBase64`, never `path`.**
 * Linux allows any bytes in a file name, and JSON holds only UTF-8, so
 * `wp_json_encode()` turned the invalid bytes into `?`: the manifest named a
 * different file, the incremental baseline never matched it again, and a
 * deletion of it deleted nothing. A `deleted` entry for such a path is the
 * object `{"pathBase64": "..."}` in place of the plain string.
 *
 * Plain PHP apart from `wp_json_encode()`, which `tests/bootstrap.php` stubs,
 * so `tests/Unit` exercises it with no WordPress.
 */
final class Brawnbase_Archive_Manifest_Format {

	/**
	 * The manifest schema the walker writes. 2 added `deleted` (Phase 12
	 * session 12.7); 3 added the `wp-content/` prefix and `pathBase64`. The
	 * cloud-side `archive_format_version` is a separate protocol
	 * (`config/sitebackup.php`).
	 */
	public const SCHEMA_VERSION = 3;

	/**
	 * The first schema whose site files carry {@see self::CONTENT_PREFIX}.
	 * The cloud's reader names the same threshold.
	 */
	public const CONTENT_PREFIX_SINCE_SCHEMA = 3;

	/**
	 * How many leading bytes of an inventory {@see self::schema_of_head()}
	 * reads: the walker writes `schemaVersion` first.
	 */
	public const HEAD_BYTES = 64;

	/**
	 * The archive's own inventory, at the zip root.
	 */
	public const INVENTORY_NAME = 'manifest.json';

	/**
	 * Every site file's entry name starts with this from schema 3 on.
	 */
	public const CONTENT_PREFIX = 'wp-content/';

	/**
	 * The line that closes an inventory's `files` and opens its `deleted`
	 * ({@see self::inventory_head()}).
	 */
	public const INVENTORY_DELETED_LINE = '],"deleted":[';

	/**
	 * An inventory's last line.
	 */
	public const INVENTORY_END_LINE = ']}';

	/**
	 * The first line of an inventory, which the walker writes one item a line
	 * (`plans/phase_112.md` `112.1n`), still one JSON document:
	 *
	 *     {"schemaVersion":3,"generatedAt":"…","files":[
	 *     {…file…},
	 *     {…file…}
	 *     ],"deleted":[
	 *     "…path…",
	 *     {"pathBase64":"…"}
	 *     ]}
	 *
	 * A restore checks the cloud's file list against an inventory the site
	 * recorded the SHA-256 of, and a large site's runs to tens of MB, so it is
	 * read a line at a time ({@see self::inventory_item()}), never decoded
	 * whole on a 128M host. The cloud decodes it whole as before: whitespace
	 * between items is still JSON.
	 *
	 * @param string $generated_at When the walk finished, ISO 8601.
	 */
	public static function inventory_head( string $generated_at ): string {
		return '{"schemaVersion":' . self::SCHEMA_VERSION . ',"generatedAt":' . wp_json_encode( $generated_at ) . ',"files":[';
	}

	/**
	 * The schema an inventory's first line declares, when it is a first line
	 * {@see self::inventory_head()} writes; null otherwise.
	 *
	 * @param string $line The line, without its newline.
	 */
	public static function schema_of_inventory_head( string $line ): ?int {
		return 1 === preg_match( '/^\{"schemaVersion":(\d+),"generatedAt":"[^"\\\\]*","files":\[$/', $line, $matches ) ? (int) $matches[1] : null;
	}

	/**
	 * One `files` or `deleted` item of a line-per-item inventory, decoded;
	 * null when the line is not one.
	 *
	 * @param string $line The line, without its newline.
	 * @return array<mixed>|string|null
	 */
	public static function inventory_item( string $line ) {
		$item = json_decode( str_ends_with( $line, ',' ) ? substr( $line, 0, -1 ) : $line, true );

		return is_array( $item ) || is_string( $item ) ? $item : null;
	}

	/**
	 * The zip entry name a file is stored under.
	 *
	 * @param string $relative_to_content The file's path relative to `wp-content`.
	 */
	public static function entry_name( string $relative_to_content ): string {
		return self::CONTENT_PREFIX . $relative_to_content;
	}

	/**
	 * The prefix site files carry in a zip of schema `$schema`.
	 *
	 * @param int $schema The archive's manifest schema.
	 */
	public static function content_prefix( int $schema ): string {
		return $schema >= self::CONTENT_PREFIX_SINCE_SCHEMA ? self::CONTENT_PREFIX : '';
	}

	/**
	 * The schema an inventory declares, read from its first bytes so a
	 * restore never decodes a baseline's whole file list (a large site's runs
	 * to tens of MB, and the restore runs on a 128M host). The walker writes
	 * `{"schemaVersion":N,` first; an inventory without it is schema 1.
	 *
	 * @param string $head The inventory's first {@see self::HEAD_BYTES} bytes.
	 * @return int|null Null when `$head` does not begin a JSON object.
	 */
	public static function schema_of_head( string $head ): ?int {
		if ( ! str_starts_with( ltrim( $head ), '{' ) ) {
			return null;
		}

		return 1 === preg_match( '/^\s*\{\s*"schemaVersion"\s*:\s*(\d+)/', $head, $matches ) ? (int) $matches[1] : 1;
	}

	/**
	 * The path fields of one manifest entry: `path` when the path is UTF-8,
	 * `pathBase64` otherwise.
	 *
	 * @param string $relative_to_content The file's path relative to `wp-content`.
	 * @return array{path: string}|array{pathBase64: string}
	 */
	public static function encode_path( string $relative_to_content ): array {
		if ( self::is_utf8( $relative_to_content ) ) {
			return array( 'path' => $relative_to_content );
		}

		return array( 'pathBase64' => base64_encode( $relative_to_content ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- carries a file name's raw bytes through JSON, which holds only UTF-8; nothing is obfuscated.
	}

	/**
	 * One `deleted` list item: the plain path when it is UTF-8, as every
	 * earlier schema wrote it, or `{"pathBase64": ...}`.
	 *
	 * @param string $relative_to_content The deleted path, relative to `wp-content`.
	 * @return string|array{pathBase64: string}
	 */
	public static function encode_deleted_path( string $relative_to_content ) {
		$fields = self::encode_path( $relative_to_content );

		return $fields['path'] ?? $fields;
	}

	/**
	 * The path a manifest entry or `deleted` item names, or `null` when it
	 * names none.
	 *
	 * @param mixed $item A `files` entry, a `deleted` item, or one NDJSON line, decoded.
	 */
	public static function decode_path( $item ): ?string {
		if ( is_string( $item ) ) {
			return '' === $item ? null : $item;
		}

		if ( ! is_array( $item ) ) {
			return null;
		}

		if ( isset( $item['path'] ) && is_string( $item['path'] ) && '' !== $item['path'] ) {
			return $item['path'];
		}

		if ( isset( $item['pathBase64'] ) && is_string( $item['pathBase64'] ) ) {
			$decoded = base64_decode( $item['pathBase64'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see encode_path().

			return false === $decoded || '' === $decoded ? null : $decoded;
		}

		return null;
	}

	/**
	 * Whether `$value` is valid UTF-8, the only encoding a zip's UTF-8 flag
	 * and JSON can carry.
	 *
	 * @param string $value Any byte string.
	 */
	public static function is_utf8( string $value ): bool {
		return 1 === preg_match( '//u', $value );
	}
}
