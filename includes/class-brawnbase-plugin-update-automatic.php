<?php
/**
 * What core's own auto-updater did to a plugin, recorded for the Security
 * tab and the check-in.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_105.md` `105.9cm2`: an administrator turns on core's own
 * auto-update for a plugin (the Plugins screen, or the Security tab's row,
 * which posts core's `toggle-auto-updates`), core's `WP_Automatic_Updater`
 * updates it on its own schedule, and this class only listens. The Plugin
 * Handbook's *Common issues*: *"We also ask that plugins not interfere with
 * the built-in updater as it will cause users to have unexpected results with
 * WordPress 5.5 and up."* So nothing here filters, delays, schedules or
 * starts an update: it observes two actions core fires and records what they
 * say.
 *
 * - `pre_auto_update` (`WP_Automatic_Updater::update()`, after
 *   `should_update()` has said yes): the version installed and whether the
 *   plugin is active, as core reads them a line later.
 * - `automatic_updates_complete` (`WP_Automatic_Updater::run()`): each
 *   plugin's `result`, `true` or a `WP_Error`. Core's own check after the
 *   update (`has_fatal_error()`, a loopback scrape of the home page, for an
 *   active plugin) adds `plugin_update_fatal_error_rollback_successful` when
 *   it put the old version back and `…_rollback_failed` when it could not.
 *
 * A run that dies between the two (a host's time limit) leaves its begun
 * update recorded; once core's own `auto_updater` lock would have lapsed,
 * the plugin on disk says what is left ({@see self::settle()}).
 */
final class Brawnbase_Plugin_Update_Automatic {

	/**
	 * Core's rollback codes, as `WP_Automatic_Updater::update()` adds them.
	 */
	private const PUT_BACK_CODE     = 'plugin_update_fatal_error_rollback_successful';
	private const NOT_PUT_BACK_CODE = 'plugin_update_fatal_error_rollback_failed';

	/**
	 * The check an automatic update's outcome names: core's own scrape looks
	 * for a PHP fatal error on the home page, and calls any failure of it a
	 * fatal error (*"The update for '%s' contained a fatal error"*).
	 */
	private const FAILED_CHECK = 'home_fatal';

	/**
	 * An active plugin core updated and checked: its scrape of the home page
	 * found no fatal error. Core checks no other page.
	 */
	private const PASSED_CHECK = 'home_checked';

	/**
	 * Hooks the two actions. Registered on every request: core runs its
	 * updates from WP-Cron, WP-CLI and wp-admin alike.
	 */
	public static function register(): void {
		add_action( 'pre_auto_update', array( __CLASS__, 'before' ), 10, 2 );
		add_action( 'automatic_updates_complete', array( __CLASS__, 'after' ) );
	}

	/**
	 * `pre_auto_update`: records a plugin's update as begun.
	 *
	 * @param string $type The update's type.
	 * @param mixed  $item Core's update offer.
	 */
	public static function before( $type, $item ): void {
		if ( 'plugin' !== $type || ! is_object( $item ) || ! isset( $item->plugin ) || ! is_string( $item->plugin ) || ! self::connected() ) {
			return;
		}

		require_once __DIR__ . '/class-brawnbase-plugin-update.php';

		$installed = get_plugins();

		Brawnbase_Plugin_Update::automatic_started(
			$item->plugin,
			(string) ( $installed[ $item->plugin ]['Version'] ?? '' ),
			isset( $item->new_version ) && is_scalar( $item->new_version ) ? (string) $item->new_version : '',
			is_plugin_active( $item->plugin )
		);
	}

	/**
	 * `automatic_updates_complete`: records each plugin's outcome, and ends
	 * any begun update an earlier run never reported.
	 *
	 * @param mixed $update_results Core's results, by type.
	 */
	public static function after( $update_results ): void {
		if ( ! self::connected() ) {
			return;
		}

		require_once __DIR__ . '/class-brawnbase-plugin-update.php';
		require_once __DIR__ . '/class-brawnbase-plugin-update-run.php';

		$begun   = Brawnbase_Plugin_Update::automatic_begun();
		$results = array();

		foreach ( is_array( $update_results ) && is_array( $update_results['plugin'] ?? null ) ? $update_results['plugin'] : array() as $upgrade ) {
			if ( ! is_object( $upgrade ) || ! isset( $upgrade->item ) || ! is_object( $upgrade->item ) || ! isset( $upgrade->item->plugin ) || ! is_string( $upgrade->item->plugin ) ) {
				continue;
			}

			$plugin_file = $upgrade->item->plugin;
			$entry       = $begun[ $plugin_file ] ?? null;

			// Core sets `current_version` from the plugin's header just after
			// `pre_auto_update` (`false` for a header with no Version); it is
			// the fallback for a run begun before this plugin was active, or
			// one whose begun entry the state lock kept out.
			$from_version = null !== $entry && '' !== $entry['from_version'] ? $entry['from_version'] : ( isset( $upgrade->item->current_version ) && is_string( $upgrade->item->current_version ) ? $upgrade->item->current_version : '' );
			$to_version   = isset( $upgrade->item->new_version ) && is_scalar( $upgrade->item->new_version ) ? (string) $upgrade->item->new_version : '';

			// No version to say it was updated from: nothing an advisory can
			// be matched to, and a report the cloud cannot read.
			if ( '' === $from_version ) {
				continue;
			}

			// With no begun entry, whether it is active now: a successful
			// update leaves that as it was.
			$was_active = null !== $entry ? $entry['was_active'] : is_plugin_active( $plugin_file );

			$results[ $plugin_file ] = array_merge(
				self::outcome( $upgrade->result ?? null, $was_active ),
				array(
					'from_version' => $from_version,
					'to_version'   => $to_version,
					// When the update ran, for the backup taken before it.
					'began_at'     => null !== $entry ? $entry['started_at'] : time(),
				)
			);
		}

		Brawnbase_Plugin_Update::automatic_finished( $results + self::interrupted() );
	}

	/**
	 * Ends every begun automatic update whose run never reported it. Called
	 * by the Security tab before it draws the rows, as
	 * {@see Brawnbase_Plugin_Update::settle()} is.
	 */
	public static function settle(): void {
		if ( ! self::connected() ) {
			return;
		}

		require_once __DIR__ . '/class-brawnbase-plugin-update.php';

		Brawnbase_Plugin_Update::automatic_finished( self::interrupted() );
	}

	/**
	 * What each begun update past core's lock left on disk, read as the
	 * one click's run reads an update that stopped
	 * ({@see Brawnbase_Plugin_Update_Run::interrupted()}).
	 *
	 * One with no version to report is null: ended without an outcome.
	 *
	 * @return array<string, array{status: string, from_version: string, to_version: string, check: string, error: string, began_at: int}|null>
	 */
	private static function interrupted(): array {
		$interrupted = Brawnbase_Plugin_Update::automatic_interrupted();

		if ( array() === $interrupted ) {
			return array();
		}

		require_once __DIR__ . '/class-brawnbase-plugin-update-run.php';

		$results = array();

		foreach ( $interrupted as $plugin_file => $begun ) {
			$left = Brawnbase_Plugin_Update_Run::interrupted( $plugin_file, $begun );

			if ( '' === $begun['from_version'] ) {
				$results[ $plugin_file ] = null;
				continue;
			}

			$results[ $plugin_file ] = array(
				'status'       => $left['status'],
				'from_version' => $begun['from_version'],
				'to_version'   => $left['to_version'],
				'check'        => $left['check'],
				'error'        => $left['error'],
				'began_at'     => $begun['started_at'],
			);
		}

		return $results;
	}

	/**
	 * One plugin's outcome from core's result.
	 *
	 * @param mixed $result     `true`, or a `WP_Error`.
	 * @param bool  $was_active Whether the plugin was active, so core checked the home page after.
	 * @return array{status: string, check: string, error: string}
	 */
	private static function outcome( $result, bool $was_active ): array {
		if ( true === $result ) {
			return array(
				'status' => 'updated',
				'check'  => $was_active ? self::PASSED_CHECK : 'inactive',
				'error'  => '',
			);
		}

		$error = is_wp_error( $result ) ? mb_substr( implode( "\n", $result->get_error_messages() ), 0, Brawnbase_Plugin_Update_Run::ERROR_MAX_LENGTH ) : '';
		$codes = is_wp_error( $result ) ? $result->get_error_codes() : array();

		if ( in_array( self::NOT_PUT_BACK_CODE, $codes, true ) ) {
			return array(
				'status' => 'not_put_back',
				'check'  => self::FAILED_CHECK,
				'error'  => $error,
			);
		}

		if ( in_array( self::PUT_BACK_CODE, $codes, true ) ) {
			return array(
				'status' => 'put_back',
				'check'  => self::FAILED_CHECK,
				'error'  => $error,
			);
		}

		return array(
			'status' => 'update_failed',
			'check'  => '',
			'error'  => $error,
		);
	}

	/**
	 * Whether this site is connected: an outcome belongs to the account it
	 * is reported to, and connecting forgets the ones before
	 * ({@see Brawnbase_Plugin_Update::forget()}).
	 */
	private static function connected(): bool {
		return null !== \Brawnbase\Connection\Store::get();
	}
}
