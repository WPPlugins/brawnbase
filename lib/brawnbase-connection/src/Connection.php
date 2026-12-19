<?php
/**
 * The connect handshake's public facade.
 *
 * @package Brawnbase_Connect
 */

declare(strict_types=1);

namespace Brawnbase\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The public API every Brawnbase WP plugin talks to (ADR-0010): one
 * connection, reused by every bundled plugin present. Deliberately the
 * ONLY class outside code should reach for — Client/Store/Crypto stay
 * internal plumbing.
 */
final class Connection {

	/**
	 * The HTTP client this connection delegates to.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Builds the client this connection delegates to.
	 *
	 * @param string $api_base The Brawnbase cloud's base URL (`BRAWNBASE_CONNECT_API_BASE`).
	 */
	public function __construct( string $api_base ) {
		$this->client = new Client( $api_base );
	}

	/**
	 * Builds the dashboard consent-screen URL for a plugin-initiated handshake.
	 *
	 * @param string $site_url  This site's own URL (`home_url()`).
	 * @param string $site_name This site's own name (`get_bloginfo('name')`).
	 * @param string $state     This plugin's own return-leg nonce, see
	 *                          {@see Client::consent_url()}. Omit if this
	 *                          plugin has no return-leg handler.
	 * @return string The consent-screen URL to open in a new tab.
	 */
	public function consent_url( string $site_url, string $site_name, string $state = '' ): string {
		return $this->client->consent_url( $site_url, $site_name, $state );
	}

	/**
	 * Server-to-server exchange + encrypted persistence. Returns null on
	 * success, or a human-readable error message on failure — the caller
	 * (the settings page) owns rendering it.
	 *
	 * @param string $code     The one-time code the admin pasted in.
	 * @param string $site_url This site's own URL, recorded for display only.
	 * @return string|null An error message, or null on success.
	 */
	public function connect( string $code, string $site_url ): ?string {
		$result = $this->client->exchange( $code );

		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}

		if ( ! isset( $result['token'], $result['site_id'] ) || ! is_string( $result['token'] ) || ! is_string( $result['site_id'] ) ) {
			return __( 'Unexpected response from Brawnbase. Please try again.', 'brawnbase' );
		}

		if ( ! Store::put( $result['token'], $result['site_id'], $site_url ) ) {
			return __( 'Connected, but this site could not save the credential. Try connecting again, and if it happens again, contact your host.', 'brawnbase' );
		}

		return null;
	}

	/**
	 * Live connection status, distinguishing three states so the settings
	 * page never conflates "never connected" with "the cloud didn't answer
	 * just now":
	 *
	 *  - `disconnected` — no credential stored (or one just failed auth, or
	 *    became unreadable, and was forgotten below). Its `reason` says why
	 *    on every read until the site connects again or is disconnected on
	 *    purpose ({@see Store::forget_because()}).
	 *  - `connected` — the stored credential is live; `data` carries the
	 *    cloud's own status response (site_url, status, scopes).
	 *  - `unreachable` — a credential IS stored, but the health check
	 *    couldn't confirm it right now (network/5xx) — graceful
	 *    degradation, not a false "disconnected". Its `error` is the read's
	 *    own failure, so a caller can tell a refusal no retry fixes (a 403:
	 *    a scope the credential lacks) from a transport failure.
	 *
	 * @return array{state: string, data?: array<string, mixed>, connected_site_url?: string, reason?: string, error?: \WP_Error}
	 */
	public function status(): array {
		$state = Store::get();

		if ( null === $state ) {
			// Store::get() returns null both for "nothing stored" and for
			// "something's stored but no longer decryptable" (e.g.
			// wp_salt('auth') changed under a host migration or a security
			// plugin's key rotation) — Store::exists() tells them apart so a
			// silently-broken connection doesn't read as "never connected"
			// with zero explanation, and so the now-useless row doesn't sit
			// in wp_options forever.
			if ( Store::exists() ) {
				Store::forget_because( 'undecryptable' );

				return array(
					'state'  => 'disconnected',
					'reason' => 'undecryptable',
				);
			}

			$lost = Store::lost_reason();

			return null === $lost ? array( 'state' => 'disconnected' ) : array(
				'state'  => 'disconnected',
				'reason' => $lost,
			);
		}

		$result = $this->client->status( $state['token'] );

		if ( is_wp_error( $result ) ) {
			$error_data  = $result->get_error_data();
			$http_status = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 0;

			// Only a definitive 401 (revoked/expired credential) forgets the
			// stored token — every other failure (network down, 5xx) is a
			// transient cloud problem, not proof the connection is dead.
			if ( 401 === $http_status ) {
				Store::forget_because( 'expired' );

				return array(
					'state'  => 'disconnected',
					'reason' => 'expired',
				);
			}

			return array(
				'state'              => 'unreachable',
				'connected_site_url' => $state['site_url'],
				'error'              => $result,
			);
		}

		return array(
			'state' => 'connected',
			'data'  => $result,
		);
	}

	/**
	 * Revokes the connection in the cloud, signed with its own credential,
	 * then forgets the locally stored credential (`plans/phase_105.md`
	 * `105.10`, L2), so a copy of the token taken before the disconnect stops
	 * working. The local half never waits on the cloud's answer: an
	 * unreachable cloud or an older one without the route still disconnects.
	 */
	public function disconnect(): void {
		$state = Store::get();

		if ( null !== $state ) {
			$this->client->revoke( $state['token'] );
		}

		Store::forget();
	}
}
