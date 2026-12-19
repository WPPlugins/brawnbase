<?php
/**
 * Tells the Brawnbase cloud that it refused DAM usage reports.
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
 * A usage report the cloud refused (`Brawnbase_Plugin::run_dam_usage_reconcile()`)
 * used to be written only to `debug.log`, and only under `WP_DEBUG_LOG`. The
 * retry kept it from being lost while the cloud was unreachable, but a report
 * the cloud keeps refusing was never seen, and an image it added stayed
 * unrecorded: the Asset Library called it unused and offered to delete what a
 * live post still shows (`plans/phase_112.md` `112.1o`). This class reports the
 * refusal through `112.1k`'s route, which holds those images in the library
 * until a later accepted report names them.
 *
 * **What counts.** Only a refusal: a 4xx other than a 401, which a report
 * signed with the same credential would meet too, and a 429, which is pacing
 * the retry already waits out. An unreachable cloud or a 5xx is the retry's
 * business. A 403 is a paused site only when the cloud says so
 * (`EnsureSiteIsActive` names the site's status as `siteStatus`); another 403,
 * a missing scope or a firewall in front of the cloud, goes as its status.
 * Only the refused report's additions go, as UUIDs: a refused removal leaves
 * an image counted as used, which errs the safe way.
 *
 * **One report a request, at most.** WP-Cron runs every due event in one
 * request, so a bulk edit on a paused site can be refused chunk after chunk;
 * a report for each would add a call, and up to its timeout, per chunk.
 * Instead each refusal is noted ({@see self::note()}), and at `shutdown` one
 * report goes for the request ({@see self::flush()}), the first refusal's code
 * with every image the request's refusals added, up to the plugin's own chunk
 * size. More than that are sampled at random, so over the hourly retries every
 * image is reported in the end rather than the same hundred each time; the
 * cloud's own cap (`medialibrary.max_asset_usage_ids_per_request`) is the
 * larger, so the report fits. Each retry that is refused again reports again,
 * which is how the cloud measures how long the refusal has lasted.
 *
 * It is signed only with the credential that was refused: a site reconnected
 * since (another account, or a rotation that stored a new credential) never
 * has another connection's images held against it. Nothing is kept on the
 * site past the request, as for `Brawnbase_Rotation_Failure_Report`. The site
 * adds no endpoint of its own.
 */
final class Brawnbase_Dam_Usage_Refusal_Report {

	use Brawnbase_Connection_Failure_Report;

	/**
	 * The kind of failure, as the cloud's `SiteConnectionFailureKind` names it.
	 */
	private const KIND = 'dam_usage_reconcile';

	/**
	 * The most asset ids one report carries: the usage scanner's own chunk
	 * size (`Brawnbase_Dam_Usage_Scanner::MAX_IDS_PER_CHUNK`), under the
	 * cloud's cap.
	 */
	private const MAX_ASSET_IDS = 100;

	/**
	 * The status a paused site's refusal carries, with `siteStatus`.
	 */
	private const FORBIDDEN = 403;

	/**
	 * The status the cloud answers a malformed report with.
	 */
	private const UNPROCESSABLE = 422;

	/**
	 * Statuses that are not the cloud refusing this report.
	 */
	private const NOT_A_REFUSAL = array( 401, 429 );

	/**
	 * This request's first refusal, and the credential it was refused with.
	 *
	 * @var array{code: string, http_status: int|null, token: string}|null
	 */
	private static ?array $refusal = null;

	/**
	 * Every image this request's refusals added, as keys.
	 *
	 * @var array<string, true>
	 */
	private static array $asset_ids = array();

	/**
	 * Note a refused usage report; the request's one report goes at `shutdown`.
	 *
	 * @param WP_Error           $failure What the usage report returned.
	 * @param array<int, string> $added   The asset ids the refused report added.
	 * @return bool Whether it was a refusal worth reporting.
	 */
	public static function note( WP_Error $failure, array $added ): bool {
		$refusal = self::refusal_of( $failure );
		$ids     = array_filter( $added, 'wp_is_uuid' );
		$state   = Store::get();

		if ( null === $refusal || array() === $ids || null === $state ) {
			return false;
		}

		if ( null === self::$refusal ) {
			self::$refusal = $refusal + array( 'token' => $state['token'] );
			add_action( 'shutdown', array( __CLASS__, 'send_at_shutdown' ) );
		}

		foreach ( $ids as $id ) {
			self::$asset_ids[ $id ] = true;
		}

		return true;
	}

	/**
	 * The `shutdown` action: the request's report, once its events have run.
	 *
	 * @return void
	 */
	public static function send_at_shutdown(): void {
		self::flush();
	}

	/**
	 * Send the request's report, if a refusal was noted, and forget it. A
	 * report the cloud does not accept is not kept: the refused usage call's
	 * hourly retry is refused again and reports again.
	 *
	 * @return bool Whether the cloud accepted a report.
	 */
	public static function flush(): bool {
		$refusal       = self::$refusal;
		$asset_ids     = array_keys( self::$asset_ids );
		self::$refusal = null;

		self::$asset_ids = array();
		remove_action( 'shutdown', array( __CLASS__, 'send_at_shutdown' ) );

		if ( null === $refusal ) {
			return false;
		}

		// From the database, not this request's object cache: a disconnect or
		// reconnect in another request meanwhile must stop the report
		// (`113.6`'s review, as finding E).
		$state = Store::get_from_database();

		if ( null === $state || ! hash_equals( $refusal['token'], $state['token'] ) ) {
			return false;
		}

		if ( count( $asset_ids ) > self::MAX_ASSET_IDS ) {
			shuffle( $asset_ids );
			$asset_ids = array_slice( $asset_ids, 0, self::MAX_ASSET_IDS );
		}

		$body = array(
			'kind'      => self::KIND,
			'code'      => $refusal['code'],
			'asset_ids' => $asset_ids,
		);

		if ( null !== $refusal['http_status'] ) {
			$body['http_status'] = $refusal['http_status'];
		}

		return self::post_failure_report( $body, $refusal['token'] );
	}

	/**
	 * The cloud's code for a refusal, or null when the failure is not one.
	 *
	 * @param WP_Error $failure The usage report's error.
	 * @return array{code: string, http_status: int|null}|null
	 */
	private static function refusal_of( WP_Error $failure ): ?array {
		$status = self::failure_status( $failure );

		if ( $status < 400 || $status > 499 || in_array( $status, self::NOT_A_REFUSAL, true ) ) {
			return null;
		}

		$data   = $failure->get_error_data();
		$paused = is_array( $data ) && isset( $data['body'] ) && is_array( $data['body'] ) && isset( $data['body']['siteStatus'] );

		if ( self::FORBIDDEN === $status && $paused ) {
			return array(
				'code'        => 'site_inactive',
				'http_status' => null,
			);
		}

		if ( self::UNPROCESSABLE === $status ) {
			return array(
				'code'        => 'report_invalid',
				'http_status' => null,
			);
		}

		return array(
			'code'        => 'unexpected_status',
			'http_status' => $status,
		);
	}
}
