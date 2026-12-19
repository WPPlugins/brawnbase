<?php
/**
 * WP-Cron scheduling for the full-site archiver.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A dedicated schedule, separate from {@see Brawnbase_Cron}'s weekly
 * credential-rotation sweep — that class's own docblock is explicit that it
 * "never touches the actual backup schedule." This one drives
 * {@see Brawnbase_Archive_Orchestrator::run_tick()} on every tick,
 * unconditionally: the tick checks in when the cloud's interval or a changed
 * capture preference says so (`plans/phase_105.md` `105.9ci`), whether or not
 * the site owner currently has anything enabled to capture, so the cloud
 * always holds the current preference (a site that just DISABLED every
 * component must stop a future run waiting `run_await_capture_seconds` for
 * nothing, exactly as much as a site that enabled one must start being
 * waited for). A tick with no check-in due makes no call.
 *
 * A frequent interval matters here in a way it does not for weekly
 * credential rotation: WP-Cron only fires on TRAFFIC (`docs/adr/0037`'s
 * stated constraint), and a multi-hour full-site capture needs many ticks to
 * complete — the shorter the registered interval, the sooner any given
 * pageview's WP-Cron check is due to actually run one.
 */
final class Brawnbase_Archive_Cron {

	public const HOOK = 'brawnbase_archive_capture_tick';

	private const SCHEDULE_SLUG = 'brawnbase_archive_interval';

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
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- the interval is filterable (interval_seconds()); the sniff cannot resolve it statically through the filter callback, matching Brawnbase_Cron::schedule()'s own identical suppression.

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), self::SCHEDULE_SLUG, self::HOOK );
		}
	}

	/**
	 * Clears the scheduled event — mirrors {@see Brawnbase_Cron::unschedule()}.
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::HOOK );

		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
		}
	}

	/**
	 * The `HOOK` callback. `add_action()` only ever stores this callable
	 * STRING reference (`Brawnbase_Plugin::boot()`'s own comment on the
	 * identical `CRON_HOOK` pattern), so every class the archiver actually
	 * needs — including `Brawnbase_Cloud_Client` and `Brawnbase_Settings_Page`,
	 * which `boot()` otherwise only requires inside its `is_admin()` block,
	 * since a genuine `wp-cron.php` request is never an admin request — is
	 * required HERE, lazily, so none of it loads on an ordinary page view.
	 */
	public static function run(): void {
		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cloud-client.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-page.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-sync.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-exclusions.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-component-resolver.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-manifest-diff.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-baseline.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-zip-append-writer.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-walker.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-database-dumper.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-uploader.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-window.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-check-in.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-orchestrator.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-signed-request-verifier.php';

		// Every signed cloud→site request leaves one `wp_options` claim row
		// that is useless once its token expires (minutes). The weekly
		// rotation cron alone let a week of them pile up, and a backup makes
		// one per post: 80 for a 54-post site, measured in `plans/phase_87.md`
		// `87.2`. One indexed DELETE every tick keeps them to minutes' worth.
		Brawnbase_Signed_Request_Verifier::prune_expired_nonce_claims();

		// `plans/phase_94.md` `94.1`: a network captures nothing. The whole
		// tick, not only the capture: it also checks in (taking settings) and
		// reports the inventory, each of which treats the network's shared
		// files as one site's. A capture already under way
		// when the guard began to apply is ended, never left to fill the disk.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-multisite-guard.php';

		if ( Brawnbase_Multisite_Guard::applies() ) {
			Brawnbase_Archive_Orchestrator::discard_run_in_progress();

			return;
		}

		Brawnbase_Archive_Orchestrator::run_tick();

		// The Asset Library's usage reports WP-Cron lost: each event it runs, it
		// writes back the whole list it read, without one another request added
		// since (`wp_unschedule_event()`), so a post saved meanwhile kept its
		// mark and no report (`plans/phase_112.md` `112.7g`). One pass id an
		// hour, so a post still waiting is read again each hour, not each tick.
		Brawnbase_Plugin::run_dam_usage_resync( 'tick-' . gmdate( 'YmdH' ) );
	}

	/**
	 * Adds this plugin's custom archiver interval to WP's own `cron_schedules` filter.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules The schedules registered so far.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function register_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE_SLUG ] = array(
			'interval' => self::interval_seconds(),
			'display'  => __( 'Every 5 Minutes (Brawnbase full-site archiver)', 'brawnbase' ),
		);

		return $schedules;
	}

	/**
	 * Filterable interval, in seconds. Default: 5 minutes.
	 */
	private static function interval_seconds(): int {
		/**
		 * Filters how often the full-site archiver's WP-Cron tick fires, in
		 * seconds.
		 *
		 * @param int $seconds Default 300 (5 minutes).
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'brawnbase_archive_cron_interval', 5 * MINUTE_IN_SECONDS ) );
	}
}
