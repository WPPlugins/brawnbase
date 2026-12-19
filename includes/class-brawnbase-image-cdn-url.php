<?php
/**
 * Builds and signs the URL of one image at one width on the Image CDN.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's half of `workers/asset-origin/src/site-images.ts`'s
 * `signatureFor()` and `paths.ts`'s grammar (`docs/adr/0083` Amendments 3 and 5):
 * `/wpsites/{site}/{signature}/{version}/{width}/{path}`.
 *
 * **Frozen once a page has been cached with it.** The message is the site, the
 * version, the width and the decoded path, joined by newlines; the signature is
 * the first 16 bytes of its HMAC-SHA256 in unpadded base64url. Changing any of
 * that breaks every URL a page cache still holds. `ImageCdnUrlTest` and the
 * Worker's own test hold one vector in common, so neither side can move alone.
 *
 * Pure, so it is tested without WordPress.
 */
final class Brawnbase_Image_Cdn_Url {

	/** `workers/asset-origin/src/paths.ts`' `SITE_IMAGE_PREFIX`. */
	private const PREFIX = 'wpsites';

	/** 128 bits of the HMAC: `paths.ts`' 22 base64url characters. */
	private const SIGNATURE_BYTES = 16;

	/** A delivery host: lowercase letters, digits, dots and hyphens, nothing a page's markup or CSS could read as its own. */
	private const DELIVERY_HOST_PATTERN = '/^[a-z0-9.-]+$/D';

	/**
	 * The origin a delivery URL the cloud handed over is on, as
	 * `https://{host}`, or null when it is not https on a plain host name
	 * (no port, no user, no character outside {@see self::DELIVERY_HOST_PATTERN}).
	 * The Image CDN's `base_url` reaches visitors' CSS and the DAM's URLs their
	 * markup, so a value that is not one never reaches either
	 * (`plans/phase_105.md` 1.6.1's L1).
	 *
	 * @param string $url The cloud's URL.
	 */
	public static function https_origin( string $url ): ?string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return null;
		}

		$host = strtolower( (string) ( $parts['host'] ?? '' ) );

		return 1 === preg_match( self::DELIVERY_HOST_PATTERN, $host ) ? 'https://' . $host : null;
	}

	/**
	 * The signature `site-images.ts` expects.
	 *
	 * @param string $key     The site's signing key.
	 * @param string $site_id The site's id in the cloud.
	 * @param string $version Changes when the file does.
	 * @param int    $width   A width on the grid.
	 * @param string $path    Beneath the uploads folder, decoded.
	 */
	public static function signature( string $key, string $site_id, string $version, int $width, string $path ): string {
		$mac = hash_hmac( 'sha256', $site_id . "\n" . $version . "\n" . $width . "\n" . $path, $key, true );

		return rtrim( strtr( base64_encode( substr( $mac, 0, self::SIGNATURE_BYTES ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the wire format of a signature, never obfuscation.
	}

	/**
	 * The URL of one file at one width.
	 *
	 * @param string $base_url The asset host, with no trailing slash.
	 * @param string $key      The site's signing key.
	 * @param string $site_id  The site's id in the cloud.
	 * @param string $version  Changes when the file does.
	 * @param int    $width    A width on the grid.
	 * @param string $path     Beneath the uploads folder, decoded.
	 */
	public static function build( string $base_url, string $key, string $site_id, string $version, int $width, string $path ): string {
		$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );

		return sprintf(
			'%s/%s/%s/%s/%s/%d/%s',
			$base_url,
			self::PREFIX,
			rawurlencode( $site_id ),
			self::signature( $key, $site_id, $version, $width, $path ),
			$version,
			$width,
			$encoded
		);
	}

	/**
	 * The one grid width a file of this width is asked for at: the smallest
	 * that holds it, else the widest. The Worker scales down and never up, so
	 * the image keeps its own width. **One width per candidate:** core's files
	 * are already the page's choice of widths, and asking for one at two would be
	 * two conversions of the same bytes, billed twice. An image with no `srcset`
	 * is the one exception (`Brawnbase_Image_Cdn_Rewriter::grid_srcset()`).
	 *
	 * @param int        $width The file's width.
	 * @param array<int> $grid  The widths the permit allows, ascending.
	 * @return int 0 when the grid is empty.
	 */
	public static function width_on_grid( int $width, array $grid ): int {
		foreach ( $grid as $candidate ) {
			if ( $candidate >= $width ) {
				return $candidate;
			}
		}

		return array() === $grid ? 0 : (int) end( $grid );
	}

	/**
	 * A file's modified time as a version: `paths.ts` allows 16 characters of
	 * lower-case letters and digits.
	 *
	 * @param int $modified_at A Unix timestamp.
	 */
	public static function version_of( int $modified_at ): string {
		return base_convert( (string) $modified_at, 10, 36 );
	}
}
