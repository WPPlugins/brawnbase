<?php
/**
 * One tick at a time, across every request that can start one.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-fresh-option.php';

/**
 * The archive's and the restore's tick lock (`plans/phase_105.md` `105.9q`,
 * `docs/adr/0122`). A click, the cloud's request every 30 seconds and a
 * visitor's WP-Cron can each start a tick, and two at once would write one zip
 * or one download twice.
 *
 * - **Atomic.** `INSERT IGNORE` on the options table's unique `option_name`.
 *   `add_option()` is not: it reads first, then writes with
 *   `ON DUPLICATE KEY UPDATE`, so two requests that both read "absent" both
 *   succeed, and a persistent object cache's remembered absence widens that.
 * - **Owned.** Each holder writes its own token, and only that holder's
 *   release deletes the row, so a tick that ran long never frees the lock a
 *   later tick took over.
 * - **Long enough.** A tick spends its 20-second budget, then may finish one
 *   request of up to 120 seconds (a part upload, a range download) and make a
 *   few calls to the cloud. Ten minutes is past all of that; it only matters
 *   for a tick that was killed before it released, which once waited five
 *   minutes for WP-Cron's next tick anyway. The cost falls hardest on a
 *   restore killed mid-import: the site stays closed (503) until the hold
 *   ends, ten minutes (the TTL) where the old 60-second lock gave one. That
 *   is kept on purpose (`/code-review high`, third pass): 60 seconds was
 *   shorter than one tick's own budget plus one range download, so a second
 *   import tick could start beside a live one and write the same tables
 *   twice. A dead holder's row dated ahead of the reading server's clock, by
 *   a clock set back or a server whose clock runs fast, stretches it: such a
 *   row holds until it is the TTL old, so for the TTL plus its lead, which
 *   stays under the TTL or ten minutes, whichever is longer: under twenty
 *   minutes at the default ({@see self::acquire()}).
 *
 * The row bypasses WordPress's option functions, so its cache entry is
 * dropped on every write.
 */
final class Brawnbase_Tick_Lock {

	private const DEFAULT_TTL_SECONDS = 600;

	/**
	 * The shortest hold the filter may set: a filter answering 0 or less would
	 * make the lock free the moment it is taken.
	 */
	private const MIN_TTL_SECONDS = 60;

	/**
	 * The wait between a short lock's tries ({@see self::acquire_short()}).
	 */
	private const SHORT_RETRY_MICROSECONDS = 50000;

	/** `hrtime()`'s unit, the nanosecond, per second. */
	private const NANOSECONDS_PER_SECOND = 1000000000;

	/**
	 * Takes the lock, reclaiming one left by a holder past the TTL, or one
	 * dated the TTL or more ahead of this server's clock, and never less
	 * than {@see self::DEFAULT_TTL_SECONDS} ahead: written before the clock
	 * was set back, or on a server whose clock runs fast, by a holder that
	 * died, it would otherwise hold for as long as it is ahead. That bound
	 * dwarfs any drift between web servers, as core's
	 * `WP_Upgrader::create_lock()` relies on its hour. A site shortening its
	 * ticks' TTL shortens how long a row dated behind holds, never how far
	 * ahead a live one's row may be dated; one lengthening it lengthens both
	 * (`/code-review high`, `112.7`'s thirteenth and fourteenth passes).
	 *
	 * @param string $name The lock's option name.
	 * @return string|null This holder's token, or null while another holds it.
	 */
	public static function acquire( string $name ): ?string {
		$token = bin2hex( random_bytes( 16 ) );
		$value = time() . '|' . $token;

		if ( self::insert( $name, $value ) ) {
			return $token;
		}

		$held = self::read( $name );

		if ( null !== $held ) {
			$ttl = self::ttl_seconds();
			$age = self::age( $held );

			if ( $age < $ttl && $age > -max( $ttl, self::DEFAULT_TTL_SECONDS ) ) {
				return null;
			}

			// Stale: delete the value seen, never one a faster reclaimer wrote.
			self::delete( $name, $held );
		}

		return self::insert( $name, $value ) ? $token : null;
	}

	/**
	 * Takes a lock held only for milliseconds, trying again until it is free
	 * or `$wait_seconds` pass. A holder is judged dead, and its lock taken
	 * over, once this request has seen the same holder's row, unchanged, for
	 * `$hold_seconds` of its own monotonic clock. Not by the date in the row
	 * within the ticks' TTL of now: on a host with several web servers
	 * sharing one database, their clocks can differ by more than a short
	 * hold either way, so a lock another server took a moment ago could look
	 * stale (its clock slow) or a dead one held for as long as it is ahead
	 * (its clock fast, or the clock set back). A row dated
	 * {@see self::DEFAULT_TTL_SECONDS} or more from now, either way, is stale
	 * at once: no drift between servers reaches it. Always that unfiltered
	 * default, where a tick's bound ahead follows a longer filtered TTL
	 * ({@see self::acquire()}): a short lock's holder never runs long, and a
	 * site shortening its ticks' hold must not shorten the drift a short
	 * lock bears. A takeover whose delete fails keeps watching the same row, so
	 * the next pass tries again, never waiting out a fresh hold
	 * (`/code-review high`, `112.7`'s ninth to fifteenth passes).
	 *
	 * A wait no longer than the hold never takes a live-looking lock over;
	 * callers wait longer than they hold.
	 *
	 * @param string $name         The lock's option name.
	 * @param int    $hold_seconds How long one holder's row may stand before it is taken over.
	 * @param int    $wait_seconds How long to try before giving up.
	 * @return string|null This holder's token, or null once the wait is over.
	 */
	public static function acquire_short( string $name, int $hold_seconds, int $wait_seconds ): ?string {
		$token   = bin2hex( random_bytes( 16 ) );
		$value   = time() . '|' . $token;
		$start   = hrtime( true );
		$seen    = null;
		$seen_at = $start;
		$hold_ns = $hold_seconds * self::NANOSECONDS_PER_SECOND;
		$wait_ns = $wait_seconds * self::NANOSECONDS_PER_SECOND;

		while ( true ) {
			if ( self::insert( $name, $value ) ) {
				return $token;
			}

			$held = self::read( $name );
			$now  = hrtime( true );

			if ( null !== $held && $held !== $seen ) {
				$seen    = $held;
				$seen_at = $now;
			}

			// Delete the value seen, never one a faster reclaimer wrote, and
			// try once more before the wait is judged.
			if ( null !== $held && ( abs( self::age( $held ) ) >= self::DEFAULT_TTL_SECONDS || $now - $seen_at >= $hold_ns ) ) {
				self::delete( $name, $held );

				if ( self::insert( $name, $value ) ) {
					return $token;
				}
			}

			if ( $now - $start >= $wait_ns ) {
				return null;
			}

			usleep( self::SHORT_RETRY_MICROSECONDS );
		}
	}

	/**
	 * Dates the lock's row now while `$token` still holds it, however old
	 * the row: a holder that outlasts the TTL (a full-site restore's switch
	 * waiting on its tables' locks), or a request taking over what one that
	 * died held (`plans/phase_112.md` `112.15`). One compare-and-swap on the
	 * value read ({@see self::swap()}), so the row is never absent and a
	 * reclaimer that replaced it first keeps it: a row past the TTL is either
	 * renewed here or taken there, never both.
	 *
	 * @param string $name  The lock's option name.
	 * @param string $token The token {@see self::acquire()} returned.
	 * @return bool Whether `$token` holds the lock, now dated.
	 */
	public static function renew( string $name, string $token ): bool {
		$held = self::read( $name );

		if ( '' === $token || null === $held || ! str_ends_with( $held, '|' . $token ) ) {
			return false;
		}

		return self::swap( $name, $held, time() . '|' . $token );
	}

	/**
	 * Writes `$value` to the row only while it still holds `$expected`: the
	 * renewals of this lock and of the plugin updates' `WP_Upgrader` lock
	 * (`Brawnbase_Plugin_Update::renew_state_lock()`). `update_option()`
	 * cannot: it compares with its cached copy, not the row, and writes
	 * whatever the row holds. Kept by vote 62 (`plans/phase_112.md`
	 * `112.15`), through wpdb's own `update()`. Every lock row is written
	 * with autoload off (this class's insert, and core's `create_lock()`),
	 * so it has no copy in `alloptions` and dropping its own cache entry is
	 * enough. MySQL counts a row whose value did not change as unaffected,
	 * so a value equal to the one expected is answered from the row.
	 *
	 * @param string $name     The option name.
	 * @param string $expected The value read.
	 * @param string $value    The value to write.
	 * @return bool Whether the row now holds `$value`.
	 */
	public static function swap( string $name, string $expected, string $value ): bool {
		if ( $value === $expected ) {
			return self::read( $name ) === $value;
		}

		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap, which update_option() cannot do (vote 62); the cache entry is dropped below.
		$updated = $wpdb->update(
			$wpdb->options,
			array( 'option_value' => $value ),
			array(
				'option_name'  => $name,
				'option_value' => $expected,
			)
		);

		wp_cache_delete( $name, 'options' );

		return 1 === $updated;
	}

	/**
	 * Releases the lock if `$token` still holds it.
	 *
	 * @param string $name  The lock's option name.
	 * @param string $token The token {@see self::acquire()} or {@see self::acquire_short()} returned.
	 */
	public static function release( string $name, string $token ): void {
		$held = self::read( $name );

		if ( null !== $held && str_ends_with( $held, '|' . $token ) ) {
			self::delete( $name, $held );
		}
	}

	/**
	 * Removes the lock whoever holds it. Only for a row known to be stale: a
	 * database import brings back the copy a backup's own tick held while it
	 * dumped the options table (`105.9q`, `/code-review high` second pass),
	 * and no tick of that kind can hold it during a restore.
	 *
	 * @param string $name The lock's option name.
	 */
	public static function clear( string $name ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the row bypasses the options API (see the class docblock); its cache entry is dropped below.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $name ) );

		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Inserts the row unless one exists.
	 *
	 * @param string $name  The option name.
	 * @param string $value The value.
	 */
	private static function insert( string $name, string $value ): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic insert-if-absent, which no options API offers; the cache entry is dropped below.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $name, $value ) );

		wp_cache_delete( $name, 'options' );
		Brawnbase_Fresh_Option::forget_missing( $name );

		return 1 === $inserted;
	}

	/**
	 * The row's value, read past the object cache.
	 *
	 * @param string $name The option name.
	 */
	private static function read( string $name ): ?string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock must see the row as it is now, never a cached copy.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * How long ago, by this server's clock, a lock row was dated: negative
	 * for a row dated ahead of it. A date below zero, which no holder writes,
	 * counts as zero (long stale), so a corrupt row can never take the
	 * subtraction past an integer and fail every later try. Read with
	 * `explode()`, never `strtok()`, whose tokenizer is shared by the whole
	 * request and would cut short a caller's own loop (`/code-review high`,
	 * `112.7`'s fourteenth and fifteenth passes).
	 *
	 * @param string $held The row's value: its date, `|`, the holder's token.
	 */
	private static function age( string $held ): int {
		return time() - max( 0, (int) explode( '|', $held, 2 )[0] );
	}

	/**
	 * Deletes the row only while it still holds `$value`: a lock's own
	 * release and reclaim, and the check-in paying the debt it saw
	 * (`Brawnbase_Check_In`, `plans/phase_105.md` `105.9ci`), which
	 * `delete_option()` cannot do without losing one owed meanwhile.
	 *
	 * @param string $name  The option name.
	 * @param string $value The value seen.
	 */
	public static function delete( string $name, string $value ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-delete, which delete_option() cannot do; the cache entry is dropped below.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, $value ) );

		wp_cache_delete( $name, 'options' );
	}

	/**
	 * How long a holder keeps the lock before a later tick may reclaim it.
	 */
	private static function ttl_seconds(): int {
		/**
		 * Filters how long a backup or restore tick's lock holds before a later
		 * tick may take it over, in seconds. A longer TTL also lets a live
		 * holder's row be dated that far ahead of this server's clock; a
		 * shorter one never brings that under the default.
		 *
		 * @param int $seconds Default 600.
		 */
		return max( self::MIN_TTL_SECONDS, (int) apply_filters( 'brawnbase_tick_lock_ttl_seconds', self::DEFAULT_TTL_SECONDS ) );
	}
}
