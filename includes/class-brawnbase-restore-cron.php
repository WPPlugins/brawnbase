<?php
/**
 * WP-Cron scheduling for the full-site restore/host-migration orchestrator.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sibling to {@see Brawnbase_Archive_Cron}, same registration shape. A
 * SEPARATE schedule from the archiver's own, deliberately — the two run
 * unconditionally on every tick regardless of what the other is doing
 * (`Brawnbase_Restore_Orchestrator::run_tick()` itself is a cheap no-op the
 * moment no restore is in progress, exactly like the archiver's own
 * early-return when nothing is enabled and no local state exists), and
 * keeping them on distinct hooks/schedules is what lets either be
 * individually filtered (`brawnbase_restore_cron_interval`) without touching
 * the other.
 */
final class Brawnbase_Restore_Cron {

	public const HOOK = 'brawnbase_restore_tick';

	private const SCHEDULE_SLUG = 'brawnbase_restore_interval';

	/**
	 * Registers the custom interval and schedules the recurring event if it
	 * isn't already scheduled — idempotent, safe to call on every activation.
	 */
	public static function schedule(): void {
		// Also the only registration on the activation request, where
		// `Brawnbase_Plugin::boot()` never ran: WordPress includes the plugin
		// after `plugins_loaded` has fired (CronSchedulesTest). On every other
		// request `boot()` registers the same interval; `add_filter()` keeps both
		// harmless, since this callback only adds this one slug.
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the interval is filterable (interval_seconds()); the sniff cannot resolve it statically through the filter callback, matching Brawnbase_Archive_Cron's own identical suppression.

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), self::SCHEDULE_SLUG, self::HOOK );
		}
	}

	/**
	 * Clears the scheduled event — mirrors {@see Brawnbase_Archive_Cron::unschedule()}.
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::HOOK );

		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
		}
	}

	/**
	 * The `HOOK` callback — lazily requires every class the restore
	 * orchestrator needs, matching {@see Brawnbase_Archive_Cron::run()}'s own
	 * "none of this loads on an ordinary page view" reasoning.
	 */
	public static function run(): void {
		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cloud-client.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-downloader.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-serialized-value-rewriter.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-database-dumper.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-database-importer.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-unpacker.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-window.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-site-identity.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-orchestrator.php';

		Brawnbase_Restore_Orchestrator::run_tick();
	}

	/**
	 * Adds this plugin's custom restore interval to WP's own `cron_schedules` filter.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules The schedules registered so far.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function register_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE_SLUG ] = array(
			'interval' => self::interval_seconds(),
			'display'  => __( 'Every 5 Minutes (Brawnbase full-site restore)', 'brawnbase' ),
		);

		return $schedules;
	}

	/**
	 * Filterable interval, in seconds. Default: 5 minutes — matching the
	 * archiver's own default, for the identical "WP-Cron only fires on
	 * traffic, so a multi-hour transfer needs frequent chances to tick"
	 * reasoning.
	 */
	private static function interval_seconds(): int {
		/**
		 * Filters how often the full-site restore WP-Cron tick fires, in seconds.
		 *
		 * @param int $seconds Default 300 (5 minutes).
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'brawnbase_restore_cron_interval', 5 * MINUTE_IN_SECONDS ) );
	}
}
