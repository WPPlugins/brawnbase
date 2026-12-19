<?php
/**
 * The Brawnbase cloud HTTP client.
 *
 * @package Brawnbase_Connect
 */

declare(strict_types=1);

namespace Brawnbase\Connection;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The only place this library speaks HTTP to the Brawnbase cloud. Every
 * request uses the WP HTTP API (never raw cURL). Every failure degrades to
 * a WP_Error, never a fatal — the plugin must survive the cloud being
 * briefly unreachable (AGENTS.md "Graceful Degradation").
 */
final class Client {

	/**
	 * The Brawnbase cloud's base URL, with no trailing slash.
	 *
	 * @var string
	 */
	private string $api_base;

	/**
	 * Stores this client's target cloud base URL.
	 *
	 * @param string $api_base The Brawnbase cloud's base URL (`BRAWNBASE_CONNECT_API_BASE`).
	 */
	public function __construct( string $api_base ) {
		$this->api_base = untrailingslashit( $api_base );
	}

	/**
	 * The dashboard consent screen URL for a plugin-initiated handshake
	 * (`ConsentController`'s `site_url`/`site_name` query-param mode). This
	 * is a full-page navigation the admin opens in a new tab — never a
	 * token or code in this URL, only the requesting site's own public
	 * identity (its URL/name) and, when supplied, an opaque return-leg state.
	 *
	 * @param string $site_url  This site's own URL (`home_url()`).
	 * @param string $site_name This site's own name (`get_bloginfo('name')`).
	 * @param string $state     This plugin's own return-leg nonce (session
	 *                          `12.0b`), relayed back unmodified in the eventual
	 *                          redirect so the plugin can verify the browser
	 *                          landing back on it really came from THIS
	 *                          outbound link. Omit (empty string) for a
	 *                          plugin that never implements a return leg — the
	 *                          cloud falls back to its copy-paste UI.
	 * @return string The consent-screen URL to open.
	 */
	public function consent_url( string $site_url, string $site_name, string $state = '' ): string {
		$args = array(
			'site_url'  => rawurlencode( $site_url ),
			'site_name' => rawurlencode( $site_name ),
		);

		if ( '' !== $state ) {
			$args['state'] = rawurlencode( $state );
		}

		return add_query_arg( $args, $this->api_base . '/wp-connect/consent' );
	}

	/**
	 * Server-to-server exchange: trades a short-lived one-time code for the
	 * site's scoped credential. Never called from the browser.
	 *
	 * @param string $code The one-time code the admin pasted in.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{token: string, site_id: string}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public function exchange( string $code ) {
		$body = wp_json_encode( array( 'code' => $code ) );

		// `wp_json_encode()` fails only on a value JSON cannot hold; a string
		// never is one, so this is defensive.
		if ( false === $body ) {
			return new WP_Error( 'brawnbase_connect_code_invalid', __( 'That connection code is not valid. Please try connecting again.', 'brawnbase' ) );
		}

		$response = wp_remote_post(
			$this->api_base . '/api/wp-connect/connect/exchange',
			array(
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => $body,
				'timeout'     => 15,
				// Brawnbase's API never redirects; following one would send the one-time code to another host, and take its credential from there (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return $this->decode( $response, 201 );
	}

	/**
	 * The connected site's own health check — proves the stored credential
	 * still authenticates. A 401 is the caller's signal to forget the
	 * credential and prompt reconnection.
	 *
	 * @param string $token The stored plaintext site credential.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{site_id: string, site_url: ?string, status: ?string, scopes: array<int, string>}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public function status( string $token ) {
		$response = wp_remote_get(
			$this->api_base . '/api/wp-connect/credential',
			array(
				'headers'     => array( 'Authorization' => 'Bearer ' . $token ),
				// Shorter than exchange()'s: this blocks every settings-page
				// render (a passive view, not a user action they just
				// triggered and expect to wait on), so it uses WP core's
				// own wp_remote_* default timeout rather than a generous one.
				'timeout'     => 5,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return $this->decode( $response, 200 );
	}

	/**
	 * Revokes the site's own connection in the cloud (`plans/phase_105.md`
	 * `105.10`, L2): the credential that signs it, and the one a rotation left
	 * in its grace window, stop authenticating at once. Its answer changes
	 * nothing here: the disconnect is local whatever the cloud says, and a
	 * cloud without the route answers 404.
	 *
	 * @param string $token The stored plaintext site credential.
	 */
	public function revoke( string $token ): void {
		wp_remote_post(
			$this->api_base . '/api/wp-connect/credential/revoke',
			array(
				'headers'     => array( 'Authorization' => 'Bearer ' . $token ),
				// The administrator's click waits on it, so status()'s, not
				// exchange()'s.
				'timeout'     => 5,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);
	}

	/**
	 * Turns a raw `wp_remote_*()` result into either the decoded JSON body
	 * or a `WP_Error` carrying the HTTP status in its error data.
	 *
	 * @param array<string, mixed>|WP_Error $response        The raw WP HTTP API result.
	 * @param int                           $expected_status The HTTP status this call considers success.
	 * @return array<string, mixed>|WP_Error
	 */
	private function decode( $response, int $expected_status ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $expected_status !== $status ) {
			// A blank `message` is treated as absent: Laravel answers an
			// unmatched route or a bare abort(404) with `{"message": ""}`,
			// which used to reach the settings page as an empty red notice
			// that told the admin nothing (found during `12.10a`).
			$message = is_array( $body ) && isset( $body['message'] ) && is_string( $body['message'] ) && '' !== trim( $body['message'] )
				? $body['message']
				/* translators: %d: HTTP status code returned by the Brawnbase cloud. */
				: sprintf( __( 'Unexpected response from Brawnbase (HTTP %d).', 'brawnbase' ), $status );

			return new WP_Error(
				'brawnbase_connection_http_' . $status,
				$message,
				array( 'status' => $status )
			);
		}

		return is_array( $body ) ? $body : array();
	}
}
