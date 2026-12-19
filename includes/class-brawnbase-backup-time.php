<?php
/**
 * A backup's date and time as the site owner reads it: in the site's own
 * timezone and formats.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * *"Today, 5:00 PM"*, *"Yesterday, 5:00 PM"*, *"3 days ago, 5:00 PM"*, then the
 * date: the dashboard's wording (`SiteBackupStatusPresenter::dateLabel()`, the
 * approved mockup of session 4.1), told on the site's clock and calendar
 * (`wp_timezone()`, Settings → General) in its own date and time formats, as
 * the rest of wp-admin is (`plans/phase_105.md` `105.9af`).
 *
 * The cloud sends each backup's start as an instant (`startedAt`, ISO 8601 in
 * UTC) beside its `dateLabel`, which is worded in the cloud's UTC: a site in
 * Los Angeles read its 5 PM backup as *"Today, 1:00 AM"*. The label is kept
 * only for a cloud that sends no instant.
 *
 * Days are counted as calendar days on the site's calendar, compared as UTC
 * midnights, so a clock change never makes a day 23 hours long, and a backup
 * two days old but under 48 hours never reads "1 day ago". A time on a later
 * day than now (clock skew) reads as today.
 */
final class Brawnbase_Backup_Time {

	/**
	 * The days a time is still worded relative to today before it reads as a
	 * date: the dashboard's convention, so both screens agree.
	 */
	private const RELATIVE_DAYS = 7;

	/**
	 * The cloud's `startedAt` as a Unix time, or null when it is absent or is
	 * not an ISO 8601 instant with its offset: an older cloud sends none, and
	 * the cloud is semi-trusted, so a relative phrase such as "now" or a date
	 * with no zone is never read as a time.
	 *
	 * @param mixed $started_at The cloud's `startedAt`.
	 */
	public static function instant( $started_at ): ?int {
		if ( ! is_string( $started_at ) || '' === $started_at ) {
			return null;
		}

		$instant = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $started_at );
		$errors  = DateTimeImmutable::getLastErrors();

		if ( false === $instant || ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			return null;
		}

		return $instant->getTimestamp();
	}

	/**
	 * The label for one backup time the cloud sent.
	 *
	 * A time on a later calendar day than now reads as today, as the cloud's
	 * `dateLabel()` and the dashboard read clock skew, so the screens agree.
	 *
	 * @param int|null $timestamp When the backup started ({@see self::instant()}), or null when the cloud did not say.
	 * @param mixed    $fallback  The cloud's `dateLabel`, shown when there is no instant to read or the site has no time format.
	 * @param int|null $now       The current Unix time; null for the real clock (tests pass one).
	 */
	public static function label( ?int $timestamp, $fallback, ?int $now = null ): string {
		$fallback = is_scalar( $fallback ) ? (string) $fallback : '';

		if ( null === $timestamp ) {
			return $fallback;
		}

		$time = wp_date( (string) get_option( 'time_format' ), $timestamp );

		// A site whose time format is blank would read "Today, ".
		if ( ! is_string( $time ) || '' === $time ) {
			return $fallback;
		}

		$days_ago = max( 0, self::calendar_day( $now ?? time() ) - self::calendar_day( $timestamp ) );

		if ( 0 === $days_ago ) {
			/* translators: %s: the time a backup started, in the site's time format. */
			return sprintf( __( 'Today, %s', 'brawnbase' ), $time );
		}

		if ( 1 === $days_ago ) {
			/* translators: %s: the time a backup started, in the site's time format. */
			return sprintf( __( 'Yesterday, %s', 'brawnbase' ), $time );
		}

		if ( $days_ago < self::RELATIVE_DAYS ) {
			return sprintf(
				/* translators: 1: how many days ago a backup started (2 to 6), 2: the time it started, in the site's time format. */
				_n( '%1$d day ago, %2$s', '%1$d days ago, %2$s', $days_ago, 'brawnbase' ),
				$days_ago,
				$time
			);
		}

		$date = wp_date( (string) get_option( 'date_format' ), $timestamp );

		if ( ! is_string( $date ) || '' === $date ) {
			return $fallback;
		}

		return sprintf(
			/* translators: 1: the date a backup started, in the site's date format, 2: the time, in its time format. */
			__( '%1$s, %2$s', 'brawnbase' ),
			$date,
			$time
		);
	}

	/**
	 * A Unix time's calendar day on the site's calendar, as days since the
	 * epoch.
	 *
	 * @param int $timestamp A Unix time.
	 */
	private static function calendar_day( int $timestamp ): int {
		$day = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );

		return intdiv( (int) ( new DateTimeImmutable( $day, new DateTimeZone( 'UTC' ) ) )->getTimestamp(), DAY_IN_SECONDS );
	}
}
