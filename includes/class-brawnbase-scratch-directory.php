<?php
/**
 * Where backups and restores stage their files: one protected folder under uploads, in a folder named for the plugin.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_112.md` `112.1` (audit F4), `112.5` and `112.5b` (review
 * round 2). Backups and restores stage raw database dumps and zips while they
 * run. They used to stage in `get_temp_dir()`, usually `/tmp`: outside the
 * WordPress installation, and, on a host whose accounts share `/tmp`,
 * readable by other accounts. Then they staged in a folder under `wp-content`,
 * which round 2 refused for a plugin that does not need it.
 *
 * Now every run stages in one folder, `<uploads>/brawnbase/staging-<secret>/`
 * ({@see self::base()}), as the review asks: *"you must save the data in the
 * uploads directory, resolved at runtime with wp_upload_dir() (never a
 * hard-coded path), creating a folder there with the slug of your plugin as
 * name. If the data is not meant to be public, it must be protected from
 * direct access."* A backup's files and a full-site restore's downloads,
 * unpacked tree, snapshot and opcode-cache list are all in it.
 *
 * - **A full-site restore holds the folder it resolved.** `_wp_upload_dir()`
 *   reads the `upload_path` and `siteurl` options, which the restore's database
 *   import replaces, so asked again after the import it could name another
 *   folder than the one holding the run's files. The restore resolves the
 *   folder once, at the administrator's click, and holds it
 *   ({@see self::hold()}) in {@see self::HELD_OPTION}, which
 *   `Brawnbase_Restore_Site_Identity` carries across the import, until the run
 *   ends ({@see self::release()}). Every request in that time reads the held
 *   folder; a backup resolves it in the request.
 * - **Its name carries a secret**, 16 random hex characters chosen on first
 *   use and kept in an option ({@see self::OPTION}), so it cannot be guessed
 *   from outside. The import carries that option too. It is drawn again
 *   after a full-site restore completes and on disconnect
 *   ({@see self::redraw()}, `plans/phase_105.md` `105.10` R3), so a name
 *   held in a backup, or known while the site was connected to the account
 *   it left, no longer leads to the folder.
 * - **The folder named for the plugin and the staging folder are each created
 *   with their parent's mode, never writable by every account** (core's
 *   `wp_mkdir_p()`, then the world-write bit removed where the host allows),
 *   with an `index.php` and deny rules, as is every working folder
 *   {@see self::ensure()} makes in them, so a web server that lists or serves
 *   folders shows nothing. The unpacked tree and the
 *   snapshot are copies of the site's own `wp-content`, protected by the deny
 *   rules of the staging folder around them, never given files of their own
 *   that the swap would carry into `wp-content`.
 * - **On every use each folder must be a real folder owned by PHP's own user
 *   or by the account that owns `wp-content`**, never a symlink, or the run
 *   refuses to stage there ({@see self::ensure()}).
 * - **Backups never capture the folder named for the plugin and restores never
 *   replace it**: it is one of `Brawnbase_Archive_Exclusions`' built-in rules,
 *   and the swap of `wp-content` walks into `uploads` and leaves it where it is
 *   (`Brawnbase_Restore_Swap`).
 * - **An uploads folder that is not on this server's disk is refused**: a
 *   basedir another plugin's `upload_dir` filter points at remote storage
 *   (`s3://…`) would send the site's raw database dump there.
 *
 * 1.3.1 and earlier kept a full-site restore's files in
 * `wp-content/brawnbase-scratch-<secret>/` ({@see self::LEGACY_PREFIX}), and
 * 1.2.1 and earlier in `get_temp_dir()` and the site root. This version never
 * writes there, so it never removes what they left either: round 2 lists
 * *"to wp-content or to paths outside the WordPress installation"* among the
 * places a plugin must never write, and no public install ever ran those
 * versions (`plans/phase_112.md` `112.6d`). A folder 1.3.1 left in
 * `wp-content` is only kept out of backups ({@see self::exclusion_rules()}).
 *
 * The `brawnbase_archive_working_directory` and
 * `brawnbase_restore_working_directory` filters still move the working
 * folders; the ownership and symlink checks apply wherever they are.
 */
final class Brawnbase_Scratch_Directory {

	/** {@see self::draw()}: the secret was drawn now. */
	private const DRAWN = 'drawn';

	/** {@see self::draw()}: put off, since a run uses the folder. */
	private const IN_USE = 'in_use';

	/** {@see self::draw()}: put off, since a tick held its lock. */
	private const BUSY = 'busy';

	/** The option holding the folder name's secret part. `uninstall.php` removes it, and the folder, by this name. */
	public const OPTION = 'brawnbase_scratch_directory';

	/**
	 * Set while the folder name's secret is due to be drawn again: from the
	 * moment a redraw is asked for until one is drawn, so it stays set while
	 * a run uses the folder or a tick's lock puts the redraw off
	 * ({@see self::redraw()}). {@see self::DUE} once set, {@see self::WAITED}
	 * once a capture held back by it has had its one chained retry
	 * ({@see self::mark_waited()}).
	 */
	public const REDRAW_DUE_OPTION = 'brawnbase_scratch_redraw_due';

	/** {@see self::REDRAW_DUE_OPTION}: a redraw is due. */
	private const DUE = '1';

	/** {@see self::REDRAW_DUE_OPTION}: a redraw is due, and a capture it held back has been chained once. */
	private const WAITED = 'waited';

	/**
	 * Set when a redraw draws a new name, and deleted only once every staging
	 * folder but the current one has been emptied ({@see self::empty_left_behind()}),
	 * so an emptying cut short (a request's time limit, a fatal) is finished
	 * by the next tick rather than left under a name the account the site
	 * left could know (`/code-review high` of `plans/phase_105.md` `105.9dm`).
	 * Its value is the draw's own token, so an emptying never clears the mark
	 * a later draw set.
	 */
	public const LEFT_BEHIND_OPTION = 'brawnbase_scratch_left_behind';

	/** The staging folder a full-site restore resolved when it started, held until it ends ({@see self::hold()}). */
	public const HELD_OPTION = 'brawnbase_restore_staging';

	/** The folder under uploads named with the plugin's slug, as WordPress.org's review asks (round 2, `plans/phase_112.md` `112.5`). */
	public const UPLOADS_FOLDER = 'brawnbase';

	/** The start of the staging folder's name, inside {@see self::UPLOADS_FOLDER}. */
	public const PREFIX = 'staging-';

	/** The files {@see self::protect()} writes into each folder, which a folder may hold and still be removed as empty. */
	private const PROTECTION_FILES = array( '.htaccess', 'web.config', 'index.php' );

	/** The start of the folder 1.3.1 and earlier kept at the top of `wp-content`; a restore never moves or restores a top-level entry that starts with it. */
	public const LEGACY_PREFIX = 'brawnbase-scratch-';

	/**
	 * The held folder, once read in this request: the import replaces the
	 * option mid-tick, and every read after it in that tick must agree with
	 * the ones before.
	 *
	 * @var string|null
	 */
	private static $held = null;

	/**
	 * The staging folder, with a trailing slash: the one a full-site restore
	 * holds while it runs, otherwise `<uploads>/brawnbase/staging-<secret>/`,
	 * resolved now with `wp_upload_dir( null, false )`, which does not create
	 * the month folder a media upload would. Building the path never fails;
	 * {@see self::ensure()} refuses one that is not on this server's disk.
	 */
	public static function base(): string {
		return self::held() ?? self::resolve();
	}

	/**
	 * {@see self::base()}, or null when it is not on this server's disk, for
	 * readers that only look (the exclusion rules, Site Health, uninstall),
	 * so none of them reaches remote storage.
	 */
	public static function base_or_null(): ?string {
		$base = self::base();

		return self::is_local( $base ) ? $base : null;
	}

	/**
	 * The folder named for the plugin, `<uploads>/brawnbase/`, with a trailing
	 * slash: the staging folder's parent.
	 *
	 * @param string $base The staging folder, with a trailing slash.
	 */
	public static function folder_of( string $base ): string {
		return trailingslashit( dirname( untrailingslashit( $base ) ) );
	}

	/**
	 * Resolves the staging folder now and holds it until {@see self::release()},
	 * for a full-site restore, whose import replaces the options
	 * `wp_upload_dir()` reads. True once it is stored.
	 *
	 * @throws RuntimeException When the uploads folder is not on this server's disk.
	 */
	public static function hold(): bool {
		self::$held = null;

		$base = self::resolve();

		if ( ! self::is_local( $base ) ) {
			throw new RuntimeException( 'Refused to stage: this site\'s uploads folder is not a folder on this server\'s disk.' );
		}

		$stored = update_option( self::HELD_OPTION, $base, false ) || get_option( self::HELD_OPTION ) === $base;

		if ( $stored ) {
			self::$held = $base;
		}

		return $stored;
	}

	/**
	 * Lets the staging folder be resolved again: the end of a full-site
	 * restore, and every tick that finds none running.
	 */
	public static function release(): void {
		self::$held = null;

		if ( false !== get_option( self::HELD_OPTION ) ) {
			delete_option( self::HELD_OPTION );
		}
	}

	/**
	 * The held folder, or null when no full-site restore holds one. A value
	 * that is not a staging folder's path is ignored.
	 */
	public static function held(): ?string {
		if ( null !== self::$held ) {
			return self::$held;
		}

		$stored = get_option( self::HELD_OPTION );

		if ( ! is_string( $stored ) || 1 !== preg_match( '#^(/|[A-Za-z]:/).*/' . preg_quote( self::UPLOADS_FOLDER, '#' ) . '/' . preg_quote( self::PREFIX, '#' ) . '[0-9a-f]{16}/$#', $stored ) || str_contains( $stored, '/../' ) ) {
			return null;
		}

		self::$held = $stored;

		return $stored;
	}

	/**
	 * The staging folder resolved now from `wp_upload_dir()`.
	 */
	private static function resolve(): string {
		$uploads = wp_upload_dir( null, false );

		return trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . self::UPLOADS_FOLDER . '/' . self::PREFIX . self::suffix() . '/';
	}

	/**
	 * Whether `$path` is an absolute path on this server's disk: never remote
	 * storage another plugin's `upload_dir` filter points at (`s3://…`), which
	 * would receive the site's raw database dump.
	 *
	 * @param string $path The path.
	 */
	public static function is_local( string $path ): bool {
		return ! str_contains( $path, '://' ) && 1 === preg_match( '#^(/|[A-Za-z]:/)#', $path );
	}

	/**
	 * The exclusion rules that keep the plugin's folders out of backups and in
	 * place through a restore, relative to the site's root as every rule is
	 * (`wp-content/…`): the folder named for the plugin, when it is under
	 * `wp-content` (the walker reads nothing else), and each folder 1.3.1 kept
	 * at the top of `wp-content` that is still there.
	 *
	 * @return list<string>
	 */
	public static function exclusion_rules(): array {
		$rules = array();

		foreach ( self::legacy_folders() as $folder ) {
			$rules[] = 'wp-content/' . basename( $folder );
		}

		$relative = self::folder_under_content();

		if ( null !== $relative ) {
			$rules[] = 'wp-content/' . $relative;
		}

		return $rules;
	}

	/**
	 * The folder named for the plugin relative to `wp-content`
	 * (`uploads/brawnbase`), or null when the uploads folder is elsewhere (the
	 * `UPLOADS` constant, `upload_path`) or cannot be resolved.
	 */
	public static function folder_under_content(): ?string {
		$base = self::base_or_null();

		if ( null === $base ) {
			return null;
		}

		$content = trailingslashit( self::content_dir() );
		$folder  = untrailingslashit( self::folder_of( $base ) );

		return str_starts_with( $folder, $content ) ? substr( $folder, strlen( $content ) ) : null;
	}

	/**
	 * Creates `$dir` if needed and returns it, once it is a real folder owned
	 * by PHP's user and protected. A folder in the staging folder has the
	 * folder named for the plugin and the staging folder checked too. Throws
	 * rather than stage anywhere else: every caller runs inside a tick that
	 * records the failure and tries again, or turns it into a refusal.
	 *
	 * @param string $dir An absolute folder path, with or without its trailing slash.
	 * @return string The folder, with a trailing slash.
	 *
	 * @throws RuntimeException When a folder is a symlink, is not PHP's own, or cannot be created or written.
	 */
	public static function ensure( string $dir ): string {
		$dir = trailingslashit( wp_normalize_path( $dir ) );

		if ( ! self::is_local( $dir ) ) {
			throw new RuntimeException( 'Refused to stage in ' . esc_html( $dir ) . ': it is not a folder on this server\'s disk.' );
		}

		$base = self::base_or_null();

		if ( null !== $base && str_starts_with( $dir, $base ) ) {
			self::ensure_one( self::folder_of( $base ) );

			if ( $dir !== $base ) {
				self::ensure_one( $base );
			}
		}

		self::ensure_one( $dir );

		return $dir;
	}

	/**
	 * Removes every staging folder, with whatever an interrupted run left in it,
	 * the folder named for the plugin once nothing but its protection is
	 * left, and the options
	 * naming them (`uninstall.php`). A symlink in a folder's place is left
	 * alone, since what it points at is not this plugin's.
	 *
	 * A restore's snapshot (`restore-snapshot-…`) is never removed, nor the
	 * folder's protection around it: one left there is a swap that could not
	 * be put back, or a copy kept because something did not go back, and can
	 * be the only copy of the site's previous files (`plans/phase_112.md`
	 * `112.1g`, `/code-review high`). Nor is the option naming the folder
	 * while one is there, so Site Health still lists it if the plugin is
	 * installed again (`112.3`, `/code-review high`).
	 *
	 * The caller runs this last: anything after it that reads `base()` would
	 * pick a new name and save it again.
	 */
	public static function remove(): void {
		delete_option( self::REDRAW_DUE_OPTION );
		delete_option( self::LEFT_BEHIND_OPTION );

		if ( false === get_option( self::OPTION ) ) {
			self::release();

			return;
		}

		$base = self::base_or_null();
		$kept = false;

		foreach ( self::staging_folders() as $path ) {
			$kept = self::clear( $path ) || $kept;
		}

		if ( null !== $base ) {
			self::remove_if_only_protection( untrailingslashit( self::folder_of( $base ) ) );
		}

		self::release();

		if ( ! $kept ) {
			delete_option( self::OPTION );
		}
	}

	/**
	 * Draws the folder name's secret again (`plans/phase_105.md` `105.10`,
	 * R3): after a full-site restore completes, and on disconnect. The folder
	 * the old name named is emptied as {@see self::remove()} empties it,
	 * keeping only a restore's snapshots and their protection, and is gone
	 * once nothing else was in it; it is never renamed. The next use makes
	 * the folder under the new name.
	 *
	 * A run that uses the folder keeps it: a full-site restore holds it, or a
	 * backup's or restore's run state stores paths into it. Then the redraw
	 * is only marked due ({@see self::REDRAW_DUE_OPTION}), and the first tick
	 * to end once no run uses it draws it ({@see self::redraw_if_due()}). A pending
	 * opcode-cache list ({@see Brawnbase_Restore_Opcache}) never puts it
	 * off: only a web request drains the list, which on a site run from the
	 * command line may not come for weeks, so the list stays where it is,
	 * the only thing left in the old folder until it is drained
	 * ({@see self::empty_left_behind()}, `/code-review high` of
	 * `plans/phase_105.md` `105.9dm`).
	 *
	 * The incremental backup's baseline manifest is in the folder too, so the
	 * next backup after a redraw walks every file
	 * (`Brawnbase_Archive_Baseline::due_for_full_baseline()`).
	 *
	 * A tick that holds its lock may be about to store its run's state, so
	 * the check and the new secret are made under both ticks' locks, the
	 * backup's and the restore's: a tick holding either puts the redraw off
	 * too. The caller names the lock it already holds, which is not taken
	 * again. The redraw is marked due before the locks are tried, so the tick
	 * that held one draws it once it lets go ({@see self::redraw_if_due()},
	 * at every tick's end). Under the locks every option it judges by is read
	 * as its row holds it, not as this request read it before: another
	 * request may have stored a run's state or drawn a name in between, and
	 * a redraw another request drew since this one was asked for is not
	 * drawn twice.
	 *
	 * The old folder is marked ({@see self::LEFT_BEHIND_OPTION}) and emptied
	 * at the end of the next tick, with no lock held
	 * ({@see self::at_tick_end()}): never under the locks, so no tick is
	 * turned away for as long as it takes, and never in a person's request (a
	 * disconnect, a restore's click), whose work must not grow with what the
	 * folder holds (`AGENTS.md` § *Engineering Principles*). The mark stays
	 * until the folder is empty, so an emptying cut short is finished by the
	 * tick after (`/code-review high` of `plans/phase_105.md` `105.9dm`).
	 *
	 * Afterwards this request reads the name as its row holds it: another
	 * request may have drawn it meanwhile.
	 *
	 * @param string $held_lock The tick lock the caller holds, or '' for none.
	 * @return bool Whether the secret was drawn now.
	 */
	public static function redraw( string $held_lock = '' ): bool {
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';

		$drawn = self::DRAWN === self::draw( $held_lock, true );

		Brawnbase_Fresh_Option::forget_cached( self::OPTION );

		return $drawn;
	}

	/**
	 * {@see self::redraw()}, when one is due: at every backup tick's and
	 * restore tick's end, once its lock is free ({@see self::at_tick_end()});
	 * as a backup starts, under its tick's lock; and at a full-site restore's
	 * click. Reads the mark as its row holds it, since the request that set
	 * it is another, and afterwards the name, which another request may have
	 * drawn meanwhile.
	 *
	 * @param string $held_lock     The tick lock the caller holds, or '' for none.
	 * @param bool   $runs_hold_off Whether a run that uses the folder holds the
	 *                              caller back too: a backup about to start,
	 *                              which waits for a restore in flight as it
	 *                              waits for a lock. A restore's click goes
	 *                              on, so a backup in flight never keeps a
	 *                              site from its restore.
	 * @return bool False while a redraw is due that a tick's lock, or with
	 *              `$runs_hold_off` a run, kept from being drawn: a run about
	 *              to start then waits, rather than stage under the old name.
	 *              True when none was due or it was drawn; without
	 *              `$runs_hold_off`, also when a run uses the folder (the
	 *              redraw waits for that run's end, and the run keeps its
	 *              folder).
	 */
	public static function redraw_if_due( string $held_lock = '', bool $runs_hold_off = false ): bool {
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';

		if ( false === Brawnbase_Fresh_Option::read( self::REDRAW_DUE_OPTION ) ) {
			$may_go = true;
		} else {
			$drawn  = self::draw( $held_lock, false );
			$may_go = self::DRAWN === $drawn || ( self::IN_USE === $drawn && ( ! $runs_hold_off || ! self::run_in_flight() ) );
		}

		Brawnbase_Fresh_Option::forget_cached( self::OPTION );

		return $may_go;
	}

	/**
	 * At the end of every backup tick and restore tick, once its lock is
	 * free: draws a redraw that is due ({@see self::redraw_if_due()}), then
	 * empties what earlier draws left behind ({@see self::LEFT_BEHIND_OPTION}).
	 *
	 * A capture the redraw held back is chained again by the draw
	 * ({@see self::draw()}); the tick spawns it as it ends
	 * (`Brawnbase_Work_Runner::spawn_if_pending()`).
	 */
	public static function at_tick_end(): void {
		self::redraw_if_due();
		self::empty_left_behind();
	}

	/**
	 * Whether a capture that a due redraw held back ({@see self::redraw_if_due()}
	 * returned false) may still chain its next tick: once per due redraw
	 * ({@see self::mark_waited()}, once a tick was chained). The tick whose
	 * lock held the redraw off draws it as it ends, so the chained tick
	 * normally finds it drawn; a lock or a run that stays (a tick that died,
	 * kept until its time-to-live) leaves the capture to WP-Cron's next event
	 * and the cloud's drive, rather than a tick and a check-in with the cloud
	 * per spawn until it lapses (`/code-review high` of `plans/phase_105.md`
	 * `105.9dm`).
	 */
	public static function may_chain_wait(): bool {
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';

		return self::DUE === Brawnbase_Fresh_Option::read( self::REDRAW_DUE_OPTION );
	}

	/**
	 * Records that a held-back capture chained its one tick
	 * ({@see self::may_chain_wait()}).
	 */
	public static function mark_waited(): void {
		if ( self::DUE === get_option( self::REDRAW_DUE_OPTION ) ) {
			update_option( self::REDRAW_DUE_OPTION, self::WAITED, false );
		}
	}

	/**
	 * Draws the secret if it may ({@see self::redraw()}).
	 *
	 * A capture the redraw held back that has had its one chained tick
	 * ({@see self::mark_waited()}) is chained again once the redraw is drawn,
	 * whichever request draws it (a tick's end, a restore's click, a
	 * disconnect): its event is made due now, and a tick's end also spawns
	 * WP-Cron for it (`Brawnbase_Work_Runner::spawn_if_pending()`); from a
	 * click, WP-Cron's next request runs it. Its chained tick was spawned
	 * as the tick that turned it away ended, often while the tick whose lock
	 * put the redraw off still ran, so only the draw knows the capture may
	 * start. Otherwise it would wait for WP-Cron's next five-minute event on
	 * a site the cloud cannot drive (`/code-review high` of
	 * `plans/phase_105.md` `105.9dm`). Not
	 * when the capture itself draws it, under the backup's lock: it starts
	 * in that tick.
	 *
	 * @param string $held_lock The tick lock the caller holds, or '' for none.
	 * @param bool   $mark      Whether to mark the redraw due first; false when the caller read it due.
	 * @return string {@see self::DRAWN}, {@see self::IN_USE} or {@see self::BUSY}.
	 */
	private static function draw( string $held_lock, bool $mark ): string {
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';

		if ( $mark && false === Brawnbase_Fresh_Option::read( self::REDRAW_DUE_OPTION ) ) {
			update_option( self::REDRAW_DUE_OPTION, self::DUE, false );
		}

		// A run that uses the folder puts it off without a lock taken.
		if ( self::run_in_flight() ) {
			return self::IN_USE;
		}

		require_once __DIR__ . '/class-brawnbase-tick-lock.php';
		require_once __DIR__ . '/class-brawnbase-archive-orchestrator.php';
		require_once __DIR__ . '/class-brawnbase-restore-switch.php';

		$taken  = array();
		$waited = false;

		foreach ( array( Brawnbase_Archive_Orchestrator::LOCK_OPTION, Brawnbase_Restore_Switch::LOCK_OPTION ) as $lock ) {
			if ( $lock === $held_lock ) {
				continue;
			}

			$token = Brawnbase_Tick_Lock::acquire( $lock );

			if ( null === $token ) {
				break;
			}

			$taken[ $lock ] = $token;
		}

		try {
			if ( count( $taken ) + ( '' === $held_lock ? 0 : 1 ) < 2 ) {
				return self::BUSY;
			}

			// Another request drew a new name since this redraw was asked for.
			if ( false === Brawnbase_Fresh_Option::read( self::REDRAW_DUE_OPTION ) ) {
				return self::DRAWN;
			}

			if ( self::run_in_flight() ) {
				return self::IN_USE;
			}

			if ( false !== Brawnbase_Fresh_Option::read( self::OPTION ) ) {
				update_option( self::LEFT_BEHIND_OPTION, bin2hex( random_bytes( 8 ) ), false );
				update_option( self::OPTION, bin2hex( random_bytes( 8 ) ), false );
			}

			$waited = self::WAITED === Brawnbase_Fresh_Option::read( self::REDRAW_DUE_OPTION );

			delete_option( self::REDRAW_DUE_OPTION );
		} finally {
			foreach ( $taken as $lock => $token ) {
				Brawnbase_Tick_Lock::release( $lock, $token );
			}
		}

		if ( $waited && Brawnbase_Archive_Orchestrator::LOCK_OPTION !== $held_lock ) {
			require_once __DIR__ . '/class-brawnbase-archive-cron.php';
			require_once __DIR__ . '/class-brawnbase-work-runner.php';

			Brawnbase_Work_Runner::continue_soon( Brawnbase_Archive_Cron::HOOK );
		}

		return self::DRAWN;
	}

	/**
	 * Empties every staging folder but the current one, as {@see self::remove()}
	 * empties them (a restore's snapshots and their protection stay), once a
	 * redraw has left one behind ({@see self::LEFT_BEHIND_OPTION}); called
	 * at a tick's end with no tick lock held ({@see self::at_tick_end()}).
	 * The mark goes only if no redraw set it again while the folders were
	 * emptied, and only once no folder it left keeps an opcode-cache list
	 * waiting for a web request ({@see Brawnbase_Restore_Opcache::pending_list()}):
	 * the list and the protection around it stay, so a later tick empties the
	 * folder once the list is drained.
	 *
	 * With no lock held, another request may draw a name and start a run
	 * under it while this one empties: each folder is checked against the
	 * names as their rows hold them just before it is emptied, never against
	 * the name read once at the start, so a run's folder is never taken
	 * (`/code-review high` of `plans/phase_105.md` `105.9dm`). A name drawn
	 * after that check is a new one, whose folder this request never listed.
	 */
	private static function empty_left_behind(): void {
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';

		$mark = Brawnbase_Fresh_Option::read( self::LEFT_BEHIND_OPTION );

		if ( false === $mark ) {
			return;
		}

		Brawnbase_Fresh_Option::forget_cached( self::OPTION );

		$base = self::base_or_null();

		if ( null === $base ) {
			return;
		}

		require_once __DIR__ . '/class-brawnbase-restore-opcache.php';

		Brawnbase_Fresh_Option::forget_cached( Brawnbase_Restore_Opcache::OPTION );

		$list    = Brawnbase_Restore_Opcache::pending_list();
		$waiting = false;

		foreach ( self::staging_folders() as $path ) {
			if ( self::named_now( $path ) ) {
				continue;
			}

			$keeps_list = null !== $list && dirname( $list ) === $path;
			$waiting    = $waiting || $keeps_list;

			self::clear( $path, $keeps_list ? Brawnbase_Restore_Opcache::LIST_NAME : '' );
		}

		if ( ! $waiting && Brawnbase_Fresh_Option::read( self::LEFT_BEHIND_OPTION ) === $mark ) {
			delete_option( self::LEFT_BEHIND_OPTION );
		}
	}

	/**
	 * Whether `$path`, a staging folder without its trailing slash, is the one
	 * the name names, or the one a full-site restore holds, as their rows
	 * hold them now ({@see self::empty_left_behind()}).
	 *
	 * @param string $path The folder.
	 * @phpstan-impure
	 */
	private static function named_now( string $path ): bool {
		Brawnbase_Fresh_Option::forget_cached( self::OPTION );

		$held = Brawnbase_Fresh_Option::read( self::HELD_OPTION );

		foreach ( array( self::resolve(), is_string( $held ) ? $held : '', (string) self::$held ) as $named ) {
			if ( '' !== $named && untrailingslashit( $named ) === $path ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a run still uses the staging folder (see {@see self::redraw()}):
	 * a full-site restore holds it, or a backup's or restore's run state
	 * stores paths into it, read as the rows hold them: called again under
	 * the ticks' locks, since a tick may have stored its run's state since
	 * this request first read it. A hold this request took itself stands as
	 * taken.
	 *
	 * @phpstan-impure
	 */
	private static function run_in_flight(): bool {
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';
		require_once __DIR__ . '/class-brawnbase-archive-run-state.php';
		require_once __DIR__ . '/class-brawnbase-restore-run-state.php';

		foreach ( array( self::HELD_OPTION, Brawnbase_Archive_Run_State::OPTION_KEY, Brawnbase_Restore_Run_State::OPTION_KEY ) as $option ) {
			Brawnbase_Fresh_Option::forget_cached( $option );
		}

		return null !== self::held()
			|| null !== Brawnbase_Archive_Run_State::get()
			|| null !== Brawnbase_Restore_Run_State::get();
	}

	/**
	 * Empties one staging folder of everything but a restore's snapshots,
	 * the file `$keep` names and the protection around them, and removes it
	 * when it holds neither. A symlink in its place is left alone.
	 *
	 * @param string $path The folder, without a trailing slash.
	 * @param string $keep A file name in it to keep, or '' for none.
	 * @return bool Whether a snapshot or `$keep` kept the folder.
	 */
	private static function clear( string $path, string $keep = '' ): bool {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return false;
		}

		require_once __DIR__ . '/class-brawnbase-restore-local-paths.php';

		if ( '' === $keep && array() === self::snapshots_in( $path ) ) {
			Brawnbase_Restore_Local_Paths::remove_directory_recursive( $path );

			return false;
		}

		$entries = scandir( $path );

		foreach ( false === $entries ? array() : array_diff( $entries, array( '.', '..', $keep ), self::PROTECTION_FILES ) as $entry ) {
			if ( ! str_starts_with( $entry, 'restore-snapshot-' ) ) {
				Brawnbase_Restore_Local_Paths::remove_directory_recursive( $path . '/' . $entry );
				wp_delete_file( $path . '/' . $entry );
			}
		}

		return true;
	}

	/**
	 * Removes `$path` when it holds nothing but the files
	 * {@see self::protect()} wrote, so another plugin's file is never taken
	 * with it.
	 *
	 * @param string $path The folder, without a trailing slash.
	 */
	private static function remove_if_only_protection( string $path ): void {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return;
		}

		$entries = scandir( $path );

		if ( false === $entries || array() !== array_diff( $entries, array( '.', '..' ), self::PROTECTION_FILES ) ) {
			return;
		}

		Brawnbase_Restore_Local_Paths::remove_directory_recursive( $path );
	}

	/**
	 * Every restore snapshot in the staging folders, as a path, or none before
	 * the folder has a name (this never names it). Read with `scandir()`, never `glob()`:
	 * a site whose path holds `[`, `*` or `?` would match nothing, and
	 * `remove()` would then take the folder, snapshot and all
	 * (`plans/phase_112.md` `112.3`, `/code-review high`).
	 *
	 * @return list<string>
	 */
	public static function snapshots(): array {
		if ( false === get_option( self::OPTION ) ) {
			return array();
		}

		$found = array();

		foreach ( self::staging_folders() as $folder ) {
			$found = array_merge( $found, self::snapshots_in( $folder ) );
		}

		return $found;
	}

	/**
	 * Every folder a restore's snapshot can be in: each staging folder in the
	 * folder named for the plugin, the current one and any an earlier name
	 * left a snapshot in ({@see self::redraw()}), without its trailing slash,
	 * or none when the staging folder is not on this server's disk.
	 *
	 * @return list<string>
	 */
	private static function staging_folders(): array {
		$base = self::base_or_null();

		return null === $base ? array() : self::entries_in( self::folder_of( $base ), self::PREFIX, '', true );
	}

	/**
	 * Whether `$path`, without a trailing slash, is one of this site's staging
	 * folders ({@see self::staging_folders()}): the current one, or one an
	 * earlier name named that is still there. Never a link.
	 *
	 * @param string $path The folder.
	 */
	public static function is_staging_folder( string $path ): bool {
		return ! is_link( $path ) && in_array( $path, self::staging_folders(), true );
	}

	/**
	 * {@see self::snapshots()} in one folder, none when it is a link.
	 *
	 * @param string $path The folder, without a trailing slash.
	 * @return list<string>
	 */
	public static function snapshots_in( string $path ): array {
		return is_link( $path ) ? array() : self::entries_in( $path, 'restore-snapshot-', '', true );
	}

	/**
	 * Every folder at the top of `wp-content` whose name starts with
	 * {@see self::LEGACY_PREFIX}, which only 1.3.1 and earlier made, never a
	 * link.
	 *
	 * @return list<string>
	 */
	private static function legacy_folders(): array {
		return array_values(
			array_filter(
				self::entries_in( self::content_dir(), self::LEGACY_PREFIX, '', true ),
				static function ( string $path ): bool {
					return ! is_link( $path );
				}
			)
		);
	}

	/**
	 * The entries of `$folder` whose names start with `$prefix` and end with
	 * `$suffix`, as paths. Read with `scandir()`, never `glob()`: a pattern
	 * built from a site path that holds `[`, `*` or `?` matches nothing
	 * (`plans/phase_112.md` `112.3`, `/code-review high`).
	 *
	 * @param string $folder       The folder, with or without a trailing slash.
	 * @param string $prefix       What each name starts with; never empty.
	 * @param string $suffix       What each name ends with.
	 * @param bool   $folders_only Whether to leave out what is not a folder.
	 * @return list<string>
	 */
	public static function entries_in( string $folder, string $prefix, string $suffix = '', bool $folders_only = false ): array {
		$folder  = untrailingslashit( $folder );
		$entries = is_dir( $folder ) && is_readable( $folder ) ? scandir( $folder ) : false;
		$found   = array();

		foreach ( false === $entries ? array() : $entries as $entry ) {
			$path = $folder . '/' . $entry;

			if ( strlen( $entry ) >= strlen( $prefix ) + strlen( $suffix ) && str_starts_with( $entry, $prefix ) && str_ends_with( $entry, $suffix ) && ( ! $folders_only || is_dir( $path ) ) ) {
				$found[] = $path;
			}
		}

		return $found;
	}

	/**
	 * {@see self::ensure()} for one folder.
	 *
	 * @param string $dir An absolute folder path with a trailing slash.
	 *
	 * @throws RuntimeException When the folder cannot be used.
	 */
	private static function ensure_one( string $dir ): void {
		$path = untrailingslashit( $dir );

		if ( is_link( $path ) ) {
			throw new RuntimeException( 'Refused to stage in ' . esc_html( $path ) . ': it is a symbolic link.' );
		}

		if ( ! file_exists( $path ) ) {
			wp_mkdir_p( $path );
		}

		// Read again: another account could have put a link in its place.
		if ( ! self::is_real_folder( $path ) ) {
			throw new RuntimeException( 'Refused to stage in ' . esc_html( $path ) . ': it is not a folder this site created.' );
		}

		$php_user = self::php_user( $dir );

		if ( false === $php_user ) {
			throw new RuntimeException( 'Refused to stage in ' . esc_html( $path ) . ': this site cannot write there.' );
		}

		if ( ! self::is_trusted_owner( fileowner( $path ), $php_user, self::content_owner() ) ) {
			throw new RuntimeException( 'Refused to stage in ' . esc_html( $path ) . ': another account owns it.' );
		}

		// `wp_mkdir_p()` gives a folder its parent's mode, so one made in a
		// folder anyone may write (a shared `/tmp`, through the working
		// directory filters) would be open to every account on the host.
		$mode = fileperms( $path );

		if ( false !== $mode && 0 !== ( $mode & 0002 ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- voted (plans/phase_112.md 112.1): WP_Filesystem is not available to a cron tick on a host that writes through FTP, and wp_mkdir_p() itself calls chmod() for the same reason.
			@chmod( $path, $mode & 0755 );
		}

		self::protect( $dir );
	}

	/**
	 * PHP's own user, read from a new file PHP creates in `$dir` with core's
	 * `wp_tempnam()` and removes at once, or false when PHP cannot write
	 * there. A new file each time, so its owner is always this request's,
	 * whoever wrote there before (`/code-review high`, `112.1`).
	 *
	 * @param string $dir The folder, with a trailing slash.
	 * @return int|false
	 */
	private static function php_user( string $dir ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$probe = wp_tempnam( 'brawnbase-owner', $dir );

		clearstatcache( true, $probe );

		$owner = ! is_link( $probe ) && is_file( $probe ) ? fileowner( $probe ) : false;

		if ( file_exists( $probe ) || is_link( $probe ) ) {
			wp_delete_file( $probe );
		}

		return $owner;
	}

	/**
	 * Whether the folder's owner may be trusted with the site's dumps: PHP's
	 * own user, or the account that owns `wp-content`, which can already
	 * change every file of the site. Any other owner is another account.
	 *
	 * @param int|false $folder_owner The folder's owner.
	 * @param int|false $php_user     PHP's user, read from a file PHP wrote.
	 * @param int|false $site_owner   `wp-content`'s owner.
	 */
	public static function is_trusted_owner( $folder_owner, $php_user, $site_owner ): bool {
		if ( false === $folder_owner ) {
			return false;
		}

		return $folder_owner === $php_user || $folder_owner === $site_owner;
	}

	/**
	 * `wp-content`, normalised, without its trailing slash.
	 */
	private static function content_dir(): string {
		// WordPress always defines `WP_CONTENT_DIR`; the fallback is core's own
		// default, for code loaded outside a full WordPress boot.
		return untrailingslashit( wp_normalize_path( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content' ) );
	}

	/**
	 * `wp-content`'s owner, or false when it cannot be read.
	 *
	 * @return int|false
	 */
	private static function content_owner() {
		$content = self::content_dir();

		clearstatcache( true, $content );

		return file_exists( $content ) ? fileowner( $content ) : false;
	}

	/**
	 * Whether `$path` is a folder and not a symbolic link, read fresh.
	 *
	 * @param string $path The folder, without its trailing slash.
	 */
	private static function is_real_folder( string $path ): bool {
		clearstatcache( true, $path );

		return ! is_link( $path ) && is_dir( $path );
	}

	/**
	 * Writes the files that keep a web server from listing or serving the
	 * folder, where they are missing: the deny rules through core's own
	 * `insert_with_markers()` for Apache and LiteSpeed, as WordPress writes
	 * its rewrite rules; a `web.config` for IIS through core's own
	 * `iis7_add_rewrite_rule()`, as WordPress writes its IIS rules
	 * (`plans/phase_112.md` `112.6d`); and an empty `index.php`.
	 *
	 * Round 2: *"If the data is not meant to be public, it must be protected
	 * from direct access."* UpdraftPlus 1.26.16, the current release, writes
	 * a `web.config` into its own folder beside its `.htaccess` and
	 * `index.html` (`class-updraftplus.php`, `backups_dir_location()`: `<deny
	 * users="*" />`). Ours is a rewrite rule answering every request in the
	 * folder 403, the one kind of rule core writes. An IIS without the URL
	 * Rewrite module, which WordPress's own IIS rules need too, refuses to
	 * read the file and serves nothing from the folder either.
	 *
	 * @param string $dir The folder, with a trailing slash.
	 */
	private static function protect( string $dir ): void {
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			if ( ! function_exists( 'insert_with_markers' ) ) {
				require_once ABSPATH . 'wp-admin/includes/misc.php';
			}

			insert_with_markers( $dir . '.htaccess', 'Brawnbase', array( 'Require all denied', 'Deny from all' ) );
		}

		if ( ! file_exists( $dir . 'web.config' ) ) {
			if ( ! function_exists( 'iis7_add_rewrite_rule' ) ) {
				require_once ABSPATH . 'wp-admin/includes/misc.php';
			}

			iis7_add_rewrite_rule( $dir . 'web.config', '<rule name="Brawnbase deny" stopProcessing="true"><match url=".*" /><action type="CustomResponse" statusCode="403" statusReason="Forbidden" statusDescription="Forbidden" /></rule>' );
		}

		if ( ! file_exists( $dir . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- voted (plans/phase_112.md 112.1): WordPress has no function that writes a file without WP_Filesystem, which a cron tick on a host that writes through FTP cannot use; core's own wp_upload_bits() writes files the same way.
			file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * The folder name's secret part: chosen once, kept in {@see self::OPTION}
	 * and unguessable from outside (this class's docblock). Two first uses at
	 * once agree, since only the first one's `add_option()` stores its pick.
	 */
	private static function suffix(): string {
		$stored = get_option( self::OPTION );

		if ( is_string( $stored ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $stored ) ) {
			return $stored;
		}

		$picked = bin2hex( random_bytes( 8 ) );

		if ( add_option( self::OPTION, $picked, '', false ) ) {
			return $picked;
		}

		$stored = get_option( self::OPTION );

		if ( is_string( $stored ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $stored ) ) {
			return $stored;
		}

		// An unreadable value: replaced, since nothing can be staged under it.
		update_option( self::OPTION, $picked, false );

		return $picked;
	}
}
