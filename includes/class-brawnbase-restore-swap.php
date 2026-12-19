<?php
/**
 * The full-site restore's swap of `wp-content`, entry by entry, journaled.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';
require_once __DIR__ . '/class-brawnbase-archive-exclusions.php';
require_once __DIR__ . '/class-brawnbase-scratch-directory.php';
require_once __DIR__ . '/class-brawnbase-restore-local-paths.php';
require_once __DIR__ . '/class-brawnbase-restore-item-installer.php';
require_once __DIR__ . '/class-brawnbase-restore-code-comparison.php';

/**
 * `plans/phase_112.md` `112.1g` (Vote 25's conditions, Vote 35) and `112.5b`.
 * Until 1.2.1 the restore unpacked the backup's files beside `wp-content`, in
 * the site root, and swapped the whole folder with two `rename()` calls.
 * WordPress.org's review: plugins must never write *"to their own plugin
 * folder and only under certain exceptions to the site root, to wp-content or
 * to paths outside the WordPress installation"*, and data a plugin cannot keep
 * in the database or the media library goes *"in the uploads directory,
 * resolved at runtime with wp_upload_dir() … creating a folder there with the
 * slug of your plugin as name"* (review round 2). Now:
 *
 * - **The unpacked tree and the pre-restore snapshot live in the staging
 *   folder** (`Brawnbase_Scratch_Directory`), `uploads/brawnbase/staging-…/`,
 *   and `wp-content` itself is never moved.
 * - **The uploads folder's entries are swapped** (`112.6b`): the live one
 *   to the snapshot first, the restored one into place second.
 * - **So is each plugin and theme folder the backup holds** (`docs/adr/0129`,
 *   `112.11b`), in `themes/`, in `WP_PLUGIN_DIR` wherever it sits inside
 *   `wp-content`, and in a theme or plugin folder registered inside uploads
 *   ({@see self::item_roots()}): the site's copy aside into the snapshot,
 *   the backup's own into place, put back from the journal on a failure,
 *   never through core's upgrader. WordPress.org, 2026-12-11: *"A genuine
 *   restoration of the site's backed-up files as part of backup
 *   functionality may be acceptable … It is whether the operation restores
 *   the site's actual backed-up files rather than provides an external
 *   installation or update mechanism."* A folder the same as the site's,
 *   file for file, is not moved (`Brawnbase_Restore_Code_Comparison`); each
 *   one that is passes core's `check_package()` read first
 *   (`Brawnbase_Restore_Item_Installer::check()`).
 * - **So is every other entry the backup holds in `wp-content`**
 *   (`plans/phase_112.md` `112.14`, ADR-0129 § *Amendment — 2026-12-15*):
 *   each entry of `mu-plugins/` and each file at the root of the plugin and
 *   theme folders ({@see self::plan_items()}), and `languages/`, drop-ins and
 *   every other entry at the top ({@see self::plan_entry()}), as UpdraftPlus
 *   and WPvivid restore them. The amendment reads the 2026-12-11 answer's
 *   own words, which name no folder: *"the site's actual backed-up files"*.
 *   The cache drop-ins follow UpdraftPlus's migration rule
 *   ({@see self::CACHE_DROP_INS}). A plugin, theme or must-use plugin added
 *   since the backup is moved into the set-aside copy, never deleted
 *   ({@see self::plan_set_aside()}), but a plugin or theme the restored
 *   site uses, which stays; on a migration the new site's must-use plugins stay, as the
 *   new host's own. An entry only the site has
 *   elsewhere stays and is listed. WordPress core's folders are never
 *   written, by round 2's *"Plugins must never write to WordPress core
 *   directories (such as wp-admin, wp-includes)"*: `wp-content` is all the
 *   swap reaches.
 * - **What the swap holds in place is a list of paths** ({@see self::held_paths()}):
 *   the folder named for the plugin under uploads, a must-use plugin folder
 *   registered inside uploads, and the running plugin. The swap walks into
 *   each one's parents entry by entry and leaves the held folder where it
 *   is, discarding the backup's copy. Only inside the uploads folder does
 *   that walk move what lies beside a held folder; anywhere else it is left
 *   and listed. A held path's parent inside uploads that is a symbolic link
 *   (a symlinked `uploads`) is refused before anything moves, since its
 *   entries cannot be swapped one by one; keeping it leaves it as the site
 *   has it.
 * - **Each move goes through WordPress's own `$wp_filesystem->move()`**, which on
 *   the direct method is a `rename()` and never copies a folder (a folder whose
 *   rename fails returns false). A single file whose rename fails is copied
 *   and deleted by core: with every entry on `wp-content`'s device, that is
 *   reached only on a permissions failure, where the copy mostly fails too,
 *   and a file at the root (a large `debug.log`) is the most it can copy
 *   (Vote 35, brawnbase-da's amendment). `move_dir()` is not called, because
 *   when a rename fails it copies the whole tree with `copy_dir()`, which a
 *   cron tick could not finish. Only the direct method
 *   works in a tick: the FTP and SSH methods need a password core never stores.
 *   A site that is not direct is refused with the reason, at the
 *   administrator's click and again at the tick ({@see self::filesystem()}).
 * - **The staging folder is on `wp-content`'s own device**, read at the
 *   administrator's click and again before the first move, or the restore is
 *   refused naming the uploads folder: every move out of it is a rename.
 * - **Every entry stays on `wp-content`'s own device.** Each live entry's device
 *   (`lstat()`'s `dev`) is read before anything moves and again before it
 *   moves; one on another device (a mounted `uploads`) refuses the restore
 *   before anything changes, naming it. So does a mount point deeper inside
 *   an entry that would move (`uploads/2024` mounted elsewhere), read from
 *   `/proc/self/mountinfo` where PHP may read it: moved with its parent, its
 *   files would be emptied with the snapshot (Vote 35, brawnbase-80's
 *   amendment). A path the kept rules match is never moved, so an
 *   administrator can keep a mounted folder and restore again.
 * - **The running plugin is never moved**, so no tick ever runs without it.
 * - **The site's links inside a folder it replaces stay the site's links**
 *   ({@see self::plan_kept_links()}): each is moved back by the journal, never
 *   made again, and what it points to is never read or written.
 * - **A journal** ({@see self::JOURNAL_OPTION}) holds the whole move list,
 *   worked out before the first move, and how many are done, written before
 *   each move. A tick that dies between two moves leaves it for the next,
 *   which finishes the swap; a move that fails puts every done move back.
 */
final class Brawnbase_Restore_Swap {

	use Brawnbase_Archive_Log;

	/** The journal: `{backup_id, staging, snapshot, kept_rules, moves, done, state, recreated}`. */
	public const JOURNAL_OPTION = 'brawnbase_restore_swap_journal';

	public const STATE_MOVING = 'moving';

	public const STATE_ROLLING_BACK = 'rolling_back';

	public const STATE_SWAPPED = 'swapped';

	/** A rollback that could not finish: the site needs a person, and no restore starts. */
	public const STATE_STUCK = 'stuck';

	/** A 1.5.x journal's install over a plugin or theme the site had, put back through core's `restore_temp_backup()` (`docs/adr/0129` § 4). */
	public const INSTALL_REPLACES = 'replace';

	/** A 1.5.x journal's install of a plugin or theme the site lacked, left in place when put back. */
	public const INSTALL_ADDS = 'add';

	/** A plugin or theme restored at the backup's version, from the backup's own files. */
	public const REPORT_RESTORED = 'restored';

	/** A plugin or theme the backup holds that the restore does not move, with why; the site's own stays. */
	public const REPORT_REFUSED = 'refused';

	/** A plugin or theme left whole as the site has it, because a kept rule names a path inside it. */
	public const REPORT_KEPT = 'kept';

	/** Something the backup holds that the restore leaves as the site has it, with why. */
	public const REPORT_LEFT = 'left';

	/** Something the site holds that the backup does not, left in place. */
	public const REPORT_ADDED = 'added';

	/** An entry other than a plugin or theme folder, restored from the backup's own copy (`plans/phase_112.md` `112.14`). */
	public const REPORT_REPLACED = 'replaced';

	/** A plugin, theme or must-use plugin added since the backup, moved into the restore's set-aside copy (`112.14`). */
	public const REPORT_SET_ASIDE = 'set_aside';

	public const REPORT_STATUSES = array( self::REPORT_RESTORED, self::REPORT_REFUSED, self::REPORT_KEPT, self::REPORT_LEFT, self::REPORT_ADDED, self::REPORT_REPLACED, self::REPORT_SET_ASIDE );

	/** The kind of root {@see self::item_roots()} gives `WPMU_PLUGIN_DIR`: its entries are restored, with no package check, since core loads any PHP file there. */
	public const KIND_MU_PLUGIN = 'mu-plugin';

	/** The name the set-aside copy adds to the snapshot's, so Site Health and the Backup tab list it as a copy a person deletes ({@see Brawnbase_Scratch_Directory::snapshots()}). */
	public const SET_ASIDE_SUFFIX = '-set-aside-';

	/** The name a finished restore's snapshot takes once kept ({@see self::keep_snapshot()}), listed as a copy a person deletes. */
	public const KEPT_SUFFIX = '-kept-';

	/** The snapshot's folder for what a request made while files moved ({@see self::push_aside()}): no folder of `wp-content`'s. */
	public const RECREATED_FOLDER = 'recreated';

	/**
	 * Core's own entries at the top of `wp-content`, which the result never
	 * lists: `WP_Upgrader::unpack_package()`'s and `move_to_temp_backup_dir()`'s
	 * working folders, and the `index.php` core ships to keep it from being
	 * listed.
	 */
	private const CORE_OWN_ENTRIES = array( 'upgrade', 'upgrade-temp-backup', 'index.php' );

	/**
	 * The drop-ins that serve a cache through the server's own services
	 * (`_get_dropins()`; `db.php` is loaded by `require_wpdb()` before any
	 * plugin). UpdraftPlus's rule (`includes/migrator-lite.php:222-231`): the
	 * backup's copy is restored onto the site it was taken from, and on a
	 * migration only where the new site already has one, since the new
	 * server may not run the backup's cache.
	 */
	private const CACHE_DROP_INS = array( 'advanced-cache.php', 'db.php', 'object-cache.php' );

	/** {@see self::kept_rule_walk_limit()}'s default (`plans/phase_112.md` `112.6b` states its cost). */
	private const DEFAULT_KEPT_RULE_WALK_LIMIT = 100000;

	/**
	 * What is left of {@see self::kept_rule_walk_limit()} in the plan being made.
	 *
	 * @var int
	 */
	private static int $kept_rule_walk_left = 0;

	/** {@see self::link_walk_limit()}'s default: one `lstat()` an entry, no file read (`plans/phase_105.md` `105.10` states its cost). */
	private const DEFAULT_LINK_WALK_LIMIT = 200000;

	/**
	 * The plan being made's comparison of each plugin and theme folder with the
	 * site's (`Brawnbase_Restore_Code_Comparison`, the run state's
	 * `code_compared`), keyed by its path under `wp-content`.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $compared = array();

	/**
	 * The theme folders the plan being made puts back, for the switch's
	 * check that the restored site has its theme.
	 *
	 * @var list<string>
	 */
	private static array $restored_themes = array();

	/**
	 * Where the plan being made moves what the site gained since the
	 * backup: beside the snapshot, under a name of its own, since the
	 * snapshot is removed once the site is open and this stays until a
	 * person deletes it (`plans/phase_112.md` `112.14`).
	 *
	 * @var string
	 */
	private static string $set_aside = '';

	/**
	 * Whether the plan being made is a migration from another site.
	 *
	 * @var bool
	 */
	private static bool $is_migration = false;

	/**
	 * The plugins and themes the restored site uses (its `active_plugins`,
	 * stylesheet and template, read from its staged options), which the plan
	 * being made never moves into the set-aside copy: the site would switch
	 * over with no theme ({@see Brawnbase_Restore_Code_Comparison::missing_theme()}),
	 * or core would deactivate the plugin on the next admin screen
	 * (`validate_active_plugins()`).
	 *
	 * @var array{plugins: list<string>, themes: list<string>}
	 */
	private static array $active = array(
		'plugins' => array(),
		'themes'  => array(),
	);

	/**
	 * The folder, relative to `wp-content`, inside which the plan being made
	 * swaps every entry it is not told to hold: the uploads folder that holds
	 * the plugin's own ({@see Brawnbase_Scratch_Directory::folder_under_content()}),
	 * or '' when uploads sits outside `wp-content`.
	 *
	 * @var string
	 */
	private static string $swapped_root = '';

	/**
	 * Whether a restore that replaces files can run on this site now: the direct
	 * filesystem method, no unresolved swap, the staging folder and every entry
	 * on `wp-content`'s device. Read at the administrator's click, so a refusal
	 * says why before anything is downloaded.
	 *
	 * @param array<int, string> $kept_rules The exclusion rules in force.
	 * @return true|WP_Error
	 */
	public static function preflight( array $kept_rules ) {
		$filesystem = self::filesystem();

		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		$journal = self::journal();

		if ( null !== $journal ) {
			return self::STATE_STUCK === $journal['state'] ? self::stuck_error( $journal ) : self::unfinished_error();
		}

		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );

		// First: an uploads folder on another disk refuses whatever is kept,
		// and naming one of its entries instead would send the administrator
		// keeping folders that cannot help.
		try {
			$staging = untrailingslashit( Brawnbase_Scratch_Directory::ensure( Brawnbase_Scratch_Directory::base() ) );
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'brawnbase_restore_scratch', $e->getMessage() );
		}

		if ( self::device_of( $staging ) !== self::device_of( $content ) ) {
			return self::staging_device_error( $staging );
		}

		$refusal = self::other_device_entry( $content, $kept_rules );

		return true === $refusal ? self::item_device_refusal( $content, self::items_at_click( $content, $kept_rules, false ) ) : $refusal;
	}

	/**
	 * How many entries outside uploads the site has that a restore moves
	 * aside, as {@see self::items_at_click()} reads them, for the switch's
	 * move cap at the click ({@see Brawnbase_Restore_Switch::preflight()}).
	 * No kept rule is applied: the click comes before the restore fixes them,
	 * so an entry a rule keeps still counts. An entry only the backup holds
	 * is not known until the backup is unpacked, so the estimate can be low
	 * there; the switch counts the plan's own moves against the same cap
	 * before anything moves ({@see Brawnbase_Restore_Switch::run()}).
	 *
	 * @param string $content `wp-content`.
	 */
	public static function entries_moved_aside( string $content ): int {
		return count( array_filter( self::items_at_click( $content, array(), true ), static fn ( array $item ): bool => $item[1] ) );
	}

	/**
	 * The entries a plan could move outside uploads, read from the site's own
	 * at the click: each entry the site has in a folder the swap restores
	 * plugins, themes and must-use plugins in, as one it would move aside, and
	 * each such root, as one the backup's could land in; and each other entry
	 * at the top of `wp-content` (`112.14`). A link, an entry a kept rule
	 * names, core's own entries and the running plugin are never moved.
	 *
	 * With `$every_entry` false, only the plugin and theme folders, for
	 * {@see self::item_device_refusal()} at the click, so one on another disk
	 * refuses before anything downloads: a restore moves each of them whatever
	 * the backup holds (restored, or moved aside as added since), unless it
	 * is unchanged. A must-use plugin, a file at a root and an entry at the
	 * top of `wp-content` move only where the backup's copy differs, which
	 * the click cannot know: a host's own must-use plugins, which PHP may not
	 * write, are usually the backup's too, and a read-only `wp-content` with
	 * a `languages/` folder the backup holds the same way would refuse a
	 * restore that runs. {@see self::plan()} checks the moves it makes, from
	 * the unpacked tree, before any is made.
	 *
	 * @param string             $content     `wp-content`.
	 * @param array<int, string> $kept_rules  The kept rules.
	 * @param bool               $every_entry Every entry, for the move count; or only the plugin and theme folders, for the click's device check.
	 * @return list<array{0: string, 1: bool}> Each entry, and whether the site's copy moves aside.
	 */
	private static function items_at_click( string $content, array $kept_rules, bool $every_entry ): array {
		$items   = array();
		$running = self::running_plugin_path( $content );

		foreach ( self::item_roots( $content ) as $root ) {
			$folder = $content . '/' . $root['path'];

			if ( ! is_dir( $folder ) || ( ! $every_entry && self::KIND_MU_PLUGIN === $root['kind'] ) ) {
				continue;
			}

			// The root itself, as the folder a plugin the site lacks lands in:
			// the check reads a moved folder's parent as `dirname()` of its path.
			$items[] = array( $folder . '/.', false );

			foreach ( self::root_entries( $folder ) as $name ) {
				$path = $root['path'] . '/' . $name;

				if ( 'index.php' !== $name && self::exists( $folder . '/' . $name ) && ! is_link( $folder . '/' . $name ) && ( $every_entry || is_dir( $folder . '/' . $name ) ) && $path !== $running && ! Brawnbase_Archive_Exclusions::is_excluded( 'wp-content/' . $path, $kept_rules ) ) {
					$items[] = array( $folder . '/' . $name, true );
				}
			}
		}

		if ( ! $every_entry ) {
			return $items;
		}

		$heads = array_merge( self::heads( self::held_paths( $content ) ), self::heads( array_column( self::item_segments( $content ), 0 ) ) );

		foreach ( self::entries( $content ) as $name ) {
			if ( self::is_scratch_name( $name ) || in_array( $name, self::CORE_OWN_ENTRIES, true ) || in_array( $name, $heads, true ) || is_link( $content . '/' . $name ) || Brawnbase_Archive_Exclusions::is_excluded( 'wp-content/' . $name, $kept_rules ) ) {
				continue;
			}

			$items[] = array( $content . '/' . $name, true );
		}

		return $items;
	}

	/**
	 * WordPress's filesystem, when its method for `wp-content` is direct.
	 *
	 * @param bool $worded False for a refusal without words, for the recovery of a switch that stopped ({@see self::not_direct()}).
	 * @return WP_Filesystem_Base|WP_Error
	 */
	public static function filesystem( bool $worded = true ) {
		if ( ! function_exists( 'get_filesystem_method' ) || ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$method = get_filesystem_method( array(), WP_CONTENT_DIR );

		if ( 'direct' !== $method ) {
			return self::not_direct( $worded );
		}

		global $wp_filesystem;

		if ( ! WP_Filesystem( false, WP_CONTENT_DIR ) || ! $wp_filesystem instanceof WP_Filesystem_Base ) {
			return self::not_direct( $worded );
		}

		return $wp_filesystem;
	}

	/**
	 * {@see self::filesystem()}'s refusal, worded only when it refuses, and
	 * never for the recovery of a switch that stopped: it asks for the
	 * filesystem on `plugins_loaded`, before core lets a plugin's translations
	 * load, and reads only the refusal's code (`plans/phase_112.md` `112.7d`).
	 *
	 * Core picks the direct method only when a file PHP writes is owned by
	 * the account that owns WordPress's own files, so WP-CLI run as another
	 * account (root, a deploy user) is refused where the web server is not
	 * (Vote 35, brawnbase-da's amendment): that refusal names the cause.
	 *
	 * @param bool $worded False for the refusal's code alone.
	 */
	private static function not_direct( bool $worded ): WP_Error {
		if ( ! $worded ) {
			return new WP_Error( 'brawnbase_restore_filesystem_not_direct', '' );
		}

		return 'cli' === PHP_SAPI
			? new WP_Error( 'brawnbase_restore_filesystem_not_direct', __( 'The restore stopped: WP-CLI is running as a different account from the one that owns this site\'s files, so WordPress cannot change them directly. Nothing on this site was changed. Run WP-CLI\'s cron as the account that owns the files, then restore again.', 'brawnbase' ) )
			: new WP_Error( 'brawnbase_restore_filesystem_not_direct', __( 'This site\'s files can be changed only through FTP or SSH, which a restore running in the background cannot use. Nothing on this site was changed. Ask your host to let WordPress write its own files (the direct method), then restore again.', 'brawnbase' ) );
	}

	/**
	 * The journal, or `null` when no swap is unfinished. A move is
	 * `[from, to]`; a 1.5.x journal may still hold an install,
	 * `[staged, live, kind, mode, hook]`, which only its put-back reads.
	 *
	 * @return array{backup_id: string, staging: string, snapshot: string, set_aside: string, kept_rules: array<int, string>, moves: array<int, array<int, string>>, done: int, state: string, recreated: bool, report: list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}>, failure: string, left_installed: list<string>, replacing: list<string>, put_back: list<string>, originals: array<string, string>, lost: list<string>, installing: string, partial: list<string>}|null
	 */
	public static function journal(): ?array {
		$journal = get_option( self::JOURNAL_OPTION );

		if ( ! is_array( $journal ) || ! is_string( $journal['backup_id'] ?? null ) || ! is_array( $journal['moves'] ?? null ) || ! is_string( $journal['state'] ?? null ) ) {
			return null;
		}

		$moves = array();

		foreach ( $journal['moves'] as $move ) {
			if ( ! is_array( $move ) || ! is_string( $move[0] ?? null ) || ! is_string( $move[1] ?? null ) ) {
				return null;
			}

			if ( ! array_key_exists( 2, $move ) ) {
				$moves[] = array( $move[0], $move[1] );

				continue;
			}

			if ( ! in_array( $move[2], array( Brawnbase_Restore_Item_Installer::KIND_PLUGIN, Brawnbase_Restore_Item_Installer::KIND_THEME ), true ) || ! in_array( $move[3] ?? null, array( self::INSTALL_REPLACES, self::INSTALL_ADDS ), true ) || ! is_string( $move[4] ?? null ) ) {
				return null;
			}

			$moves[] = array( $move[0], $move[1], $move[2], $move[3], $move[4] );
		}

		return array(
			'backup_id'      => $journal['backup_id'],
			'staging'        => is_string( $journal['staging'] ?? null ) ? $journal['staging'] : '',
			'snapshot'       => is_string( $journal['snapshot'] ?? null ) ? $journal['snapshot'] : '',
			'set_aside'      => is_string( $journal['set_aside'] ?? null ) ? $journal['set_aside'] : '',
			'kept_rules'     => array_values( array_filter( is_array( $journal['kept_rules'] ?? null ) ? $journal['kept_rules'] : array(), 'is_string' ) ),
			'moves'          => $moves,
			'done'           => max( 0, min( count( $moves ), (int) ( $journal['done'] ?? 0 ) ) ),
			'state'          => $journal['state'],
			'recreated'      => ! empty( $journal['recreated'] ),
			'report'         => self::report_rows( $journal['report'] ?? null ),
			'failure'        => is_string( $journal['failure'] ?? null ) ? $journal['failure'] : '',
			'left_installed' => array_values( array_filter( is_array( $journal['left_installed'] ?? null ) ? $journal['left_installed'] : array(), 'is_string' ) ),
			'replacing'      => array_values( array_filter( is_array( $journal['replacing'] ?? null ) ? $journal['replacing'] : array(), 'is_string' ) ),
			'put_back'       => array_values( array_filter( is_array( $journal['put_back'] ?? null ) ? $journal['put_back'] : array(), 'is_string' ) ),
			'originals'      => array_filter( is_array( $journal['originals'] ?? null ) ? $journal['originals'] : array(), 'is_string' ),
			'lost'           => array_values( array_filter( is_array( $journal['lost'] ?? null ) ? $journal['lost'] : array(), 'is_string' ) ),
			'installing'     => is_string( $journal['installing'] ?? null ) ? $journal['installing'] : '',
			'partial'        => array_values( array_filter( is_array( $journal['partial'] ?? null ) ? $journal['partial'] : array(), 'is_string' ) ),
		);
	}

	/**
	 * The result's rows ({@see self::plan()}), each checked, as anything read
	 * back from storage is.
	 *
	 * @param mixed $value The stored rows.
	 * @return list<array{path: string, status: string, from: string, to: string, reason: string, loads: bool}>
	 */
	public static function report_rows( $value ): array {
		$rows = array();

		foreach ( is_array( $value ) ? $value : array() as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['path'] ?? null ) || ! in_array( $row['status'] ?? null, self::REPORT_STATUSES, true ) ) {
				continue;
			}

			$rows[] = array(
				'path'   => $row['path'],
				'status' => $row['status'],
				'from'   => is_string( $row['from'] ?? null ) ? $row['from'] : '',
				'to'     => is_string( $row['to'] ?? null ) ? $row['to'] : '',
				'reason' => is_string( $row['reason'] ?? null ) ? $row['reason'] : '',
				'loads'  => true === ( $row['loads'] ?? null ),
			);
		}

		return $rows;
	}

	/**
	 * Saves the journal, never autoloaded, and says whether it is stored.
	 * `update_option()` returns false for a value that did not change as well
	 * as for a write that failed, so a false is told apart by reading the
	 * option back: WordPress caches it only once a write succeeds.
	 *
	 * @param array<string, mixed> $journal {@see self::journal()}'s shape.
	 */
	public static function save( array $journal ): bool {
		return update_option( self::JOURNAL_OPTION, $journal, false ) || get_option( self::JOURNAL_OPTION ) === $journal;
	}

	/**
	 * Forgets the journal once the swap and its cleanup are done.
	 */
	public static function clear(): void {
		delete_option( self::JOURNAL_OPTION );
	}

	/**
	 * Works out every move, before any is made, and returns the journal that
	 * runs them, or the refusal when an entry is on another device.
	 *
	 * What changes (`docs/adr/0129` and its 2026-12-15 amendment,
	 * `plans/phase_112.md` `112.14`): the uploads folder, swapped entry by
	 * entry; each plugin, theme and must-use plugin the backup holds in a
	 * folder the swap restores them in ({@see self::item_roots()},
	 * {@see self::plan_items()}), and each one added since the backup moved
	 * into the set-aside copy; and every other entry the backup holds at the
	 * top of `wp-content` (`languages/`, drop-ins, other folders), moved
	 * whole ({@see self::plan_entry()}). An entry only the site has outside
	 * those folders stays, listed in the journal's `report`. Core's
	 * `check_package()` reads each plugin and theme copy here, with the site
	 * still open.
	 *
	 * @param string                              $backup_id  The backup being restored.
	 * @param string                              $staging    The unpacked tree, in the scratch folder.
	 * @param string                              $snapshot   Where the live entries go, in the scratch folder; must not exist yet.
	 * @param array<int, string>                  $kept_rules The rules whose paths stay as the site has them.
	 * @param array<string, array<string, mixed>> $compared   Each plugin and theme folder compared with the site's (the run state's `code_compared`); one with no entry is moved.
	 * @param bool                                $is_migration Whether the backup is another site's (a host migration), for the cache drop-ins and the new host's own must-use plugins.
	 * @param array<string, mixed>                $active     The plugins and themes the restored site uses ({@see Brawnbase_Restore_Code_Comparison::restored_active()}), never moved aside.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function plan( string $backup_id, string $staging, string $snapshot, array $kept_rules, array $compared = array(), bool $is_migration = false, array $active = array() ) {
		self::$kept_rule_walk_left = self::kept_rule_walk_limit();
		self::$compared            = $compared;
		self::$restored_themes     = array();
		self::$is_migration        = $is_migration;
		self::$active              = array(
			'plugins' => array_values( array_filter( (array) ( $active['plugins'] ?? array() ), 'is_string' ) ),
			'themes'  => array_values( array_filter( (array) ( $active['themes'] ?? array() ), 'is_string' ) ),
		);
		self::$set_aside           = untrailingslashit( wp_normalize_path( $snapshot ) ) . self::SET_ASIDE_SUFFIX . self::copy_name_tail();

		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$staging = untrailingslashit( wp_normalize_path( $staging ) );

		self::$swapped_root = self::swapped_root();

		// Again at the tick before the first move (`112.5b`, amendment 1), and
		// first, as at the click: the unpacked tree is in the staging folder.
		if ( self::device_of( $staging ) !== self::device_of( $content ) ) {
			return self::staging_device_error( dirname( $staging ) );
		}

		$refusal = self::other_device_entry( $content, $kept_rules );

		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}

		$moves  = array();
		$items  = array();
		$report = array();

		self::plan_level( $content, $staging, untrailingslashit( wp_normalize_path( $snapshot ) ), '', self::held_paths( $content ), self::item_segments( $content ), false, $kept_rules, $moves, $report, $items );

		self::plan_kept_links( $staging, untrailingslashit( wp_normalize_path( $snapshot ) ), $moves, $report );

		foreach ( self::held_roots_in_uploads( $content ) as $root ) {
			self::note_left( $content . '/' . $root, $staging . '/' . $root, $root, $report );
		}

		$refusal = self::item_device_refusal( $content, $items );

		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}

		return array(
			'backup_id'       => $backup_id,
			'staging'         => $staging,
			'snapshot'        => untrailingslashit( wp_normalize_path( $snapshot ) ),
			'kept_rules'      => array_values( $kept_rules ),
			'moves'           => $moves,
			'done'            => 0,
			'state'           => self::STATE_MOVING,
			'report'          => $report,
			'restored_themes' => self::$restored_themes,
			'set_aside'       => self::$set_aside,
		);
	}

	/**
	 * Runs the journal's moves from where it stands, saving it before each one.
	 * A swap that cannot finish is put back; one whose putting back fails is
	 * left `stuck`, with the snapshot where the journal says.
	 *
	 * @param array<string, mixed> $journal    {@see self::journal()}'s shape.
	 * @param WP_Filesystem_Base   $filesystem The direct filesystem.
	 * @param bool                 $worded     False for a failure without words, its reasons in its data, for the recovery of a switch that stopped, which runs before core lets a plugin's translations load (`plans/phase_112.md` `112.7d`).
	 * @param callable|null        $before_each Called before each move forward, as `Brawnbase_Restore_Staged_Tables::switch_in()` calls its own: the switch renews its writers' locks there (`plans/phase_112.md` `112.15`).
	 * @return array<string, mixed>|WP_Error The journal, `swapped`, or why the restore did not happen.
	 */
	public static function run( array $journal, WP_Filesystem_Base $filesystem, bool $worded = true, ?callable $before_each = null ) {
		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$device  = self::device_of( $content );

		/**
		 * The moves the plan worked out.
		 *
		 * @var array<int, array<int, string>> $moves
		 */
		$moves = $journal['moves'];
		$total = count( $moves );

		if ( self::STATE_MOVING === $journal['state'] ) {
			while ( $journal['done'] < $total ) {
				if ( null !== $before_each ) {
					$before_each();
				}

				$move = $moves[ $journal['done'] ];

				if ( self::is_install( $move ) ) {
					// A 1.5.x journal's install, met going forward: a restore
					// installs nothing now (`docs/adr/0129`), so what moved
					// goes back. Recovery only ever puts such a journal back
					// ({@see Brawnbase_Restore_Switch::recover()}).
					$step = 'failed';
				} else {
					list( $from, $to ) = $move;

					$step = self::forward_step( $journal, $from, $to );

					if ( 'pending' === $step ) {
						// Saved before the move, so a tick that dies inside it leaves
						// the next one this move to check; unsaved, nothing moves.
						$step = self::save( $journal ) && self::device_of( $from ) === $device && self::push_aside( $filesystem, $journal, $to ) && self::move( $filesystem, $from, $to ) ? 'done' : 'failed';
					}
				}

				if ( 'failed' === $step ) {
					$journal['state'] = self::STATE_ROLLING_BACK;
					break;
				}

				++$journal['done'];
			}

			if ( self::STATE_MOVING === $journal['state'] ) {
				$journal['state'] = self::STATE_SWAPPED;

				// Unsaved, the next tick replays the done moves as done.
				self::save( $journal );

				return $journal;
			}
		}

		if ( self::STATE_ROLLING_BACK === $journal['state'] ) {
			return self::roll_back( $journal, $filesystem, $worded );
		}

		if ( self::STATE_SWAPPED === $journal['state'] ) {
			return $journal;
		}

		return self::stuck_error( $journal, $worded );
	}

	/**
	 * Puts every done move back, last first: each plugin and theme folder
	 * the backup's copy replaced comes back from the snapshot, and one the
	 * site lacked goes back to the unpacked tree (`docs/adr/0129`). A 1.5.x
	 * journal's install over a folder the site had is put back by core's
	 * `restore_temp_backup()`; a plugin or theme such an install added stays,
	 * never removed (`plans/phase_112.md` `112.6b`, D3). The failure says so.
	 *
	 * @param array<string, mixed> $journal    The journal, `rolling_back`.
	 * @param WP_Filesystem_Base   $filesystem The direct filesystem.
	 * @param bool                 $worded     False for a failure without words ({@see self::run()}).
	 */
	private static function roll_back( array $journal, WP_Filesystem_Base $filesystem, bool $worded ): WP_Error {
		/**
		 * The moves the plan worked out.
		 *
		 * @var array<int, array<int, string>> $moves
		 */
		$moves = $journal['moves'];

		// The journal is saved before each move and counted after it, so a
		// request that died right after a move landed left that move at
		// `done`, uncounted: it goes back too, when it landed. An install's
		// way back reads where core left the folder, so it is always checked.
		if ( $journal['done'] < count( $moves ) ) {
			$uncounted = $moves[ $journal['done'] ];

			if ( self::is_install( $uncounted ) || 'done' === self::forward_step( $journal, $uncounted[0], $uncounted[1] ) ) {
				++$journal['done'];
			}
		}

		while ( $journal['done'] > 0 ) {
			$move = $moves[ $journal['done'] - 1 ];

			if ( self::is_install( $move ) ) {
				$step = self::save( $journal ) && self::uninstall_step( $journal, $move ) ? 'done' : 'failed';
			} else {
				list( $from, $to ) = $move;

				// Back the other way: what reached `$to` returns to `$from`.
				$step = self::backward_step( $journal, $from, $to );

				if ( 'pending' === $step && ! ( self::save( $journal ) && self::push_aside( $filesystem, $journal, $from ) && self::move( $filesystem, $to, $from ) ) ) {
					$step = 'failed';
				}
			}

			if ( 'failed' === $step ) {
				$journal['state'] = self::STATE_STUCK;
				self::save( $journal );
				self::keep_temp_backups( $journal );
				self::log_archive_message( "CRITICAL: the restore of {$journal['backup_id']} could not restore wp-content after a failed swap. The site's previous files are in {$journal['snapshot']}." );

				return self::stuck_error( $journal, $worded );
			}

			--$journal['done'];
		}

		// Every move is back. Only empty folders are removed from the snapshot,
		// never a file: what is left there (what a request made meanwhile) stays,
		// and the snapshot with it, under a name that no longer blocks a restore.
		if ( ! self::remove_empty_folders( $filesystem, (string) $journal['snapshot'] ) ) {
			self::keep_snapshot( $filesystem, (string) $journal['snapshot'] );
		}

		// The set-aside copy is emptied by the moves back; anything left in it
		// stays under its own name, which Site Health lists.
		$set_aside = is_string( $journal['set_aside'] ?? null ) ? $journal['set_aside'] : '';

		if ( '' !== $set_aside ) {
			self::remove_empty_folders( $filesystem, $set_aside );
		}

		self::clear();

		return new WP_Error(
			'brawnbase_restore_swap_failed',
			$worded ? self::failure_message( $journal ) : '',
			array(
				'left_installed' => array_values( array_filter( (array) ( $journal['left_installed'] ?? array() ), 'is_string' ) ),
				'partial'        => array_values( array_filter( (array) ( $journal['partial'] ?? array() ), 'is_string' ) ),
			)
		);
	}

	/**
	 * A rollback that cannot finish leaves the site's own copies of the
	 * plugins and themes it replaced in core's `upgrade-temp-backup/`, which
	 * core empties every week (`wp_delete_temp_updater_backups`). They are
	 * copied into the snapshot, which stays until a person resolves it and
	 * Site Health lists, so the only copy never sits where core deletes it.
	 * Copied with core's `copy_dir()`, never moved: core's working folder is
	 * core's to change.
	 *
	 * @param array<string, mixed> $journal The journal, `stuck`.
	 */
	private static function keep_temp_backups( array $journal ): void {
		foreach ( $journal['moves'] as $move ) {
			if ( ! self::is_install( $move ) || ! in_array( $move[1], (array) ( $journal['replacing'] ?? array() ), true ) || ! Brawnbase_Restore_Item_Installer::has_temp_backup( $move[1], $move[2] ) ) {
				continue;
			}

			$from = Brawnbase_Restore_Item_Installer::temp_backup_path( $move[1], $move[2] );
			$to   = $journal['snapshot'] . '/upgrade-temp-backup/' . $move[2] . '/' . basename( $move[1] );

			if ( ! function_exists( 'copy_dir' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			if ( ! wp_mkdir_p( $to ) || true !== copy_dir( $from, $to ) ) {
				self::log_archive_message( "CRITICAL: could not copy {$from} into the snapshot; it is the only copy of this site's previous version." );
			}
		}
	}

	/**
	 * The sentence a put-back restore adds for the plugins and themes it
	 * installed and left (D3), or '' when there are none.
	 *
	 * @param array<int, string> $left Their folders, relative to the site's root.
	 */
	public static function left_installed_words( array $left ): string {
		$left = array_values( array_filter( $left, 'is_string' ) );

		return array() === $left ? '' : sprintf(
			/* translators: %s: a list of folders, such as wp-content/plugins/example. */
			__( 'These plugins and themes from the backup, which this site did not have, stay installed but not active: %s. Delete them on the Plugins or Themes screen if you do not want them.', 'brawnbase' ),
			implode( ', ', $left )
		);
	}

	/**
	 * The sentence a put-back restore adds for the plugins and themes core was
	 * installing when it stopped, which may be incomplete, or '' when none.
	 *
	 * @param array<int, string> $partial Their folders, relative to the site's root.
	 */
	public static function partial_words( array $partial ): string {
		$partial = array_values( array_filter( $partial, 'is_string' ) );

		return array() === $partial ? '' : sprintf(
			/* translators: %s: a list of folders, such as wp-content/plugins/example. */
			__( 'WordPress stopped while it installed these from the backup, which this site did not have, so they may be incomplete; do not activate them, and delete them on the Plugins or Themes screen: %s.', 'brawnbase' ),
			implode( ', ', $partial )
		);
	}

	/**
	 * What a put-back swap tells the administrator: why it stopped, when an
	 * install says, and the plugins and themes it added and left.
	 *
	 * @param array<string, mixed> $journal The journal, every move back.
	 */
	private static function failure_message( array $journal ): string {
		$failure = is_string( $journal['failure'] ?? null ) ? $journal['failure'] : '';
		$left    = array_values( array_filter( (array) ( $journal['left_installed'] ?? array() ), 'is_string' ) );

		$words = '' === $failure
			? __( 'The restored files could not be moved into place, so every file was restored as it was.', 'brawnbase' )
			: sprintf(
				/* translators: %s: why, either WordPress's own reason, such as "Could not copy file.", or the restore's, such as "wp-content/plugins/example became a link to another folder". */
				__( 'WordPress could not move a file from the backup into place (%s), so every file was restored as it was.', 'brawnbase' ),
				$failure
			);

		$partial = array_values( array_filter( (array) ( $journal['partial'] ?? array() ), 'is_string' ) );

		if ( array() !== $partial ) {
			$words .= ' ' . self::partial_words( $partial );
		}

		if ( array() === $left ) {
			return $words . ( array() === $partial ? ' ' . __( 'Nothing on this site was changed.', 'brawnbase' ) : '' );
		}

		return $words . ' ' . self::left_installed_words( $left );
	}

	/**
	 * Whether a journal entry is an install rather than a move.
	 *
	 * @param array<int, string> $move The entry.
	 */
	private static function is_install( array $move ): bool {
		return array_key_exists( 2, $move );
	}

	/**
	 * Puts one install back. Over a folder the site had (recorded as core was
	 * told, {@see self::install()}), core's own temporary backup returns; with
	 * none, the site's copy is still in place only while the backup's has not
	 * moved in, and otherwise it is lost, which stops the put-back rather
	 * than saying nothing changed. A folder the backup added is left and noted.
	 *
	 * @param array<string, mixed> $journal The journal, `left_installed` noted.
	 * @param array<int, string>   $move    The install.
	 */
	private static function uninstall_step( array &$journal, array $move ): bool {
		list( $staged, $live, $kind ) = $move;

		clearstatcache();

		$copy_waiting = self::exists( $staged ) || self::exists( self::package_inner( $journal, $move ) );

		// A put-back a request started, recorded before core was called: done
		// once core's temporary backup has left for the folder's place; one
		// still there is put back again.
		if ( in_array( $live, (array) ( $journal['put_back'] ?? array() ), true ) ) {
			return Brawnbase_Restore_Item_Installer::has_temp_backup( $live, $kind ) ? true === Brawnbase_Restore_Item_Installer::put_back( $live, $kind ) : self::exists( $live );
		}

		if ( in_array( $live, (array) ( $journal['replacing'] ?? array() ), true ) ) {
			// The folder in place is the site's own, the one recorded before
			// core was called: core never moved it, so anything in its
			// temporary backup is a copy it left part made when a rename failed
			// (`move_dir()` falls back to `copy_dir()`, and deletes the source
			// only once the copy is whole). The site's own stays; core's goes.
			// Any other folder in place (the backup's, or part of it) is never
			// trusted over core's temporary backup.
			$original = (string) ( $journal['originals'][ $live ] ?? '' );

			if ( '' !== $original && self::exists( $live ) && self::identity( $live ) === $original ) {
				if ( Brawnbase_Restore_Item_Installer::has_temp_backup( $live, $kind ) ) {
					Brawnbase_Restore_Item_Installer::forget( array( array( $live, $kind ) ) );
				}

				return true;
			}

			if ( ! Brawnbase_Restore_Item_Installer::has_temp_backup( $live, $kind ) ) {
				if ( ! in_array( $live, (array) ( $journal['lost'] ?? array() ), true ) ) {
					$journal['lost'][] = $live;
					self::save( $journal );
				}

				return false;
			}

			$journal['put_back'][] = $live;

			return self::save( $journal ) && true === Brawnbase_Restore_Item_Installer::put_back( $live, $kind );
		}

		$relative = self::relative_to_site( $live );

		// The one core was installing when it failed or the request died may
		// be part of the backup's copy: listed as such, never as installed.
		if ( self::exists( $live ) && ( $journal['installing'] ?? '' ) === $live ) {
			if ( ! in_array( $relative, $journal['partial'] ?? array(), true ) ) {
				$journal['partial'][] = $relative;
			}

			return true;
		}

		if ( self::exists( $live ) && ! $copy_waiting && ! in_array( $relative, $journal['left_installed'] ?? array(), true ) ) {
			$journal['left_installed'][] = $relative;
		}

		return true;
	}

	/**
	 * The folder an install's copy waits in before core installs it: its own
	 * folder, inside a folder holding nothing else, as `install_package()`
	 * takes a source.
	 *
	 * @param array<string, mixed> $journal The journal.
	 * @param array<int, string>   $move    The install.
	 */
	private static function package_inner( array $journal, array $move ): string {
		return Brawnbase_Restore_Local_Paths::install_packages_dir( (string) $journal['backup_id'] ) . '/' . $move[2] . '/' . basename( $move[1] ) . '/' . basename( $move[1] );
	}

	/**
	 * A path under `wp-content`, relative to the site's root (`wp-content/…`).
	 *
	 * @param string $path The path.
	 */
	private static function relative_to_site( string $path ): string {
		return 'wp-content/' . ltrim( substr( $path, strlen( untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) ) ), '/' );
	}

	/**
	 * Which folder a path is, not what it holds: its device and inode, which
	 * a rename keeps and a copy never has. A folder core copied or installed
	 * in its place is a different one.
	 *
	 * @param string $path The path, which exists.
	 */
	private static function identity( string $path ): string {
		clearstatcache( true, $path );
		$stat = lstat( $path );

		return false === $stat ? '' : $stat['dev'] . ':' . $stat['ino'];
	}

	/**
	 * Where one forward move stands. The site stays open while files move, so
	 * a request can make a path again between two moves (`wp_upload_dir()`
	 * makes `uploads/<year>/<month>`); that is read here, never as a broken
	 * swap ({@see self::push_aside()}).
	 *
	 * - A live entry going to the snapshot is done once the snapshot holds it,
	 *   whatever is at its old place now; one that is gone from both was
	 *   removed meanwhile, and there is nothing to move.
	 * - A restored entry going into place is done once the unpacked tree no
	 *   longer holds it and its place does; missing from both, it is lost.
	 *
	 * @param array<string, mixed> $journal The journal.
	 * @param string               $from    The move's source.
	 * @param string               $to      The move's target.
	 * @return string `pending`, `done` or `failed`.
	 */
	private static function forward_step( array $journal, string $from, string $to ): string {
		clearstatcache();

		if ( self::is_out( $journal, $to ) ) {
			return self::exists( $to ) || ! self::exists( $from ) ? 'done' : 'pending';
		}

		if ( self::exists( $from ) ) {
			return 'pending';
		}

		return self::exists( $to ) ? 'done' : 'failed';
	}

	/**
	 * Where putting one move back stands, the same way round as
	 * {@see self::forward_step()}: a live entry is back once the snapshot no
	 * longer holds it, and a restored entry is back once its place is empty and
	 * the unpacked tree holds it.
	 *
	 * @param array<string, mixed> $journal The journal.
	 * @param string               $from    The move's source, where it goes back to.
	 * @param string               $to      The move's target, where it is now.
	 * @return string `pending`, `done` or `failed`.
	 */
	private static function backward_step( array $journal, string $from, string $to ): string {
		clearstatcache();

		if ( self::is_out( $journal, $to ) ) {
			return self::exists( $to ) ? 'pending' : 'done';
		}

		if ( self::exists( $to ) && ! self::exists( $from ) ) {
			return 'pending';
		}

		return ! self::exists( $to ) && self::exists( $from ) ? 'done' : 'failed';
	}

	/**
	 * Whether a move takes a live entry into the snapshot.
	 *
	 * @param array<string, mixed> $journal The journal.
	 * @param string               $to      The move's target.
	 */
	private static function is_out( array $journal, string $to ): bool {
		return str_starts_with( $to, $journal['snapshot'] . '/' );
	}

	/**
	 * Whether a path is there, a dangling symbolic link included.
	 *
	 * @param string $path The path.
	 */
	private static function exists( string $path ): bool {
		return file_exists( $path ) || is_link( $path );
	}

	/**
	 * Moves what a request made at a move's target meanwhile into the
	 * snapshot's `recreated/` folder, so the move can land, and notes it: such
	 * a snapshot is kept rather than removed, since what was made there may be
	 * a visitor's upload. True when the target is free.
	 *
	 * @param WP_Filesystem_Base   $filesystem The direct filesystem.
	 * @param array<string, mixed> $journal    The journal, its `recreated` flag set when something moved aside.
	 * @param string               $target     The move's target.
	 */
	private static function push_aside( WP_Filesystem_Base $filesystem, array &$journal, string $target ): bool {
		clearstatcache();

		if ( ! self::exists( $target ) ) {
			return true;
		}

		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$aside   = $journal['snapshot'] . '/' . self::RECREATED_FOLDER . '/' . str_replace( '/', '__', ltrim( substr( $target, strlen( $content ) ), '/' ) ) . '-' . wp_generate_password( 8, false );

		self::log_archive_message( "something was made at {$target} while the restore of {$journal['backup_id']} moved files; it was set aside in {$aside}." );

		$journal['recreated'] = true;

		return self::save( $journal ) && self::move( $filesystem, $target, $aside );
	}

	/**
	 * Removes the empty folders under `$path`, and `$path` once empty, through
	 * WordPress's direct `rmdir()`; never a file. True when `$path` is gone.
	 *
	 * @param WP_Filesystem_Base $filesystem The direct filesystem.
	 * @param string             $path       The folder.
	 */
	public static function remove_empty_folders( WP_Filesystem_Base $filesystem, string $path ): bool {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			return ! self::exists( $path );
		}

		foreach ( self::entries( $path ) as $name ) {
			self::remove_empty_folders( $filesystem, $path . '/' . $name );
		}

		return array() === self::entries( $path ) && $filesystem->rmdir( $path );
	}

	/**
	 * Gives a snapshot that must stay a name of its own (`-kept-<time>-<random>`),
	 * so the next restore of the same backup is not refused, and logs where.
	 * Site Health lists it (`Brawnbase_Restore_Site_Health`). Should the move
	 * fail, the snapshot stays at its own name, listed as a copy too, and the
	 * next restore of the same backup asks the person to delete it first
	 * (`Brawnbase_Restore_Unpacker`).
	 *
	 * @param WP_Filesystem_Base $filesystem The direct filesystem.
	 * @param string             $snapshot   The snapshot.
	 */
	public static function keep_snapshot( WP_Filesystem_Base $filesystem, string $snapshot ): string {
		$kept = $snapshot . self::KEPT_SUFFIX . self::copy_name_tail();

		if ( ! $filesystem->move( $snapshot, $kept ) ) {
			$kept = $snapshot;
		}

		self::log_archive_message( "a restore's copy of this site's previous files was kept in {$kept}; remove it once the site is confirmed working." );

		return $kept;
	}

	/**
	 * The end of a kept or set-aside copy's name: the time, then 16 random hex
	 * characters. The copy may hold what a restore took off a hacked site (a
	 * plugin's backdoor), and someone who once ran code there may know the
	 * scratch folder's secret ({@see Brawnbase_Scratch_Directory}), the
	 * backup's id and roughly when it ran; the random part is chosen as the
	 * copy is made, so its path cannot be guessed from those, on a server
	 * that ignores the scratch folder's deny rules as well.
	 */
	private static function copy_name_tail(): string {
		return time() . '-' . bin2hex( random_bytes( 8 ) );
	}

	/**
	 * One move, with WordPress's own direct `move()`: a `rename()`, which never
	 * copies a folder. Never with `$overwrite`, which deletes what is at the
	 * target first: the journal decides what exists. The target's folder is
	 * made first. A folder is never copied; for a single file core falls back
	 * to a copy and delete when the rename fails, which the device check
	 * leaves to a permissions failure, and the swap treats as done only when
	 * core says so.
	 *
	 * @param WP_Filesystem_Base $filesystem The direct filesystem.
	 * @param string             $from       The source.
	 * @param string             $to         The target, which must not exist.
	 */
	private static function move( WP_Filesystem_Base $filesystem, string $from, string $to ): bool {
		return wp_mkdir_p( dirname( $to ) ) && $filesystem->move( $from, $to );
	}

	/**
	 * Adds the moves for one folder level. Inside the uploads folder
	 * ({@see self::$swapped_root}) every entry is swapped whole except one the
	 * kept rules match (left as the site has it, the backup's copy discarded),
	 * the head of a held path ({@see self::held_paths()}) or of a folder the
	 * swap puts plugins or themes back in ({@see self::item_roots()}), which is
	 * descended into, the held folder itself never moved. Outside it, an entry
	 * is only descended into on the way to such a folder, and every other is
	 * left and listed ({@see self::note_left()}). A folder plugins or themes go
	 * back in is planned one folder at a time ({@see self::plan_items()}). The
	 * heads go last, so a tick that dies earlier leaves them untouched.
	 *
	 * @param string                                        $live     The live folder.
	 * @param string                                        $staged   The same folder in the unpacked tree.
	 * @param string                                        $snapshot The same folder in the snapshot.
	 * @param string                                        $relative The folder relative to `wp-content` (`''` for the root), with a trailing slash.
	 * @param array<int, array<int, string>>                $held     The held paths below this folder, one segment each.
	 * @param array<int, array{0: list<string>, 1: string}> $items   The plugin and theme roots below this folder, one segment each, and their kind.
	 * @param bool                                          $swapping Whether this folder is the uploads folder or inside it.
	 * @param array<int, string>                            $rules    The kept rules.
	 * @param array<int, array<int, string>>                $moves    The moves, appended to.
	 * @param array<int, array<string, string|bool>>        $report   The result's rows, appended to.
	 * @param list<array{0: string, 1: bool}>               $moved    Each plugin or theme folder moved, and whether the site's copy moves aside.
	 */
	private static function plan_level( string $live, string $staged, string $snapshot, string $relative, array $held, array $items, bool $swapping, array $rules, array &$moves, array &$report, array &$moved ): void {
		$names = array_unique( array_merge( self::entries( $live ), self::entries( $staged ) ) );
		sort( $names, SORT_STRING );

		$heads = array_values( array_unique( array_merge( self::heads( $held ), self::heads( array_column( $items, 0 ) ) ) ) );
		$names = array_merge( array_values( array_diff( $names, $heads ) ), array_values( array_intersect( $heads, $names ) ) );

		foreach ( $names as $name ) {
			if ( '' === $relative && self::is_scratch_name( $name ) ) {
				continue;
			}

			if ( Brawnbase_Archive_Exclusions::is_excluded( 'wp-content/' . $relative . $name, $rules ) ) {
				continue;
			}

			$live_path   = $live . '/' . $name;
			$staged_path = $staged . '/' . $name;
			$kind        = self::item_root_kind( $items, $name );

			if ( null !== $kind ) {
				self::plan_items( $kind, $live_path, $staged_path, $snapshot . '/' . $name, $relative . $name . '/', $swapping, self::held_below( $held, $name ) ?? array(), $rules, $moves, $report, $moved );

				continue;
			}

			if ( in_array( $name, $heads, true ) ) {
				$below = self::held_below( $held, $name );

				if ( null === $below ) {
					continue;
				}

				// A symlinked parent where entries move never reaches here: the
				// device check refuses it first ({@see self::device_walk()}). One
				// only the backup has is walked too, so what lies beside a code
				// folder the site does not have yet is still put back.
				if ( ! is_link( $live_path ) && ( is_dir( $live_path ) || ( ! file_exists( $live_path ) && is_dir( $staged_path ) && ! is_link( $staged_path ) ) ) ) {
					self::plan_level( $live_path, $staged_path, $snapshot . '/' . $name, $relative . $name . '/', $below, self::items_below( $items, $name ), $swapping || $relative . $name === self::$swapped_root, $rules, $moves, $report, $moved );
				} elseif ( ! $swapping ) {
					self::note_left( $live_path, $staged_path, $relative . $name, $report );
				}

				continue;
			}

			if ( ! $swapping ) {
				self::plan_entry( $live_path, $staged_path, $snapshot . '/' . $name, $relative . $name, $moves, $report, $moved );

				continue;
			}

			if ( file_exists( $live_path ) || is_link( $live_path ) ) {
				$moves[] = array( $live_path, $snapshot . '/' . $name );
			}

			if ( file_exists( $staged_path ) || is_link( $staged_path ) ) {
				$moves[] = array( $staged_path, $live_path );
			}
		}
	}

	/**
	 * Keeps the site's symbolic links inside each folder the plan replaces
	 * (owner, 2026-12-16: *"Links: keep them"*; `plans/phase_105.md` `105.10`).
	 * The backup holds a linked folder's or file's contents as plain files
	 * (the archive walker follows links, and schema 3 records none), so
	 * replacing the folder whole would put that plain copy where the link
	 * was, and a plugin whose `data` folder links to a shared store would
	 * write to a stale local copy. For each link inside a folder that moves
	 * into the snapshot (found without following any link), two moves join
	 * the journal after every other: the backup's copy at the link's path
	 * into the unpacked tree, which is removed once the restore ends, then
	 * the site's link from the snapshot to
	 * its place. Both go through WordPress's own `$wp_filesystem->move()`, a
	 * `rename()`, which moves a link itself and never what it points to, so
	 * no link is ever made and nothing it points to is read or written; a
	 * failure puts both back with the rest. No leading backup plugin's
	 * current release recreates a link on restore; All-in-One WP Migration's
	 * and BackWPup's leave the site's in place, as this does. A link whose
	 * folder the backup's copy has as a file stays in the snapshot, logged;
	 * so does any past {@see self::link_walk_limit()}.
	 *
	 * @param string                                 $staging  The unpacked tree.
	 * @param string                                 $snapshot The snapshot.
	 * @param array<int, array<int, string>>         $moves    The plan's moves, appended to.
	 * @param array<int, array<string, string|bool>> $report   The result's rows, appended to.
	 */
	private static function plan_kept_links( string $staging, string $snapshot, array &$moves, array &$report ): void {
		$out = array();

		foreach ( $moves as $move ) {
			if ( 2 === count( $move ) && str_starts_with( $move[1], $snapshot . '/' ) ) {
				$out[ $move[0] ] = $move[1];
			}
		}

		// Never inside a folder a move takes out of the unpacked tree, which
		// putting it back would find there again: a top-level name the plan
		// never moves ({@see self::is_scratch_name()}).
		$aside = $staging . '/' . Brawnbase_Scratch_Directory::LEGACY_PREFIX . 'link-copies';
		$left  = self::link_walk_limit();
		$kept  = array();

		foreach ( $moves as $move ) {
			if ( 2 !== count( $move ) || ! isset( $out[ $move[1] ] ) || ! str_starts_with( $move[0], $staging . '/' ) ) {
				continue;
			}

			list( $staged, $live ) = $move;

			if ( is_link( $live ) || ! is_dir( $live ) || is_link( $staged ) || ! is_dir( $staged ) ) {
				continue;
			}

			foreach ( self::links_inside( $live, $left ) as $relative ) {
				$path = self::relative_to_site( $live . '/' . $relative );

				if ( ! self::folders_in( $staged, $relative ) ) {
					self::log_archive_message( "restore: the backup has a file where a folder holding the link {$path} would be, so the link stays in the copy of this site's previous files." );

					continue;
				}

				$in_backup = self::exists( $staged . '/' . $relative );

				if ( $in_backup ) {
					$kept[] = array( $live . '/' . $relative, $aside . '/' . ltrim( substr( $path, strlen( 'wp-content' ) ), '/' ) );
				}

				$kept[]   = array( $out[ $live ] . '/' . $relative, $live . '/' . $relative );
				$report[] = $in_backup
					? self::row( $path, self::REPORT_LEFT, '', '', __( 'This is a link to another folder or file, so the restore leaves it as it is.', 'brawnbase' ) )
					: self::row( $path, self::REPORT_ADDED );
			}
		}

		array_push( $moves, ...$kept );
	}

	/**
	 * The symbolic links inside a folder, relative to it, found without
	 * following any: a link to a folder is listed, never walked into. Each
	 * entry read counts against `$left`; once it runs out, or where a folder
	 * cannot be read, what is further in is not looked at, and the log says so.
	 *
	 * @param string $folder The folder, not a link.
	 * @param int    $left   The entries the plan may still read, counted down.
	 * @return list<string>
	 */
	private static function links_inside( string $folder, int &$left ): array {
		$links = array();

		try {
			$walk = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD );

			foreach ( $walk as $entry ) {
				if ( --$left < 0 ) {
					self::log_archive_message( "restore: the walk for links reached its limit in {$folder}; a link further in is replaced by the backup's copy, and stays in the copy of this site's previous files." );

					break;
				}

				if ( $entry instanceof SplFileInfo && $entry->isLink() ) {
					$links[] = substr( wp_normalize_path( $entry->getPathname() ), strlen( $folder ) + 1 );
				}
			}
		} catch ( UnexpectedValueException $unreadable ) {
			self::log_archive_message( "restore: could not read inside {$folder} to find links: {$unreadable->getMessage()}" );
		}

		return $links;
	}

	/**
	 * Whether every folder above `$relative` inside `$staged` is a folder or
	 * absent (made by the move), never a file or a link.
	 *
	 * @param string $staged   The backup's copy of the folder.
	 * @param string $relative A path inside it.
	 */
	private static function folders_in( string $staged, string $relative ): bool {
		$parent = dirname( $relative );

		while ( '.' !== $parent && '' !== $parent ) {
			$path = $staged . '/' . $parent;

			if ( is_link( $path ) || ( file_exists( $path ) && ! is_dir( $path ) ) ) {
				return false;
			}

			$parent = dirname( $parent );
		}

		return true;
	}

	/**
	 * The most entries {@see self::plan_kept_links()} reads, across every
	 * folder one plan replaces, uploads included: the plan runs in the
	 * switch's request, before it closes the site.
	 */
	private static function link_walk_limit(): int {
		/**
		 * Filters how many entries a full-site restore reads, across every
		 * folder it replaces, to find the site's links and keep them.
		 *
		 * @param int $limit Default 200000.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_link_walk_limit', self::DEFAULT_LINK_WALK_LIMIT ) );
	}

	/**
	 * The kind of the plugin or theme root `$name` is at this level, or null.
	 *
	 * @param array<int, array{0: list<string>, 1: string}> $items The roots below this folder.
	 * @param string                                        $name  An entry of this folder.
	 */
	private static function item_root_kind( array $items, string $name ): ?string {
		foreach ( $items as $item ) {
			if ( array( $name ) === $item[0] ) {
				return $item[1];
			}
		}

		return null;
	}

	/**
	 * The roots below `$name`, one segment shorter.
	 *
	 * @param array<int, array{0: list<string>, 1: string}> $items The roots below this folder.
	 * @param string                                        $name  A head.
	 * @return array<int, array{0: list<string>, 1: string}>
	 */
	private static function items_below( array $items, string $name ): array {
		$below = array();

		foreach ( $items as $item ) {
			if ( count( $item[0] ) > 1 && $name === $item[0][0] ) {
				$below[] = array( array_slice( $item[0], 1 ), $item[1] );
			}
		}

		return $below;
	}

	/**
	 * Adds the moves for each plugin or theme folder the backup holds in one
	 * root (`docs/adr/0129` § 1): the site's copy aside into the snapshot,
	 * the backup's own into place, as an uploads entry moves. Not moved, and
	 * listed with why: a folder a kept rule names or reaches inside, which
	 * stays whole as the site has it (putting the path back afterwards would
	 * write into it); a linked folder; and one core's `check_package()`
	 * refuses. A folder the same as the site's, unchanged since it was
	 * compared, is not moved or listed. A file the backup holds at the root
	 * (a single-file plugin, a must-use plugin) is restored, and a folder or
	 * file only the site has was added since the backup and is moved into the
	 * set-aside copy (`112.14`, {@see self::plan_set_aside()}). A link in the
	 * unpacked tree is left, listed.
	 *
	 * @param string                                 $kind       {@see Brawnbase_Restore_Item_Installer::KIND_PLUGIN} or `KIND_THEME`.
	 * @param string                                 $live       The live root.
	 * @param string                                 $staged     The same folder in the unpacked tree.
	 * @param string                                 $snapshot   The same folder in the snapshot.
	 * @param string                                 $relative   The root relative to `wp-content`, with a trailing slash.
	 * @param bool                                   $in_uploads Whether the root is inside the uploads folder, where a restore may create it.
	 * @param array<int, array<int, string>>         $held       The held paths below it (the running plugin).
	 * @param array<int, string>                     $rules      The kept rules.
	 * @param array<int, array<int, string>>         $moves      The moves, appended to.
	 * @param array<int, array<string, string|bool>> $report     The result's rows, appended to.
	 * @param list<array{0: string, 1: bool}>        $moved      Each folder moved, and whether the site's copy moves aside, appended to.
	 */
	private static function plan_items( string $kind, string $live, string $staged, string $snapshot, string $relative, bool $in_uploads, array $held, array $rules, array &$moves, array &$report, array &$moved ): void {
		$names = array_unique( array_merge( self::root_entries( $live ), self::entries( $staged ) ) );
		sort( $names, SORT_STRING );

		// A site with no `mu-plugins/` folder, which WordPress does not need,
		// and a backup with one: the backup's folder is restored whole.
		if ( self::KIND_MU_PLUGIN === $kind && ! self::exists( $live ) && is_dir( $staged ) && ! is_link( $staged ) ) {
			$moves[]  = array( $staged, $live );
			$moved[]  = array( $live, false );
			$report[] = self::row( 'wp-content/' . untrailingslashit( $relative ), self::REPORT_REPLACED );

			return;
		}

		// A site with no such folder at the top of `wp-content` (themes only in
		// a registered theme directory): a restore never creates one there.
		if ( ! is_dir( $live ) && ! $in_uploads ) {
			foreach ( $names as $name ) {
				if ( is_dir( $staged . '/' . $name ) && ! is_link( $staged . '/' . $name ) ) {
					$report[] = self::row( 'wp-content/' . $relative . $name, self::REPORT_REFUSED, '', '', sprintf( /* translators: %s: a folder's path, such as wp-content/themes. */ __( 'This site has no %s folder, and a restore never creates one, so the backup\'s copy is left out.', 'brawnbase' ), 'wp-content/' . untrailingslashit( $relative ) ) );
				}
			}

			return;
		}

		foreach ( $names as $name ) {
			$path        = 'wp-content/' . $relative . $name;
			$live_path   = $live . '/' . $name;
			$staged_path = $staged . '/' . $name;

			if ( in_array( $name, self::heads( $held ), true ) && null === self::held_below( $held, $name ) ) {
				continue;
			}

			// A folder a kept rule names whole stays, and is listed.
			if ( Brawnbase_Archive_Exclusions::is_excluded( $path, $rules ) ) {
				$report[] = self::row( $path, self::REPORT_KEPT );

				continue;
			}

			$on_site = self::exists( $live_path );

			// `112.14`: a file the backup holds at the root (a single-file
			// plugin, a must-use plugin) is restored; one only the site has, or
			// a folder only the site has, was added since the backup.
			if ( ! is_dir( $staged_path ) || is_link( $staged_path ) ) {
				$loads = self::KIND_MU_PLUGIN === $kind && str_ends_with( strtolower( $name ), '.php' );

				// A link in the unpacked tree is never moved into place: what it
				// points to may lie outside `wp-content`, and core would load it
				// from `mu-plugins/`. The site's own stays, as `plan_entry()`
				// leaves one at the top.
				if ( is_link( $staged_path ) ) {
					$report[] = self::row( $path, self::REPORT_LEFT, '', '', __( 'This is a link to another folder or file, so the restore leaves it as it is.', 'brawnbase' ), $loads && $on_site && ! is_dir( $live_path ) );

					continue;
				}

				if ( self::exists( $staged_path ) ) {
					if ( 'index.php' !== $name && ! self::same_file( $live_path, $staged_path ) ) {
						self::plan_replace( $live_path, $staged_path, $snapshot . '/' . $name, $path, $on_site, $loads && ! is_dir( $staged_path ), $moves, $report, $moved );
					}
				} elseif ( $on_site && 'index.php' !== $name ) {
					self::plan_set_aside( $kind, $live_path, $relative . $name, $path, $loads && ! is_dir( $live_path ), $rules, $moves, $report, $moved );
				}

				continue;
			}

			$inside = self::rule_inside( $path, $live_path, $rules );

			if ( is_wp_error( $inside ) ) {
				$report[] = self::row( $path, self::REPORT_REFUSED, '', '', $inside->get_error_message() );

				continue;
			}

			if ( $inside ) {
				$report[] = self::row( $path, self::REPORT_KEPT );

				continue;
			}

			$compared = self::$compared[ $relative . $name ] ?? null;

			if ( is_array( $compared ) && Brawnbase_Restore_Code_Comparison::STATUS_SAME === ( $compared['status'] ?? null ) && Brawnbase_Restore_Code_Comparison::still_same( $compared ) ) {
				continue;
			}

			// Kept from `112.6b`: a linked folder is never moved over, so what
			// it points to is never touched.
			if ( is_link( $live_path ) ) {
				$report[] = self::row( $path, self::REPORT_REFUSED, '', '', __( 'This folder is a link to another folder, so the restore leaves it as it is.', 'brawnbase' ) );

				continue;
			}

			// A must-use plugin's folder: core loads only the PHP files at the
			// top of `mu-plugins/`, so there is no package to check.
			if ( self::KIND_MU_PLUGIN === $kind ) {
				self::plan_replace( $live_path, $staged_path, $snapshot . '/' . $name, $path, $on_site, false, $moves, $report, $moved );

				continue;
			}

			// ADR-0129 § 4: a plugin or theme header, and a *Requires PHP* and
			// *Requires at least* this server meets, or the site's own stays.
			$checked = Brawnbase_Restore_Item_Installer::check( $staged_path, $kind );

			if ( is_wp_error( $checked ) ) {
				$reason   = wp_strip_all_tags( implode( ' ', array_filter( array( $checked->get_error_message(), is_string( $checked->get_error_data() ) ? $checked->get_error_data() : '' ) ) ) );
				$report[] = self::row( $path, self::REPORT_REFUSED, $on_site && is_dir( $live_path ) ? Brawnbase_Restore_Item_Installer::live_version( $live_path, $kind ) : '', '', $reason );

				continue;
			}

			if ( $on_site ) {
				$moves[] = array( $live_path, $snapshot . '/' . $name );
			}

			$moves[]  = array( $staged_path, $live_path );
			$moved[]  = array( $live_path, $on_site );
			$report[] = self::row( $path, self::REPORT_RESTORED, $on_site ? Brawnbase_Restore_Item_Installer::live_version( $live_path, $kind ) : '', $checked['version'] );

			if ( Brawnbase_Restore_Item_Installer::KIND_THEME === $kind ) {
				self::$restored_themes[] = $name;
			}
		}
	}

	/**
	 * Adds the moves for one entry of `wp-content` outside uploads and the
	 * plugin, theme and must-use plugin folders (`languages/`, a drop-in, a
	 * plugin's own data folder, a file at the top), as UpdraftPlus restores
	 * its *others* (`restorer.php`, `move_backup_in()` with
	 * `MOVEIN_MAKE_BACKUP_OF_EXISTING`): the backup's copy is restored whole
	 * and the site's goes into the snapshot. One only the site has stays and
	 * is listed. WordPress.org, 2026-12-11: *"A genuine restoration of the
	 * site's backed-up files as part of backup functionality may be
	 * acceptable"* (`docs/adr/0129` § *Amendment — 2026-12-15*).
	 *
	 * @param string                                 $live     The live entry.
	 * @param string                                 $staged   The backup's copy.
	 * @param string                                 $snapshot Where the site's copy goes.
	 * @param string                                 $name     Its path relative to `wp-content`.
	 * @param array<int, array<int, string>>         $moves    The moves, appended to.
	 * @param array<int, array<string, string|bool>> $report   The result's rows, appended to.
	 * @param list<array{0: string, 1: bool}>        $moved    Each entry moved, and whether the site's copy moves aside, appended to.
	 */
	private static function plan_entry( string $live, string $staged, string $snapshot, string $name, array &$moves, array &$report, array &$moved ): void {
		if ( in_array( $name, self::CORE_OWN_ENTRIES, true ) ) {
			return;
		}

		$path      = 'wp-content/' . $name;
		$on_site   = self::exists( $live );
		$in_backup = self::exists( $staged ) && ! is_link( $staged );
		$drop_in   = in_array( $name, self::drop_ins(), true ) && ! is_dir( $on_site ? $live : $staged );

		if ( ! $in_backup ) {
			if ( $on_site ) {
				$report[] = self::row( $path, self::REPORT_ADDED, '', '', '', $drop_in );
			}

			return;
		}

		if ( in_array( $name, self::CACHE_DROP_INS, true ) && self::$is_migration && ! $on_site ) {
			$report[] = self::row( $path, self::REPORT_LEFT, '', '', __( 'A migration restores a cache drop-in only where this site already has one, since this server may not run the backup\'s cache.', 'brawnbase' ) );

			return;
		}

		if ( $on_site && self::same_file( $live, $staged ) ) {
			return;
		}

		self::plan_replace( $live, $staged, $snapshot, $path, $on_site, $drop_in, $moves, $report, $moved );
	}

	/**
	 * Adds the two moves that restore one entry the backup holds: the
	 * site's copy into the snapshot, the backup's into place. A link the
	 * site has is never moved over (`docs/adr/0129` § 4), so what it points
	 * to is never touched.
	 *
	 * @param string                                 $live     The live entry.
	 * @param string                                 $staged   The backup's copy.
	 * @param string                                 $snapshot Where the site's copy goes.
	 * @param string                                 $path     Its path, relative to the site's root.
	 * @param bool                                   $on_site  Whether the site has it.
	 * @param bool                                   $loads    Whether WordPress loads it by itself.
	 * @param array<int, array<int, string>>         $moves    The moves, appended to.
	 * @param array<int, array<string, string|bool>> $report   The result's rows, appended to.
	 * @param list<array{0: string, 1: bool}>        $moved    Each entry moved, appended to.
	 */
	private static function plan_replace( string $live, string $staged, string $snapshot, string $path, bool $on_site, bool $loads, array &$moves, array &$report, array &$moved ): void {
		if ( is_link( $live ) ) {
			$report[] = self::row( $path, self::REPORT_REFUSED, '', '', __( 'This is a link to another folder or file, so the restore leaves it as it is.', 'brawnbase' ), $loads );

			return;
		}

		if ( $on_site ) {
			$moves[] = array( $live, $snapshot );
		}

		$moves[]  = array( $staged, $live );
		$moved[]  = array( $live, $on_site );
		$report[] = self::row( $path, self::REPORT_REPLACED, '', '', '', $loads );
	}

	/**
	 * Moves a plugin, theme or must-use plugin added since the backup into
	 * the set-aside copy, keeping its path, as UpdraftPlus moves the site's
	 * own aside before it restores a folder (`restorer.php`,
	 * `move_existing_to_old()`): the site it restores is the site the backup
	 * holds, and nothing is deleted, since the copy stays until a person
	 * deletes it on the Backup tab. Left in place and listed: a link (what it
	 * points to is not this site's to move), a folder a kept rule reaches
	 * inside, a plugin or theme the restored site uses ({@see self::is_used()};
	 * its backup lacks the files, say because a rule left them out then;
	 * moved aside, the site would switch over with no theme or core would
	 * deactivate the plugin, so 1.6.0's way stands: it stays), and
	 * on a migration a must-use plugin the new site has, which is the new
	 * host's own.
	 *
	 * @param string                                 $kind     The root's kind.
	 * @param string                                 $live     The live entry.
	 * @param string                                 $relative Its path relative to `wp-content`.
	 * @param string                                 $path     Its path, relative to the site's root.
	 * @param bool                                   $loads    Whether WordPress loads it by itself.
	 * @param array<int, string>                     $rules    The kept rules.
	 * @param array<int, array<int, string>>         $moves    The moves, appended to.
	 * @param array<int, array<string, string|bool>> $report   The result's rows, appended to.
	 * @param list<array{0: string, 1: bool}>        $moved    Each entry moved, appended to.
	 */
	private static function plan_set_aside( string $kind, string $live, string $relative, string $path, bool $loads, array $rules, array &$moves, array &$report, array &$moved ): void {
		$inside = is_dir( $live ) && ! is_link( $live ) ? self::rule_inside( $path, $live, $rules ) : false;

		if ( is_wp_error( $inside ) ) {
			$report[] = self::row( $path, self::REPORT_REFUSED, '', '', $inside->get_error_message(), $loads );

			return;
		}

		if ( $inside ) {
			$report[] = self::row( $path, self::REPORT_KEPT, '', '', '', $loads );

			return;
		}

		if ( is_link( $live ) || ( self::KIND_MU_PLUGIN === $kind && self::$is_migration ) || self::is_used( $kind, basename( $live ) ) ) {
			$report[] = self::row( $path, self::REPORT_ADDED, '', '', '', $loads );

			return;
		}

		$moves[]  = array( $live, self::$set_aside . '/' . $relative );
		$moved[]  = array( $live, true );
		$report[] = self::row( $path, self::REPORT_SET_ASIDE, '', '', '', $loads );
	}

	/**
	 * Whether the restored site uses an entry at the top of the plugins or
	 * themes folder: a plugin folder or single-file plugin `active_plugins`
	 * names (`woo/woo.php`, `hello.php`), or a theme folder its stylesheet or
	 * template names, including a folder holding one a level down
	 * (`group/theme`, which `search_theme_directories()` finds).
	 *
	 * @param string $kind The root's kind.
	 * @param string $name The entry's name.
	 */
	private static function is_used( string $kind, string $name ): bool {
		$used = match ( $kind ) {
			Brawnbase_Restore_Item_Installer::KIND_PLUGIN => self::$active['plugins'],
			Brawnbase_Restore_Item_Installer::KIND_THEME => self::$active['themes'],
			default => array(),
		};

		foreach ( $used as $path ) {
			if ( $path === $name || str_starts_with( $path, $name . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Lists an entry of `wp-content` the restore leaves as the site has it
	 * (a link it cannot walk into, a held root's link inside uploads), where
	 * the backup's copy differs or is missing. A drop-in is marked as one
	 * WordPress loads by itself (`_get_dropins()`). A folder both hold is
	 * listed as left, since telling whether it differs would read every file
	 * in it. `mu-plugins/` never reaches here: it is an item root.
	 *
	 * @param string                                 $live   The live entry.
	 * @param string                                 $staged The backup's copy.
	 * @param string                                 $name   Its name.
	 * @param array<int, array<string, string|bool>> $report The result's rows, appended to.
	 */
	private static function note_left( string $live, string $staged, string $name, array &$report ): void {
		if ( in_array( $name, self::CORE_OWN_ENTRIES, true ) ) {
			return;
		}

		$path = 'wp-content/' . $name;

		// Reached only for a folder the restore cannot walk into: a link.
		if ( is_link( $live ) ) {
			if ( self::exists( $staged ) ) {
				$report[] = self::row( $path, self::REPORT_LEFT, '', '', __( 'This is a link to another folder or file, so the restore leaves it as it is.', 'brawnbase' ) );
			}

			return;
		}

		$copy = self::exists( $live ) ? $live : $staged;
		self::note_entry( $live, $staged, $path, ! is_dir( $copy ) && in_array( $name, self::drop_ins(), true ), $report );
	}

	/**
	 * {@see self::note_left()} for one entry.
	 *
	 * @param string                                 $live   The live entry.
	 * @param string                                 $staged The backup's copy.
	 * @param string                                 $path   Its path, relative to the site's root.
	 * @param bool                                   $loads  Whether WordPress loads it by itself.
	 * @param array<int, array<string, string|bool>> $report The result's rows, appended to.
	 */
	private static function note_entry( string $live, string $staged, string $path, bool $loads, array &$report ): void {
		$on_site   = self::exists( $live );
		$in_backup = self::exists( $staged );

		if ( $in_backup && ( ! $on_site || is_dir( $staged ) || ! self::same_file( $live, $staged ) ) ) {
			$report[] = self::row( $path, self::REPORT_LEFT, '', '', '', $loads );
		} elseif ( $on_site && ! $in_backup ) {
			$report[] = self::row( $path, self::REPORT_ADDED, '', '', '', $loads );
		}
	}

	/**
	 * One row of the result.
	 *
	 * @param string $path   The path, relative to the site's root.
	 * @param string $status One of {@see self::REPORT_STATUSES}.
	 * @param string $from   The site's version, for a restored plugin or theme.
	 * @param string $to     The backup's version.
	 * @param string $reason Why core refused it.
	 * @param bool   $loads  Whether WordPress loads it by itself.
	 * @return array{path: string, status: string, from: string, to: string, reason: string, loads: bool}
	 */
	private static function row( string $path, string $status, string $from = '', string $to = '', string $reason = '', bool $loads = false ): array {
		return array(
			'path'   => $path,
			'status' => $status,
			'from'   => $from,
			'to'     => $to,
			'reason' => $reason,
			'loads'  => $loads,
		);
	}

	/**
	 * Whether two paths are regular files with the same bytes.
	 *
	 * @param string $a One path.
	 * @param string $b The other.
	 */
	private static function same_file( string $a, string $b ): bool {
		return is_file( $a ) && is_file( $b ) && ! is_link( $a ) && ! is_link( $b ) && filesize( $a ) === filesize( $b ) && hash_file( 'sha256', $a ) === hash_file( 'sha256', $b );
	}

	/**
	 * Whether a kept rule keeps something inside the folder `$path`, so the
	 * folder stays whole: core installs a folder whole, and putting a kept
	 * path back afterwards would write into it. A rule whose fixed start,
	 * before any wildcard, reaches inside keeps it outright; a wildcard rule
	 * that could match inside it (a rule for every plugin's cache folder, or `*.log`)
	 * keeps it when a path in the site's own copy matches, read the way
	 * {@see Brawnbase_Archive_Exclusions::is_excluded()} reads it.
	 *
	 * @param string             $path  A folder, relative to the site's root.
	 * @param string             $live  The same folder on the site.
	 * @param array<int, string> $rules The kept rules.
	 * @return bool|WP_Error Whether a kept rule names a path inside, or why the folder could not be checked.
	 */
	private static function rule_inside( string $path, string $live, array $rules ): bool|WP_Error {
		$wild = array();

		foreach ( $rules as $rule ) {
			$fixed = (string) preg_replace( '/[*?].*$/s', '', $rule );

			if ( str_starts_with( $fixed, $path . '/' ) ) {
				return true;
			}

			if ( $fixed !== $rule && self::could_match_below( $rule, $path . '/' ) ) {
				$wild[] = $rule;
			}
		}

		if ( array() === $wild || ! is_dir( $live ) || is_link( $live ) ) {
			return false;
		}

		// A folder it cannot read, or one past what the plan's walk reads,
		// stays as the site has it, and says why: nothing proves the rule
		// matches nothing inside it.
		try {
			$walk = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $live, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );

			foreach ( $walk as $entry ) {
				if ( --self::$kept_rule_walk_left < 0 ) {
					self::log_archive_message( "restore: the walk for wildcard kept rules reached its limit in {$path}, so it is left as the site has it." );

					return new WP_Error( 'brawnbase_restore_kept_rule_walk_limit', __( 'This site has more files in its plugin and theme folders than the restore checks for paths you keep, so it leaves this folder as it is.', 'brawnbase' ) );
				}

				if ( $entry instanceof SplFileInfo && Brawnbase_Archive_Exclusions::is_excluded( $path . '/' . substr( wp_normalize_path( $entry->getPathname() ), strlen( $live ) + 1 ), $wild ) ) {
					return true;
				}
			}
		} catch ( UnexpectedValueException $unreadable ) {
			self::log_archive_message( "restore: could not read inside {$path}, so it is left as the site has it: {$unreadable->getMessage()}" );

			return new WP_Error( 'brawnbase_restore_kept_rule_unreadable', __( 'The restore could not read every file in this folder to check it for paths you keep, so it leaves the folder as it is.', 'brawnbase' ) );
		}

		return false;
	}

	/**
	 * The most entries {@see self::rule_inside()} reads, across every plugin
	 * and theme folder of one plan, for wildcard kept rules: the plan runs in
	 * the switch's request, under its lock, before it closes the site, so
	 * its walk has one budget, not one per folder.
	 */
	private static function kept_rule_walk_limit(): int {
		/**
		 * Filters how many entries a full-site restore reads, across every
		 * plugin and theme folder, to find paths a wildcard kept rule matches.
		 *
		 * @param int $limit Default 100000.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_kept_rule_walk_limit', self::DEFAULT_KEPT_RULE_WALK_LIMIT ) );
	}

	/**
	 * Whether some path that starts with `$prefix` can match the glob `$rule`
	 * (`*` any characters, `/` included; `?` one): `$prefix` is read against
	 * the pattern, and whatever of the pattern is left can always be met.
	 *
	 * @param string $rule   One kept rule.
	 * @param string $prefix The start of a path.
	 */
	private static function could_match_below( string $rule, string $prefix ): bool {
		$length = strlen( $rule );
		$states = self::glob_closure( array( 0 ), $rule );

		foreach ( str_split( $prefix ) as $char ) {
			$next = array();

			foreach ( $states as $at ) {
				if ( $at < $length && '*' === $rule[ $at ] ) {
					$next[] = $at;
				} elseif ( $at < $length && ( '?' === $rule[ $at ] || $char === $rule[ $at ] ) ) {
					$next[] = $at + 1;
				}
			}

			$states = self::glob_closure( $next, $rule );

			if ( array() === $states ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The positions in `$rule` reachable from `$states` by letting a `*`
	 * match nothing.
	 *
	 * @param array<int, int> $states Positions in the rule.
	 * @param string          $rule   The rule.
	 * @return array<int, int>
	 */
	private static function glob_closure( array $states, string $rule ): array {
		$seen = array();

		while ( array() !== $states ) {
			$at = (int) array_pop( $states );

			if ( isset( $seen[ $at ] ) ) {
				continue;
			}

			$seen[ $at ] = true;

			if ( $at < strlen( $rule ) && '*' === $rule[ $at ] ) {
				$states[] = $at + 1;
			}
		}

		return array_keys( $seen );
	}

	/**
	 * Core's drop-in file names (`_get_dropins()`).
	 *
	 * @return list<string>
	 */
	private static function drop_ins(): array {
		return array_map( 'strval', array_keys( _get_dropins() ) );
	}

	/**
	 * The first segment of each held path, in the paths' order.
	 *
	 * @param array<int, array<int, string>> $held The held paths.
	 * @return array<int, string>
	 */
	private static function heads( array $held ): array {
		$heads = array();

		foreach ( $held as $path ) {
			if ( isset( $path[0] ) && ! in_array( $path[0], $heads, true ) ) {
				$heads[] = $path[0];
			}
		}

		return $heads;
	}

	/**
	 * The held paths below `$name`, one segment shorter, or null when `$name`
	 * is itself a held folder, left where it is.
	 *
	 * @param array<int, array<int, string>> $held The held paths at this level.
	 * @param string                         $name A head ({@see self::heads()}).
	 * @return array<int, array<int, string>>|null
	 */
	private static function held_below( array $held, string $name ): ?array {
		$below = array();

		foreach ( $held as $path ) {
			if ( ( $path[0] ?? null ) !== $name ) {
				continue;
			}

			if ( 1 === count( $path ) ) {
				return null;
			}

			$below[] = array_slice( $path, 1 );
		}

		return $below;
	}

	/**
	 * The refusal for the first live entry the uploads swap would move that is
	 * on another device, or holds a mount point, or for a held path's parent
	 * inside uploads that is a symbolic link, or true when there is none. The
	 * plugin and theme folders are checked once the plan knows which move
	 * ({@see self::item_device_refusal()}).
	 *
	 * @param string             $content    `wp-content`, without its trailing slash.
	 * @param array<int, string> $kept_rules The kept rules.
	 * @return true|WP_Error
	 */
	private static function other_device_entry( string $content, array $kept_rules ) {
		self::$swapped_root = self::swapped_root();

		$held    = self::held_paths( $content );
		$items   = self::item_segments( $content );
		$refusal = self::device_walk( $content, '', $held, $items, self::device_of( $content ), $kept_rules, false );

		if ( is_wp_error( $refusal ) ) {
			return $refusal;
		}

		foreach ( self::mount_points_under( $content ) as $mount ) {
			$moved = self::moved_folder( substr( $mount, strlen( $content ) + 1 ), $held, $items, $kept_rules );

			if ( null !== $moved ) {
				return self::other_device_error( 'wp-content/' . substr( $mount, strlen( $content ) + 1 ), 'wp-content/' . $moved );
			}
		}

		return true;
	}

	/**
	 * {@see self::other_device_entry()} for one folder level, descending as
	 * {@see self::plan_level()} does.
	 *
	 * @param string                                        $folder   The live folder.
	 * @param string                                        $relative The folder relative to `wp-content` (`''` for the root), with a trailing slash.
	 * @param array<int, array<int, string>>                $held     The held paths below this folder.
	 * @param array<int, array{0: list<string>, 1: string}> $items    The plugin and theme roots below this folder.
	 * @param int|null                                      $device   `wp-content`'s device.
	 * @param array<int, string>                            $rules    The kept rules.
	 * @param bool                                          $swapping Whether this folder's entries move.
	 * @return true|WP_Error
	 */
	private static function device_walk( string $folder, string $relative, array $held, array $items, ?int $device, array $rules, bool $swapping ) {
		$heads = array_values( array_unique( array_merge( self::heads( $held ), self::heads( array_column( $items, 0 ) ) ) ) );

		foreach ( self::entries( $folder ) as $name ) {
			$path = 'wp-content/' . $relative . $name;
			$full = $folder . '/' . $name;

			if ( ( '' === $relative && self::is_scratch_name( $name ) ) || Brawnbase_Archive_Exclusions::is_excluded( $path, $rules ) || null !== self::item_root_kind( $items, $name ) ) {
				continue;
			}

			if ( ! in_array( $name, $heads, true ) ) {
				if ( $swapping && self::device_of( $full ) !== $device ) {
					return self::other_device_error( $path );
				}

				continue;
			}

			$below = self::held_below( $held, $name );

			if ( null === $below ) {
				continue;
			}

			$enters = $swapping || $relative . $name === self::$swapped_root;

			// `112.5b`, brawnbase-ef's condition 2: entry by entry is the only
			// way the held folder stays, and a link's entries are another
			// folder's. Moved whole, it would take the held folder with it.
			// Outside uploads nothing beside a held folder moves, so a link
			// there is only left.
			if ( is_link( $full ) || ! is_dir( $full ) ) {
				if ( $enters ) {
					return self::held_parent_error( $path );
				}

				continue;
			}

			$refusal = self::device_walk( $full, $relative . $name . '/', $below, self::items_below( $items, $name ), $device, $rules, $enters );

			if ( is_wp_error( $refusal ) ) {
				return $refusal;
			}
		}

		return true;
	}

	/**
	 * The refusal for a plugin or theme folder the plan moves that is on
	 * another disk, holds a mount point or cannot be renamed, or whose root
	 * is on another disk or cannot take a rename, or true when none is: every
	 * move must be a `rename()`, since `$wp_filesystem->move()` never copies a
	 * folder, and a folder's own `..` changes when it moves, so it must be
	 * writable (`rename(2)`). Only the folders the plan moves are read, so a
	 * mount the restore leaves alone never refuses it.
	 *
	 * @param string                          $content `wp-content`, without its trailing slash.
	 * @param list<array{0: string, 1: bool}> $moved   Each folder, and whether the site's copy moves aside.
	 * @return true|WP_Error
	 */
	private static function item_device_refusal( string $content, array $moved ) {
		$device = self::device_of( $content );
		$mounts = null;

		foreach ( $moved as $item ) {
			list( $live, $on_site ) = $item;

			// The root, or where a restore would create it inside uploads.
			$root = dirname( $live );

			while ( ! self::exists( $root ) && str_starts_with( $root, $content . '/' ) ) {
				$root = dirname( $root );
			}

			if ( ! wp_is_writable( $root ) ) {
				return self::not_renamable_error( self::relative_to_site( $root ) );
			}

			// Read where its files are: a `themes` that links elsewhere is there.
			$real = realpath( $root );

			if ( self::device_of( false === $real ? $root : $real ) !== $device ) {
				return self::other_device_error( self::relative_to_site( dirname( $live ) ) );
			}

			if ( ! $on_site ) {
				continue;
			}

			$path = self::relative_to_site( $live );

			if ( ! wp_is_writable( $live ) ) {
				return self::not_renamable_error( $path );
			}

			if ( self::device_of( $live ) !== $device ) {
				return self::other_device_error( $path );
			}

			$mounts = $mounts ?? self::mount_points_under( $content );

			foreach ( $mounts as $mount ) {
				if ( str_starts_with( $mount, $live . '/' ) ) {
					return self::other_device_error( self::relative_to_site( $mount ), $path );
				}
			}
		}

		return true;
	}

	/**
	 * The folder that would carry a path below `wp-content` with it in the
	 * uploads swap, relative to `wp-content`: the first folder on its way down
	 * moved whole, rather than left (an old scratch folder, what the kept
	 * rules match, a held folder, anything outside uploads) or descended into
	 * (a held path's parents, the way to a plugin or theme root). `null` when
	 * nothing carries it; a plugin or theme root is checked by
	 * {@see self::item_device_refusal()}. Keeping that folder is what lets the
	 * restore leave the mount where it is.
	 *
	 * @param string                                        $relative The path, relative to `wp-content`.
	 * @param array<int, array<int, string>>                $held     The held paths, one segment each.
	 * @param array<int, array{0: list<string>, 1: string}> $items    The plugin and theme roots.
	 * @param array<int, string>                            $rules    The kept rules.
	 */
	private static function moved_folder( string $relative, array $held, array $items, array $rules ): ?string {
		$prefix   = '';
		$swapping = false;

		foreach ( explode( '/', $relative ) as $depth => $name ) {
			if ( ( 0 === $depth && self::is_scratch_name( $name ) ) || Brawnbase_Archive_Exclusions::is_excluded( 'wp-content/' . $prefix . $name, $rules ) || null !== self::item_root_kind( $items, $name ) ) {
				return null;
			}

			if ( ! in_array( $name, array_merge( self::heads( $held ), self::heads( array_column( $items, 0 ) ) ), true ) ) {
				return $swapping ? $prefix . $name : null;
			}

			$below = self::held_below( $held, $name );

			if ( null === $below ) {
				return null;
			}

			$swapping = $swapping || $prefix . $name === self::$swapped_root;
			$items    = self::items_below( $items, $name );
			$held     = $below;
			$prefix  .= $name . '/';
		}

		// A held path's parent: descended into, never moved.
		return null;
	}

	/**
	 * Every mount point below `wp-content`, from `/proc/self/mountinfo` (its
	 * fifth field, with the kernel's octal escapes undone), or none where PHP
	 * may not read it (another system, or `open_basedir`). Bounded by the
	 * number of mounts, never by files. Read only once the swap has set up
	 * the direct filesystem ({@see self::filesystem()}).
	 *
	 * @param string $content `wp-content`, without its trailing slash.
	 * @return array<int, string>
	 */
	private static function mount_points_under( string $content ): array {
		global $wp_filesystem;

		// Through WordPress's own direct filesystem, which the swap set up; an
		// unreadable table reads as no mounts, the device check still standing.
		$table  = $wp_filesystem instanceof WP_Filesystem_Base && $wp_filesystem->is_readable( '/proc/self/mountinfo' ) ? $wp_filesystem->get_contents( '/proc/self/mountinfo' ) : false;
		$mounts = array();

		if ( ! is_string( $table ) ) {
			// Not Linux, or `open_basedir`: each entry that moves is still checked
			// for another device, and no removal walks into one (Vote 35,
			// brawnbase-5a's amendment), but a mount deeper inside one cannot be
			// seen; said so, never passed silently.
			self::log_archive_message( 'could not read the mount table, so a mount point deeper inside a folder the restore moves cannot be seen; each folder it moves was checked for another disk.' );
			$table = '';
		}

		$real  = realpath( $content );
		$roots = array_unique( array_filter( array( $content, false === $real ? '' : untrailingslashit( wp_normalize_path( $real ) ) ) ) );

		foreach ( explode( "\n", $table ) as $line ) {
			$fields = explode( ' ', $line );

			if ( ! isset( $fields[4] ) ) {
				continue;
			}

			$point = (string) preg_replace_callback(
				'/\\\\([0-7]{3})/',
				static function ( array $escape ): string {
					return chr( (int) octdec( $escape[1] ) );
				},
				$fields[4]
			);

			foreach ( $roots as $root ) {
				if ( str_starts_with( $point, $root . '/' ) ) {
					$mounts[] = $content . substr( $point, strlen( $root ) );
				}
			}
		}

		/**
		 * Filters the mount points below `wp-content` a restore refuses to move,
		 * for a host whose mount table PHP cannot read (`open_basedir`).
		 *
		 * @param array<int, string> $mounts  Absolute paths, read from `/proc/self/mountinfo`.
		 * @param string             $content `wp-content`, without its trailing slash.
		 */
		$mounts = apply_filters( 'brawnbase_restore_mount_points', $mounts, $content );

		return array_values( array_filter( $mounts, 'is_string' ) );
	}

	/**
	 * The refusal naming a path on another device, and the folder to keep so
	 * the restore leaves it where it is.
	 *
	 * @param string      $path   The path, relative to the site's root (`wp-content/…`).
	 * @param string|null $keep   The folder that would carry it, when not `$path` itself.
	 */
	private static function other_device_error( string $path, ?string $keep = null ): WP_Error {
		$keep = null === $keep ? $path : $keep;

		return new WP_Error(
			'brawnbase_restore_other_device',
			sprintf(
				/* translators: 1: a folder's path, such as wp-content/uploads/2024. 2: the folder to keep, such as wp-content/uploads. */
				__( '%1$s is on a different disk from the rest of wp-content, so a restore cannot move it. Nothing on this site was changed. Add %2$s to the paths a restore keeps to leave it as it is, then restore again.', 'brawnbase' ),
				$path,
				$keep
			)
		);
	}

	/**
	 * The refusal for a folder WordPress cannot move with a rename.
	 *
	 * @param string $path The folder, relative to the site's root.
	 */
	private static function not_renamable_error( string $path ): WP_Error {
		return new WP_Error(
			'brawnbase_restore_not_renamable',
			sprintf(
				/* translators: %s: a folder's path, such as wp-content/plugins/example. */
				__( 'WordPress cannot move %s with a rename, because it is not writable, and a restore moves folders only by renaming them. Nothing on this site was changed. Ask your host to make it writable by WordPress, or add it to the paths a restore keeps, then restore again.', 'brawnbase' ),
				$path
			)
		);
	}

	/**
	 * The refusal for a staging folder on another device than `wp-content`'s,
	 * naming the uploads folder it is in (never the staging folder, whose name
	 * carries its secret).
	 *
	 * @param string $staging The staging folder, without its trailing slash.
	 */
	private static function staging_device_error( string $staging ): WP_Error {
		return new WP_Error(
			'brawnbase_restore_other_device',
			sprintf(
				/* translators: %s: the folder's path on the server, such as /var/www/wp-content/uploads. */
				__( 'This site\'s uploads folder (%s) is on a different disk from wp-content. A full-site restore prepares its files there and moves them into wp-content, which cannot cross disks, so it cannot run on this site. Nothing on this site was changed.', 'brawnbase' ),
				dirname( $staging, 2 )
			)
		);
	}

	/**
	 * The refusal for a held path's parent that is a symbolic link, and the
	 * folder to keep so the restore leaves it as the site has it.
	 *
	 * @param string $path The parent, relative to the site's root (`wp-content/uploads`).
	 */
	private static function held_parent_error( string $path ): WP_Error {
		return new WP_Error(
			'brawnbase_restore_held_parent_link',
			sprintf(
				/* translators: %s: a folder's path, such as wp-content/uploads. */
				__( '%1$s is a link to another folder, so a restore cannot replace its contents while keeping its own working folder inside it. Nothing on this site was changed. Add %1$s to the paths a restore keeps to leave it as it is, then restore again.', 'brawnbase' ),
				$path
			)
		);
	}

	/**
	 * What the swap holds in place, relative to `wp-content`, one segment
	 * each: the folder named for the plugin under uploads
	 * (`uploads/brawnbase`), which holds the staging folder; each folder
	 * registered inside uploads that the restore does not put back
	 * ({@see self::held_roots_in_uploads()}); and the running plugin's folder,
	 * so no tick ever runs without it. A path that is not under `wp-content`
	 * is not listed, since the swap never walks it.
	 *
	 * The uploads folder is the one the run resolved and holds
	 * (`Brawnbase_Scratch_Directory::held()`), never one read again after the
	 * import (`112.5b`, brawnbase-03's amendment 2).
	 *
	 * @param string $content `wp-content`, without its trailing slash.
	 * @return array<int, array<int, string>>
	 */
	private static function held_paths( string $content ): array {
		$held    = array();
		$uploads = Brawnbase_Scratch_Directory::folder_under_content();

		if ( null !== $uploads ) {
			$held[] = self::segments( $uploads );
		}

		foreach ( self::held_roots_in_uploads( $content ) as $root_in_uploads ) {
			$held[] = self::segments( $root_in_uploads );
		}

		$running = self::running_plugin_path( $content );

		if ( null !== $running ) {
			$held[] = self::segments( $running );
		}

		return array_values(
			array_filter(
				$held,
				static function ( array $path ): bool {
					return array() !== $path;
				}
			)
		);
	}

	/**
	 * The running plugin's folder relative to `wp-content`, where the swap
	 * puts plugins back ({@see self::item_roots()}), or null. Read from
	 * WordPress's own record of where it is installed: `BRAWNBASE_DIR` comes
	 * from `plugin_dir_path( __FILE__ )`, which resolves symbolic links, and
	 * `plugin_basename()` maps them back, so a symlinked plugin folder or
	 * docroot still names its folder under `WP_PLUGIN_DIR` (Vote 35's
	 * amendment, `/code-review high`).
	 *
	 * @param string $content `wp-content`, without its trailing slash.
	 */
	public static function running_plugin_path( string $content ): ?string {
		$plugin = defined( 'BRAWNBASE_FILE' ) && defined( 'WP_PLUGIN_DIR' ) && function_exists( 'plugin_basename' )
			? WP_PLUGIN_DIR . '/' . dirname( plugin_basename( BRAWNBASE_FILE ) )
			: BRAWNBASE_DIR;
		$plugin = untrailingslashit( wp_normalize_path( $plugin ) );

		foreach ( self::item_roots( $content ) as $root ) {
			if ( Brawnbase_Restore_Item_Installer::KIND_PLUGIN === $root['kind'] && dirname( $plugin ) === $content . '/' . $root['path'] ) {
				return $root['path'] . '/' . basename( $plugin );
			}
		}

		return null;
	}

	/**
	 * Every folder the swap puts plugin or theme folders back in, relative to
	 * `wp-content` (`docs/adr/0129` § 1): `themes`; `WP_PLUGIN_DIR`, wherever
	 * it sits inside `wp-content`, which is where the archive holds the site's
	 * plugins, since it captures `wp-content` by path
	 * (`Brawnbase_Archive_Walker`); and each theme directory registered
	 * inside uploads. `WP_PLUGIN_DIR` outside `wp-content` is not in the
	 * archive, so its plugins are left. A root reached through a link
	 * inside uploads is held at the link instead
	 * ({@see self::held_roots_in_uploads()}), and one reached through a link
	 * elsewhere is left; a root that is itself a link is read where it
	 * points. One inside another root (a theme folder a plugin registers in
	 * its own folder) moves with that folder.
	 *
	 * @param string $content `wp-content`, without its trailing slash.
	 * @return list<array{path: string, kind: string}>
	 */
	public static function item_roots( string $content ): array {
		$uploads    = self::swapped_root();
		$candidates = array( array( 'themes', Brawnbase_Restore_Item_Installer::KIND_THEME ) );
		$plugins    = defined( 'WP_PLUGIN_DIR' ) ? self::relative_to_content( $content, (string) WP_PLUGIN_DIR ) : null;

		if ( null !== $plugins ) {
			$candidates[] = array( $plugins, Brawnbase_Restore_Item_Installer::KIND_PLUGIN );
		}

		// `112.14`: the must-use plugins folder, wherever it sits inside
		// `wp-content`, uploads included.
		$mu = defined( 'WPMU_PLUGIN_DIR' ) ? self::relative_to_content( $content, (string) WPMU_PLUGIN_DIR ) : null;

		if ( null !== $mu && '' !== $mu ) {
			$candidates[] = array( $mu, self::KIND_MU_PLUGIN );
		}

		foreach ( self::registered_theme_roots() as $theme_root ) {
			$relative = self::relative_to_content( $content, $theme_root );

			if ( null !== $relative && '' !== $uploads && str_starts_with( $relative, $uploads . '/' ) ) {
				$candidates[] = array( $relative, Brawnbase_Restore_Item_Installer::KIND_THEME );
			}
		}

		$roots = array();

		foreach ( $candidates as $candidate ) {
			list( $path, $kind ) = $candidate;

			if ( isset( $roots[ $path ] ) || null !== self::link_above( $content, $path ) ) {
				continue;
			}

			$roots[ $path ] = array(
				'path' => $path,
				'kind' => $kind,
			);
		}

		// One inside another moves with the outer one's folders.
		foreach ( array_keys( $roots ) as $path ) {
			foreach ( array_keys( $roots ) as $other ) {
				if ( str_starts_with( $path, $other . '/' ) ) {
					unset( $roots[ $path ] );
				}
			}
		}

		return array_values( $roots );
	}

	/**
	 * {@see self::item_roots()} as {@see self::plan_level()} walks them: one
	 * segment each, with their kind.
	 *
	 * @param string $content `wp-content`, without its trailing slash.
	 * @return array<int, array{0: list<string>, 1: string}>
	 */
	private static function item_segments( string $content ): array {
		return array_map(
			static function ( array $root ): array {
				return array( self::segments( $root['path'] ), $root['kind'] );
			},
			self::item_roots( $content )
		);
	}

	/**
	 * Every folder WordPress loads code from that sits inside uploads and that
	 * the restore cannot restore, relative to `wp-content`, held as the site
	 * has it and listed: a plugin, theme or must-use plugin root reached
	 * through a link below uploads, held at the link, which stays whole. One
	 * reached without a link is an item root ({@see self::item_roots()}),
	 * restored entry by entry (`112.14`).
	 *
	 * @param string $content `wp-content`, without its trailing slash.
	 * @return array<int, string>
	 */
	private static function held_roots_in_uploads( string $content ): array {
		$uploads = self::swapped_root();

		if ( '' === $uploads ) {
			return array();
		}

		$roots = array_merge(
			self::registered_theme_roots(),
			defined( 'WP_PLUGIN_DIR' ) ? array( (string) WP_PLUGIN_DIR ) : array()
		);
		$found = array();

		foreach ( $roots as $root ) {
			$relative = self::relative_to_content( $content, $root );

			if ( null !== $relative && str_starts_with( $relative, $uploads . '/' ) ) {
				$link = self::link_above( $content, $relative );

				if ( null !== $link ) {
					$found[] = $link;
				}
			}
		}

		$mu = defined( 'WPMU_PLUGIN_DIR' ) ? self::relative_to_content( $content, (string) WPMU_PLUGIN_DIR ) : null;

		if ( null !== $mu && str_starts_with( $mu, $uploads . '/' ) ) {
			$link = self::link_above( $content, $mu );

			if ( null !== $link ) {
				$found[] = $link;
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * The theme directories WordPress reads: `get_theme_root()` and each one
	 * registered with `register_theme_directory()`.
	 *
	 * @return list<string>
	 */
	private static function registered_theme_roots(): array {
		return array_values( array_filter( array_merge( array( get_theme_root() ), (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) ), 'is_string' ) );
	}

	/**
	 * A path relative to `wp-content`, or null when it is not below it.
	 *
	 * @param string $content `wp-content`, without its trailing slash.
	 * @param string $path    An absolute path.
	 */
	private static function relative_to_content( string $content, string $path ): ?string {
		$path = untrailingslashit( wp_normalize_path( $path ) );

		return str_starts_with( $path, $content . '/' ) ? substr( $path, strlen( $content ) + 1 ) : null;
	}

	/**
	 * The first folder on the way down to `$relative`, itself left out, that
	 * is a symbolic link, relative to `wp-content`, or null.
	 *
	 * @param string $content  `wp-content`, without its trailing slash.
	 * @param string $relative A path relative to `wp-content`.
	 */
	private static function link_above( string $content, string $relative ): ?string {
		$segments = self::segments( $relative );
		$folder   = '';

		foreach ( array_slice( $segments, 0, -1 ) as $segment ) {
			$folder .= ( '' === $folder ? '' : '/' ) . $segment;

			if ( is_link( $content . '/' . $folder ) ) {
				return $folder;
			}
		}

		return null;
	}

	/**
	 * The uploads folder the swap moves entries in, relative to `wp-content`:
	 * the one holding the plugin's own folder
	 * (`Brawnbase_Scratch_Directory::folder_under_content()`), or '' when
	 * uploads is outside `wp-content`.
	 */
	private static function swapped_root(): string {
		$folder = Brawnbase_Scratch_Directory::folder_under_content();

		return null === $folder || ! str_contains( $folder, '/' ) ? '' : dirname( $folder );
	}

	/**
	 * A plugin or theme root's entries, read where it points when it is a
	 * link, or none when it is missing or unreadable.
	 *
	 * @param string $folder The root.
	 * @return array<int, string>
	 */
	private static function root_entries( string $folder ): array {
		if ( ! is_dir( $folder ) ) {
			return array();
		}

		$names = @scandir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable folder has no entries to move.

		return false === $names ? array() : array_values( array_diff( $names, array( '.', '..' ) ) );
	}

	/**
	 * A relative path's segments, empty ones left out.
	 *
	 * @param string $relative The path.
	 * @return list<string>
	 */
	private static function segments( string $relative ): array {
		return array_values(
			array_filter(
				explode( '/', $relative ),
				static function ( string $segment ): bool {
					return '' !== $segment;
				}
			)
		);
	}

	/**
	 * Whether a top-level name is a folder 1.3.1 and earlier staged in at the
	 * top of `wp-content`: this site's, never moved, since it may hold a kept
	 * snapshot, or one another site's archive could carry, never restored.
	 *
	 * @param string $name A top-level entry of `wp-content`.
	 */
	public static function is_scratch_name( string $name ): bool {
		return str_starts_with( $name, Brawnbase_Scratch_Directory::LEGACY_PREFIX );
	}

	/**
	 * A folder's entries, or none when it is missing or unreadable.
	 *
	 * @param string $folder The folder.
	 * @return array<int, string>
	 */
	private static function entries( string $folder ): array {
		if ( ! is_dir( $folder ) || is_link( $folder ) ) {
			return array();
		}

		$names = @scandir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an unreadable folder has no entries to move.

		return false === $names ? array() : array_values( array_diff( $names, array( '.', '..' ) ) );
	}

	/**
	 * The device a path itself is on (`lstat()`, so a symbolic link is read as
	 * the link), or `null` when it cannot be read.
	 *
	 * @param string $path The path.
	 */
	private static function device_of( string $path ): ?int {
		clearstatcache( true, $path );

		$stat = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing path reads as no device.

		return false === $stat ? null : (int) $stat['dev'];
	}

	/**
	 * The refusal while another restore's swap is unfinished.
	 */
	private static function unfinished_error(): WP_Error {
		return new WP_Error( 'brawnbase_restore_swap_unfinished', __( 'An earlier restore\'s files are still being moved into place. Nothing on this site was changed. Wait for it to finish, or contact support if it does not.', 'brawnbase' ) );
	}

	/**
	 * The refusal while a swap could not be put back. Without words, its data
	 * holds what words it later: called again with that data, it gives them.
	 *
	 * @param array<string, mixed> $journal The journal, or a refusal's data.
	 * @param bool                 $worded  False for the refusal without words ({@see self::run()}).
	 */
	public static function stuck_error( array $journal, bool $worded = true ): WP_Error {
		if ( ! $worded ) {
			return new WP_Error(
				'brawnbase_restore_swap_stuck',
				'',
				array(
					'snapshot' => is_string( $journal['snapshot'] ?? null ) ? $journal['snapshot'] : '',
					'lost'     => array_values( array_filter( (array) ( $journal['lost'] ?? array() ), 'is_string' ) ),
				)
			);
		}

		$message = sprintf(
			/* translators: %s: a folder's path on the server. */
			__( 'An earlier restore could not put this site\'s files back, and its previous files are in %s. Restores stay off until that is resolved. Contact support.', 'brawnbase' ),
			is_string( $journal['snapshot'] ?? null ) ? $journal['snapshot'] : ''
		);
		$lost = array_map( array( self::class, 'relative_to_site' ), array_values( array_filter( (array) ( $journal['lost'] ?? array() ), 'is_string' ) ) );

		if ( array() !== $lost ) {
			$message .= ' ' . sprintf(
				/* translators: %s: a list of folders, such as wp-content/plugins/example. */
				__( 'WordPress no longer holds this site\'s previous copy of these, so they are not in that folder: %s.', 'brawnbase' ),
				implode( ', ', $lost )
			);
		}

		return new WP_Error( 'brawnbase_restore_swap_stuck', $message );
	}
}
