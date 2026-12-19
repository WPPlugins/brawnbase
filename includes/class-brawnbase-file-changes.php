<?php
/**
 * The two sides of a file that differs from its official release.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-core-integrity-checker.php';
require_once __DIR__ . '/class-brawnbase-path-safety.php';

/**
 * The Security tab's *View changes* (`plans/phase_113.md` `113.3`, the owner's
 * ruling: Wordfence's *View differences*): the official release's copy of one
 * file, read from WordPress.org and checked against its published checksum,
 * and this site's copy. **It writes nothing**: WordPress.org's review says
 * *"Plugins must never write to WordPress core directories (such as wp-admin,
 * wp-includes), to other plugins' or themes' folders"*, so the fix is core's
 * own screen ({@see Brawnbase_File_Fix_Links}, `plans/phase_112.md` `112.6`),
 * and nothing fetched here is kept.
 *
 * An administrator's click asks for one file: its release's checksum list
 * first, and only when that lists the file, the official copy (for a plugin,
 * its tag, then trunk). Both copies are held to {@see self::MAX_BYTES}, since
 * the diff runs in the request. It runs only on the plugin's admin screen,
 * where core has loaded every `wp-admin/includes` file it uses.
 */
final class Brawnbase_File_Changes {

	/**
	 * WordPress.org's per-release plugin file list, the same source the cloud
	 * compares against and WP-CLI's `plugin verify-checksums` reads:
	 * `{base}{slug}/{version}.json` → `{files: {path: {md5, sha256}}}`.
	 */
	private const PLUGIN_CHECKSUMS_BASE_URL = 'https://downloads.wordpress.org/plugin-checksums/';

	/**
	 * Where a core file's official bytes are read: WordPress's build
	 * repository, tagged per release. `{base}{version}/{path}`.
	 */
	private const CORE_SVN_BASE_URL = 'https://core.svn.wordpress.org/tags/';

	/**
	 * Where a plugin file's official bytes are read: the Plugin Directory's
	 * repository, `{base}{slug}/tags/{version}/{path}`, or `trunk/` for a
	 * plugin whose stable release is its trunk. Whichever answers, the bytes
	 * must still match the release's checksum list.
	 */
	private const PLUGIN_SVN_BASE_URL = 'https://plugins.svn.wordpress.org/';

	/**
	 * The largest copy compared (`113.3`, `/code-review high`): WordPress's
	 * `wp_text_diff()` runs in the administrator's request, and its line diff
	 * grows faster than the file, so two copies this size are as far as a
	 * shared host's memory and time limits safely go. A bound, not a business
	 * value.
	 */
	private const MAX_BYTES = MB_IN_BYTES;

	/**
	 * The most read of one official copy, so a bad answer cannot exhaust the
	 * request's memory while a file past {@see self::MAX_BYTES} is still
	 * confirmed, and named as too large rather than missing. A bound, not a
	 * business value.
	 */
	private const OFFICIAL_COPY_MAX_BYTES = 8 * MB_IN_BYTES;

	/**
	 * How long one request to WordPress.org (a checksum list, an official
	 * copy) may wait: `wp_remote_get()`'s own default, stated.
	 */
	private const REQUEST_TIMEOUT_SECONDS = 5;

	/**
	 * Both sides of one changed file, as text.
	 *
	 * @param string $component_type `core` or `plugin` (cloud-supplied, validated here).
	 * @param string $component_slug The plugin's folder name (ignored for core).
	 * @param string $file_path      Relative to `ABSPATH` (core) or the plugin's folder.
	 * @return array{official: string, local: string}|WP_Error
	 */
	public static function between( string $component_type, string $component_slug, string $file_path ) {
		$path = self::path_on_site( $component_type, $component_slug, $file_path );

		if ( null === $path ) {
			return new WP_Error( 'brawnbase_changes_unsafe', __( 'This file’s path cannot be shown.', 'brawnbase' ) );
		}

		$size = is_file( $path ) && is_readable( $path ) ? filesize( $path ) : false;

		if ( false === $size ) {
			return new WP_Error( 'brawnbase_changes_missing', __( 'This file is no longer on the site.', 'brawnbase' ) );
		}

		if ( $size > self::MAX_BYTES ) {
			return new WP_Error( 'brawnbase_changes_too_large', __( 'This file is too large to show here.', 'brawnbase' ) );
		}

		$local = self::copy_on_site( $path );

		if ( null === $local ) {
			return new WP_Error( 'brawnbase_changes_unreadable', __( 'This file could not be read.', 'brawnbase' ) );
		}

		$official = self::official_copy( $component_type, $component_slug, $file_path );

		if ( is_wp_error( $official ) ) {
			return $official;
		}

		if ( null === $official ) {
			return new WP_Error( 'brawnbase_changes_no_official', __( 'The official copy of this file could not be downloaded from WordPress.org and confirmed against its checksum.', 'brawnbase' ) );
		}

		if ( strlen( $official ) > self::MAX_BYTES ) {
			return new WP_Error( 'brawnbase_changes_too_large', __( 'This file is too large to show here.', 'brawnbase' ) );
		}

		if ( str_contains( $local, "\0" ) || str_contains( $official, "\0" ) ) {
			return new WP_Error( 'brawnbase_changes_binary', __( 'This is not a text file, so its changes cannot be shown line by line.', 'brawnbase' ) );
		}

		return array(
			'official' => $official,
			'local'    => $local,
		);
	}

	/**
	 * The file's absolute path, or null when any part of the cloud's answer
	 * could name a file outside its component.
	 *
	 * @param string $component_type `core` or `plugin`.
	 * @param string $component_slug The plugin's folder name (ignored for core).
	 * @param string $file_path      Relative to `ABSPATH` (core) or the plugin's folder.
	 */
	private static function path_on_site( string $component_type, string $component_slug, string $file_path ): ?string {
		if ( Brawnbase_Path_Safety::is_unsafe_relative_path( $file_path ) ) {
			return null;
		}

		if ( 'core' === $component_type ) {
			return trailingslashit( ABSPATH ) . $file_path;
		}

		if ( 'plugin' !== $component_type || Brawnbase_Path_Safety::is_unsafe_relative_path( $component_slug ) || str_contains( $component_slug, '/' ) ) {
			return null;
		}

		return trailingslashit( WP_PLUGIN_DIR ) . $component_slug . '/' . $file_path;
	}

	/**
	 * The site's copy, read with WordPress's own filesystem and only by the
	 * `direct` method, so looking at a file never asks for FTP credentials.
	 * WordPress picks the method by writing a test file in the folder it is
	 * given: the uploads folder, never the file's own, which a plugin must not
	 * write to (review round 1). Core's relaxed ownership is right for a read:
	 * it accepts a host whose PHP may write to uploads but does not own
	 * WordPress's files, where a write there would need FTP.
	 *
	 * @param string $path The file's absolute path.
	 */
	private static function copy_on_site( string $path ): ?string {
		global $wp_filesystem;

		$uploads = wp_upload_dir( null, false );
		$context = (string) $uploads['basedir'];

		if ( '' === $context || 'direct' !== get_filesystem_method( array(), $context, true ) || ! WP_Filesystem( false, $context, true ) || ! $wp_filesystem instanceof WP_Filesystem_Base ) {
			return null;
		}

		$contents = $wp_filesystem->get_contents( $path );

		return is_string( $contents ) ? $contents : null;
	}

	/**
	 * The official release's bytes, confirmed against its checksum list; null
	 * when the list cannot be read or does not name the file (which is then
	 * never downloaded), or when no copy WordPress.org answers with matches.
	 * WordPress.org publishes WordPress's single files in English alone, so one
	 * a translated package changes (`wp-includes/version.php`) or adds
	 * (`liesmich.html`) has no official copy to show, however often it is asked
	 * for: that is said instead.
	 *
	 * @param string $component_type `core` or `plugin`.
	 * @param string $component_slug The plugin's folder name (ignored for core).
	 * @param string $file_path      Relative to `ABSPATH` (core) or the plugin's folder.
	 * @return string|WP_Error|null
	 */
	private static function official_copy( string $component_type, string $component_slug, string $file_path ) {
		$version = 'core' === $component_type ? (string) get_bloginfo( 'version' ) : self::installed_plugin_version( $component_slug );

		if ( null === $version ) {
			return null;
		}

		$locale = Brawnbase_Core_Integrity_Checker::package_locale();
		$files  = 'core' === $component_type ? get_core_checksums( $version, $locale ) : self::plugin_checksums( $component_slug, $version );

		if ( ! is_array( $files ) || ! isset( $files[ $file_path ] ) ) {
			return null;
		}

		$encoded_path = implode( '/', array_map( 'rawurlencode', explode( '/', $file_path ) ) );
		$base         = self::PLUGIN_SVN_BASE_URL . rawurlencode( $component_slug ) . '/';
		$urls         = 'core' === $component_type
			? array( self::CORE_SVN_BASE_URL . rawurlencode( $version ) . '/' . $encoded_path )
			: array( $base . 'tags/' . rawurlencode( $version ) . '/' . $encoded_path, $base . 'trunk/' . $encoded_path );

		foreach ( $urls as $url ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'             => self::REQUEST_TIMEOUT_SECONDS,
					'limit_response_size' => self::OFFICIAL_COPY_MAX_BYTES,
				)
			);

			$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$bytes  = wp_remote_retrieve_body( $response );

			if ( 200 === $status && self::matches( $component_type, $files[ $file_path ], $bytes ) ) {
				return $bytes;
			}

			if ( 'core' === $component_type && 'en_US' !== $locale && in_array( $status, array( 200, 404 ), true ) ) {
				return new WP_Error( 'brawnbase_changes_translated', __( 'WordPress.org publishes WordPress’s files one by one only in US English, and this one belongs to your site’s own language version of WordPress, so its changes cannot be shown here.', 'brawnbase' ) );
			}
		}

		return null;
	}

	/**
	 * A plugin release's file list, `{path: {md5, sha256}}`, or null when
	 * WordPress.org has none for it.
	 *
	 * @param string $slug    The plugin's folder name.
	 * @param string $version Its installed version.
	 * @return array<array-key, mixed>|null
	 */
	private static function plugin_checksums( string $slug, string $version ): ?array {
		$response = wp_remote_get( self::PLUGIN_CHECKSUMS_BASE_URL . rawurlencode( $slug ) . '/' . rawurlencode( $version ) . '.json', array( 'timeout' => self::REQUEST_TIMEOUT_SECONDS ) );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) && is_array( $body['files'] ?? null ) ? $body['files'] : null;
	}

	/**
	 * Whether `$bytes` are the official release's for one path: core lists an
	 * md5, a plugin's release an `{md5, sha256}` entry whose sha256 may be one
	 * hash or several (WordPress.org lists each a file has had under one
	 * version, which WP-CLI's `plugin verify-checksums` accepts too).
	 *
	 * @param string $component_type `core` or `plugin`.
	 * @param mixed  $entry          The official list's entry for the path.
	 * @param string $bytes          The bytes to check.
	 */
	private static function matches( string $component_type, $entry, string $bytes ): bool {
		if ( 'core' === $component_type ) {
			return is_string( $entry ) && hash_equals( strtolower( $entry ), md5( $bytes ) );
		}

		$hash = hash( 'sha256', $bytes );

		foreach ( (array) ( is_array( $entry ) ? ( $entry['sha256'] ?? array() ) : array() ) as $official ) {
			if ( is_string( $official ) && hash_equals( strtolower( $official ), $hash ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The installed version of the plugin in `wp-content/plugins/{$slug}/`,
	 * from its header, or null when no plugin file there names one.
	 *
	 * @param string $slug The plugin's folder name.
	 */
	private static function installed_plugin_version( string $slug ): ?string {
		foreach ( get_plugins( '/' . $slug ) as $header ) {
			$version = (string) ( $header['Version'] ?? '' );

			if ( '' !== $version ) {
				return $version;
			}
		}

		return null;
	}
}
