<?php
/**
 * What clean-file restore left on a site that ran 1.3.1 or earlier.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_112.md` `112.6` removed clean-file restore, as WordPress.org's
 * review requires: *"Plugins must never write to WordPress core directories
 * (such as wp-admin, wp-includes), to other plugins' or themes' folders"*.
 * 1.3.1 and earlier kept three things for it, which nothing reads now:
 *
 * - `brawnbase_clean_restore_pending`: the fixes the cloud had staged, each
 *   under its `id`;
 * - `brawnbase_clean_restore_kept_copies`: the fixes applied, each under its
 *   `restore` id;
 * - `brawnbase_clean_restore_prev_<id>`: a transient (a day) holding a
 *   replaced file's bytes until the cloud accepted the report; one outlives
 *   its fix only when that report failed, and every such fix is in one of
 *   the two lists above.
 *
 * {@see self::forget()} deletes all three, on the first archive tick after
 * the update and on uninstall.
 */
final class Brawnbase_Retired_Clean_Restore {

	private const PENDING_OPTION = 'brawnbase_clean_restore_pending';

	private const KEPT_COPIES_OPTION = 'brawnbase_clean_restore_kept_copies';

	private const PREVIOUS_CONTENT_TRANSIENT_PREFIX = 'brawnbase_clean_restore_prev_';

	/**
	 * A restore id as the cloud issued them (a UUID).
	 */
	private const RESTORE_ID_PATTERN = '/^[A-Za-z0-9-]{1,64}$/';

	/**
	 * Deletes what clean-file restore left. **Cost:** two `get_option()` reads,
	 * so a site that never had them pays at most one indexed read of
	 * `wp_options` for each (none where an object cache remembers the miss);
	 * the deletes run once, on the site that had them.
	 */
	public static function forget(): void {
		$ids = array_merge(
			self::ids( get_option( self::PENDING_OPTION ), 'id' ),
			self::ids( get_option( self::KEPT_COPIES_OPTION ), 'restore' )
		);

		foreach ( array_unique( $ids ) as $id ) {
			delete_transient( self::PREVIOUS_CONTENT_TRANSIENT_PREFIX . $id );
		}

		foreach ( array( self::PENDING_OPTION, self::KEPT_COPIES_OPTION ) as $option ) {
			if ( false !== get_option( $option ) ) {
				delete_option( $option );
			}
		}
	}

	/**
	 * The restore ids in one of the two lists, read defensively: they were
	 * written by an older build.
	 *
	 * @param mixed  $records The option's value.
	 * @param string $key     The key each record holds its id under.
	 * @return list<string>
	 */
	private static function ids( $records, string $key ): array {
		if ( ! is_array( $records ) ) {
			return array();
		}

		$ids = array();

		foreach ( $records as $record ) {
			$id = is_array( $record ) ? ( $record[ $key ] ?? null ) : null;

			if ( is_string( $id ) && 1 === preg_match( self::RESTORE_ID_PATTERN, $id ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}
}
