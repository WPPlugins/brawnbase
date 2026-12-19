<?php
/**
 * The plugin's one check-in with the Brawnbase cloud.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';
require_once __DIR__ . '/class-brawnbase-cloud-client.php';
require_once __DIR__ . '/class-brawnbase-containment.php';
require_once __DIR__ . '/class-brawnbase-fresh-option.php';

/**
 * One call in place of those the archive tick once made on every tick
 * (`plans/phase_105.md` `105.9ci`): the capture preference, the settings
 * document and the run status. Measured on
 * brawnbase.site on 2026-11-21: about 660 calls in a day, all answering
 * "nothing to do"; at the 300 s cap, 1,152 a day per site.
 *
 * **The cloud names the next check** (`nextCheckSeconds`): five minutes while
 * there is work for this site or the cloud cannot reach it, a day once it has
 * had nothing new to say for a while. Between check-ins the WP-Cron tick
 * still runs and does its local work from the last answer: it skips only the
 * call. Nothing waits on the long interval, because everything that changes
 * reaches the site sooner another way:
 *
 * - **A change made in the cloud** sends this site one signed request
 *   (`SiteWorkDrive::nudge()`), which runs a tick through
 *   `POST brawnbase/v1/work/advance` ({@see Brawnbase_Work_Runner}), and
 *   that request owes a check-in to the tick it starts ({@see self::owe()}).
 * - **A change made here** to what this site captures goes out at once: any
 *   check-in whose capture preference differs from the last one sent is
 *   made whatever the interval, from the tick or from the settings screen's
 *   next load ({@see self::send_if_preference_changed()}).
 *
 * **An unchanged answer is a few bytes and is not applied again.** Each
 * check-in sends the version of the last answer this site applied; the cloud
 * answers the version alone when nothing differs.
 *
 * **Each part of the answer is applied as its own call once was.** `run`
 * replaces the status read the capture reconciles against, and records the
 * site's pause as the status read did; `settings` replaces the settings pull
 * ({@see Brawnbase_Settings_Sync::store_from_check_in()}). A part the cloud
 * leaves out is one this credential or the site's state does not allow: the
 * settings mirror then stays as it was, as a refused pull left it, and the run
 * is forgotten, since without the backup scope there is no run this site may
 * capture for. Any other part is ignored, such as the `cleanRestores` the
 * cloud sends versions that could still write a fix (`plans/phase_112.md`
 * `112.6`).
 *
 * **Cost, at its cap:** one request per check-in, two when the answer changes
 * what this site captures (the preference it reports is then out of date,
 * and goes again at once). Per tick, the reads of this state and of the
 * capture components (the settings mirror and its local fallback, unloaded
 * options), and one write per call made.
 */
final class Brawnbase_Check_In {

	use Brawnbase_Archive_Log;

	/**
	 * What the last check-in left: the answer's version, when the next one is
	 * due, the capture preference it sent, and the last `run` part applied.
	 * Autoload no: read on a tick and a few admin loads, never a page view.
	 */
	public const OPTION = 'brawnbase_check_in';

	/**
	 * A check-in owed whatever the interval: set when the cloud's request or
	 * a click starts work ({@see self::owe()}), cleared by the check-in that
	 * pays it. Its own option, read by the next tick that runs, so it survives
	 * what a flag passed to one tick would not: a server that cannot end the
	 * response early, whose tick runs later from WP-Cron (`spawn_cron()`), and
	 * a tick already holding the lock, which turns the driven one away.
	 */
	public const OWED_OPTION = 'brawnbase_check_in_owed';

	/**
	 * The cloud's interval while there is work (its `active_interval_seconds`),
	 * and the archive cron's own default: taken when the cloud names none or
	 * one it should not, and the most often anything the cloud's drive asks
	 * for is done ({@see self::once_per_active_interval()}).
	 */
	public const ACTIVE_INTERVAL_SECONDS = 5 * MINUTE_IN_SECONDS;

	/**
	 * The shortest interval taken from the cloud: WP-Cron's own floor for the
	 * archive tick (`Brawnbase_Archive_Cron::interval_seconds()`). The most a
	 * semi-trusted cloud can ask for is one call per tick, which the old
	 * build made four times over.
	 */
	private const MIN_INTERVAL_SECONDS = MINUTE_IN_SECONDS;

	/**
	 * The longest interval taken from the cloud. A bound, not the business
	 * value: the cloud's `idle_ceiling_seconds` is a day (owner, 2026-11-27),
	 * runtime-tunable there, and this lets it rise without a plugin release
	 * while a check-in still happens at least weekly.
	 */
	private const MAX_INTERVAL_SECONDS = WEEK_IN_SECONDS;

	/**
	 * How early a check-in counts as due. WP-Cron schedules the next tick from
	 * this one's timestamp, while the check-in names its interval from the
	 * moment its call was made, seconds into the tick; without this the tick
	 * five minutes on would find the check-in a few seconds short, skip it,
	 * and a site the cloud cannot reach would check in every ten minutes, not
	 * five. A bound, under the archive tick's own interval floor.
	 */
	private const DUE_EARLY_SECONDS = MINUTE_IN_SECONDS;

	/**
	 * The longest answer version kept: the cloud's `SiteCheckInRequest` refuses
	 * a longer one.
	 */
	private const MAX_VERSION_LENGTH = 64;

	/**
	 * The capture preference the settings screen last tried to send
	 * ({@see self::send_if_preference_changed()}): its own row, so the screen
	 * can mark it without waiting for a check-in under way, and a check-in
	 * that carries it clears it.
	 */
	public const ATTEMPTED_OPTION = 'brawnbase_check_in_attempted';

	/**
	 * Held while a check-in's call is under way ({@see Brawnbase_Tick_Lock}).
	 * The tick, connecting, Back up now and the settings screen each check
	 * in, and each writes what its answer said: one at a time, so an older
	 * answer never lands over a newer one (a capture reconciled against a run
	 * the newer one had moved past would be thrown away).
	 */
	public const LOCK_OPTION = 'brawnbase_check_in_lock';

	/**
	 * How long a check-in waits for one under way: past one call's own
	 * timeout (`Brawnbase_Cloud_Http`'s 15 seconds) and its answer applied. A
	 * bound, not a business value; one that does not end in it is owed to
	 * the next tick.
	 */
	private const LOCK_WAIT_SECONDS = 20;

	/**
	 * How often a check-in waiting for one under way looks again.
	 */
	private const LOCK_POLL_MICROSECONDS = 250000;

	/**
	 * Held while a drive's request has owed a check-in recently
	 * (`Brawnbase_Rest_Controller::post_work_advance()`).
	 */
	public const DRIVE_CHECK_IN_TRANSIENT = 'brawnbase_drive_check_in';

	/**
	 * Whether this request holds {@see self::LOCK_OPTION}, so a check-in it
	 * makes inside one (the settings screen's, the second call of
	 * {@see self::send()}) does not wait on itself.
	 *
	 * @var bool
	 */
	private static bool $holding = false;

	/**
	 * The tick's check-in: made when due, when one is owed
	 * ({@see self::owe()}), when `$forced`, or when the capture preference has
	 * changed since the last one; otherwise skipped, and the tick works from
	 * the last answer.
	 *
	 * @param bool $forced Whether the call is made whatever the interval: before a settings push, which needs the current document as its base.
	 * @return array{made: bool, run: array<string, mixed>|null, busy?: true}|WP_Error Whether this tick checked in, the run part the tick reconciles against (null when this credential may not back up), and `busy` when a check-in under way kept this one from starting; a failed call as its error, after which the tick does nothing it would need a fresh answer for.
	 */
	public static function run( bool $forced = false ) {
		if ( ! $forced && ! self::is_due() ) {
			return array(
				'made' => false,
				'run'  => self::stored()['run'],
			);
		}

		$result = self::locked(
			static function () use ( $forced ) {
				// Another check-in may have paid what was owed, or made the one
				// due, while this waited for it.
				if ( ! $forced && ! self::is_due() ) {
					return array(
						'made' => false,
						'run'  => self::stored()['run'],
					);
				}

				$answer = self::send();

				return is_wp_error( $answer ) ? $answer : array(
					'made' => true,
					'run'  => self::stored()['run'],
				);
			}
		);

		// One under way did not end in time: it is answering for this site,
		// and the tick works from the last answer, owing the next a check-in.
		// `busy` tells the tick not to wait for it again this tick.
		if ( null === $result ) {
			self::owe();

			return array(
				'made' => false,
				'run'  => self::stored()['run'],
				'busy' => true,
			);
		}

		return $result;
	}

	/**
	 * Whether the tick's check-in is due: owed, the capture preference changed
	 * since the last one, or the cloud's interval (less a minute) has passed.
	 */
	private static function is_due(): bool {
		$stored = self::stored();

		return self::is_owed() || time() >= $stored['next_at'] - self::DUE_EARLY_SECONDS || self::preference() !== $stored['preference'];
	}

	/**
	 * Checks in now: connecting, Back up now, and a tick whose check-in is due
	 * or owed. The answer is applied before this returns. One at a time
	 * ({@see self::LOCK_OPTION}): one that cannot start owes the next tick a
	 * check-in.
	 *
	 * @return array<string, mixed>|WP_Error The decoded answer, or why there is none.
	 */
	public static function send() {
		if ( ! self::$holding ) {
			$result = self::locked( array( __CLASS__, 'send' ) );

			if ( null === $result ) {
				self::owe();

				return new WP_Error( 'brawnbase_check_in_busy', __( 'Another check-in with Brawnbase is under way; the next scheduled task checks in again.', 'brawnbase' ) );
			}

			return $result;
		}

		$sent   = self::preference();
		$answer = self::call( $sent );

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		// The settings just applied can change what this site captures (the
		// capture components are cloud-owned, `docs/adr/0024`), and the cloud
		// closes a run on the preference it holds. Said again at once, never
		// left for the next interval. Should this one fail, the first answer
		// stands, and the preference it kept differs from this site's, so the
		// next tick sends it ({@see self::run()}).
		$now = self::preference();

		if ( $now !== $sent ) {
			$again = self::call( $now );

			if ( ! is_wp_error( $again ) ) {
				return $again;
			}
		}

		return $answer;
	}

	/**
	 * Owes a check-in to the next tick that runs: the cloud's request
	 * (`POST brawnbase/v1/work/advance`, its drive or its nudge) and Back up
	 * now, each of which may have started work this site learns of only from
	 * a fresh answer (`plans/phase_105.md` `105.9ci`). Written before the tick
	 * is deferred, in the request itself. A new token each time, so a check-in
	 * already under way pays only the debt it saw before its call.
	 */
	public static function owe(): void {
		$token = wp_generate_uuid4();

		// From the row, not this request's copy, which may be one the check-in
		// that pays has since deleted. Should it delete the row between the
		// read and the update, the update finds nothing, and the debt is added
		// back (core's add_option() is an upsert).
		Brawnbase_Fresh_Option::forget_cached( self::OWED_OPTION );

		if ( ! update_option( self::OWED_OPTION, $token, false ) ) {
			Brawnbase_Fresh_Option::forget_cached( self::OWED_OPTION );
			add_option( self::OWED_OPTION, $token, '', false );
		}
	}

	/**
	 * Whether a check-in is owed.
	 */
	private static function is_owed(): bool {
		return is_string( get_option( self::OWED_OPTION ) );
	}

	/**
	 * {@see self::send()} for a caller with nobody to show a failure to
	 * (connecting, Back up now, the settings screen): a failure is logged,
	 * and the tick checks in again.
	 */
	public static function send_or_log(): void {
		$result = self::send();

		if ( is_wp_error( $result ) ) {
			self::log_archive_error( 'check_in', $result );
		}
	}

	/**
	 * Whether the last answer named a running backup: the cloud's requests to
	 * this site are then its drive, every few seconds, not a nudge
	 * (`Brawnbase_Rest_Controller::post_work_advance()`). Read through
	 * {@see self::running_backup_ids()}, so an entry that is no id (`null`)
	 * names no backup here either.
	 */
	public static function knows_a_running_backup(): bool {
		return array() !== self::running_backup_ids();
	}

	/**
	 * The backups the last answer named running, by id. The cloud names each
	 * by its UUID, so an entry that is no non-empty string (`null`, a
	 * boolean, `''`) is dropped rather than read as a backup.
	 *
	 * @return list<string>
	 */
	public static function running_backup_ids(): array {
		$run   = self::stored()['run'];
		$ids   = is_array( $run ) && is_array( $run['runningBackupIds'] ?? null ) ? $run['runningBackupIds'] : array();
		$named = array();

		foreach ( $ids as $id ) {
			if ( is_string( $id ) && '' !== $id ) {
				$named[] = $id;
			}
		}

		return $named;
	}

	/**
	 * Whether `$name` may be done now, and if so, that it is taken for the
	 * next {@see self::ACTIVE_INTERVAL_SECONDS} seconds: for work the cloud's
	 * drive would otherwise ask for every few seconds (a check-in owed, an
	 * Image CDN read) and a settings push retried after a failure, none of
	 * which needs doing more often than the cloud's own interval while work
	 * runs.
	 *
	 * @param string $name A transient name, unique to the work.
	 */
	public static function once_per_active_interval( string $name ): bool {
		if ( false !== get_transient( $name ) ) {
			return false;
		}

		return set_transient( $name, 1, self::ACTIVE_INTERVAL_SECONDS );
	}

	/**
	 * The settings screen's load after a save (`Brawnbase_Settings_Page::maybe_push_settings()`):
	 * a change to what this site captures reaches the cloud now, before a run
	 * the cloud opens next waits or closes on the old preference.
	 *
	 * Tried once per preference, as the screen's settings push is
	 * (`Brawnbase_Settings_Sync::push_if_unattempted()`): a cloud that cannot
	 * be reached must not hold every later load of the screen for its
	 * timeout, and the tick retries a check-in that failed. Nothing is sent
	 * before this site's first check-in, which connecting and the tick make:
	 * there is no change to report yet.
	 */
	public static function send_if_preference_changed(): void {
		// Not connected: there is no cloud to tell, and the settings screen
		// loads this on every view.
		if ( null === Store::get() || ! self::preference_untried() ) {
			return;
		}

		// Marked before the wait, so a check-in under way that does not end in
		// time holds no later load of the screen too: the tick sends it.
		update_option( self::ATTEMPTED_OPTION, self::preference(), false );

		$result = self::locked(
			static function () {
				// Read again: another check-in may have carried it meanwhile.
				return self::preference() === self::stored()['preference'] ? null : self::send();
			}
		);

		// Not had in time, or carried meanwhile: either way the tick sends a
		// preference the cloud does not hold ({@see self::is_due()}).
		if ( is_wp_error( $result ) ) {
			self::log_archive_error( 'check_in', $result );
		}
	}

	/**
	 * Whether this site's capture preference differs from the one the last
	 * check-in sent and from one the settings screen already tried. Nothing
	 * before this site's first check-in: there is no change to report yet.
	 */
	private static function preference_untried(): bool {
		$stored     = self::stored();
		$preference = self::preference();

		if ( null === $stored['preference'] || $preference === $stored['preference'] ) {
			return false;
		}

		return self::stored_preference( get_option( self::ATTEMPTED_OPTION ) ) !== $preference;
	}

	/**
	 * How long a request waits for a check-in under way to free
	 * {@see self::LOCK_OPTION}: a check-in, and a restore's switch before it
	 * closes the site (`Brawnbase_Restore_Switch`).
	 *
	 * @return int Seconds.
	 */
	public static function lock_wait_seconds(): int {
		/**
		 * Filters how long a check-in waits for one under way, in seconds.
		 *
		 * @param int $seconds Default 20.
		 */
		return max( 0, (int) apply_filters( 'brawnbase_check_in_lock_wait_seconds', self::LOCK_WAIT_SECONDS ) );
	}

	/**
	 * Takes {@see self::LOCK_OPTION}, waiting up to
	 * {@see self::lock_wait_seconds()} for a check-in under way to end, or
	 * trying once: a check-in, and a restore's switch, which holds it from
	 * its snapshot of the check-in's state until it writes it back
	 * (`Brawnbase_Restore_Switch`, `plans/phase_112.md` `112.15`).
	 *
	 * @param bool $wait Whether to wait, or try once.
	 * @return string|null The token, to release with `Brawnbase_Tick_Lock::release()`; null when it stayed held.
	 */
	public static function take_lock( bool $wait ): ?string {
		require_once __DIR__ . '/class-brawnbase-tick-lock.php';

		$deadline = microtime( true ) + ( $wait ? self::lock_wait_seconds() : 0 );
		$token    = Brawnbase_Tick_Lock::acquire( self::LOCK_OPTION );

		while ( null === $token && microtime( true ) < $deadline ) {
			usleep( self::LOCK_POLL_MICROSECONDS );
			$token = Brawnbase_Tick_Lock::acquire( self::LOCK_OPTION );
		}

		return $token;
	}

	/**
	 * Runs `$work` holding {@see self::LOCK_OPTION}, waiting up to
	 * {@see self::LOCK_WAIT_SECONDS} for a check-in under way to end.
	 *
	 * @param callable $work What to run.
	 * @return mixed `$work`'s answer, or null when the lock was not had.
	 */
	private static function locked( callable $work ) {
		if ( self::$holding ) {
			return $work();
		}

		$token = self::take_lock( true );

		if ( null === $token ) {
			return null;
		}

		self::$holding = true;

		// The check-in this one waited for wrote the rows in another request:
		// this request's copies are as they were before it.
		Brawnbase_Fresh_Option::forget_cached( self::OPTION );
		Brawnbase_Fresh_Option::forget_cached( self::OWED_OPTION );
		Brawnbase_Fresh_Option::forget_cached( self::ATTEMPTED_OPTION );

		try {
			return $work();
		} finally {
			self::$holding = false;
			Brawnbase_Tick_Lock::release( self::LOCK_OPTION, $token );
		}
	}

	/**
	 * Forgets everything a check-in left: on connect and disconnect, since
	 * each belonged to the credential before.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
		delete_option( self::OWED_OPTION );
		delete_option( self::ATTEMPTED_OPTION );
		delete_transient( self::DRIVE_CHECK_IN_TRANSIENT );
	}

	/**
	 * One request, its answer applied.
	 *
	 * @param array{full_site: bool, database: bool} $preference What this site captures.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function call( array $preference ) {
		$stored     = self::stored();
		$owed       = get_option( self::OWED_OPTION );
		$credential = Store::get();

		// `105.9cm`: each plugin update's outcome, until an answer names its
		// id in `pluginUpdatesRecorded`. The cloud keeps one per id, so one
		// sent twice (an answer lost) is recorded once, and a cloud that does
		// not know the field yet leaves every outcome to send again.
		require_once __DIR__ . '/class-brawnbase-plugin-update.php';
		$plugin_updates = Brawnbase_Plugin_Update::unreported();

		$answer = Brawnbase_Cloud_Client::check_in( $preference['full_site'], $preference['database'], $stored['version'], $plugin_updates );

		if ( is_wp_error( $answer ) ) {
			// The status read once did this: a credential the cloud no longer
			// knows (a lift's revocation) turns a kept pause into a reconnect.
			if ( Brawnbase_Containment::is_credential_refusal( $answer ) ) {
				Brawnbase_Containment::credential_refused();
			}

			return $answer;
		}

		// Disconnected, or connected to another site, while this call was
		// under way: its answer is the site's before, whose state connecting
		// forgot (`self::forget()`). A rotation keeps the site, and its answer.
		$now_connected = Store::get_from_database();

		if ( null === $credential || null === $now_connected || $credential['site_id'] !== $now_connected['site_id'] ) {
			return new WP_Error( 'brawnbase_check_in_superseded', __( 'This site was connected or disconnected while it checked in with Brawnbase; the next scheduled task checks in again.', 'brawnbase' ) );
		}

		$recorded = is_array( $answer['pluginUpdatesRecorded'] ?? null ) ? array_filter( $answer['pluginUpdatesRecorded'], 'is_string' ) : array();
		Brawnbase_Plugin_Update::mark_reported( array_values( array_intersect( array_column( $plugin_updates, 'id' ), $recorded ) ) );

		$version = is_string( $answer['version'] ?? null ) && '' !== $answer['version'] && strlen( $answer['version'] ) <= self::MAX_VERSION_LENGTH ? $answer['version'] : null;
		$run     = $stored['run'];

		if ( true !== ( $answer['unchanged'] ?? null ) ) {
			$run = self::apply( $answer );
		} elseif ( null === $stored['version'] || $version !== $stored['version'] ) {
			// "Unchanged" from a version this site never applied: nothing to
			// apply, and nothing to claim as applied. The next check-in asks
			// for the whole answer again.
			$version = null;
		}

		self::write(
			array(
				// Kept only once its parts are applied, so a failure part-way
				// leaves the next check-in asking for the whole answer again.
				'version'    => $version,
				'next_at'    => time() + self::interval( $answer['nextCheckSeconds'] ?? null ),
				'preference' => $preference,
				'run'        => $run,
			)
		);

		// The settings screen's mark, once a check-in has carried it: read from
		// the row, which the screen writes in another request.
		Brawnbase_Fresh_Option::forget_cached( self::ATTEMPTED_OPTION );

		if ( self::stored_preference( get_option( self::ATTEMPTED_OPTION ) ) === $preference ) {
			delete_option( self::ATTEMPTED_OPTION );
		}

		// Paid, unless the cloud or a click owed another since this call
		// began: that one waits for the next tick. A compare-and-delete on the
		// row, since another request's owe() during the call changed only the
		// database.
		if ( is_string( $owed ) ) {
			require_once __DIR__ . '/class-brawnbase-tick-lock.php';
			Brawnbase_Tick_Lock::delete( self::OWED_OPTION, $owed );
		}

		return $answer;
	}

	/**
	 * Applies a changed answer's parts, each as the call it replaces applied
	 * its own.
	 *
	 * @param array<string, mixed> $answer The decoded answer.
	 * @return array<string, mixed>|null The run part, or null when it was left out.
	 */
	private static function apply( array $answer ): ?array {
		$run = is_array( $answer['run'] ?? null ) ? $answer['run'] : null;

		if ( null !== $run ) {
			Brawnbase_Containment::record( $run );
		}

		if ( is_array( $answer['settings'] ?? null ) ) {
			require_once __DIR__ . '/class-brawnbase-settings-sync.php';
			Brawnbase_Settings_Sync::store_from_check_in( $answer['settings'] );
		}

		return $run;
	}

	/**
	 * The cloud's interval, held between {@see self::MIN_INTERVAL_SECONDS} and
	 * {@see self::MAX_INTERVAL_SECONDS}: the cloud is semi-trusted
	 * (`docs/TECHNICAL_FOUNDATION.md` §3).
	 *
	 * @param mixed $seconds The answer's `nextCheckSeconds`.
	 */
	private static function interval( $seconds ): int {
		if ( ! is_int( $seconds ) ) {
			return self::ACTIVE_INTERVAL_SECONDS;
		}

		return max( self::MIN_INTERVAL_SECONDS, min( self::MAX_INTERVAL_SECONDS, $seconds ) );
	}

	/**
	 * What this site captures, as the cloud's run closer reads it: anything
	 * at all, and the database among it (`plans/phase_87.md` `87.2f`).
	 *
	 * @return array{full_site: bool, database: bool}
	 */
	private static function preference(): array {
		require_once __DIR__ . '/class-brawnbase-settings-sync.php';
		require_once __DIR__ . '/class-brawnbase-settings-page.php';

		$components = Brawnbase_Settings_Page::capture_components_option();

		return array(
			'full_site' => in_array( true, $components, true ),
			'database'  => ! empty( $components['database'] ),
		);
	}

	/**
	 * The stored state, each field checked: it is a `wp_options` row anything
	 * with database access can write.
	 *
	 * @return array{version: string|null, next_at: int, preference: array{full_site: bool, database: bool}|null, run: array<string, mixed>|null}
	 */
	private static function stored(): array {
		$stored = get_option( self::OPTION );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'version'    => is_string( $stored['version'] ?? null ) ? $stored['version'] : null,
			'next_at'    => is_int( $stored['next_at'] ?? null ) ? $stored['next_at'] : 0,
			'preference' => self::stored_preference( $stored['preference'] ?? null ),
			'run'        => is_array( $stored['run'] ?? null ) ? $stored['run'] : null,
		);
	}

	/**
	 * A stored preference, checked.
	 *
	 * @param mixed $preference What the option holds.
	 * @return array{full_site: bool, database: bool}|null
	 */
	private static function stored_preference( $preference ): ?array {
		if ( ! is_array( $preference ) ) {
			return null;
		}

		return array(
			'full_site' => true === ( $preference['full_site'] ?? null ),
			'database'  => true === ( $preference['database'] ?? null ),
		);
	}

	/**
	 * Saves the state.
	 *
	 * @param array{version: string|null, next_at: int, preference: array{full_site: bool, database: bool}|null, run: array<string, mixed>|null} $state What to keep.
	 */
	private static function write( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
