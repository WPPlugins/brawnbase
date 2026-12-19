<?php
/**
 * Resolves a `wp-content`-relative path to the component (plugin slug, theme
 * slug, `mu-plugins`, `uploads`, or a catch-all) and version that own it.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `docs/adr/0022`'s own consequence: "`12.5`'s archive manifest must carry
 * component name, version and per-file hash… design for it in `12.5`; do not
 * build the scanner there." This is that shaping, applied per file the
 * walker visits — Phase 13's inventory then reads the finished manifest
 * rather than re-walking the filesystem itself.
 *
 * Plugin/theme headers are read via `get_plugins()`/`get_mu_plugins()`/
 * `wp_get_theme()` — the same core functions the Plugins/Themes admin
 * screens use — rather than hand-parsing files, so version reporting stays
 * correct across every WP core header-format quirk without this class
 * needing to know any of them.
 */
final class Brawnbase_Archive_Component_Resolver {

	/**
	 * `get_plugins()` results, keyed by their own `plugin_basename` shape
	 * (`folder/file.php` or `file.php`) — loaded once per process and reused
	 * across every file the walker resolves in the same tick, since a fresh
	 * `get_plugins()` call re-parses every plugin file's header comment.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static ?array $plugin_headers = null;

	/**
	 * `get_mu_plugins()` results — see {@see self::$plugin_headers}'s own
	 * docblock; the same per-process caching reasoning applies.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static ?array $mu_plugin_headers = null;

	/**
	 * Resolved theme versions, keyed by stylesheet slug — populated lazily,
	 * one `wp_get_theme()` call per distinct theme rather than per file
	 * (`/code-review high` finding, session `12.5b`: unlike the plugin/
	 * mu-plugin paths above, this one previously called `wp_get_theme()`
	 * fresh for every single file inside a theme directory).
	 *
	 * @var array<string, string>
	 */
	private static array $theme_versions = array();

	/**
	 * Resolves `$relative_path` (relative to `wp-content`, forward-slashed,
	 * e.g. `plugins/akismet/akismet.php`) to a `[component, version]` pair.
	 * `version` is `''` when none applies (uploads, an unrecognised
	 * top-level directory, or a component WP has no header for).
	 *
	 * @param string $relative_path A file's path, relative to `wp-content`.
	 * @return array{0: string, 1: string}
	 */
	public static function resolve( string $relative_path ): array {
		$segments = explode( '/', $relative_path );
		$top      = $segments[0];

		if ( 'plugins' === $top ) {
			return self::resolve_plugin( $segments );
		}

		if ( 'themes' === $top ) {
			return self::resolve_theme( $segments );
		}

		if ( 'mu-plugins' === $top ) {
			return self::resolve_mu_plugin( $segments );
		}

		if ( 'uploads' === $top ) {
			return array( 'uploads', '' );
		}

		return array( '' === $top ? 'other' : $top, '' );
	}

	/**
	 * Resolves a path already known to start with `plugins/`.
	 *
	 * @param array<int, string> $segments `explode( '/', $relative_path )`.
	 * @return array{0: string, 1: string}
	 */
	private static function resolve_plugin( array $segments ): array {
		if ( count( $segments ) < 2 ) {
			// The literal `plugins` directory entry itself, never a real file.
			return array( 'plugins', '' );
		}

		$headers = self::plugin_headers();

		// A subdirectory plugin (`plugins/akismet/...`) is identified by its
		// folder name; a single-file plugin lives directly in `plugins/` and
		// is identified by its own filename.
		$is_single_file = count( $segments ) === 2 && str_ends_with( $segments[1], '.php' );
		$slug           = $segments[1];

		foreach ( $headers as $basename => $header ) {
			$plugin_top = explode( '/', $basename )[0];

			if ( $plugin_top === $slug ) {
				return array( $is_single_file ? self::strip_php_extension( $slug ) : $slug, $header['Version'] );
			}
		}

		return array( $is_single_file ? self::strip_php_extension( $slug ) : $slug, '' );
	}

	/**
	 * Resolves a path already known to start with `themes/`.
	 *
	 * @param array<int, string> $segments `explode( '/', $relative_path )`.
	 * @return array{0: string, 1: string}
	 */
	private static function resolve_theme( array $segments ): array {
		if ( count( $segments ) < 2 ) {
			return array( 'themes', '' );
		}

		$stylesheet = $segments[1];

		return array( $stylesheet, self::theme_version( $stylesheet ) );
	}

	/**
	 * Lazily resolves and caches one theme's version, per stylesheet slug.
	 *
	 * @param string $stylesheet The theme's directory name.
	 */
	private static function theme_version( string $stylesheet ): string {
		if ( ! isset( self::$theme_versions[ $stylesheet ] ) ) {
			// Core loads `wp-includes/theme.php` on every request
			// (`wp-settings.php`), so it is never loaded here: round 2 flagged
			// a core file loaded again where WordPress already had
			// (`plans/phase_112.md` `112.6d`).
			$theme = wp_get_theme( $stylesheet );

			self::$theme_versions[ $stylesheet ] = $theme->exists() ? (string) $theme->get( 'Version' ) : '';
		}

		return self::$theme_versions[ $stylesheet ];
	}

	/**
	 * Resolves a path already known to start with `mu-plugins/`.
	 *
	 * @param array<int, string> $segments `explode( '/', $relative_path )`.
	 * @return array{0: string, 1: string}
	 */
	private static function resolve_mu_plugin( array $segments ): array {
		if ( count( $segments ) < 2 ) {
			return array( 'mu-plugins', '' );
		}

		// `get_mu_plugins()` only reports headers for `.php` files directly
		// inside `mu-plugins/` — a subdirectory `mu-plugins/foo/bar.php` has
		// no core-recognised header at all, so it is grouped by its top-level
		// directory name with no version, same as `resolve_plugin()` falls
		// back to for an unrecognised slug.
		if ( count( $segments ) === 2 && str_ends_with( $segments[1], '.php' ) ) {
			$headers = self::mu_plugin_headers();
			$version = $headers[ $segments[1] ]['Version'] ?? '';

			return array( self::strip_php_extension( $segments[1] ), $version );
		}

		return array( $segments[1], '' );
	}

	/**
	 * Strips a trailing `.php` extension, for a single-file plugin/mu-plugin's
	 * own filename used as its component name.
	 *
	 * @param string $filename A file's basename.
	 */
	private static function strip_php_extension( string $filename ): string {
		return str_ends_with( $filename, '.php' ) ? substr( $filename, 0, -4 ) : $filename;
	}

	/**
	 * Lazily loads and caches `get_plugins()`'s own result for this process.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function plugin_headers(): array {
		if ( null === self::$plugin_headers ) {
			self::$plugin_headers = get_plugins();
		}

		return self::$plugin_headers;
	}

	/**
	 * Lazily loads and caches `get_mu_plugins()`'s own result for this process.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function mu_plugin_headers(): array {
		if ( null === self::$mu_plugin_headers ) {
			self::$mu_plugin_headers = get_mu_plugins();
		}

		return self::$mu_plugin_headers;
	}

	/**
	 * Every component this site runs, for the cloud's security scan (Phase 12
	 * session `12.8b`).
	 *
	 * **Lives on THIS class deliberately, rather than in a new one.** The
	 * scanner needs exactly what the archive walker already resolves — plugin,
	 * mu-plugin and theme slugs with their versions — and `12.8b`'s own task
	 * text requires reusing `12.5b`'s walker rather than writing "a second
	 * implementation". A separate class would mean a second set of
	 * `get_plugins()`/`wp_get_theme()` calls that could report a different
	 * version than the archive manifest does for the same file, which is
	 * exactly the divergence that would make a restore-time warning
	 * (`plans/phase_13.md` `13.2`) disagree with the security tab.
	 *
	 * Reuses the same per-process header caches {@see self::resolve()} does, so
	 * calling this during a capture tick costs no extra header parsing at all.
	 *
	 * ## `origin` is reported honestly, never guessed generously
	 *
	 * Only a plugin or theme with an `UpdateURI`-free wp.org-shaped presence can
	 * be keyed by the cloud's vulnerability feed. We cannot prove a plugin is on
	 * wp.org from inside WordPress without a network call, so the test used is
	 * the one signal core itself exposes: a plugin declaring its own
	 * `UpdateURI` is self-updating and therefore NOT wp.org-hosted (core skips
	 * wp.org update checks for exactly those). Everything else is reported as
	 * `wporg` — which the cloud then confirms or refutes by whether the feed
	 * knows the slug.
	 *
	 * Erring toward `wporg` here is the safe direction: a component wrongly
	 * marked `wporg` simply returns no match and is reported as clean-if-known,
	 * whereas wrongly marking a real wp.org plugin `premium` would hide genuine
	 * vulnerabilities behind an "uncovered" label.
	 *
	 * @return array<int, array{type: string, slug: string, name: string|null, version: string|null, origin: string, auto_update?: bool}>
	 */
	public static function inventory(): array {
		$components = array();

		$components[] = array(
			'type'    => 'core',
			'slug'    => 'wordpress',
			'name'    => 'WordPress',
			'version' => get_bloginfo( 'version' ),
			'origin'  => 'wporg',
		);

		foreach ( self::plugin_headers() as $basename => $header ) {
			$slug = explode( '/', $basename )[0];

			$components[] = array(
				'type'        => 'plugin',
				'slug'        => self::strip_php_extension( $slug ),
				'name'        => $header['Name'] ?? null,
				'version'     => $header['Version'] ?? null,
				'origin'      => self::plugin_origin( $header ),
				'auto_update' => self::auto_update( (string) $basename, $header )['on'],
			);
		}

		foreach ( self::mu_plugin_headers() as $file => $header ) {
			$components[] = array(
				'type'        => 'plugin',
				'slug'        => self::strip_php_extension( $file ),
				'name'        => $header['Name'] ?? null,
				'version'     => $header['Version'] ?? null,
				// An mu-plugin is dropped in by hand or by a host; none is
				// distributed through wp.org, so none has a feed to key on.
				'origin'      => 'custom',
				// Core's updater never touches one: `WP_Automatic_Updater::update()`
				// works in `WP_PLUGIN_DIR` only.
				'auto_update' => false,
			);
		}

		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$components[] = array(
				'type'    => 'theme',
				'slug'    => (string) $stylesheet,
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'origin'  => '' === (string) $theme->get( 'UpdateURI' ) ? 'wporg' : 'premium',
			);
		}

		$components[] = array(
			'type'    => 'infrastructure',
			'slug'    => 'php',
			'name'    => 'PHP',
			'version' => PHP_VERSION,
			'origin'  => 'wporg',
		);

		return self::normalize_inventory( $components );
	}

	/**
	 * Whether core's own updater will update a plugin when WordPress.org
	 * offers a new version (`plans/phase_105.md` `105.9cm2`), read as
	 * `WP_Automatic_Updater::should_update()` decides it: never while the
	 * updater `is_disabled()` (file changes off, `AUTOMATIC_UPDATER_DISABLED`
	 * or its filter); otherwise WordPress.org's `autoupdate` flag on the offer
	 * (a forced security release, whatever `plugins_auto_update_enabled`
	 * says) or the administrator's toggle (the `auto_update_plugins` site
	 * option, within `wp_is_auto_update_enabled_for_type()`), unless the
	 * offer carries `disable_autoupdate`; then what a filter forces, asked as
	 * the Plugins screen asks it (`WP_Plugins_List_Table::prepare_items()`,
	 * with `null` and the same item); and never for an offer whose
	 * `requires_php` this PHP does not meet. Read only: nothing here changes
	 * what core decides.
	 *
	 * `forced` is the filter's answer, null when no filter decides: the
	 * Plugins screen then draws the toggle as unavailable, and so does the
	 * Security tab's row.
	 *
	 * @param string               $plugin_file The plugin file.
	 * @param array<string, mixed> $header      Its `get_plugins()` entry.
	 * @return array{on: bool, forced: bool|null}
	 */
	public static function auto_update( string $plugin_file, array $header ): array {
		if ( ! function_exists( 'wp_is_auto_update_enabled_for_type' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		$enabled = (bool) wp_is_auto_update_enabled_for_type( 'plugin' );
		$updates = get_site_transient( 'update_plugins' );
		$offer   = null;

		foreach ( array( 'response', 'no_update' ) as $list ) {
			if ( null === $offer && is_object( $updates ) && isset( $updates->{$list} ) && is_array( $updates->{$list} ) && is_object( $updates->{$list}[ $plugin_file ] ?? null ) ) {
				$offer = (array) $updates->{$list}[ $plugin_file ];
			}
		}

		$offer = $offer ?? array();
		$item  = (object) wp_parse_args(
			array_merge( $offer, $header ),
			array(
				'id'            => $plugin_file,
				'slug'          => '',
				'plugin'        => $plugin_file,
				'new_version'   => '',
				'url'           => '',
				'package'       => '',
				'icons'         => array(),
				'banners'       => array(),
				'banners_rtl'   => array(),
				'tested'        => '',
				'requires_php'  => '',
				'compatibility' => new stdClass(),
			)
		);

		$update = ! empty( $offer['autoupdate'] ) || ( $enabled && in_array( $plugin_file, (array) get_site_option( 'auto_update_plugins', array() ), true ) );

		if ( ! empty( $offer['disable_autoupdate'] ) ) {
			$update = false;
		}

		$forced = wp_is_auto_update_forced_for_item( 'plugin', null, $item );
		$forced = null === $forced ? null : (bool) $forced;

		$requires_php = isset( $offer['requires_php'] ) && is_string( $offer['requires_php'] ) ? $offer['requires_php'] : '';

		// The file that defines the class, loaded the way core loads it.
		if ( ! class_exists( 'WP_Automatic_Updater' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-automatic-updater.php';
		}

		$updater_on = ! ( new WP_Automatic_Updater() )->is_disabled();

		return array(
			'on'     => $updater_on
				&& ( $forced ?? $update )
				&& ( '' === $requires_php || version_compare( PHP_VERSION, $requires_php, '>=' ) ),
			'forced' => $forced,
		);
	}

	/**
	 * A plugin declaring `UpdateURI` handles its own updates, which means core
	 * does NOT check wp.org for it — the closest thing WordPress exposes to
	 * "this is not a wp.org plugin" without a network round trip.
	 *
	 * @param array<string, mixed> $header One `get_plugins()` entry.
	 */
	private static function plugin_origin( array $header ): string {
		$update_uri = isset( $header['UpdateURI'] ) ? (string) $header['UpdateURI'] : '';

		return '' === $update_uri ? 'wporg' : 'premium';
	}

	/**
	 * Drops anything the cloud would reject, so a single odd component never
	 * costs the site its whole report.
	 *
	 * The cloud validates slugs against the wp.org grammar and refuses the
	 * request outright on a violation — correct for it, but it would mean one
	 * unusually-named plugin silently disabled scanning for the entire site.
	 * Filtering here keeps the other ninety-nine components reportable; the
	 * dropped one is simply absent, which the cloud already renders as
	 * uncovered rather than as clean.
	 *
	 * @param array<int, array{type: string, slug: string, name: string|null, version: string|null, origin: string, auto_update?: bool}> $components Raw components.
	 * @return array<int, array{type: string, slug: string, name: string|null, version: string|null, origin: string, auto_update?: bool}>
	 */
	private static function normalize_inventory( array $components ): array {
		$normalized = array();

		foreach ( $components as $component ) {
			$slug = strtolower( trim( $component['slug'] ) );

			if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9-]*$/', $slug ) ) {
				continue;
			}

			$version = null === $component['version'] ? '' : trim( (string) $component['version'] );
			$name    = null === $component['name'] ? '' : trim( (string) $component['name'] );

			$row = array(
				'type'    => $component['type'],
				'slug'    => $slug,
				'name'    => '' === $name ? null : $name,
				// A blank version must travel as null, not '': the cloud reports
				// a version-less component as UNCOVERED rather than comparing an
				// empty string as if it were a version.
				'version' => '' === $version ? null : $version,
				'origin'  => $component['origin'],
			);

			if ( isset( $component['auto_update'] ) ) {
				$row['auto_update'] = (bool) $component['auto_update'];
			}

			$normalized[] = $row;
		}

		return $normalized;
	}

	/**
	 * Clears the static per-process cache — called once per WP-Cron tick
	 * (`Brawnbase_Archive_Orchestrator::run_tick()`) so a plugin/theme
	 * installed or updated mid-run is picked up on the NEXT tick rather than
	 * carrying a stale version for the remainder of a multi-hour capture.
	 */
	public static function reset_cache(): void {
		self::$plugin_headers    = null;
		self::$mu_plugin_headers = null;
		self::$theme_versions    = array();
	}
}
