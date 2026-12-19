<?php
/**
 * Reads Elementor/Divi page-builder postmeta for the `page-builder` REST
 * route.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WP-side half of the wire contract `Modules\Migration\Public\Data\PageBuilderBlob`
 * defines (`docs/adr/0007`): the plugin's own PHP has to reproduce the SAME
 * allowlist and the SAME `sha256` canonicalisation independently, since the
 * plugin is a separate GPL codebase that cannot autoload the cloud's PHP
 * enum — `PageBuilder::metaKeys()`'s own docblock names
 * `PageBuilderBlobContractTest` as the thing that keeps the two copies
 * honest, which is exactly what `tests/wordpress/` in this plugin exercises
 * against the same literal test vector.
 *
 * Only two builders exist, closed set (mirroring `Modules\Migration\Enums\PageBuilder`,
 * `PRD.md` §5.0's staging) — array-keyed by builder slug rather than a
 * fuller abstraction, since a third builder needs its own explicit review of
 * this class regardless (a new allowlist is a new trust decision, not
 * something a generic "register a builder" API should make easy to skip).
 */
final class Brawnbase_Page_Builder_Reader {

	/**
	 * The allowlisted postmeta keys, keyed by builder slug.
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function meta_keys(): array {
		return array(
			'elementor' => array(
				'_elementor_data',
				'_elementor_edit_mode',
				'_elementor_template_type',
				'_elementor_version',
				'_elementor_page_settings',
			),
			'divi'      => array(
				'_et_pb_use_builder',
				'_et_pb_old_content',
				'_et_pb_page_layout',
				'_et_pb_side_nav',
				'_et_builder_version',
			),
		);
	}

	/**
	 * The one meta key that carries Elementor's layout, mirroring
	 * `PageBuilder::layoutMetaKey()`. Divi has none — its layout lives in
	 * `post_content`, already captured by core REST.
	 *
	 * @param string $builder The builder slug (`'elementor'` or `'divi'`).
	 */
	private static function layout_meta_key( string $builder ): ?string {
		return 'elementor' === $builder ? '_elementor_data' : null;
	}

	/**
	 * Detects which supported builder (if any) authored a post, preferring
	 * Elementor when a post somehow carries both builders' markers (an
	 * Elementor post's non-empty `_elementor_data` is authoritative over any
	 * stale Divi flag left by a prior editor switch).
	 *
	 * @param int $post_id The post to inspect.
	 */
	public static function detect_builder( int $post_id ): ?string {
		$elementor_data = get_post_meta( $post_id, '_elementor_data', true );

		if ( is_string( $elementor_data ) && '' !== $elementor_data ) {
			return 'elementor';
		}

		if ( 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
			return 'divi';
		}

		return null;
	}

	/**
	 * Reads a post's page-builder meta into the wire shape
	 * `PageBuilderBlob::fromRestPayload()` expects.
	 *
	 * @param int $post_id The post to read page-builder meta from.
	 * @return array{post_id: int, builder: string, encoding: string, checksum: string, meta: array<string, string>}|WP_Error
	 */
	public static function read( int $post_id ): array|WP_Error {
		$builder = self::detect_builder( $post_id );

		if ( null === $builder ) {
			return new WP_Error( 'brawnbase_no_page_builder_data', 'This post has no supported page-builder data.', array( 'status' => 404 ) );
		}

		$stored = self::stored_meta_values( $post_id, self::meta_keys()[ $builder ] );

		if ( null === $stored ) {
			return new WP_Error( 'brawnbase_page_builder_read_failed', 'The page-builder data could not be read from the database.', array( 'status' => 500 ) );
		}

		$raw_meta = array_filter( $stored, static fn ( string $value ): bool => '' !== $value );

		$layout_key = self::layout_meta_key( $builder );

		if ( null !== $layout_key && ! array_key_exists( $layout_key, $raw_meta ) ) {
			return new WP_Error( 'brawnbase_missing_layout', 'This post is missing its page-builder layout data.', array( 'status' => 404 ) );
		}

		return array(
			'post_id'  => $post_id,
			'builder'  => $builder,
			'encoding' => 'base64',
			'checksum' => self::canonical_checksum( $raw_meta ),
			'meta'     => array_map( 'base64_encode', $raw_meta ),
		);
	}

	/**
	 * The first row of each of `$keys` for `$post_id`, exactly as the
	 * database holds it, in one query. `get_post_meta()` would return a
	 * serialized value unserialized, which is how Elementor's page settings
	 * (an array) were skipped before `plans/phase_87.md` `87.2b`.
	 *
	 * @param int                $post_id The post.
	 * @param array<int, string> $keys    The meta keys.
	 * @return array<string, string>|null Key => stored value, in `$keys` order, for the keys the post has; null when the query fails.
	 */
	private static function stored_meta_values( int $post_id, array $keys ): ?array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the stored bytes are the point (the meta cache holds them unserialized).
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id ASC', array_merge( array( $wpdb->postmeta, $post_id ), $keys ) ), ARRAY_A );

		// `get_results()` returns `array()` for a failed query as for a post
		// with none of these keys; only `last_error` tells them apart.
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$first = array();

		foreach ( $rows as $row ) {
			$key   = $row['meta_key'] ?? null;
			$value = $row['meta_value'] ?? null;

			if ( is_string( $key ) && is_string( $value ) && ! isset( $first[ $key ] ) ) {
				$first[ $key ] = $value;
			}
		}

		$ordered = array();

		foreach ( $keys as $key ) {
			if ( isset( $first[ $key ] ) ) {
				$ordered[ $key ] = $first[ $key ];
			}
		}

		return $ordered;
	}

	/**
	 * Identical algorithm to `PageBuilderBlob::canonicalChecksum()`: sha256
	 * over `key . "\0" . value . "\0"` for every key in ascending byte
	 * order.
	 *
	 * @param array<string, string> $meta Raw (decoded) meta key/value pairs.
	 */
	private static function canonical_checksum( array $meta ): string {
		ksort( $meta, SORT_STRING );

		$canonical = '';

		foreach ( $meta as $key => $value ) {
			$canonical .= $key . "\0" . $value . "\0";
		}

		return hash( 'sha256', $canonical );
	}
}
