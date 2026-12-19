<?php
/**
 * WP-Cron scheduling for the credential rotation sweep.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers a WP-Cron event that periodically calls
 * {@see Brawnbase_Credential_Rotator::rotate()} — `docs/adr/0010`'s own
 * consequence list names this class of task explicitly ("connection/backup
 * code is admin/cron-only with zero frontend footprint"), and it is the
 * concrete fix for the credential-lifetime gap
 * `Project Issues/preexisting-issues.md` logged on 2026-08-02.
 *
 * Never touches the actual backup schedule — that stays entirely
 * cloud-owned (`DispatchDueSiteBackupsJob`'s hourly sweep, `Phase 4.7`),
 * which pulls FROM the site (`docs/adr/0007`) rather than needing the site
 * to push a "run a backup" request. This cron is connection-maintenance
 * only.
 */
final class Brawnbase_Cron {

	/**
	 * The custom cron schedule interval name this class registers.
	 */
	private const SCHEDULE_SLUG = 'brawnbase_weekly';

	/**
	 * Registers the custom weekly interval (WP core ships hourly/twicedaily/
	 * daily only) and schedules the rotation event if it isn't already
	 * scheduled — idempotent, safe to call on every activation.
	 *
	 * Weekly is a deliberate, conservative default for hygiene-only
	 * rotation (industry-typical API-credential rotation cadence) — NOT
	 * derived from `rotation_grace_seconds` (Phase 2.8's zero-downtime
	 * dual-token window), which this plugin has no way to read and which
	 * rotation safety does not depend on regardless of cadence: the OLD
	 * token stays valid through its own grace window no matter how often
	 * rotation runs. Filterable so a host/owner can tighten or loosen it.
	 */
	public static function schedule(): void {
		// Also the only registration on the activation request, where
		// `Brawnbase_Plugin::boot()` never ran: WordPress includes the plugin
		// after `plugins_loaded` has fired (CronSchedulesTest). On every other
		// request `boot()` registers the same interval; `add_filter()` keeps both
		// harmless, since this callback only adds this one slug.
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the interval is WEEK_IN_SECONDS by default (self::interval_seconds()), far above WP's minimum; the sniff can't resolve it statically through the filterable method call.

		if ( ! wp_next_scheduled( Brawnbase_Plugin::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::interval_slug(), Brawnbase_Plugin::CRON_HOOK );
		}
	}

	/**
	 * Clears the scheduled event on deactivation.
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( Brawnbase_Plugin::CRON_HOOK );

		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, Brawnbase_Plugin::CRON_HOOK );
		}
	}

	/**
	 * Filterable delay before a FAILED rotation attempt is retried, in
	 * seconds. An hour is short enough that a merely-transient failure
	 * (a dropped response, a save that failed once) self-heals
	 * long before the credential's rotation grace window could matter, and
	 * long enough not to hammer the cloud if the failure is persistent.
	 */
	private const RETRY_DELAY_SECONDS = HOUR_IN_SECONDS;

	/**
	 * The cron callback for BOTH the weekly hook and the one-off retry hook
	 * (registered on both in `Brawnbase_Plugin::boot()`) — rotation
	 * behaves identically regardless of which schedule triggered it. On
	 * failure, schedules a fast one-off retry rather than waiting for the
	 * next weekly tick (see `Brawnbase_Plugin::CRON_RETRY_HOOK`'s own
	 * docblock for why the weekly-only cadence was a real gap); on success,
	 * clears any pending retry so a since-recovered connection doesn't keep
	 * re-rotating sooner than the normal weekly cadence. A failure is also
	 * logged when `WP_DEBUG_LOG` is on and sent to the cloud, which shows it
	 * on the site's card and in the bell (`Brawnbase_Rotation_Failure_Report`,
	 * `plans/phase_112.md` `112.1k`). The retry is scheduled first: it is what
	 * keeps the connection alive, so a report that outlasts the request's time
	 * budget must not cost it (`112.1k`'s review, finding 1).
	 */
	public static function run(): void {
		Brawnbase_Signed_Request_Verifier::prune_expired_nonce_claims();

		// `plans/phase_112.md` `112.9` (`docs/adr/0127` d1): a paused copy
		// never rotates the credential it shares with the live site. The cloud
		// refuses it anyway; skipping it here keeps a held call from reading
		// as a failed rotation and retrying hourly.
		if ( Brawnbase_Address_Pause::is_paused() ) {
			return;
		}

		// The credential the rotation is about to present: a failure is
		// reported with it, never with one a reconnect stores meanwhile.
		$state   = Store::get();
		$failure = Brawnbase_Credential_Rotator::rotate();

		if ( null === $failure ) {
			wp_clear_scheduled_hook( Brawnbase_Plugin::CRON_RETRY_HOOK );

			return;
		}

		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			$error = $failure->get_error_message();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG_LOG-gated, the documented WP convention for this.
			error_log( 'Brawnbase: scheduled credential rotation failed: ' . $error );
		}

		if ( ! wp_next_scheduled( Brawnbase_Plugin::CRON_RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAY_SECONDS, Brawnbase_Plugin::CRON_RETRY_HOOK );
		}

		if ( null !== $state ) {
			Brawnbase_Rotation_Failure_Report::send( $failure, $state['token'] );
		}
	}

	/**
	 * Adds this plugin's custom weekly interval to WP's own `cron_schedules` filter.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules The schedules registered so far.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function register_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE_SLUG ] = array(
			'interval' => self::interval_seconds(),
			'display'  => __( 'Once Weekly (Brawnbase credential rotation)', 'brawnbase' ),
		);

		return $schedules;
	}

	/**
	 * Filterable interval, in seconds. Default: 7 days.
	 */
	private static function interval_seconds(): int {
		/**
		 * Filters how often the credential-rotation sweep runs, in seconds.
		 *
		 * @param int $seconds Default 604800 (7 days).
		 */
		return (int) apply_filters( 'brawnbase_credential_rotation_interval', WEEK_IN_SECONDS );
	}

	/**
	 * This plugin's own custom cron-schedule slug.
	 */
	private static function interval_slug(): string {
		return self::SCHEDULE_SLUG;
	}
}
