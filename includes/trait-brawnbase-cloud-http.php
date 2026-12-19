<?php
/**
 * Shared authenticated-HTTP-call plumbing for this plugin's cloud clients.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Extracted from `Brawnbase_Cloud_Client` (session `4.10b`) when a
 * second cloud client (`Brawnbase_Dam_Cloud_Client`, the
 * `wp.media` picker tab's caller) needed the exact same
 * token/request/decode plumbing against a different `wp-site`-guarded API
 * surface — real duplication across two concrete call sites, not a
 * speculative abstraction. Both clients still own their own public
 * methods/return shapes; this trait only owns the HTTP mechanics every
 * `wp-site`-guarded call shares: attach the stored bearer token, decode the
 * JSON body, and turn an unexpected status into a `WP_Error`.
 */
trait Brawnbase_Cloud_Http {

	/**
	 * Timeout for a plain status/JSON call — generous enough for a cold
	 * Laravel boot on the cloud side without leaving the WP-admin request
	 * hanging indefinitely on a genuinely stuck connection. Public, since the
	 * *Unreachable* card keeps its messages for reads that can each take this
	 * long (`Brawnbase_Settings_Page::FLASH_KEPT_BY_THE_CARD_SECONDS`).
	 */
	public const DEFAULT_TIMEOUT_SECONDS = 15;

	/**
	 * Timeout for a `multipart/form-data` file upload — doubled over
	 * {@see self::DEFAULT_TIMEOUT_SECONDS} since it carries a real file
	 * body, not just a small JSON payload (`/code-review high 207` finding:
	 * both were previously bare, unnamed literals).
	 */
	private const UPLOAD_TIMEOUT_SECONDS = 30;

	/**
	 * Issues an authenticated GET request against the given cloud path.
	 *
	 * @param string                $path            The cloud-relative path, e.g. `/api/media-library/v2/assets`.
	 * @param array<string, mixed>  $query           Optional query-string parameters.
	 * @param int                   $expected_status The HTTP status this call considers success.
	 * @param array<string, string> $headers         Additional request headers layered on top of the bearer
	 *                                                token (session `12.2c` — a read grant travels here, never
	 *                                                in `$query`, since it authorises the ACT rather than
	 *                                                selecting data).
	 * @return array<string, mixed>|WP_Error
	 */
	private static function http_get( string $path, array $query = array(), int $expected_status = 200, array $headers = array() ) {
		$token = self::token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$url = self::api_base() . $path;

		if ( array() !== $query ) {
			$url = add_query_arg( $query, $url );
		}

		$response = wp_remote_get(
			$url,
			array(
				'headers'     => array_merge( array( 'Authorization' => 'Bearer ' . $token ), $headers ),
				'timeout'     => self::DEFAULT_TIMEOUT_SECONDS,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return self::decode( $response, $expected_status );
	}

	/**
	 * Issues an authenticated JSON POST request against the given cloud path.
	 *
	 * @param string               $path            The cloud-relative path, e.g. `/api/site-backup/backup`.
	 * @param array<string, mixed> $body            Optional JSON-encoded request body.
	 * @param int                  $expected_status The HTTP status this call considers success.
	 * @param int                  $timeout_seconds Overridable for a caller whose OWN execution budget is
	 *                                               tighter than an ordinary request's — `Brawnbase_Cloud_Client::abandon_archive_upload()`'s
	 *                                               own short default, added in Phase 27 session `27.5`
	 *                                               (`/code-review high`) after the plain default here was
	 *                                               found blocking a WP-Cron tick's own time budget and a
	 *                                               "Delete plugin" admin action for up to 15s.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function http_post_json( string $path, array $body = array(), int $expected_status = 202, int $timeout_seconds = self::DEFAULT_TIMEOUT_SECONDS ) {
		$token = self::token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$encoded = self::encode_body( $body );

		if ( is_wp_error( $encoded ) ) {
			return $encoded;
		}

		$response = wp_remote_post(
			self::api_base() . $path,
			array(
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'        => $encoded,
				'timeout'     => $timeout_seconds,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return self::decode( $response, $expected_status );
	}

	/**
	 * Issues an authenticated DELETE request against the given cloud path.
	 * `wp_remote_request()`, since the WP HTTP API has no DELETE shorthand.
	 *
	 * @param string $path            The cloud-relative path.
	 * @param int    $expected_status The HTTP status this call considers success.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function http_delete( string $path, int $expected_status = 200 ) {
		$token = self::token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_request(
			self::api_base() . $path,
			array(
				'method'      => 'DELETE',
				'headers'     => array( 'Authorization' => 'Bearer ' . $token ),
				'timeout'     => self::DEFAULT_TIMEOUT_SECONDS,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return self::decode( $response, $expected_status );
	}

	/**
	 * Issues an authenticated JSON PUT request against the given cloud path.
	 *
	 * PUT rather than POST because the settings sync (`docs/adr/0024`, session
	 * `12.8`) replaces a named, already-existing document rather than creating
	 * a new resource — and because the cloud route pairs it with a GET on the
	 * same path. `wp_remote_request()` rather than a `wp_remote_put()` helper:
	 * the WP HTTP API has no PUT shorthand, unlike `wp_remote_post()`.
	 *
	 * @param string               $path            The cloud-relative path, e.g. `/api/site-backup/settings`.
	 * @param array<string, mixed> $body            JSON-encoded request body.
	 * @param int                  $expected_status The HTTP status this call considers success.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function http_put_json( string $path, array $body = array(), int $expected_status = 200 ) {
		$token = self::token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$encoded = self::encode_body( $body );

		if ( is_wp_error( $encoded ) ) {
			return $encoded;
		}

		$response = wp_remote_request(
			self::api_base() . $path,
			array(
				'method'      => 'PUT',
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'        => $encoded,
				'timeout'     => self::DEFAULT_TIMEOUT_SECONDS,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return self::decode( $response, $expected_status );
	}

	/**
	 * Issues an authenticated `multipart/form-data` POST — the shape a real
	 * file upload needs, which `wp_remote_post()`'s own `'body'` array
	 * cannot build for us (it has no concept of a file part with its own
	 * `Content-Type`). Hand-built per RFC 2388, the standard recipe for a
	 * WP HTTP API file-upload proxy.
	 *
	 * @param string                                              $path            The cloud-relative path.
	 * @param array{name: string, filename: string, mime: string} $file            The field name, filename, and MIME type for the file part.
	 * @param string                                              $file_contents  The raw file bytes.
	 * @param array<string, string>                               $fields          Additional plain form fields.
	 * @param int                                                 $expected_status The HTTP status this call considers success.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function http_post_multipart( string $path, array $file, string $file_contents, array $fields, int $expected_status = 201 ) {
		$token = self::token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$boundary = wp_generate_password( 24, false );
		$eol      = "\r\n";
		$body     = '';

		foreach ( $fields as $field_name => $value ) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . $field_name . '"' . $eol . $eol;
			$body .= $value . $eol;
		}

		$body .= '--' . $boundary . $eol;
		$body .= 'Content-Disposition: form-data; name="' . $file['name'] . '"; filename="' . $file['filename'] . '"' . $eol;
		$body .= 'Content-Type: ' . $file['mime'] . $eol . $eol;
		$body .= $file_contents . $eol;
		$body .= '--' . $boundary . '--' . $eol;

		$response = wp_remote_post(
			self::api_base() . $path,
			array(
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
				),
				'body'        => $body,
				'timeout'     => self::UPLOAD_TIMEOUT_SECONDS,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return self::decode( $response, $expected_status );
	}

	/**
	 * The stored connection's plaintext token, or a `WP_Error` if this site
	 * is not connected.
	 *
	 * @return string|WP_Error
	 */
	private static function token() {
		$state = Store::get();

		if ( null === $state ) {
			// `status => 401`: without it, `error_status()`
			// (`Brawnbase_Dam_Picker`) fell back to a generic 502 for
			// what is actually an authentication/connection-state problem —
			// a connection revoked/expired mid-session while a media modal
			// is already open (`/code-review high 207` finding).
			return new WP_Error(
				'brawnbase_not_connected',
				__( 'This site is not connected to Brawnbase.', 'brawnbase' ),
				array( 'status' => 401 )
			);
		}

		return $state['token'];
	}

	/**
	 * The Brawnbase cloud's base URL, with no trailing slash.
	 */
	private static function api_base(): string {
		return untrailingslashit( BRAWNBASE_API_BASE );
	}

	/**
	 * A request body as JSON, or `''` for none.
	 *
	 * `wp_json_encode()` returns false for a value JSON cannot hold (`INF`,
	 * `NAN`, nesting past its depth); it repairs invalid UTF-8 itself. Sending
	 * that false would post an empty body, which the cloud reads as a
	 * different request.
	 *
	 * @param array<string, mixed> $body The request body.
	 * @return string|WP_Error
	 */
	private static function encode_body( array $body ) {
		if ( array() === $body ) {
			return '';
		}

		$encoded = wp_json_encode( $body );

		if ( false === $encoded ) {
			return new WP_Error( 'brawnbase_request_not_encodable', __( 'This request could not be sent to Brawnbase: it holds a value JSON cannot represent.', 'brawnbase' ) );
		}

		return $encoded;
	}

	/**
	 * Turns a raw `wp_remote_*()` result into either the decoded JSON body
	 * or a `WP_Error` carrying the HTTP status in its error data.
	 *
	 * @param array<string, mixed>|WP_Error $response        The raw WP HTTP API result.
	 * @param int                           $expected_status The HTTP status this call considers success.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function decode( $response, int $expected_status ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status  = wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $expected_status !== $status ) {
			$message = is_array( $decoded ) && isset( $decoded['message'] ) && is_string( $decoded['message'] )
				? $decoded['message']
				/* translators: %d: HTTP status code returned by the Brawnbase cloud. */
				: sprintf( __( 'Unexpected response from Brawnbase (HTTP %d).', 'brawnbase' ), $status );

			// `retry_after` is carried through so a caller that RETRIES can honour
			// the server's own pacing rather than guessing (session `4.12b`).
			// Laravel's ThrottleRequests emits `Retry-After` on every 429; the
			// key is simply absent for any other status, so a caller checking it
			// needs no status test of its own beyond the one it already does.
			$data = array( 'status' => $status );

			// The decoded body travels with the error, not just the message.
			// A 409 from the settings sync (`docs/adr/0024` decision 5) carries
			// the WINNING document, and the whole point of returning it is that
			// the loser can re-render from it in one step instead of refetching
			// — which a message-only WP_Error would throw away.
			if ( is_array( $decoded ) ) {
				$data['body'] = $decoded;
			}

			$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );

			if ( '' !== $retry_after && is_numeric( $retry_after ) ) {
				$data['retry_after'] = (int) $retry_after;
			}

			return new WP_Error( 'brawnbase_http_' . $status, $message, $data );
		}

		return is_array( $decoded ) ? $decoded : array();
	}
}
