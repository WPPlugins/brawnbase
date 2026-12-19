<?php
/**
 * Updates one vulnerable plugin with WordPress's own updater, once the backup
 * its administrator's click started has landed, and puts the old version back
 * when the site stops loading.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_105.md` `105.9cm` decision D3, run by the administrator's open
 * Security tab (`admin.js`, `data-brawnbase-plugin-update`), never by the
 * cloud ({@see Brawnbase_Plugin_Update}).
 *
 * Every step is core's, in the order core's own in-page update takes it
 * (`wp_ajax_update_plugin()`): `wp_update_plugins()`, then
 * `Plugin_Upgrader::bulk_upgrade()` with `WP_Ajax_Upgrader_Skin`, which keeps
 * an active plugin active under maintenance mode, refuses a version this
 * site's WordPress or PHP cannot run, and moves the old folder to
 * `upgrade-temp-backup/` until the request's shutdown. Then, for an active
 * plugin only (core's auto-updater checks no other), the check core's plugin
 * editor makes after a PHP change (`wp_edit_theme_plugin_file()`): a request
 * from the server to wp-admin and the home page carrying a scrape key, which
 * core's `wp_start_scraping_edited_file_errors()` answers with any fatal error.
 * A fatal error, a 5xx, or a page that no longer answers puts the old folder
 * back with `WP_Upgrader::restore_temp_backup()`, as core's auto-updater does
 * (`WP_Automatic_Updater::update()`), before the shutdown deletes it.
 *
 * Two steps are ours, beyond D3 and so the owner's call (no other session
 * was open to vote on 2026-12-09; the plan's *As built*, item 2): the same
 * check run once BEFORE the update, so a site whose check cannot run
 * (loopback blocked, a page already failing) is never updated unchecked or
 * rolled back for a fault it already had; and a shutdown action that puts the old folder back if the request
 * stops before the check ends, as core restores a failed install on shutdown
 * (`WP_Upgrader::run()`).
 */
final class Brawnbase_Plugin_Update_Run {

	/**
	 * Core's `WP_Upgrader::create_lock()` name held for a whole update, so
	 * two tabs never run two.
	 */
	public const LOCK = 'brawnbase_plugin_update';

	/**
	 * How long a holder of {@see self::LOCK} that died keeps it: past the
	 * longest update, a download and four checks.
	 */
	private const LOCK_SECONDS = 15 * MINUTE_IN_SECONDS;

	/**
	 * How long one check waits for its page: core's auto-updater's
	 * (`WP_Automatic_Updater::has_fatal_error()`).
	 */
	private const CHECK_TIMEOUT_SECONDS = 50;

	/**
	 * How long the scrape key lives: both pages at their longest, and a
	 * minute more.
	 */
	private const CHECK_KEY_SECONDS = 2 * self::CHECK_TIMEOUT_SECONDS + MINUTE_IN_SECONDS;

	/**
	 * The longest error kept with an outcome, the click's and core's
	 * automatic update's ({@see Brawnbase_Plugin_Update_Automatic}) alike.
	 */
	public const ERROR_MAX_LENGTH = 1000;

	/**
	 * The update whose check has not ended, for {@see self::put_back_unchecked()}.
	 *
	 * @var array{upgrader: Plugin_Upgrader, temp_backup: list<array{dir: string, slug: string, src: string}>, plugin_file: string, pending: array<string, mixed>, to_version: string}|null
	 */
	private static ?array $unchecked = null;

	/**
	 * Updates `$plugin_file` if its administrator's click is waiting and its
	 * backup has landed. The caller has checked the nonce, `manage_options`,
	 * `update_plugins` and that this is not a network.
	 *
	 * @param string               $plugin_file The plugin file, relative to the plugins folder.
	 * @param array<string, mixed> $status      The cloud's status payload, read in this request.
	 * @return array{result: 'done'|'waiting'|'busy'|'gone', outcome?: string}
	 */
	public static function run( string $plugin_file, array $status ): array {
		require_once __DIR__ . '/class-brawnbase-plugin-update.php';

		$pending = Brawnbase_Plugin_Update::pending( $plugin_file );

		if ( null === $pending ) {
			return array( 'result' => 'gone' );
		}

		// D2: only the tab of the administrator whose click started it sends
		// the update. One begun and stopped (claimed) is only recorded, from
		// what is on disk, so any administrator's tab may end it
		// (`plans/phase_113.md` `113.6`'s security pass, finding A).
		if ( 0 === $pending['claimed_at'] && get_current_user_id() !== $pending['user_id'] ) {
			return array( 'result' => 'gone' );
		}

		$run = Brawnbase_Plugin_Update::run( $status, $pending['backup_id'] );

		// D2: never before the backup has landed, whole
		// (`Brawnbase_Plugin_Update::run()`). A failed one the page records.
		if ( null === $run || 'landed' !== $run['phase'] ) {
			return array( 'result' => null !== $run && 'running' === $run['phase'] ? 'waiting' : 'gone' );
		}

		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		if ( ! WP_Upgrader::create_lock( self::LOCK, self::LOCK_SECONDS ) ) {
			return array( 'result' => 'busy' );
		}

		try {
			// Another tab may have finished it while this one waited. The
			// claim is read under the state lock, so two runs never both
			// find it unclaimed.
			$pending = Brawnbase_Plugin_Update::claim( $plugin_file );

			if ( null === $pending ) {
				return array( 'result' => 'gone' );
			}

			$outcome = 0 === $pending['claimed_at']
				? self::update( $plugin_file, $pending )
				: self::interrupted( $plugin_file, $pending );

			$recorded = Brawnbase_Plugin_Update::finish( $plugin_file, $pending, $outcome['status'], $outcome['to_version'], $outcome['check'], self::clip( $outcome['error'] ) );

			return array(
				'result'  => $recorded ? 'done' : 'busy',
				'outcome' => $outcome['status'],
			);
		} finally {
			WP_Upgrader::release_lock( self::LOCK );
		}
	}

	/**
	 * What a run that began the update and stopped before it recorded an
	 * outcome left, read from the plugin on disk, as it is never run twice:
	 * the old version still there (`update_failed`), the new one in place
	 * and never checked, as a server that kills the request outright never
	 * runs the shutdown put-back (`updated`, `unchecked`), or no plugin at
	 * all (`not_put_back`, which offers the backup's restore first).
	 *
	 * @param string               $plugin_file The plugin file.
	 * @param array<string, mixed> $pending     Its pending entry.
	 * @return array{status: string, to_version: string, check: string, error: string}
	 */
	public static function interrupted( string $plugin_file, array $pending ): array {
		wp_clean_plugins_cache( false );

		$installed = (string) ( get_plugins()[ $plugin_file ]['Version'] ?? '' );

		if ( '' === $installed ) {
			return array(
				'status'     => 'not_put_back',
				'to_version' => (string) $pending['target_version'],
				'check'      => 'interrupted',
				'error'      => __( 'The update stopped partway, and the plugin is no longer installed.', 'brawnbase' ),
			);
		}

		if ( (string) $pending['from_version'] !== $installed ) {
			return array(
				'status'     => 'updated',
				'to_version' => $installed,
				'check'      => 'unchecked',
				'error'      => '',
			);
		}

		return array(
			'status'     => 'update_failed',
			'to_version' => (string) $pending['target_version'],
			'check'      => 'interrupted',
			'error'      => '',
		);
	}

	/**
	 * The update itself.
	 *
	 * @param string               $plugin_file The plugin file.
	 * @param array<string, mixed> $pending     Its pending entry.
	 * @return array{status: string, to_version: string, check: string, error: string}
	 */
	private static function update( string $plugin_file, array $pending ): array {
		$not_updated = static fn ( string $error, string $check = '' ): array => array(
			'status'     => 'update_failed',
			'to_version' => (string) $pending['target_version'],
			'check'      => $check,
			'error'      => $error,
		);

		// Core's in-page update asks WordPress.org first.
		wp_update_plugins();

		$entry = Brawnbase_Plugin_Update::update_entry( $plugin_file );

		if ( 'vendor' === $entry['source'] ) {
			return $not_updated( __( 'This plugin’s update no longer comes from WordPress.org.', 'brawnbase' ) );
		}

		if ( 'wporg' !== $entry['source'] || null === $entry['new_version'] ) {
			return $not_updated( __( 'WordPress.org no longer offers an update for this plugin.', 'brawnbase' ) );
		}

		// The administrator clicked to update to the version the row named.
		if ( $entry['new_version'] !== $pending['target_version'] ) {
			return $not_updated(
				/* translators: 1: the version WordPress.org offers now, 2: the version the update was started for. */
				sprintf( __( 'WordPress.org now offers %1$s, not %2$s.', 'brawnbase' ), $entry['new_version'], $pending['target_version'] ),
				'target_changed'
			);
		}

		$was_active = is_plugin_active( $plugin_file );

		if ( $was_active ) {
			$before = self::check_site();

			if ( null !== $before ) {
				return $not_updated( $before['error'], 'before_' . $before['check'] );
			}
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( array( $plugin_file ) );
		$error    = self::upgrade_error( $skin, $upgrader, $result, $plugin_file );

		if ( null !== $error ) {
			return $not_updated( $error );
		}

		$to_version = self::installed_version( is_array( $result ) && is_array( $result[ $plugin_file ] ?? null ) ? $result[ $plugin_file ] : array() );
		$to_version = '' !== $to_version ? $to_version : $entry['new_version'];

		if ( ! $was_active ) {
			return array(
				'status'     => 'updated',
				'to_version' => $to_version,
				'check'      => 'inactive',
				'error'      => '',
			);
		}

		$temp_backup = array(
			array(
				'dir'  => 'plugins',
				'slug' => dirname( $plugin_file ),
				'src'  => WP_PLUGIN_DIR,
			),
		);

		// Before core's own shutdown deletes the old folder (priority 100).
		self::$unchecked = array(
			'upgrader'    => $upgrader,
			'temp_backup' => $temp_backup,
			'plugin_file' => $plugin_file,
			'pending'     => $pending,
			'to_version'  => $to_version,
		);
		add_action( 'shutdown', array( __CLASS__, 'put_back_unchecked' ), 10, 0 );

		$after           = self::check_site();
		self::$unchecked = null;

		if ( null === $after ) {
			return array(
				'status'     => 'updated',
				'to_version' => $to_version,
				'check'      => 'checked',
				'error'      => '',
			);
		}

		$restored = $upgrader->restore_temp_backup( $temp_backup );
		wp_clean_plugins_cache();

		if ( is_wp_error( $restored ) ) {
			return array(
				'status'     => 'not_put_back',
				'to_version' => $to_version,
				'check'      => $after['check'],
				'error'      => $after['error'] . "\n" . $restored->get_error_message(),
			);
		}

		return array(
			'status'     => 'put_back',
			'to_version' => $to_version,
			'check'      => $after['check'],
			'error'      => $after['error'],
		);
	}

	/**
	 * `shutdown` action, while an update's check has not ended: the request
	 * stopped (a time limit, a fatal error in this request) before it could
	 * judge the new version, so the old one goes back.
	 */
	public static function put_back_unchecked(): void {
		if ( null === self::$unchecked ) {
			return;
		}

		$unchecked       = self::$unchecked;
		self::$unchecked = null;
		$restored        = $unchecked['upgrader']->restore_temp_backup( $unchecked['temp_backup'] );
		$error           = __( 'The check of the home page and wp-admin did not finish before this server stopped the request.', 'brawnbase' );

		wp_clean_plugins_cache();
		Brawnbase_Plugin_Update::finish(
			$unchecked['plugin_file'],
			$unchecked['pending'],
			is_wp_error( $restored ) ? 'not_put_back' : 'put_back',
			$unchecked['to_version'],
			'unfinished',
			self::clip( is_wp_error( $restored ) ? $error . "\n" . $restored->get_error_message() : $error )
		);
		WP_Upgrader::release_lock( self::LOCK );
	}

	/**
	 * Why `bulk_upgrade()` updated nothing, read as core's in-page update
	 * reads it (`wp_ajax_update_plugin()`), or null when it updated.
	 *
	 * @param WP_Ajax_Upgrader_Skin $skin        The skin it ran with.
	 * @param Plugin_Upgrader       $upgrader    The upgrader.
	 * @param mixed                 $result      What it returned.
	 * @param string                $plugin_file The plugin file.
	 */
	private static function upgrade_error( WP_Ajax_Upgrader_Skin $skin, Plugin_Upgrader $upgrader, $result, string $plugin_file ): ?string {
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result->get_error_message();
		}

		if ( $skin->get_errors()->has_errors() ) {
			return (string) $skin->get_error_messages();
		}

		if ( false === $result ) {
			global $wp_filesystem;

			if ( $wp_filesystem instanceof WP_Filesystem_Base && $wp_filesystem->errors->has_errors() ) {
				return $wp_filesystem->errors->get_error_message();
			}

			return __( 'WordPress needs FTP or SSH details to write to the plugins folder on this server, and only the Plugins screen asks for them.', 'brawnbase' );
		}

		if ( is_array( $result ) && true === ( $result[ $plugin_file ] ?? null ) ) {
			return (string) ( $upgrader->strings['up_to_date'] ?? __( 'The plugin is already at the latest version.', 'brawnbase' ) );
		}

		if ( is_array( $result ) && is_array( $result[ $plugin_file ] ?? null ) ) {
			return null;
		}

		return __( 'The plugin update failed.', 'brawnbase' );
	}

	/**
	 * The version the update installed, read from its folder as core's
	 * in-page update reads it, or empty.
	 *
	 * @param array<string, mixed> $installed `bulk_upgrade()`'s answer for the plugin.
	 */
	private static function installed_version( array $installed ): string {
		$folder = is_string( $installed['destination_name'] ?? null ) ? $installed['destination_name'] : '';

		if ( '' === $folder ) {
			return '';
		}

		$plugins = get_plugins( '/' . $folder );
		$plugin  = reset( $plugins );

		return is_array( $plugin ) ? (string) ( $plugin['Version'] ?? '' ) : '';
	}

	/**
	 * Loads wp-admin, then the home page, from the server, as core's plugin
	 * editor does after a PHP change, and answers the first failure, or null
	 * when both loaded with core's check reporting no fatal error.
	 *
	 * @return array{check: string, error: string}|null `check` is `admin_` or `home_` and `fatal`, `http` or `unreachable`.
	 */
	private static function check_site(): ?array {
		$key       = md5( wp_generate_password( 32, false ) );
		$nonce     = (string) wp_rand();
		$transient = 'scrape_key_' . $key;
		$args      = array(
			'cookies' => self::request_cookies(),
			'headers' => self::check_headers(),
			'timeout' => self::CHECK_TIMEOUT_SECONDS,
		);

		set_transient( $transient, $nonce, self::CHECK_KEY_SECONDS );

		// As core's editor: an open session would hold the request back.
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		$failure = null;

		foreach ( array(
			'admin' => admin_url(),
			'home'  => home_url( '/' ),
		) as $page => $url ) {
			$url = add_query_arg(
				array(
					'wp_scrape_key'   => $key,
					'wp_scrape_nonce' => $nonce,
				),
				$url
			);

			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			$args['sslverify'] = apply_filters( 'https_local_ssl_verify', false, $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as core's wp_edit_theme_plugin_file() applies it.

			$failure = self::page_failure( $page, wp_remote_get( $url, $args ), $key );

			if ( null !== $failure ) {
				break;
			}
		}

		delete_transient( $transient );

		return $failure;
	}

	/**
	 * What one page's answer says, read as core reads a scrape
	 * (`WP_Automatic_Updater::has_fatal_error()`), or null when it loaded.
	 *
	 * @param string                        $page     `admin` or `home`.
	 * @param array<string, mixed>|WP_Error $response `wp_remote_get()`'s answer.
	 * @param string                        $key      The scrape key.
	 * @return array{check: string, error: string}|null
	 */
	private static function page_failure( string $page, $response, string $key ): ?array {
		if ( is_wp_error( $response ) ) {
			return array(
				'check' => $page . '_unreachable',
				'error' => $response->get_error_message(),
			);
		}

		$body     = wp_remote_retrieve_body( $response );
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$start    = "###### wp_scraping_result_start:$key ######";
		$end      = "###### wp_scraping_result_end:$key ######";
		$position = strpos( $body, $start );
		$result   = null;

		if ( false !== $position ) {
			$output = substr( $body, $position + strlen( $start ) );
			$output = substr( $output, 0, (int) strpos( $output, $end ) );
			$result = json_decode( trim( $output ), true );
		}

		if ( is_array( $result ) && isset( $result['type'] ) ) {
			// Core 7.2's wording; only the message's first line, as the rest
			// of an uncaught exception's is a stack trace with argument values.
			return array(
				'check' => $page . '_fatal',
				'error' => sprintf(
					'PHP Fatal error: %s in %s on line %d',
					explode( "\n", is_string( $result['message'] ?? null ) ? $result['message'] : '', 2 )[0],
					is_string( $result['file'] ?? null ) ? $result['file'] : 'unknown',
					is_numeric( $result['line'] ?? null ) ? (int) $result['line'] : 0
				),
			);
		}

		if ( $code >= 500 ) {
			return array(
				'check' => $page . '_http',
				/* translators: %d: the HTTP status code, e.g. 500. */
				'error' => sprintf( __( 'The page answered with HTTP status %d.', 'brawnbase' ), $code ),
			);
		}

		// Core's check answers `true` on every page WordPress finished; a
		// page without it never ran WordPress to the end.
		if ( true !== $result ) {
			return array(
				'check' => $page . '_unreachable',
				/* translators: %d: the HTTP status code, e.g. 200. */
				'error' => sprintf( __( 'The page answered with HTTP status %d but without WordPress’s error check, so it could not be checked.', 'brawnbase' ), $code ),
			);
		}

		return null;
	}

	/**
	 * The request's cookies, passed on to the site's own pages as core's
	 * loopbacks pass them: `wp_edit_theme_plugin_file()` and
	 * `WP_Automatic_Updater::has_fatal_error()` both send
	 * `wp_unslash( $_COOKIE )`. Besides the administrator's sign-in, a host
	 * that challenges browsers sets its own cookie once this browser passes,
	 * and a request without it gets the host's challenge page instead of
	 * WordPress (a live run on brawnbase.site, 2026-12-15: its `hc_js_gate`).
	 *
	 * Each value is sent byte for byte as core sends it: as PHP decoded it
	 * from the browser's `Cookie` header (`%xx` decoded, `+` kept). Where
	 * that differs from the bytes the host set (a `%3B` sent back as `;`),
	 * core's loopback differs alike. `sanitize_text_field()`, used until
	 * `plans/phase_112.md` `112.15`, also collapsed spaces, trimmed, and
	 * dropped what reads as `%xx` after decoding, so a challenge cookie
	 * holding any of them failed the check. Validated rather than sanitized (Handbook, *Validating Data*: *"Test to
	 * see if the data is of the correct format. Only accept it if it is."*):
	 * a value that is not a string, or a name or value holding a control
	 * character, is left out. That is the one intended difference from core,
	 * whose loopbacks would pass a carriage return or line feed into the
	 * request's `Cookie` header (`WpOrg\Requests\Cookie::format_for_header()`
	 * writes `name=value` as given).
	 *
	 * @return array<string, string>
	 */
	private static function request_cookies(): array {
		$cookies = array();

		foreach ( array_map( array( self::class, 'cookie_value' ), wp_unslash( $_COOKIE ) ) as $name => $value ) {
			if ( null !== $value && ! self::has_control_character( (string) $name ) ) {
				$cookies[ (string) $name ] = $value;
			}
		}

		return $cookies;
	}

	/**
	 * One cookie's value as the browser's request holds it, or null when it
	 * is not a string or holds a control character.
	 *
	 * @param mixed $value The cookie's value.
	 */
	private static function cookie_value( $value ): ?string {
		return is_string( $value ) && ! self::has_control_character( $value ) ? $value : null;
	}

	/**
	 * Whether `$text` holds a control character (C0 or DEL), which a header
	 * line must not carry.
	 *
	 * @param string $text A cookie's name or value.
	 */
	private static function has_control_character( string $text ): bool {
		return 1 === preg_match( '/[\x00-\x1F\x7F]/', $text );
	}

	/**
	 * The checks' headers, as core's: never a cached page. Core also passes
	 * on the request's HTTP Basic auth; its `base64_encode()` is a pattern
	 * WordPress.org's reviewers flag, so a site behind Basic auth fails the
	 * check before the update instead, and is never updated unchecked.
	 *
	 * @return array<string, string>
	 */
	private static function check_headers(): array {
		return array( 'Cache-Control' => 'no-cache' );
	}

	/**
	 * An error kept to {@see self::ERROR_MAX_LENGTH} characters.
	 *
	 * @param string $error The error.
	 */
	private static function clip( string $error ): string {
		return mb_substr( $error, 0, self::ERROR_MAX_LENGTH );
	}
}
