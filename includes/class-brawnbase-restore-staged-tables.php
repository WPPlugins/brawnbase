<?php
/**
 * The tables a full-site restore imports beside the live ones, and the live
 * ones it sets aside when it switches them in.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';

/**
 * `plans/phase_112.md` `112.5c`. The restore imports every table of the dump
 * under a staged name while the site stays open, and switches them in with one
 * `RENAME TABLE` in one short request under core's `maintenance_mode()`. Until
 * that rename, nothing the site reads has changed.
 *
 * - **A staged table** is the live name behind {@see self::STAGED_MARKER}; **an
 *   old copy**, the live table set aside by the rename, is the live name behind
 *   {@see self::OLD_MARKER}. Neither begins with the site's prefix, so the
 *   dumper, which reads only that prefix's tables, never backs one up. Each
 *   name keeps the site's prefix after its marker, so the cleanup's sweep
 *   reaches only tables under the prefix, as the dumper's own reach does: an
 *   install whose prefix begins with this one's (`wp_` and `wp_shop_`) is
 *   inside both. The switch itself moves only the tables its own import made
 *   (`staged_tables` in the run state), never what the sweep would find.
 * - **A constraint's name must be free in the whole database** on MySQL 8.0
 *   and 8.4 (error 1826) and MariaDB 10.6 (errno 121), measured 2026-11-30, so
 *   a staged table's constraint is named with the marker or without it,
 *   whichever is free ({@see self::constraint_name()}). The names never grow
 *   across restores, and {@see self::restore_constraint_names()} puts a marked
 *   foreign key's name back once its old copy is gone, since a plugin's own
 *   upgrade drops its keys by name.
 * - **A foreign key follows the table it references when that table is
 *   renamed**, on all four engines measured: a child the restore leaves alone
 *   would point at the old copy after the rename, and fail every write once it
 *   is dropped. A staged child names the staged parent, so it follows it to the
 *   live name; every other key that names a staged or old table afterwards is
 *   re-pointed at the live one ({@see self::repoint_foreign_keys()}).
 */
final class Brawnbase_Restore_Staged_Tables {

	use Brawnbase_Archive_Log;

	/** Before a live table's name: the dump's copy, imported while the site runs. */
	public const STAGED_MARKER = '_bbr_';

	/** Before a live table's name: the live table, set aside by the switch until it is dropped. */
	public const OLD_MARKER = '_bbo_';

	/** MySQL's and MariaDB's limit on an identifier, a table's or a constraint's. */
	public const MAX_IDENTIFIER_LENGTH = 64;

	/**
	 * The rules a foreign key may name, as `information_schema` spells them,
	 * that this class can add again. InnoDB refuses SET DEFAULT, so a key
	 * naming it is left as it is rather than dropped.
	 */
	private const REFERENTIAL_ACTIONS = array( 'CASCADE', 'SET NULL', 'RESTRICT', 'NO ACTION' );

	/**
	 * The staged name for a live table, or null when it would pass the
	 * identifier limit: such a table cannot be imported beside its live one,
	 * so the restore stops with nothing changed.
	 *
	 * @param string $live A live table's name.
	 */
	public static function staged( string $live ): ?string {
		$staged = self::STAGED_MARKER . $live;

		return strlen( $staged ) <= self::MAX_IDENTIFIER_LENGTH ? $staged : null;
	}

	/**
	 * Where the switch sets a live table aside. Never longer than its staged
	 * name, so a table that could be staged can be set aside.
	 *
	 * @param string $live A live table's name.
	 */
	public static function old( string $live ): string {
		return self::OLD_MARKER . $live;
	}

	/**
	 * The live name behind a staged or old name, or null for any other.
	 *
	 * @param string $name A table's name.
	 */
	public static function live_name( string $name ): ?string {
		foreach ( array( self::STAGED_MARKER, self::OLD_MARKER ) as $marker ) {
			if ( str_starts_with( $name, $marker ) && strlen( $name ) > strlen( $marker ) ) {
				return substr( $name, strlen( $marker ) );
			}
		}

		return null;
	}

	/**
	 * Whether a name is one of the restore's: staged or an old copy, of any
	 * install. A dump that names one was not written by this plugin.
	 *
	 * @param string $name A table's name.
	 */
	public static function is_restore_table( string $name ): bool {
		return null !== self::live_name( $name );
	}

	/**
	 * This site's staged tables.
	 *
	 * @return list<string>
	 */
	public static function staged_tables(): array {
		return self::tables_behind( self::STAGED_MARKER );
	}

	/**
	 * This site's old copies.
	 *
	 * @return list<string>
	 */
	public static function old_tables(): array {
		return self::tables_behind( self::OLD_MARKER );
	}

	/**
	 * Drops this site's staged tables: an import that failed, was replaced by
	 * another, or was left by an interrupted run, and uninstall.
	 */
	public static function drop_staged(): void {
		self::drop( self::staged_tables() );
	}

	/**
	 * Drops this site's old copies, once the switch they were set aside by has
	 * finished. Never while a switch is recorded as `closing`: its tables are
	 * not all back, and an old copy is then the live site's only copy of its
	 * table.
	 */
	public static function drop_old(): void {
		require_once __DIR__ . '/class-brawnbase-restore-switch.php';

		$record = get_option( Brawnbase_Restore_Switch::RECORD_OPTION );

		if ( is_array( $record ) && Brawnbase_Restore_Switch::STAGE_CLOSING === ( $record['stage'] ?? null ) ) {
			self::log_archive_message( 'restore: kept the old copies of the tables, since a switch is still restoring them.' );

			return;
		}

		self::drop( self::old_tables() );
	}

	/**
	 * Rewrites a dump's `CREATE TABLE` for its staged table: each table it
	 * references by the staged name, and each constraint named so it is free.
	 * A table that is never staged (a parent the dump does not hold) is put
	 * right after the switch, by {@see self::repoint_foreign_keys()}.
	 *
	 * @param string             $sql    The `CREATE TABLE` statement, already naming its staged table.
	 * @param array<int, string> $in_use Every constraint name in the database ({@see self::constraint_names_in_use()}), updated with the names this statement takes.
	 * @return string|null The statement, or null when a constraint has no free name.
	 */
	public static function stage_create( string $sql, array &$in_use ): ?string {
		$sql = preg_replace_callback(
			'/\b(REFERENCES\s+)`([^`]+)`/i',
			static function ( array $matches ): string {
				$staged = self::is_restore_table( $matches[2] ) ? null : self::staged( $matches[2] );

				return null === $staged ? $matches[0] : $matches[1] . '`' . $staged . '`';
			},
			$sql
		) ?? $sql;

		$refused = false;

		$sql = preg_replace_callback(
			'/\b(CONSTRAINT\s+)`([^`]+)`/i',
			static function ( array $matches ) use ( &$in_use, &$refused ): string {
				$name = self::constraint_name( $matches[2], $in_use );

				if ( null === $name ) {
					$refused = true;

					return $matches[0];
				}

				$in_use[] = $name;

				return $matches[1] . '`' . $name . '`';
			},
			$sql
		) ?? $sql;

		return $refused ? null : $sql;
	}

	/**
	 * A free name for a staged table's constraint: the dump's name with the
	 * staged marker, or without it, whichever is free first. One name a
	 * restore marks, the next restore unmarks, so names never grow.
	 *
	 * @param string             $name   The constraint's name in the dump.
	 * @param array<int, string> $in_use Every constraint name in the database.
	 */
	public static function constraint_name( string $name, array $in_use ): ?string {
		$base = $name;

		$marker_length = strlen( self::STAGED_MARKER );

		while ( str_starts_with( $base, self::STAGED_MARKER ) && '' !== substr( $base, $marker_length ) ) {
			$base = substr( $base, $marker_length );
		}

		$candidates = array( self::STAGED_MARKER . $base, $base );

		// A name the dump already marked is tried bare first, so a site
		// restored twice returns to the plugin's own name.
		if ( $base !== $name ) {
			$candidates = array_reverse( $candidates );
		}

		foreach ( $candidates as $candidate ) {
			if ( strlen( $candidate ) <= self::MAX_IDENTIFIER_LENGTH && ! in_array( strtolower( $candidate ), array_map( 'strtolower', $in_use ), true ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Every foreign key and check constraint name in this database: the names
	 * a new constraint may not take.
	 *
	 * @return list<string>
	 */
	public static function constraint_names_in_use(): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the server's own catalogue; no WordPress API reads constraints.
		return array_values( array_unique( array_map( 'strval', $wpdb->get_col( "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE IN ('FOREIGN KEY', 'CHECK')" ) ) ) );
	}

	/**
	 * Runs `$callback` with WordPress's table names pointing at the staged
	 * tables, so code written against `$wpdb->users` or `$wpdb->posts` (core's
	 * recounts, the keeper's merge, the host migration's key renames) reads
	 * and writes the dump's copy while the site keeps its own. The prefix is
	 * left alone, so prefixed keys (`{prefix}capabilities`) keep their names.
	 * A table with no staged copy keeps its live name. The object cache, which
	 * holds the live site's rows, is suspended and flushed on both sides.
	 *
	 * @template T
	 * @param callable(): T $callback What to run.
	 * @return T
	 */
	public static function against_staged( callable $callback ) {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$staged   = array_flip( self::staged_tables() );
		$original = array();

		foreach ( $wpdb->tables( 'all' ) as $property => $table ) {
			$name = self::staged( (string) $table );

			if ( null !== $name && isset( $staged[ $name ] ) ) {
				$original[ $property ] = $table;
				$wpdb->$property       = $name;
			}
		}

		self::flush_this_request();

		// Read before suspending: core's function returns the state it was just given, never the one before.
		$suspended = wp_suspend_cache_addition();
		wp_suspend_cache_addition( true );

		try {
			return $callback();
		} finally {
			foreach ( $original as $property => $table ) {
				$wpdb->$property = $table;
			}

			wp_suspend_cache_addition( $suspended );
			self::flush_this_request();
		}
	}

	/**
	 * Empties what this request holds in memory, and only that where the
	 * object cache can: a persistent cache shared with the live site's
	 * visitors (and, on a network or a shared server, other sites) keeps its
	 * entries. What the staged work reads through WordPress is never added to
	 * it, since {@see self::against_staged()} suspends additions, and what it
	 * clears there (a recounted post's cache) is read again from the live site.
	 */
	private static function flush_this_request(): void {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();

			return;
		}

		wp_cache_flush();
	}

	/**
	 * Copies options, as their stored bytes, from the live options table into
	 * the staged one, so they are still there once the rename makes the staged
	 * table live: the restore's own state, journal and lock. An option the live
	 * site does not have is removed from the staged table, so the backup's copy
	 * of it never comes back. One read and one write per name. Stops at the
	 * first read or write the database refuses, so `$wpdb->last_error` is
	 * still that one's for the caller to report (`plans/phase_112.md`
	 * `112.15`): the switch fails on it whichever name it was. A name in
	 * `$dropped` is removed from the staged table whatever the live one holds.
	 *
	 * @param array<int, string> $names   Option names.
	 * @param array<int, string> $dropped Option names to remove from the staged table.
	 * @return bool Whether every copy landed.
	 */
	public static function carry_options( array $names, array $dropped = array() ): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$staged = self::staged( $wpdb->options );

		if ( null === $staged ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the stored bytes and autoload, copied between the live and the staged options table through wpdb's own helpers; no options API reads the stored bytes or writes a table other than the live one.
		foreach ( array_merge( $names, $dropped ) as $name ) {
			$row = null;

			if ( ! in_array( $name, $dropped, true ) ) {
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value, autoload FROM %i WHERE option_name = %s', $wpdb->options, $name ), ARRAY_A );

				// A refused read is not an option the live site lacks.
				if ( '' !== $wpdb->last_error ) {
					return false;
				}
			}

			if ( is_array( $row ) ) {
				$written = $wpdb->replace(
					$staged,
					array(
						'option_name'  => $name,
						'option_value' => (string) $row['option_value'],
						'autoload'     => (string) $row['autoload'],
					),
					array( '%s', '%s', '%s' )
				);
			} else {
				$written = $wpdb->delete( $staged, array( 'option_name' => $name ), array( '%s' ) );
			}

			if ( false === $written ) {
				return false;
			}
		}
		// phpcs:enable

		return true;
	}

	/**
	 * Copies the live site's unexpired nonce claims into the staged options
	 * table, so the replay guard holds across the switch: a token the cloud
	 * signed since the backup was made, the switching request's own included,
	 * stays used once the backup's options table is live, until it expires
	 * (`Brawnbase_Signed_Request_Verifier::is_replay()`, which claims each
	 * nonce as an option whose value is the token's `exp`). One set-based
	 * statement, as the verifier's own prune is. A claim a request makes
	 * after this copy and before the rename, while `switch_in()` waits on
	 * the tables' locks under core's maintenance mode, stays with the old
	 * table: a window as long as that wait, accepted rather than a second
	 * copy from the set-aside table (`plans/phase_112.md` `112.8`).
	 *
	 * @return bool Whether the copy ran.
	 */
	public static function carry_nonce_claims(): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$staged = self::staged( $wpdb->options );

		if ( null === $staged ) {
			return false;
		}

		require_once __DIR__ . '/class-brawnbase-signed-request-verifier.php';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- rows copied between the live and the staged options table by pattern; no options API writes a table other than the live one, and nothing here is cacheable.
		$copied = $wpdb->query(
			$wpdb->prepare(
				'REPLACE INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) >= %d',
				$staged,
				$wpdb->options,
				$wpdb->esc_like( Brawnbase_Signed_Request_Verifier::NONCE_OPTION_PREFIX ) . '%',
				time()
			)
		);

		return false !== $copied;
	}

	/**
	 * Writes one option into the staged options table: a value that should be
	 * live only once the rename has happened, such as the switch's record
	 * saying it did.
	 *
	 * @param string $name     The option's name.
	 * @param mixed  $value    Its value, serialized as WordPress stores it.
	 * @param bool   $autoload Whether WordPress loads it with every request.
	 */
	public static function put_staged_option( string $name, $value, bool $autoload ): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$staged = self::staged( $wpdb->options );

		if ( null === $staged ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see carry_options().
		$written = $wpdb->replace(
			$staged,
			array(
				'option_name'  => $name,
				'option_value' => maybe_serialize( $value ),
				'autoload'     => $autoload ? 'on' : 'off',
			),
			array( '%s', '%s', '%s' )
		);

		return false !== $written;
	}

	/**
	 * Switches the staged tables in, one `RENAME TABLE` per table: the live
	 * one set aside as its old copy and the staged one given its name, both in
	 * the one statement, so each table is switched or not (MySQL and MariaDB,
	 * *RENAME TABLE*: *"If any errors occur during a RENAME TABLE, the
	 * statement fails and no changes are made"*). One statement per table
	 * rather than one for all: a statement whose number of names varies
	 * cannot be written with `$wpdb->prepare()`'s placeholders in a form
	 * WordPress's own checks accept, and each is undone by
	 * {@see self::switch_back()}. The options table goes last, so whichever
	 * options table is live says whether every other table was switched. A
	 * lock not taken within `$lock_wait_seconds` (a long transaction on a
	 * table) refuses the statement rather than wait the server's default of a
	 * year. A table already switched, by a run that stopped, is passed over.
	 * `$before_each` runs before each statement: the switch renews the locks
	 * it holds there, since many statements each waiting for their locks can
	 * outlast one (`plans/phase_112.md` `112.15`).
	 *
	 * @param array<int, string> $tables            The live names of the staged tables.
	 * @param int                $lock_wait_seconds How long each statement waits for its tables' locks.
	 * @param callable(): void   $before_each       What runs before each statement.
	 * @return string The database's error, or '' once every one is switched.
	 */
	public static function switch_in( array $tables, int $lock_wait_seconds, ?callable $before_each = null ): string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$present = self::present();
		$wait    = self::lock_wait_set( $lock_wait_seconds );
		$error   = '';

		// The session's wait goes back on every way out, a throwing `query`
		// filter included, so nothing after this runs with it.
		try {
			foreach ( self::options_last( $tables ) as $table ) {
				$staged = self::staged( $table );

				if ( null === $staged || ! isset( $present[ $staged ] ) ) {
					continue;
				}

				if ( null !== $before_each ) {
					$before_each();
				}

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- no WordPress API renames a table.
				if ( isset( $present[ $table ] ) ) {
					$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i, %i TO %i', $table, self::old( $table ), $staged, $table ) );
				} else {
					$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $staged, $table ) );
				}
				// phpcs:enable

				$error = (string) $wpdb->last_error;

				if ( '' !== $error ) {
					break;
				}
			}
		} finally {
			self::lock_wait_back( $wait );
		}

		return $error;
	}

	/**
	 * Undoes {@see self::switch_in()} for every table it switched, options
	 * first: the restored table back to its staged name and the old copy back
	 * to its live one, in one statement each. A table that had no live copy
	 * goes back to its staged name alone.
	 *
	 * @param array<int, string> $tables The live names of the tables the switch was for.
	 * @return string The database's error, or '' once every one is back.
	 */
	public static function switch_back( array $tables ): string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$present = self::present();
		$error   = '';

		foreach ( array_reverse( self::options_last( $tables ) ) as $table ) {
			$staged = self::staged( $table );

			// Never switched: its staged copy is still there.
			if ( null === $staged || isset( $present[ $staged ] ) || ! isset( $present[ $table ] ) ) {
				continue;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- no WordPress API renames a table.
			if ( isset( $present[ self::old( $table ) ] ) ) {
				$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i, %i TO %i', $table, $staged, self::old( $table ), $table ) );
			} else {
				$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $table, $staged ) );
			}
			// phpcs:enable

			if ( '' !== (string) $wpdb->last_error ) {
				$error = (string) $wpdb->last_error;
			}
		}

		return $error;
	}

	/**
	 * Foreign keys the switch would have to re-point and cannot: one over more
	 * than one column, which only a statement whose number of names varies
	 * could add again. A key re-points when it is on a live table the switch
	 * leaves alone and names a table it switches, or on a staged table and
	 * names one the dump did not hold. Read before the site closes, so a
	 * switch that could not finish never starts.
	 *
	 * @param array<int, string> $tables The live names of the staged tables.
	 * @return list<string> Each such key, as `table.key`.
	 */
	public static function keys_that_cannot_follow( array $tables ): array {
		$switched = array_flip( $tables );
		$staged   = array_flip( array_filter( array_map( array( self::class, 'staged' ), $tables ) ) );
		$found    = array();

		foreach ( self::foreign_keys() as $key ) {
			if ( 1 === count( $key['columns'] ) ) {
				continue;
			}

			$left_alone_names_switched = ! self::is_restore_table( $key['table'] ) && ! isset( $switched[ $key['table'] ] ) && isset( $switched[ $key['references'] ] );
			$staged_names_unstaged     = isset( $staged[ $key['table'] ] ) && str_starts_with( $key['references'], self::STAGED_MARKER ) && ! isset( $staged[ $key['references'] ] );

			if ( $left_alone_names_switched || $staged_names_unstaged ) {
				$found[] = $key['table'] . '.' . $key['name'];
			}
		}

		return $found;
	}

	/**
	 * Every table in this database, by name, for the existence checks of one
	 * switch: one read, whatever the number of tables.
	 *
	 * @return array<string, int>
	 */
	private static function present(): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the database's own table list, read fresh.
		return array_flip( array_map( 'strval', $wpdb->get_col( 'SHOW TABLES' ) ) );
	}

	/**
	 * The tables in switching order: the options table last.
	 *
	 * @param array<int, string> $tables Live names.
	 * @return list<string>
	 */
	private static function options_last( array $tables ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$others = array_values( array_diff( $tables, array( $wpdb->options ) ) );

		return in_array( $wpdb->options, $tables, true ) ? array_merge( $others, array( $wpdb->options ) ) : $others;
	}

	/**
	 * Sets this connection's lock wait.
	 *
	 * @param int $seconds How long a statement waits for a lock.
	 * @return int|null The wait before, or null when it could not be read.
	 */
	private static function lock_wait_set( int $seconds ): ?int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting; no WordPress API sets it.
		$before = (string) $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
		$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', max( 1, $seconds ) ) );
		// phpcs:enable

		return ctype_digit( $before ) ? (int) $before : null;
	}

	/**
	 * Puts this connection's lock wait back.
	 *
	 * @param int|null $before What {@see self::lock_wait_set()} returned.
	 */
	private static function lock_wait_back( ?int $before ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( null !== $before ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting; no WordPress API sets it.
			$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', $before ) );
		}
	}

	/**
	 * Each live table's next counter value, by table: past both its
	 * `AUTO_INCREMENT` and its highest id, since a row deleted at the top of a
	 * table still used its number (`plans/phase_87.md` `87.2k`: the next order
	 * after a restore reused a removed order's number). Read when the import
	 * starts, so the switch can count what visitors added meanwhile.
	 *
	 * @return array<string, array{column: string, next: int}>
	 */
	public static function live_counters(): array {
		return self::counters_behind( '' );
	}

	/**
	 * After the switch's rename: each restored table's counter moved past its
	 * old copy's, so a visitor's next sign-up or order never takes a number
	 * the live site already gave out (`docs/adr/0098` d5.4), and how many rows
	 * each old copy gained after `$recorded` was read: visitors' writes the
	 * restore replaced, for its result. One statistics read, then at most one
	 * aggregate, one count and one counter change per table.
	 *
	 * @param array<string, array{column: string, next: int}> $recorded    {@see self::live_counters()} when the import started.
	 * @param callable|null                                   $before_each Called before each table's count and counter change, as {@see self::switch_in()} calls its own.
	 * @return array{failed: int, replaced: array<string, int>}
	 */
	public static function carry_counters( array $recorded, ?callable $before_each = null ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$old      = self::counters_behind( self::OLD_MARKER );
		$live     = self::counters_behind( '' );
		$failed   = 0;
		$replaced = array();

		foreach ( $old as $table => $counter ) {
			if ( null !== $before_each ) {
				$before_each();
			}

			$since = (int) ( $recorded[ $table ]['next'] ?? 0 );

			// The options table's new rows are the site's own (transients,
			// cron, the restore's lock and record), never a visitor's.
			if ( $since > 0 && $table !== $wpdb->options ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count over the restore's own old copy, for its result.
				$added = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i >= %d', self::old( $table ), $counter['column'], $since ) );

				if ( $added > 0 ) {
					$replaced[ $table ] = $added;
				}
			}

			if ( ! isset( $live[ $table ] ) || $counter['next'] <= $live[ $table ]['next'] ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- no WordPress API sets a counter.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i AUTO_INCREMENT = %d', $table, $counter['next'] ) );

			if ( '' !== (string) $wpdb->last_error ) {
				self::log_archive_message( "restore: could not move {$table}'s counter past the live site's: {$wpdb->last_error}" );
				++$failed;
			}
		}

		return array(
			'failed'   => $failed,
			'replaced' => $replaced,
		);
	}

	/**
	 * The counters of this site's tables behind a marker (none for the live
	 * ones), keyed by the live name.
	 *
	 * @param string $marker {@see self::OLD_MARKER}, or '' for the live tables.
	 * @return array<string, array{column: string, next: int}>
	 */
	private static function counters_behind( string $marker ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// MySQL 8 caches `information_schema.TABLES.AUTO_INCREMENT` for a day by
		// default (`information_schema_stats_expiry`); a stale value would put
		// a counter back. MariaDB has no such cache, nor the variable.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the server's own table statistics; no WordPress API reads them.
		if ( array() !== $wpdb->get_results( "SHOW VARIABLES LIKE 'information\\_schema\\_stats\\_expiry'" ) ) {
			$wpdb->query( 'SET SESSION information_schema_stats_expiry = 0' );
		}

		$like    = $wpdb->esc_like( $marker . $wpdb->prefix ) . '%';
		$columns = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s AND EXTRA LIKE %s', $like, '%auto_increment%' ), ARRAY_A );
		$next    = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS t, AUTO_INCREMENT AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $like ), ARRAY_A );
		// phpcs:enable

		$next_by_table = array();

		foreach ( $next as $row ) {
			$next_by_table[ (string) $row['t'] ] = (int) $row['n'];
		}

		$counters = array();

		foreach ( $columns as $row ) {
			$table = (string) $row['t'];
			$live  = '' === $marker ? $table : self::live_name( $table );

			if ( null === $live || ( '' === $marker && self::is_restore_table( $table ) ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one aggregate over an indexed counter column.
			$highest = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(%i) FROM %i', (string) $row['c'], $table ) );

			$counters[ $live ] = array(
				'column' => (string) $row['c'],
				'next'   => max( $next_by_table[ $table ] ?? 0, $highest + 1 ),
			);
		}

		return $counters;
	}

	/**
	 * Re-points, after the switch's rename, each foreign key on a live table
	 * that names a staged or old table, at the live one: a child the restore
	 * left alone followed its parent to the old copy, and a staged child whose
	 * parent the dump did not hold names a staged table that never existed.
	 * One drop and one add per key, in place with foreign-key checks off.
	 *
	 * @param callable|null $before_each Called before each key's drop and add, as {@see self::switch_in()} calls its own.
	 * @return int How many keys could not be re-pointed.
	 */
	public static function repoint_foreign_keys( ?callable $before_each = null ): int {
		$failed = 0;

		foreach ( self::foreign_keys() as $key ) {
			if ( self::is_restore_table( $key['table'] ) ) {
				continue;
			}

			$referenced = self::live_name( $key['references'] );

			if ( null === $referenced ) {
				continue;
			}

			if ( null !== $before_each ) {
				$before_each();
			}

			$failed += self::redefine( $key, $key['name'], $referenced ) ? 0 : 1;
		}

		return $failed;
	}

	/**
	 * Puts back the plugin's own name of each foreign key the restore marked
	 * ({@see self::constraint_name()}), once no old copy holds that name.
	 *
	 * @return int How many keys could not be renamed.
	 */
	public static function restore_constraint_names(): int {
		$failed = 0;
		$keys   = self::foreign_keys();
		$in_use = array_map( 'strtolower', array_column( $keys, 'name' ) );

		foreach ( $keys as $key ) {
			// A key over more than one column keeps the marked name: only a
			// statement whose number of names varies could add it again.
			if ( self::is_restore_table( $key['table'] ) || ! str_starts_with( $key['name'], self::STAGED_MARKER ) || 1 !== count( $key['columns'] ) ) {
				continue;
			}

			$base = substr( $key['name'], strlen( self::STAGED_MARKER ) );

			if ( '' === $base || in_array( strtolower( $base ), $in_use, true ) ) {
				continue;
			}

			if ( self::redefine( $key, $base, $key['references'] ) ) {
				$in_use[] = strtolower( $base );
			} else {
				++$failed;
			}
		}

		return $failed;
	}

	/**
	 * Every foreign key in this database, its columns in order.
	 *
	 * @return list<array{table: string, name: string, columns: list<string>, references: string, referenced_columns: list<string>, on_update: string, on_delete: string}>
	 */
	private static function foreign_keys(): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the server's own catalogue; no WordPress API reads foreign keys.
		$rows = $wpdb->get_results(
			'SELECT k.TABLE_NAME AS t, k.CONSTRAINT_NAME AS n, k.COLUMN_NAME AS c, k.REFERENCED_TABLE_NAME AS rt, k.REFERENCED_COLUMN_NAME AS rc, r.UPDATE_RULE AS u, r.DELETE_RULE AS d
			FROM information_schema.KEY_COLUMN_USAGE k
			JOIN information_schema.REFERENTIAL_CONSTRAINTS r
				ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
			WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
			ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
			ARRAY_A
		);

		$keys = array();

		foreach ( $rows as $row ) {
			$id = $row['t'] . "\0" . $row['n'];

			if ( ! isset( $keys[ $id ] ) ) {
				$keys[ $id ] = array(
					'table'              => (string) $row['t'],
					'name'               => (string) $row['n'],
					'columns'            => array(),
					'references'         => (string) $row['rt'],
					'referenced_columns' => array(),
					'on_update'          => (string) $row['u'],
					'on_delete'          => (string) $row['d'],
				);
			}

			$keys[ $id ]['columns'][]            = (string) $row['c'];
			$keys[ $id ]['referenced_columns'][] = (string) $row['rc'];
		}

		return array_values( $keys );
	}

	/**
	 * Drops a foreign key and adds it again under `$name`, referencing
	 * `$referenced_table`, with foreign-key checks off for the two statements,
	 * so no row is read and the table is not rebuilt.
	 *
	 * @param array{table: string, name: string, columns: list<string>, references: string, referenced_columns: list<string>, on_update: string, on_delete: string} $key              The key as it stands.
	 * @param string                                                                                                                                                $name             Its name after.
	 * @param string                                                                                                                                                $referenced_table The table it references after.
	 */
	private static function redefine( array $key, string $name, string $referenced_table ): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( 1 !== count( $key['columns'] ) || 1 !== count( $key['referenced_columns'] ) ) {
			self::log_archive_message( "restore: foreign key {$key['name']} on {$key['table']} spans more than one column, so it was left as it is." );

			return false;
		}

		if ( ! in_array( $key['on_update'], self::REFERENTIAL_ACTIONS, true ) || ! in_array( $key['on_delete'], self::REFERENTIAL_ACTIONS, true ) ) {
			self::log_archive_message( "restore: foreign key {$key['name']} on {$key['table']} names a rule this restore does not know, so it was left as it is." );

			return false;
		}

		$checks_were_on = self::foreign_key_checks_off();

		// The session's checks go back on every way out, a throwing `query`
		// filter included, so nothing after this writes with them off.
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- no WordPress API changes a foreign key.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP FOREIGN KEY %i', $key['table'], $key['name'] ) );

			if ( '' === (string) $wpdb->last_error ) {
				self::add_foreign_key( $key, $name, $referenced_table );
			}

			$error = (string) $wpdb->last_error;
		} finally {
			self::foreign_key_checks_back( $checks_were_on );
		}

		if ( '' !== $error ) {
			self::log_archive_message( "restore: could not redefine foreign key {$key['name']} on {$key['table']}: {$error}" );

			return false;
		}

		return true;
	}

	/**
	 * Adds a foreign key, its two rules as MySQL lists them. Each pair is its
	 * own literal statement, since a rule is SQL and no placeholder writes it.
	 * `NO ACTION` is what MySQL and MariaDB apply when the clause is left out;
	 * InnoDB has no `SET DEFAULT`.
	 *
	 * @param array{table: string, name: string, columns: list<string>, references: string, referenced_columns: list<string>, on_update: string, on_delete: string} $key              The key's columns and rules.
	 * @param string                                                                                                                                                $name             Its name.
	 * @param string                                                                                                                                                $referenced_table The table it references.
	 */
	private static function add_foreign_key( array $key, string $name, string $referenced_table ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$column     = $key['columns'][0];
		$referenced = $key['referenced_columns'][0];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- no WordPress API changes a foreign key; every identifier goes through %i.
		switch ( $key['on_delete'] . '|' . $key['on_update'] ) {
			case 'NO ACTION|NO ACTION':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i)', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'NO ACTION|RESTRICT':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON UPDATE RESTRICT', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'NO ACTION|CASCADE':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON UPDATE CASCADE', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'NO ACTION|SET NULL':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON UPDATE SET NULL', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'RESTRICT|NO ACTION':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE RESTRICT', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'RESTRICT|RESTRICT':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE RESTRICT ON UPDATE RESTRICT', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'RESTRICT|CASCADE':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE RESTRICT ON UPDATE CASCADE', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'RESTRICT|SET NULL':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE RESTRICT ON UPDATE SET NULL', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'CASCADE|NO ACTION':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE CASCADE', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'CASCADE|RESTRICT':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE CASCADE ON UPDATE RESTRICT', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'CASCADE|CASCADE':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE CASCADE ON UPDATE CASCADE', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'CASCADE|SET NULL':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE CASCADE ON UPDATE SET NULL', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'SET NULL|NO ACTION':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE SET NULL', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'SET NULL|RESTRICT':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE SET NULL ON UPDATE RESTRICT', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'SET NULL|CASCADE':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE SET NULL ON UPDATE CASCADE', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			case 'SET NULL|SET NULL':
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE SET NULL ON UPDATE SET NULL', $key['table'], $name, $column, $referenced_table, $referenced ) );
				break;
			default:
				// Unreachable: redefine() refuses any rule outside REFERENTIAL_ACTIONS before it drops the key.
				self::log_archive_message( "restore: foreign key {$key['name']} on {$key['table']} names a rule this restore does not know, so it was not added again." );
		}
		// phpcs:enable
	}

	/**
	 * Turns foreign-key checks off for this connection.
	 *
	 * @return bool Whether they were on.
	 */
	private static function foreign_key_checks_off(): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting; no WordPress API sets it.
		$on = '0' !== (string) $wpdb->get_var( 'SELECT @@SESSION.foreign_key_checks' );
		$wpdb->query( 'SET SESSION foreign_key_checks = 0' );
		// phpcs:enable

		return $on;
	}

	/**
	 * Turns foreign-key checks back on when they were.
	 *
	 * @param bool $on What {@see self::foreign_key_checks_off()} returned.
	 */
	private static function foreign_key_checks_back( bool $on ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( $on ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting; no WordPress API sets it.
			$wpdb->query( 'SET SESSION foreign_key_checks = 1' );
		}
	}

	/**
	 * This site's tables behind a marker.
	 *
	 * @param string $marker {@see self::STAGED_MARKER} or {@see self::OLD_MARKER}.
	 * @return list<string>
	 */
	private static function tables_behind( string $marker ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own tables, read fresh.
		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $marker . $wpdb->prefix ) . '%' ) ) );
	}

	/**
	 * Drops tables, with foreign-key checks off, so a parent goes whatever
	 * names it.
	 *
	 * @param array<int, string> $tables The tables.
	 */
	private static function drop( array $tables ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( array() === $tables ) {
			return;
		}

		$checks_were_on = self::foreign_key_checks_off();

		try {
			foreach ( $tables as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the restore's own tables; no WordPress API drops a table.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
		} finally {
			self::foreign_key_checks_back( $checks_were_on );
		}
	}
}
