<?php
/**
 * Streaming, resumable `$wpdb`-prefixed-table SQL dump for the full-site
 * archiver.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-scratch-tables.php';

/**
 * Writes a plain, portable `.sql` file covering every table sharing `$wpdb`'s
 * own prefix — `wp_options`, `wp_comments`, `wp_users`, taxonomy tables, and
 * every plugin-created table (`docs/adr/0022`'s stated scope) — chunked by
 * row count and resumable across WP-Cron ticks via the same `$deadline`
 * contract {@see Brawnbase_Archive_Walker::run_tick()} uses.
 *
 * **Deliberately NOT `mysqldump`.** Session `12.5b`'s own task list is
 * explicit about this: `mysqldump` is a shell binary most shared hosts
 * either do not expose to PHP at all, or block via `disable_functions`
 * (`exec`/`shell_exec`) — the same class of host constraint that already
 * rules out `WP_CLI` for anything the cloud does (`docs/adr/0007`). A pure-PHP
 * `$wpdb` reader is the only mechanism guaranteed to work on every host this
 * plugin ships to.
 *
 * **Column values are escaped with `esc_sql()`, not `$wpdb->prepare()`.**
 * `prepare()` is for building an EXECUTABLE query from untrusted input; this
 * class does the opposite — it re-serialises data that already came FROM the
 * database into a portable literal for a `.sql` FILE, and `prepare()`'s own
 * `%s` placeholder silently turns a PHP `null` into an empty string rather
 * than the SQL keyword `NULL`, which would corrupt every nullable column on
 * restore. `esc_sql()` escapes the raw value; this class supplies the quoting
 * and the `NULL` keyword itself, explicitly, per value.
 *
 * **Every raw `$wpdb` call here is deliberate, not an oversight WPCS should
 * flag.** This class exists specifically to read the whole database, table
 * structure included — there is no options/transient API for "give me this
 * table's `CREATE TABLE` statement" or "give me 500 rows of an arbitrary
 * table," and nothing here is cacheable (each query is issued once, ever,
 * for one row range of one table in one capture run).
 *
 * **Pagination is keyset-based on the table's own single-column primary key
 * when one exists** (`WHERE `pk` > :cursor ORDER BY `pk` LIMIT chunk`),
 * falling back to `LIMIT offset, chunk` only when a table has no primary key
 * or a composite one (`/code-review high` finding, session `12.5b`). Two
 * problems with plain `LIMIT offset, chunk` made this worth doing: (1) a
 * capture spans many WP-Cron ticks against a table the live site keeps
 * writing to (`docs/adr/0022` explicitly anticipates a multi-hour run), and
 * without a stable sort key, rows inserted/deleted between ticks can shift
 * which rows land at a given offset — silently skipping or duplicating rows;
 * (2) `LIMIT offset, chunk` forces MySQL to scan and discard `offset` rows on
 * every fetch, so per-chunk cost grows with how far into a large table the
 * dump has progressed. A keyset cursor fixes both: every fetch is anchored to
 * a real row rather than a shifting position, and costs the same regardless
 * of how much of the table is already dumped.
 */
final class Brawnbase_Database_Dumper {

	use Brawnbase_Archive_Log;

	/**
	 * Rows read (and written) per fetch. Bounds one iteration's memory
	 * footprint regardless of how large the underlying table is — filterable
	 * for a host with unusually wide rows (unbounded blob columns) that needs
	 * a smaller chunk to stay memory-safe.
	 */
	private const DEFAULT_CHUNK_SIZE = 500;

	/**
	 * Raw bytes read (and written as one `INSERT`) per fetch, whatever the row
	 * count. A row count alone does not bound memory: measured on MariaDB in
	 * `plans/phase_87.md` `87.2`, 200 postmeta rows of ~1 MB each (the size of
	 * a page builder's layout or its revisions) came back as ONE chunk and the
	 * dumper peaked at 1.6 GB, a fatal error in every WP-Cron tick at 512M and
	 * so a backup that could never finish. One megabyte also keeps every
	 * statement under the smallest `max_allowed_packet` a restore target is
	 * likely to run, as `mysqldump`'s own extended inserts do. A single row
	 * larger than this is still read alone.
	 */
	private const DEFAULT_CHUNK_BYTES = 1048576;

	/**
	 * The zlib default level: most of level 9's saving for a fraction of
	 * its CPU, on a shared host's WP-Cron tick.
	 */
	private const GZIP_LEVEL = 6;

	/**
	 * The longest home address the header records: with the lines before it,
	 * well inside the importer's 1,024-byte header window.
	 */
	private const HOME_URL_MAX_BYTES = 512;

	/**
	 * The dump is gzip (`plans/phase_87.md` `87.2b`, `wedge/database-artifact-format`):
	 * stored as `.sql.gz`, typed `application/gzip`, and counted against the
	 * customer's storage at a fraction of its SQL size. Each append is its own
	 * gzip member, which the format allows and every reader joins, so a chunk
	 * is written whole or not at all and the file can be cut back to the last
	 * committed member.
	 */
	private const DUMP_SUFFIX = '.sql.gz';

	/**
	 * How many times one failed read is tried before the dump gives up
	 * (`plans/phase_87.md` `87.2f`, the owner's ruling on
	 * `wedge/dump-read-failure`): the first try and two retries, one per
	 * WP-Cron tick, so a lock-wait timeout or a dropped connection gets two
	 * later ticks to clear before the backup is reported without its database.
	 */
	private const DEFAULT_READ_ATTEMPTS = 3;

	/**
	 * The reason sent when `SHOW TABLES` keeps failing. The cloud accepts
	 * only the codes it lists (`Modules\SiteBackup\Support\ArtifactFailureCode`).
	 */
	public const FAILURE_TABLE_LIST_UNREADABLE = 'table_list_unreadable';

	/**
	 * The reason sent when one table's rows keep failing to read.
	 */
	public const FAILURE_TABLE_ROWS_UNREADABLE = 'table_rows_unreadable';

	/**
	 * Advances the dump by as much work as fits before `$deadline`.
	 *
	 * A failed read ends the tick and is tried again on the next one, up to
	 * {@see self::read_attempts()} times. Past that the dump stops: its file
	 * is deleted, no state is returned, and `failure` says why, for the
	 * orchestrator to report. A table whose definition cannot be read is
	 * still skipped, so one corrupt table cannot block every backup.
	 *
	 * A finished dump returns `contents`: how many tables it wrote and how
	 * many rows of the comments table it carried (`plans/phase_105.md`
	 * `105.9g`), counted as they were written, never read back from the
	 * site afterwards. `null` for a dump resumed from a build that did not
	 * count, which the dashboard shows as not recorded rather than a guess.
	 *
	 * It returns `table_index` too (`plans/phase_105.md` `105.9i4`): the
	 * header member's length and, for each table, its name, its rows and
	 * the byte range of its members, recorded as they were written. The
	 * header and any choice of tables, concatenated, are a `.sql.gz` that
	 * imports alone, so the cloud can hand a person chosen tables without
	 * unpacking the dump. `null` for a dump resumed from a build that kept
	 * no index, whose database then downloads whole.
	 *
	 * @param string                    $site_backup_id The run this dump belongs to — only consulted when `$state` is `null`, to name the dump file.
	 * @param array<string, mixed>|null $state The dumper's saved state as read back from the run-state option, or `null` to start a fresh dump.
	 * @param float                     $deadline A `microtime( true )` value; stop and persist state once reached.
	 * @return array{done: bool, state: array<string, mixed>|null, failure: array{reason: string, table: string|null}|null, contents?: array{tables: int, comments: int}|null, table_index?: array{header_bytes: int, tables: list<array{name: string, rows: int, offset: int, length: int}>}|null}
	 */
	public static function run_tick( string $site_backup_id, ?array $state, float $deadline ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// A state this class cannot resume starts over (`is_resumable()`),
		// as does one whose file lost committed bytes.
		if ( null === $state || ! self::is_resumable( $state ) || ! self::cut_back( $state ) ) {
			// Only a state saved after a failed `SHOW TABLES` carries this,
			// and it is never resumable, so it always reaches this branch.
			$table_list_failures = is_array( $state ) && is_int( $state['table_list_failures'] ?? null ) ? $state['table_list_failures'] : 0;

			// An older build's plain SQL is a whole copy of the database.
			$legacy = Brawnbase_Archive_Local_Paths::legacy_database_dump_path( $site_backup_id );

			if ( file_exists( $legacy ) ) {
				wp_delete_file( $legacy );
			}

			$state = self::initial_state( $site_backup_id );

			if ( null === $state ) {
				// No table list means no dump: one written now would hold no
				// tables and still complete.
				++$table_list_failures;

				if ( $table_list_failures >= self::read_attempts() ) {
					self::log_archive_message( "SHOW TABLES failed {$table_list_failures} times; the database dump has stopped." );

					return self::stopped( $site_backup_id, self::FAILURE_TABLE_LIST_UNREADABLE, null );
				}

				self::log_archive_message( 'SHOW TABLES failed; the database dump will start again next tick.' );

				return array(
					'done'    => false,
					'state'   => array( 'table_list_failures' => $table_list_failures ),
					'failure' => null,
				);
			}
		}

		while ( microtime( true ) < $deadline ) {
			if ( null === $state['current_table'] ) {
				if ( array() === $state['tables_remaining'] ) {
					return array(
						'done'        => true,
						'state'       => null,
						'failure'     => null,
						'contents'    => self::contents( $state ),
						'table_index' => self::table_index( $state ),
					);
				}

				$table = array_shift( $state['tables_remaining'] );

				if ( ! self::valid_table_name( $table ) ) {
					// A table name `SHOW TABLES` itself returned but that
					// fails this defensive sanity check is treated as "skip,
					// never interpolate" rather than fatal — see
					// `valid_table_name()`'s own docblock.
					continue;
				}

				$table_offset = $state['dump_bytes'];
				$header_bytes = self::write_table_header( $state['dump_path'], $table );

				if ( null === $header_bytes ) {
					// SHOW CREATE TABLE failed for a table SHOW TABLES just
					// reported exists (a corrupt/crashed table, a permissions
					// edge case) — skip the WHOLE table rather than emit a
					// DROP TABLE with no matching CREATE TABLE, which would
					// make every subsequent INSERT for it fail on restore
					// against a table that was dropped and never recreated.
					self::log_archive_message( "SHOW CREATE TABLE failed for `{$table}`; skipped." );

					continue;
				}

				$state['dump_bytes']      += $header_bytes;
				$state['tables_dumped']    = isset( $state['tables_dumped'] ) ? $state['tables_dumped'] + 1 : null;
				$state['current_table']    = $table;
				$state['current_table_pk'] = self::single_column_primary_key( $table );
				$state['current_cursor']   = null;
				$state['current_columns']  = self::column_names( $table );
				$state['current_probe']    = self::chunk_size();

				// Where this table's members start, and its rows so far,
				// saved with `dump_bytes` so a replayed tick counts once
				// (`table_index()`). A dump an older build started keeps no
				// index, and never gains a partial one.
				if ( isset( $state['tables_indexed'] ) ) {
					$state['current_table_offset'] = $table_offset;
					$state['current_table_rows']   = 0;
				}
			}

			// A dump paused mid-table by a plugin build that saved no column
			// list (one older than the byte budget, or one that saved the
			// byte expression as SQL) reads it again rather than restart.
			if ( ! isset( $state['current_columns'] ) ) {
				$state['current_columns'] = self::column_names( $state['current_table'] );
			}

			$rows = self::fetch_chunk( $state['current_table'], $state['current_table_pk'], $state['current_cursor'], (int) ( $state['current_probe'] ?? self::chunk_size() ), $state['current_columns'] );

			if ( null === $rows ) {
				// The query itself failed (a lock-wait timeout, a dropped
				// connection). `get_results()` returns `array()` for a query
				// error as for a legitimate empty result, so `fetch_chunk()`
				// reads `$wpdb->last_error`: treating the two alike would
				// silently truncate this table's dump with no signal anywhere
				// that it happened. Nothing was appended, so the saved state
				// retries this same chunk on the next tick.
				$state['read_failures'] = (int) ( $state['read_failures'] ?? 0 ) + 1;

				if ( $state['read_failures'] >= self::read_attempts() ) {
					self::log_archive_message( "a row fetch failed {$state['read_failures']} times for `{$state['current_table']}`; the database dump has stopped." );

					return self::stopped( $site_backup_id, self::FAILURE_TABLE_ROWS_UNREADABLE, $state['current_table'] );
				}

				self::log_archive_message( "a row fetch failed for `{$state['current_table']}`; it will be tried again next tick." );

				return array(
					'done'    => false,
					'state'   => $state,
					'failure' => null,
				);
			}

			$state['read_failures'] = 0;

			if ( array() === $rows ) {
				$state = self::close_table_in_index( $state );

				$state['current_table'] = null;

				continue;
			}

			$state['dump_bytes'] += self::write_insert_statement( $state['dump_path'], $state['current_table'], $rows );

			if ( isset( $state['current_table_rows'] ) ) {
				$state['current_table_rows'] += count( $rows );
			}

			if ( $wpdb->comments === $state['current_table'] ) {
				$state['comment_rows'] = isset( $state['comment_rows'] ) ? $state['comment_rows'] + count( $rows ) : null;
			}

			$state['current_cursor'] = self::next_cursor( $rows, $state['current_table_pk'], $state['current_cursor'], count( $rows ) );

			// The next byte probe looks only twice as far as this chunk
			// reached. Measuring the full row chunk every time re-read each
			// large value up to 500 times: 200 rows of 1 MB took 104 s to dump.
			$state['current_probe'] = min( self::chunk_size(), 2 * count( $rows ) );
		}

		return array(
			'done'    => false,
			'state'   => $state,
			'failure' => null,
		);
	}

	/**
	 * What a finished dump holds (`run_tick()`'s `contents`), or `null` when
	 * this dump started under a build that did not count.
	 *
	 * Comments are `$wpdb->comments`' rows, one site's table: the archiver
	 * never runs on a multisite network (`Brawnbase_Multisite_Guard`), so
	 * there is no other site's comments table to count.
	 *
	 * @param array<string, mixed> $state The dumper's final state.
	 * @return array{tables: int, comments: int}|null
	 */
	private static function contents( array $state ): ?array {
		$tables   = $state['tables_dumped'] ?? null;
		$comments = $state['comment_rows'] ?? null;

		return is_int( $tables ) && is_int( $comments )
			? array(
				'tables'   => $tables,
				'comments' => $comments,
			)
			: null;
	}

	/**
	 * The finished dump's table index (`run_tick()`'s `table_index`), or
	 * `null` when this dump started under a build that kept none.
	 *
	 * Every byte after the header belongs to exactly one table, in the
	 * order written: a table whose definition could not be read wrote
	 * nothing, so the ranges tile the file, which the cloud checks
	 * (`Modules\SiteBackup\Support\DatabaseTableIndex`, another codebase,
	 * so named in prose).
	 *
	 * @param array<string, mixed> $state The dumper's final state.
	 * @return array{header_bytes: int, tables: list<array{name: string, rows: int, offset: int, length: int}>}|null
	 */
	private static function table_index( array $state ): ?array {
		$header = $state['header_bytes'] ?? null;
		$tables = $state['tables_indexed'] ?? null;

		return is_int( $header ) && is_array( $tables )
			? array(
				'header_bytes' => $header,
				'tables'       => array_values( $tables ),
			)
			: null;
	}

	/**
	 * Records the table just finished in the index, from where its members
	 * started to the dump's committed length now.
	 *
	 * @param array<string, mixed> $state The dumper's state, its current table just finished.
	 * @return array<string, mixed>
	 */
	private static function close_table_in_index( array $state ): array {
		if ( ! isset( $state['tables_indexed'], $state['current_table_offset'], $state['current_table_rows'] ) || ! is_array( $state['tables_indexed'] ) ) {
			return $state;
		}

		$state['tables_indexed'][] = array(
			'name'   => (string) $state['current_table'],
			'rows'   => (int) $state['current_table_rows'],
			'offset' => (int) $state['current_table_offset'],
			'length' => (int) $state['dump_bytes'] - (int) $state['current_table_offset'],
		);

		unset( $state['current_table_offset'], $state['current_table_rows'] );

		return $state;
	}

	/**
	 * The result of a dump that gave up: its partial file deleted, its state
	 * dropped, and the reason for the cloud.
	 *
	 * @param string      $site_backup_id The run this dump belongs to.
	 * @param string      $reason         One of the `FAILURE_*` codes.
	 * @param string|null $table          The table whose rows could not be read, already validated by {@see self::valid_table_name()}.
	 * @return array{done: false, state: null, failure: array{reason: string, table: string|null}}
	 */
	private static function stopped( string $site_backup_id, string $reason, ?string $table ): array {
		$dump_path = Brawnbase_Archive_Local_Paths::database_dump_path( $site_backup_id );

		if ( file_exists( $dump_path ) ) {
			wp_delete_file( $dump_path );
		}

		return array(
			'done'    => false,
			'state'   => null,
			'failure' => array(
				'reason' => $reason,
				'table'  => $table,
			),
		);
	}

	/**
	 * Fetches the next chunk of rows for one table, via keyset pagination
	 * when a single-column primary key is known, or `LIMIT offset, chunk`
	 * otherwise — at most `$chunk_size` rows, and no more than fit
	 * {@see self::DEFAULT_CHUNK_BYTES} (always at least one).
	 *
	 * @param string             $table      Already validated by {@see self::valid_table_name()}.
	 * @param string|null        $table_pk   Column name for keyset pagination, or `null` to use `LIMIT offset, chunk`.
	 * @param int|string|null    $cursor     The last-seen PK value (keyset mode) or row offset (fallback mode); `null` means from the start.
	 * @param int                $chunk_size The most rows to fetch (the byte probe's reach).
	 * @param array<int, string> $columns    {@see self::column_names()} for this table.
	 * @return list<array<array-key, mixed>>|null `null` signals a query error, distinct from a legitimately empty `array()`. Keys are column names; PHP turns a numeric one into an integer.
	 */
	private static function fetch_chunk( string $table, ?string $table_pk, $cursor, int $chunk_size, array $columns ): ?array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$rows_that_fit = self::rows_within_byte_budget( $table, $table_pk, $cursor, $chunk_size, $columns );

		if ( null === $rows_that_fit ) {
			return null;
		}

		if ( 0 === $rows_that_fit ) {
			return array();
		}

		// One literal statement per way of paging the table, every identifier
		// and value through prepare(): keyset after the cursor, keyset from
		// the start, or an offset for a table with no single-column key.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see this class's own docblock.
		if ( null === $table_pk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d, %d', $table, (int) ( $cursor ?? 0 ), $rows_that_fit ), ARRAY_A );
		} elseif ( null === $cursor ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i ASC LIMIT %d', $table, $table_pk, $rows_that_fit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d', $table, $table_pk, (string) $cursor, $table_pk, $rows_that_fit ), ARRAY_A );
		}
		// phpcs:enable

		return '' === $wpdb->last_error ? $rows : null;
	}

	/**
	 * How many of the next `$chunk_size` rows fit the byte budget, measured
	 * by the database (`LENGTH()` of every column) so no row is pulled into
	 * PHP to find out. The rows are the same ones {@see self::fetch_chunk()}
	 * then reads: the same range, in the same order.
	 *
	 * @param string             $table      Already validated by {@see self::valid_table_name()}.
	 * @param string|null        $table_pk   As {@see self::fetch_chunk()}.
	 * @param int|string|null    $cursor     As {@see self::fetch_chunk()}.
	 * @param int                $chunk_size The most rows to consider.
	 * @param array<int, string> $columns    {@see self::column_names()} for this table.
	 * @return int|null `null` when the query failed.
	 */
	private static function rows_within_byte_budget( string $table, ?string $table_pk, $cursor, int $chunk_size, array $columns ): ?int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// A table whose columns could not be read is not measured, which
		// leaves only the row-count bound in force.
		if ( array() === $columns ) {
			return $chunk_size;
		}

		// A row's raw size is the sum of every column's `LENGTH()`, a `NULL`
		// counting as zero. The same paging as fetch_chunk(), so the rows
		// measured are the rows read.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see this class's own docblock.
		if ( null === $table_pk ) {
			$lengths = $wpdb->get_col( 'SELECT ' . $wpdb->prepare( implode( ' + ', array_fill( 0, count( $columns ), 'COALESCE(LENGTH(%i), 0)' ) ), $columns ) . $wpdb->prepare( ' FROM %i LIMIT %d, %d', $table, (int) ( $cursor ?? 0 ), $chunk_size ) );
		} elseif ( null === $cursor ) {
			$lengths = $wpdb->get_col( 'SELECT ' . $wpdb->prepare( implode( ' + ', array_fill( 0, count( $columns ), 'COALESCE(LENGTH(%i), 0)' ) ), $columns ) . $wpdb->prepare( ' FROM %i ORDER BY %i ASC LIMIT %d', $table, $table_pk, $chunk_size ) );
		} else {
			$lengths = $wpdb->get_col( 'SELECT ' . $wpdb->prepare( implode( ' + ', array_fill( 0, count( $columns ), 'COALESCE(LENGTH(%i), 0)' ) ), $columns ) . $wpdb->prepare( ' FROM %i WHERE %i > %s ORDER BY %i ASC LIMIT %d', $table, $table_pk, (string) $cursor, $table_pk, $chunk_size ) );
		}
		// phpcs:enable

		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$budget = self::chunk_bytes();
		$bytes  = 0;
		$count  = 0;

		foreach ( $lengths as $length ) {
			$bytes += (int) $length;

			if ( $count > 0 && $bytes > $budget ) {
				break;
			}

			++$count;
		}

		return $count;
	}

	/**
	 * A table's column names, for measuring its rows' size, or an empty list
	 * when they cannot be read.
	 *
	 * @param string $table Already validated by {@see self::valid_table_name()}.
	 * @return list<string>
	 */
	private static function column_names( string $table ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see this class's own docblock; SHOW COLUMNS has no options/transient equivalent.
		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
	}

	/**
	 * The cursor to resume from after writing `$rows` — the last row's own
	 * PK value in keyset mode, or the advanced offset in fallback mode.
	 *
	 * @param list<array<string, mixed>> $rows            The chunk just fetched.
	 * @param string|null                $table_pk        Column name for keyset pagination, or `null` for offset mode.
	 * @param int|string|null            $previous_cursor The cursor this chunk was fetched with.
	 * @param int                        $rows_fetched    How many rows `$rows` contains.
	 * @return int|string|null
	 */
	private static function next_cursor( array $rows, ?string $table_pk, $previous_cursor, int $rows_fetched ) {
		if ( null !== $table_pk ) {
			$last_row = $rows[ count( $rows ) - 1 ];
			$cursor   = $last_row[ $table_pk ] ?? null;

			// The database returns a key column as a string.
			return is_string( $cursor ) || is_int( $cursor ) ? $cursor : $previous_cursor;
		}

		return (int) ( $previous_cursor ?? 0 ) + $rows_fetched;
	}

	/**
	 * Whether a saved state is a dump this class can resume: every key it
	 * saves, holding the type it saved. The run-state option is read back as
	 * stored, so a state an older build saved, a partial save or another
	 * plugin's write reaches here unchecked; any of those starts over rather
	 * than failing every tick. An older build's dump is plain SQL, which gzip
	 * members must not be appended to, and its state has no committed length.
	 *
	 * @param array<string, mixed> $state The saved state, as read back.
	 *
	 * @phpstan-assert-if-true array{tables_remaining: list<string>, current_table: string|null, current_table_pk: string|null, current_cursor: int|string|null, current_row_bytes?: string, current_columns?: list<string>, current_probe?: int, read_failures?: int, dump_path: string, dump_bytes: int, tables_dumped?: int|null, comment_rows?: int|null, header_bytes?: int, tables_indexed?: list<array{name: string, rows: int, offset: int, length: int}>, current_table_offset?: int, current_table_rows?: int} $state
	 */
	private static function is_resumable( array $state ): bool {
		$tables = $state['tables_remaining'] ?? null;
		$cursor = $state['current_cursor'] ?? null;

		return is_array( $tables ) && array_is_list( $tables ) && array_filter( $tables, 'is_string' ) === $tables
			&& array_key_exists( 'current_table', $state ) && ( null === $state['current_table'] || is_string( $state['current_table'] ) )
			&& array_key_exists( 'current_table_pk', $state ) && ( null === $state['current_table_pk'] || is_string( $state['current_table_pk'] ) )
			&& ( null === $cursor || is_int( $cursor ) || is_string( $cursor ) )
			&& ( ! isset( $state['current_row_bytes'] ) || is_string( $state['current_row_bytes'] ) )
			&& ( ! isset( $state['current_columns'] ) || ( is_array( $state['current_columns'] ) && array_is_list( $state['current_columns'] ) && array_filter( $state['current_columns'], 'is_string' ) === $state['current_columns'] ) )
			&& ( ! isset( $state['current_probe'] ) || is_int( $state['current_probe'] ) )
			&& ( ! isset( $state['read_failures'] ) || is_int( $state['read_failures'] ) )
			&& isset( $state['dump_path'], $state['dump_bytes'] ) && is_string( $state['dump_path'] ) && is_int( $state['dump_bytes'] )
			&& str_ends_with( $state['dump_path'], self::DUMP_SUFFIX )
			&& self::resumable_index( $state );
	}

	/**
	 * Whether a saved state's table index (`105.9i4`) is the shape this class
	 * saves and still tiles the dump so far, or absent (a dump an older build
	 * started, which keeps none). Tiling: each entry starts where the one
	 * before ended, the first at the header's end; mid-table, the open table
	 * starts where the last entry ended, at or before `dump_bytes`; between
	 * tables, the last entry ends at `dump_bytes`. A state that fails (an
	 * older build ran a tick in between, after a rollback, and wrote tables
	 * it never recorded) starts the dump over, as any other malformed key
	 * does, rather than sending the cloud ranges that do not fit the dump.
	 *
	 * @param array<string, mixed> $state The saved state, as read back.
	 */
	private static function resumable_index( array $state ): bool {
		if ( ! array_key_exists( 'tables_indexed', $state ) ) {
			return ! isset( $state['header_bytes'] ) && ! isset( $state['current_table_offset'] ) && ! isset( $state['current_table_rows'] );
		}

		$tables = $state['tables_indexed'];

		if ( ! is_array( $tables ) || ! array_is_list( $tables ) || ! is_int( $state['header_bytes'] ?? null ) ) {
			return false;
		}

		$end = $state['header_bytes'];

		foreach ( $tables as $table ) {
			$offset = is_array( $table ) ? ( $table['offset'] ?? null ) : null;

			if ( ! is_array( $table ) || ! is_string( $table['name'] ?? null ) || ! is_int( $table['rows'] ?? null ) || $offset !== $end || ! is_int( $table['length'] ?? null ) || $table['length'] < 1 ) {
				return false;
			}

			$end += $table['length'];
		}

		// Mid-table, both the start and the rows so far are kept, or neither.
		if ( isset( $state['current_table_offset'] ) !== isset( $state['current_table_rows'] ) ) {
			return false;
		}

		if ( ! isset( $state['current_table_offset'] ) ) {
			return $end === $state['dump_bytes'];
		}

		return $end === $state['current_table_offset'] && is_int( $state['current_table_rows'] ) && $state['current_table_offset'] <= $state['dump_bytes'];
	}

	/**
	 * Builds the initial dumper state: a fresh (truncated) dump file and the
	 * ordered list of every table sharing `$wpdb`'s own prefix.
	 *
	 * @param string $site_backup_id The run this dump belongs to.
	 * @return array{tables_remaining: list<string>, current_table: string|null, current_table_pk: string|null, current_cursor: int|string|null, dump_path: string, dump_bytes: int, tables_dumped: int, comment_rows: int, header_bytes: int, tables_indexed: list<array{name: string, rows: int, offset: int, length: int}>}|null Null when `SHOW TABLES` fails: `get_col()` returns `array()` for a query error, which would read as a site with no tables.
	 */
	private static function initial_state( string $site_backup_id ): ?array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$dump_path = Brawnbase_Archive_Local_Paths::database_dump_path( $site_backup_id );

		if ( file_exists( $dump_path ) ) {
			wp_delete_file( $dump_path );
		}

		Brawnbase_Archive_Local_Paths::ensure_root();

		$header_bytes = self::append(
			$dump_path,
			// The `-- Table prefix: X` line is read back by
			// `Brawnbase_Database_Importer` (added Phase 12 session 12.6) —
			// a host migration's target site almost never shares the
			// source's own `$wpdb->prefix`, so every table name this dump
			// writes (all of which are prefixed) needs a known source value
			// to translate FROM. Recorded here rather than derived from the
			// table names themselves on the read side, since a table
			// created by a plugin with NO prefix of its own would make that
			// derivation ambiguous.
			//
			// The `-- ABSPATH: X` line is read back the same way
			// (`plans/phase_87.md` `87.2k`): plugins store the site's own
			// folder in the database (WooCommerce's approved download
			// directories hold `file://` + it), so a host migration rewrites
			// it, as UpdraftPlus does from its own dump header. It comes after
			// the `SET` statements, so a long folder never pushes `SET NAMES`
			// out of the importer's header window; left out for a folder the
			// line could not hold.
			//
			// The `-- Home URL: X` line (`plans/phase_105.md` `105.10`, R1) is
			// the address this dump's site had: `home_url( '/' )` without its
			// trailing slash, as the cloud records it at the connection. A
			// host migration rewrites only from it, never from an address the
			// cloud names, so the cloud cannot pick what the rewrite replaces
			// (`Brawnbase_Database_Importer::recorded_home_url()`). Before the
			// `SET` statements, inside the importer's header window.
			"-- Brawnbase full-site database dump\n-- Generated: " . gmdate( 'c' ) . "\n-- Table prefix: " . $wpdb->prefix . "\n" . self::home_url_line() . "\nSET NAMES " . self::connection_charset() . ";\nSET FOREIGN_KEY_CHECKS=0;\n" . ( 1 === preg_match( '/[\r\n]/', ABSPATH ) ? '' : '-- ABSPATH: ' . ABSPATH . "\n" ) . "\n"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see this class's own docblock; `SHOW TABLES` has no options/transient equivalent and the result is only ever used once, to seed this one dump's own table queue.
		$tables = $wpdb->get_col(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' )
		);

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		// The restore's own scratch tables are never site data, and a stale
		// one holds a whole copy of a site's options (`plans/phase_87.md`
		// `87.2l`), so no backup carries them.
		$scratch = Brawnbase_Restore_Scratch_Tables::all();

		return array(
			'tables_remaining' => array_values( array_diff( array_map( 'strval', $tables ), $scratch ) ),
			'current_table'    => null,
			'current_table_pk' => null,
			'current_cursor'   => null,
			'dump_path'        => $dump_path,
			// The dump's committed length, kept as the walker keeps its own:
			// a tick that appended a chunk and died before its state was saved
			// would otherwise write that chunk twice, duplicating rows.
			'dump_bytes'       => $header_bytes,
			// What the finished dump holds, counted as it is written and
			// saved with the same state as `dump_bytes`, so a replayed tick
			// counts its chunk once (`contents()`).
			'tables_dumped'    => 0,
			'comment_rows'     => 0,
			// Where each table sits in the dump (`table_index()`): the header
			// is the first member, every table's members follow it in turn.
			'header_bytes'     => $header_bytes,
			'tables_indexed'   => array(),
		);
	}

	/**
	 * The dump header's `-- Home URL: X` line, newline included, or an empty
	 * string for an address the line could not hold (a line break, or one
	 * too long for the importer's header window): a migration from that dump
	 * is then refused, never rewritten from a guess.
	 */
	private static function home_url_line(): string {
		$home = untrailingslashit( home_url( '/' ) );

		if ( 1 === preg_match( '/[\r\n]/', $home ) || strlen( $home ) > self::HOME_URL_MAX_BYTES ) {
			return '';
		}

		return '-- Home URL: ' . $home . "\n";
	}

	/**
	 * The character set this dump's rows were read in: the connection's own,
	 * `wpdb`'s choice at connect time.
	 *
	 * The header said `utf8mb4` whatever it was (`/code-review high` on
	 * `87.2l`). On a site whose `DB_CHARSET` is `latin1`, WordPress reads the
	 * rows as latin1 bytes, so replaying them over a utf8mb4 connection
	 * turned every accented character to mojibake or `?`.
	 * `Brawnbase_Database_Importer` applies this on every tick.
	 */
	private static function connection_charset(): string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$charset = (string) $wpdb->charset;

		return 1 === preg_match( '/^[a-z0-9_]+$/i', $charset ) ? $charset : 'utf8mb4';
	}

	/**
	 * Cuts the dump back to its committed length, dropping whatever a tick
	 * that died before saving its state appended.
	 *
	 * @param array<string, mixed> $state The dumper's saved state.
	 * @return bool False when the file is shorter than its committed length, or lost: the dump must start over.
	 */
	private static function cut_back( array $state ): bool {
		$path      = (string) $state['dump_path'];
		$committed = (int) ( $state['dump_bytes'] ?? -1 );

		clearstatcache( true, $path );
		$size = file_exists( $path ) ? (int) filesize( $path ) : -1;

		if ( $committed < 0 || $size < $committed ) {
			return false;
		}

		if ( $size === $committed ) {
			return true;
		}

		$handle = fopen( $path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- this run's own local scratch file.
		$cut    = false !== $handle && ftruncate( $handle, $committed );

		if ( false !== $handle ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $cut;
	}

	/**
	 * `SHOW TABLES` output is not untrusted network input, but a plugin
	 * author is free to `dbDelta()` a table name outside the ordinary
	 * `[A-Za-z0-9_]` shape — this refuses to ever interpolate anything this
	 * check would not allow, rather than trusting the source.
	 *
	 * @param string|null $table A table name from the dumper's own queue.
	 */
	private static function valid_table_name( ?string $table ): bool {
		return null !== $table && 1 === preg_match( '/^[A-Za-z0-9_]+$/', $table );
	}

	/**
	 * The table's own single-column primary key, or `null` when it has no
	 * primary key or a composite one — the fallback-to-offset-pagination
	 * signal `fetch_chunk()`/`next_cursor()` both key off.
	 *
	 * @param string $table Already validated by {@see self::valid_table_name()}.
	 */
	private static function single_column_primary_key( string $table ): ?string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see this class's own docblock; SHOW KEYS has no options/transient equivalent.
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), 4 );

		return ( 1 === count( $columns ) && is_string( $columns[0] ) ) ? $columns[0] : null;
	}

	/**
	 * Writes one table's `DROP TABLE IF EXISTS` + `CREATE TABLE` pair to the
	 * dump — read once per table, before any of its rows.
	 *
	 * @param string $dump_path The local scratch file this run writes to.
	 * @param string $table     Already validated by {@see self::valid_table_name()}.
	 * @return int|null The bytes appended, or `null` when `SHOW CREATE TABLE` returned no statement (nothing was written).
	 */
	private static function write_table_header( string $dump_path, string $table ): ?int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- see this class's own docblock; `SHOW CREATE TABLE` only READS the schema (the "SchemaChange" flag is a false positive WPCS cannot distinguish from an actual DDL statement here) and has no options/transient equivalent.
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
		$ddl    = is_array( $create ) && isset( $create[1] ) ? (string) $create[1] : '';

		if ( '' === $ddl ) {
			return null;
		}

		$sql  = "\n-- Table: {$table}\n";
		$sql .= "DROP TABLE IF EXISTS `{$table}`;\n";
		$sql .= $ddl . ";\n\n";

		return self::append( $dump_path, $sql );
	}

	/**
	 * Writes one multi-row `INSERT` statement for a fetched chunk.
	 *
	 * @param string                     $dump_path The local scratch file this run writes to.
	 * @param string                     $table     Already validated by {@see self::valid_table_name()}.
	 * @param list<array<string, mixed>> $rows      One chunk of `$wpdb->get_results( …, ARRAY_A )`.
	 * @return int The bytes appended.
	 */
	private static function write_insert_statement( string $dump_path, string $table, array $rows ): int {
		$columns      = array_keys( $rows[0] );
		$column_list  = implode( ', ', array_map( static fn ( string $column ): string => '`' . $column . '`', $columns ) );
		$value_tuples = array();

		foreach ( $rows as $row ) {
			$values = array();

			foreach ( $columns as $column ) {
				$value = $row[ $column ] ?? null;

				$values[] = null === $value ? 'NULL' : "'" . self::escape_value( (string) $value ) . "'";
			}

			$value_tuples[] = '(' . implode( ', ', $values ) . ')';
		}

		$sql = "INSERT INTO `{$table}` ({$column_list}) VALUES\n" . implode( ",\n", $value_tuples ) . ";\n";

		return self::append( $dump_path, $sql );
	}

	/**
	 * `esc_sql()` with WordPress's placeholder escape undone.
	 *
	 * Since WordPress 4.8.3 `esc_sql()` replaces every `%` with a `{64 hex}`
	 * token that is random per request, and only that request's
	 * `$wpdb->query()` swaps it back. This dump is replayed by a LATER request
	 * (a restore, often on another host), which cannot know the token. Measured
	 * on MariaDB in `plans/phase_87.md` `87.2`: every `%` in a restored
	 * database came back as the token, `permalink_structure` included, so
	 * every restore broke the site's permalinks.
	 *
	 * Public because `Brawnbase_Database_Importer`'s URL rewrite writes a
	 * value back into a dump statement, and it must escape it exactly as this
	 * class does: one copy, so the two cannot drift apart.
	 *
	 * @param string $value A raw column value.
	 */
	public static function escape_value( string $value ): string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		return $wpdb->remove_placeholder_escape( esc_sql( $value ) );
	}

	/**
	 * Appends SQL text to this run's own local scratch dump file, as one gzip
	 * member ({@see self::DUMP_SUFFIX}).
	 *
	 * @param string $path The dump file to append to.
	 * @param string $sql  The SQL text to append.
	 * @return int The bytes appended, which the caller adds to the committed length.
	 *
	 * @throws RuntimeException If the member was not written whole (a full disk): a torn member would be committed.
	 */
	private static function append( string $path, string $sql ): int {
		$member = gzencode( $sql, self::GZIP_LEVEL );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- this run's own local scratch file, not WP_Filesystem-managed content.
		if ( false === $member || strlen( $member ) !== file_put_contents( $path, $member, FILE_APPEND | LOCK_EX ) ) {
			throw new RuntimeException( esc_html( 'Brawnbase: unable to append to the database dump.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a PHP exception message is never rendered as HTML.
		}

		return strlen( $member );
	}

	/**
	 * Filterable bytes-per-fetch, floored at 1 (which reads one row at a time).
	 */
	private static function chunk_bytes(): int {
		/**
		 * Filters how many raw bytes of rows are read (and written as one
		 * `INSERT`) per fetch.
		 *
		 * @param int $chunk_bytes Default 1048576 (1 MB).
		 */
		return max( 1, (int) apply_filters( 'brawnbase_archive_db_dump_chunk_bytes', self::DEFAULT_CHUNK_BYTES ) );
	}

	/**
	 * Filterable tries per failed read, floored at 1 (which gives up on the
	 * first failure).
	 */
	private static function read_attempts(): int {
		/**
		 * Filters how many times one failed database read (the table list, or
		 * a chunk of one table's rows) is tried, one try per WP-Cron tick,
		 * before the backup is reported without its database.
		 *
		 * @param int $attempts Default 3.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_database_dump_read_attempts', self::DEFAULT_READ_ATTEMPTS ) );
	}

	/**
	 * Filterable rows-per-fetch, floored at 1.
	 */
	private static function chunk_size(): int {
		/**
		 * Filters how many database rows are read (and written) per fetch.
		 *
		 * @param int $chunk_size Default 500.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_archive_db_dump_chunk_size', self::DEFAULT_CHUNK_SIZE ) );
	}
}
