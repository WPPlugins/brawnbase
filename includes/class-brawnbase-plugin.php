<?php
/**
 * The plugin's own activation/boot lifecycle.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bootstraps the plugin's WP-admin surface, REST routes, and WP-Cron
 * schedule. Everything the connect handshake needs lives in
 * `Brawnbase\Connection\Connection` (the shared library, `docs/adr/0010`) —
 * this class only wires WP hooks to it and to this plugin's own
 * `SiteBackup`-specific surfaces; no handshake/HTTP business logic here (the
 * thin-client rule `wp-plugin-engineer` enforces).
 */
final class Brawnbase_Plugin {

	/**
	 * The WP-Cron hook name for the credential health-check/auto-rotate sweep.
	 *
	 * @see Brawnbase_Cron
	 */
	public const CRON_HOOK = 'brawnbase_credential_rotation';

	/**
	 * A one-off retry hook, scheduled only when a rotation attempt fails.
	 * `4.10`'s original weekly-only schedule had no fast-retry path: a
	 * single transient failure (a dropped response, a save that
	 * failed once) permanently drops the connection until the
	 * NEXT weekly tick — which then also fails, since the old credential
	 * was already revoked cloud-side — silently killing every scheduled
	 * backup for up to a week with only a `WP_DEBUG_LOG`-gated line most
	 * production sites never see (`/code-review high 203` finding).
	 *
	 * @see Brawnbase_Cron
	 */
	public const CRON_RETRY_HOOK = 'brawnbase_credential_rotation_retry';

	/**
	 * The WP-Cron hook `Brawnbase_Dam_Usage_Scanner` schedules a
	 * one-off event on (Phase 4 session `4.10c` part 4) — deferring the
	 * actual outbound call to `Brawnbase_Dam_Cloud_Client::reconcile_usage()`
	 * out of the `save_post`/post-deletion request itself, the same
	 * "admin/cron-only" async posture `docs/adr/0010` already establishes
	 * for credential rotation.
	 *
	 * @see Brawnbase_Dam_Usage_Scanner
	 */
	public const DAM_USAGE_RECONCILE_HOOK = 'brawnbase_dam_usage_reconcile';

	/** Queues again, after an activation, the usage reports a deactivation unscheduled (`Brawnbase_Dam_Usage_Scanner::resync_pending()`). */
	public const DAM_USAGE_RESYNC_HOOK = 'brawnbase_dam_usage_resync';

	/**
	 * Fired on plugin activation. Migrates any state left by the pre-rename
	 * `brawnbase-backup` plugin (`docs/adr/0021`, session `12.0` —
	 * {@see Brawnbase_Legacy_Migrator}), THEN schedules the
	 * credential-rotation cron under this plugin's own current naming
	 * (`docs/adr/0010`'s "connection/backup code is admin/cron-only" —
	 * `Project Issues/preexisting-issues.md`'s 2026-08-02 finding: nothing
	 * forced rotation before a stolen token's lifetime became unbounded, and
	 * this plugin is what closes that).
	 */
	public static function activate(): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-legacy-migrator.php';
		Brawnbase_Legacy_Migrator::migrate();

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cron.php';
		Brawnbase_Cron::schedule();

		// Session `12.5b` — the full-site archiver's own WP-Cron tick,
		// scheduled unconditionally like the rotation sweep above: it must
		// run and report the capture-preference signal even before the site
		// owner has enabled anything to capture (see
		// {@see Brawnbase_Archive_Orchestrator}'s own docblock).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-cron.php';
		Brawnbase_Archive_Cron::schedule();

		// Session `12.6` — the full-site restore/host-migration orchestrator's
		// own tick. Scheduled unconditionally, matching the archiver above:
		// {@see Brawnbase_Restore_Orchestrator::run_tick()} is a cheap no-op
		// the moment no restore is in progress, so there is no "only schedule
		// once a restore is requested" step to skip here.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-cron.php';
		Brawnbase_Restore_Cron::schedule();

		// `deactivate()` clears the Image CDN's events, and turning it on is the
		// only other thing that schedules them.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-delivery.php';
		Brawnbase_Image_Cdn::schedule_after_activation();

		// The usage reports `deactivate()` unscheduled.
		self::schedule_dam_usage_resync();

		// `plans/phase_112.md` `112.9`: a site still paused gets back the daily
		// re-read `deactivate()` cleared, since a paused site sends nothing
		// else that would read the cloud's answer.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-address-pause.php';
		Brawnbase_Address_Pause::schedule_check();
	}

	/**
	 * Schedules a new pass of `Brawnbase_Dam_Usage_Scanner::resync_pending()`,
	 * replacing any earlier one: after an activation, since `deactivate()`
	 * unscheduled the usage reports, and after a connection, since a pass run
	 * while the site was disconnected sent nothing, saves and deletions made
	 * then wait on it, and the connection may be to another cloud site. Each
	 * also reads every post again (`Brawnbase_Dam_Usage_Scanner::start_sweep()`),
	 * and sends the deleted posts' removals without the delay a failure set,
	 * which a new connection may be there to end.
	 */
	public static function schedule_dam_usage_resync(): void {
		self::load_dam_usage_scanner();
		Brawnbase_Dam_Usage_Scanner::start_sweep();

		wp_clear_scheduled_hook( self::DAM_USAGE_RECONCILE_HOOK, Brawnbase_Dam_Usage_Scanner::REMOVALS_REPORT );
		wp_unschedule_hook( self::DAM_USAGE_RESYNC_HOOK );
		wp_schedule_single_event( time(), self::DAM_USAGE_RESYNC_HOOK, array( wp_generate_uuid4() ) );
	}

	/**
	 * Fired on plugin deactivation. Clears the cron schedule (a deactivated
	 * plugin's code no longer runs, so a lingering scheduled event would
	 * simply error on its next tick). Deliberately does NOT delete the
	 * stored connection — see `class-brawnbase-connect-plugin.php`'s
	 * identical precedent for why (ADR-0010: the connection is shared
	 * state, not owned by any single plugin).
	 */
	public static function deactivate(): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cron.php';
		Brawnbase_Cron::unschedule();
		wp_clear_scheduled_hook( self::CRON_RETRY_HOOK );

		// `plans/phase_112.md` `112.9`: the pause stays (it is the cloud's
		// answer), and `activate()` schedules its re-read again.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-address-pause.php';
		wp_clear_scheduled_hook( Brawnbase_Address_Pause::CHECK_HOOK );

		// Each one-off event carries its own arguments, which
		// `wp_clear_scheduled_hook()` must be given to match, so every event of
		// the hook goes (`plans/phase_112.md` `112.7`'s guidelines pass). Each
		// post they report stays marked, and `activate()` queues them again.
		wp_unschedule_hook( self::DAM_USAGE_RECONCILE_HOOK );
		wp_unschedule_hook( self::DAM_USAGE_RESYNC_HOOK );

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-delivery.php';
		wp_clear_scheduled_hook( Brawnbase_Dam_Delivery::REFRESH_HOOK );

		// Nothing notes a deleted file while the plugin is off, and a page cache
		// can still name a stored copy (rule 8), so its permit goes with it. Before
		// the events are cleared, because a failed call schedules one, and
		// `activate()` sends it again.
		if ( Brawnbase_Image_Cdn::is_on() ) {
			Brawnbase_Image_Cdn::turn_off();
		}

		wp_clear_scheduled_hook( Brawnbase_Image_Cdn::REFRESH_HOOK );
		wp_clear_scheduled_hook( Brawnbase_Image_Cdn::DELETED_HOOK );
		wp_clear_scheduled_hook( Brawnbase_Image_Cdn::ADOPT_HOOK );
		wp_clear_scheduled_hook( Brawnbase_Image_Cdn::READ_ONCE_HOOK );

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-cron.php';
		Brawnbase_Archive_Cron::unschedule();

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-cron.php';
		Brawnbase_Restore_Cron::unschedule();

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-rewrite-rules.php';
		Brawnbase_Restore_Rewrite_Rules::unschedule();

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-builder-caches.php';
		Brawnbase_Restore_Builder_Caches::unschedule();

		// `113.1`: a copy's deletion stops with the plugin, and the screen
		// offers Delete again after a reactivation.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-site-health.php';
		Brawnbase_Restore_Site_Health::unschedule();
	}

	/**
	 * The request's `Authorization` header as `WP_REST_Server::get_headers()`
	 * reads it, `REDIRECT_HTTP_AUTHORIZATION` included for hosts that rewrite
	 * it; `null` when there is none. One reading for every caller
	 * (`determine_cloud_read_user()`, `Brawnbase_Cloud_Read_Identity`), so the
	 * cheap gate and the identity can never disagree about a header.
	 */
	public static function authorization_header(): ?string {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- a signed token, verified before anything trusts it.
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) && '' !== $_SERVER[ $key ] ) {
				return wp_unslash( $_SERVER[ $key ] );
			}
		}
		// phpcs:enable

		return null;
	}

	/**
	 * `determine_current_user` callback (priority 20, after core's own): the
	 * cloud's verified reads of core content run as the user who connected
	 * the site, from the moment WordPress first asks who the user is
	 * (`Brawnbase_Cloud_Read_Identity`, `docs/adr/0007` amended 2026-10-20).
	 *
	 * Registered in the main file, not in `boot()`, because WordPress may ask
	 * during `plugins_loaded`, before `boot()` runs. It runs on every request,
	 * so the class loads only for one carrying a Bearer token: a visitor's
	 * page view pays for one array lookup.
	 *
	 * @param int|false $user_id The user an earlier callback determined, or `false`.
	 * @return int|false
	 */
	public static function determine_cloud_read_user( $user_id ) {
		$header = self::authorization_header();

		if ( null === $header || ! str_starts_with( $header, 'Bearer ' ) ) {
			return $user_id;
		}

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cloud-read-identity.php';

		return Brawnbase_Cloud_Read_Identity::filter_determine_current_user( $user_id );
	}

	/**
	 * Fired on `plugins_loaded` — registers the admin menu, admin-post
	 * actions, REST routes, and the WP-Cron callback.
	 *
	 * **Gated by request context, not unconditional** — `docs/adr/0010`'s own
	 * consequence list states this plugin's code is "admin/cron-only with
	 * zero frontend footprint," but the original `boot()` `require_once`'d
	 * all 8 include files (~1,500 lines) on every single `plugins_loaded`,
	 * including an anonymous visitor's front-end page view on a connected
	 * site — the one code path ADR-0010 explicitly calls out as unacceptable
	 * to slow (`/code-review high 203` finding). Only the REST controller
	 * loads unconditionally: `rest_api_init` fires on every request
	 * regardless of whether it turns out to BE a REST request (that's how WP
	 * builds the `wp-json/` route index at all), so the controller class
	 * itself must exist by then — but the classes it only *references*
	 * inside its own callbacks (the verifier, the page-builder reader, the
	 * restore handler) are required lazily from inside those callbacks
	 * instead, in `class-brawnbase-rest-controller.php`, so they only
	 * ever load on an actual matched `brawnbase/v1` request.
	 *
	 * The native `wp.media` DAM picker tab (`4.1b`'s second approved
	 * surface) was deliberately NOT wired here in session `4.10` — split to
	 * its own session (`4.10b`) per this session's own pre-authorized escape
	 * valve (`plans/phase_4.md`'s `4.10` task list: "If this session strains
	 * the budget, split the picker tab out to its own session"). `4.10b`
	 * wires it below, admin-only like everything else in this block — the
	 * media modal only ever opens in wp-admin. Everything else this session
	 * scoped — the connection bundle, cron rotation, the restore-apply/
	 * page-builder REST surface, and the full settings page — already
	 * exceeded the original 5-task budget once the settings page's approved
	 * mockup turned out to need four new cloud-side endpoints that did not
	 * exist yet; see `plans/INDEX.md`'s dated `4.10` note for the full
	 * account.
	 */
	public static function boot(): void {
		// No `load_plugin_textdomain()`: WordPress loads a WordPress.org
		// plugin's translations under its slug on first use (4.6+), and
		// Plugin Check flags the call (`plans/phase_87.md` `87.2d`).

		// WordPress may have answered "who is the user" before this plugin's
		// callback could look at a Bearer token (an mu-plugin asking, or the
		// connection library not loaded yet); it must ask again before `init`.
		$header = self::authorization_header();

		if ( null !== $header && str_starts_with( $header, 'Bearer ' ) ) {
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cloud-read-identity.php';
			Brawnbase_Cloud_Read_Identity::ask_again_if_answered_anonymous();

			// `plans/phase_112.md` `112.6d`: under `ALTERNATE_WP_CRON`, a
			// signed `GET` to this plugin's routes runs no WP-Cron.
			add_action( 'wp_loaded', array( 'Brawnbase_Cloud_Read_Identity', 'hold_wp_cron_for_a_plugin_route' ), 19 );
		}

		// `plans/phase_112.md` `112.9` (`docs/adr/0127`): on every request,
		// since WP-Cron, REST and admin all call the cloud. It hooks
		// WordPress's HTTP API, so every call the plugin makes says where
		// this site runs, and a copy pauses on the cloud's first refusal.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-address-pause.php';
		Brawnbase_Address_Pause::register();

		if ( is_admin() ) {
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-containment.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cloud-client.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-sync.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-page.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-roadmap.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-cloud-client.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-picker.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-importer.php';

			add_action( 'admin_menu', array( 'Brawnbase_Settings_Page', 'register_menu' ) );
			add_action( 'admin_enqueue_scripts', array( 'Brawnbase_Settings_Page', 'enqueue_assets' ) );
			add_action( 'admin_post_brawnbase_exchange', array( 'Brawnbase_Settings_Page', 'handle_exchange' ) );
			add_action( 'admin_post_brawnbase_disconnect', array( 'Brawnbase_Settings_Page', 'handle_disconnect' ) );
			add_action( 'admin_post_brawnbase_run', array( 'Brawnbase_Settings_Page', 'handle_backup_now' ) );
			// `105.9cm`: the Security tab's *Back up and update*, and the update
			// step its open tab sends once the backup has landed.
			add_action( 'admin_post_brawnbase_back_up_and_update', array( 'Brawnbase_Settings_Page', 'handle_back_up_and_update' ) );
			add_action( 'wp_ajax_brawnbase_update_plugin', array( 'Brawnbase_Settings_Page', 'ajax_update_plugin' ) );
			// Session `12.6` — full-site restore in place, and host
			// migration FROM another connected site's backup. Two form
			// actions, one handler: `Brawnbase_Settings_Page::
			// handle_full_site_restore()`'s own docblock explains why the
			// distinction never needs to be made in the plugin itself.
			add_action( 'admin_post_brawnbase_full_site_restore', array( 'Brawnbase_Settings_Page', 'handle_full_site_restore' ) );
			add_action( 'admin_post_brawnbase_download_report', array( 'Brawnbase_Settings_Page', 'handle_download_report' ) );
			add_action( 'wp_ajax_brawnbase_poll_status', array( 'Brawnbase_Settings_Page', 'ajax_poll_status' ) );
			// `105.9de`: the Unreachable card's reload argument leaves the address bar.
			add_filter( 'removable_query_args', array( 'Brawnbase_Settings_Page', 'removable_query_args' ) );
			add_action( 'wp_ajax_brawnbase_update_pictures', array( 'Brawnbase_Settings_Page', 'ajax_update_pictures' ) );
			add_action( 'wp_ajax_brawnbase_image_cdn', array( 'Brawnbase_Settings_Page', 'ajax_image_cdn' ) );
			add_action( 'wp_ajax_brawnbase_backup_report', array( 'Brawnbase_Settings_Page', 'ajax_backup_report' ) );
			// `plans/phase_113.md` `113.4`: the Roadmap tab is open, so this person's rail drops *New*.
			add_action( 'wp_ajax_brawnbase_roadmap_seen', array( 'Brawnbase_Roadmap', 'ajax_mark_seen' ) );
			add_action( 'admin_post_brawnbase_remove_leftover_copy', array( 'Brawnbase_Settings_Page', 'handle_remove_leftover_copy' ) );
			add_filter( 'heartbeat_received', array( 'Brawnbase_Settings_Page', 'heartbeat_received' ), 10, 2 );

			Brawnbase_Dam_Picker::register();

			// `plans/phase_112.md` `112.1g`: what a command-line restore tick
			// left for the web server's opcode cache is cleared on any wp-admin
			// request: its own loopback to `admin-ajax.php`, or the next page;
			// and Site Health reports a restore's leftover copy of the site.
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-opcache.php';
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-site-health.php';
			add_action( 'admin_init', array( 'Brawnbase_Restore_Opcache', 'drain' ) );
			Brawnbase_Restore_Site_Health::register();
			Brawnbase_Dam_Importer::register();
		}

		// `add_action()` only ever records a callable STRING reference — it
		// never loads the class — so registering these two is safe and cheap
		// on every request; `run_cron()` is what actually lazy-loads the
		// cron/rotator/verifier classes, and only a genuine wp-cron.php
		// request (`wp_doing_cron()`, which — unlike is_admin() — is NEVER
		// true for an ordinary wp-admin page load) ever calls it.
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
		add_action( self::CRON_RETRY_HOOK, array( __CLASS__, 'run_cron' ) );

		// Session `12.5b` — `Brawnbase_Archive_Cron::HOOK` is a constant on
		// THAT class rather than a bare string here (unlike `CRON_HOOK`
		// above, which predates it), so the class itself must already be
		// loaded to reference it — cheap and safe, matching
		// `class-brawnbase-rest-controller.php`'s own unconditional require
		// below: this file only DEFINES the class and schedules nothing by
		// being loaded, exactly like that one.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-cron.php';
		add_action( Brawnbase_Archive_Cron::HOOK, array( 'Brawnbase_Archive_Cron', 'run' ) );

		// Session `12.6` — same reasoning as the archiver's own hook above.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-cron.php';
		add_action( Brawnbase_Restore_Cron::HOOK, array( 'Brawnbase_Restore_Cron', 'run' ) );

		// `plans/phase_112.md` `112.5c` — a restore's switch whose request
		// stopped is put back or finished by the next request, early, before
		// anything reads the site. It reads only the options already loaded
		// while no switch is recorded.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-switch.php';
		Brawnbase_Restore_Switch::recover();

		// `plans/phase_87.md` `87.2l` — the one-off event a concluded restore
		// queues, so the restored site's own plugins rebuild `.htaccess`.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-rewrite-rules.php';
		add_action( Brawnbase_Restore_Rewrite_Rules::HOOK, array( 'Brawnbase_Restore_Rewrite_Rules', 'regenerate' ) );

		// `plans/phase_87.md` `87.2m` — the one-off event a concluded host
		// migration queues, so page builders rebuild their generated CSS.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-builder-caches.php';
		add_action( Brawnbase_Restore_Builder_Caches::HOOK, array( 'Brawnbase_Restore_Builder_Caches', 'clear' ) );

		// `plans/phase_113.md` `113.1` (V7) — the one-off event that deletes a
		// copy a restore left, which an administrator asked for.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-site-health.php';
		add_action( Brawnbase_Restore_Site_Health::REMOVE_HOOK, array( 'Brawnbase_Restore_Site_Health', 'remove_queued' ) );

		// `4.10c` part 4 — registered unconditionally (not inside the
		// `is_admin()` block above), same reasoning as the cron hooks: these
		// are thin wrappers pointing at THIS already-loaded class, and
		// `save_post` must also cover the block editor's OWN save, a
		// `wp-json/wp/v2/posts/{id}` REST request `is_admin()` does not
		// cover.
		add_action( 'save_post', array( __CLASS__, 'handle_save_post' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'handle_before_delete_post' ) );
		add_action( 'deleted_post', array( __CLASS__, 'handle_deleted_post' ) );
		add_action( self::DAM_USAGE_RECONCILE_HOOK, array( __CLASS__, 'run_dam_usage_reconcile' ), 10, 3 );
		add_action( self::DAM_USAGE_RESYNC_HOOK, array( __CLASS__, 'run_dam_usage_resync' ) );

		// `docs/adr/0083` Amendment 2: an Asset Library image's WebP copies, on
		// the front end, and the WP-Cron read that keeps them current; Amendment
		// 3: a site's own images through the CDN, and what it deletes. Outside
		// `is_admin()`, since a visitor's request and WP-Cron both run here.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-delivery.php';
		Brawnbase_Dam_Delivery::register();
		Brawnbase_Image_Cdn::register();

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-rest-controller.php';
		Brawnbase_Rest_Controller::register();

		// `plans/phase_105.md` `105.9cm2` — what core's own auto-updater did
		// to a plugin, observed on its two actions and changed in nothing. On
		// every request: core runs its updates from WP-Cron, WP-CLI or wp-admin.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-plugin-update-automatic.php';
		Brawnbase_Plugin_Update_Automatic::register();

		// `plans/phase_105.md` `105.9ak` (7): after WordPress updates or
		// re-installs its own files, the core check runs on the next tick
		// rather than up to a day later, so a review over core files ends once
		// they are put back. On every request, as above: core updates from
		// wp-admin, WP-Cron and WP-CLI.
		add_action( 'upgrader_process_complete', array( __CLASS__, 'handle_upgrader_process_complete' ), 10, 2 );

		// The three recurring events' custom intervals, on EVERY request.
		// `wp-cron.php` (and WP-CLI's `cron event run`) reschedule an event
		// BEFORE running it, and WordPress deletes an event whose interval is
		// not registered on that request. Until `plans/phase_87.md` `87.2` the
		// filter was added only inside each `schedule()`, which runs on
		// activation, so on a real site every event ran once and vanished:
		// measured on wp-env, the `cron` option held no Brawnbase event at
		// all minutes after activation, and full-site capture, restore and
		// credential rotation could never advance past their first tick.
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- every interval is filterable; see each cron class's interval_seconds().

		// Re-schedules an event a site has already lost to the defect above.
		// Admin and cron requests only, so a front-end view stays free of it:
		// core's own twice-daily events start a WP-Cron request on any site
		// with traffic, so a lost event comes back within hours unattended.
		// On `init`, not here: scheduling reads the intervals' translated
		// labels, and WordPress 6.7+ flags a translation loaded before `init`.
		if ( is_admin() || wp_doing_cron() ) {
			add_action( 'init', array( __CLASS__, 'ensure_cron_scheduled' ) );
		}
	}

	/**
	 * `cron_schedules` callback: this plugin's three custom intervals.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules WordPress's registered intervals.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function register_cron_schedules( array $schedules ): array {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cron.php';

		return Brawnbase_Restore_Cron::register_schedule(
			Brawnbase_Archive_Cron::register_schedule(
				Brawnbase_Cron::register_schedule( $schedules )
			)
		);
	}

	/**
	 * `init` callback: schedules each recurring event that is not scheduled.
	 * Each `schedule()` is idempotent.
	 */
	public static function ensure_cron_scheduled(): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cron.php';

		Brawnbase_Cron::schedule();
		Brawnbase_Archive_Cron::schedule();
		Brawnbase_Restore_Cron::schedule();
	}

	/**
	 * The `CRON_HOOK`/`CRON_RETRY_HOOK` callback. Lazily requires the cron
	 * classes here, not in `boot()`, since this only ever runs on a genuine
	 * `wp-cron.php` request.
	 */
	public static function run_cron(): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-cron.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-credential-rotator.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-rotation-failure-report.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-signed-request-verifier.php';

		Brawnbase_Cron::run();
	}

	/**
	 * `upgrader_process_complete`: after a core update or re-install, the
	 * core check is due at once ({@see Brawnbase_Core_Integrity_Checker::due_now()}).
	 *
	 * `Core_Upgrader::upgrade()` fires it with `type` `core` once
	 * `update_core()` has run, failed or not; the *Re-install* button on
	 * `update-core.php` runs the same method. A plugin, theme or translation
	 * update changes no core file, so it changes nothing here. The class is
	 * loaded only when a core update fired.
	 *
	 * @param mixed $upgrader   The upgrader, unused.
	 * @param mixed $hook_extra What was updated: `type` is `plugin`, `theme`, `translation` or `core`.
	 */
	public static function handle_upgrader_process_complete( $upgrader, $hook_extra = null ): void {
		unset( $upgrader );

		if ( ! is_array( $hook_extra ) || 'core' !== ( $hook_extra['type'] ?? null ) ) {
			return;
		}

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-core-integrity-checker.php';
		Brawnbase_Core_Integrity_Checker::due_now();
	}

	/**
	 * The `save_post`/`before_delete_post`/`deleted_post` callbacks — thin
	 * wrappers matching `run_cron()`'s own lazy-load shape: `add_action()`
	 * only stores a callable reference at registration time, so requiring
	 * `Brawnbase_Dam_Usage_Scanner` here (rather than in `boot()`)
	 * keeps it off every request that never actually saves or deletes a
	 * post.
	 *
	 * @param int     $post_id The post being saved.
	 * @param WP_Post $post    The post object.
	 */
	public static function handle_save_post( int $post_id, WP_Post $post ): void {
		self::load_dam_usage_scanner();
		Brawnbase_Dam_Usage_Scanner::handle_save_post( $post_id, $post );
	}

	/**
	 * Forwards to the scanner's own deletion-snapshot handler.
	 *
	 * @param int $post_id The post about to be permanently deleted.
	 */
	public static function handle_before_delete_post( int $post_id ): void {
		self::load_dam_usage_scanner();
		Brawnbase_Dam_Usage_Scanner::handle_before_delete_post( $post_id );
	}

	/**
	 * Forwards to the scanner's own post-deletion reconciliation handler.
	 *
	 * @param int $post_id The post that was just permanently deleted.
	 */
	public static function handle_deleted_post( int $post_id ): void {
		self::load_dam_usage_scanner();
		Brawnbase_Dam_Usage_Scanner::handle_deleted_post( $post_id );
	}

	/**
	 * The `DAM_USAGE_RESYNC_HOOK` callback.
	 *
	 * @param string $pass The pass's id (`Brawnbase_Dam_Usage_Scanner::resync_pending()`).
	 */
	public static function run_dam_usage_resync( string $pass ): void {
		self::load_dam_usage_scanner();
		Brawnbase_Dam_Usage_Scanner::resync_pending( $pass );
	}

	/**
	 * Lazily requires the DAM usage scanner class.
	 */
	private static function load_dam_usage_scanner(): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-usage-scanner.php';
	}

	/**
	 * Delay before a FAILED reconcile chunk is retried, matching
	 * `Brawnbase_Cron::RETRY_DELAY_SECONDS`'s own value and reasoning
	 * — short enough that a merely-transient failure self-heals quickly,
	 * long enough not to hammer the cloud on a persistent one. Not reused
	 * directly (that constant is `private` on a different class); same
	 * value, same precedent.
	 */
	private const DAM_USAGE_RECONCILE_RETRY_DELAY_SECONDS = HOUR_IN_SECONDS;

	/**
	 * Maximum random spread added to every reconcile retry (session `4.12b`).
	 *
	 * Retries are scheduled per CHUNK, and `wp_next_scheduled()` dedupes only
	 * against identical args — so a bulk import produces hundreds of distinct
	 * chunks that all fail within the same minute and, with a fixed delay, all
	 * retry within the same minute an hour later. That thundering herd re-fires
	 * the entire residue every hour, and the cloud's own usage rate limit means
	 * most of it just collects 429s: the queue drains at the cap either way, but
	 * with a fixed delay it costs O(N²) requests to do it.
	 *
	 * Jitter alone breaks the synchronisation and turns that into a steady drain.
	 * Half an hour is wide enough to spread a large import across the whole
	 * window and small enough that a single failed chunk still reconciles
	 * promptly — this is a display-only "used on N sites" stat, so latency here
	 * costs nothing the backup or restore path depends on.
	 */
	private const DAM_USAGE_RECONCILE_RETRY_JITTER_SECONDS = 1800;

	/** Ceiling on a server-supplied `Retry-After`, so a bad header cannot park a chunk for days. */
	private const DAM_USAGE_RECONCILE_MAX_RETRY_DELAY_SECONDS = 6 * HOUR_IN_SECONDS;

	/**
	 * The `DAM_USAGE_RECONCILE_HOOK` callback — the actual outbound call
	 * `Brawnbase_Dam_Usage_Scanner` defers out of the `save_post`/
	 * deletion request itself, one call per chunk it scheduled.
	 *
	 * **Confirms local tracking state only on SUCCESS, never eagerly** —
	 * `/code-review high 216` (four independent finder agents) caught that
	 * an earlier draft called `retrack()` synchronously in `save_post`,
	 * BEFORE this deferred call had even been attempted: a failed/rejected
	 * reconcile then had no way to ever resurface, since the next save's
	 * diff was computed against a baseline that already (wrongly) assumed
	 * success — directly contradicting the "the next edit naturally
	 * re-diffs and self-corrects" claim this docblock used to make. Fixed
	 * by moving the local `postmeta` write to
	 * {@see Brawnbase_Dam_Usage_Scanner::confirm_synced()}, called
	 * from HERE, only after `reconcile_usage()` actually succeeds.
	 *
	 * On a refusal (a 4xx the cloud means: never a 401 or a 429), the
	 * additions are also noted for the request's one report through
	 * {@see Brawnbase_Dam_Usage_Refusal_Report}, after the retry is scheduled,
	 * so the Asset Library holds them rather than calling them unused
	 * (`plans/phase_112.md` `112.1o`).
	 *
	 * On failure: logged (when `WP_DEBUG_LOG` is on, matching `run_cron()`'s
	 * own convention) and retried after
	 * `DAM_USAGE_RECONCILE_RETRY_DELAY_SECONDS`, in place of any event with
	 * the exact same args, so a chunk that keeps failing doesn't stack
	 * duplicate retries, and one the archive tick queued while this call ran
	 * doesn't go out ahead of the delay (which honours the cloud's own
	 * `Retry-After`, {@see self::dam_usage_retry_delay()}).
	 * Genuinely unbounded (matches `Brawnbase_Cron`'s own precedent, which
	 * has no retry cap either): nothing the restore/backup path depends on,
	 * and a chunk the cloud keeps refusing is reported on each retry, so the
	 * Asset Library holds its images until one is accepted (`112.1o`) rather
	 * than offering to delete them.
	 *
	 * Disconnected, nothing is sent, logged or retried: the resync a connection
	 * schedules sends what waits.
	 *
	 * `Brawnbase_Dam_Usage_Scanner::REMOVALS_REPORT` carries no ids: it sends
	 * the deleted posts' removals that wait, and is scheduled again while any
	 * are left.
	 *
	 * @param int                $post_id The post this chunk's confirmation applies to (0 for a post-deletion reconcile — see `confirm_synced()`'s own docblock).
	 * @param array<int, string> $add     Asset ids newly referenced, in this chunk.
	 * @param array<int, string> $remove  Asset ids no longer referenced anywhere on this site, in this chunk.
	 */
	public static function run_dam_usage_reconcile( int $post_id, array $add, array $remove ): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-cloud-client.php';
		self::load_dam_usage_scanner();

		if ( null === \Brawnbase\Connection\Store::get() ) {
			return;
		}

		$args     = array( $post_id, $add, $remove );
		$removals = Brawnbase_Dam_Usage_Scanner::REMOVALS_REPORT === $args;

		if ( $removals ) {
			$remove = Brawnbase_Dam_Usage_Scanner::waiting_removals();
		}

		$reportable = array() === $remove ? array() : Brawnbase_Dam_Usage_Scanner::reportable_removals( $post_id, $remove );
		$result     = $reportable;

		if ( ! is_wp_error( $reportable ) && ( array() !== $add || array() !== $reportable ) ) {
			$result = Brawnbase_Dam_Cloud_Client::reconcile_usage( $add, $reportable );
		}

		if ( is_wp_error( $result ) ) {
			self::log_dam_usage_failure( $result );

			wp_clear_scheduled_hook( self::DAM_USAGE_RECONCILE_HOOK, $args );
			wp_schedule_single_event( time() + self::dam_usage_retry_delay( $result ), self::DAM_USAGE_RECONCILE_HOOK, $args );

			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-dam-usage-refusal-report.php';
			Brawnbase_Dam_Usage_Refusal_Report::note( $result, $add );

			return;
		}

		Brawnbase_Dam_Usage_Scanner::confirm_synced( $post_id, $add, $remove );

		if ( $removals && array() !== Brawnbase_Dam_Usage_Scanner::waiting_removals() ) {
			Brawnbase_Dam_Usage_Scanner::schedule_removals();
		}
	}

	/**
	 * Logs a usage report, or a read of what was reported, that failed.
	 *
	 * @param WP_Error $result The failure.
	 */
	public static function log_dam_usage_failure( WP_Error $result ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG_LOG-gated, matching run_cron()'s own failure-logging convention.
			error_log( 'Brawnbase: DAM usage reconciliation failed: ' . $result->get_error_message() );
		}
	}

	/**
	 * How long to wait before retrying a failed reconcile chunk.
	 *
	 * Prefers the server's own `Retry-After` when it sent one — session
	 * `4.12b` added a rate limit to this endpoint, and a client that ignores
	 * the pacing header it is being given retries into a closed window and
	 * learns nothing. Falls back to the fixed hourly delay for every other
	 * failure (a timeout, a 5xx), which is the behaviour this had before.
	 *
	 * Jitter is added in BOTH cases, and that is the load-bearing part: chunks
	 * fail in bursts, so without it they all wake at the same instant and
	 * re-fire the whole residue at once. See the jitter constant for why that
	 * turns an O(N) drain into O(N²) requests.
	 *
	 * @param WP_Error $error The failure being retried.
	 * @return int Seconds to wait.
	 */
	public static function dam_usage_retry_delay( WP_Error $error ): int {
		$data  = $error->get_error_data();
		$delay = self::DAM_USAGE_RECONCILE_RETRY_DELAY_SECONDS;

		if ( is_array( $data ) && isset( $data['retry_after'] ) && is_int( $data['retry_after'] ) && $data['retry_after'] > 0 ) {
			$delay = min( $data['retry_after'], self::DAM_USAGE_RECONCILE_MAX_RETRY_DELAY_SECONDS );
		}

		return $delay + wp_rand( 0, self::DAM_USAGE_RECONCILE_RETRY_JITTER_SECONDS );
	}
}
