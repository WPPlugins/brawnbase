<?php
/**
 * Registers the `brawnbase/v1` REST namespace this plugin exposes to the cloud.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The cloud→site half of `docs/adr/0007`: WordPress core's REST API cannot
 * expose page-builder proprietary postmeta or a post type's true count, so
 * the Migration module's own contract (`Modules\Migration\Support\BrawnbasePluginRoutes`)
 * names this exact namespace and these exact route names — a value defined
 * in exactly one place cloud-side and reproduced literally here, not
 * reinterpreted, since a drift in either the namespace string or a route
 * name breaks every real Brawnbase site silently (`WpSiteClient`'s own
 * `REST_ROOT`/`CORE_NAMESPACE` docblock sets this "protocol constant"
 * precedent).
 *
 * **No WP nonce and no `current_user_can()` on any of these routes.** Both
 * are the browser-form-submission security idiom (a logged-in WP user
 * acting via `wp-admin`); these routes are server-to-server, authenticated
 * instead by {@see Brawnbase_Signed_Request_Verifier} against Brawnbase's
 * own platform Ed25519 signing key (`docs/adr/0007`'s 2026-07-31
 * amendment) — the direct machine-to-machine analogue, enforced in every
 * route's `permission_callback` rather than skipped.
 *
 * **No route here writes content, settings or files** (`plans/phase_112.md`
 * `112.1b`, review round 1's remote-administration finding). They are reads
 * and `/work/advance`, which moves a backup and never a restore.
 */
final class Brawnbase_Rest_Controller {

	private const NAMESPACE_SLUG = 'brawnbase/v1';

	/**
	 * Hooks route registration into `rest_api_init`.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers every `brawnbase/v1` route.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_SLUG,
			'/page-builder/(?P<post_id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_page_builder' ),
					'permission_callback' => array( __CLASS__, 'verify_signed_request' ),
					'args'                => array(
						'post_id' => array(
							'validate_callback' => static fn ( $value ): bool => is_numeric( $value ),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_SLUG,
			'/content-counts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_content_counts' ),
				'permission_callback' => array( __CLASS__, 'verify_signed_request' ),
				'args'                => array(
					'status'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'media_status' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-work-runner.php';

		register_rest_route(
			self::NAMESPACE_SLUG,
			Brawnbase_Work_Runner::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'post_work_advance' ),
				'permission_callback' => array( __CLASS__, 'verify_signed_request' ),
			)
		);
	}

	/**
	 * `POST /brawnbase/v1/work/advance`: the cloud keeping a running backup
	 * moving (`plans/phase_105.md` `105.9q`, {@see Brawnbase_Work_Runner}).
	 *
	 * Takes no input and returns at once; one backup tick runs after the
	 * response has gone. A tick is all the route can cause, the same tick a
	 * visitor's WP-Cron causes, and a tick already running holds its lock, so a
	 * repeated request does nothing more. The capture's tick also picks up a
	 * run the cloud has just started: it checks in first, whatever the
	 * interval (`plans/phase_105.md` `105.9ci`). The same request is the
	 * cloud's nudge when something this site acts on changed, and then also
	 * reads the Image CDN's state while it is on (during a backup's drive, at
	 * most once in five minutes).
	 *
	 * **It never moves a restore** (`plans/phase_112.md` `112.1`, review round
	 * 1's remote-administration finding, audit F3). A full-site restore replaces
	 * the site's code, users and settings, so nobody but an administrator on
	 * this site may start or continue one: while one is in progress the route
	 * runs nothing and answers with its progress, a read. The restore moves on
	 * from the administrator's open Backup screen
	 * (`Brawnbase_Settings_Page::ajax_poll_status()`) and WP-Cron. Nor does
	 * the request itself:
	 * core would run WP-Cron at its end, and with it a due restore tick, so a
	 * signed request runs none (`112.6d`,
	 * `Brawnbase_Signed_Request_Verifier::keep_wp_cron_off()`). On a server
	 * that cannot end the response early, the backup's event is made due and
	 * `spawn_cron()` runs it.
	 *
	 * @param WP_REST_Request $request The incoming request (unused: the route takes no input).
	 */
	public static function post_work_advance( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the REST callback signature.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/trait-brawnbase-archive-log.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-window.php';

		$work = Brawnbase_Work_Runner::pending_work();

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-check-in.php';

		// A request with no work waiting and no run known to be running is
		// the cloud's nudge, for a change this site acts on
		// (`plans/phase_105.md` `105.9ci`). Any other may be one of a drive's
		// requests, every few seconds, from which a nudge cannot be told
		// apart.
		$nudge = 'idle' === $work && ! Brawnbase_Check_In::knows_a_running_backup();

		// With no capture under way, this request may have started work this
		// site learns of only from a fresh answer (a run the cloud just
		// opened, a change it nudged about): the next tick owes a check-in,
		// written here rather than passed to the tick, so a tick WP-Cron runs
		// instead, or one a running tick turns away, still pays it. A nudge
		// owes one every time; a drive's request at most once per active
		// interval, so a run whose capture cannot start is not checked in on
		// every request. A capture under way carries on from the last answer,
		// at the cloud's five-minute interval.
		if ( 'backup' !== $work && ( $nudge || Brawnbase_Check_In::once_per_active_interval( Brawnbase_Check_In::DRIVE_CHECK_IN_TRANSIENT ) ) ) {
			Brawnbase_Check_In::owe();
		}

		// Where the server cannot end the response early, the tick is made due
		// and WP-Cron spawned for it, so the cloud does not wait on it. A
		// capture yields to a full-site restore, so during one nothing is run.
		if ( 'restore' !== $work ) {
			Brawnbase_Work_Runner::defer(
				array( 'Brawnbase_Archive_Cron', 'run' ),
				static fn () => Brawnbase_Work_Runner::make_due_now( Brawnbase_Archive_Cron::HOOK )
			);
		}

		// The nudge may be the Image CDN's: a hold at the traffic ceiling, or
		// its lift. A nudge reads at once; a drive's requests read at most
		// once per active interval, and one turned away leaves a read for
		// when that interval ends, so a nudge among them still lands though
		// the drive stops. Never while the CDN is off. During a full-site
		// restore it is only left for later: a deferred read on a server that
		// cannot end the response early calls `spawn_cron()`, which would run
		// the restore's due tick too.
		if ( Brawnbase_Image_Cdn::is_on() ) {
			if ( 'restore' === $work ) {
				Brawnbase_Image_Cdn::read_once_after( Brawnbase_Check_In::ACTIVE_INTERVAL_SECONDS );
			} elseif ( $nudge || Brawnbase_Check_In::once_per_active_interval( Brawnbase_Image_Cdn::DRIVE_READ_TRANSIENT ) ) {
				Brawnbase_Work_Runner::defer(
					array( 'Brawnbase_Image_Cdn', 'refresh_after_nudge' ),
					array( 'Brawnbase_Image_Cdn', 'read_once_now' )
				);
			} else {
				Brawnbase_Image_Cdn::read_once_after( Brawnbase_Check_In::ACTIVE_INTERVAL_SECONDS );
			}
		}

		// The step this site is on, read before the tick moves it, so the
		// dashboard shows what the plugin's card shows (`105.9q`).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-work-progress.php';

		return new WP_REST_Response(
			array(
				'work'     => $work,
				'progress' => Brawnbase_Work_Progress::summary(),
			),
			202
		);
	}

	/**
	 * Shared `permission_callback` for every route this class registers.
	 * Lazily requires the verifier — see `boot()`'s own docblock in
	 * `class-brawnbase-plugin.php` for why: `rest_api_init` (and so
	 * this file) loads on every request, but the verifier itself should
	 * only ever load on a request that actually reaches a `brawnbase/v1`
	 * route.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 */
	public static function verify_signed_request( WP_REST_Request $request ): bool|WP_Error {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-signed-request-verifier.php';

		$header = $request->get_header( 'authorization' );

		if ( ! is_string( $header ) || 0 !== strpos( $header, 'Bearer ' ) ) {
			return new WP_Error( 'brawnbase_missing_token', 'Missing Authorization header.', array( 'status' => 401 ) );
		}

		// `$request` is passed, not just the token: the token names the method,
		// route and body it was minted for, and the verifier refuses it on any
		// other. Without that, one shared `permission_callback` across six
		// routes meant a token for the cheapest read authenticated the most
		// dangerous write.
		$result = Brawnbase_Signed_Request_Verifier::verify( substr( $header, strlen( 'Bearer ' ) ), $request );

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 401 ) );

			return $result;
		}

		// `plans/phase_112.md` `112.6d`: a request the cloud signed never runs
		// WP-Cron, so the dashboard's poll never moves a restore.
		Brawnbase_Signed_Request_Verifier::keep_wp_cron_off();

		// `plans/phase_94.md` `94.1`: every route here reads for a backup or
		// moves one, so a network refuses them all. After the
		// signature check, so only the cloud ever learns this site is a network
		// from here, and in a form its client reads as the reason
		// (`Brawnbase_Multisite_Guard::ERROR_CODE`).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-multisite-guard.php';

		if ( Brawnbase_Multisite_Guard::applies() ) {
			return Brawnbase_Multisite_Guard::refusal();
		}

		return true;
	}

	/**
	 * `GET /wp-json/brawnbase/v1/page-builder/{post_id}` — the extraction/pull side.
	 *
	 * @param WP_REST_Request $request The incoming request.
	 */
	public static function get_page_builder( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-page-builder-reader.php';

		$result = Brawnbase_Page_Builder_Reader::read( (int) $request->get_param( 'post_id' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * `GET /wp-json/brawnbase/v1/content-counts`: each post type's count in
	 * the database, for the statuses the cloud's capture reads, for the cloud
	 * to hold against the totals core's REST routes report
	 * (`Brawnbase_Content_Counts`, `plans/phase_87.md` `87.2p`).
	 *
	 * @param WP_REST_Request $request The incoming request.
	 */
	public static function get_content_counts( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-content-counts.php';

		$counts = Brawnbase_Content_Counts::read( (string) $request->get_param( 'status' ), (string) $request->get_param( 'media_status' ) );

		return is_wp_error( $counts ) ? $counts : new WP_REST_Response( array( 'counts' => $counts ), 200 );
	}
}
