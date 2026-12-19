<?php
/**
 * Tells a URL WordPress refuses to fetch from one the network failed to reach.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_112.md` `112.1h` (audit row S2, Vote 25). Two requests take
 * their URL from the cloud rather than from `BRAWNBASE_API_BASE`: the restore
 * downloader's ranged `GET` and the uploader's presigned `PUT`. They go through `wp_safe_remote_get()` and
 * `wp_safe_remote_request()`, so core's `wp_http_validate_url()` refuses a
 * private or loopback host (a link-local one from 6.9.6, below), and a port
 * other than 80, 443 and 8080,
 * before any byte is sent. A compromised cloud can then not point the site at
 * its own network (audit F10).
 *
 * Core answers a refused URL with the same `http_request_failed` error it uses
 * for a network failure, which those callers retry. A refused URL is refused
 * again on every try, so each caller asks this class, only once a request has
 * failed, whether to stop with its reason instead (brawnbase-a1's amendment).
 * The answer is core's own `wp_http_validate_url()`, asked again about the same
 * URL, with one exception: a host name that does not resolve fails that check
 * too, and a resolver's hiccup on a shared host must not end a restore. So the
 * name is looked up before and after core's check, and the URL counts as
 * refused only when both lookups resolve and core still refuses it; any
 * disagreement is retried (brawnbase-2a's amendment to Vote 36's V1). The
 * host is read as core reads it (brawnbase-da's): an IPv4 literal, and the
 * site's own host, are never looked up. These lookups are separate from
 * core's, so a resolver that answers differently from one call to the next
 * can be misread either way: a hiccup that hits core's own lookup alone,
 * between two good ones, reads as refused, and is left as unlikely; a private
 * host is never reached whichever way it is read. `gethostbyname()` is IPv4
 * only, so a host with only an IPv6 address never passes core's check and is
 * retried as a hiccup until the caller's own retry ends.
 *
 * One limit, core's own: a host that reaches the internet only through a
 * proxy (`WP_PROXY_HOST`) and cannot resolve public names itself fails core's
 * check for every URL, as each of core's own safe requests does there. That
 * reads as a resolver's hiccup and is retried, as a network failure always
 * was here; nothing on the site's own network is reached either way.
 *
 * **WordPress before 6.9.6 refuses less.** Core's 7.0.3 security release,
 * backported as 6.9.6, added link-local and cloud metadata (169.254.0.0/16),
 * CGNAT, benchmarking, TEST-NET-2 and -3, multicast and the reserved block to
 * the private ranges core refused before, and the plugin runs from 6.9. So
 * where this core's check still lets 169.254.169.254 through, each request
 * first asks {@see self::backported_refusal()}, which refuses what 6.9.6 does,
 * read as core reads it, before any byte is sent, with the error core gives
 * (the owner's call, 2026-11-25, recorded in `plans/phase_112.md` `112.1i`).
 * {@see self::is_refused()} reads the same list, so the callers stop with
 * their reason. **Remove it** once the plugin's `Requires at least` is 6.9.6
 * or later.
 *
 * The three requests also follow no redirect (`redirection` 0): presigned
 * storage URLs and the asset Worker's downloads answer directly, and core's
 * check of a redirect's target fails with the network's error, which this
 * class could not tell apart (Vote 36's V4, brawnbase-2a's amendment).
 */
final class Brawnbase_Handed_Over_Url {

	/** The three requests' `redirection`: they follow no redirect. */
	public const REDIRECTS = 0;

	/**
	 * What WordPress 6.9.6's `wp_http_validate_url()` (core's 7.0.3 security
	 * release) refuses and 6.9.5's does not, as CIDR blocks. The ranges both
	 * refuse (loopback, 10/8, 0/8, 172.16/12, 192.168/16) stay core's alone,
	 * with its `http_request_host_is_external` allowance. These have none: the
	 * URLs are the cloud's, never a host the site chose to trust.
	 */
	private const CORE_6_9_6_ADDED_RANGES = array(
		'192.0.0.0/24',    // IETF protocol assignments.
		'192.0.2.0/24',    // TEST-NET-1.
		'192.88.99.0/24',  // 6to4 relay anycast.
		'198.51.100.0/24', // TEST-NET-2.
		'203.0.113.0/24',  // TEST-NET-3.
		'169.254.0.0/16',  // Link-local and cloud metadata.
		'100.64.0.0/10',   // CGNAT.
		'198.18.0.0/15',   // Benchmarking.
		'224.0.0.0/4',     // Multicast.
		'240.0.0.0/4',     // Reserved, with the broadcast address.
	);

	/** An address only a core with 6.9.6's list refuses, to probe this one. */
	private const PROBE_URL = 'http://169.254.169.254/';

	/**
	 * The error core's safe request returns for a URL it refuses, when this
	 * core would let through a host 6.9.6 refuses; null otherwise, and always
	 * on 6.9.6 and later. Asked before each request, so on an older core the
	 * request costs one more lookup of a host name, as core's own check makes.
	 *
	 * @param string $url The URL the cloud handed over.
	 */
	public static function backported_refusal( string $url ): ?WP_Error {
		if ( ! self::is_refused_by_the_backport( $url ) ) {
			return null;
		}

		return new WP_Error( 'http_request_failed', __( 'WordPress will not reach a host on this site\'s own network.', 'brawnbase' ) );
	}

	/**
	 * Whether WordPress refuses to fetch `$url`, for a reason that holds on the
	 * next try. Asked only after a request failed, so a request that succeeds
	 * pays nothing for it.
	 *
	 * @param string $url The URL the cloud handed over.
	 */
	public static function is_refused( string $url ): bool {
		$host = self::host( $url );

		// Core resolves no IPv4 literal, nor the site's own host (brawnbase-da's
		// amendment), and refuses a host with `:` or `[` (an IPv6 literal)
		// before any lookup: its answer for those never rests on one.
		if ( '' === $host || false !== strpbrk( $host, ':#?[]' ) || false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) || self::is_home_host( $url ) ) {
			return self::is_refused_now( $url );
		}

		return self::resolves( $host ) && self::is_refused_now( $url ) && self::resolves( $host );
	}

	/**
	 * Whether core's check refuses `$url`, or the backport of 6.9.6's does.
	 *
	 * @param string $url The URL the cloud handed over.
	 */
	private static function is_refused_now( string $url ): bool {
		return false === wp_http_validate_url( $url ) || self::is_refused_by_the_backport( $url );
	}

	/**
	 * Whether 6.9.6's check refuses `$url` where this core's does not: the
	 * host read as core reads it (the site's own host never, an IPv4 literal
	 * as is, a name through one `gethostbyname()`). A name that does not
	 * resolve is left to core, which refuses it.
	 *
	 * @param string $url The URL the cloud handed over.
	 */
	private static function is_refused_by_the_backport( string $url ): bool {
		// Asked each time, of an IPv4 literal, so it costs no lookup; never
		// kept, since a site's `http_request_host_is_external` filter can
		// change core's answer within one request.
		if ( false === wp_http_validate_url( self::PROBE_URL ) ) {
			return false;
		}

		$host = self::host( $url );

		if ( '' === $host || false !== strpbrk( $host, ':#?[]' ) || self::is_home_host( $url ) ) {
			return false;
		}

		$ip = false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? $host : gethostbyname( $host );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && self::is_in_a_refused_range( $ip );
	}

	/**
	 * Whether the IPv4 address `$ip` lies in one of 6.9.6's refused ranges.
	 *
	 * @param string $ip A dotted IPv4 address.
	 */
	private static function is_in_a_refused_range( string $ip ): bool {
		$address = (int) ip2long( $ip );

		foreach ( self::CORE_6_9_6_ADDED_RANGES as $range ) {
			list( $network, $bits ) = explode( '/', $range );
			$mask                   = -1 << ( 32 - (int) $bits );

			if ( ( $address & $mask ) === ( (int) ip2long( $network ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The URL's host, for a log line: never the whole URL, whose query string
	 * holds a presigned request's signature.
	 *
	 * @param string $url The URL the cloud handed over.
	 */
	public static function host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? trim( $host, '.' ) : '';
	}

	/**
	 * Whether `$url` names the site's own host, which core's check never
	 * resolves. Compared untrimmed, as core compares it: `example.com.` is
	 * not the home `example.com`, and core resolves it.
	 *
	 * @param string $url The URL the cloud handed over.
	 */
	private static function is_home_host( string $url ): bool {
		$home = wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $home ) && is_string( $host ) && strtolower( $home ) === strtolower( $host );
	}

	/**
	 * Whether `$host` resolves, as core's check resolves it. Impure: the
	 * resolver may answer differently from one call to the next, which is
	 * why {@see self::is_refused()} asks twice.
	 *
	 * @phpstan-impure
	 *
	 * @param string $host A host name.
	 */
	private static function resolves( string $host ): bool {
		return gethostbyname( $host ) !== $host;
	}
}
