<?php
/**
 * Reads an option another request may have written since this one started.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `get_option()` answers from this request's object cache, and from core's
 * `notoptions` list for an option it found missing, so a row another request
 * wrote since goes unseen. As `Brawnbase\Connection\Store::get_from_database()`
 * does for the credential, this drops only the one option's copy and its
 * place in `notoptions`: that list is the whole site's, and on a persistent
 * cache emptying it would send every missing option back to the database on
 * every page view. `Store` keeps its own copy: the connection library ships
 * in every Brawnbase plugin and loads none of this plugin's files.
 */
final class Brawnbase_Fresh_Option {

	/**
	 * The option as its row holds it now, so two reads in one request can differ.
	 *
	 * @phpstan-impure
	 *
	 * @param string $option The option.
	 * @return mixed What `get_option()` returns for it.
	 */
	public static function read( string $option ) {
		self::forget_cached( $option );

		return get_option( $option );
	}

	/**
	 * Drops this request's copy of `$option`, so the next read is the row's.
	 *
	 * @param string $option The option.
	 */
	public static function forget_cached( string $option ): void {
		wp_cache_delete( $option, 'options' );
		self::forget_missing( $option );
	}

	/**
	 * Drops `$option` from core's list of options this request found
	 * missing, and only it.
	 *
	 * @param string $option The option.
	 */
	public static function forget_missing( string $option ): void {
		$missing = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
			unset( $missing[ $option ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}
}
