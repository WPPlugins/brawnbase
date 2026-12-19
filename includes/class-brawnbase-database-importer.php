<?php
/**
 * Streaming, resumable import of a full-site database dump, with optional
 * length-aware URL rewriting for host migration.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-scratch-tables.php';
require_once __DIR__ . '/class-brawnbase-restore-activity-keeper.php';
require_once __DIR__ . '/class-brawnbase-restore-staged-tables.php';

/**
 * Reads back exactly the format {@see Brawnbase_Database_Dumper} writes —
 * this is NOT a general SQL parser, it is the reader half of a format this
 * plugin fully controls on both ends, which is what makes hand-rolling a
 * parser for it the right call rather than a risk.
 *
 * ## Statement boundaries are QUOTE-AWARE, and that is the whole reason this class exists rather than a plain `explode( ';', ... )`
 *
 * A dumped `INSERT` statement's string literals are `esc_sql()`-escaped and
 * single-quoted, and MAY themselves contain a literal `;` byte (an ordinary
 * one inside a post's content, or one inside a `s:<len>:"...";` serialized
 * value). Splitting on every `;` byte would cut a statement in half mid-value
 * — {@see self::find_next_unquoted()} is the shared primitive that walks
 * quote state (respecting `esc_sql()`'s own backslash-escaping) so a `;`
 * inside a quoted string is never treated as a statement terminator.
 *
 * ## Where the length-aware rewrite actually happens
 *
 * NEVER applied to a whole raw SQL statement — that would search/replace
 * inside `esc_sql()`'s own escaping and inside a serialized value's length
 * prefix simultaneously, corrupting both. {@see self::rewrite_insert_statement()}
 * parses each `INSERT`'s value tuples back into their DECODED (un-escaped)
 * form first, hands each STRING value to
 * {@see Brawnbase_Serialized_Value_Rewriter::rewrite()} — the length-aware
 * parser that is genuinely correct for embedded serialized data — and only
 * then re-escapes the result with `esc_sql()` before rebuilding the
 * statement. Matches every table's data uniformly, matching All-in-One WP
 * Migration's own precedent (`docs/research/wp-ecosystem-teardown.md` §3):
 * a URL can appear as a plain option value or nested inside a page builder's
 * serialized layout, and this class does not try to guess which columns
 * might contain one.
 *
 * ## The safe-fallback contract this class keeps
 *
 * A statement whose value tuples this class cannot confidently parse is
 * executed UNMODIFIED, never partially rewritten — see
 * {@see self::rewrite_insert_statement()}'s own docblock. The cost is a
 * logged, visible data-fidelity gap (one row's old URL was not migrated);
 * the alternative — guessing at a malformed rewrite — risks silently wrong
 * data or a SQL syntax error, which is strictly worse.
 *
 * ## Table-prefix translation, added after `/code-review high`
 *
 * A host migration's target site almost never shares the source's own
 * `$wpdb->prefix`. {@see self::rewrite_table_prefix()} rewrites the table
 * identifier at each of the three structural positions it can appear
 * (`DROP TABLE IF EXISTS`, `CREATE TABLE`, `INSERT INTO`), reading the
 * dump's own recorded source prefix via {@see self::extract_source_prefix()}.
 * This reuses the SAME `$rewrite_from`/`$rewrite_to` non-empty-strings gate
 * as the URL rewrite above — a host migration is a host migration, and
 * there is no scenario this class knows of where one rewrite should run
 * without the other.
 *
 * ## The site's own folder, added by `plans/phase_87.md` `87.2k`
 *
 * Plugins store the site's absolute folder in the database: WooCommerce
 * 11.2.1 approves `file://` + `ABSPATH` + `wp-content/uploads/woocommerce_uploads/`
 * as a download directory on every store, measured. A restore onto a host
 * whose folder differs would leave every such value pointing at a folder
 * the new host does not have. The dumper records `ABSPATH` in the dump's
 * header; on a host migration, when it differs from this site's,
 * {@see self::folder_rewrite()} adds it to the values
 * {@see self::rewrite_insert_statement()} rewrites. UpdraftPlus 2.26.5.26
 * does the same from its own header (`restorer.php`,
 * `updraftplus_restored_db_table()`).
 *
 * Gated on a host migration like the URL and prefix rewrite, which
 * UpdraftPlus's is not, deliberately (`87.2k` review): on a host that
 * deploys through a symlinked release folder, the backup's tick and the
 * restore's can spell the same folder differently (`current/` and
 * `releases/123/`), and rewriting one into the other in place would pin
 * every stored path to a release folder a later deploy deletes. A
 * same-domain move to a new host is therefore not rewritten.
 *
 * ## Comment-line handling, added after `/code-review high`
 *
 * {@see self::strip_leading_comment_lines()} — NOT a whole-blob
 * `str_starts_with( $sql, '--' )` check. `Brawnbase_Database_Dumper`'s own
 * format sometimes places a `-- comment` line immediately before a real
 * statement with no `;` separating them, which the quote-aware scanner
 * above then reads as ONE statement whose raw text starts with `--` — a
 * whole-blob check silently discarded the real statement along with the
 * comment. Confirmed live: every `DROP TABLE IF EXISTS` (and this dump's
 * own leading `SET NAMES`/`SET FOREIGN_KEY_CHECKS`) never executed on any
 * restore before this fix.
 */
final class Brawnbase_Database_Importer {

	use Brawnbase_Archive_Log;


	/**
	 * How large a read window one lookahead may grow to before this class
	 * gives up trying to find a complete statement and executes what it has
	 * as a last resort — a real ceiling only for a pathological single
	 * statement (`Brawnbase_Database_Dumper`'s own chunking bounds ordinary
	 * ones to ~500 rows), not a limit reached in ordinary operation.
	 */
	private const MAX_READ_WINDOW_BYTES = 64 * 1024 * 1024;

	/**
	 * MySQL's and MariaDB's limit on an identifier, a constraint's name
	 * included.
	 */
	private const MAX_IDENTIFIER_LENGTH = 64;

	private const INITIAL_READ_WINDOW_BYTES = 4 * 1024 * 1024;

	/**
	 * How many bytes of the dump's own header {@see self::extract_source_prefix()}
	 * reads looking for the `-- Table prefix: X` marker
	 * {@see Brawnbase_Database_Dumper::initial_state()} writes. Comfortably
	 * larger than the header's three short comment lines and two `SET`
	 * statements. The `-- ABSPATH: X` line after them (`87.2k`) is as long
	 * as the site's folder, so it may run past this window; it is then not
	 * read ({@see self::extract_source_abspath()}), never read cut short.
	 */
	private const HEADER_READ_BYTES = 1024;

	/**
	 * Attempts per statement: the original, then one retry for each refused
	 * collation name it carries (a table's own and its columns').
	 */
	private const MAX_COLLATION_RETRIES = 4;

	/**
	 * The two bytes every gzip member begins with (RFC 1952 §2.3.1).
	 */
	private const GZIP_MAGIC = "\x1f\x8b";

	/**
	 * Added to a gzip dump's path for its expanded copy. The restore's purge
	 * removes every file the download's name begins.
	 */
	private const EXPANDED_SUFFIX = '.expanded.sql';

	/**
	 * Compressed bytes fed to `inflate_add()` at a time: bounds memory whatever
	 * the dump's size. Deflate expands at most about 1032 to 1, so one read
	 * inflates to about 8 MB at most (`113.6`'s review: 1 MB read could
	 * inflate to about 1 GB in one call). As `Brawnbase_Restore_Zip_Entry::READ_CHUNK_BYTES`.
	 */
	private const EXPAND_CHUNK_BYTES = 8192;

	/**
	 * Advances the import by as much work as fits before `$deadline`.
	 *
	 * @param string                    $dump_path    The already-downloaded, checksum-verified database dump.
	 * @param array<string, mixed>|null $state        The importer's saved state, or `null` to start from the beginning. `read_path` is the plain SQL read (the dump itself, or its expanded copy); `expanding` is the cursor while a gzip dump is still being expanded; `keeper` is `Brawnbase_Restore_Activity_Keeper::prepare()`'s.
	 * @param float                     $deadline     A `microtime( true )` value.
	 * @param string|null               $rewrite_from The old site URL to rewrite, or `null` for a restore IN PLACE (no rewrite).
	 * @param string|null               $rewrite_to   The new site URL. Rewriting (URL AND table-prefix) only
	 *                                                activates when BOTH `$rewrite_from` and `$rewrite_to` are
	 *                                                non-empty strings — see this method's own body for why a
	 *                                                lone non-empty `$rewrite_from` with an empty `$rewrite_to`
	 *                                                must never be treated as a rewrite to an empty string.
	 * @param array<string, mixed>|null $keep_plan    `Brawnbase_Restore_Activity_Keeper::plan()`, or null for an import that neither keeps rows nor carries counters forward (a caller from before `87.2o`).
	 * @return array{done: bool, state: array<string, mixed>|null, failed_statements?: int, error?: string, reason?: string, table?: string, report?: array<string, mixed>, staged?: list<string>} The dump is imported into staged tables only (`Brawnbase_Restore_Staged_Tables`, `plans/phase_112.md` `112.5c`); the live site changes at the switch. `failed_statements`, once done, counts the kept rows the merge could not put back: staged data a caller must not switch in. `error` means nothing is staged and the site is unchanged: `unreadable_dump`, a gzip dump that will not expand; `keep_refused`, a restore that keeps members that could not, with `reason` (`prefix` or `keep_failed`); or `not_staged`, with `reason` (`table_name`, `constraint_name` or `statement`) and the `table`. `report`, once done with a plan, is what the restore kept, set aside and held back (`docs/adr/0098` d6). `staged`, once done, names the staged tables this import made: the only ones its switch may move.
	 */
	public static function run_tick( string $dump_path, ?array $state, float $deadline, ?string $rewrite_from, ?string $rewrite_to, ?array $keep_plan = null ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- best-effort only; a single INSERT statement can genuinely take longer than a shared host's default limit.
		}

		if ( null === $state ) {
			// `112.5c`: what an earlier run staged and never switched in.
			Brawnbase_Restore_Staged_Tables::drop_staged();

			$state = self::initial_state( $dump_path );
		}

		// A gzip dump is expanded first, a few members per tick, then imported.
		if ( isset( $state['expanding'], $state['read_path'] ) ) {
			$expanded = self::expand_until( $dump_path, $state['read_path'], $state['expanding'], $deadline );

			if ( null === $expanded ) {
				self::log_archive_message( "database import: unable to decompress {$dump_path}." );

				return array(
					'done'  => true,
					'state' => null,
					'error' => 'unreadable_dump',
				);
			}

			if ( ! $expanded['done'] ) {
				$state['expanding'] = $expanded['cursor'];

				return array(
					'done'  => false,
					'state' => $state,
				);
			}

			unset( $state['expanding'] );
		}

		// Statements are read by byte offset, which a gzip stream cannot seek
		// cheaply, so a compressed dump is read from its expanded copy.
		$dump_path = $state['read_path'] ?? $dump_path;

		// `docs/adr/0098` d5.1: the live rows to keep, and every counter, are
		// recorded before the dump's first statement, in a tick of its own,
		// so the state saved after it is what every later tick starts from.
		// Until then nothing on the site has changed, so a tick that dies
		// here is simply run again.
		if ( null !== $keep_plan && ! isset( $state['keeper'] ) && 0 === $state['byte_offset'] ) {
			$state['keeper'] = Brawnbase_Restore_Activity_Keeper::prepare( self::keep_plan( $keep_plan ), self::extract_source_prefix( $dump_path ) );

			// The keeper could not keep what the owner chose (a copy refused,
			// or a dump under another prefix). Nothing in the database has
			// changed, so it stays so: restoring it anyway would lose the
			// members the owner chose to keep.
			if ( is_string( $state['keeper']['abort'] ?? null ) ) {
				Brawnbase_Restore_Scratch_Tables::drop();

				return array(
					'done'   => true,
					'state'  => null,
					'error'  => 'keep_refused',
					'reason' => $state['keeper']['abort'],
				);
			}

			return array(
				'done'  => false,
				'state' => $state,
			);
		}

		$total_size = filesize( $dump_path );

		if ( false === $total_size ) {
			self::log_archive_message( "database import: unable to read dump size for {$dump_path}." );

			return array(
				'done'  => false,
				'state' => $state,
			);
		}

		// Deliberately requires BOTH to be non-empty, not just `$rewrite_from`.
		// A caller that resolved a host migration's target URL as `''` (an
		// unset site URL coerced by `(string)`) must never fall through to a
		// database-wide "replace every occurrence of the old URL with an
		// empty string" — the corrupting failure mode `/code-review high`
		// found on this exact path. `FullSiteRestoreAccessResolver` now
		// refuses that case outright before it ever reaches this class, but
		// this guard stands as its own independent line of defense.
		$rewriting_active = null !== $rewrite_from && '' !== $rewrite_from && null !== $rewrite_to && '' !== $rewrite_to;
		$source_prefix    = $rewriting_active ? self::extract_source_prefix( $dump_path ) : null;

		if ( $rewriting_active && null === $source_prefix ) {
			self::log_archive_message( 'database import: host migration is active but the dump has no recorded source table prefix; table identifiers will not be translated.' );
		}

		$replacements = array();

		if ( $rewriting_active ) {
			$replacements = array( array( (string) $rewrite_from, (string) $rewrite_to ) );
			$folder       = self::folder_rewrite( self::extract_source_abspath( $dump_path ), ABSPATH );

			if ( null !== $folder ) {
				$replacements[] = $folder;
			}

			$replacements = self::with_json_escaped( $replacements );
		}

		// The dump's own header sets these, but a session setting lasts one
		// connection and every tick after the first runs in a new request
		// (`plans/phase_87.md` `87.2l`). Without them a later tick could not
		// drop or create a table another table's foreign key names: Tutor LMS
		// references `users` and `posts`, so an in-place restore failed.
		$session = self::begin_session( $dump_path );

		try {
			// At least one statement per tick, so a tick handed an already-spent
			// budget still makes progress; and a `DROP TABLE` is never the last
			// statement of a tick, so no table is ever missing between ticks.
			$hold_tick_open = true;

			// Read once per tick, at its first CREATE: every name a staged
			// table's constraint may not take.
			$constraints_in_use = null;

			while ( $state['byte_offset'] < $total_size && ( $hold_tick_open || microtime( true ) < $deadline ) ) {
				$hold_tick_open = false;

				$statement = self::read_next_statement( $dump_path, $state['byte_offset'], $total_size );

				if ( 'eof' === $statement['status'] ) {
					// Genuinely nothing left but trailing whitespace/comments —
					// the whole dump has been consumed. Forcing byte_offset to
					// total_size here is what makes the `done` check below fire;
					// without it, a dump whose last byte is not a `;` (an
					// ordinary trailing newline) would leave this tick reporting
					// `done: false` forever, with nothing left that could ever
					// advance it — a real bug this exact case caught.
					$state['byte_offset'] = $total_size;

					break;
				}

				if ( 'window_exceeded' === $statement['status'] ) {
					// A genuine hard stop — see read_next_statement()'s own
					// docblock. Deliberately does NOT force byte_offset forward:
					// this dump is not fully imported, and this class must never
					// report `done` for one that is not.
					break;
				}

				// `strip_leading_comment_lines()`, not a whole-blob `str_starts_with(
				// $sql, '--' )` check — the dumper's own format never places a `;`
				// between a `-- Table: X` comment and the very next real statement
				// (`Brawnbase_Database_Dumper::write_table_header()`), so the
				// quote-aware scanner above returns ONE "statement" containing
				// both the comment AND the real SQL glued together. A whole-blob
				// check discarded the entire thing — silently skipping every
				// `DROP TABLE IF EXISTS` (and this dump's own leading `SET
				// NAMES`/`SET FOREIGN_KEY_CHECKS`) on every restore, confirmed by
				// `/code-review high` executing the shipped code directly.
				$sql = self::strip_leading_comment_lines( trim( $statement['sql'] ) );

				if ( '' !== $sql ) {
					if ( $rewriting_active && null !== $source_prefix && '' !== $source_prefix ) {
						$sql = self::rewrite_table_prefix( $sql, $source_prefix, $wpdb->prefix );
					}

					if ( array() !== $replacements && self::opens_with( $sql, 'INSERT INTO' ) ) {
						$rewritten = self::rewrite_insert_statement( $sql, $replacements );
						$sql       = $rewritten ?? $sql;

						if ( null === $rewritten ) {
							self::log_archive_message( 'database import: could not safely rewrite one INSERT statement; executed it unmodified.' );
						}
					}

					$target = self::statement_table( $sql );

					// The restore's own scratch tables hold the live rows a
					// restore that keeps members puts back. No backup holds one
					// (the dumper leaves them out), so a dump that names one was
					// not written by this plugin, and running it could drop the
					// kept rows (`plans/phase_87.md` `87.2o`, security review).
					// Found by name anywhere in the statement, not only where
					// the dumper writes a table's name: a TRUNCATE, an ALTER or
					// an unquoted name would get past `statement_table()`.
					$scratch = self::statement_names( $sql, Brawnbase_Restore_Scratch_Tables::all() );

					if ( null !== $scratch || ( null !== $target && Brawnbase_Restore_Staged_Tables::is_restore_table( $target ) ) ) {
						$named = $scratch ?? $target;
						self::log_archive_message( "database import: skipped a statement for the restore's own table {$named}, which no backup holds." );
						$state['byte_offset'] = $statement['next_offset'];

						continue;
					}

					// `plans/phase_112.md` `112.5c`: the dump writes only its
					// staged tables, so the live site is unchanged until the
					// switch. Beside the two settings the dumper's header sets,
					// a statement that names no table of its own could reach a
					// live one, and the dumper writes none. Each setting is
					// matched whole (`plans/phase_105.md` `105.10`, the
					// security pass): one `SET` can assign several variables,
					// a server-wide one among them.
					if ( null === $target && ! self::is_dump_session_setting( $sql ) ) {
						self::log_archive_message( 'database import: skipped a statement this plugin\'s dumper never writes.' );
						$state['byte_offset'] = $statement['next_offset'];

						continue;
					}

					// The dumper reads only this site's own tables
					// (`SHOW TABLES LIKE '{prefix}%'`), and the import has
					// already moved the dump's prefix to this site's. A table
					// under any other name belongs to something else sharing
					// the database, which a restore never stages or replaces.
					// Letters regardless of case: a server that folds table
					// names to lower case lists `WP_`'s tables as `wp_`. A
					// dump under another prefix never gets here in place
					// (`Brawnbase_Restore_Orchestrator`'s download step).
					if ( null !== $target && 0 !== strncasecmp( $target, $wpdb->prefix, strlen( $wpdb->prefix ) ) ) {
						self::log_archive_message( "database import: skipped a statement for {$target}, which is not one of this site's tables." );
						$state['byte_offset'] = $statement['next_offset'];

						continue;
					}

					// A table kept whole stays as the live site has it (d2).
					if ( null !== $target && is_array( $state['keeper'] ?? null ) && Brawnbase_Restore_Activity_Keeper::skips( $state['keeper'], $target ) ) {
						$state['byte_offset'] = $statement['next_offset'];

						continue;
					}

					if ( null !== $target ) {
						$staged = Brawnbase_Restore_Staged_Tables::staged( $target );

						if ( null === $staged ) {
							return self::refused( 'table_name', $target );
						}

						$sql = self::rename_statement_table( $sql, $target, $staged );

						if ( self::opens_with( $sql, 'CREATE TABLE' ) ) {
							$constraints_in_use = $constraints_in_use ?? Brawnbase_Restore_Staged_Tables::constraint_names_in_use();
							$staged_create      = Brawnbase_Restore_Staged_Tables::stage_create( $sql, $constraints_in_use );

							if ( null === $staged_create ) {
								return self::refused( 'constraint_name', $target );
							}

							$sql = $staged_create;
						}
					}

					// The staged table this statement writes.
					$writes = null === $target ? null : self::statement_table( $sql );

					// The dumper reads each table in id order while the site
					// runs, so a row deleted and added again meanwhile (a
					// transient set again) is in the dump twice, the later copy
					// under a higher id. A unique key refused the second, and
					// with it every row in its statement. Into a table this
					// import made, the only rows a REPLACE can meet are the
					// dump's own: the later copy, as the site had it last,
					// wins. Into any other (its DROP or CREATE refused, so its
					// live rows remain), an INSERT stays an INSERT and a clash
					// is still counted. Foreign keys are off for the import, so
					// it cascades nothing (`plans/phase_87.md` `87.2o`,
					// measured on MySQL 8.4).
					if ( null !== $writes && isset( $state['recreated'][ $writes ] ) && self::opens_with( $sql, 'INSERT INTO' ) ) {
						$sql = 'REPLACE INTO' . substr( $sql, strlen( 'INSERT INTO' ) );
					}

					// `112.5c`: a statement the database refuses stops the
					// import. Only staged tables were written, so they are
					// dropped and the site stays as it was, with the reason.
					if ( ! self::execute( $sql ) ) {
						return self::refused( 'statement', (string) $target );
					}

					if ( null !== $writes && self::opens_with( $sql, 'CREATE TABLE' ) ) {
						$state['recreated'][ $writes ] = true;
					}

					$hold_tick_open = self::opens_with( $sql, 'DROP TABLE' );
				}

				$state['byte_offset'] = $statement['next_offset'];
			}

			if ( $state['byte_offset'] >= $total_size ) {
				// Once: the merge below may take several ticks, each arriving here.
				if ( empty( $state['imported'] ) ) {
					// In the staged tables, by name: a staged table the dump did
					// not make fails the query rather than reach the live one.
					$staged_options  = Brawnbase_Restore_Staged_Tables::staged( $wpdb->options );
					$staged_usermeta = Brawnbase_Restore_Staged_Tables::staged( $wpdb->usermeta );

					if ( $rewriting_active && null !== $source_prefix && '' !== $source_prefix && $source_prefix !== $wpdb->prefix && null !== $staged_options && null !== $staged_usermeta ) {
						self::rename_prefixed_keys( $source_prefix, $wpdb->prefix, $staged_options, $staged_usermeta );
					}

					$state['imported'] = true;
				}

				$report = null;

				// `docs/adr/0098` d5.3–d5.5: the kept rows go back, step by step,
				// with foreign-key checks still off for this session, into the
				// staged tables while the site runs (`112.5c`, the owner's
				// ruling).
				if ( is_array( $state['keeper'] ?? null ) ) {
					$keeper          = $state['keeper'];
					$merged          = Brawnbase_Restore_Staged_Tables::against_staged(
						static function () use ( $keeper, $deadline ): array {
							return Brawnbase_Restore_Activity_Keeper::merge( $keeper, $deadline );
						}
					);
					$state['keeper'] = $merged['prepared'];

					if ( ! $merged['done'] ) {
						return array(
							'done'  => false,
							'state' => $state,
						);
					}

					$state['failed_statements'] = ( $state['failed_statements'] ?? 0 ) + (int) ( $state['keeper']['failed'] ?? 0 );
					$report                     = Brawnbase_Restore_Activity_Keeper::report( $state['keeper'] );
					$report['set_aside']        = Brawnbase_Restore_Activity_Keeper::set_aside_rows();
				}

				$done = array(
					'done'              => true,
					'state'             => null,
					'failed_statements' => $state['failed_statements'] ?? 0,
					'staged'            => array_map( 'strval', array_keys( (array) ( $state['recreated'] ?? array() ) ) ),
				);

				if ( null !== $report ) {
					$done['report'] = $report;
				}

				return $done;
			}
		} finally {
			self::end_session( $session );
		}

		return array(
			'done'  => false,
			'state' => $state,
		);
	}

	/**
	 * The import's answer when it stops before the end: the staged tables are
	 * dropped, so the live site is as it was (`plans/phase_112.md` `112.5c`).
	 *
	 * @param string $reason `table_name` (a table whose staged name would pass the identifier limit), `constraint_name` (a constraint with no free name) or `statement` (one the database refused).
	 * @param string $table  The table the statement was for.
	 * @return array{done: true, state: null, error: string, reason: string, table: string}
	 */
	private static function refused( string $reason, string $table ): array {
		self::log_archive_message( "database import stopped ({$reason}) at table {$table}; the staged tables were dropped and the site is unchanged." );

		Brawnbase_Restore_Staged_Tables::drop_staged();

		return array(
			'done'   => true,
			'state'  => null,
			'error'  => 'not_staged',
			'reason' => $reason,
			'table'  => $table,
		);
	}

	/**
	 * A plan as the keeper reads it, whatever the state it was saved in held:
	 * a restore that keeps members only when the plan says so in so many
	 * words, and only the groups and held-back plugins it lists.
	 *
	 * @param array<string, mixed> $plan `Brawnbase_Restore_Activity_Keeper::plan()`, as saved.
	 * @return array{keep: bool, groups: list<string>, held_back: list<array{group: string, reason: string, from: string, to: string}>}
	 */
	private static function keep_plan( array $plan ): array {
		$held_back = array();

		foreach ( is_array( $plan['held_back'] ?? null ) ? $plan['held_back'] : array() as $held ) {
			if ( is_array( $held ) && is_string( $held['group'] ?? null ) ) {
				$held_back[] = array(
					'group'  => $held['group'],
					'reason' => (string) ( $held['reason'] ?? '' ),
					'from'   => (string) ( $held['from'] ?? '' ),
					'to'     => (string) ( $held['to'] ?? '' ),
				);
			}
		}

		return array(
			'keep'      => true === ( $plan['keep'] ?? null ),
			'groups'    => array_values( array_filter( is_array( $plan['groups'] ?? null ) ? $plan['groups'] : array(), 'is_string' ) ),
			'held_back' => $held_back,
		);
	}

	/**
	 * The first of `$tables` a statement names as a whole identifier, quoted
	 * or not, in any letter case, or null. An INSERT or REPLACE is read only
	 * up to its `VALUES`, so its data cannot match (and a many-megabyte
	 * statement is not scanned); any other statement whole, since it is
	 * short and could name a table anywhere (`DROP TABLE a, b`).
	 *
	 * @param string             $sql    A statement, comments stripped.
	 * @param array<int, string> $tables Table names.
	 */
	private static function statement_names( string $sql, array $tables ): ?string {
		if ( array() === $tables ) {
			return null;
		}

		$head = $sql;

		if ( self::opens_with( $sql, 'INSERT' ) || self::opens_with( $sql, 'REPLACE' ) ) {
			$values = stripos( $sql, 'VALUES' );
			$head   = false === $values ? substr( $sql, 0, 4096 ) : substr( $sql, 0, $values );
		}

		$names = implode(
			'|',
			array_map(
				static function ( string $table ): string {
					return preg_quote( $table, '/' );
				},
				$tables
			)
		);

		return 1 === preg_match( '/(?<![A-Za-z0-9_$])(' . $names . ')(?![A-Za-z0-9_$])/i', $head, $match ) ? $match[1] : null;
	}

	/**
	 * Whether a statement is exactly one of the two session settings the
	 * dumper's header writes (`Brawnbase_Database_Dumper::initial_state()`):
	 * `SET NAMES <charset>` with the character set alone, or
	 * `SET FOREIGN_KEY_CHECKS=0`.
	 *
	 * @param string $sql A statement, comments stripped.
	 */
	private static function is_dump_session_setting( string $sql ): bool {
		return 1 === preg_match( '/\ASET NAMES [a-z0-9_]+\z/i', $sql ) || 0 === strcasecmp( $sql, 'SET FOREIGN_KEY_CHECKS=0' );
	}

	/**
	 * Whether a statement opens with a keyword, case-insensitively, without
	 * copying it: an INSERT can be many megabytes, and this runs on every
	 * statement (`/code-review high` on `87.2l`).
	 *
	 * @param string $sql     A statement, comments stripped.
	 * @param string $keyword Upper-case keywords, e.g. `DROP TABLE`.
	 */
	private static function opens_with( string $sql, string $keyword ): bool {
		return 0 === strncasecmp( $sql, $keyword, strlen( $keyword ) );
	}

	/**
	 * Applies the dump header's two session settings to this tick's
	 * connection, and returns what to put back.
	 *
	 * The header's `SET NAMES <charset>` and `SET FOREIGN_KEY_CHECKS=0` are
	 * what `Brawnbase_Database_Dumper::initial_state()` writes; the statements
	 * in the dump still run too, harmlessly, on the tick that reaches them.
	 * The character set is the dump's own, never assumed: a latin1 site's rows
	 * are latin1 bytes (`/code-review high` on `87.2l`).
	 *
	 * @param string $dump_path The plain SQL being read.
	 * @return string The connection's foreign-key setting before this tick.
	 */
	private static function begin_session( string $dump_path ): string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session variable, never cached.
		$checks = (string) $wpdb->get_var( 'SELECT @@SESSION.foreign_key_checks' );

		self::use_charset( self::dump_charset( $dump_path ), '' );
		// Spelled apart from the dump's own `SET FOREIGN_KEY_CHECKS=0;`, so a
		// reader of the statements sent (`tests/bootstrap.php`'s recording
		// `$wpdb`) can tell this tick's bookkeeping from the dump's.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the dump header's own session setting; no WordPress API sets it.
		$wpdb->query( 'SET SESSION foreign_key_checks = 0' );

		return '0' === $checks ? '0' : '1';
	}

	/**
	 * Puts back the connection's own settings, so the rest of this request
	 * (the restore saving its state, other plugins) runs as it would have.
	 *
	 * @param string $foreign_key_checks What {@see self::begin_session()} returned.
	 */
	private static function end_session( string $foreign_key_checks ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( '0' === $foreign_key_checks ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restores the value read in begin_session().
			$wpdb->query( 'SET SESSION foreign_key_checks = 0' );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
			$wpdb->query( 'SET SESSION foreign_key_checks = 1' );
		}

		// WordPress's own character set and collation, as `wpdb` chose them.
		self::use_charset( (string) $wpdb->charset, (string) $wpdb->collate );
	}

	/**
	 * The character set the dump's header names (`SET NAMES <charset>;`),
	 * or `utf8mb4`, which every dump before `87.2l`'s review said.
	 *
	 * @param string $dump_path The plain SQL being read.
	 */
	private static function dump_charset( string $dump_path ): string {
		$header = self::read_range( $dump_path, 0, self::HEADER_READ_BYTES );

		if ( null !== $header && 1 === preg_match( '/^SET NAMES ([a-z0-9_]+);$/mi', $header, $matches ) ) {
			return $matches[1];
		}

		return 'utf8mb4';
	}

	/**
	 * Sets the connection's character set through `wpdb::set_charset()`, which
	 * also tells `mysqli` (so its escaping agrees with the server), or, on a
	 * connection that is not `mysqli` (a drop-in), with `SET NAMES`.
	 *
	 * @param string $charset A character set name.
	 * @param string $collate A collation, or `''` for the character set's default.
	 */
	private static function use_charset( string $charset, string $collate ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( '' === $charset ) {
			return;
		}

		$dbh = $wpdb->__get( 'dbh' );

		if ( $dbh instanceof mysqli ) {
			$wpdb->set_charset( $dbh, $charset, $collate );

			return;
		}

		if ( '' !== $collate ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a session setting; MySQL and MariaDB accept both names quoted.
			$wpdb->query( $wpdb->prepare( 'SET NAMES %s COLLATE %s', $charset, $collate ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
			$wpdb->query( $wpdb->prepare( 'SET NAMES %s', $charset ) );
		}
	}

	/**
	 * The table a dumped statement writes, after any prefix rewrite: the
	 * identifier after `DROP TABLE IF EXISTS`, `CREATE TABLE` or
	 * `INSERT INTO`, or `null` for anything else (the header's `SET`s). A
	 * `DROP` names exactly one table, as the dumper writes it: one naming
	 * more (`DROP TABLE IF EXISTS `a`, `b``) would reach a live table past
	 * the staged name, so it is `null`, a statement the dumper never writes.
	 *
	 * @param string $sql A statement, comments stripped.
	 */
	private static function statement_table( string $sql ): ?string {
		if ( self::opens_with( $sql, 'DROP TABLE' ) && 1 !== preg_match( '/^DROP TABLE IF EXISTS\s+`[^`]+`\s*;?\s*$/i', $sql ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^(?:DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO)\s+`([^`]+)`/i', $sql, $matches ) ) {
			return null;
		}

		return $matches[1];
	}

	/**
	 * Points a statement at another table, at the one position
	 * {@see self::statement_table()} read it from.
	 *
	 * @param string $sql   A statement whose table is `$from`.
	 * @param string $from  The table it names.
	 * @param string $to    The table it should name instead.
	 */
	private static function rename_statement_table( string $sql, string $from, string $to ): string {
		$renamed = preg_replace_callback(
			'/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO)(\s+)`' . preg_quote( $from, '/' ) . '`/i',
			static function ( array $matches ) use ( $to ): string {
				return $matches[1] . $matches[2] . '`' . $to . '`';
			},
			$sql,
			1
		);

		return null === $renamed ? $sql : $renamed;
	}

	/**
	 * Executes one statement, retrying a refused collation once per name.
	 *
	 * A dump taken on MySQL 8 names `utf8mb4_0900_ai_ci` wherever a plugin
	 * created its table without a collation, and MariaDB before 11.4 refuses
	 * that name (`Unknown collation`), so the table was never created and
	 * every row of it was lost on a migration to such a host
	 * (`plans/phase_87.md` `87.2`, MariaDB 10.6). The refused name is replaced
	 * with the collation WordPress chose for THIS server (`$wpdb->collate`)
	 * when both use the same character set, as WordPress's own migration
	 * tools do.
	 *
	 * @param string $sql The statement.
	 * @return bool Whether the database accepted it.
	 */
	private static function execute( string $sql ): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		for ( $attempt = 0; $attempt < self::MAX_COLLATION_RETRIES; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- replays one statement of a dump Brawnbase_Database_Dumper wrote, as dbDelta() and `wp db import` execute statements; a dump is executable by nature, so prepare() has nothing to bind. Its trust rests on the archive, not on escaping: Brawnbase_Restore_Downloader checks the bytes arrived whole, and Brawnbase_Archive_Checksum_Record refuses a backup this site recorded whose bytes differ, and applies any other only after the administrator confirms its source. Kept by plans/phase_112.md Votes 19 (K1), 34 (V1) and 39.
			$wpdb->query( $sql );

			$error = (string) $wpdb->last_error;

			if ( '' === $error ) {
				return true;
			}

			$replacement = self::site_collation_for( $error );

			if ( null === $replacement ) {
				break;
			}

			$sql = preg_replace( '/\b' . preg_quote( $replacement[0], '/' ) . '\b/', $replacement[1], $sql ) ?? $sql;
		}

		self::log_archive_message( "database import statement failed: {$error}" );

		return false;
	}

	/**
	 * The collation a refused statement named, and this site's own collation
	 * to use instead — or `null` when the error is not an unknown collation,
	 * or the two belong to different character sets.
	 *
	 * @param string $error `$wpdb->last_error`.
	 * @return array{0: string, 1: string}|null
	 */
	private static function site_collation_for( string $error ): ?array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( 1 !== preg_match( "/Unknown collation: '([A-Za-z0-9_]+)'/", $error, $matches ) ) {
			return null;
		}

		$site = (string) $wpdb->collate;
		$set  = strstr( $matches[1], '_', true );

		if ( '' === $site || false === $set || ! str_starts_with( $site, $set . '_' ) || $site === $matches[1] ) {
			return null;
		}

		return array( $matches[1], $site );
	}

	/**
	 * Renames the keys WordPress derives from the table prefix, once the
	 * whole dump is in: the `{prefix}user_roles` option, and user meta keys
	 * that begin with the prefix (`{prefix}capabilities`, `{prefix}user_level`
	 * and every `update_user_option()` value). Table identifiers are rewritten
	 * as the statements run; these are DATA, so nothing else touches them.
	 *
	 * Without this, a host migration onto a different prefix left WordPress
	 * looking for `{new}user_roles` and `{new}capabilities` and finding
	 * neither: no role existed and no user had one, so the administrator was
	 * locked out of the migrated site (`plans/phase_87.md` `87.2`, MariaDB to
	 * MySQL, `wp_` to `bbtarget_`).
	 *
	 * The user meta rename takes every key that starts with the old prefix, as
	 * WordPress's own migration tools do. A plugin's key that merely begins
	 * with the same characters is renamed too; with the default `wp_` prefix
	 * that is the one ambiguity no reading of the data can resolve.
	 *
	 * **Safe to run twice.** The import's last tick can run again from its
	 * saved offset after this has run (the request died before its result was
	 * saved). The roles option is replaced only while the source row still
	 * exists, so a second run cannot delete the renamed row and leave none.
	 * When the new prefix begins with the old one (`wp_` to `wp_2_`), keys
	 * that already carry the new prefix are left alone, so a second run cannot
	 * turn `wp_2_capabilities` into `wp_2_2_capabilities`.
	 *
	 * @param string $source_prefix  The prefix recorded in the dump's own header.
	 * @param string $target_prefix  This site's live `$wpdb->prefix`.
	 * @param string $options_table  The staged options table.
	 * @param string $usermeta_table The staged user meta table.
	 */
	private static function rename_prefixed_keys( string $source_prefix, string $target_prefix, string $options_table, string $usermeta_table ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the imported row itself (get_option() would answer from the cache filled before the import), and a bulk rename of keys has no options/meta API equivalent.
		$source_roles = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $options_table, $source_prefix . 'user_roles' ) );

		if ( $source_roles > 0 ) {
			// The option name is UNIQUE; a stale target row would refuse the rename.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $options_table, $target_prefix . 'user_roles' ) );
			self::log_refused_rename();

			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_name = %s WHERE option_name = %s', $options_table, $target_prefix . 'user_roles', $source_prefix . 'user_roles' ) );
			self::log_refused_rename();
		}

		// A new prefix that begins with the old one also matches the old
		// prefix's LIKE; the keys already renamed are excluded.
		if ( str_starts_with( $target_prefix, $source_prefix ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE meta_key LIKE %s AND meta_key NOT LIKE %s', $usermeta_table, $target_prefix, strlen( $source_prefix ) + 1, $wpdb->esc_like( $source_prefix ) . '%', $wpdb->esc_like( $target_prefix ) . '%' ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = CONCAT( %s, SUBSTRING( meta_key, %d ) ) WHERE meta_key LIKE %s', $usermeta_table, $target_prefix, strlen( $source_prefix ) + 1, $wpdb->esc_like( $source_prefix ) . '%' ) );
		}
		// phpcs:enable

		self::log_refused_rename();
	}

	/**
	 * Logs the last statement's error, if it had one, as a refused rename of
	 * prefix-derived keys.
	 */
	private static function log_refused_rename(): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			self::log_archive_message( "database import: renaming prefix-derived keys failed: {$wpdb->last_error}" );
		}
	}

	/**
	 * Reads and returns the next complete statement starting at `$offset`,
	 * growing its read window as needed — see this class's own docblock for
	 * why a plain fixed-size read is not sufficient.
	 *
	 * **Three-way result, deliberately not a plain nullable statement.**
	 * `eof` and `window_exceeded` both mean "no statement was found", but
	 * `run_tick()` must treat them oppositely: `eof` means the dump is fully
	 * consumed (nothing left but trailing whitespace/comments) and the
	 * import IS done; `window_exceeded` means this class gave up on a
	 * statement it could not safely finish reading, and the import is
	 * NOT done. Collapsing the two into one `null` was a real bug — a dump
	 * whose last byte is not itself a `;` (an ordinary trailing newline)
	 * hit the EOF path and was indistinguishable from a hard failure, so
	 * `run_tick()` never reported `done` and the import stalled forever.
	 *
	 * @param string $dump_path  The dump file to read from.
	 * @param int    $offset     The byte offset to start reading at.
	 * @param int    $total_size The dump file's total size, in bytes.
	 * @return array{status: 'statement', sql: string, next_offset: int}|array{status: 'eof'|'window_exceeded'}
	 */
	private static function read_next_statement( string $dump_path, int $offset, int $total_size ): array {
		$window = self::INITIAL_READ_WINDOW_BYTES;

		while ( true ) {
			$length = min( $window, $total_size - $offset );
			$chunk  = self::read_range( $dump_path, $offset, $length );

			if ( null === $chunk ) {
				return array( 'status' => 'window_exceeded' );
			}

			$terminator = self::find_next_unquoted( $chunk, 0, ';' );

			if ( null !== $terminator ) {
				return array(
					'status'      => 'statement',
					'sql'         => substr( $chunk, 0, $terminator ),
					'next_offset' => $offset + $terminator + 1,
				);
			}

			$reached_eof = ( $offset + strlen( $chunk ) ) >= $total_size;

			if ( $reached_eof ) {
				return array( 'status' => 'eof' );
			}

			if ( $window >= self::MAX_READ_WINDOW_BYTES ) {
				self::log_archive_message( 'database import: a single statement exceeded the maximum read window; stopping the import to avoid a partial statement.' );

				return array( 'status' => 'window_exceeded' );
			}

			$window *= 2;
		}
	}

	/**
	 * The importer's first state for `$dump_path`: read in place when it is
	 * plain SQL (a dump an older plugin captured), or expanded first into a
	 * copy beside it when it is gzip (`Brawnbase_Database_Dumper`,
	 * `plans/phase_87.md` `87.2b`). The copy goes with the run's purge.
	 *
	 * @param string $dump_path The downloaded dump.
	 * @return array{byte_offset: int, read_path: string, expanding: array{in: int, out: int}}|array{byte_offset: int, read_path: string}
	 */
	private static function initial_state( string $dump_path ): array {
		if ( self::GZIP_MAGIC !== self::read_range( $dump_path, 0, 2 ) ) {
			return array(
				'byte_offset' => 0,
				'read_path'   => $dump_path,
			);
		}

		return array(
			'byte_offset' => 0,
			'read_path'   => $dump_path . self::EXPANDED_SUFFIX,
			'expanding'   => array(
				'in'  => 0,
				'out' => 0,
			),
		);
	}

	/**
	 * Expands the gzip dump into `$target` from `$cursor` on, member by member,
	 * until `$deadline` or the end. The dumper writes one gzip member per
	 * chunk, so a member boundary is a point a later tick can resume from:
	 * the cursor records the compressed and expanded lengths there, and
	 * `$target` is cut back to the expanded one first, so a tick that died
	 * mid-member is replayed rather than appended twice. Bounded in memory,
	 * and in time by the deadline, so it never outlives the restore's lock.
	 *
	 * @param string                   $source   The gzip dump.
	 * @param string                   $target   Its expanded copy.
	 * @param array{in: int, out: int} $cursor   The committed lengths: compressed bytes read, expanded bytes written.
	 * @param float                    $deadline A `microtime( true )` value, checked at each member boundary.
	 * @return array{done: bool, cursor: array{in: int, out: int}}|null Null when the dump cannot be expanded whole (corrupt, truncated, a full disk).
	 */
	private static function expand_until( string $source, string $target, array $cursor, float $deadline ): ?array {
		clearstatcache( true, $target );
		$size = file_exists( $target ) ? (int) filesize( $target ) : 0;

		if ( $cursor['in'] < 0 || $cursor['out'] < 0 || $size < $cursor['out'] ) {
			return null;
		}

		$input  = fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- this run's own downloaded scratch file.
		$output = fopen( $target, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- this run's own local scratch file.
		$result = null;

		if ( false !== $input && false !== $output && 0 === fseek( $input, $cursor['in'] ) && ftruncate( $output, $cursor['out'] ) && 0 === fseek( $output, $cursor['out'] ) ) {
			$result = self::expand_members( $input, $output, $cursor, $deadline );
		}

		if ( false !== $input ) {
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( false !== $output ) {
			fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $result;
	}

	/**
	 * {@see self::expand_until()}'s loop over open handles.
	 *
	 * @param resource                 $input    The gzip dump, at the cursor.
	 * @param resource                 $output   The expanded copy, at the cursor.
	 * @param array{in: int, out: int} $cursor   The committed lengths.
	 * @param float                    $deadline A `microtime( true )` value.
	 * @return array{done: bool, cursor: array{in: int, out: int}}|null
	 */
	private static function expand_members( $input, $output, array $cursor, float $deadline ): ?array {
		$context = inflate_init( ZLIB_ENCODING_GZIP );
		$fed     = 0;
		$written = 0;
		$pending = '';

		while ( false !== $context ) {
			if ( '' === $pending ) {
				$pending = fread( $input, self::EXPAND_CHUNK_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

				if ( false === $pending ) {
					return null;
				}

				if ( '' === $pending ) {
					// The end of the file: whole only if no member was cut short.
					return 0 === $fed ? array(
						'done'   => true,
						'cursor' => $cursor,
					) : null;
				}
			}

			$chunk   = $pending;
			$pending = '';
			$fed    += strlen( $chunk );
			$data    = @inflate_add( $context, $chunk, ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a corrupt member is reported by the return value.

			if ( false === $data || strlen( $data ) !== fwrite( $output, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				return null;
			}

			$written += strlen( $data );

			if ( ZLIB_STREAM_END !== inflate_get_status( $context ) ) {
				continue;
			}

			// One member is whole: commit it, and carry the bytes after it,
			// which begin the next member, into a fresh context.
			$read    = inflate_get_read_len( $context );
			$pending = $fed > $read ? substr( $chunk, strlen( $chunk ) - ( $fed - $read ) ) : '';
			$cursor  = array(
				'in'  => $cursor['in'] + $read,
				'out' => $cursor['out'] + $written,
			);
			$written = 0;

			if ( microtime( true ) >= $deadline ) {
				return array(
					'done'   => false,
					'cursor' => $cursor,
				);
			}

			$context = inflate_init( ZLIB_ENCODING_GZIP );
			$fed     = 0;
		}

		return null;
	}

	/**
	 * Reads exactly `$length` bytes of `$path` starting at `$offset`.
	 *
	 * @param string $path   The file to read from.
	 * @param int    $offset The byte offset to start reading at.
	 * @param int    $length How many bytes to read.
	 */
	private static function read_range( string $path, int $offset, int $length ): ?string {
		if ( $length <= 0 ) {
			return '';
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading this run's own downloaded, checksum-verified dump; see Brawnbase_Archive_Uploader's identical note.

		if ( false === $handle || 0 !== fseek( $handle, $offset ) ) {
			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}

			return null;
		}

		$data = fread( $handle, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return false === $data ? null : $data;
	}

	/**
	 * Strips leading blank and `--`-prefixed comment lines from a statement,
	 * returning whatever real SQL remains (or `''` if the statement was
	 * nothing but comments/whitespace).
	 *
	 * See this method's own call site for why a whole-blob
	 * `str_starts_with( $sql, '--' )` check is wrong: this class's quote-aware
	 * statement scanner returns the text between two `;` bytes, and the
	 * dump format this class reads sometimes places a `-- comment` line
	 * immediately before a real statement with no `;` separating them —
	 * gluing the two into one "statement" whose raw text starts with `--`
	 * even though it also contains a real, must-execute SQL statement.
	 *
	 * @param string $sql The (already-trimmed) statement text to strip.
	 */
	private static function strip_leading_comment_lines( string $sql ): string {
		$lines = explode( "\n", $sql );

		while ( array() !== $lines ) {
			$line = trim( $lines[0] );

			if ( '' === $line || str_starts_with( $line, '--' ) ) {
				array_shift( $lines );

				continue;
			}

			break;
		}

		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Reads the `-- Table prefix: X` marker `Brawnbase_Database_Dumper`
	 * records in the dump's own header, or `null` if this dump predates that
	 * marker (an older, already-downloaded partial dump) or was somehow
	 * written without one.
	 *
	 * Read directly from the file's first bytes rather than via
	 * {@see self::read_next_statement()} — the marker is itself a `--`
	 * comment line with no statement boundary of its own, so parsing it out
	 * of a real "statement" would need the same comment-gluing awareness
	 * {@see self::strip_leading_comment_lines()} exists for, for no benefit:
	 * the marker is always within the dump's first few hundred bytes.
	 *
	 * @param string $dump_path The dump file to read the header of.
	 */
	/**
	 * The table prefix a dump's header records, or null for one that records
	 * none, read from a plain or gzip dump before the restore changes
	 * anything, so a restore that keeps members can refuse one it could not
	 * keep before its files are swapped (`docs/adr/0098` d10).
	 *
	 * @param string $dump_path The downloaded dump.
	 */
	public static function recorded_prefix( string $dump_path ): ?string {
		// gzread() reads a plain file as it is, so either form of dump works.
		$handle = gzopen( $dump_path, 'rb' );

		if ( false === $handle ) {
			return null;
		}

		$header = gzread( $handle, self::HEADER_READ_BYTES );
		gzclose( $handle );

		if ( ! is_string( $header ) || 1 !== preg_match( '/^-- Table prefix: (\S+)$/m', $header, $matches ) ) {
			return null;
		}

		return $matches[1];
	}

	/**
	 * The home address a dump's header records (`-- Home URL: X`,
	 * `plans/phase_105.md` `105.10`, R1), or null for a dump that records
	 * none: one written before 1.6.1, or for an address the line could not
	 * hold. A host migration rewrites only from this address, so the cloud's
	 * answer never chooses what the rewrite replaces. Read from a plain or
	 * gzip dump, as {@see self::recorded_prefix()} is.
	 *
	 * @param string $dump_path The downloaded dump.
	 */
	public static function recorded_home_url( string $dump_path ): ?string {
		$handle = gzopen( $dump_path, 'rb' );

		if ( false === $handle ) {
			return null;
		}

		$header = gzread( $handle, self::HEADER_READ_BYTES );
		gzclose( $handle );

		if ( ! is_string( $header ) || 1 !== preg_match( '/^-- Home URL: (\S+)\n/m', $header, $matches ) ) {
			return null;
		}

		return $matches[1];
	}

	/**
	 * The prefix a plain dump's header records, or null; a gzip dump is read
	 * through its expanded copy (`read_path`).
	 *
	 * @param string $dump_path The dump file to read the header of.
	 */
	private static function extract_source_prefix( string $dump_path ): ?string {
		$header = self::read_range( $dump_path, 0, self::HEADER_READ_BYTES );

		if ( null === $header ) {
			return null;
		}

		if ( 1 !== preg_match( '/^-- Table prefix: (\S+)$/m', $header, $matches ) ) {
			return null;
		}

		return $matches[1];
	}

	/**
	 * Reads the `-- ABSPATH: X` marker the dumper records (`87.2k`), or `null`
	 * for a dump written before it, or without it.
	 *
	 * Only a whole line counts: a folder long enough to run past the header
	 * window would otherwise be read cut short, and cut just after a
	 * separator it would still pass {@see self::folder_rewrite()}, which
	 * would then rewrite the wrong string everywhere.
	 *
	 * @param string $dump_path The dump file to read the header of.
	 */
	private static function extract_source_abspath( string $dump_path ): ?string {
		$header = self::read_range( $dump_path, 0, self::HEADER_READ_BYTES );

		if ( null === $header || 1 !== preg_match( '/^-- ABSPATH: ([^\n]+)\n/m', $header, $matches ) ) {
			return null;
		}

		return $matches[1];
	}

	/**
	 * Each rewrite as written, and again as JSON writes it: every `/`
	 * escaped as `\/`, and every `\` doubled.
	 *
	 * `plans/phase_87.md` `87.2m`: Elementor 4.3.5 stores a page's layout
	 * (`_elementor_data`) and its render cache (`_elementor_element_cache`)
	 * as JSON with escaped slashes, so a migration that replaced only the
	 * plain URL left the page loading its images from the old host
	 * (measured). Elementor's own Tools → Replace URL replaces this same
	 * escaped form (`Elementor\Utils::replace_urls()`, 4.3.5). The site's
	 * folder gets it too, for a path a plugin keeps in JSON (`/code-review
	 * high`). Each value is replaced as a whole string by
	 * {@see Brawnbase_Serialized_Value_Rewriter::rewrite()}, so the escaped
	 * form is matched wherever it is, serialized lengths included, without
	 * decoding the JSON (a decode and re-encode would rewrite every other
	 * byte the builder wrote, and its escaping choices with them).
	 *
	 * @param list<array{0: string, 1: string}> $rewrites Each old value and its new one.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function with_json_escaped( array $rewrites ): array {
		$escaped = array();

		foreach ( $rewrites as $rewrite ) {
			$pair = array( self::as_json_writes_it( $rewrite[0] ), self::as_json_writes_it( $rewrite[1] ) );

			if ( $pair[0] !== $rewrite[0] ) {
				$escaped[] = $pair;
			}
		}

		return array_merge( $rewrites, $escaped );
	}

	/**
	 * A string as `wp_json_encode()` writes it inside a JSON string, quotes
	 * aside.
	 *
	 * @param string $value The string.
	 */
	private static function as_json_writes_it( string $value ): string {
		$encoded = wp_json_encode( $value );

		return is_string( $encoded ) ? substr( $encoded, 1, -1 ) : $value;
	}

	/**
	 * The old folder and this site's, when a restore must rewrite one into
	 * the other; `null` when they agree or either is not a folder this can
	 * rewrite safely.
	 *
	 * Both must be absolute, end in a separator and name at least two
	 * folders (`/var/www/`, `C:\sites\shop\`). A shorter one, such as a
	 * container's `/app/`, is too likely to occur inside unrelated values (a
	 * URL's path, a post's text) for a database-wide replace, so it is left
	 * alone, as is a dump without the marker.
	 *
	 * @param string|null $source The folder the dump records.
	 * @param string      $target This site's folder, `ABSPATH`.
	 * @return array{0: string, 1: string}|null
	 */
	public static function folder_rewrite( ?string $source, string $target ): ?array {
		$folder = '#^(?:[A-Za-z]:)?[\\\\/](?:[^\\\\/\r\n]+[\\\\/]){2,}$#';

		if ( null === $source || $source === $target || 1 !== preg_match( $folder, $source ) || 1 !== preg_match( $folder, $target ) ) {
			return null;
		}

		return array( $source, $target );
	}

	/**
	 * Rewrites a table identifier at the three structural positions it can
	 * appear in any statement this class ever executes — immediately after
	 * `DROP TABLE IF EXISTS`, `CREATE TABLE`, or `INSERT INTO` — from the
	 * dump's own recorded source prefix to this site's live `$wpdb->prefix`.
	 *
	 * Deliberately NOT a blind `str_replace( $source_prefix, $target_prefix,
	 * $sql )` across the whole statement: an `INSERT` VALUES tuple can
	 * legitimately contain the source prefix as ordinary byte content (a
	 * post whose own text happens to mention it), and that content must
	 * never be rewritten. Anchoring to the statement's opening `KEYWORD` +
	 * backtick, once, is what keeps this targeted. Uses `preg_replace_callback()`, not
	 * `preg_replace()`'s own replacement-string form, so a `$` or `\` byte in
	 * `$target_prefix` (an install-config value, not literal SQL) can never
	 * be misread as a backreference — the exact class of "trusting a
	 * replacement value" mistake this session's own URL-rewrite fix
	 * ({@see self::run_tick()}'s `$rewriting_active` guard) exists to avoid
	 * on the URL side.
	 *
	 * **Foreign keys** (`plans/phase_87.md` `87.2l`). A `CREATE TABLE` may
	 * declare constraints, and plugins do: Tutor LMS 4.1.3 has eight, two of
	 * them on core's `users` and `posts`; WooCommerce has one (`87.2k`). So in
	 * a `CREATE TABLE`, a `REFERENCES` identifier is rewritten too, or the new
	 * site's table would point at the old site's. So is a constraint NAME
	 * that carries the source prefix at its start or after a leading `fk_`
	 * (WooCommerce's `fk_{prefix}wc_download_log_permission_id`): a
	 * constraint name is unique per database, so keeping the old one would
	 * refuse the table wherever the old site's tables still exist. A name
	 * with no prefix in it (Tutor's `fk_tutor_cart_user_id`) is kept as the
	 * plugin wrote it, since its own upgrade routines drop it by that name.
	 *
	 * @param string $sql            The statement to rewrite (already comment-stripped).
	 * @param string $source_prefix  The prefix recorded in the dump's own header.
	 * @param string $target_prefix  This site's live `$wpdb->prefix`.
	 */
	private static function rewrite_table_prefix( string $sql, string $source_prefix, string $target_prefix ): string {
		if ( $source_prefix === $target_prefix ) {
			return $sql;
		}

		$quoted_source = preg_quote( $source_prefix, '/' );

		// Anchored to the statement's start, and once: the keyword a dumped
		// statement opens with. Unanchored, it also matched an INSERT's VALUES,
		// so a post quoting SQL ("INSERT INTO `wp_posts` …") had its text
		// rewritten (`/code-review high` on `87.2l`).
		$rewritten = preg_replace_callback(
			'/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO)(\s+)`' . $quoted_source . '/i',
			static function ( array $matches ) use ( $target_prefix ): string {
				return $matches[1] . $matches[2] . '`' . $target_prefix;
			},
			$sql,
			1
		);

		if ( null === $rewritten ) {
			return $sql;
		}

		if ( ! self::opens_with( $rewritten, 'CREATE TABLE' ) ) {
			return $rewritten;
		}

		$rewritten = preg_replace_callback(
			'/\b(REFERENCES)(\s+)`' . $quoted_source . '/i',
			static function ( array $matches ) use ( $target_prefix ): string {
				return $matches[1] . $matches[2] . '`' . $target_prefix;
			},
			$rewritten
		) ?? $rewritten;

		// A constraint name is renamed only where a plugin put the prefix: at
		// its start, or straight after a leading `fk_` (WooCommerce's
		// `fk_{prefix}wc_download_log_permission_id`). Anywhere else a short
		// prefix such as `cart_` is a word in the name (Tutor's
		// `fk_tutor_cart_user_id`), which its own upgrades drop by name. And a
		// rename past MySQL's 64-character limit keeps the old name: the
		// refused CREATE would otherwise lose the table its DROP just removed.
		return preg_replace_callback(
			'/\b(CONSTRAINT\s+`)((?:fk_)?)' . $quoted_source . '([^`]*)`/i',
			static function ( array $matches ) use ( $target_prefix ): string {
				$renamed = $matches[2] . $target_prefix . $matches[3];

				if ( strlen( $renamed ) > self::MAX_IDENTIFIER_LENGTH ) {
					self::log_archive_message( "database import: kept constraint {$matches[2]}{$matches[3]}'s name; renamed, it would exceed MySQL's 64-character limit." );

					return $matches[0];
				}

				return $matches[1] . $renamed . '`';
			},
			$rewritten
		) ?? $rewritten;
	}

	/**
	 * Rewrites an `INSERT INTO ... VALUES (...), (...)` statement's STRING
	 * values, or returns `null` if this method cannot confidently parse the
	 * value tuples — see this class's own docblock for why `null` means
	 * "execute the original unmodified" rather than a partial rewrite.
	 *
	 * @param string                                  $sql          The full `INSERT` statement text (no trailing `;`).
	 * @param array<int, array{0: string, 1: string}> $replacements Each exact byte string to replace (the old site URL, the old folder) and what replaces it, applied in order.
	 */
	private static function rewrite_insert_statement( string $sql, array $replacements ): ?string {
		$values_pos = strpos( $sql, 'VALUES' );

		if ( false === $values_pos ) {
			return null;
		}

		$prefix      = substr( $sql, 0, $values_pos + strlen( 'VALUES' ) );
		$rest        = substr( $sql, $values_pos + strlen( 'VALUES' ) );
		$rest_length = strlen( $rest );
		$pos         = 0;
		$tuples      = array();

		while ( $pos < $rest_length ) {
			while ( $pos < $rest_length && ( ',' === $rest[ $pos ] || false !== strpos( " \t\r\n", $rest[ $pos ] ) ) ) {
				++$pos;
			}

			if ( $pos >= $rest_length ) {
				break;
			}

			$tuple = self::parse_value_tuple( $rest, $pos );

			if ( null === $tuple ) {
				return null;
			}

			$rewritten_values = array();

			foreach ( $tuple['values'] as $value ) {
				if ( 'null' === $value['type'] ) {
					$rewritten_values[] = 'NULL';

					continue;
				}

				$rewritten = self::decode_sql_string_literal( $value['raw'] );

				foreach ( $replacements as list( $search, $replace ) ) {
					$rewritten = Brawnbase_Serialized_Value_Rewriter::rewrite( $rewritten, $search, $replace );
				}

				// Escaped exactly as the dumper escapes a value, `%` placeholder
				// undone, so the statement this builds is the literal SQL it says
				// it is.
				$rewritten_values[] = "'" . Brawnbase_Database_Dumper::escape_value( $rewritten ) . "'";
			}

			$tuples[] = '(' . implode( ', ', $rewritten_values ) . ')';
			$pos      = $tuple['next_pos'];
		}

		if ( array() === $tuples ) {
			return null;
		}

		return $prefix . "\n" . implode( ",\n", $tuples );
	}

	/**
	 * Parses one `(v1, v2, ...)` tuple starting at `$pos` (which must point
	 * at the opening `(`).
	 *
	 * @param string $data The text to parse.
	 * @param int    $pos  The position of the opening `(`.
	 * @return array{values: list<array{type: 'string', raw: string}|array{type: 'null'}>, next_pos: int}|null
	 */
	private static function parse_value_tuple( string $data, int $pos ): ?array {
		$length = strlen( $data );

		if ( $pos >= $length || '(' !== $data[ $pos ] ) {
			return null;
		}

		++$pos;
		$values = array();

		while ( true ) {
			while ( $pos < $length && false !== strpos( " \t\r\n", $data[ $pos ] ) ) {
				++$pos;
			}

			if ( $pos >= $length ) {
				return null;
			}

			if ( "'" === $data[ $pos ] ) {
				$close = self::find_string_end( $data, $pos + 1 );

				if ( null === $close ) {
					return null;
				}

				$values[] = array(
					'type' => 'string',
					'raw'  => substr( $data, $pos + 1, $close - $pos - 1 ),
				);
				$pos      = $close + 1;
			} elseif ( 0 === strncasecmp( substr( $data, $pos, 4 ), 'NULL', 4 ) ) {
				$values[] = array( 'type' => 'null' );
				$pos     += 4;
			} else {
				return null;
			}

			while ( $pos < $length && false !== strpos( " \t\r\n", $data[ $pos ] ) ) {
				++$pos;
			}

			if ( $pos >= $length ) {
				return null;
			}

			if ( ',' === $data[ $pos ] ) {
				++$pos;

				continue;
			}

			if ( ')' === $data[ $pos ] ) {
				++$pos;

				break;
			}

			return null;
		}

		return array(
			'values'   => $values,
			'next_pos' => $pos,
		);
	}

	/**
	 * Finds the closing `'` of a string literal starting right after its
	 * opening quote, respecting backslash-escaping.
	 *
	 * @param string $data The text to scan.
	 * @param int    $from The position right after the opening quote.
	 */
	private static function find_string_end( string $data, int $from ): ?int {
		$length = strlen( $data );

		for ( $i = $from; $i < $length; $i++ ) {
			if ( '\\' === $data[ $i ] ) {
				++$i;

				continue;
			}

			if ( "'" === $data[ $i ] ) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * The shared quote-aware scan primitive: the next occurrence of any
	 * character in `$targets`, OUTSIDE a single-quoted string. Used both to
	 * find a statement's terminating `;` and, via
	 * {@see self::parse_value_tuple()}'s own narrower walk, tuple/value
	 * boundaries.
	 *
	 * @param string $data    The text to scan.
	 * @param int    $from    The position to start scanning from.
	 * @param string $targets The characters to look for, e.g. `';'` or `',)'`.
	 */
	private static function find_next_unquoted( string $data, int $from, string $targets ): ?int {
		$length    = strlen( $data );
		$in_string = false;

		for ( $i = $from; $i < $length; $i++ ) {
			$char = $data[ $i ];

			if ( $in_string ) {
				if ( '\\' === $char ) {
					++$i;

					continue;
				}

				if ( "'" === $char ) {
					$in_string = false;
				}

				continue;
			}

			if ( "'" === $char ) {
				$in_string = true;

				continue;
			}

			// A `-- ` comment line, as the dump's header writes them, runs to
			// its line's end: a quote or `;` in it (an address such as
			// `https://example.com/joe's`, `105.10`) is never a string's start
			// or a statement's end. Only at a line's start, where the dumper
			// writes them, so a `--` inside a backtick-quoted name, which this
			// scan does not follow, is never read as one.
			if ( '-' === $char && self::opens_comment_line( $data, $i, $from ) ) {
				$end = strpos( $data, "\n", $i );

				if ( false === $end ) {
					return null;
				}

				$i = $end;

				continue;
			}

			if ( false !== strpos( $targets, $char ) ) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * Whether a `-- ` comment, as MySQL reads one (two dashes, then a space,
	 * a tab or a line's end), starts at `$at`, the first byte of a line.
	 *
	 * @param string $data The text scanned.
	 * @param int    $at   Where the first dash is.
	 * @param int    $from Where the scan began, which starts a line.
	 */
	private static function opens_comment_line( string $data, int $at, int $from ): bool {
		if ( $at !== $from && "\n" !== $data[ $at - 1 ] ) {
			return false;
		}

		return '--' === substr( $data, $at, 2 ) && ( ! isset( $data[ $at + 2 ] ) || false !== strpos( " \t\r\n", $data[ $at + 2 ] ) );
	}

	/**
	 * Reverses `esc_sql()`'s own MySQL escaping — the inverse of what
	 * {@see Brawnbase_Database_Dumper::write_insert_statement()} applied when
	 * it wrote this literal.
	 *
	 * @param string $escaped The escaped content between a value's outer single quotes.
	 */
	private static function decode_sql_string_literal( string $escaped ): string {
		$length = strlen( $escaped );
		$result = '';

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $escaped[ $i ];

			if ( '\\' !== $char || $i + 1 >= $length ) {
				$result .= $char;

				continue;
			}

			$next = $escaped[ $i + 1 ];

			$result .= match ( $next ) {
				'0' => "\0",
				'n' => "\n",
				'r' => "\r",
				'Z' => "\x1a",
				default => $next,
			};

			++$i;
		}

		return $result;
	}
}
