<?php
/**
 * How many of each post type a content backup should capture, read from the database.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts each post type core's REST API serves, straight from the posts
 * table, for the statuses the cloud's content capture asks for
 * (`plans/phase_87.md` `87.2p`).
 *
 * **Why.** The capture reads every type over REST and trusts the total
 * WordPress reports (`X-WP-Total`). A plugin that hides content from REST
 * filters the query itself, so that total is the filtered one and the
 * capture could not tell a hidden post from one that never existed: a
 * members-only page left the backup while the report said "captured, 12"
 * (`wedge/capture-identity-too-late`). The cloud now holds these counts
 * against the totals, and a type with more posts here than REST served gets
 * a note in the backup's report.
 *
 * **Straight from the table, deliberately.** `WP_Query`, `wp_count_posts()`
 * and the REST controllers all pass through filters a plugin can use to hide
 * posts, which is the very thing being measured.
 *
 * **The statuses are the cloud's**, sent with the request as the `status`
 * its capture reads every type but attachments with and the `media_status`
 * it reads attachments with (`WpRestContentExtractor`'s `CONTENT_QUERY` and
 * `MEDIA_QUERY`), so one definition drives both sides. They are read as
 * `WP_Query` reads a `post_status`: a list naming `any` means every status
 * except those registered with `exclude_from_search` (trash, auto-draft)
 * and not named; any other list means the registered statuses it names.
 *
 * Only types in core's namespace (`wp/v2`), the only one the capture reads.
 *
 * **Accepted:** this route is a `brawnbase/v1` read, which is never run as
 * the connecting user (its own `permission_callback` verifies the token, so
 * it cannot also be the identity's), while the REST totals it is held
 * against are. A plugin that registers a post status, or its
 * `exclude_from_search`, only for signed-in users would make the two sides
 * count different statuses and raise a false note. Not seen where measured:
 * on `87.2l`'s free and licensed course-creator stacks every type's count
 * matched REST's total (`scripts/wp-parity/checks/cloud-capture.sh`,
 * `/code-review high`, `87.2p`).
 */
final class Brawnbase_Content_Counts {

	/**
	 * WordPress's attachment post type.
	 */
	private const ATTACHMENT = 'attachment';

	/**
	 * Each REST-visible post type's count, by slug. A type with none is 0.
	 * A failed query is an error, never a count of 0: a count too low hides
	 * nothing, so it would quietly turn the check off.
	 *
	 * @param string $status       The capture's `status` for every type but attachments, comma-separated.
	 * @param string $media_status The capture's `status` for attachments, comma-separated.
	 * @return array<string, int>|WP_Error
	 */
	public static function read( string $status, string $media_status ): array|WP_Error {
		$types = array();

		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $type ) {
			$namespace = is_string( $type->rest_namespace ) && '' !== $type->rest_namespace ? $type->rest_namespace : 'wp/v2';

			if ( 'wp/v2' === $namespace ) {
				$types[] = $type->name;
			}
		}

		$counts = array_fill_keys( $types, 0 );
		$others = array_values( array_diff( $types, array( self::ATTACHMENT ) ) );

		if ( array() !== $others ) {
			$counted = self::count_where( $others, $status );

			if ( is_wp_error( $counted ) ) {
				return $counted;
			}

			$counts = array_merge( $counts, $counted );
		}

		if ( in_array( self::ATTACHMENT, $types, true ) ) {
			$counted = self::count_where( array( self::ATTACHMENT ), $media_status );

			if ( is_wp_error( $counted ) ) {
				return $counted;
			}

			$counts = array_merge( $counts, $counted );
		}

		return $counts;
	}

	/**
	 * Posts of `$types` by type whose status `$status` names, as `WP_Query`
	 * reads a `post_status` list (the class docblock).
	 *
	 * @param string[] $types  Post type slugs.
	 * @param string   $status The statuses, comma-separated.
	 * @return array<string, int>|WP_Error
	 */
	private static function count_where( array $types, string $status ): array|WP_Error {
		$named = array_values( array_filter( array_map( 'trim', explode( ',', $status ) ) ) );

		if ( in_array( 'any', $named, true ) ) {
			$statuses = array_values( array_diff( get_post_stati( array( 'exclude_from_search' => true ) ), $named ) );
			$in       = false;
		} else {
			$statuses = array_values( array_intersect( $named, get_post_stati() ) );
			$in       = true;
		}

		// No registered status named: `WP_Query` would then not filter by
		// status at all, which is never what was asked.
		if ( $in && array() === $statuses ) {
			return new WP_Error( 'brawnbase_content_counts_status', 'No registered post status was asked for.', array( 'status' => 400 ) );
		}

		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// One literal statement per shape, so every list is `%s` placeholders
		// counted from its values and every value goes through prepare().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- straight from the table is the point (the class docblock).
		if ( array() === $statuses ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT post_type, COUNT(*) AS posts FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') GROUP BY post_type', array_merge( array( $wpdb->posts ), $types ) ),
				ARRAY_A
			);
		} elseif ( $in ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT post_type, COUNT(*) AS posts FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') GROUP BY post_type', array_merge( array( $wpdb->posts ), $types, $statuses ) ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT post_type, COUNT(*) AS posts FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND post_status NOT IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ') GROUP BY post_type', array_merge( array( $wpdb->posts ), $types, $statuses ) ),
				ARRAY_A
			);
		}
		// phpcs:enable

		// `get_results()` answers a failed query with an empty array, as it
		// does no rows; only `last_error` tells them apart.
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'brawnbase_content_counts_failed', 'The post counts could not be read.', array( 'status' => 500 ) );
		}

		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ (string) $row['post_type'] ] = (int) $row['posts'];
		}

		return $counts;
	}
}
