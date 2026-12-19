<?php
/**
 * Verifies the cloud→site Ed25519-signed bearer token.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WP-side half of `docs/adr/0007`'s 2026-07-31 amendment: a signed
 * ASSERTION from Brawnbase's platform-wide Ed25519 keypair, verified here
 * against the PUBLIC key fetched once from the unauthenticated, well-known
 * `GET /api/wp-connect/signing-keys` endpoint — never a stored per-site
 * secret. This is the `permission_callback` every `brawnbase/v1` REST route
 * this plugin registers uses; `Modules\WpConnect\Public\OutboundTokenIssuer`'s
 * own docblock names this class ("session 4.10") as the consumer that closes
 * the loop it opens.
 *
 * Reproduces `Ed25519OutboundTokenIssuer::issueFor()`/`base64UrlEncode()`
 * exactly, in reverse — a mismatch in either the token format or the
 * base64url alphabet here would silently reject every real Brawnbase
 * request, so this is intentionally a literal mirror of the cloud-side
 * implementation, not a reinterpretation of the wire contract.
 */
final class Brawnbase_Signed_Request_Verifier {

	private const SIGNING_KEYS_TRANSIENT = 'brawnbase_signing_keys';

	/**
	 * When a fetched public key set is refreshed. The cloud changes its key
	 * by publishing the next one beside the current one at least
	 * `SIGNING_KEYS_TTL` before it signs with it (`plans/phase_112.md`
	 * `112.1q`), so a set refreshed on this schedule holds the next key
	 * before any token names it. A token naming a key the set lacks fetches
	 * it again sooner ({@see self::keys_for_an_unknown_key_id()}), for the
	 * change that cannot wait: a leaked key.
	 */
	private const SIGNING_KEYS_REFRESH_AFTER = DAY_IN_SECONDS;

	/**
	 * How long a fetched key set may still be used: a day past its refresh,
	 * so a refresh that fails (a network blip, the cloud briefly down) keeps
	 * verifying Brawnbase's own requests with the set it has, instead of
	 * refusing them. A key the cloud has rotated out is trusted at most this
	 * day longer, and only while the site cannot reach the cloud. The cloud
	 * publishes a next key this long ahead of signing with it, and
	 * `Tests\Unit\WpConnect\WpPluginSigningKeysLeadMirrorTest` fails when
	 * the two drift.
	 */
	private const SIGNING_KEYS_TTL = 2 * DAY_IN_SECONDS;

	/**
	 * When the cached key set is due for a refresh, as a Unix time. Absent,
	 * the cached set counts as fresh: a set cached before this option existed
	 * is used until its transient expires.
	 */
	private const SIGNING_KEYS_REFRESH_OPTION = 'brawnbase_signing_keys_refresh_after';

	private const SIGNING_KEYS_FAILED_TRANSIENT = 'brawnbase_signing_keys_failed';

	/**
	 * Why a key set could not be had: it could not be fetched, or held no
	 * key. Codes the cloud reads by name
	 * (`BrawnbasePluginRoutes::SIGNING_KEYS_MISS_CODES`) and
	 * `Brawnbase_Cloud_Read_Identity::REFUSED_CODES` names as literals, since
	 * that class must load before this one.
	 */
	public const KEYS_UNAVAILABLE = 'brawnbase_signing_keys_unavailable';

	public const KEYS_UNPROVISIONED = 'brawnbase_signing_keys_unprovisioned';

	/**
	 * Held while one request refreshes the key set, so the others arriving
	 * meanwhile use the set they have. An option, claimed with `add_option()`,
	 * for the reason `Brawnbase_Credential_Rotator::acquire_lock()` gives; a
	 * transient read and then set let every request in the same instant
	 * through. Honoured for `SIGNING_KEYS_FAILED_TTL`, well above the fetch's
	 * 10 s timeout, so a request that dies mid-refresh cannot hold it.
	 */
	private const SIGNING_KEYS_REFRESH_CLAIM_OPTION = 'brawnbase_signing_keys_refresh_claim';

	/**
	 * How long a failed key fetch is remembered. The keys are fetched before
	 * any token is checked, so without it every anonymous request carrying a
	 * two-part Bearer token made a connected site call the cloud while the key
	 * endpoint was down, each a blocking request of up to its timeout. A
	 * minute bounds that to one call a minute and delays recovery by no more.
	 */
	private const SIGNING_KEYS_FAILED_TTL = MINUTE_IN_SECONDS;

	/**
	 * How long one fetch of the key set may take.
	 */
	private const SIGNING_KEYS_FETCH_TIMEOUT = 10;

	/**
	 * Held while one request fetches the key set again for a token naming a
	 * key the set lacks (`plans/phase_112.md` `112.1q`), so the requests
	 * arriving meanwhile neither fetch it too nor take the set they read
	 * before it as final. Claimed and released as the refresh claim is.
	 */
	private const SIGNING_KEYS_UNKNOWN_KID_CLAIM_OPTION = 'brawnbase_signing_keys_unknown_kid_claim';

	/**
	 * When the key set was last fetched again for a token naming a key the
	 * set lacked, so a stream of such tokens fetches it at most once a
	 * minute. Only those fetches count: a daily refresh just before the
	 * cloud changes its key must not keep the site from fetching the new one.
	 */
	private const SIGNING_KEYS_UNKNOWN_KID_FETCHED_OPTION = 'brawnbase_signing_keys_unknown_kid_fetched_at';

	/**
	 * The scope every route this plugin registers requires the token to carry.
	 *
	 * `docs/adr/0007`'s amendment requires the cloud→site direction be gated by
	 * the same `CredentialScope` vocabulary the WP→cloud direction already uses;
	 * this is the WP-side half of that. The literal rather than a shared
	 * constant because the cloud's enum is not importable here — the value is
	 * wire protocol, and a drift between the two sides fails closed (401).
	 */
	private const REQUIRED_SCOPE = 'backup:access';

	/**
	 * The longest a token the cloud mints is valid for: its
	 * `wpconnect.outbound_token_ttl_seconds`, mirrored here because the
	 * cloud's config is not readable from the site. A token claiming a later
	 * `exp` was not minted for one request, so it is refused, which bounds how
	 * long a token that leaked before use stays good, and how long its nonce
	 * claim is kept (`plans/phase_112.md` `112.1`, audit F8).
	 * `Tests\Unit\WpConnect\WpPluginTokenLifetimeMirrorTest` fails when the two
	 * drift.
	 */
	public const MAX_TOKEN_LIFETIME_SECONDS = 300;

	/**
	 * Each nonce claim's option name starts with this ({@see self::is_replay()}),
	 * and its value is the token's `exp`. A restore's switch carries the
	 * unexpired claims into the restored options table
	 * ({@see Brawnbase_Restore_Staged_Tables::carry_nonce_claims()}).
	 */
	public const NONCE_OPTION_PREFIX = 'brawnbase_nonce_';

	/**
	 * How far this server's clock may run behind the cloud's before a fresh
	 * token reads as expiring too late. Shared hosts drift; a minute covers
	 * the drift NTP leaves without widening the window meaningfully.
	 */
	public const CLOCK_SKEW_SECONDS = 60;

	/**
	 * Verifies a raw `Authorization: Bearer` token value **against the request
	 * it was presented on**. Returns the decoded payload on success, or a
	 * `WP_Error` describing exactly why it failed — every failure is a 401, so
	 * the distinction is for debugging (Query Monitor / `WP_DEBUG_LOG`), never
	 * shown to an unauthenticated caller verbatim.
	 *
	 * **`$request` is not optional, and that is the point.** A token used to
	 * assert only "this is Brawnbase, acting for site X" — which authenticated
	 * every one of the six routes registered here equally, because they share
	 * one `permission_callback`. A token captured before its single legitimate
	 * use could therefore be aimed at a more dangerous route than the one it
	 * was minted for: a `GET /page-builder/{id}` read redirected into a
	 * `POST /restore/item` write with an attacker-chosen body. The token now
	 * names its own method, route and body, and this method refuses it
	 * anywhere else.
	 *
	 * @param string          $token   The raw token value (without the `Bearer ` prefix).
	 * @param WP_REST_Request $request The request the token is being presented on.
	 * @return array{site_id: string, exp: int, nonce: string}|WP_Error
	 */
	public static function verify( string $token, WP_REST_Request $request ) {
		$parts = explode( '.', $token, 2 );

		if ( 2 !== count( $parts ) ) {
			return new WP_Error( 'brawnbase_malformed_token', 'Malformed signed request token.' );
		}

		list( $payload_part, $signature_part ) = $parts;

		$payload_json = self::base64_url_decode( $payload_part );
		$signature    = self::base64_url_decode( $signature_part );

		if ( false === $payload_json || false === $signature ) {
			return new WP_Error( 'brawnbase_malformed_token', 'Malformed signed request token.' );
		}

		// A site that never connected sends Brawnbase nothing (WordPress.org
		// Guideline 7), so it refuses before the key fetch below: otherwise any
		// anonymous caller with a two-part Bearer token made this site call the
		// cloud. It answers exactly as a bad signature does, so an anonymous
		// caller cannot tell a connected site from one that is not (the
		// multisite refusal keeps the same rule). The connection is read once,
		// here, for the site check below.
		$connection = Store::get();

		if ( null === $connection ) {
			return new WP_Error( 'brawnbase_bad_signature', 'Signed request signature does not verify against any known Brawnbase signing key.' );
		}

		$keys_fetched_now = false;
		$keys             = self::signing_keys( $keys_fetched_now );

		if ( is_wp_error( $keys ) ) {
			return $keys;
		}

		$verified_kid = self::verifying_key_id( $payload_json, $signature, $keys );

		// A set this request has just fetched holds every key the cloud
		// publishes: fetching it again for the same token finds nothing new.
		if ( null === $verified_kid && ! $keys_fetched_now ) {
			$fetched = self::keys_for_an_unknown_key_id( $payload_json, $keys );

			if ( is_wp_error( $fetched ) ) {
				return $fetched;
			}

			$verified_kid = null === $fetched ? null : self::verifying_key_id( $payload_json, $signature, $fetched );
		}

		if ( null === $verified_kid ) {
			return new WP_Error( 'brawnbase_bad_signature', 'Signed request signature does not verify against any known Brawnbase signing key.' );
		}

		$payload = json_decode( $payload_json, true );

		if ( ! self::payload_is_well_formed( $payload ) ) {
			// Its own code, not the unchecked token's: a Brawnbase key signed
			// this payload, so `Brawnbase_Cloud_Read_Identity` refuses it
			// rather than run it as a visitor (`plans/phase_112.md` `112.1m`).
			return new WP_Error( 'brawnbase_malformed_payload', 'Malformed signed request payload.' );
		}

		// The `kid` claim must name the key that actually verified the
		// signature. Checked AFTER verification rather than used to select the
		// key beforehand, deliberately: selecting on an unverified claim means
		// reading attacker-controlled bytes to decide which key to trust, and
		// while that is safe in isolation (the wrong key simply fails), this
		// ordering needs no such argument — nothing here reads a claim until
		// the signature over all of them has already been checked.
		if ( ! hash_equals( $payload['kid'], $verified_kid ) ) {
			return new WP_Error( 'brawnbase_key_id_mismatch', 'Signed request token names a different signing key than the one that signed it.' );
		}

		if ( $payload['exp'] < time() ) {
			return new WP_Error( 'brawnbase_expired_token', 'Signed request token has expired.' );
		}

		if ( $payload['exp'] > time() + self::MAX_TOKEN_LIFETIME_SECONDS + self::CLOCK_SKEW_SECONDS ) {
			return new WP_Error( 'brawnbase_token_lifetime_too_long', 'Signed request token expires later than any token the cloud mints.' );
		}

		// The signing key is platform-wide, not per-site (docs/adr/0007) — a
		// validly-signed token minted for a DIFFERENT connected site must not
		// authenticate against this one, or a leaked/replayed token for site
		// B would impersonate Brawnbase against site A.
		if ( ! hash_equals( $connection['site_id'], $payload['site_id'] ) ) {
			return new WP_Error( 'brawnbase_site_mismatch', 'Signed request token was not issued for this site.' );
		}

		if ( ! in_array( self::REQUIRED_SCOPE, $payload['scopes'], true ) ) {
			return new WP_Error( 'brawnbase_insufficient_scope', 'Signed request token does not carry the required scope.' );
		}

		$binding_error = self::request_matches_binding( $payload, $request );

		if ( is_wp_error( $binding_error ) ) {
			return $binding_error;
		}

		// LAST, deliberately: claiming the nonce is a WRITE, and every check
		// above is a pure read. Claiming before them would let a token that is
		// about to be rejected (wrong route, wrong site, expired) still burn
		// its own nonce — so a legitimate retry carrying that same token would
		// then fail as a replay, turning any rejected request into a denial of
		// the real one.
		if ( self::is_replay( $payload['nonce'], $payload['exp'] ) ) {
			return new WP_Error( 'brawnbase_replayed_token', 'Signed request token has already been used.' );
		}

		return array(
			'site_id' => $payload['site_id'],
			'exp'     => $payload['exp'],
			'nonce'   => $payload['nonce'],
		);
	}

	/**
	 * Whether the decoded payload carries every claim, of every type, that
	 * `verify()` goes on to rely on.
	 *
	 * Checked as one gate before any claim is read so that a token missing a
	 * newer claim is rejected as malformed rather than silently skipping the
	 * check that claim drives — the failure mode that would let an OLD-format
	 * token (no `method`/`route`/`scopes`) authenticate anything at all.
	 *
	 * @param mixed $payload The `json_decode`d payload.
	 * @phpstan-assert-if-true array{kid: string, site_id: string, scopes: array<int, string>, method: string, route: string, body_sha256: string|null, exp: int, nonce: string} $payload
	 */
	private static function payload_is_well_formed( $payload ): bool {
		if ( ! is_array( $payload ) ) {
			return false;
		}

		foreach ( array( 'kid', 'site_id', 'scopes', 'method', 'route', 'exp', 'nonce' ) as $claim ) {
			if ( ! isset( $payload[ $claim ] ) ) {
				return false;
			}
		}

		// `body_sha256` is checked with array_key_exists, not isset: a null is
		// a MEANINGFUL value here ("this request's body was not bindable"), and
		// isset() cannot tell that apart from the claim being absent entirely —
		// which is exactly the downgrade a stripped claim would attempt.
		if ( ! array_key_exists( 'body_sha256', $payload ) ) {
			return false;
		}

		if ( ! is_string( $payload['kid'] ) || ! is_string( $payload['site_id'] )
			|| ! is_string( $payload['method'] ) || ! is_string( $payload['route'] )
			|| ! is_string( $payload['nonce'] ) || ! is_int( $payload['exp'] ) ) {
			return false;
		}

		if ( null !== $payload['body_sha256'] && ! is_string( $payload['body_sha256'] ) ) {
			return false;
		}

		if ( ! is_array( $payload['scopes'] ) ) {
			return false;
		}

		foreach ( $payload['scopes'] as $scope ) {
			if ( ! is_string( $scope ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the request actually received is the one the token was minted
	 * for. Returns `null` when it matches, a `WP_Error` when it does not.
	 *
	 * Compares the REST **route**, never the URL path: a site on plain
	 * permalinks serves REST at `?rest_route=/brawnbase/v1/...` rather than
	 * `/wp-json/brawnbase/v1/...`, and `get_route()` reports the same value for
	 * both, so the route is the only form both sides can agree on.
	 *
	 * @param array{method: string, route: string, body_sha256: string|null} $payload The verified payload.
	 * @param WP_REST_Request                                                $request The incoming request.
	 * @return WP_Error|null
	 */
	private static function request_matches_binding( array $payload, WP_REST_Request $request ) {
		if ( ! hash_equals( $payload['method'], strtoupper( $request->get_method() ) ) ) {
			return new WP_Error( 'brawnbase_method_mismatch', 'Signed request token was not issued for this HTTP method.' );
		}

		if ( ! hash_equals( $payload['route'], $request->get_route() ) ) {
			return new WP_Error( 'brawnbase_route_mismatch', 'Signed request token was not issued for this route.' );
		}

		// A null claim is a read's: a GET carries no body. Only a GET may carry
		// one (`plans/phase_112.md` `112.1b`). The multipart restore upload
		// that once needed an unbound body for a POST is gone, so every write
		// is bound to the exact bytes it carries.
		if ( null === $payload['body_sha256'] ) {
			return 'GET' === $payload['method'] ? null : new WP_Error( 'brawnbase_body_unbound', 'Signed request token does not bind this request body.' );
		}

		if ( ! hash_equals( $payload['body_sha256'], hash( 'sha256', $request->get_body() ) ) ) {
			return new WP_Error( 'brawnbase_body_mismatch', 'Signed request token was not issued for this request body.' );
		}

		return null;
	}

	/**
	 * The `kid` of the first known signing key that `$signature` verifies
	 * against, or `null` if none does.
	 *
	 * Returns the identifier rather than a bool so `verify()` can hold the
	 * token's own `kid` claim to it — a token asserting one key while signed by
	 * another is rejected, which is what makes `kid` an enforced claim rather
	 * than decoration.
	 *
	 * @param string                                                          $payload_json The raw (decoded) JSON payload the signature covers.
	 * @param string                                                          $signature    The raw (decoded) Ed25519 signature.
	 * @param list<array{kid: string, algorithm: string, public_key: string}> $keys         The cached/fetched signing-key set.
	 * @return string|null
	 */
	private static function verifying_key_id( string $payload_json, string $signature, array $keys ) {
		// `sodium_crypto_sign_verify_detached()` throws a `SodiumException`
		// (not a return-false) when `$signature` isn't exactly
		// SODIUM_CRYPTO_SIGN_BYTES (64) long — confirmed empirically, and
		// unlike every other rejection in this class, an uncaught exception
		// here would surface as a fatal-error 500 instead of the clean 401
		// every OTHER malformed-input path in `verify()` already returns.
		// A single malicious `Authorization` header with a short/garbage
		// signature segment would otherwise be a trivial, unauthenticated
		// crash against every `brawnbase/v1` route (`/code-review high 203`
		// finding — verified reachable, not theoretical).
		if ( SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
			return null;
		}

		foreach ( $keys as $key ) {
			if ( 'ed25519' !== $key['algorithm'] ) {
				continue;
			}

			$public_key = base64_decode( $key['public_key'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a public key, not obfuscation.

			if ( false === $public_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
				continue;
			}

			if ( sodium_crypto_sign_verify_detached( $signature, $payload_json, $public_key ) ) {
				return $key['kid'];
			}
		}

		return null;
	}

	/**
	 * Nonce replay guard: claims the nonce via `add_option()`, atomic at the
	 * database layer (`wp_options.option_name` carries a UNIQUE index), alive
	 * until `Brawnbase_Cron`'s own weekly sweep prunes expired claims —
	 * after the token's `exp` has passed it's already rejected by the check
	 * above, so a claim never needs to outlive the thing it's guarding, only
	 * to survive until the next prune.
	 *
	 * **Deliberately NOT `get_transient()`+`set_transient()`** (the original
	 * form of this method): those are two separate, non-atomic operations —
	 * two requests carrying the identical token arriving close together can
	 * both read "not yet seen" before either writes, both pass, and the
	 * "used exactly once" guarantee this method's name promises silently
	 * doesn't hold (`/code-review high 203` finding, confirmed by two
	 * independent reviewers as a real TOCTOU race, not a theoretical one —
	 * relevant precisely because a captured-but-unexpired token being fired
	 * at two routes concurrently is exactly what this guard exists to stop).
	 * `add_option()` returning `false` on an existing key IS the atomic
	 * check-and-set neither transient function provides on its own, and it
	 * holds regardless of whether an object cache is configured — unlike
	 * `wp_cache_add()`, which is only atomic when a real persistent cache
	 * (Redis/Memcached) backs it, not WP's default per-request-only cache.
	 *
	 * @param string $nonce      The token's own nonce claim.
	 * @param int    $expires_at The token's own `exp` claim (unix timestamp).
	 */
	private static function is_replay( string $nonce, int $expires_at ): bool {
		$key = self::NONCE_OPTION_PREFIX . md5( $nonce );

		$claimed = add_option( $key, (string) $expires_at, '', false );

		return ! $claimed;
	}

	/**
	 * Keeps WP-Cron from running at the end of a request Brawnbase's cloud
	 * signed (`plans/phase_112.md` `112.6d`). Called once the signature is
	 * verified, never on a URL match before it, so an unsigned request can
	 * never switch WP-Cron off.
	 *
	 * Core runs `wp_cron()` on `init` on every request
	 * (`wp-includes/default-filters.php`), and since 6.9 that adds
	 * `_wp_cron()` to `shutdown`, which sends the loopback that runs every due
	 * event (`spawn_cron()`). So the dashboard's poll of `/work/advance`
	 * during a restore ran the due `brawnbase_restore_tick`: the cloud kept a
	 * restore moving with no visitor and no administrator, which review round
	 * 1 names: *"These actions can be initiated from a remote panel,
	 * application, or server rather than directly by the site administrator
	 * through the WordPress dashboard."*
	 *
	 * With `ALTERNATE_WP_CRON`, `wp_cron()` adds `_wp_cron()` to `wp_loaded`
	 * (priority 20) instead. The cloud's content reads are verified on
	 * `determine_current_user`, before `init`, so it is taken off there too.
	 * A `brawnbase/v1` route is verified at `parse_request`, after
	 * `wp_loaded`: there core's `spawn_cron()` has already refused for any
	 * request that is not a `GET` (*"if ( 'GET' !== $_SERVER['REQUEST_METHOD']
	 * || defined( 'DOING_AJAX' ) || defined( 'XMLRPC_REQUEST' ) ) { return
	 * false; }"*), so `/work/advance`, the route the cloud polls, a `POST`,
	 * runs none. A `GET` to one of those routes is held earlier, by
	 * {@see Brawnbase_Cloud_Read_Identity::hold_wp_cron_for_a_plugin_route()}.
	 */
	public static function keep_wp_cron_off(): void {
		$callback = array( __CLASS__, 'drop_wp_cron' );

		if ( ! did_action( 'wp_loaded' ) && false === has_action( 'wp_loaded', $callback ) ) {
			add_action( 'wp_loaded', $callback, 19 );
		}

		if ( false === has_action( 'shutdown', $callback ) ) {
			add_action( 'shutdown', $callback, 9 );
		}
	}

	/**
	 * `wp_loaded` and `shutdown`, each before core's own priority: takes
	 * `_wp_cron()` off both.
	 */
	public static function drop_wp_cron(): void {
		remove_action( 'wp_loaded', '_wp_cron', 20 );
		remove_action( 'shutdown', '_wp_cron' );
	}

	/**
	 * Prunes expired nonce-claim options — called from
	 * {@see Brawnbase_Archive_Cron::run()}'s five-minute tick and
	 * {@see Brawnbase_Cron::run()}'s weekly one. Nothing depends on claims
	 * being pruned promptly, only on `wp_options` not growing with them: a
	 * backup makes one per post (the page-builder read), so weekly alone was
	 * not enough (`plans/phase_87.md` `87.2`).
	 */
	public static function prune_expired_nonce_claims(): void {
		self::delete_nonce_claims_expiring_before( time() );
	}

	/**
	 * Deletes every nonce-claim option, expired or not: for the plugin's
	 * uninstall, after which no request is verified (`plans/phase_112.md`
	 * `112.7`'s guidelines pass, `readme.txt`'s *"removes what the plugin
	 * stored on your WordPress site"*).
	 */
	public static function forget_nonce_claims(): void {
		self::delete_nonce_claims_expiring_before( PHP_INT_MAX );

		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Deletes the nonce-claim options whose token expires before `$cutoff`.
	 *
	 * @param int $cutoff A Unix time.
	 */
	private static function delete_nonce_claims_expiring_before( int $cutoff ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a bulk prune-by-pattern has no options/transient API equivalent, and nothing here is cacheable (a DELETE, not a read).
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d',
				$wpdb->options,
				$wpdb->esc_like( self::NONCE_OPTION_PREFIX ) . '%',
				$cutoff
			)
		);
	}

	/**
	 * Fetches and caches the public signing-key set. Returns a `WP_Error`
	 * (never a fatal) when the cloud is unreachable or has not yet
	 * provisioned a key (`SigningKeysController`'s own "ships inert until a
	 * human provisions one" posture) — `AGENTS.md`'s "Graceful Degradation"
	 * mantra applies to a WP plugin exactly as it does cloud-side.
	 *
	 * @param bool $fetched_now Set to true when this call fetched the set, so
	 *                          the caller does not fetch it again for an
	 *                          unknown key ({@see self::keys_for_an_unknown_key_id()}).
	 * @return list<array{kid: string, algorithm: string, public_key: string}>|WP_Error
	 */
	private static function signing_keys( bool &$fetched_now ) {
		$cached = get_transient( self::SIGNING_KEYS_TRANSIENT );
		$cached = is_array( $cached ) ? self::well_formed_keys( $cached ) : array();

		if ( array() !== $cached ) {
			$refresh_after = (int) get_option( self::SIGNING_KEYS_REFRESH_OPTION, 0 );

			if ( 0 === $refresh_after || time() < $refresh_after || false !== get_transient( self::SIGNING_KEYS_FAILED_TRANSIENT )
				|| ! self::claim_key_refresh() ) {
				return $cached;
			}

			// A success moves the refresh a day on, a failure is remembered
			// for the minute, so the claim's work is done either way.
			$fetched = self::fetch_signing_keys();
			delete_option( self::SIGNING_KEYS_REFRESH_CLAIM_OPTION );

			if ( is_wp_error( $fetched ) ) {
				return $cached;
			}

			$fetched_now = true;

			return $fetched;
		}

		$failed = get_transient( self::SIGNING_KEYS_FAILED_TRANSIENT );

		if ( false !== $failed ) {
			return self::key_set_failure( is_string( $failed ) ? $failed : self::KEYS_UNAVAILABLE );
		}

		$fetched_now = true;

		return self::fetch_signing_keys();
	}

	/**
	 * Remembers why the key set could not be had, for
	 * `SIGNING_KEYS_FAILED_TTL`, and says so. Every request in that minute
	 * answers with the same reason as the first (`plans/phase_112.md`
	 * `112.1m`): the plugin's own code, never the transport's error, which the
	 * cloud read on a 401 as a refused credential, and a key set holding no
	 * key stays told apart from one that could not be fetched. The
	 * transport's detail is not repeated to the caller, who may be anyone;
	 * Query Monitor's HTTP panel shows the failed fetch with it.
	 *
	 * @param string $code {@see self::KEYS_UNAVAILABLE} or {@see self::KEYS_UNPROVISIONED}.
	 */
	private static function remember_key_set_failure( string $code ): WP_Error {
		set_transient( self::SIGNING_KEYS_FAILED_TRANSIENT, $code, self::SIGNING_KEYS_FAILED_TTL );

		return self::key_set_failure( $code );
	}

	/**
	 * The answer for a key set that could not be had.
	 *
	 * @param string $code The remembered reason; anything else (a value from
	 *                     before reasons were kept) reads as unavailable.
	 */
	private static function key_set_failure( string $code ): WP_Error {
		if ( self::KEYS_UNPROVISIONED === $code ) {
			return new WP_Error( self::KEYS_UNPROVISIONED, 'Brawnbase has not yet provisioned a signing key.' );
		}

		return new WP_Error( self::KEYS_UNAVAILABLE, 'Could not fetch the Brawnbase signing key set.' );
	}

	/**
	 * Claims the key refresh for this request: `add_option()` fails when
	 * another request holds the claim; one older than `SIGNING_KEYS_FAILED_TTL`
	 * is taken over.
	 */
	private static function claim_key_refresh(): bool {
		return self::claim( self::SIGNING_KEYS_REFRESH_CLAIM_OPTION );
	}

	/**
	 * Claims `$option` for this request, as {@see self::claim_key_refresh()}
	 * describes. Core's `add_option()` inserts with `ON DUPLICATE KEY UPDATE`
	 * once its own read finds no row, so two requests in the same instant
	 * that stamp different seconds can both claim; each then makes the one
	 * fetch the claim was for, which is the most it costs.
	 *
	 * @param string $option The claim's option name.
	 */
	private static function claim( string $option ): bool {
		if ( add_option( $option, (string) time(), '', false ) ) {
			return true;
		}

		$held_since = (int) get_option( $option, 0 );

		if ( $held_since > 0 && self::within_the_minute( $held_since ) ) {
			return false;
		}

		delete_option( $option );

		return (bool) add_option( $option, (string) time(), '', false );
	}

	/**
	 * Whether `$stamp`, a time this site recorded, is less than a minute ago.
	 * A stamp ahead of the clock (the host's clock stepped back since it was
	 * written) is not: read as recent, it would hold its claim or its fetch
	 * back for as long as the clock stays behind.
	 *
	 * @param int $stamp A Unix time this site recorded.
	 */
	private static function within_the_minute( int $stamp ): bool {
		$elapsed = time() - $stamp;

		return $elapsed >= 0 && $elapsed < self::SIGNING_KEYS_FAILED_TTL;
	}

	/**
	 * The key set fetched again for a token whose signature no key it holds
	 * verifies, when the token names a key the set lacks: the cloud signs with
	 * a key this site's set predates (`plans/phase_112.md` `112.1q`; OpenID
	 * Connect Core 1.0 § 10.1.1: *"The verifier knows to go back to the
	 * jwks_uri location to re-retrieve the keys when it sees an unfamiliar kid
	 * value."*).
	 *
	 * `null` when nothing is fetched because the token names a key the set
	 * holds, whose signature simply does not verify, or names none; the
	 * caller answers `brawnbase_bad_signature`, as it does when the fetched
	 * set still lacks the key.
	 *
	 * A `WP_Error` when no set can be had now: the fetch failed, or one did
	 * within the minute; another request is fetching it this moment; or it
	 * was fetched again for an unknown key less than a minute ago, perhaps
	 * by a request that found the very key this token names after this one
	 * read the set (this request's reads of it are cached for the request,
	 * so it cannot see that). Each is a passing miss the cloud asks again
	 * after, never a refused credential: a rate-limited refetch is not a
	 * verdict on the token, as `aws-jwt-verify` answers its own wait
	 * (`WaitPeriodNotYetEndedJwkError`) apart from a key the fetched set
	 * lacks. That keeps a stream of tokens naming keys nobody published, a
	 * forger's included, to one fetch a minute. A daily refresh within the
	 * minute does not count: the cloud may have changed its key since.
	 *
	 * The `kid` is read before any signature is checked, only to decide
	 * whether to fetch; `verify()` still trusts a claim only once the
	 * signature over it verifies.
	 *
	 * @param string                                                          $payload_json The raw (decoded) JSON payload.
	 * @param list<array{kid: string, algorithm: string, public_key: string}> $keys         The key set that verified nothing.
	 * @return list<array{kid: string, algorithm: string, public_key: string}>|WP_Error|null
	 */
	private static function keys_for_an_unknown_key_id( string $payload_json, array $keys ) {
		$claims = json_decode( $payload_json, true );
		$kid    = is_array( $claims ) && is_string( $claims['kid'] ?? null ) ? $claims['kid'] : null;

		if ( null === $kid || in_array( $kid, array_column( $keys, 'kid' ), true ) ) {
			return null;
		}

		$failed = get_transient( self::SIGNING_KEYS_FAILED_TRANSIENT );

		if ( false !== $failed ) {
			return self::key_set_failure( is_string( $failed ) ? $failed : self::KEYS_UNAVAILABLE );
		}

		if ( self::within_the_minute( (int) get_option( self::SIGNING_KEYS_UNKNOWN_KID_FETCHED_OPTION, 0 ) ) ) {
			return self::key_set_failure( self::KEYS_UNAVAILABLE );
		}

		if ( ! self::claim( self::SIGNING_KEYS_UNKNOWN_KID_CLAIM_OPTION ) ) {
			return self::key_set_failure( self::KEYS_UNAVAILABLE );
		}

		$fetched = self::fetch_signing_keys();
		update_option( self::SIGNING_KEYS_UNKNOWN_KID_FETCHED_OPTION, time(), false );
		delete_option( self::SIGNING_KEYS_UNKNOWN_KID_CLAIM_OPTION );

		return $fetched;
	}

	/**
	 * Fetches the key set from the cloud and caches it, or remembers the
	 * failure for `SIGNING_KEYS_FAILED_TTL`.
	 *
	 * @return list<array{kid: string, algorithm: string, public_key: string}>|WP_Error
	 */
	private static function fetch_signing_keys() {
		$response = wp_remote_get(
			untrailingslashit( BRAWNBASE_API_BASE ) . '/api/wp-connect/signing-keys',
			array(
				'timeout'     => self::SIGNING_KEYS_FETCH_TIMEOUT,
				// Brawnbase's API never redirects; following one would take the keys this site trusts from another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return self::remember_key_set_failure( self::KEYS_UNAVAILABLE );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$keys = is_array( $body ) && isset( $body['keys'] ) && is_array( $body['keys'] ) ? self::well_formed_keys( $body['keys'] ) : array();

		if ( array() === $keys ) {
			// Remembered for a minute only, never the days a key set gets, so
			// a key provisioned meanwhile is picked up within that minute.
			return self::remember_key_set_failure( self::KEYS_UNPROVISIONED );
		}

		set_transient( self::SIGNING_KEYS_TRANSIENT, $keys, self::SIGNING_KEYS_TTL );
		update_option( self::SIGNING_KEYS_REFRESH_OPTION, time() + self::SIGNING_KEYS_REFRESH_AFTER, false );
		delete_transient( self::SIGNING_KEYS_FAILED_TRANSIENT );

		return $keys;
	}

	/**
	 * The entries of a key set that carry every field `verify()` reads, as
	 * strings. The set arrives as JSON, or from a transient another plugin can
	 * write, and one malformed entry would otherwise throw a `TypeError` in
	 * `base64_decode()` on every signed request.
	 *
	 * @param array<mixed> $keys The decoded key set.
	 * @return list<array{kid: string, algorithm: string, public_key: string}>
	 */
	private static function well_formed_keys( array $keys ): array {
		$well_formed = array();

		foreach ( $keys as $key ) {
			if ( is_array( $key ) && is_string( $key['kid'] ?? null ) && is_string( $key['algorithm'] ?? null ) && is_string( $key['public_key'] ?? null ) ) {
				$well_formed[] = array(
					'kid'        => $key['kid'],
					'algorithm'  => $key['algorithm'],
					'public_key' => $key['public_key'],
				);
			}
		}

		return $well_formed;
	}

	/**
	 * Whether an `Authorization` header value is shaped as the cloud's signed
	 * request token: `Bearer `, then one payload and one signature, the
	 * payload a JSON object naming a signing key and a site ({@see self::verify()}
	 * reads the same two parts). A JSON Web Token, three parts, is not. No
	 * signature is checked: for code that only steps aside for the cloud
	 * ({@see Brawnbase_Restore_Switch::recover()}), where a forged token costs
	 * its sender nothing but that step on its own request.
	 *
	 * @param string $authorization The header's value.
	 */
	public static function is_shaped_as_the_clouds( string $authorization ): bool {
		if ( ! str_starts_with( $authorization, 'Bearer ' ) ) {
			return false;
		}

		$parts = explode( '.', substr( $authorization, strlen( 'Bearer ' ) ) );

		if ( 2 !== count( $parts ) ) {
			return false;
		}

		$payload = self::base64_url_decode( $parts[0] );
		$claims  = false === $payload ? null : json_decode( $payload, true );

		return is_array( $claims ) && is_string( $claims['kid'] ?? null ) && is_string( $claims['site_id'] ?? null );
	}

	/**
	 * The inverse of `Ed25519OutboundTokenIssuer::base64UrlEncode()` —
	 * literally the same algorithm as `Brawnbase\Connection\Crypto`'s sibling
	 * helpers use elsewhere in this plugin's bundled library, reimplemented
	 * here rather than shared because the connection library's own classes
	 * are `final`/deliberately scoped to the connect handshake only.
	 *
	 * @param string $data The base64url-encoded segment to decode.
	 * @return string|false False when `$data` is not base64url.
	 */
	private static function base64_url_decode( string $data ) {
		$remainder = strlen( $data ) % 4;
		$padded    = $data . ( 0 === $remainder ? '' : str_repeat( '=', 4 - $remainder ) );

		return base64_decode( strtr( $padded, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a signed protocol token, not obfuscation.
	}
}
