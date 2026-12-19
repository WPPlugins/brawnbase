<?php
/**
 * Glob-style path exclusion matching for the full-site archiver.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Matches a path (always relative to `ABSPATH`, forward-slashed — the same
 * shape `screen-settings.php`'s own placeholder shows, `wp-content/cache/*`)
 * against the site owner's `brawnbase_exclusion_rules` (Phase 12 session
 * `12.1b`/`12.2`, read via {@see Brawnbase_Settings_Page::exclusion_rules_option()}).
 *
 * **Hand-rolled glob matching, not `fnmatch()`.** `fnmatch()` is unavailable
 * on Windows PHP builds — a real, if uncommon, WP hosting environment this
 * plugin must not silently misbehave on (a rule that can never match is worse
 * than one that is merely permissive, since the failure is invisible to the
 * site owner). `*` and `?` are the only two wildcard tokens `screen-settings.php`
 * documents to users, so that is the entire grammar this class implements.
 */
final class Brawnbase_Archive_Exclusions {

	/**
	 * Compiled regex fragments, keyed by their source glob pattern —
	 * `is_excluded()` is called once per file/directory the walker visits,
	 * against the same small rule set every time within one tick, so
	 * rebuilding each rule's regex character-by-character on every single
	 * call (`glob_to_regex()`) was pure repeated work (`/code-review high`
	 * finding, session `12.5b`). Keyed by pattern rather than cleared per
	 * tick — a compiled fragment for a given glob string is valid forever,
	 * since `glob_to_regex()` is a pure function of its input.
	 *
	 * @var array<string, string>
	 */
	private static array $compiled_regex_cache = array();

	/**
	 * Whether `$relative_path` (e.g. `wp-content/cache/object-cache/foo.php`)
	 * is excluded by any of `$rules`.
	 *
	 * A rule matches in either of two ways: (a) a direct glob match against
	 * the full relative path, or (b) `$relative_path` is the rule's own
	 * directory (stripped of a trailing `/*`) or falls beneath it — this is
	 * what lets a rule like `wp-content/cache/*` prune the WHOLE `cache`
	 * directory at the walker's directory-entry check, rather than requiring
	 * the walker to enumerate every file beneath it just to glob-match each
	 * one individually.
	 *
	 * @param string        $relative_path The candidate path, relative to `ABSPATH`, forward-slashed.
	 * @param array<string> $rules         `brawnbase_exclusion_rules` option value.
	 */
	public static function is_excluded( string $relative_path, array $rules ): bool {
		foreach ( $rules as $rule ) {
			if ( '' === $rule ) {
				continue;
			}

			if ( self::glob_matches( $rule, $relative_path ) ) {
				return true;
			}

			$prefix = untrailingslashit( self::strip_trailing_glob( $rule ) );

			if ( '' !== $prefix && ( $relative_path === $prefix || str_starts_with( $relative_path, $prefix . '/' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Removes a trailing `/*` (or bare `*`) from a rule so it can also be
	 * used as a directory-prefix test — `wp-content/cache/*` becomes
	 * `wp-content/cache`.
	 *
	 * @param string $rule One `brawnbase_exclusion_rules` entry.
	 */
	private static function strip_trailing_glob( string $rule ): string {
		if ( str_ends_with( $rule, '/*' ) ) {
			return substr( $rule, 0, -2 );
		}

		return $rule;
	}

	/**
	 * Whether `$subject` matches the glob `$pattern` — `*` for zero-or-more of
	 * any character (including `/`, deliberately: `screen-settings.php`'s own
	 * example, `wp-content/cache/*`, only makes sense if `*` crosses path
	 * separators) and `?` for exactly one character. Every other character is
	 * matched literally.
	 *
	 * @param string $pattern One `brawnbase_exclusion_rules` entry.
	 * @param string $subject The candidate path being tested.
	 */
	private static function glob_matches( string $pattern, string $subject ): bool {
		if ( ! isset( self::$compiled_regex_cache[ $pattern ] ) ) {
			self::$compiled_regex_cache[ $pattern ] = self::glob_to_regex( $pattern );
		}

		return 1 === preg_match( '#^' . self::$compiled_regex_cache[ $pattern ] . '$#', $subject );
	}

	/**
	 * Translates a `*`/`?` glob into an anchored-fragment regex, escaping
	 * every other character so user-supplied text can never inject regex
	 * syntax.
	 *
	 * @param string $pattern One `brawnbase_exclusion_rules` entry.
	 */
	private static function glob_to_regex( string $pattern ): string {
		$regex = '';

		foreach ( str_split( $pattern ) as $char ) {
			if ( '*' === $char ) {
				$regex .= '.*';
			} elseif ( '?' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '#' );
			}
		}

		return $regex;
	}

	/**
	 * The most entries {@see self::kept_on_site()} reads from one folder, by
	 * default ({@see self::kept_listing_limit()}).
	 */
	private const DEFAULT_KEPT_LISTING_LIMIT = 500;

	/**
	 * What `$rules` keep on this site as it is now, for a restore's
	 * confirmation to name. `plans/phase_112.md` `112.7e`: on brawnbase.site
	 * it listed all seventeen rules as "kept as they are on this site",
	 * thirteen of them for folders the site did not have, with wildcards
	 * no one could look for.
	 *
	 * A rule without a wildcard names its path when the path exists, and one
	 * ending `/*` names its folder. A rule whose only wildcard is the `*`
	 * ending its last segment (`wp-content/backup*`) names each entry of that
	 * folder it matches, read once: anything deeper it matches is inside one
	 * of those entries. Any other wildcard rule could match anywhere below,
	 * since {@see self::glob_to_regex()} lets `*` and `?` match `/` as well
	 * (`*.log`, `wp-content/*backup*`), and one read cannot show that, so it
	 * is returned as written. Backups and restores walk only `wp-content`,
	 * testing `wp-content/<path>`, so a rule that can match no such path
	 * (`wp-config.php`) is left out, and a rule that keeps `wp-content`
	 * itself names it, a wildcard rule matching it (`wp-content*`) included.
	 * A folder is read once, however many of the rules read it, so the cost
	 * is one bounded read per folder, not one per rule.
	 *
	 * @param array<string> $rules The kept rules ({@see self::active_rules()}).
	 * @return array{paths: list<string>, patterns: list<string>} Paths relative to `ABSPATH`, sorted, each once; and the rules shown as written.
	 */
	public static function kept_on_site( array $rules ): array {
		$paths    = array();
		$patterns = array();
		$listings = array();

		foreach ( $rules as $rule ) {
			$fixed = untrailingslashit( self::strip_trailing_glob( $rule ) );

			if ( 'wp-content' === $fixed || ( self::has_wildcard( $rule ) && self::is_excluded( 'wp-content', array( $rule ) ) ) ) {
				$paths[] = 'wp-content';

				continue;
			}

			if ( ! str_starts_with( $rule, 'wp-content/' ) ) {
				if ( self::has_wildcard( $rule ) && str_starts_with( 'wp-content/', self::before_wildcard( $rule ) ) ) {
					$patterns[] = $rule;
				}

				continue;
			}

			if ( ! self::has_wildcard( $fixed ) ) {
				if ( file_exists( self::on_disk( $fixed ) ) ) {
					$paths[] = $fixed;
				}

				continue;
			}

			$folder = substr( $rule, 0, (int) strrpos( $rule, '/' ) );

			if ( ! str_ends_with( $rule, '*' ) || self::has_wildcard( substr( $rule, 0, -1 ) ) ) {
				$patterns[] = $rule;

				continue;
			}

			if ( ! array_key_exists( $folder, $listings ) ) {
				$listings[ $folder ] = self::folder_entries( $folder );
			}

			if ( null === $listings[ $folder ] ) {
				$patterns[] = $rule;

				continue;
			}

			foreach ( $listings[ $folder ] as $path ) {
				if ( self::is_excluded( $path, array( $rule ) ) ) {
					$paths[] = $path;
				}
			}
		}

		$paths = array_values( array_unique( $paths ) );
		sort( $paths, SORT_STRING );

		return array(
			'paths'    => $paths,
			'patterns' => array_values( array_unique( $patterns ) ),
		);
	}

	/**
	 * The entries of `$folder`, as paths relative to `ABSPATH` the way
	 * {@see self::is_excluded()} reads them, or null when the folder could not
	 * be read whole within {@see self::kept_listing_limit()}.
	 *
	 * @param string $folder A folder relative to `ABSPATH`, under `wp-content/`, without wildcards.
	 * @return list<string>|null
	 */
	private static function folder_entries( string $folder ): ?array {
		$directory = self::on_disk( $folder );

		if ( ! is_dir( $directory ) ) {
			return array();
		}

		$entries = array();
		$limit   = self::kept_listing_limit();

		try {
			foreach ( new FilesystemIterator( $directory, FilesystemIterator::SKIP_DOTS ) as $entry ) {
				if ( count( $entries ) >= $limit ) {
					return null;
				}

				if ( $entry instanceof SplFileInfo ) {
					$entries[] = $folder . '/' . $entry->getFilename();
				}
			}
		} catch ( UnexpectedValueException $unreadable ) {
			return null;
		}

		return $entries;
	}

	/**
	 * The most entries {@see self::kept_on_site()} reads from one folder. The
	 * restore confirmation reads them as the Backup screen loads, so a folder
	 * of many files costs a bounded read; past it, its rules are shown as
	 * written.
	 */
	private static function kept_listing_limit(): int {
		/**
		 * Filters how many entries a restore's confirmation reads from one
		 * folder to name the paths a wildcard kept rule matches.
		 *
		 * @param int $limit Default 500.
		 */
		return max( 1, (int) apply_filters( 'brawnbase_restore_kept_listing_limit', self::DEFAULT_KEPT_LISTING_LIMIT ) );
	}

	/**
	 * A rule's text before its first wildcard: every path it can match starts
	 * with it.
	 *
	 * @param string $rule The rule.
	 */
	private static function before_wildcard( string $rule ): string {
		return substr( $rule, 0, strcspn( $rule, '*?' ) );
	}

	/**
	 * Whether a rule or part of one holds a wildcard.
	 *
	 * @param string $text The rule or part.
	 */
	private static function has_wildcard( string $text ): bool {
		return str_contains( $text, '*' ) || str_contains( $text, '?' );
	}

	/**
	 * Where a path relative to `ABSPATH` under `wp-content/` is on disk: in
	 * `WP_CONTENT_DIR`, wherever the site keeps it, as the archiver walks it.
	 *
	 * @param string $path A path starting `wp-content`.
	 */
	private static function on_disk( string $path ): string {
		return WP_CONTENT_DIR . substr( $path, strlen( 'wp-content' ) );
	}

	/**
	 * Every rule in force: this site's exclusion rules (the cloud's copy once
	 * synced, `Brawnbase_Settings_Page::exclusion_rules_option()`) plus the
	 * built-in ones below. The capture leaves these paths out, and a restore
	 * leaves them as the site has them (`Brawnbase_Restore_Unpacker`): what
	 * was never backed up is never replaced.
	 *
	 * It loads the two classes it reads itself: since `112.1` the Backup
	 * screen's restore confirmations read it too, and a caller relying on
	 * another to have loaded them ran only where one had.
	 *
	 * @return list<string>
	 */
	public static function active_rules(): array {
		require_once __DIR__ . '/class-brawnbase-settings-sync.php';
		require_once __DIR__ . '/class-brawnbase-settings-page.php';

		// The built-in debug-log rule and the cloud's default list both name
		// `wp-content/debug.log` when `WP_DEBUG_LOG` is true: each rule once,
		// or the restore confirmation lists it twice (`plans/phase_112.md` `112.7d`).
		return array_values( array_unique( array_merge( self::default_rules(), Brawnbase_Settings_Page::exclusion_rules_option() ) ) );
	}

	/**
	 * The narrow, deterministic slice of `docs/adr/0022`'s "excluded by
	 * default: … logs" that this class can compute WITHOUT guessing at a
	 * cache directory name or a competing backup plugin's slug — both of
	 * which vary by site and are exactly what `brawnbase_exclusion_rules`
	 * exists for. That setting starts as the cloud's measured list of caches,
	 * other backup plugins' output and a leftover `wp-content/debug.log`
	 * (`config/sitebackup.php`'s `default_exclusion_rules`,
	 * `plans/phase_87.md` `87.2b`), which the site owner can edit. The
	 * built-in rules only ever exclude something they can derive with
	 * certainty: the site's OWN configured debug log, resolved from
	 * `WP_DEBUG_LOG` itself (a boolean, or a custom path inside
	 * `wp-content/`) exactly as WordPress core interprets it. The cloud's
	 * literal covers a log left behind after `WP_DEBUG_LOG` was turned off;
	 * this rule covers a custom path the literal would miss. Both are kept.
	 *
	 * @return list<string>
	 */
	private static function default_rules(): array {
		// `plans/phase_112.md` `112.1` and `112.5`: the folders backups and
		// restores stage in, never captured and never replaced by a restore.
		require_once __DIR__ . '/class-brawnbase-scratch-directory.php';

		$rules = Brawnbase_Scratch_Directory::exclusion_rules();

		if ( defined( 'WP_DEBUG_LOG' ) && true === WP_DEBUG_LOG ) {
			$rules[] = 'wp-content/debug.log';
		} elseif ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) {
			$relative = str_starts_with( WP_DEBUG_LOG, WP_CONTENT_DIR ) ? 'wp-content' . substr( WP_DEBUG_LOG, strlen( WP_CONTENT_DIR ) ) : null;

			if ( null !== $relative ) {
				$rules[] = $relative;
			}
		}

		/**
		 * Filters the built-in, always-applied exclusion rules the full-site
		 * archiver merges with the site owner's own `brawnbase_exclusion_rules`
		 * — an escape hatch for a host/integrator that knows a path this class
		 * cannot derive on its own.
		 *
		 * @param list<string> $rules Same glob syntax as `brawnbase_exclusion_rules`.
		 */
		return apply_filters( 'brawnbase_archive_default_exclusion_rules', $rules );
	}
}
