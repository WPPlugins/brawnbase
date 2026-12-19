<?php
/**
 * The `brawnbase-connection` shared library ADR-0010 mandates every
 * Brawnbase WP plugin bundle. Not a WP plugin itself: no plugin header, no
 * direct activation. A plugin bundling it `require_once`s this file.
 *
 * VERSION RESOLVER: when N Brawnbase plugins are active on the same site,
 * each bundles its own copy of this library. Only the newest bundled copy
 * should actually load — otherwise whichever plugin's `require` happened to
 * run first would win arbitrarily, and an older bundled copy could shadow
 * bug fixes a newer plugin shipped. Every include just registers its
 * version + path; the real `require` of `src/autoload.php` is deferred to
 * `plugins_loaded` priority 0 (before any plugin's own init), so every
 * active Brawnbase plugin has registered before any of them is loaded.
 *
 * Today there is exactly one Brawnbase plugin, so this always resolves to
 * itself — built now anyway per ADR-0010 ("even though brawnbase-connect is
 * the only WP plugin now"), so a later wedge plugin bundling this same
 * library needs no rework, just another registration.
 *
 * @package Brawnbase_Connect
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'brawnbase_connection_register' ) ) {
	/**
	 * Registers this copy of the library as a candidate for the version
	 * resolver to load.
	 *
	 * @param string $version Semver of this bundled copy.
	 * @param string $dir     Absolute path to this copy's directory (the one containing `src/`).
	 */
	function brawnbase_connection_register( string $version, string $dir ): void {
		global $brawnbase_connection_candidates;

		if ( ! isset( $brawnbase_connection_candidates ) || ! is_array( $brawnbase_connection_candidates ) ) {
			$brawnbase_connection_candidates = array();
		}

		// Two plugins bundling the identical release register the same
		// version key — first registrant's path wins; there is nothing to
		// compare between two copies of one version.
		if ( ! isset( $brawnbase_connection_candidates[ $version ] ) ) {
			$brawnbase_connection_candidates[ $version ] = $dir;
		}

		if ( ! has_action( 'plugins_loaded', 'brawnbase_connection_bootstrap' ) ) {
			add_action( 'plugins_loaded', 'brawnbase_connection_bootstrap', 0 );
		}
	}

	/**
	 * Requires the newest registered candidate's autoloader, deferred to
	 * `plugins_loaded` priority 0 so every active Brawnbase plugin has
	 * registered a candidate before any one of them wins.
	 */
	function brawnbase_connection_bootstrap(): void {
		global $brawnbase_connection_candidates;

		if ( class_exists( 'Brawnbase\\Connection\\Connection' ) || empty( $brawnbase_connection_candidates ) ) {
			return;
		}

		uksort( $brawnbase_connection_candidates, static fn ( $a, $b ): int => version_compare( (string) $a, (string) $b ) );
		$newest_dir = end( $brawnbase_connection_candidates );

		require_once $newest_dir . '/src/autoload.php';
	}
}

// This copy's version is a plain literal, deliberately NOT a `define()`'d
// constant: every bundled copy of this exact file would `define()` the same
// constant NAME, and PHP silently no-ops a second `define()` of an
// already-defined constant. A later-loading plugin's newer copy would then
// read the FIRST plugin's stale value here and misregister itself under the
// wrong version key — exactly the "older copy shadows a newer one" failure
// this resolver exists to prevent. A literal has no shared symbol to collide
// on, so load order can never corrupt it.
brawnbase_connection_register( '1.6.1', __DIR__ );
