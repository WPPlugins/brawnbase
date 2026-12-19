<?php
/**
 * Tells the Brawnbase cloud that the scheduled credential rotation failed.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-connection-failure-report.php';

/**
 * A failed `Brawnbase_Credential_Rotator::rotate()` used to be written only to
 * `debug.log`, and only under `WP_DEBUG_LOG`, so on a production site nobody
 * saw it until the credential expired and the site disconnected
 * (`plans/phase_112.md` `112.1k`). The owner chose the Brawnbase dashboard,
 * where they look, over a Site Health test: this class sends the failure to
 * `POST /api/wp-connect/connection-failures`, which puts it on the site's card
 * and in the bell until a later rotation succeeds.
 *
 * What it sends is a kind, a code and, for an unexpected answer, its HTTP
 * status: never a credential, a message or the site's clock. The cloud words
 * what the owner reads.
 *
 * It is sent in the cron run that failed, after that run has scheduled its
 * retry, and nothing is kept on the site. The cloud's row is the record: each
 * later attempt either fails, and reports again, or succeeds, which clears the
 * row (`RotateCredentialController`). A copy kept here would never be what a
 * later run sends (`112.1k`'s review, finding 3). The first attempt matters
 * most when the cloud has already issued a new credential the site could not
 * store: the old one works only for the rotation's grace window, so the report
 * goes at once, with the credential the rotation used.
 *
 * The site adds no endpoint of its own: this is one outbound call, through
 * WordPress's HTTP API, on the authenticated surface the plugin already uses.
 */
final class Brawnbase_Rotation_Failure_Report {

	use Brawnbase_Connection_Failure_Report;

	/**
	 * The kind of failure, as the cloud's `SiteConnectionFailureKind` names it.
	 */
	private const KIND = 'credential_rotation';

	/**
	 * The status the cloud answers a credential it no longer accepts with.
	 */
	private const UNAUTHORIZED = 401;

	/**
	 * Send a failed rotation, with the credential the rotation used.
	 *
	 * Nothing is sent when that credential is no longer the one stored (the
	 * site was reconnected or disconnected while the rotation ran, so the
	 * failure belongs to a connection that has gone), or when the cloud
	 * refused it with a 401 (a report it signs would be refused the same way).
	 *
	 * @param WP_Error $failure What `Brawnbase_Credential_Rotator::rotate()` returned.
	 * @param string   $token   The credential the rotation presented.
	 * @return bool Whether the cloud accepted the report.
	 */
	public static function send( WP_Error $failure, string $token ): bool {
		// From the database, not this request's object cache: the reconnect
		// or disconnect is another request's (`113.6`'s security pass, E).
		$state = Store::get_from_database();

		if ( null === $state || ! hash_equals( $token, $state['token'] ) ) {
			return false;
		}

		$body = self::body( $failure );

		if ( null === $body ) {
			return false;
		}

		return self::post_failure_report( $body, $token );
	}

	/**
	 * The report's body, or null when there is nothing the cloud could accept.
	 *
	 * The rotator's error codes are the cloud's (`CredentialRotationFailureCode`),
	 * so they go as they are. The one value checked is the status, which the
	 * cloud requires with `unexpected_status` and only between 100 and 599: an
	 * answer with no real status is a request that failed.
	 *
	 * @param WP_Error $failure The rotation's error.
	 * @return array{kind: string, code: string, http_status?: int}|null
	 */
	private static function body( WP_Error $failure ): ?array {
		$code = (string) $failure->get_error_code();

		if ( 'unexpected_status' !== $code ) {
			return array(
				'kind' => self::KIND,
				'code' => $code,
			);
		}

		$status = self::failure_status( $failure );

		if ( self::UNAUTHORIZED === $status ) {
			return null;
		}

		if ( 0 === $status ) {
			return array(
				'kind' => self::KIND,
				'code' => 'request_failed',
			);
		}

		return array(
			'kind'        => self::KIND,
			'code'        => $code,
			'http_status' => $status,
		);
	}
}
