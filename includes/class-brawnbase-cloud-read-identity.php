<?php
/**
 * The WordPress user a verified Brawnbase read of core content runs as.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets the cloud read core content (`/wp/v2/…`) the way an editor sees it, as
 * the WordPress user who connected this site, and nothing more.
 *
 * **Why it exists** (`plans/phase_87.md` `87.2b`, `wedge/capture-auth`, the
 * `docs/adr/0007` amendment of 2026-10-17). The cloud reads core routes with
 * `context=edit&status=any` so a backup keeps raw editor content and drafts.
 * The plugin verified the cloud's signed token only on its own `brawnbase/v1`
 * routes, so core saw an anonymous request: `context=edit` answered 401 and
 * every backup of every site failed at content capture.
 *
 * **Where it authenticates** (`87.2p`, `wedge/capture-identity-too-late`, the
 * `docs/adr/0007` amendment of 2026-10-20). On `determine_current_user`, the
 * filter WordPress authenticates every request on. WordPress first asks it in
 * `WP::init()`, before `init` and long before `rest_api_init`, so every plugin
 * that decides what a request may see on those hooks decides for the
 * connecting user. Until `87.2p` the switch happened on `rest_pre_dispatch`,
 * after them: Restrict Content hides restricted posts on `rest_api_init` from
 * the user current then, and a backup silently left out a members-only page.
 * Core's application passwords cannot run that early (they wait for
 * `REST_REQUEST`, defined only at `parse_request`, and succeed when
 * `WP_REST_Server::serve_request()` asks again), so this reads the REST route
 * from the request itself: `rest_route` in the query, or the REST prefix in
 * the path, as WordPress's own rewrite rules do.
 *
 * **What a request must be.** A plain `GET` (no `_method`, no
 * `X-HTTP-Method-Override`, no form fields, no body) of a route
 * under `/wp/v2/`, with no logged-in user already, whose Bearer token
 * verifies through `Brawnbase_Signed_Request_Verifier` (signed by Brawnbase,
 * for this site, for this method and route, once). It then runs as the user
 * recorded when the connection was made ({@see self::record()}), and
 * WordPress applies that user's own capabilities, route by route.
 *
 * **Checks after that, each refusing and putting the previous user back:**
 * 1. On `wp_loaded`, once every post type and taxonomy is registered: the
 *    route must be one a backup reads ({@see self::is_readable_route()}).
 *    A refused route never reaches `parse_request` as the user, nor
 *    `rest_api_init` unless a plugin loads the REST server during `init`.
 * 2. On `parse_request`, before the REST server loads: the route
 *    WordPress parsed must be the verified one. If WordPress serves anything
 *    but REST, the read is dropped on `wp` at the latest.
 * 3. On `rest_authentication_errors`, which `serve_request()` runs once, just
 *    before it dispatches, last in line: the route WordPress is about to
 *    dispatch must be the one the token was verified for, and readable. Reading the request a second way could disagree with
 *    WordPress's own reading; this is where any disagreement fails closed.
 * 4. On `rest_request_after_callbacks` / `rest_post_dispatch` of that same
 *    route: the previous user comes back, so the rest of the request (other
 *    plugins' `rest_post_dispatch`, logging, `shutdown`) never runs as this
 *    user.
 *
 * **Only the routes a backup reads** ({@see self::is_readable_route()}):
 * `types`, `taxonomies`, and the REST base WordPress registers for each post
 * type and taxonomy, with what is under it. The recorded user is usually an
 * administrator (connecting needs `manage_options`), so anything wider would
 * hand out an administrator's reach: block rendering, themes, widgets, the
 * block and pattern directories. Compared exactly, while WordPress matches
 * routes case-insensitively, so a differently cased route fails closed.
 *
 * **What it refuses, rather than run anonymously or as anyone else:**
 * - a token that verifies as Brawnbase's but fails a later check (expired,
 *   replayed, another site, another route, a payload missing a claim): 401;
 * - a token naming this site that cannot be checked, because the key set
 *   could not be fetched or holds no key: 401 with that reason, which the
 *   cloud reads as a passing miss rather than a revoked credential;
 * - any other route, `users`, `settings` and `plugins` (and so every
 *   application-password route) above all: 403;
 * - any query parameter the capture never sends ({@see self::ALLOWED_QUERY}),
 *   `_embed` among them, whose sub-requests WordPress dispatches as whoever
 *   is current: 403;
 * - no recorded user, a user since deleted, or one who can no longer
 *   `edit_others_posts` (an editor's reach, which a backup needs): 403, so
 *   a broken read surfaces as "reconnect", never as a quietly partial backup.
 *
 * A Bearer token that is not Brawnbase's (one whose payload does not name
 * this site, checked before any key is fetched, or one no Brawnbase key
 * signed: another plugin's JWT) is left alone, as is every request with no
 * Bearer token, every write, and every route outside `/wp/v2/`. The cheap
 * check first matters: verifying fetches the key set over the network when
 * it is not cached, which every JWT request on the site would otherwise wait
 * on while Brawnbase is unreachable. The payload is read unsigned, so naming
 * this site proves nothing about who sent the token; it only rules out
 * another plugin's, which never carries this connection's `site_id`.
 *
 * Multisite: options and capabilities are per site, so a network's sites each
 * act as the user who connected that site.
 */
final class Brawnbase_Cloud_Read_Identity {

	/**
	 * What the connecting user may NOT do while the cloud reads as them
	 * (`plans/phase_112.md` `112.1`, audit F6): every administrative
	 * capability, denied through `user_has_cap` from the moment the read is
	 * elevated until it drops ({@see self::filter_user_has_cap()}). A
	 * denylist, not an allowlist: a backup's edit-context reads need each post
	 * type's and taxonomy's own mapped capabilities (`edit_others_products`,
	 * `manage_categories` and the like), which an allowlist would silently
	 * drop, while everything below is administration a read never needs. The
	 * filter also denies what a list cannot name: role names, user levels
	 * above 0, and other plugins' administrative capabilities by their shape
	 * ({@see self::is_administrative()}). So every plugin's `init`, which
	 * runs as this user on the cloud's request, sees a user who can read and
	 * edit content, whatever a plugin's capability that fits no such shape
	 * allows aside.
	 *
	 * Not `edit_theme_options` or `customize`: core's `wp_template`,
	 * `wp_template_part`, `wp_navigation`, `wp_global_styles` and font post
	 * types map every capability, reading in edit context included, to
	 * `edit_theme_options`, so denying it dropped a block theme's content
	 * from every capture (`/code-review high`, `112.1`). The shape rule
	 * leaves it too: core's `nav_menu` taxonomy names it as its term
	 * capabilities, and a taxonomy's own capabilities are never denied.
	 *
	 * One exception, scoped to four checks on one page
	 * ({@see self::PRIVACY_POLICY_PAGE_CAPABILITIES}): reading or editing the
	 * page set as the site's Privacy Policy, which core guards with
	 * `manage_privacy_options` (by default `manage_options`) as well as the
	 * page's own capability.
	 *
	 * @var list<string>
	 */
	public const DENIED_CAPABILITIES = array(
		'manage_options',
		'activate_plugins',
		'install_plugins',
		'update_plugins',
		'delete_plugins',
		'edit_plugins',
		'upload_plugins',
		'resume_plugins',
		'switch_themes',
		'install_themes',
		'update_themes',
		'delete_themes',
		'edit_themes',
		'upload_themes',
		'resume_themes',
		'create_users',
		'add_users',
		'edit_users',
		'delete_users',
		'list_users',
		'promote_users',
		'remove_users',
		'update_core',
		'install_languages',
		'update_languages',
		'edit_files',
		'unfiltered_html',
		'unfiltered_upload',
		'import',
		'export',
		'manage_privacy_options',
		'export_others_personal_data',
		'erase_others_personal_data',
		'view_site_health_checks',
		'manage_network',
		'manage_sites',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'upgrade_network',
		'setup_network',
		'delete_site',
		'delete_sites',
	);

	/**
	 * The checks on the Privacy Policy page that keep the user's own answer
	 * for what `manage_privacy_options` maps to (`plans/phase_112.md`
	 * `112.3`'s live run). Core's `map_meta_cap()` adds
	 * `map_meta_cap( 'manage_privacy_options' )`, by default
	 * `manage_options`, to `edit_post` and `delete_post` on the page
	 * `wp_page_for_privacy_policy` names (`edit_post` and `read_post` count a
	 * revision of it as the page; core refuses deleting a revision outright),
	 * and a draft's `read_post` maps to `edit_post`. Denying it dropped
	 * that page from every content backup: WordPress makes the page as a
	 * draft on install, and REST's edit context asks `edit_post` of every
	 * item, a published one too (`WP_REST_Posts_Controller::
	 * check_update_permission()`). Delete is not here, and nothing else on
	 * the list comes back: it answers only these checks on that one page.
	 * A multisite read never gets this far (`Brawnbase_Multisite_Guard`).
	 *
	 * @var list<string>
	 */
	public const PRIVACY_POLICY_PAGE_CAPABILITIES = array( 'read_post', 'read_page', 'edit_post', 'edit_page' );

	/**
	 * The connecting user's ID. Never autoloaded: read only on a verified
	 * cloud request.
	 */
	private const OPTION = 'brawnbase_cloud_read_user';

	/**
	 * What the recorded user must still be able to do: read every author's
	 * content in edit context, drafts and private posts included.
	 */
	private const REQUIRED_CAPABILITY = 'edit_others_posts';

	/**
	 * Core's REST namespace, the only one this applies to.
	 */
	private const CORE_ROUTE_PREFIX = '/wp/v2/';

	/**
	 * The plugin's own REST namespace, whose routes verify their signature
	 * later, at `parse_request` ({@see self::hold_wp_cron_for_a_plugin_route()}).
	 */
	private const PLUGIN_ROUTE_PREFIX = '/brawnbase/v1/';

	/**
	 * Core routes never read as the user, whatever the token: people's details,
	 * the site's settings, its plugins and every application password.
	 */
	private const REFUSED_ROUTE_PATTERN = '#^/wp/v2/(users|settings|plugins)(/|$)#i';

	/**
	 * Core routes a backup reads besides each type's and taxonomy's own.
	 */
	private const DISCOVERY_ROUTES = array( '/wp/v2/types', '/wp/v2/taxonomies' );

	/**
	 * The only query parameters a read may carry: what the cloud's capture
	 * sends (`WpSiteClient`'s `count()` and `paginate()`, the extractor's
	 * `CONTENT_QUERY` and `MEDIA_QUERY`), and plain permalinks' `rest_route`.
	 * The token signs the method and route but not the query, and from
	 * `WP::init()` on every plugin's code runs as the connecting user, so a
	 * token captured before its one use must not carry a parameter some
	 * plugin acts on for an administrator (`security-auditor`, `87.2p`).
	 * `_embed`, `_method`, `_envelope` and `_jsonp` are refused with the rest.
	 */
	private const ALLOWED_QUERY = array( 'rest_route', 'context', 'status', 'per_page', 'page' );

	/**
	 * Verifier errors that refuse the read with their own code (401), never
	 * leaving it to run as a visitor. Two causes:
	 *
	 * - Raised only AFTER a Brawnbase key verified the signature, so the
	 *   token is Brawnbase's: a key id that does not match, a payload missing
	 *   a claim, expired, living longer than the cloud mints, another site,
	 *   another scope, method, route or body, replayed.
	 * - Raised because no signature could be checked: the key set could not
	 *   be fetched, or held no key (`plans/phase_112.md` `112.1m`). Run as a
	 *   visitor, core answered `context=edit` with its own 401, which the
	 *   cloud reads as a revoked credential, telling the owner to reconnect
	 *   over a key fetch that timed out once; with the plugin's code it reads
	 *   a passing miss. The token's payload names this connection's `site_id`
	 *   ({@see self::names_this_site()}, checked before verifying), so it is
	 *   not another plugin's token; the payload is unsigned, so it may be
	 *   anyone's, and an unchecked token reads nothing either way. A
	 *   `site_id` is public (the Image CDN's URLs carry it,
	 *   `Brawnbase_Image_Cdn_Url::build()`), so anyone can meet this refusal:
	 *   it tells them the site's key fetch is failing, and the fetch they
	 *   cause is the one any token naming the site already caused, at most
	 *   once a minute.
	 *
	 * The verifier's other errors leave the request to WordPress, whose
	 * visitor `context=edit` read core refuses, so none captures a quietly
	 * partial backup: `brawnbase_bad_signature` (no cached Brawnbase key
	 * verified it), `brawnbase_malformed_token` (its parts do not decode, so
	 * no key checked it) and `brawnbase_body_unbound` (only a write can raise
	 * it, and a read here is a `GET`, refused as `brawnbase_method_mismatch`
	 * first). A token naming a key the site has not cached yet makes the
	 * verifier fetch the set again first (`plans/phase_112.md` `112.1q`,
	 * `Brawnbase_Signed_Request_Verifier::keys_for_an_unknown_key_id()`), so
	 * a bad signature here names a key the cloud has not published (within
	 * the minute after such a fetch, a token naming another unknown key is a
	 * passing miss instead): never a key change the cloud made by its
	 * runbook. `CloudReadIdentityTest` fails on a code the verifier gains
	 * that is in neither group.
	 */
	private const REFUSED_CODES = array(
		'brawnbase_key_id_mismatch',
		'brawnbase_malformed_payload',
		'brawnbase_expired_token',
		'brawnbase_token_lifetime_too_long',
		'brawnbase_site_mismatch',
		'brawnbase_insufficient_scope',
		'brawnbase_method_mismatch',
		'brawnbase_route_mismatch',
		'brawnbase_body_mismatch',
		'brawnbase_replayed_token',
		// Literals, never `Brawnbase_Signed_Request_Verifier::KEYS_*`: PHP
		// evaluates a class's constants the first time its statics are read,
		// which `filter_determine_current_user()` does before it loads the
		// verifier, so naming the verifier's class here was a fatal on every
		// signed request (the backup harness, 2026-11-29). The test that every
		// verifier code is in a group catches a rename instead.
		'brawnbase_signing_keys_unavailable',
		'brawnbase_signing_keys_unprovisioned',
	);

	/**
	 * Whether this request's token has been looked at. A token's nonce is
	 * claimed when it verifies, so a second `determine_current_user` on the
	 * same request (`serve_request()` asks again when no user was found)
	 * must reuse the answer, never verify again and fail as a replay.
	 *
	 * @var bool
	 */
	private static bool $decided = false;

	/**
	 * The read in progress: the route it was verified for, the connecting
	 * user it runs as, the user to put back, and whether
	 * `rest_authentication_errors` has bound it to the request WordPress
	 * dispatches. `null` when nothing is elevated.
	 *
	 * @var array{route: string, user: int, previous: int, bound: bool, readable: bool}|null
	 */
	private static ?array $elevated = null;

	/**
	 * {@see self::is_administrative()}'s answers for the read in progress, by
	 * capability, so a collection read's many `current_user_can()` checks
	 * scan the taxonomies and roles once per capability rather than once per
	 * check. Emptied when a read is elevated or drops, and when a taxonomy
	 * registers mid-read (its term capabilities change the answers).
	 *
	 * @var array<string, bool>
	 */
	private static array $administrative = array();

	/**
	 * Why this request's Brawnbase token was refused, returned to WordPress
	 * on `rest_authentication_errors`. `null` when nothing was refused.
	 *
	 * @var WP_Error|null
	 */
	private static ?WP_Error $refusal = null;

	/**
	 * Records the user who just completed the connection, as the identity
	 * the cloud reads core content as.
	 *
	 * @param int $user_id The connecting user (`manage_options`, checked by the handshake).
	 */
	public static function record( int $user_id ): void {
		update_option( self::OPTION, $user_id, false );
	}

	/**
	 * Forgets the identity, with the connection it belonged to.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * `determine_current_user` callback, after core's own (priority 20); see
	 * the class docblock.
	 *
	 * @param int|false $user_id The user an earlier callback determined, or `false`.
	 * @return int|false
	 */
	public static function filter_determine_current_user( $user_id ) {
		if ( self::$decided ) {
			return null !== self::$elevated ? self::$elevated['user'] : $user_id;
		}

		// Never authenticate twice, as core's own callbacks do not.
		if ( ! empty( $user_id ) ) {
			return $user_id;
		}

		$read = self::requested_read();

		if ( null === $read ) {
			return $user_id;
		}

		// The connection library loads on `plugins_loaded`. A plugin asking
		// for the current user before then gets no one, and WordPress keeps
		// that answer, so `boot()` has it ask again
		// (`ask_again_if_answered_anonymous()`).
		if ( ! class_exists( Store::class ) ) {
			return $user_id;
		}

		if ( ! self::names_this_site( $read['token'] ) ) {
			return $user_id;
		}

		self::$decided = true;

		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-signed-request-verifier.php';

		$request = new WP_REST_Request( 'GET', $read['route'] );
		$request->set_header( 'authorization', 'Bearer ' . $read['token'] );
		$request->set_body( WP_REST_Server::get_raw_data() );

		$verified = Brawnbase_Signed_Request_Verifier::verify( $read['token'], $request );

		if ( is_wp_error( $verified ) ) {
			if ( in_array( $verified->get_error_code(), self::REFUSED_CODES, true ) ) {
				$verified->add_data( array( 'status' => 401 ) );
				self::refuse( $verified );
			}

			return $user_id;
		}

		// `plans/phase_112.md` `112.6d`: a request the cloud signed never runs
		// WP-Cron.
		Brawnbase_Signed_Request_Verifier::keep_wp_cron_off();

		// `plans/phase_94.md` `94.1`: a network's content is never read for a
		// backup. Refused, never run anonymously: a read as a visitor would
		// quietly capture only what is public, and the backup would look whole.
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-multisite-guard.php';

		if ( Brawnbase_Multisite_Guard::applies() ) {
			self::refuse( Brawnbase_Multisite_Guard::refusal() );

			return $user_id;
		}

		if ( 1 === preg_match( self::REFUSED_ROUTE_PATTERN, $read['route'] ) ) {
			self::refuse( self::route_refused() );

			return $user_id;
		}

		if ( ! $read['query_allowed'] ) {
			self::refuse( new WP_Error( 'brawnbase_query_refused', 'Brawnbase does not read with these parameters.', array( 'status' => 403 ) ) );

			return $user_id;
		}

		$connecting_user_id = (int) get_option( self::OPTION, 0 );
		$user               = $connecting_user_id > 0 ? get_userdata( $connecting_user_id ) : false;

		if ( false === $user || ! user_can( $user, self::REQUIRED_CAPABILITY ) ) {
			self::refuse( new WP_Error( 'brawnbase_read_identity_unavailable', 'The WordPress user who connected this site can no longer read its content. Reconnect Brawnbase.', array( 'status' => 403 ) ) );

			return $user_id;
		}

		self::$elevated       = array(
			'route'    => $read['route'],
			'user'     => $user->ID,
			'previous' => (int) $user_id,
			'bound'    => false,
			'readable' => false,
		);
		self::$administrative = array();

		add_filter( 'user_has_cap', array( __CLASS__, 'filter_user_has_cap' ), PHP_INT_MAX, 4 );
		add_action( 'registered_taxonomy', array( __CLASS__, 'forget_administrative' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'confirm_readable_route' ), PHP_INT_MIN );
		add_action( 'parse_request', array( __CLASS__, 'confirm_parsed_route' ), PHP_INT_MIN );
		add_action( 'wp', array( __CLASS__, 'drop_unserved_read' ), PHP_INT_MIN );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'filter_rest_authentication_errors' ), PHP_INT_MAX );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'restore_previous_user' ), PHP_INT_MIN, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'restore_previous_user' ), PHP_INT_MIN, 3 );

		return $user->ID;
	}

	/**
	 * `wp_loaded`, priority 19, for a request carrying a Bearer token
	 * (`Brawnbase_Plugin::boot()`): under `ALTERNATE_WP_CRON`, a `GET` to a
	 * `brawnbase/v1` route whose token names this site runs no WP-Cron
	 * (`plans/phase_112.md` `112.6d`, `/code-review high`).
	 *
	 * With that constant, core's `wp_cron()` adds `_wp_cron()` to `wp_loaded`
	 * at priority 20, and for a `GET` its `spawn_cron()` redirects the request
	 * and runs `wp-cron.php` inside it, a due restore tick included. A
	 * `brawnbase/v1` route verifies its signature at `parse_request`, after
	 * that, so {@see Brawnbase_Signed_Request_Verifier::keep_wp_cron_off()}
	 * comes too late for it. So this takes `_wp_cron()` off before the
	 * signature is checked. That is safe: a request that only claims to be
	 * signed declines only its own run of WP-Cron, as any request already
	 * can by being a `POST`, and the next visitor's `GET` runs it.
	 */
	public static function hold_wp_cron_for_a_plugin_route(): void {
		$header = Brawnbase_Plugin::authorization_header();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		// A `GET` only, as core's `spawn_cron()` tests it.
		if ( null === $header || ! str_starts_with( $header, 'Bearer ' ) || ! self::is_front_controller() || 'GET' !== $method ) {
			return;
		}

		$route = self::requested_route();

		if ( null === $route || 0 !== stripos( $route, self::PLUGIN_ROUTE_PREFIX ) ) {
			return;
		}

		if ( ! class_exists( Store::class ) || ! self::names_this_site( substr( $header, strlen( 'Bearer ' ) ) ) ) {
			return;
		}

		remove_action( 'wp_loaded', '_wp_cron', 20 );
	}

	/**
	 * Called from `Brawnbase_Plugin::boot()` on `plugins_loaded`, once the
	 * connection library has loaded, for a request carrying a Bearer token:
	 * if WordPress already answered "who is the user" with no one, before
	 * this plugin's callback could look at the token (an mu-plugin or an
	 * earlier plugin asked as it loaded, or before the connection library
	 * loaded), forget that answer so `WP::init()` asks again, before `init`
	 * and `rest_api_init`. WordPress keeps its first answer otherwise, and
	 * the read would wait for `serve_request()`, after `rest_api_init`: the
	 * defect `87.2p` fixes. Only an anonymous answer is forgotten, as
	 * `WP_REST_Server::serve_request()` itself does, and only for a request
	 * that asks for a read.
	 */
	public static function ask_again_if_answered_anonymous(): void {
		global $current_user;

		if ( ! self::$decided && $current_user instanceof WP_User && ! $current_user->exists() && null !== self::requested_read() ) {
			$current_user = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core's own idiom for an anonymous answer it should ask again (`WP_REST_Server::serve_request()`).
		}
	}

	/**
	 * `wp_loaded` callback, first in line: every post type and taxonomy is
	 * registered by now, so the verified route is checked against them before
	 * WordPress parses the request and loads the REST server.
	 */
	public static function confirm_readable_route(): void {
		if ( null === self::$elevated ) {
			return;
		}

		if ( ! self::is_readable_route( self::$elevated['route'] ) ) {
			self::drop_elevation();
			self::refuse( self::route_refused() );

			return;
		}

		self::$elevated['readable'] = true;
	}

	/**
	 * `parse_request` callback, first in line, before `rest_api_loaded()`
	 * loads the REST server: the route WordPress parsed must be the verified
	 * one. WordPress reads the request its own way (`$_POST` before `$_GET`
	 * before the permalink, its own rewrite rules, a host's own routing), and
	 * where it disagrees, or parsed no REST route at all, the read is dropped
	 * before any REST hook runs. So is a read WordPress will not serve as REST
	 * because a plugin unhooked `rest_api_loaded()`.
	 *
	 * @param WP $wp The request WordPress parsed.
	 */
	public static function confirm_parsed_route( WP $wp ): void {
		if ( null === self::$elevated ) {
			return;
		}

		$route = $wp->query_vars['rest_route'] ?? null;

		// A plugin that turns REST off by unhooking `rest_api_loaded()` leaves
		// WordPress to build the front end's main query next, as the user.
		if ( false === has_action( 'parse_request', 'rest_api_loaded' ) || ! is_string( $route ) || '' === $route || self::normalised_route( $route ) !== self::$elevated['route'] ) {
			self::drop_elevation();
			self::refuse( self::route_refused() );
		}
	}

	/**
	 * `wp` callback, first in line. A REST request ends inside
	 * `parse_request`, so reaching `wp` means WordPress is serving something
	 * else (a plugin skipped `parse_request` with `do_parse_request`, say),
	 * and none of it runs as the connecting user.
	 */
	public static function drop_unserved_read(): void {
		if ( null !== self::$elevated ) {
			self::drop_elevation();
		}
	}

	/**
	 * `rest_authentication_errors` callback, last in line: returns a refusal,
	 * and binds an elevated read to the request WordPress is about to
	 * dispatch, or drops it. Last, not first, because WordPress may only
	 * determine the user inside this filter (core's cookie check asks), and a
	 * callback added then at a later priority still runs.
	 *
	 * @param mixed $result An earlier callback's answer: `null`, `true` or a `WP_Error`.
	 * @return mixed
	 */
	public static function filter_rest_authentication_errors( $result ) {
		if ( null !== self::$elevated && ! self::$elevated['bound'] ) {
			$route = self::dispatched_route();

			// Checked again only when `wp_loaded` had passed before the read
			// was elevated (WordPress first asked in `serve_request()`).
			if ( null === $route || $route !== self::$elevated['route'] || ! ( self::$elevated['readable'] || self::is_readable_route( $route ) ) ) {
				self::drop_elevation();
				self::refuse( self::route_refused() );
			} else {
				self::$elevated['bound'] = true;
			}
		}

		if ( null !== self::$refusal && ! is_wp_error( $result ) ) {
			return self::$refusal;
		}

		return $result;
	}

	/**
	 * `rest_request_after_callbacks` / `rest_post_dispatch` callback, first in
	 * line: puts back the user a bound read replaced, once the verified
	 * route's own callback has run, whichever of the two runs first. A
	 * request dispatched internally before it (on `rest_api_init`, say) is a
	 * different route and leaves the read as it is.
	 *
	 * @param mixed                $response The response, passed through untouched.
	 * @param mixed                $handler  The route's handler, or the server.
	 * @param WP_REST_Request|null $request  The request that was dispatched.
	 * @return mixed
	 */
	public static function restore_previous_user( $response, $handler = null, $request = null ) {
		unset( $handler );

		if ( null !== self::$elevated && self::$elevated['bound'] && $request instanceof WP_REST_Request && $request->get_route() === self::$elevated['route'] ) {
			self::drop_elevation();
		}

		return $response;
	}

	/**
	 * The REST read this request asks for, read from the request itself:
	 * `null` unless it is a `GET` of a route under `/wp/v2/` carrying a Bearer
	 * token.
	 *
	 * @return array{route: string, token: string, query_allowed: bool}|null
	 */
	private static function requested_read(): ?array {
		$header = Brawnbase_Plugin::authorization_header();

		// The cheap tests first: this runs on every request carrying an
		// `Authorization` header, a site behind HTTP Basic auth included.
		if ( null === $header || ! str_starts_with( $header, 'Bearer ' ) || ! self::is_front_controller() || ! self::is_plain_get() ) {
			return null;
		}

		$route = self::requested_route();

		if ( null === $route || 0 !== stripos( $route, self::CORE_ROUTE_PREFIX ) ) {
			return null;
		}

		return array(
			'route'         => $route,
			'token'         => substr( $header, strlen( 'Bearer ' ) ),
			'query_allowed' => array() === array_diff( array_map( 'strval', array_keys( $_GET ) ), self::ALLOWED_QUERY ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the keys only, against a fixed list.
		);
	}

	/**
	 * The REST route WordPress will serve this request, read before it parses
	 * the request: `rest_route` from the query first, which WordPress prefers
	 * to the permalink, then the REST prefix in the path, with or without
	 * `index.php/`, below the site's home path. `null` when it is not a REST
	 * request.
	 */
	private static function requested_route(): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- a server-to-server read authenticated by its signed token; the route is compared exactly with the signed one, never output or stored.
		if ( isset( $_GET['rest_route'] ) ) {
			return is_string( $_GET['rest_route'] ) ? self::normalised_route( wp_unslash( $_GET['rest_route'] ) ) : null;
		}

		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		// phpcs:enable

		$path      = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$home_path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		// As `WP::parse_request()` strips it: case-insensitively, and only
		// when the path starts with it (a proxy may have removed it already).
		if ( '' !== $home_path && 1 === preg_match( '|^' . preg_quote( $home_path, '|' ) . '|i', $path ) ) {
			$path = ltrim( substr( $path, strlen( $home_path ) ), '/' );
		}

		if ( str_starts_with( $path, 'index.php/' ) ) {
			$path = substr( $path, strlen( 'index.php/' ) );
		}

		$prefix = rest_get_url_prefix();

		if ( $path !== $prefix && ! str_starts_with( $path, $prefix . '/' ) ) {
			return null;
		}

		return self::normalised_route( '/' . urldecode( ltrim( substr( $path, strlen( $prefix ) ), '/' ) ) );
	}

	/**
	 * A route as `rest_api_loaded()` hands it to the server: no trailing
	 * slash, and `/` for none.
	 *
	 * @param string $route The raw route.
	 */
	private static function normalised_route( string $route ): string {
		$route = untrailingslashit( $route );

		return '' === $route ? '/' : $route;
	}

	/**
	 * The route `rest_api_loaded()` passed to `serve_request()`, from the
	 * query WordPress parsed; `null` when it parsed none.
	 */
	private static function dispatched_route(): ?string {
		$route = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof WP ? ( $GLOBALS['wp']->query_vars['rest_route'] ?? null ) : null;

		return is_string( $route ) && '' !== $route ? self::normalised_route( $route ) : null;
	}

	/**
	 * Whether WordPress is serving the request through its front controller,
	 * `index.php`, the only entry point that serves REST. `admin-ajax.php`,
	 * `admin-post.php`, `wp-cron.php`, `wp-login.php` and `xmlrpc.php` never
	 * reach `parse_request`, so a read elevated there would run their whole
	 * request, `admin_init` included, as the connecting user, with none of
	 * the checks after this one (`/code-review high`, `87.2p`). `$pagenow`
	 * is set by `wp-includes/vars.php` before any plugin loads.
	 */
	private static function is_front_controller(): bool {
		return ! is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			&& ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& 'index.php' === ( $GLOBALS['pagenow'] ?? null );
	}

	/**
	 * Whether the request is a `GET` and nothing else: no `_method` or
	 * `X-HTTP-Method-Override` (which turn a `POST` into whatever it names, a
	 * `GET` included), no form fields and no body. A `GET` token signs no
	 * body (`body_sha256` is null), so a body is never the cloud's: it would
	 * fill `$_POST` for every plugin's `init`, or REST's own parameters,
	 * while the request ran as the connecting user (`/code-review high`,
	 * `87.2p`).
	 */
	private static function is_plain_get(): bool {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- compared with 'GET' and checked for presence only; nothing is read from them.
		return 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' )
			&& ! isset( $_GET['_method'] )
			&& ! isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] )
			&& array() === $_POST
			&& '' === WP_REST_Server::get_raw_data();
		// phpcs:enable
	}

	/**
	 * Puts back the user the read replaced, and stops checking it.
	 */
	private static function drop_elevation(): void {
		if ( null === self::$elevated ) {
			return;
		}

		$previous       = self::$elevated['previous'];
		self::$elevated = null;
		wp_set_current_user( $previous );

		remove_action( 'wp_loaded', array( __CLASS__, 'confirm_readable_route' ), PHP_INT_MIN );
		remove_action( 'parse_request', array( __CLASS__, 'confirm_parsed_route' ), PHP_INT_MIN );
		remove_action( 'wp', array( __CLASS__, 'drop_unserved_read' ), PHP_INT_MIN );
		remove_filter( 'rest_request_after_callbacks', array( __CLASS__, 'restore_previous_user' ), PHP_INT_MIN );
		remove_filter( 'rest_post_dispatch', array( __CLASS__, 'restore_previous_user' ), PHP_INT_MIN );
		remove_filter( 'user_has_cap', array( __CLASS__, 'filter_user_has_cap' ), PHP_INT_MAX );
		remove_action( 'registered_taxonomy', array( __CLASS__, 'forget_administrative' ) );
		self::forget_administrative();
	}

	/**
	 * Empties {@see self::$administrative}: on `registered_taxonomy` while a
	 * read is elevated, and when it drops.
	 */
	public static function forget_administrative(): void {
		self::$administrative = array();
	}

	/**
	 * `user_has_cap` filter, only while a read is elevated: the connecting
	 * user holds none of {@see self::DENIED_CAPABILITIES}. Last, so no other
	 * plugin's filter gives one back.
	 *
	 * @param mixed $allcaps The user's capabilities so far: an array from core, whatever another filter returned.
	 * @param mixed $caps    The primitive capabilities asked for (unused).
	 * @param mixed $args    The `has_cap()` arguments: the capability asked, the user's id, then any object id.
	 * @param mixed $user    The user asked about: a `WP_User` from core.
	 * @return mixed
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- the filter's signature.
		if ( null === self::$elevated || ! is_array( $allcaps ) || ! $user instanceof WP_User || self::$elevated['user'] !== $user->ID ) {
			return $allcaps;
		}

		// The user's own answer, kept for these checks only, for whatever
		// core and its filters map the Privacy Policy's capability to.
		$kept = self::reads_privacy_policy_page( $args )
			? map_meta_cap( 'manage_privacy_options', $user->ID )
			: array();

		foreach ( self::DENIED_CAPABILITIES as $capability ) {
			if ( ! in_array( $capability, $kept, true ) ) {
				$allcaps[ $capability ] = false;
			}
		}

		// What the list cannot name: the role names and legacy user levels
		// `has_cap()` also answers, and other plugins' own administrative
		// capabilities, matched by shape (`manage_woocommerce`,
		// `wpseo_manage_options`, `gravityforms_edit_settings`).
		$term_caps = null;

		foreach ( array_keys( $allcaps ) as $capability ) {
			if ( ! is_string( $capability ) ) {
				continue;
			}

			if ( ! isset( self::$administrative[ $capability ] ) ) {
				$term_caps                         ??= self::taxonomy_capabilities();
				self::$administrative[ $capability ] = self::is_administrative( $capability, $term_caps );
			}

			if ( self::$administrative[ $capability ] && ! in_array( $capability, $kept, true ) ) {
				$allcaps[ $capability ] = false;
			}
		}

		return $allcaps;
	}

	/**
	 * Whether a `has_cap()` call reads or edits the site's Privacy Policy page
	 * ({@see self::PRIVACY_POLICY_PAGE_CAPABILITIES}), its object resolved as
	 * `map_meta_cap()` resolves it: a post or a post id, a revision counting
	 * as its parent.
	 *
	 * @param mixed $args The `has_cap()` arguments.
	 */
	private static function reads_privacy_policy_page( $args ): bool {
		if ( ! is_array( $args ) || ! isset( $args[0], $args[2] ) || ! in_array( $args[0], self::PRIVACY_POLICY_PAGE_CAPABILITIES, true ) ) {
			return false;
		}

		$page = (int) get_option( 'wp_page_for_privacy_policy' );

		// A post or a positive numeric id only, stricter than core, which
		// casts anything; and never `get_post()` of an empty id, which answers
		// the global post (an orphaned revision has no parent).
		if ( 0 === $page || ! ( $args[2] instanceof WP_Post || ( is_numeric( $args[2] ) && (int) $args[2] > 0 ) ) ) {
			return false;
		}

		$post = get_post( $args[2] instanceof WP_Post ? $args[2] : (int) $args[2] );

		if ( $post instanceof WP_Post && 'revision' === $post->post_type ) {
			$post = $post->post_parent > 0 ? get_post( $post->post_parent ) : null;
		}

		return $post instanceof WP_Post && $page === $post->ID;
	}

	/**
	 * Whether a capability the user holds is administration by its shape: a
	 * role's name, a user level above 0, a `manage_` capability that is no
	 * taxonomy's own (`manage_categories` stays, since a backup's
	 * edit-context reads need it), or a plugin's options or settings.
	 *
	 * @param string             $capability The capability.
	 * @param array<string, int> $term_caps  Every taxonomy's own capabilities, as keys.
	 */
	public static function is_administrative( string $capability, array $term_caps ): bool {
		if ( isset( $term_caps[ $capability ] ) ) {
			return false;
		}

		if ( null !== wp_roles()->get_role( $capability ) ) {
			return true;
		}

		if ( 1 === preg_match( '/^level_([1-9]|10)$/', $capability ) ) {
			return true;
		}

		return str_starts_with( $capability, 'manage_' ) || str_ends_with( $capability, '_options' ) || str_ends_with( $capability, '_settings' );
	}

	/**
	 * Every registered taxonomy's term capabilities, as keys.
	 *
	 * @return array<string, int>
	 */
	private static function taxonomy_capabilities(): array {
		$caps = array();

		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			foreach ( (array) $taxonomy->cap as $capability ) {
				if ( is_string( $capability ) ) {
					$caps[ $capability ] = 1;
				}
			}
		}

		return $caps;
	}

	/**
	 * Holds a refusal for `rest_authentication_errors` to return.
	 *
	 * @param WP_Error $error Why the read was refused.
	 */
	private static function refuse( WP_Error $error ): void {
		self::$refusal = $error;

		// Adding the same callback at the same priority again is a no-op.
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'filter_rest_authentication_errors' ), PHP_INT_MAX );
	}

	/**
	 * The refusal of a route a backup does not read.
	 */
	private static function route_refused(): WP_Error {
		return new WP_Error( 'brawnbase_route_refused', 'Brawnbase does not read this route.', array( 'status' => 403 ) );
	}

	/**
	 * Whether a token's payload, before any signature check, names this
	 * site: a cheap test that keeps another plugin's Bearer token from
	 * reaching the verifier's network fetch of the key set.
	 *
	 * @param string $token The raw Bearer token.
	 */
	private static function names_this_site( string $token ): bool {
		$payload_part = explode( '.', $token, 2 )[0];
		$remainder    = strlen( $payload_part ) % 4;
		$json         = base64_decode( strtr( $payload_part . ( 0 === $remainder ? '' : str_repeat( '=', 4 - $remainder ) ), '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading a signed protocol token's payload, not obfuscation.
		$payload      = false === $json ? null : json_decode( $json, true );

		// The payload first: reading the connection decrypts the stored
		// credential, which a token naming no site never needs.
		if ( ! is_array( $payload ) || ! is_string( $payload['site_id'] ?? null ) ) {
			return false;
		}

		$connection = Store::get();

		return null !== $connection && hash_equals( $connection['site_id'], $payload['site_id'] );
	}

	/**
	 * Whether `$route` is one a backup reads: `types`, `taxonomies`, or the
	 * REST base, in core's namespace, of a post type or taxonomy shown in
	 * REST, with anything under it (an item, its revisions).
	 *
	 * @param string $route The request's REST route.
	 */
	private static function is_readable_route( string $route ): bool {
		if ( in_array( $route, self::DISCOVERY_ROUTES, true ) ) {
			return true;
		}

		$objects = array_merge(
			array_values( get_post_types( array( 'show_in_rest' => true ), 'objects' ) ),
			array_values( get_taxonomies( array( 'show_in_rest' => true ), 'objects' ) )
		);

		foreach ( $objects as $object ) {
			$namespace = is_string( $object->rest_namespace ?? null ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2';
			$base      = is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $object->name;
			$prefix    = '/' . $namespace . '/' . $base;

			if ( 'wp/v2' === $namespace && ( $route === $prefix || str_starts_with( $route, $prefix . '/' ) ) ) {
				return true;
			}
		}

		return false;
	}
}
