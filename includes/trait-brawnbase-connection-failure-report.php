<?php
/**
 * What the plugin's failure reports to the cloud share.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-cloud-http.php';

/**
 * The one route both failure reports post to, `POST
 * /api/wp-connect/connection-failures` (`ReportConnectionFailureController`),
 * how long they wait for it, and how they read the status of the call that
 * failed: `Brawnbase_Rotation_Failure_Report` (`plans/phase_112.md` `112.1k`)
 * and `Brawnbase_Dam_Usage_Refusal_Report` (`112.1o`). One home, so the two
 * kinds cannot drift apart.
 */
trait Brawnbase_Connection_Failure_Report {

	use Brawnbase_Cloud_Http;

	/**
	 * The cloud's route.
	 *
	 * @return string
	 */
	private static function failure_report_path(): string {
		return '/api/wp-connect/connection-failures';
	}

	/**
	 * A report runs in a WP-Cron request right after the call that failed,
	 * which may itself have waited out its own timeout, so it gets less: a
	 * slow report must not take the rest of the request's time budget.
	 *
	 * @return int Seconds.
	 */
	private static function failure_report_timeout(): int {
		return 5;
	}

	/**
	 * The HTTP status the failed call was answered with, or 0 when it had
	 * none: no answer at all, or a value no real status takes.
	 *
	 * @param WP_Error $failure The failed call's error.
	 * @return int
	 */
	private static function failure_status( WP_Error $failure ): int {
		$data   = $failure->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) && is_numeric( $data['status'] ) ? (int) $data['status'] : 0;

		return $status >= 100 && $status <= 599 ? $status : 0;
	}

	/**
	 * Post a report, signed with the credential the failed call used.
	 *
	 * @param array<string, mixed> $body  The report.
	 * @param string               $token The credential.
	 * @return bool Whether the cloud accepted it.
	 */
	private static function post_failure_report( array $body, string $token ): bool {
		$encoded = self::encode_body( $body );

		if ( is_wp_error( $encoded ) ) {
			return false;
		}

		$response = wp_remote_post(
			self::api_base() . self::failure_report_path(),
			array(
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'        => $encoded,
				'timeout'     => self::failure_report_timeout(),
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		return ! is_wp_error( self::decode( $response, 202 ) );
	}
}
