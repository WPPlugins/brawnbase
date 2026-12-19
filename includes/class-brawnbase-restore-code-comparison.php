<?php
/**
 * Finds, before a full-site restore closes the site, which of the backup's
 * plugins and themes are already the site's own, so the switch moves only
 * the ones that differ.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';
require_once __DIR__ . '/class-brawnbase-archive-exclusions.php';
require_once __DIR__ . '/class-brawnbase-restore-item-installer.php';
require_once __DIR__ . '/class-brawnbase-restore-local-paths.php';

/**
 * `docs/adr/0129` § 1 and § 5 (`plans/phase_112.md` `112.11b`). A full-site
 * restore puts each plugin and theme folder back from the backup's own files,
 * moved into place by the switch ({@see Brawnbase_Restore_Swap}); one that is
 * the same as the site's own, every file byte for byte, is not moved. This
 * compares them, one folder at a time in the preparing ticks while the site
 * is open, so the closed request only re-reads each unchanged folder's file
 * list ({@see self::still_same()}).
 *
 * Until 1.5.1 this was `Brawnbase_Restore_Wporg_Packages`, which also fetched
 * WordPress.org's copy of each folder that differed and installed only that
 * (`112.6c`). WordPress.org's answers of 2026-12-10 and 2026-12-11 settle a
 * restore of the backup's own files instead: *"A genuine restoration of the
 * site's backed-up files as part of backup functionality may be acceptable"*.
 * The fetch retired with them; nothing here makes a request.
 *
 * **Cost.** On the customer's server only. Per folder: its file list and
 * sizes, then a SHA-256 of each file only when every size matches, at most
 * every staged file and its live copy read once, in ticks bounded by the
 * restore's deadline (`Brawnbase_Restore_Orchestrator::advance_compare()`).
 */
final class Brawnbase_Restore_Code_Comparison {

	use Brawnbase_Archive_Log;

	/** Not compared yet. */
	public const STATUS_PENDING = 'pending';

	/** The backup's copy is the site's own: not moved. */
	public const STATUS_SAME = 'same';

	/** The backup's copy differs from the site's, or the site lacks it: moved in. */
	public const STATUS_DIFFERS = 'differs';

	/** Times one folder is begun before it is taken as differing (a request that died inside it). */
	private const MAX_ATTEMPTS = 2;

	/**
	 * Where 1.5.x set the backup's copy aside, beside WordPress.org's, while
	 * WordPress.org's took its place ({@see self::recover_fetching_phase()}).
	 */
	private const LEGACY_ASIDE = '.brawnbase-backup-copy';

	/**
	 * Every plugin and theme folder the backup holds in a folder the swap puts
	 * them back in ({@see Brawnbase_Restore_Swap::item_roots()}) and the site
	 * has, keyed by its path under `wp-content`, each pending. Not the
	 * running plugin, which the swap never moves; not one a kept rule names
	 * whole; not a link.
	 *
	 * @param string             $staging    The unpacked tree.
	 * @param array<int, string> $kept_rules The rules whose paths stay as the site has them.
	 * @return array<string, array{path: string, kind: string, status: string, attempts: int, fingerprint: string}>
	 */
	public static function listing( string $staging, array $kept_rules ): array {
		require_once __DIR__ . '/class-brawnbase-restore-swap.php';

		$content  = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$running  = Brawnbase_Restore_Swap::running_plugin_path( $content );
		$compared = array();

		foreach ( Brawnbase_Restore_Swap::item_roots( $content ) as $root ) {
			$staged = $staging . '/' . $root['path'];

			// No such folder on the site: nothing to compare with, so each
			// folder in it differs, and the plan moves or lists it as it is.
			if ( ! is_dir( $content . '/' . $root['path'] ) ) {
				continue;
			}

			foreach ( self::entries( $staged ) as $name ) {
				$path = $root['path'] . '/' . $name;

				if ( is_link( $staged . '/' . $name ) || ! is_dir( $staged . '/' . $name ) || $path === $running ) {
					continue;
				}

				if ( Brawnbase_Archive_Exclusions::is_excluded( 'wp-content/' . $path, $kept_rules ) ) {
					continue;
				}

				$compared[ $path ] = array(
					'path'        => $path,
					'kind'        => $root['kind'],
					'status'      => self::STATUS_PENDING,
					'attempts'    => 0,
					'fingerprint' => '',
				);
			}
		}

		return $compared;
	}

	/**
	 * The key of the next folder to compare, or null when every one is.
	 *
	 * @param array<string, array<string, mixed>> $compared {@see self::listing()}'s shape.
	 */
	public static function next( array $compared ): ?string {
		foreach ( $compared as $key => $entry ) {
			if ( self::STATUS_PENDING === ( $entry['status'] ?? null ) ) {
				return (string) $key;
			}
		}

		return null;
	}

	/**
	 * How many folders are compared, of how many.
	 *
	 * @param array<string, array<string, mixed>> $compared {@see self::listing()}'s shape.
	 * @return array{done: int, total: int}
	 */
	public static function counts( array $compared ): array {
		$done = 0;

		foreach ( $compared as $entry ) {
			if ( self::STATUS_PENDING !== ( $entry['status'] ?? null ) ) {
				++$done;
			}
		}

		return array(
			'done'  => $done,
			'total' => count( $compared ),
		);
	}

	/**
	 * Compares one folder with the site's. The caller saves the entry it
	 * returns, and counts an attempt (`attempts`) saved before it calls, so a
	 * request that dies inside it is not begun forever: past
	 * {@see self::MAX_ATTEMPTS} the folder is taken as differing, and moved,
	 * which is always a correct restore of it.
	 *
	 * @param array<string, mixed> $entry   One of {@see self::listing()}'s entries.
	 * @param string               $staging The unpacked tree.
	 * @return array<string, mixed> The entry, compared.
	 */
	public static function check( array $entry, string $staging ): array {
		$entry['status'] = self::STATUS_DIFFERS;

		if ( (int) $entry['attempts'] > self::MAX_ATTEMPTS ) {
			self::log_archive_message( "restore: comparing {$entry['path']} stopped twice, so it is restored from the backup." );

			return $entry;
		}

		$staged = $staging . '/' . $entry['path'];
		$live   = self::live_path( $entry );

		if ( ! is_dir( $live ) || is_link( $live ) ) {
			return $entry;
		}

		// Read before and after the hash: a folder that changed while it was
		// hashed (core's automatic update) differs, and is put back.
		$before = self::fingerprint( $live );

		if ( '' !== $before && self::same_tree( $staged, $live ) && self::fingerprint( $live ) === $before ) {
			$entry['status']      = self::STATUS_SAME;
			$entry['fingerprint'] = $before;
		}

		return $entry;
	}

	/**
	 * Whether a folder found the same as the backup's is still the site's own
	 * as it was then, read from each file's inode, size and times, not its
	 * content ({@see self::fingerprint()}): the switch reads it in the closed
	 * request, and an update in between (core's automatic one) changes them.
	 *
	 * @param array<string, mixed> $entry One of {@see self::listing()}'s entries, {@see self::STATUS_SAME}.
	 */
	public static function still_same( array $entry ): bool {
		$live = self::live_path( $entry );

		return is_dir( $live ) && ! is_link( $live ) && '' !== (string) ( $entry['fingerprint'] ?? '' ) && self::fingerprint( $live ) === $entry['fingerprint'];
	}

	/**
	 * A 1.5.x restore stopped in its WordPress.org phase, finished under
	 * `docs/adr/0129`: each backup copy that phase had set aside for
	 * WordPress.org's goes back into the unpacked tree (a copy WordPress.org's
	 * had already replaced matched the backup's file for file), the
	 * downloads go, and the run state compares afresh. Bounded by the plugin
	 * and theme folders that phase listed. A copy that cannot be moved back
	 * stops the restore before anything on the site changes, its downloads
	 * left for the restore's cleanup: without it, the site's own copy would
	 * stay as if added since the backup.
	 *
	 * @param array<string, mixed> $state The run state, in `fetching_packages`.
	 * @return array<string, mixed>|WP_Error The run state, its `packages` dropped, its `code_compared` unset; or why a backup's copy could not go back.
	 */
	public static function recover_fetching_phase( array $state ) {
		require_once __DIR__ . '/class-brawnbase-restore-swap.php';

		$backup_id  = (string) $state['backup_id'];
		$staging    = Brawnbase_Restore_Local_Paths::unpack_staging_dir( $backup_id );
		$fetched    = Brawnbase_Restore_Local_Paths::wporg_packages_dir( $backup_id );
		$filesystem = Brawnbase_Restore_Swap::filesystem();

		// Not direct: nothing is moved or removed, and the next tick's swap
		// refuses the restore with the reason, as for any restore here.
		if ( is_wp_error( $filesystem ) ) {
			unset( $state['packages'], $state['code_compared'] );

			return $state;
		}

		foreach ( is_array( $state['packages'] ?? null ) ? $state['packages'] : array() as $entry ) {
			$kind = (string) ( is_array( $entry ) ? ( $entry['kind'] ?? '' ) : '' );
			$slug = (string) ( is_array( $entry ) ? ( $entry['slug'] ?? '' ) : '' );

			if ( ! isset( Brawnbase_Restore_Item_Installer::TEMP_BACKUP_DIRS[ $kind ] ) || '' === $slug || str_contains( $slug, '/' ) || str_starts_with( $slug, '.' ) ) {
				continue;
			}

			$staged = $staging . '/' . Brawnbase_Restore_Item_Installer::TEMP_BACKUP_DIRS[ $kind ] . '/' . $slug;
			$aside  = $fetched . '/' . $kind . '/' . $slug . '/' . self::LEGACY_ASIDE;

			if ( ! file_exists( $staged ) && ! is_link( $staged ) && is_dir( $aside ) && ! is_link( $aside ) && ! $filesystem->move( $aside, $staged ) ) {
				return new WP_Error(
					'brawnbase_restore_backup_copy_not_moved',
					sprintf(
						/* translators: %s: a plugin or theme folder, such as "plugins/example". */
						__( 'The restore could not move the backup\'s copy of %s back into its working folder, so it stopped. Nothing on this site was changed. Restore again.', 'brawnbase' ),
						Brawnbase_Restore_Item_Installer::TEMP_BACKUP_DIRS[ $kind ] . '/' . $slug
					)
				);
			}
		}

		Brawnbase_Restore_Local_Paths::remove_directory_recursive( $fetched );
		self::log_archive_message( 'restore: a restore begun before this version stopped while it checked plugins and themes with WordPress.org; it compares them with the site instead.' );

		unset( $state['packages'], $state['code_compared'] );

		return $state;
	}

	/**
	 * The plugins the restored site has active and the theme it uses: from the
	 * restore's staged options table, read through core's `get_option()`
	 * against it ({@see Brawnbase_Restore_Staged_Tables::against_staged()}),
	 * or the site's own where the backup has no database.
	 *
	 * Read with `wp_installing()` on, as core's `wp_initialize_site()` does
	 * while it fills another site's tables: `get_option()` then reads the row
	 * from `$wpdb->options` and skips the object cache (6.9 and 7.1.5). A
	 * persistent object cache's `alloptions` is the live site's, whatever
	 * table `$wpdb->options` names, so a cached read would name the live
	 * site's theme and plugins.
	 *
	 * @return array{plugins: list<string>, themes: list<string>}
	 */
	public static function restored_active(): array {
		require_once __DIR__ . '/class-brawnbase-restore-staged-tables.php';

		$read = static function (): array {
			$installing = wp_installing( true );

			try {
				$plugins = get_option( 'active_plugins', array() );
				$themes  = array( (string) get_option( 'stylesheet', '' ), (string) get_option( 'template', '' ) );
			} finally {
				wp_installing( $installing );
			}

			return array(
				'plugins' => array_values( array_filter( is_array( $plugins ) ? $plugins : array(), 'is_string' ) ),
				'themes'  => array_values( array_unique( array_filter( $themes ) ) ),
			);
		};

		return Brawnbase_Restore_Staged_Tables::against_staged( $read );
	}

	/**
	 * A theme the restored site uses that it would not have once the switch
	 * is done (not on the site, and not put back by this restore), or null.
	 * Core falls back to another theme only on the Themes screen and in the
	 * Customizer (`validate_current_theme()`, 7.1.5), so the site's own pages
	 * would show nothing until an administrator opened one.
	 *
	 * @param array{plugins: list<string>, themes: list<string>} $active   {@see self::restored_active()}.
	 * @param string[]                                           $restored The theme folders the switch puts back.
	 */
	public static function missing_theme( array $active, array $restored ): ?string {
		$root = Brawnbase_Restore_Item_Installer::root( Brawnbase_Restore_Item_Installer::KIND_THEME );

		foreach ( $active['themes'] as $theme ) {
			if ( in_array( $theme, $restored, true ) || is_dir( $root . '/' . $theme ) ) {
				continue;
			}

			// A theme in a folder a plugin registered (`register_theme_directory()`).
			if ( function_exists( 'wp_get_theme' ) && wp_get_theme( $theme )->exists() ) {
				continue;
			}

			return $theme;
		}

		return null;
	}

	/**
	 * Whether the restored site has a plugin active or uses a theme.
	 *
	 * @param array{plugins: list<string>, themes: list<string>} $active {@see self::restored_active()}.
	 * @param string                                             $kind   {@see Brawnbase_Restore_Item_Installer::KIND_PLUGIN} or `KIND_THEME`.
	 * @param string                                             $slug   The folder.
	 */
	public static function is_active( array $active, string $kind, string $slug ): bool {
		if ( Brawnbase_Restore_Item_Installer::KIND_THEME === $kind ) {
			return in_array( $slug, $active['themes'], true );
		}

		foreach ( $active['plugins'] as $file ) {
			if ( str_starts_with( $file, $slug . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The site's own copy of a compared folder.
	 *
	 * @param array<string, mixed> $entry One of {@see self::listing()}'s entries.
	 */
	private static function live_path( array $entry ): string {
		return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) . '/' . (string) ( $entry['path'] ?? '' );
	}

	/**
	 * Whether two folders hold the same files, byte for byte, none missing or
	 * added. A link anywhere in either, or a file that cannot be read, is not
	 * the same. Empty folders are not compared: they hold no code.
	 *
	 * @param string $a One folder.
	 * @param string $b The other.
	 */
	private static function same_tree( string $a, string $b ): bool {
		$left  = self::files_in( $a );
		$right = self::files_in( $b );

		if ( null === $left || null === $right || count( $left ) !== count( $right ) ) {
			return false;
		}

		foreach ( $left as $relative => $size ) {
			if ( ! isset( $right[ $relative ] ) || $right[ $relative ] !== $size ) {
				return false;
			}
		}

		foreach ( array_keys( $left ) as $relative ) {
			$one = hash_file( 'sha256', $a . '/' . $relative );

			if ( false === $one || hash_file( 'sha256', $b . '/' . $relative ) !== $one ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Each file under a folder, by its path relative to it, with its size; or
	 * null when the walk meets a link or something it cannot read.
	 *
	 * @param string $folder The folder.
	 * @param string $prefix The path walked so far, relative to the top.
	 * @return array<string, int>|null
	 */
	private static function files_in( string $folder, string $prefix = '' ): ?array {
		$files = array();

		if ( is_link( $folder ) || ! is_dir( $folder ) ) {
			return null;
		}

		$names = scandir( $folder );

		if ( false === $names ) {
			return null;
		}

		foreach ( array_diff( $names, array( '.', '..' ) ) as $name ) {
			$path     = $folder . '/' . $name;
			$relative = $prefix . $name;

			if ( is_link( $path ) ) {
				return null;
			}

			if ( is_dir( $path ) ) {
				$below = self::files_in( $path, $relative . '/' );

				if ( null === $below ) {
					return null;
				}

				$files += $below;

				continue;
			}

			$size = is_file( $path ) ? filesize( $path ) : false;

			if ( false === $size ) {
				return null;
			}

			$files[ $relative ] = $size;
		}

		return $files;
	}

	/**
	 * Each file's path, inode, size and times under a folder, hashed. Core's
	 * update unpacks the new version beside the old and moves it in, so its
	 * files are new inodes even within the same second.
	 *
	 * @param string $folder The folder.
	 */
	private static function fingerprint( string $folder ): string {
		clearstatcache();

		$files = self::files_in( $folder );

		if ( null === $files ) {
			return '';
		}

		ksort( $files, SORT_STRING );

		$lines = array();

		foreach ( array_keys( $files ) as $relative ) {
			$stat    = lstat( $folder . '/' . $relative );
			$lines[] = false === $stat ? $relative : $relative . "\0" . $stat['ino'] . "\0" . $stat['size'] . "\0" . $stat['mtime'] . "\0" . $stat['ctime'];
		}

		return hash( 'sha256', implode( "\n", $lines ) );
	}

	/**
	 * A folder's entries, sorted, or none when it cannot be read.
	 *
	 * @param string $folder The folder.
	 * @return list<string>
	 */
	private static function entries( string $folder ): array {
		$names = is_dir( $folder ) && ! is_link( $folder ) ? scandir( $folder ) : false;

		return false === $names ? array() : array_values( array_diff( $names, array( '.', '..' ) ) );
	}
}
