<?php
/**
 * Rotates the stored connection credential via `/api/wp-connect/credential/rotate`.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `POST /api/wp-connect/credential/rotate` already exists and was already
 * verified end-to-end in Phase 2.10 ("rotate → grace dual-token") — nothing
 * on the cloud side forces a site to actually call it, which is exactly the
 * gap `Project Issues/preexisting-issues.md`'s 2026-08-02 entry names:
 * *"site_credentials have no absolute maximum lifetime — rotation exists
 * and works, but nothing forces it... Enforcement is only safe once 4.10
 * ships the plugin-side auto-rotate."* `Brawnbase_Cron` is what
 * actually calls this, on a schedule, closing that gap.
 *
 * A separate class from `Brawnbase\Connection\Client` (deliberately
 * `final`, per its own docblock — "the only place this library speaks HTTP
 * to the Brawnbase cloud" — no subclass, only siblings) and from
 * `Brawnbase_Cloud_Client` (that one is `SiteBackup`-scoped; this
 * endpoint is `WpConnect`-scoped, a different cloud module, kept in its own
 * small class so neither name misrepresents what it calls).
 */
final class Brawnbase_Credential_Rotator {

	/**
	 * Option name for the cross-process mutex below. An option rather than a
	 * transient: `add_option()` is backed by a UNIQUE index on `option_name`,
	 * so the insert either wins or fails atomically even with an external
	 * object cache in play, whereas `set_transient()` has no compare-and-set.
	 */
	private const LOCK_OPTION = 'brawnbase_rotation_lock';

	/**
	 * How long the lock is honoured before a later attempt may steal it, so a
	 * process that dies mid-rotation cannot wedge rotation permanently.
	 * Comfortably above the 15s HTTP timeout below.
	 */
	private const LOCK_TTL_SECONDS = 120;

	/**
	 * Rotates the stored credential in place. Returns null on success (the
	 * new token is already persisted), or a `WP_Error` otherwise, the same
	 * "null means success" convention `Connection::connect()` uses. The
	 * error's code is one the cloud accepts in a failure report
	 * (`Brawnbase_Rotation_Failure_Report`, `plans/phase_112.md` `112.1k`):
	 * `request_failed`, `unexpected_status` (its data carries the `status`),
	 * `malformed_response`, `site_mismatch` or `store_failed`; its message is
	 * for the debug log only.
	 *
	 * ## Why this is serialised (cloud-side `/code-review high`, 2026-08-12)
	 *
	 * WP-Cron is spawned from ordinary front-end requests and is NOT reliably
	 * single-flight — concurrent traffic can run this hook twice at once. Both
	 * runs then rotate the SAME stored token, and the cloud (correctly) treats
	 * the second successor as displacing the first, revoking it immediately:
	 * a site must never hold two live credential chains, because that is
	 * indistinguishable from a stolen token being rotated in parallel.
	 *
	 * The damage is entirely local and entirely ours: whichever run calls
	 * `Store::put()` LAST wins the option, and if that is the run whose token
	 * was displaced, this site persists a dead credential. Every later request
	 * 401s and the hourly retry re-presents the same dead token, so the site
	 * stays disconnected until a human re-connects it. The cloud cannot repair
	 * this — the surviving token was returned exactly once and is stored only
	 * as a SHA-256 hash — so the fix has to be here, at the origin.
	 */
	public static function rotate(): ?WP_Error {
		$state = Store::get();

		if ( null === $state ) {
			// Nothing to rotate — not an error, just nothing to do.
			return null;
		}

		if ( ! self::acquire_lock() ) {
			// A concurrent run holds the lock. Not an error: that run is doing
			// exactly this work, so reporting a failure would schedule a
			// pointless retry against a credential that is about to change.
			return null;
		}

		try {
			return self::rotate_within_lock( $state );
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Best-effort cross-process mutex. `add_option()` returns false when the
	 * option already exists, which is the atomic compare-and-set this needs;
	 * an expired lock is stolen so a fatal mid-rotation cannot wedge rotation
	 * forever.
	 *
	 * `autoload` is 'no' — this is transient coordination state, not something
	 * every front-end request should pay to load.
	 */
	private static function acquire_lock(): bool {
		if ( add_option( self::LOCK_OPTION, (string) time(), '', false ) ) {
			return true;
		}

		$held_since = (int) get_option( self::LOCK_OPTION, 0 );

		if ( $held_since > 0 && ( time() - $held_since ) < self::LOCK_TTL_SECONDS ) {
			return false;
		}

		// Stale (or unreadable) lock — reclaim it. A benign race here costs at
		// most the same double-rotation this guards against, which is strictly
		// better than never rotating again.
		delete_option( self::LOCK_OPTION );

		return (bool) add_option( self::LOCK_OPTION, (string) time(), '', false );
	}

	/**
	 * The rotation itself, always called with the lock held.
	 *
	 * @param array{token: string, site_id: string, site_url: string} $state The stored connection state.
	 */
	private static function rotate_within_lock( array $state ): ?WP_Error {
		$response = wp_remote_post(
			untrailingslashit( BRAWNBASE_API_BASE ) . '/api/wp-connect/credential/rotate',
			array(
				'headers'     => array( 'Authorization' => 'Bearer ' . $state['token'] ),
				'timeout'     => 15,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'request_failed', $response->get_error_message() );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 201 !== $status ) {
			$message = is_array( $body ) && isset( $body['message'] ) && is_string( $body['message'] )
				? $body['message']
				/* translators: %d: HTTP status code returned by the Brawnbase cloud. */
				: sprintf( __( 'Unexpected response from Brawnbase (HTTP %d).', 'brawnbase' ), $status );

			return new WP_Error( 'unexpected_status', $message, array( 'status' => $status ) );
		}

		if ( ! isset( $body['token'], $body['site_id'] ) || ! is_string( $body['token'] ) || ! is_string( $body['site_id'] ) ) {
			return new WP_Error( 'malformed_response', __( 'Unexpected response from Brawnbase while rotating the connection.', 'brawnbase' ) );
		}

		// Defense-in-depth mirror of `Brawnbase_Signed_Request_Verifier::verify()`'s
		// own INBOUND site_id pin: a validly-shaped rotate response naming a
		// DIFFERENT site_id than the one already stored locally must never be
		// trusted, or a TLS-terminating intermediary / cloud-side bug could
		// silently re-identify this WP install as another site for every
		// future outbound signed-token check. Constant-time comparison,
		// matching the verifier's own `hash_equals()` usage.
		if ( ! hash_equals( $state['site_id'], $body['site_id'] ) ) {
			return new WP_Error( 'site_mismatch', __( 'Rotation response site mismatch — rejected for your protection. Please try again or contact support.', 'brawnbase' ) );
		}

		// The lock serialises rotations, not a connect or a disconnect, which
		// can land while the cloud is answering. The successor then belongs to
		// a connection that has gone, and storing it would bind the site back
		// to that connection over the one the administrator just made, or
		// reconnect a site they just disconnected (`plans/phase_112.md`
		// `112.1k`'s review, finding 7). Nothing failed that this run owns.
		// Read from the database: the reconnect is another request's, and this
		// request's object cache still holds what `rotate()` read (`113.6`'s
		// security pass, finding E).
		$current = Store::get_from_database();

		if ( null === $current || ! hash_equals( $state['token'], $current['token'] ) ) {
			return null;
		}

		// The OLD token stays valid through its grace window (Phase 2.7/2.8),
		// so a mid-flight request using the credential this call is replacing
		// still succeeds — rotation is deliberately non-disruptive.
		if ( ! Store::put( $body['token'], $body['site_id'], $state['site_url'] ) ) {
			return new WP_Error( 'store_failed', __( 'Rotated, but this site could not save the new credential, so its connection stops working shortly. Reconnect from this page, and if it happens again, contact your host.', 'brawnbase' ) );
		}

		return null;
	}
}
