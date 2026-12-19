<?php
/**
 * The tables a database restore uses while it runs: the options swap's, and
 * the live rows a restore that keeps members holds aside.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `Brawnbase_Database_Importer` builds the dump's options table under
 * {@see self::staging()} and swaps it in, setting the live one aside under
 * {@see self::replaced()} for the instant of the swap (`plans/phase_87.md`
 * `87.2l`). Each holds a whole copy of a site's options, the connection's
 * encrypted token included, so neither is ever site data:
 * `Brawnbase_Database_Dumper` leaves both out of every backup, and a restore
 * that concludes, however it ends, drops them, as uninstall does. A restore
 * that stopped mid-import would otherwise leave the backup's secrets in the
 * live database for good, and no backup would ever show them.
 *
 * A restore that keeps members (`plans/phase_87.md` `87.2o`) also copies the
 * live rows it keeps into the {@see self::kept()} tables before the dump
 * replaces theirs. Those hold members' accounts, password hashes included, so
 * they follow the same rules.
 *
 * Its own class so the dumper, which runs on every backup tick, does not load
 * the importer to read these names.
 */
final class Brawnbase_Restore_Scratch_Tables {

	private const STAGING_SUFFIX = 'brawnbase_restoring_options';

	private const REPLACED_SUFFIX = 'brawnbase_replaced_options';

	/**
	 * Where a restore that keeps members holds the live rows it keeps while
	 * the dump replaces their tables (`docs/adr/0098` d5,
	 * `Brawnbase_Restore_Activity_Keeper`).
	 */
	private const KEPT_PREFIX = 'brawnbase_kept_';

	/**
	 * Every kept-row table, by the name after {@see self::KEPT_PREFIX}.
	 */
	public const KEPT_NAMES = array( 'posts', 'postmeta', 'term_relationships', 'term_taxonomy', 'terms', 'termmeta', 'users', 'usermeta', 'accounts', 'take', 'hosts', 'hostmeta', 'set_aside' );

	/**
	 * One kept-row table, on this site's prefix.
	 *
	 * @param string $name One of {@see self::KEPT_NAMES}.
	 */
	public static function kept( string $name ): string {
		return self::prefix() . self::KEPT_PREFIX . $name;
	}

	/**
	 * Where the dump's options table is built before it replaces the live one.
	 */
	public static function staging(): string {
		return self::prefix() . self::STAGING_SUFFIX;
	}

	/**
	 * Where the live options table is set aside for the instant of the swap.
	 */
	public static function replaced(): string {
		return self::prefix() . self::REPLACED_SUFFIX;
	}

	/**
	 * Every one, on this site's prefix: the options swap's two and the kept
	 * rows'. The kept rows hold members' accounts, password hashes included,
	 * so they are as much never-site-data as the options copies.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array_merge( array( self::staging(), self::replaced() ), array_map( array( self::class, 'kept' ), self::KEPT_NAMES ) );
	}

	/**
	 * Drops every one, if it exists.
	 */
	public static function drop(): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		foreach ( self::all() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the restore's own scratch table; no WordPress API drops a table.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * This site's table prefix.
	 */
	private static function prefix(): string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		return $wpdb->prefix;
	}
}
