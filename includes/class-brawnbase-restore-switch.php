<?php
/**
 * Switches a full-site restore's staged files and tables in, in one short
 * request under core's own maintenance mode.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';

/**
 * `plans/phase_112.md` `112.5c`. WordPress.org's review allows writes to the
 * site root *"only under certain exceptions"*; core's own updater writes only
 * `'<?php $upgrading = ' . time() . '; ?>'` there, through
 * `WP_Upgrader::maintenance_mode()`, and removes it after. So does this
 * restore, once, for one request: everything that grows with the site's size
 * (the download, the unpack, the import, the keep-members merge) ran before,
 * with the site open, into staged files and tables nothing reads.
 *
 * **The closed request** ({@see self::run()}), run by the restore's own
 * WP-Cron event: it waits while another task's `.maintenance` stands (core's
 * call deletes it, `class-wp-upgrader.php:1065`, 7.1.5); plans the folder
 * moves and writes their journal; records itself ({@see self::RECORD_OPTION},
 * autoloaded, so recovery costs ordinary requests no query); calls core's
 * `maintenance_mode( true )` as core's automatic updater does from cron
 * (`class-wp-automatic-updater.php:474`: `require_once`, then used at once,
 * with `Automatic_Upgrader_Skin`), and confirms the file exists, since core's
 * call fails silently; makes the folder moves; carries the restore's own
 * options into the staged options table, with a copy of the record saying the
 * rename happened; renames each table in a statement of its own, the
 * options table last (`Brawnbase_Restore_Staged_Tables::switch_in()` says
 * why not one for all); re-points the foreign keys the renames moved; moves the counters past the old copies and
 * counts what visitors added; puts back the live connection and the queued
 * window closes; drops the replaced PHP from the opcode cache; and calls
 * `maintenance_mode( false )`. Its work is the tables, the moves and the
 * foreign keys, each capped ({@see self::max_tables()}, {@see self::max_moves()}).
 *
 * **A death inside it** leaves `.maintenance`, which core ignores after
 * *"( time() - $upgrading ) >= 10 * MINUTE_IN_SECONDS"* (`load.php:443`), the
 * exposure core's own updater accepts. The next request's `plugins_loaded`
 * reads the record from whichever options table is live
 * ({@see self::recover()}): `closing` (the options table was not switched)
 * renames back any table that was, puts the folders back from the journal,
 * and leaves the database as it was;
 * `renamed` finishes. Every move is a whole entry's rename, so a half-moved
 * site has a folder missing, never half written, and core skips a plugin
 * whose file is missing (`wp_get_active_and_valid_plugins()`). The running
 * plugin is never moved, so it is there to finish.
 */
final class Brawnbase_Restore_Switch {

	use Brawnbase_Archive_Log;

	/**
	 * `{backup_id, stage, tables, counters}`: autoloaded while it exists.
	 */
	public const RECORD_OPTION = 'brawnbase_restore_switch';

	/**
	 * The writers' locks the switch holds ({@see self::hold_writers()}),
	 * `{state_since, state_at, check_in, renewed_at}`, written once each is
	 * taken or renewed and carried into the staged options table with them,
	 * so a request finishing a switch that stopped, from either options
	 * table, takes them over (`plans/phase_112.md` `112.15`). Its own row,
	 * not the record's, which `rename()` writes into the staged table once,
	 * before the renewals.
	 */
	public const WRITERS_OPTION = 'brawnbase_restore_switch_writers';

	/**
	 * What the switch carries over the import, `{window, identity}`: the
	 * queued window closes and {@see Brawnbase_Restore_Site_Identity::carry()},
	 * written into the staged options table beside the record and read once,
	 * when the switch finishes. Not autoloaded, unlike the record: the
	 * identity holds the backup run's own state, whose walk queue can be large
	 * (`plans/phase_112.md` `112.15`), and only the switch's last step reads it.
	 */
	public const CARRIED_OPTION = 'brawnbase_restore_switch_carried';

	/** The record as the live options table holds it until the rename. */
	public const STAGE_CLOSING = 'closing';

	/** The record as the staged options table holds it: live only once the rename happened. */
	public const STAGE_RENAMED = 'renamed';

	/** Finished: the site is open, and the next tick cleans up. */
	public const STAGE_REOPENED = 'reopened';

	/** The restore tick's lock (`Brawnbase_Restore_Orchestrator`), which recovery takes too. */
	public const LOCK_OPTION = 'brawnbase_restore_tick_lock';

	/** A put-back that left nothing installed: {@see self::roll_back_folders()}'s shape. */
	private const NOTHING_LEFT = array(
		'left_installed' => array(),
		'partial'        => array(),
	);

	private const DEFAULT_MAX_TABLES = 1000;

	private const DEFAULT_MAX_MOVES = 5000;

	private const DEFAULT_LOCK_WAIT_SECONDS = 5;

	/**
	 * How often the switch renews the writers' locks between its renames:
	 * well inside the minute after which a writer waiting for the plugin
	 * updates' lock takes it as a dead holder's.
	 */
	public const WRITERS_RENEW_SECONDS = 10;

	/**
	 * The `Retry-After` the cloud's refused request is sent: core's own, as
	 * `wp_maintenance()` sends it during maintenance
	 * ({@see self::refuse_the_clouds_request()}).
	 */
	private const RETRY_AFTER_SECONDS = 600;

	/**
	 * Whether this request is the switch, so its own `plugins_loaded` never
	 * mistakes it for one that died.
	 *
	 * @var bool
	 */
	private static bool $switching = false;

	/**
	 * The locks this request holds for the requests that write what the
	 * switch carries ({@see self::hold_writers()}), or null: the plugin
	 * updates' (when it was taken, and when last renewed; 0 when not had),
	 * the check-in's token ('' when not had), and when they were last
	 * renewed.
	 *
	 * @var array{state_since: int, state_at: int, check_in: string, renewed_at: int}|null
	 */
	private static ?array $writers = null;

	/**
	 * Loads what the switch uses. Not at the top of the file: every request
	 * loads this class to read whether a switch needs recovering, which costs
	 * nothing more while none does.
	 */
	private static function load(): void {
		require_once __DIR__ . '/class-brawnbase-restore-staged-tables.php';
		require_once __DIR__ . '/class-brawnbase-restore-swap.php';
		require_once __DIR__ . '/class-brawnbase-restore-code-comparison.php';
		require_once __DIR__ . '/class-brawnbase-restore-unpacker.php';
		require_once __DIR__ . '/class-brawnbase-restore-run-state.php';
		require_once __DIR__ . '/class-brawnbase-restore-window.php';
		require_once __DIR__ . '/class-brawnbase-restore-site-identity.php';
		require_once __DIR__ . '/class-brawnbase-restore-opcache.php';
		require_once __DIR__ . '/class-brawnbase-scratch-directory.php';
		require_once __DIR__ . '/class-brawnbase-tick-lock.php';
		require_once __DIR__ . '/class-brawnbase-plugin-update.php';
		require_once __DIR__ . '/class-brawnbase-check-in.php';
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';
	}

	/**
	 * The rows of the writers' locks this request holds
	 * ({@see self::hold_writers()}: `WP_Upgrader::create_lock()`'s and
	 * `Brawnbase_Tick_Lock`'s) and the switch's record of them, carried into
	 * the staged options table so those locks are still held, and still
	 * known, once it is live. The record last, as {@see self::renew_writers()}
	 * writes it after the rows: copied part-way, it is never newer than the
	 * rows it names, which `Brawnbase_Plugin_Update::take_over_state_lock()`
	 * relies on to tell the dead switch's row from a writer's
	 * (`/code-review high` round 8, `112.15`). A method, not a constant: PHP resolves
	 * every constant expression of a class at its first constant read, which
	 * every request makes before {@see self::load()} has loaded the two
	 * classes these name.
	 *
	 * @return list<string>
	 */
	private static function writers_carried(): array {
		$rows = array();

		if ( 0 !== ( self::$writers['state_since'] ?? 0 ) ) {
			$rows[] = Brawnbase_Plugin_Update::STATE_LOCK . '.lock';
		}

		if ( '' !== ( self::$writers['check_in'] ?? '' ) ) {
			$rows[] = Brawnbase_Check_In::LOCK_OPTION;
		}

		$rows[] = self::WRITERS_OPTION;

		return $rows;
	}

	/**
	 * The rows of the writers' locks this request does not hold, removed
	 * from the staged options table: copied, a row another request held as
	 * the copy was made would go live after that request freed it in the old
	 * table, and keep every writer waiting until it expired, ten minutes for
	 * the check-in's (`/code-review high`, `112.15`). The writer under way
	 * goes on without its lock in the restored table, as before `112.15`.
	 *
	 * @return list<string>
	 */
	private static function writers_dropped(): array {
		return array_values( array_diff( array( Brawnbase_Plugin_Update::STATE_LOCK . '.lock', Brawnbase_Check_In::LOCK_OPTION ), self::writers_carried() ) );
	}

	/**
	 * The most tables one switch renames.
	 */
	public static function max_tables(): int {
		/**
		 * Filters how many tables a full-site restore may switch in its one
		 * closed request.
		 *
		 * @param int $max Default 1000.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_switch_max_tables', self::DEFAULT_MAX_TABLES ) );
	}

	/**
	 * The most folder moves one switch makes.
	 */
	public static function max_moves(): int {
		/**
		 * Filters how many entries a full-site restore's journal may hold in
		 * its one closed request: each move of an uploads entry, a plugin,
		 * theme or must-use plugin, or another wp-content entry the backup
		 * holds (the site's aside, then the backup's in), each a `rename()`
		 * (`docs/adr/0129` § 5 and § *Amendment — 2026-12-15*).
		 *
		 * @param int $max Default 5000.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_switch_max_moves', self::DEFAULT_MAX_MOVES ) );
	}

	/**
	 * At the administrator's click: whether the switch could run here. The
	 * caps are checked against the live site, as an estimate of the backup's,
	 * and again before closing, against the backup's.
	 *
	 * @return true|WP_Error
	 */
	public static function preflight() {
		self::load();

		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( ! wp_is_writable( ABSPATH ) ) {
			return self::root_not_writable();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the site's own table list, at the administrator's click.
		$tables = count( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) );

		if ( $tables > self::max_tables() ) {
			return self::too_many_tables( $tables );
		}

		// `docs/adr/0129` and `plans/phase_112.md` `112.14`: each entry the
		// site has that a restore moves aside (in a plugin, theme or must-use
		// plugin folder, never a link, and each other entry at the top of
		// `wp-content`), as the swap reads them, as an estimate of the
		// backup's; and each uploads entry. Each moves twice at most (the
		// live one aside, the restored one in; one added since the backup
		// moves once, into the set-aside copy), as the switch counts them
		// ({@see self::run()}). An entry only the backup holds is not known
		// here, so `run()` counts the plan's own moves again before any.
		$listed  = is_dir( wp_get_upload_dir()['basedir'] ) ? scandir( wp_get_upload_dir()['basedir'] ) : false;
		$entries = 2 * ( false === $listed ? 0 : count( $listed ) - 2 ) + 2 * Brawnbase_Restore_Swap::entries_moved_aside( untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) );

		return $entries > self::max_moves() ? self::too_many_moves( $entries ) : true;
	}

	/**
	 * The closed request.
	 *
	 * @param array<string, mixed> $state      The restore's run state, its import done.
	 * @param array<int, string>   $kept_rules The exclusion rules fixed when the restore started.
	 * @return array{status: 'waiting'}|array{status: 'switched', replaced: array<string, int>, unlinked: int, files: list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}>}|array{status: 'failed', reason: string, message: string}
	 */
	public static function run( array $state, array $kept_rules ): array {
		self::load();

		// Another task's maintenance (a core update): core's call would delete
		// its file, so the switch waits for the next tick. Read as core reads
		// it, so a file core ignores (ten minutes old, left by an update that
		// died) is taken over as core's own updater would.
		if ( self::another_task_maintains() ) {
			return array( 'status' => 'waiting' );
		}

		$filesystem = Brawnbase_Restore_Swap::filesystem();

		if ( is_wp_error( $filesystem ) ) {
			return self::failed( 'files_not_moved', $filesystem->get_error_message() );
		}

		if ( ! wp_is_writable( ABSPATH ) ) {
			return self::failed( 'root_not_writable', self::root_not_writable()->get_error_message() );
		}

		// The tables this restore's own import made, never every staged table
		// under the prefix: an install whose prefix begins with this one's
		// may be importing its own. A run state saved before the import
		// recorded them reads them from the prefix.
		$staged = is_array( $state['staged_tables'] ?? null ) ? array_values( array_filter( $state['staged_tables'], 'is_string' ) ) : Brawnbase_Restore_Staged_Tables::staged_tables();
		$staged = array_values( array_intersect( $staged, Brawnbase_Restore_Staged_Tables::staged_tables() ) );
		$tables = array_values( array_filter( array_map( array( Brawnbase_Restore_Staged_Tables::class, 'live_name' ), $staged ), 'is_string' ) );

		if ( count( $tables ) > self::max_tables() ) {
			return self::failed( 'too_many_tables', self::too_many_tables( count( $tables ) )->get_error_message() );
		}

		self::$switching = true;

		try {
			if ( array() !== $tables ) {
				// Held, and recorded, before the switch plans, records itself or
				// closes the site: waiting for a writer under way keeps no
				// visitor out, moves no folder and leaves no record for other
				// requests to find, and they stay held until `finish()` has
				// written their options back (`plans/phase_112.md` `112.15`).
				// Unrecorded, a request finishing a switch that stops could
				// neither take nor free them, so nothing starts. A record left
				// with no switch's record beside it is a switch that stopped
				// before it recorded itself (this runs under the restore's
				// lock, as recovery does): its locks are taken over rather than
				// waited out (`/code-review high` round 7, `112.15`).
				$recorded      = Brawnbase_Fresh_Option::read( self::WRITERS_OPTION );
				self::$writers = self::hold_writers( is_array( $recorded ) ? $recorded : null, true, true );
				$db_error      = '';

				if ( ! self::save_writers( $db_error ) ) {
					self::log_archive_message( "restore: the record of the writers' locks was not saved, so the switch did not start" . ( '' === $db_error ? '.' : ": {$db_error}" ) );

					return self::failed( 'files_not_moved', __( 'The restore could not record its progress in the database. Nothing on this site was changed.', 'brawnbase' ) );
				}
			}

			return self::plan_and_close( $state, $kept_rules, $tables, $filesystem );
		} finally {
			self::$switching = false;
			self::release_writers();
		}
	}

	/**
	 * Whether another task's maintenance stands, read as core reads it
	 * (`wp_is_maintenance_mode()`). Its answer changes while a request runs:
	 * a core update may write `.maintenance` while the switch waits for a
	 * writer's lock, so each call reads the file again.
	 *
	 * @phpstan-impure
	 */
	private static function another_task_maintains(): bool {
		return wp_is_maintenance_mode();
	}

	/**
	 * {@see self::run()} once it holds the writers' locks: plans the folder
	 * moves, records the switch and closes the site.
	 *
	 * @param array<string, mixed> $state      The restore's run state.
	 * @param array<int, string>   $kept_rules The exclusion rules fixed when the restore started.
	 * @param array<int, string>   $tables     The live names of the staged tables.
	 * @param WP_Filesystem_Base   $filesystem The direct filesystem.
	 * @return array{status: 'waiting'}|array{status: 'switched', replaced: array<string, int>, unlinked: int, files: list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}>}|array{status: 'failed', reason: string, message: string}
	 */
	private static function plan_and_close( array $state, array $kept_rules, array $tables, WP_Filesystem_Base $filesystem ): array {
		$stuck_keys = Brawnbase_Restore_Staged_Tables::keys_that_cannot_follow( $tables );

		// The plugin updates' lock lasts a minute: renewed between the
		// planning's steps, so a slow plan never lets a writer take it as a
		// dead holder's before a folder moves (`/code-review high` round 6).
		self::renew_writers( false );

		if ( array() !== $stuck_keys ) {
			return self::failed(
				'keys_cannot_follow',
				sprintf(
					/* translators: %s: a list of database foreign keys, as table.key. */
					__( 'Nothing on this site was changed: these database links span more than one column, and the restore can only move single-column links between the restored tables: %s. Contact support.', 'brawnbase' ),
					implode( ', ', $stuck_keys )
				)
			);
		}

		$journal = null;

		// What the restored site uses, read from its staged options table:
		// the theme it must have, and the plugins and themes never set aside.
		$active = Brawnbase_Restore_Code_Comparison::restored_active();

		self::renew_writers( false );

		if ( array() !== ( $state['files_chain'] ?? array() ) ) {
			$journal = Brawnbase_Restore_Swap::plan(
				(string) $state['backup_id'],
				Brawnbase_Restore_Local_Paths::unpack_staging_dir( (string) $state['backup_id'] ),
				Brawnbase_Restore_Local_Paths::safety_snapshot_dir( (string) $state['backup_id'] ),
				array_values( array_merge( $kept_rules, array_filter( (array) ( $state['kept_from_live'] ?? array() ), 'is_string' ) ) ),
				is_array( $state['code_compared'] ?? null ) ? $state['code_compared'] : array(),
				! empty( $state['is_host_migration'] ),
				$active
			);

			self::renew_writers( false );

			if ( is_wp_error( $journal ) ) {
				return self::failed( 'files_not_moved', $journal->get_error_message() );
			}

			if ( count( $journal['moves'] ) > self::max_moves() ) {
				return self::failed( 'too_many_moves', self::too_many_moves( count( $journal['moves'] ) )->get_error_message() );
			}
		}

		$missing = Brawnbase_Restore_Code_Comparison::missing_theme( $active, self::restored_themes( $journal ) );

		if ( null !== $missing ) {
			// The journal is never saved on this path, so the message carries
			// the theme's refusal itself; a backup without the theme has none.
			$why = self::refusal_reason( $journal, $missing );

			return self::failed(
				'theme_missing',
				'' === $why
					? sprintf(
						/* translators: %s: a theme's folder name. */
						__( 'Nothing on this site was changed: the restored site uses the theme %s, which this site does not have, so its pages would show nothing. Install the theme on WordPress\'s Themes screen, then restore again.', 'brawnbase' ),
						$missing
					)
					: sprintf(
						/* translators: 1: a theme's folder name, 2: why the restore could not restore it, such as "The package could not be installed. No valid themes were found." */
						__( 'Nothing on this site was changed: the restored site uses the theme %1$s, which this site does not have and whose copy in the backup could not be restored (%2$s), so its pages would show nothing. Install the theme on WordPress\'s Themes screen, then restore again. The backup\'s copy of its files is in your Brawnbase dashboard.', 'brawnbase' ),
						$missing,
						$why
					)
			);
		}

		if ( null !== $journal ) {
			if ( ! Brawnbase_Restore_Swap::save( $journal ) ) {
				return self::failed( 'files_not_moved', __( 'The restore could not record its progress in the database. Nothing on this site was changed.', 'brawnbase' ) );
			}
		}

		$record = array(
			'backup_id' => (string) $state['backup_id'],
			'stage'     => self::STAGE_CLOSING,
			'tables'    => $tables,
			'counters'  => (array) ( $state['live_counters'] ?? array() ),
		);

		if ( ! ( update_option( self::RECORD_OPTION, $record, true ) || get_option( self::RECORD_OPTION ) === $record ) ) {
			Brawnbase_Restore_Swap::clear();

			return self::failed( 'files_not_moved', __( 'The restore could not record its progress in the database. Nothing on this site was changed.', 'brawnbase' ) );
		}

		return self::close_and_switch( $state, $tables, $journal, $filesystem, $record );
	}

	/**
	 * {@see self::run()} from the moment it closes the site.
	 *
	 * @param array<string, mixed>      $state      The restore's run state.
	 * @param array<int, string>        $tables     The live names of the staged tables.
	 * @param array<string, mixed>|null $journal    The planned folder moves, or null when none move.
	 * @param WP_Filesystem_Base        $filesystem The direct filesystem.
	 * @param array<string, mixed>      $record     The switch's record.
	 * @return array{status: 'waiting'}|array{status: 'switched', replaced: array<string, int>, unlinked: int, files: list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}>}|array{status: 'failed', reason: string, message: string}
	 */
	private static function close_and_switch( array $state, array $tables, ?array $journal, WP_Filesystem_Base $filesystem, array $record ): array {
		// Read again just before the site closes: a core update that closed
		// it during the lock wait or the planning keeps its file, and the
		// switch, which has moved nothing, waits for the next tick
		// (`/code-review high` rounds 5 and 6, `112.15`).
		if ( self::another_task_maintains() ) {
			delete_option( self::RECORD_OPTION );
			Brawnbase_Restore_Swap::clear();

			return array( 'status' => 'waiting' );
		}

		$upgrader = self::upgrader();
		$upgrader->maintenance_mode( true );

		// Core's call returns nothing and fails silently on a root it cannot
		// write; nothing has moved yet.
		if ( ! file_exists( ABSPATH . '.maintenance' ) ) {
			delete_option( self::RECORD_OPTION );
			Brawnbase_Restore_Swap::clear();

			return self::failed( 'root_not_writable', self::root_not_writable()->get_error_message() );
		}

		if ( null !== $journal ) {
			// The writers' locks are renewed between the moves: a long swap
			// outlasts the plugin updates' minute, after which a writer takes
			// that lock as a dead holder's.
			$journal = Brawnbase_Restore_Swap::run(
				$journal,
				$filesystem,
				true,
				static function (): void {
					self::renew_writers( false );
				}
			);

			if ( is_wp_error( $journal ) ) {
				$upgrader->maintenance_mode( false );
				delete_option( self::RECORD_OPTION );

				return self::failed( 'files_not_moved', $journal->get_error_message() );
			}

			self::renew_writers( false );
		}

		$error        = '';
		$carry_failed = false;

		if ( array() !== $tables ) {
			// The connection's options as they stand now the folders have
			// moved: `finish()` writes them back over the restored ones, and
			// the swap's own journal is among them
			// (`Brawnbase_Restore_Site_Identity::LINK_OPTIONS`). Taken when
			// the site closed, they held the journal as planned, so the
			// restored site kept a swap that read as still moving, and its
			// next restore was refused (the backup harness, 2026-12-01).
			$carried = array(
				'window'   => Brawnbase_Restore_Window::carry(),
				'identity' => Brawnbase_Restore_Site_Identity::carry( true ),
			);

			$renamed      = self::rename( $record, $state, $carried );
			$error        = $renamed['error'];
			$carry_failed = $renamed['carry_failed'];
		}

		if ( '' !== $error ) {
			// The database refused a table's rename, or a copy into the
			// restored options table before it: every table already switched
			// goes back, then the folders.
			$back = Brawnbase_Restore_Staged_Tables::switch_back( $tables );

			// Refused again: the old copies are the live site's tables, so
			// nothing goes on as if this switch had ended. The record stays
			// `closing`, the site stays in maintenance, and the next request's
			// recovery tries again, as after a request that died here.
			if ( '' !== $back ) {
				self::log_archive_message( "restore: the database would not put the tables back ({$back}); the next request tries again." );

				return array( 'status' => 'waiting' );
			}

			$left = null === $journal ? self::NOTHING_LEFT : self::roll_back_folders( $journal, $filesystem );

			$upgrader->maintenance_mode( false );
			delete_option( self::RECORD_OPTION );

			// The cloud's reason stays the one it words; the administrator
			// reads which step it was, and the log has the database's error.
			$failure = $carry_failed
				? __( 'The restore could not carry its own progress into the restored database, so this site\'s own files were restored.', 'brawnbase' )
				: __( 'The database would not switch to the restored tables, so this site\'s own files were restored.', 'brawnbase' );

			return self::failed( 'tables_not_switched', self::put_back_words( $failure, __( 'Try again later.', 'brawnbase' ), $left ) );
		}

		return self::finish( $record, $journal, $upgrader );
	}

	/**
	 * After a request that died inside the switch: puts the folders back
	 * (`closing`) or finishes (`renamed`), from whichever options table is
	 * live. Hooked early on `plugins_loaded`, and called by the restore tick.
	 * An ordinary request with no record pays nothing: the record is
	 * autoloaded, so its absence is read from the options already loaded.
	 */
	public static function recover(): void {
		$record = self::pending_record();

		if ( null === $record ) {
			return;
		}

		// `plans/phase_112.md` `112.7`'s guidelines pass: never on the cloud's
		// signed request, since nothing the cloud sends may move a restore
		// (review round 1's remote-administration finding). The next request
		// from the administrator, a visitor or WP-Cron finishes the switch or
		// puts it back. Only a token shaped as the cloud's: other plugins'
		// Bearer tokens (a headless front end's JWT) still recover it.
		$authorization = Brawnbase_Plugin::authorization_header();

		if ( null !== $authorization ) {
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-signed-request-verifier.php';

			if ( Brawnbase_Signed_Request_Verifier::is_shaped_as_the_clouds( $authorization ) ) {
				self::refuse_the_clouds_request();
			}
		}

		self::load();

		$token = Brawnbase_Tick_Lock::acquire( self::LOCK_OPTION );

		if ( null === $token ) {
			return;
		}

		try {
			// A visitor's request never waits for a writer's lock. WP-Cron's
			// does, as the restore tick does: it reaches this call on
			// `plugins_loaded`, before the tick runs, so a cron request that
			// did not wait here would finish the switch over a writer under
			// way and leave the tick nothing to wait for (`/code-review high`
			// round 6, `plans/phase_112.md` `112.15`).
			self::recover_within_lock( $record, wp_doing_cron() );
		} finally {
			Brawnbase_Tick_Lock::release( self::LOCK_OPTION, $token );
		}
	}

	/**
	 * The cloud's request while a switch waits to be finished or put back:
	 * answered as WordPress answers every request during maintenance
	 * (`wp_maintenance()`), a 503 with `Retry-After`, before anything reads
	 * the half-switched site. Core stops answering so after ten minutes
	 * (`wp_is_maintenance_mode()`); this answer lasts until a request that
	 * may move the switch has (`plans/phase_112.md` `112.7`). `wp_die()`
	 * does not return. Its words are not translated: only the cloud reads
	 * them, and this runs on `plugins_loaded`, before `after_setup_theme`,
	 * where WordPress 6.7 and later report loading a plugin's translations
	 * as too early (`_load_textdomain_just_in_time()`).
	 */
	private static function refuse_the_clouds_request(): void {
		if ( ! headers_sent() ) {
			header( 'Retry-After: ' . self::RETRY_AFTER_SECONDS );
		}

		wp_die(
			esc_html( 'Briefly unavailable while a restore finishes. Check back in a minute.' ),
			esc_html( 'Maintenance' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * {@see self::recover()}, from the restore tick, which holds its lock.
	 */
	public static function recover_holding_lock(): void {
		$record = self::pending_record();

		if ( null === $record ) {
			return;
		}

		self::load();
		self::recover_within_lock( $record, true );
	}

	/**
	 * The record of a switch that stopped before it reopened the site, or
	 * null: none, this request is the switch, or it finished.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function pending_record(): ?array {
		if ( self::$switching ) {
			return null;
		}

		$loaded = wp_load_alloptions();

		if ( ! isset( $loaded[ self::RECORD_OPTION ] ) ) {
			return null;
		}

		$record = get_option( self::RECORD_OPTION );

		return is_array( $record ) && self::STAGE_REOPENED !== ( $record['stage'] ?? null ) ? $record : null;
	}

	/**
	 * {@see self::recover()}'s work, with the restore's lock held.
	 *
	 * @param array<string, mixed> $record The switch's record.
	 * @param bool                 $wait   Whether to wait for a writer's lock held by a writer under way: from the restore tick and WP-Cron's requests, never from a visitor's.
	 */
	private static function recover_within_lock( array $record, bool $wait ): void {
		self::$switching = true;

		try {
			self::recover_switch( $record, $wait );
		} finally {
			self::$switching = false;
			self::release_writers();
		}
	}

	/**
	 * {@see self::recover_within_lock()}'s work.
	 *
	 * @param array<string, mixed> $record The switch's record.
	 * @param bool                 $wait   Whether to wait for a writer's lock ({@see self::recover_within_lock()}).
	 */
	private static function recover_switch( array $record, bool $wait ): void {

		$upgrader = self::upgrader();
		$journal  = Brawnbase_Restore_Swap::journal();
		$recorded = Brawnbase_Fresh_Option::read( self::WRITERS_OPTION );
		$recorded = is_array( $recorded ) ? $recorded : null;

		if ( self::STAGE_RENAMED === ( $record['stage'] ?? null ) ) {
			self::log_archive_message( 'restore: finishing a switch whose request stopped after the database was switched.' );
			self::$writers = self::hold_writers( $recorded, true, $wait );
			self::record_recovered_writers();
			self::finish( $record, null !== $journal && Brawnbase_Restore_Swap::STATE_SWAPPED === $journal['state'] ? $journal : null, $upgrader );

			return;
		}

		self::log_archive_message( 'restore: restoring the files of a switch whose request stopped before the database was switched.' );

		// Nothing is written back: the locks the switch that stopped still
		// holds are taken over only to be released when this ends.
		self::$writers = self::hold_writers( $recorded, false, false );
		self::record_recovered_writers();

		// The options table is renamed last, so a record saying `closing` may
		// still find other tables switched: they go back first. Refused, the
		// record stays, and the next request tries again: until every table is
		// back, an old copy is the live site's only copy of its table.
		$back = Brawnbase_Restore_Staged_Tables::switch_back( array_values( array_filter( (array) ( $record['tables'] ?? array() ), 'is_string' ) ) );

		if ( '' !== $back ) {
			self::log_archive_message( "restore: the database would not put the tables back ({$back}); the next request tries again." );

			return;
		}

		$filesystem = Brawnbase_Restore_Swap::filesystem( false );

		// A request that cannot change the files (WP-CLI run as another
		// account) puts nothing back: the record stays, as for tables that
		// would not switch back, and the next request that can, a visitor's
		// or the administrator's, finishes it. `.maintenance` stays too, but
		// core ignores it after ten minutes (`wp_is_maintenance_mode()`), so a
		// site no such request reaches by then serves the half-swapped files
		// until one does.
		if ( null !== $journal && is_wp_error( $filesystem ) ) {
			self::log_archive_message( 'restore: this request cannot change the files (' . $filesystem->get_error_code() . '); the next request that can restores them.' );

			return;
		}

		$left = null === $journal ? self::NOTHING_LEFT : self::roll_back_folders( $journal, $filesystem, false );

		$upgrader->maintenance_mode( false );
		delete_option( self::RECORD_OPTION );

		$state = Brawnbase_Restore_Run_State::get();

		if ( null !== $state ) {
			$state['phase']   = Brawnbase_Restore_Run_State::PHASE_CLEANING;
			$state['outcome'] = self::put_back_unworded( $left );
			Brawnbase_Restore_Run_State::save( $state );
		}
	}

	/**
	 * A switch put back with every folder in place, recorded without its
	 * words: recovery runs on `plugins_loaded`, before the theme loads, so
	 * that no theme's code reads a half-switched site, and core reports a
	 * plugin's translations loaded before `after_setup_theme` as too early
	 * (*"Translations should be loaded at the init action or later"*,
	 * `_load_textdomain_just_in_time()`). The restore tick, which runs later,
	 * words it ({@see self::outcome_words()}), as it words a switch the
	 * recovery finished (`plans/phase_112.md` `112.7d`, on brawnbase.site).
	 *
	 * A swap that could not be put back is recorded the same way, with what
	 * words it ({@see Brawnbase_Restore_Swap::stuck_error()}).
	 *
	 * @param array{left_installed: list<string>, partial: list<string>}|WP_Error $left What the put-back left, or why the folders could not all be put back.
	 * @return array{status: 'failed', reason: 'switch_interrupted', left_installed: list<string>, partial: list<string>}|array{status: 'failed', reason: 'switch_interrupted', stuck: array<string, mixed>}
	 */
	private static function put_back_unworded( array|WP_Error $left ): array {
		if ( is_wp_error( $left ) ) {
			self::log_archive_message( 'restore: the switch did not run (switch_interrupted), and its files could not all be restored.' );
			$data = $left->get_error_data();

			return array(
				'status' => 'failed',
				'reason' => 'switch_interrupted',
				'stuck'  => is_array( $data ) ? $data : array(),
			);
		}

		self::log_archive_message( 'restore: the switch did not run (switch_interrupted): its files are back.' );

		return array(
			'status'         => 'failed',
			'reason'         => 'switch_interrupted',
			'left_installed' => $left['left_installed'],
			'partial'        => $left['partial'],
		);
	}

	/**
	 * The words of an outcome recovery recorded without them
	 * ({@see self::put_back_unworded()}), or null for any other outcome.
	 *
	 * @param array<string, mixed> $outcome The restore's recorded outcome.
	 */
	public static function outcome_words( array $outcome ): ?string {
		if ( 'switch_interrupted' !== ( $outcome['reason'] ?? null ) || is_string( $outcome['message'] ?? null ) ) {
			return null;
		}

		if ( is_array( $outcome['stuck'] ?? null ) ) {
			return Brawnbase_Restore_Swap::stuck_error( $outcome['stuck'] )->get_error_message();
		}

		if ( ! is_array( $outcome['left_installed'] ?? null ) ) {
			return null;
		}

		return self::put_back_words(
			__( 'The restore stopped while it switched the site over, and this site\'s own files were restored.', 'brawnbase' ),
			__( 'Run the restore again.', 'brawnbase' ),
			array(
				'left_installed' => array_values( array_filter( $outcome['left_installed'], 'is_string' ) ),
				'partial'        => array_values( array_filter( (array) ( $outcome['partial'] ?? array() ), 'is_string' ) ),
			)
		);
	}

	/**
	 * The rename and what must survive it: the restore's own options are
	 * carried into the staged options table first, with the record saying
	 * the rename happened, so whichever table is live after a death says how
	 * far the switch got.
	 *
	 * @param array<string, mixed> $record  The switch's record.
	 * @param array<string, mixed> $state   The restore's run state.
	 * @param array<string, mixed> $carried What {@see self::finish()} writes back, `{window, identity}`.
	 * @return array{error: string, carry_failed: bool} The database's error, or '', and whether it was a copy into the staged options table that failed rather than a rename.
	 */
	private static function rename( array $record, array $state, array $carried ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$state['phase'] = Brawnbase_Restore_Run_State::PHASE_CLEANING;
		Brawnbase_Restore_Run_State::save( $state );

		$renamed          = $record;
		$renamed['stage'] = self::STAGE_RENAMED;

		$own_options = Brawnbase_Restore_Staged_Tables::carry_options(
			array(
				Brawnbase_Restore_Run_State::option_key(),
				Brawnbase_Restore_Swap::JOURNAL_OPTION,
				Brawnbase_Scratch_Directory::HELD_OPTION,
				Brawnbase_Restore_Opcache::OPTION,
				self::LOCK_OPTION,
				...self::writers_carried(),
			),
			self::writers_dropped()
		);

		$carry_failed = true;

		if ( ! $own_options ) {
			$error = self::not_carried( 'its own options', $wpdb->last_error );
		} elseif ( ! Brawnbase_Restore_Staged_Tables::carry_nonce_claims() ) {
			$error = self::not_carried( 'the used request tokens', $wpdb->last_error );
		} elseif ( ! Brawnbase_Restore_Staged_Tables::put_staged_option( self::CARRIED_OPTION, $carried, false ) ) {
			$error = self::not_carried( 'the link to Brawnbase', $wpdb->last_error );
		} elseif ( ! Brawnbase_Restore_Staged_Tables::put_staged_option( self::RECORD_OPTION, $renamed, true ) ) {
			$error = self::not_carried( 'its record', $wpdb->last_error );
		} else {
			$carry_failed = false;
			$error        = Brawnbase_Restore_Staged_Tables::switch_in(
				(array) $record['tables'],
				self::lock_wait_seconds(),
				static function (): void {
					// Renewed in the live options table, then copied again, so
					// the restored one goes live with rows as fresh, however
					// long the renames took.
					if ( self::renew_writers( false ) && ! Brawnbase_Restore_Staged_Tables::carry_options( self::writers_carried(), self::writers_dropped() ) ) {
						global $wpdb;

						self::log_archive_message( "restore: the renewed locks were not copied into the restored options table: {$wpdb->last_error}" );
					}
				}
			);

			if ( '' !== $error ) {
				self::log_archive_message( "restore: the database refused the switch: {$error}" );
			} else {
				// The restored options table holds the row as it was carried.
				self::renew_writers( true );
			}
		}

		if ( '' !== $error ) {
			// The run state goes back to waiting for the switch: the folders
			// are put back by the caller, and the next tick fails the restore
			// from the outcome it records.
			$state['phase'] = Brawnbase_Restore_Run_State::PHASE_SWITCHING;
			Brawnbase_Restore_Run_State::save( $state );
		}

		return array(
			'error'        => $error,
			'carry_failed' => $carry_failed,
		);
	}

	/**
	 * After the rename (or a switch with no tables): the foreign keys, the
	 * counters, the live connection, the opcode cache, and the site reopened.
	 *
	 * @param array<string, mixed>      $record   The switch's record.
	 * @param array<string, mixed>|null $journal  The swapped journal, or null when no folder moved.
	 * @param WP_Upgrader               $upgrader Core's upgrader, for its maintenance mode.
	 * @return array{status: 'switched', replaced: array<string, int>, unlinked: int, files: list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}>}
	 */
	private static function finish( array $record, ?array $journal, WP_Upgrader $upgrader ): array {
		// Everything cached was the old database's.
		wp_cache_flush();

		$replaced = array();
		$unlinked = 0;

		if ( array() !== (array) ( $record['tables'] ?? array() ) ) {
			// The writers wait for the write-back below: their locks are
			// renewed between the foreign keys' and counters' statements, as
			// between the renames, and once more before it.
			$renew     = static function (): void {
				self::renew_writers( false );
			};
			$unlinked  = Brawnbase_Restore_Staged_Tables::repoint_foreign_keys( $renew );
			$counters  = Brawnbase_Restore_Staged_Tables::carry_counters( (array) ( $record['counters'] ?? array() ), $renew );
			$replaced  = $counters['replaced'];
			$unlinked += $counters['failed'];

			self::renew_writers( true );

			// A switch that 1.6.0 began, and that stopped after the rename,
			// carried them in its record.
			$carried  = get_option( self::CARRIED_OPTION );
			$carried  = is_array( $carried ) ? $carried : (array) ( $record['carried'] ?? array() );
			$identity = Brawnbase_Restore_Site_Identity::carried_from( $carried['identity'] ?? null );
			$window   = Brawnbase_Restore_Window::carried_from( $carried['window'] ?? null );

			if ( null !== $identity ) {
				Brawnbase_Restore_Site_Identity::restore( $identity );
			}

			if ( null !== $window ) {
				Brawnbase_Restore_Window::restore_carried( $window );
			}

			delete_option( self::CARRIED_OPTION );

			// A check-in the switch's own hold on its lock turned away owed
			// one in the options table the rename set aside, so the debt went
			// with it. Owed again here, once whatever is owed is in place: one
			// more check-in, which a restore's outcome wants anyway.
			Brawnbase_Check_In::owe();

			// Every backup's dump holds the archive tick's lock, taken by the
			// tick that dumped it (`105.9q`); no archive tick works during a
			// restore.
			require_once __DIR__ . '/class-brawnbase-archive-orchestrator.php';
			Brawnbase_Tick_Lock::clear( Brawnbase_Archive_Orchestrator::LOCK_OPTION );
		}

		// Written back: the writers go on, and nothing needs the record of
		// their locks. Before the reopened record, which recovery passes
		// over, so a request that dies after it leaves neither behind.
		self::release_writers();

		if ( null !== $journal ) {
			Brawnbase_Restore_Unpacker::forget_restored_code( (string) $record['backup_id'], $journal );
		}

		// `112.6b`: what each plugin and theme became, and what the restore
		// left as the site has it.
		$files = null === $journal ? array() : Brawnbase_Restore_Swap::report_rows( $journal['report'] ?? null );

		$reopened           = $record;
		$reopened['stage']  = self::STAGE_REOPENED;
		$reopened['result'] = array(
			'replaced' => $replaced,
			'unlinked' => $unlinked,
			'files'    => $files,
		);
		update_option( self::RECORD_OPTION, $reopened, true );

		$upgrader->maintenance_mode( false );

		return array(
			'status'   => 'switched',
			'replaced' => $replaced,
			'unlinked' => $unlinked,
			'files'    => $files,
		);
	}

	/**
	 * Puts every moved folder back, from the journal.
	 *
	 * @param array<string, mixed> $journal    The journal.
	 * @param WP_Filesystem_Base   $filesystem The direct filesystem.
	 * @param bool                 $worded     False for a refusal without words, for recovery ({@see Brawnbase_Restore_Swap::run()}).
	 * @return array{left_installed: list<string>, partial: list<string>}|WP_Error The plugins and themes the backup added, which stay installed (`112.6b`, D3), and those core was installing when it stopped, which may be incomplete; or why the folders could not all be put back.
	 */
	private static function roll_back_folders( array $journal, WP_Filesystem_Base $filesystem, bool $worded = true ): array|WP_Error {
		if ( Brawnbase_Restore_Swap::STATE_STUCK === $journal['state'] ) {
			return Brawnbase_Restore_Swap::stuck_error( $journal, $worded );
		}

		$journal['state'] = Brawnbase_Restore_Swap::STATE_ROLLING_BACK;
		Brawnbase_Restore_Swap::save( $journal );

		$put_back = Brawnbase_Restore_Swap::run( $journal, $filesystem, $worded );

		if ( is_wp_error( $put_back ) && Brawnbase_Restore_Swap::STATE_STUCK === ( Brawnbase_Restore_Swap::journal()['state'] ?? null ) ) {
			return $put_back;
		}

		if ( is_wp_error( $put_back ) ) {
			Brawnbase_Restore_Swap::clear();
		}

		$data = is_wp_error( $put_back ) ? $put_back->get_error_data() : null;

		if ( ! is_array( $data ) ) {
			return self::NOTHING_LEFT;
		}

		return array(
			'left_installed' => array_values( array_filter( (array) ( $data['left_installed'] ?? array() ), 'is_string' ) ),
			'partial'        => array_values( array_filter( (array) ( $data['partial'] ?? array() ), 'is_string' ) ),
		);
	}

	/**
	 * A put-back switch's words: what happened, which plugins and themes core
	 * was installing when it stopped and may be incomplete, then that nothing
	 * changed or which the backup added stay (`112.6b`, D3), then what to do,
	 * as {@see Brawnbase_Restore_Swap::failure_message()} words a put-back swap.
	 *
	 * @param string                                                              $happened What happened.
	 * @param string                                                              $next     What to do next.
	 * @param array{left_installed: list<string>, partial: list<string>}|WP_Error $left    What the put-back left, or why the folders could not all be put back.
	 */
	private static function put_back_words( string $happened, string $next, array|WP_Error $left ): string {
		// Stuck: the folders are not all back, so nothing here says they are.
		if ( is_wp_error( $left ) ) {
			return $left->get_error_message();
		}

		$partial_words = Brawnbase_Restore_Swap::partial_words( $left['partial'] );
		$left_words    = Brawnbase_Restore_Swap::left_installed_words( $left['left_installed'] );
		$nothing       = '' === $partial_words && '' === $left_words ? __( 'Nothing on this site was changed.', 'brawnbase' ) : '';

		return implode(
			' ',
			array_filter(
				array( $happened, $partial_words, $nothing, $left_words, $next ),
				static fn ( string $sentence ): bool => '' !== $sentence
			)
		);
	}

	/**
	 * Core's upgrader, loaded and used as its automatic updater does from cron.
	 */
	private static function upgrader(): WP_Upgrader {
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		return new WP_Upgrader( new Automatic_Upgrader_Skin() );
	}

	/**
	 * How long the rename waits for the tables' locks.
	 */
	private static function lock_wait_seconds(): int {
		/**
		 * Filters how long a full-site restore's switch waits for the tables'
		 * locks before it gives up and puts the files back.
		 *
		 * @param int $seconds Default 5.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_switch_lock_wait_seconds', self::DEFAULT_LOCK_WAIT_SECONDS ) );
	}

	/**
	 * Holds the locks of the requests that write options the switch carries
	 * and {@see self::finish()} writes back
	 * (`Brawnbase_Restore_Site_Identity::LINK_OPTIONS`): the plugin updates'
	 * queues, written under `Brawnbase_Plugin_Update::STATE_LOCK`, and the
	 * check-in's state and the settings screen's mark, written under
	 * `Brawnbase_Check_In::LOCK_OPTION`. During maintenance their writes come
	 * from WP-CLI's cron, which runs past `.maintenance`; each now waits for
	 * its lock, rather than landing in the old options table or under the
	 * write-back (`plans/phase_112.md` `112.15`). A lock that stays held, by
	 * a writer under way or one that died, is gone without, as before, and
	 * logged. `$recorded` is what a switch that stopped recorded
	 * ({@see self::WRITERS_OPTION}): each lock it still holds is taken over,
	 * and only those when `$take` is false.
	 *
	 * @param array<string, mixed>|null $recorded What a switch that stopped recorded, or null.
	 * @param bool                      $take     Whether to take a lock the record does not hold.
	 * @param bool                      $wait     Whether to wait for a lock held by a writer under way.
	 * @return array{state_since: int, state_at: int, check_in: string, renewed_at: int}
	 */
	private static function hold_writers( ?array $recorded, bool $take, bool $wait ): array {
		// The check-in's lock first: a check-in takes the plugin updates'
		// lock while it holds its own (`mark_reported()`), so the switch
		// takes them in that order, and a check-in under way ends with both
		// free (`/code-review high`, `112.15`).
		$held     = (string) ( $recorded['check_in'] ?? '' );
		$check_in = Brawnbase_Tick_Lock::renew( Brawnbase_Check_In::LOCK_OPTION, $held ) ? $held : '';

		if ( '' === $check_in && $take ) {
			// As long as a check-in waits for another, past its call to the
			// cloud and its answer applied: three seconds, the plugin
			// updates' wait, gave up on most check-ins under way.
			$check_in = (string) Brawnbase_Check_In::take_lock( $wait );

			if ( '' === $check_in ) {
				self::log_archive_message( 'restore: a check-in kept its lock, so the switch carries its state without it.' );
			}
		}

		$since = (int) ( $recorded['state_since'] ?? 0 );
		$at    = Brawnbase_Plugin_Update::take_over_state_lock( $since, (int) ( $recorded['state_at'] ?? 0 ) );

		if ( 0 === $at && $take ) {
			$since = Brawnbase_Plugin_Update::take_state_lock( $wait );
			$at    = $since;

			if ( 0 === $since ) {
				self::log_archive_message( 'restore: the plugin updates\' lock stayed held, so the switch carries their options without it.' );
			}
		}

		return array(
			'state_since' => 0 === $at ? 0 : $since,
			'state_at'    => $at,
			'check_in'    => $check_in,
			'renewed_at'  => time(),
		);
	}

	/**
	 * Records the writers' locks a request finishing a switch that stopped
	 * now holds ({@see self::save_writers()}), as {@see self::run()} does
	 * before it starts: a lock taken anew, or taken over and dated anew,
	 * would otherwise stay recorded as the stopped switch's until the first
	 * renewal, and a request that dies before it would leave the next one
	 * unable to take them over (`/code-review high` round 8, `112.15`). The
	 * switch is under way already, so a record that does not land is logged,
	 * not a reason to stop.
	 */
	private static function record_recovered_writers(): void {
		$db_error = '';

		if ( ! self::save_writers( $db_error ) ) {
			self::log_archive_message( "restore: the record of the writers' locks was not saved, so a request finishing this switch may wait for them: {$db_error}" );
		}
	}

	/**
	 * Dates the writers' locks now, so a writer waiting for one does not take
	 * it as a dead holder's (the plugin updates' after a minute, the
	 * check-in's after its ten): every {@see self::WRITERS_RENEW_SECONDS}
	 * between the renames, and `$now` where the restored options table has
	 * just gone live and before the write-back. Then records them
	 * ({@see self::save_writers()}), after the rows, so a record is never
	 * later than the rows it names.
	 *
	 * @param bool $now Whether to renew them whenever they were last renewed.
	 * @return bool Whether they were renewed.
	 */
	private static function renew_writers( bool $now ): bool {
		$writers = self::$writers;

		if ( null === $writers || ( 0 === $writers['state_since'] && '' === $writers['check_in'] ) ) {
			return false;
		}

		if ( ! $now && time() - $writers['renewed_at'] < self::WRITERS_RENEW_SECONDS ) {
			return false;
		}

		$at = 0 === $writers['state_since'] ? 0 : Brawnbase_Plugin_Update::renew_state_lock( $writers['state_since'], $writers['state_at'] );

		if ( 0 !== $writers['state_since'] && 0 === $at ) {
			self::log_archive_message( 'restore: the plugin updates\' lock was taken as stale, so the switch writes their options back without it.' );
		}

		$check_in = $writers['check_in'];

		if ( '' !== $check_in && ! Brawnbase_Tick_Lock::renew( Brawnbase_Check_In::LOCK_OPTION, $check_in ) ) {
			self::log_archive_message( 'restore: the check-in\'s lock was taken as stale, so the switch writes its state back without it.' );
			$check_in = '';
		}

		self::$writers = array(
			'state_since' => 0 === $at ? 0 : $writers['state_since'],
			'state_at'    => $at,
			'check_in'    => $check_in,
			'renewed_at'  => time(),
		);

		// Renewed whether or not the record lands: the record only lets a
		// request finishing a switch that stopped take the locks over, and
		// one too old for that waits out their rows instead, where a switch
		// that stopped renewing would lose them while it works
		// (`/code-review high`, `112.15`).
		$db_error = '';

		if ( ! self::save_writers( $db_error ) ) {
			self::log_archive_message( "restore: the record of the writers' locks was not saved, so a request finishing this switch may wait for them: {$db_error}" );
		}

		return true;
	}

	/**
	 * Records the writers' locks this request holds in the live options
	 * table ({@see self::WRITERS_OPTION}).
	 *
	 * @param string $db_error Set to `$wpdb->last_error` straight after the write, before the read that checks it clears it.
	 * @return bool Whether the row holds them.
	 */
	private static function save_writers( string &$db_error = '' ): bool {
		global $wpdb;

		$writers = self::$writers;

		if ( null === $writers ) {
			return false;
		}

		if ( update_option( self::WRITERS_OPTION, $writers, false ) ) {
			return true;
		}

		$db_error = $wpdb->last_error;

		return Brawnbase_Fresh_Option::read( self::WRITERS_OPTION ) === $writers;
	}

	/**
	 * Releases the writers' locks a switch that stopped recorded
	 * ({@see self::WRITERS_OPTION}), each only while its row is still that
	 * switch's, and forgets the record: for a restore that ends without
	 * another switch to take them over. Its record alone deleted, the
	 * check-in's row would keep every check-in waiting out its ten minutes
	 * (`/code-review high` round 8, `112.15`). Called under the restore's
	 * lock, as the switch and its recovery run.
	 */
	public static function release_recorded_writers(): void {
		self::load();

		$recorded = Brawnbase_Fresh_Option::read( self::WRITERS_OPTION );

		if ( is_array( $recorded ) && null === self::$writers ) {
			self::$writers = array(
				'state_since' => (int) ( $recorded['state_since'] ?? 0 ),
				'state_at'    => (int) ( $recorded['state_at'] ?? 0 ),
				'check_in'    => (string) ( $recorded['check_in'] ?? '' ),
				'renewed_at'  => (int) ( $recorded['renewed_at'] ?? 0 ),
			);
		}

		self::release_writers();
		delete_option( self::WRITERS_OPTION );
	}

	/**
	 * Releases the writers' locks this request holds, each only while it is
	 * still this request's, and forgets the record of them.
	 */
	private static function release_writers(): void {
		$writers       = self::$writers;
		self::$writers = null;

		if ( null === $writers ) {
			return;
		}

		Brawnbase_Plugin_Update::release_state_lock_held( $writers['state_since'], $writers['state_at'] );

		if ( '' !== $writers['check_in'] ) {
			Brawnbase_Tick_Lock::release( Brawnbase_Check_In::LOCK_OPTION, $writers['check_in'] );
		}

		delete_option( self::WRITERS_OPTION );
	}

	/**
	 * The error {@see self::rename()} returns when one of the rows it carries
	 * into the staged options table did not land, logged with the database's
	 * own error and naming what failed, since each has its own cause
	 * (`plans/phase_112.md` `112.15`).
	 *
	 * @param string $what     What did not land.
	 * @param string $db_error `$wpdb->last_error` after it.
	 * @return string The error, never ''.
	 */
	private static function not_carried( string $what, string $db_error ): string {
		$error = "could not carry {$what} into the restored options table" . ( '' === $db_error ? '' : ": {$db_error}" );

		self::log_archive_message( "restore: {$error}." );

		return $error;
	}

	/**
	 * A failed switch's answer.
	 *
	 * @param string $reason  Why, for the result.
	 * @param string $message What the administrator reads.
	 * @return array{status: 'failed', reason: string, message: string}
	 */
	private static function failed( string $reason, string $message ): array {
		self::log_archive_message( "restore: the switch did not run ({$reason}): {$message}" );

		return array(
			'status'  => 'failed',
			'reason'  => $reason,
			'message' => $message,
		);
	}

	/**
	 * The refusal when WordPress cannot write its own root.
	 */
	private static function root_not_writable(): WP_Error {
		return new WP_Error( 'brawnbase_restore_root_not_writable', __( 'WordPress cannot write to its own folder, so it cannot show its maintenance page while the restore switches the site over. Nothing on this site was changed. Ask your host to let WordPress write its own files, then restore again.', 'brawnbase' ) );
	}

	/**
	 * The refusal for more tables than one switch renames.
	 *
	 * @param int $count How many.
	 */
	private static function too_many_tables( int $count ): WP_Error {
		return new WP_Error(
			'brawnbase_restore_too_many_tables',
			sprintf(
				/* translators: 1: how many database tables, 2: the most a restore switches. */
				__( 'This site has %1$d database tables, more than the %2$d a restore can switch over at once. Nothing on this site was changed. Contact support.', 'brawnbase' ),
				$count,
				self::max_tables()
			)
		);
	}

	/**
	 * The theme folders a planned swap puts back, for the theme check.
	 *
	 * @param array<string, mixed>|null $journal The planned swap, or null when no files move.
	 * @return list<string>
	 */
	private static function restored_themes( ?array $journal ): array {
		return array_values( array_filter( (array) ( $journal['restored_themes'] ?? array() ), 'is_string' ) );
	}

	/**
	 * Why the plan refused to put back a theme folder, from its row in the
	 * result, read in each of the site's theme folders (never a plugin of the
	 * same name), or '' when it holds none (the backup has no such theme).
	 *
	 * @param array<string, mixed>|null $journal The plan.
	 * @param string                    $theme   The theme's folder name.
	 */
	private static function refusal_reason( ?array $journal, string $theme ): string {
		self::load();

		$paths = array();

		foreach ( Brawnbase_Restore_Swap::item_roots( untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) ) as $root ) {
			if ( Brawnbase_Restore_Item_Installer::KIND_THEME === $root['kind'] ) {
				$paths[] = 'wp-content/' . $root['path'] . '/' . $theme;
			}
		}

		foreach ( (array) ( $journal['report'] ?? array() ) as $row ) {
			if ( is_array( $row ) && Brawnbase_Restore_Swap::REPORT_REFUSED === ( $row['status'] ?? null ) && in_array( (string) ( $row['path'] ?? '' ), $paths, true ) && '' !== (string) ( $row['reason'] ?? '' ) ) {
				return (string) $row['reason'];
			}
		}

		return '';
	}

	/**
	 * The refusal for more folder moves than one switch makes.
	 *
	 * @param int $count How many.
	 */
	private static function too_many_moves( int $count ): WP_Error {
		return new WP_Error(
			'brawnbase_restore_too_many_moves',
			sprintf(
				/* translators: 1: how many file moves, 2: the most a restore makes. */
				__( 'Restoring this site\'s files takes %1$d moves, more than the %2$d a restore makes at once. Nothing on this site was changed. Contact support.', 'brawnbase' ),
				$count,
				self::max_moves()
			)
		);
	}
}
