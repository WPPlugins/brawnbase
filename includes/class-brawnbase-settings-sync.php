<?php
/**
 * Bidirectional settings sync against the Brawnbase cloud.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-cloud-client.php';
require_once __DIR__ . '/class-brawnbase-address-pause.php';

/**
 * Phase 12 session `12.8` — the WP half of `docs/adr/0024`.
 *
 * ## What this class is, and what it deliberately is not
 *
 * It is a CACHE plus a REPORTER. It holds the cloud's settings document in one
 * option so the archiver can read cloud-owned values without a network call,
 * pushes site-owned values the site is itself the source of truth for, and
 * reports what it observes locally for cloud-owned keys. It contains no
 * ownership rules of its own: which keys it may write is read from the `owner`
 * the cloud attaches to every key, never from a list here. A second list here
 * is a list that can disagree with the cloud, and it would fail silently — the
 * form would offer an editable field for a key the cloud then refuses with a
 * 403 (`docs/adr/0024` decision 4).
 *
 * ## What cloud ownership does and does not buy on a compromised site
 *
 * `docs/adr/0024` decision 3 moved exclusion rules and capture components
 * cloud-side because a semi-trusted WordPress box must not be the sole writer
 * of what gets protected. Stated precisely, so nobody over-reads it: an
 * attacker with `wp_options` write access can still tamper with THIS mirror,
 * or disable the plugin outright. What they cannot do is change the
 * authoritative copy — so the dashboard keeps showing the real configuration,
 * a restore is planned from a document the site never wrote, and a local
 * divergence is REPORTED rather than accepted. Tampering becomes detectable
 * and recoverable, not impossible. That is the honest claim.
 *
 * ## Graceful degradation
 *
 * A site that cannot reach the cloud keeps backing up. `cloud_value()` serves
 * the last-synced mirror, and before any sync has ever succeeded it falls back
 * to the pre-`12.8` local option, so a site that updates the plugin and then
 * cannot reach the cloud keeps capturing exactly what it captured yesterday.
 *
 * ## The upgrade consequence, stated plainly rather than implied
 *
 * That fallback covers the OFFLINE case only. On the first SUCCESSFUL sync the
 * cloud's copy takes over, and for a site that had configured exclusion rules
 * or turned capture components off under `12.2`, the cloud's copy is the
 * registry default — so its next run captures more than its last one did. The
 * local values are not lost (they stay in `wp_options` and are reported as
 * observed state, which is what lets the dashboard offer them back), but
 * nothing in THIS session adopts them automatically: a site cannot write a
 * cloud-owned key, by design (`docs/adr/0024` decision 4), so adoption is a
 * dashboard action and belongs to `plans/phase_12.md` `12.8d`.
 *
 * The blast radius is bounded rather than open-ended: `docs/adr/0023` §B
 * refuses an oversized run **pre-flight**, with size, allowance and upgrade
 * path shown. So the worst case is a refused run with a visible reason, not a
 * silent overage — which is precisely why the cost argument was rejected as
 * the basis for the ownership decision in the first place.
 */
final class Brawnbase_Settings_Sync {

	/**
	 * The cached settings document. Autoload NO — it is read on the archiver's
	 * cron tick and on this plugin's own admin page, never on an ordinary
	 * front-end page view, so loading it into every request would be pure
	 * overhead on a site that mostly serves visitors.
	 */
	private const MIRROR_OPTION = 'brawnbase_settings_document';

	/**
	 * Wire keys, matching `Modules\SiteBackup\Public\SiteSettingKey`. Named
	 * here only so this class can map a cloud key to the local option that
	 * mirrors it — the OWNER of each still comes from the cloud, never from
	 * this list.
	 */
	public const KEY_EXCLUSION_RULES = 'exclusion_rules';

	public const KEY_CAPTURE_COMPONENTS = 'capture_components';

	private const KEY_NOTIFICATION_RECIPIENTS = 'notification_recipients';

	private const KEY_STORAGE_THRESHOLD = 'storage_threshold';

	/**
	 * Owner values, matching `Modules\SiteBackup\Public\SettingOwner`. Only
	 * the two this plugin actually branches on are named — it never needs to
	 * distinguish `plan`, because a plan-owned key is read-only here for the
	 * same reason a cloud-owned one is.
	 */
	private const OWNER_CLOUD = 'cloud';

	private const OWNER_SITE = 'site';

	/**
	 * Keeps the settings document the check-in answered with
	 * (`plans/phase_105.md` `105.9ci`, {@see Brawnbase_Check_In}): the tick's
	 * pull, which once asked every few minutes, now arrives only when the
	 * document changed.
	 *
	 * **It reaches the tick before anything reads it.** The archive tick checks
	 * in first, then reads the capture components, which are cloud-owned
	 * (`docs/adr/0024` decision 3): a tick that read the mirror before the
	 * check-in could never learn that Brawnbase had re-enabled capture, and a
	 * site that had it disabled would stay disabled forever. A change between
	 * check-ins reaches the site by the cloud's nudge, whose driven tick
	 * checks in.
	 *
	 * Stored verbatim, as a pull stored it: the owners it carries decide what
	 * this site may write, and the settings screen renders from them.
	 *
	 * @param array<string, mixed> $document The answer's `settings` part.
	 */
	public static function store_from_check_in( array $document ): void {
		self::store( $document );
	}

	/**
	 * Pushes only when there is something the cloud has not yet been told:
	 * the payload's fingerprint differs from the last successful push's. The
	 * tick calls it after its check-in, so a failed or conflicted push is
	 * retried there.
	 *
	 * Site-owned values change when somebody edits them, which already pushes
	 * on the settings screen's next load ({@see Brawnbase_Settings_Page::maybe_push_settings()});
	 * drift changes when the local options change. Neither happens on a
	 * typical tick, so the steady state sends nothing.
	 */
	public static function push_if_changed(): void {
		if ( null === self::pending_push() ) {
			return;
		}

		self::push();
	}

	/**
	 * The push the tick owes the cloud, if any (`plans/phase_105.md`
	 * `105.9ci`): `new` for a payload not yet sent; `retry` for one whose
	 * last attempt failed in a way that may pass (no answer, a 5xx, a 429);
	 * `held` for one the cloud refused on its merits, which only a fresh
	 * document can change. Null when there is nothing to push or no document
	 * to push against ({@see self::push()} sends nothing without one). The
	 * tick checks in before it pushes, so the push is composed against the
	 * current document, and paces each kind ({@see Brawnbase_Archive_Orchestrator}).
	 *
	 * @return 'new'|'retry'|'held'|null
	 */
	public static function pending_push(): ?string {
		$document    = self::document();
		$fingerprint = self::payload_fingerprint();

		if ( array() === $document || ( $document['pushed_fingerprint'] ?? null ) === $fingerprint ) {
			return null;
		}

		if ( ( $document['attempted_fingerprint'] ?? null ) !== $fingerprint ) {
			return 'new';
		}

		return true === ( $document['attempt_may_pass'] ?? null ) ? 'retry' : 'held';
	}

	/**
	 * Holds a push back as a failed attempt: the tick could not check in for
	 * the current document first, and the push is paced as that check-in's
	 * failure was (one that may pass is retried sooner, {@see self::pending_push()}).
	 *
	 * @param WP_Error $why The check-in's failure.
	 */
	public static function defer_push( WP_Error $why ): void {
		self::record_failed_attempt( self::may_pass( $why ) );
	}

	/**
	 * The settings screen's variant (`Brawnbase_Settings_Page::maybe_push_settings()`):
	 * pushes a payload the cloud has not been told, once. A save reaches the
	 * cloud on the page `options.php` redirects to, but a push that failed or
	 * met a conflict is not sent again on every load, where each attempt would
	 * hold the page for the cloud's timeout and resend over a conflict the
	 * screen is about to show. The tick retries it (`push_if_changed()`).
	 */
	public static function push_if_unattempted(): void {
		$document    = self::document();
		$fingerprint = self::payload_fingerprint();

		if ( ( $document['pushed_fingerprint'] ?? null ) === $fingerprint || ( $document['attempted_fingerprint'] ?? null ) === $fingerprint ) {
			return;
		}

		self::push();
	}

	/**
	 * A stable hash of everything a push would carry, used to skip a round
	 * trip that would say nothing new.
	 *
	 * Deliberately covers the OBSERVED half as well as the site-owned half:
	 * local tampering with a cloud-owned option is exactly the signal
	 * `docs/adr/0024` decision 3 wants reported, so it has to be able to
	 * trigger a push on its own.
	 */
	private static function payload_fingerprint(): string {
		return md5( (string) wp_json_encode( array( self::site_owned_values(), self::observed_cloud_values() ) ) );
	}

	/**
	 * Fetch the document and cache it verbatim.
	 */
	public static function pull(): void {
		$document = Brawnbase_Cloud_Client::settings();

		if ( is_wp_error( $document ) ) {
			return;
		}

		self::store( $document );
	}

	/**
	 * Send site-owned values plus the local observation of cloud-owned ones.
	 *
	 * A 409 is not an error to retry — it means the document moved, so the
	 * winning copy (carried on the `WP_Error`) is cached and flagged, and the
	 * settings screen renders the conflict rather than re-submitting over the
	 * top of whoever won.
	 */
	public static function push(): void {
		$document = self::document();

		if ( array() === $document ) {
			// Never synced. Nothing to push against — a base version has to
			// come from a real document, and inventing one would be exactly
			// the last-write-wins client `docs/adr/0024` decision 4 forbids.
			return;
		}

		$result = Brawnbase_Cloud_Client::sync_settings(
			(int) ( $document['version'] ?? 0 ),
			self::site_owned_values(),
			self::observed_cloud_values()
		);

		if ( is_wp_error( $result ) ) {
			self::handle_push_error( $result );
			self::record_failed_attempt( self::may_pass( $result ) );

			return;
		}

		// Recorded only on success, so a failed or conflicted push is retried
		// rather than being suppressed by its own fingerprint.
		$result['pushed_fingerprint'] = self::payload_fingerprint();

		self::store( $result );
	}

	/**
	 * Notes the payload a push failed to deliver, so the settings screen does
	 * not send it again on its next load (`push_if_unattempted()`). Cleared by
	 * the next successful push, whose stored document carries only
	 * `pushed_fingerprint`.
	 *
	 * @param bool $may_pass Whether the failure may pass when the payload is sent again unchanged, which the tick retries sooner ({@see self::pending_push()}).
	 */
	private static function record_failed_attempt( bool $may_pass ): void {
		$document = self::document();

		if ( array() === $document ) {
			return;
		}

		$document['attempted_fingerprint'] = self::payload_fingerprint();
		$document['attempt_may_pass']      = $may_pass;

		update_option( self::MIRROR_OPTION, $document, false );
	}

	/**
	 * Whether a failed call may pass when made again unchanged: no answer at
	 * all (WordPress's `http_request_failed`), a server error, a rate limit,
	 * or the address pause, whether it held the call here or the cloud
	 * refused it with a 409 `site_address_changed`. Any other refusal (401,
	 * 403, 409, 422) or a failure here before any request (no credential, a
	 * body that would not encode) needs something else to change first.
	 *
	 * @param WP_Error $error The failure.
	 */
	private static function may_pass( WP_Error $error ): bool {
		// Held by the address pause, or refused as a call from another
		// address (`112.9`): unchanged, it passes once an administrator answers.
		if ( Brawnbase_Address_Pause::is_held( $error ) ) {
			return true;
		}

		$data   = $error->get_error_data();
		$status = is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : null;

		if ( null === $status ) {
			return 'http_request_failed' === $error->get_error_code();
		}

		return 429 === $status || $status >= 500;
	}

	/**
	 * Caches a winning document on conflict, or leaves the mirror alone.
	 *
	 * @param WP_Error $error The failed push.
	 */
	private static function handle_push_error( WP_Error $error ): void {
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || 409 !== ( $data['status'] ?? null ) ) {
			return;
		}

		$current = is_array( $data['body'] ?? null ) ? ( $data['body']['current'] ?? null ) : null;

		if ( ! is_array( $current ) ) {
			return;
		}

		self::store( $current, true );
	}

	/**
	 * The cached document, or an empty array if this site has never synced.
	 *
	 * @return array<string, mixed>
	 */
	public static function document(): array {
		$stored = get_option( self::MIRROR_OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * The owner the cloud declared for a key, or null when unknown — which is
	 * also what an un-synced site returns, and is why every caller treats null
	 * as "fall back to local behaviour" rather than as an error.
	 *
	 * @param string $key The wire key.
	 */
	public static function owner_of( string $key ): ?string {
		$owner = self::document()['keys'][ $key ]['owner'] ?? null;

		return is_string( $owner ) ? $owner : null;
	}

	/**
	 * Whether a key is authoritative in Brawnbase and therefore read-only on
	 * this site's own screen.
	 *
	 * An un-synced site answers `false` — before the cloud has ever spoken,
	 * this site's local value is genuinely the only one there is, and
	 * rendering the field as read-only would strand its owner with a control
	 * they cannot use and no explanation.
	 *
	 * @param string $key The wire key.
	 */
	public static function is_cloud_owned( string $key ): bool {
		return self::OWNER_CLOUD === self::owner_of( $key );
	}

	/**
	 * The value in force for a key, falling back to `$fallback` when this site
	 * has never successfully synced.
	 *
	 * @param string $key      The wire key.
	 * @param mixed  $fallback The pre-`12.8` local value.
	 * @return mixed
	 */
	public static function cloud_value( string $key, $fallback ) {
		$document = self::document();

		if ( ! isset( $document['keys'][ $key ] ) || ! array_key_exists( 'value', $document['keys'][ $key ] ) ) {
			return $fallback;
		}

		$value = $document['keys'][ $key ]['value'];

		// A null from the cloud means "not set" (a plan-owned projection with
		// no resolvable tier, for instance), not "set to nothing" — so the
		// local fallback still applies rather than blanking the setting.
		return null === $value ? $fallback : $value;
	}

	/**
	 * Whether the last push lost a race and the screen should say so.
	 */
	public static function has_conflict(): bool {
		return (bool) ( self::document()['conflict'] ?? false );
	}

	/**
	 * Clears the conflict flag once the screen has shown it.
	 *
	 * Cleared on RENDER rather than on the next successful push, deliberately:
	 * the banner's job is to tell the person who just saved that their change
	 * did not land, and a flag that survived past the moment they read it would
	 * keep warning about a conflict they have already seen and resolved.
	 */
	public static function acknowledge_conflict(): void {
		$document = self::document();

		if ( array() === $document || ! isset( $document['conflict'] ) ) {
			return;
		}

		unset( $document['conflict'] );

		update_option( self::MIRROR_OPTION, $document, false );
	}

	/**
	 * The capture-component keys the cloud declares, or null when un-synced —
	 * the plugin renders labels for what it is told rather than deciding the
	 * set itself (`docs/adr/0024` decision 4).
	 *
	 * @return list<string>|null
	 */
	public static function capture_component_keys(): ?array {
		$keys = self::document()['captureComponents'] ?? null;

		return is_array( $keys ) && array() !== $keys ? array_values( array_filter( $keys, 'is_string' ) ) : null;
	}

	/**
	 * Site-owned values, read from the options this site is the source of
	 * truth for.
	 *
	 * Filtered by the OWNER the cloud declared, not by a local list — so if a
	 * key's ownership ever changes cloud-side, this stops sending it without a
	 * plugin release.
	 *
	 * @return array<string, mixed>
	 */
	private static function site_owned_values(): array {
		$candidates = array(
			self::KEY_NOTIFICATION_RECIPIENTS => Brawnbase_Settings_Page::notification_recipients_option(),
			self::KEY_STORAGE_THRESHOLD       => Brawnbase_Settings_Page::storage_threshold_option(),
		);

		$values = array();

		foreach ( $candidates as $key => $value ) {
			if ( self::OWNER_SITE === self::owner_of( $key ) ) {
				$values[ $key ] = $value;
			}
		}

		return $values;
	}

	/**
	 * What this site sees locally for cloud-owned keys — reported, never
	 * written (`docs/adr/0024` decision 5).
	 *
	 * These are the pre-`12.8` local options, which still exist on any site
	 * that configured them under `12.2`. Reporting them is what lets the
	 * dashboard show a site owner that their box is configured differently
	 * from the authoritative copy — whether because they set it locally before
	 * ownership moved, or because something changed it since.
	 *
	 * The cloud filters this to cloud-owned keys and compares; nothing here
	 * decides what counts as divergence.
	 *
	 * @return array<string, mixed>
	 */
	private static function observed_cloud_values(): array {
		return array(
			self::KEY_EXCLUSION_RULES    => Brawnbase_Settings_Page::local_exclusion_rules_option(),
			self::KEY_CAPTURE_COMPONENTS => Brawnbase_Settings_Page::local_capture_components_option(),
		);
	}

	/**
	 * Writes the mirror.
	 *
	 * @param array<string, mixed> $document The document as returned by the cloud.
	 * @param bool                 $conflict Whether this document arrived by winning a race against our own push.
	 */
	private static function store( array $document, bool $conflict = false ): void {
		$document = self::with_conflict_flag( $document, $conflict, self::has_conflict() );

		// A pull returns the cloud's document, which knows nothing about what
		// this site last pushed — so the fingerprint has to be carried across
		// or it would be lost on every tick and the skip above would never
		// fire even once.
		// The failed attempt's fingerprint is carried the same way, and only
		// across a pull: a successful push's document names its own
		// fingerprint and drops the failed one.
		if ( ! isset( $document['pushed_fingerprint'] ) ) {
			$existing = self::document();

			foreach ( array( 'pushed_fingerprint', 'attempted_fingerprint', 'attempt_may_pass' ) as $carried ) {
				if ( isset( $existing[ $carried ] ) ) {
					$document[ $carried ] = $existing[ $carried ];
				}
			}
		}

		$document['synced_at'] = time();

		update_option( self::MIRROR_OPTION, $document, false );
	}

	/**
	 * Decides whether a document about to be cached carries the conflict flag.
	 *
	 * A pure function, and public, so the rule below can be tested directly
	 * rather than through a mirror write that happens to exercise it — the
	 * bug this encodes was invisible to a test that stored once, and would be
	 * invisible again to a test that re-implemented the rule instead of
	 * calling it.
	 *
	 * **An UNACKNOWLEDGED conflict survives a subsequent store**, which is
	 * load-bearing rather than defensive: a save that loses a race is followed,
	 * in the very same request, by the settings page's own `pull()`. A naive
	 * overwrite therefore dropped the flag microseconds after setting it and
	 * the banner never once rendered — found against a live Playground
	 * instance by forcing a real 409, not by any unit test.
	 * `acknowledge_conflict()` is the only thing that clears it, which is what
	 * keeps "shown exactly once" true.
	 *
	 * @param array<string, mixed> $document          The document about to be cached.
	 * @param bool                 $conflict          Whether THIS document arrived by winning a race against our push.
	 * @param bool                 $existing_conflict Whether an unshown conflict is already recorded.
	 * @return array<string, mixed>
	 */
	public static function with_conflict_flag( array $document, bool $conflict, bool $existing_conflict ): array {
		if ( $conflict || $existing_conflict ) {
			$document['conflict'] = true;
		}

		return $document;
	}

	/**
	 * Removes the mirror — called from uninstall/disconnect so a reconnected
	 * site does not render another account's configuration.
	 */
	public static function forget(): void {
		delete_option( self::MIRROR_OPTION );
	}
}
