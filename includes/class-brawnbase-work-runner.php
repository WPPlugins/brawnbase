<?php
/**
 * Starts a backup's or a restore's work at once, instead of at WP-Cron's next tick.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_105.md` `105.9q`: a backup and a restore no longer wait for
 * WP-Cron. Measured on a shared host, both took about 18 minutes on a
 * near-empty site, almost all of it waiting for five-minute ticks that only a
 * visitor starts. Three things now start a tick, and WP-Cron stays the
 * backstop for all of them:
 *
 * 1. **The click.** Back up now and Restore full site defer their first tick
 *    to the end of their own request. Once the redirect has been printed, the
 *    response is ended (`fastcgi_finish_request()` on PHP-FPM,
 *    `litespeed_finish_request()` on LiteSpeed) and the tick runs, as
 *    UpdraftPlus and WPvivid run a manual backup. Where the server cannot end
 *    a response early, the tick's WP-Cron event is made due now and core's
 *    `spawn_cron()` sends the request that runs it.
 * 2. **The cloud.** While a run is running, Brawnbase sends a signed `POST`
 *    to {@see self::ROUTE} every few seconds (`sitebackup.drive`). The route
 *    answers at once and runs one tick after its response has gone, so
 *    neither loopback requests nor WP-Cron nor visitors decide how fast a
 *    backup moves. The cloud sends the same request once when something this
 *    site acts on changes (`plans/phase_105.md` `105.9ci`), and every such
 *    request owes a check-in to the next tick ({@see Brawnbase_Check_In::owe()}).
 * 3. **WP-Cron**, when neither of the above reaches the site. A tick that
 *    moved its run makes its event due now and spawns WP-Cron for it, so a
 *    site the cloud cannot reach goes on tick after tick, not one tick per
 *    five minutes (`plans/phase_105.md` `105.9dm`; {@see self::continue_soon()}).
 *    A tick the cloud's request runs chains the same way: the plugin never
 *    guesses whether the cloud's next request will come.
 *
 * Every tick takes its orchestrator's lock, so the three never run one at the
 * same time. A drive request that arrives while a chained tick holds the lock
 * has already been answered (202), so the cloud counts it as answered; its
 * own tick is turned away by the lock.
 */
final class Brawnbase_Work_Runner {

	/**
	 * The route the cloud drives a running backup or restore through, under
	 * `brawnbase/v1`. The cloud names it too (`BrawnbasePluginRoutes`).
	 */
	public const ROUTE = '/work/advance';

	/**
	 * Work waiting for the end of this request: each entry is the tick and,
	 * for a server that cannot end a response early, what to do instead.
	 *
	 * @var list<array{0: callable, 1: callable}>
	 */
	private static array $deferred = array();

	/**
	 * Whether a tick in this request asked for WP-Cron to be spawned once its
	 * lock is released ({@see self::spawn_if_pending()}).
	 *
	 * @var bool
	 */
	private static bool $spawn_pending = false;

	/**
	 * After a tick that moved a run, starts the next one soon rather than at
	 * WP-Cron's next five-minute event (`plans/phase_105.md` `105.9dm`,
	 * `docs/adr/0122`'s amendment). The event is made due now, keeping its
	 * schedule, and WP-Cron is spawned for it once the tick has released its
	 * lock ({@see self::spawn_if_pending()}), so the spawned tick is not
	 * turned away by the one that asked for it: by core's `spawn_cron()` from
	 * any web request but `wp-cron.php` itself, where core's call returns at
	 * once (`DOING_CRON`), and by {@see self::spawn_after_cron()} at that
	 * request's end. A command-line tick (WP-CLI, a server's cron) spawns
	 * nothing: whatever runs it runs the next. A site that turned WP-Cron's
	 * spawning off (`DISABLE_WP_CRON`) or replaced it (`ALTERNATE_WP_CRON`)
	 * only has the event made due.
	 *
	 * A backup's tick chains whether WP-Cron, a click or the cloud's request
	 * ran it, as a restore's does: the cloud's drive and the chain take turns
	 * under the tick's lock, and whichever request finds it held is turned
	 * away. The event is one recurring event, moved rather than added, so a
	 * drive's tick and a chained tick leave one event, never two.
	 *
	 * @param string $hook The tick's WP-Cron hook.
	 */
	public static function continue_soon( string $hook ): void {
		self::make_due_now( $hook );

		/**
		 * Filters whether a tick that moved its run spawns WP-Cron for the next
		 * one, after making its event due. The tests return true, since they
		 * run on the command line.
		 *
		 * @param bool $spawns Default false on the command line and where the site set `DISABLE_WP_CRON` or `ALTERNATE_WP_CRON`.
		 */
		$spawns = (bool) apply_filters(
			'brawnbase_chain_spawns_wp_cron',
			'cli' !== PHP_SAPI && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON )
		);

		if ( $spawns ) {
			self::$spawn_pending = true;
		}
	}

	/**
	 * Spawns WP-Cron for the event {@see self::continue_soon()} made due,
	 * called by the tick once it has released its lock. A spawn while the
	 * lock was held could reach the next tick before the release: core
	 * reschedules the event before running it, so that tick, turned away by
	 * the lock, would leave the run waiting the whole interval
	 * (`/code-review high` on `105.9dm`).
	 */
	public static function spawn_if_pending(): void {
		if ( ! self::$spawn_pending ) {
			return;
		}

		self::$spawn_pending = false;

		if ( wp_doing_cron() ) {
			// Once `wp-cron.php` has finished and released core's lock.
			if ( false === has_action( 'shutdown', array( __CLASS__, 'spawn_after_cron' ) ) ) {
				add_action( 'shutdown', array( __CLASS__, 'spawn_after_cron' ), PHP_INT_MAX );
			}

			return;
		}

		spawn_cron();
	}

	/**
	 * Core's `spawn_cron()`, from the end of a `wp-cron.php` request, where
	 * core's own call returns at once because `DOING_CRON` is defined
	 * (`plans/phase_105.md` `105.9dm`, vote 66). Every step is core's, in
	 * core's order, at the plugin's *Requires at least* (6.9) and *Tested up
	 * to* (7.2): the `doing_cron` lock read and judged, nothing when no event
	 * is due, the lock taken, and one non-blocking request to `wp-cron.php`
	 * through core's `cron_request` filter. BackWPup 5.7.9 continues a job
	 * the same way, with a request to its own `wp-cron.php`
	 * (`inc/class-job.php`, `do_restart()`). Tested against core's call on
	 * the same state (`WpCronChainTest`).
	 */
	public static function spawn_after_cron(): void {
		$gmt_time = microtime( true );
		$lock     = (float) get_transient( 'doing_cron' );

		if ( $lock > $gmt_time + 10 * MINUTE_IN_SECONDS ) {
			$lock = 0;
		}

		// Another spawn holds core's lock: it runs the event.
		if ( $lock + WP_CRON_LOCK_TIMEOUT > $gmt_time ) {
			return;
		}

		$crons = wp_get_ready_cron_jobs();

		if ( empty( $crons ) || array_key_first( $crons ) > $gmt_time ) {
			return;
		}

		$doing_wp_cron = sprintf( '%.22F', $gmt_time );
		set_transient( 'doing_cron', $doing_wp_cron );

		$cron_url = add_query_arg( 'doing_wp_cron', $doing_wp_cron, site_url( 'wp-cron.php' ) );

		$request = array(
			'url'  => $cron_url,
			'key'  => $doing_wp_cron,
			'args' => array(
				'timeout'   => 0.01,
				'blocking'  => false,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false, $cron_url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as core's spawn_cron() applies it.
			),
		);

		/** This filter is documented in wp-includes/cron.php */
		$cron_request = apply_filters( 'cron_request', $request, $doing_wp_cron ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as core's spawn_cron() applies it, so a host's change to WP-Cron's request reaches this one too.

		wp_remote_post( $cron_request['url'], $cron_request['args'] );
	}

	/**
	 * Runs `$work` once this request's response has been sent.
	 *
	 * @param callable $work     The tick to run.
	 * @param callable $fallback Where the server cannot end the response early (`mod_php`): what to do instead of running the tick while the browser or the cloud waits. Each caller makes the tick's WP-Cron event due now ({@see self::make_due_now()}), and `spawn_cron()` sends the request that runs it.
	 */
	public static function defer( callable $work, callable $fallback ): void {
		// Checked on the hook, not the list: a hook removed since (the tests restore
		// every hook between tests) is added again.
		if ( false === has_action( 'shutdown', array( __CLASS__, 'run_deferred' ) ) ) {
			// Last, after core's own shutdown work, so nothing it prints is lost.
			add_action( 'shutdown', array( __CLASS__, 'run_deferred' ), PHP_INT_MAX );
		}

		self::$deferred[] = array( $work, $fallback );
	}

	/**
	 * The `shutdown` callback: ends the response, then runs what was deferred.
	 */
	public static function run_deferred(): void {
		$deferred       = self::$deferred;
		self::$deferred = array();

		if ( array() === $deferred ) {
			return;
		}

		$ended = self::end_response();

		ignore_user_abort( true );

		foreach ( $deferred as list( $work, $fallback ) ) {
			if ( ! $ended ) {
				$fallback();
				spawn_cron();

				continue;
			}

			$work();
		}
	}

	/**
	 * Makes a recurring WP-Cron event due now, keeping its schedule
	 * (`105.9q`): the fallback when a click or the cloud's request cannot run
	 * the tick itself. A missing event is left to the plugin, which schedules
	 * its events again on the next admin or WP-Cron request.
	 *
	 * @param string $hook The event's hook.
	 */
	public static function make_due_now( string $hook ): void {
		$event = wp_get_scheduled_event( $hook );

		if ( false === $event || false === $event->schedule ) {
			return;
		}

		$args = array_values( $event->args );

		wp_unschedule_event( $event->timestamp, $hook, $args );
		wp_schedule_event( time(), $event->schedule, $hook, $args );
	}

	/**
	 * Which work is waiting on this site: a full-site restore in progress (or
	 * its window's close still to send), else a backup capture, else none. A restore comes first because a
	 * capture yields to it (`Brawnbase_Restore_Window::capture_must_yield()`).
	 *
	 * @return 'restore'|'backup'|'idle'
	 */
	public static function pending_work(): string {
		// A restore whose window close did not land counts too: only the
		// restore's tick retries the close (`flush_pending_closes()`), and the
		// cloud keeps driving while it sees the window open.
		if ( null !== Brawnbase_Restore_Run_State::get() || array() !== Brawnbase_Restore_Window::pending_closes() ) {
			return 'restore';
		}

		return null !== Brawnbase_Archive_Run_State::get() ? 'backup' : 'idle';
	}

	/**
	 * Ends the response so the browser or the cloud stops waiting.
	 *
	 * @return bool Whether the server ended it; false where it cannot (`mod_php`, the CLI).
	 */
	private static function end_response(): bool {
		/**
		 * Filters whether this request's response has been ended, before the
		 * plugin tries. A host that ends responses its own way returns true;
		 * the tests return a bool so they never flush the test runner's own
		 * output buffers.
		 *
		 * @param bool|null $ended Null to let the plugin end it.
		 */
		$ended = apply_filters( 'brawnbase_end_response', null );

		if ( is_bool( $ended ) ) {
			return $ended;
		}

		if ( ! headers_sent() ) {
			header( 'Connection: close' );
		}

		// Core's bounded loop: a buffer that cannot be removed would spin a
		// `while ( ob_get_level() )` forever.
		wp_ob_end_flush_all();
		flush();

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			return fastcgi_finish_request();
		}

		if ( function_exists( 'litespeed_finish_request' ) ) {
			return (bool) litespeed_finish_request();
		}

		return false;
	}
}
