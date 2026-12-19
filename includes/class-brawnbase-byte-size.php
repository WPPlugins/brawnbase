<?php
/**
 * A byte count as the site owner reads it, the way the Brawnbase dashboard does.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * *"1.6 GB"*, *"2 GB"*, *"512 MB"*: counted in binary and labelled KB/MB/GB/TB,
 * stepping up a unit at 1024 of the one below, with at most one decimal and a
 * whole figure's ".0" dropped. The dashboard (`formatBytes`, `ByteSize`) and the
 * media picker's `formatBytes` apply the same rule (`docs/adr/0015` amendment,
 * 2026-10-30), so a screen here never reads "2 GB of 2 GB used" while the
 * dashboard reads "1.6 GB of 2 GB" for the same bytes.
 *
 * WordPress's own `size_format()` does the wording, so its translated unit
 * symbols and the site's number format stay; this only picks how many
 * decimals it shows, since its default of none rounds 1.6 GB up to "2 GB".
 */
final class Brawnbase_Byte_Size {

	/**
	 * The label for a byte count.
	 *
	 * @param int $bytes A size in bytes.
	 */
	public static function label( int $bytes ): string {
		foreach ( array( TB_IN_BYTES, GB_IN_BYTES, MB_IN_BYTES, KB_IN_BYTES ) as $unit_bytes ) {
			if ( $bytes >= $unit_bytes ) {
				$tenths = round( $bytes / $unit_bytes, 1 );

				return (string) size_format( $bytes, floor( $tenths ) === $tenths ? 0 : 1 );
			}
		}

		return (string) size_format( $bytes );
	}
}
