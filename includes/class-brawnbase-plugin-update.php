<?php
/**
 * What the Security tab offers for a vulnerable plugin: back up, then update
 * it with WordPress's own updater, started by the administrator here.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_105.md` `105.9cm`, approved 2026-12-09 (decisions D1–D3, D6).
 *
 * WordPress.org's review, round 1: *"Your plugin appears to allow an external
 * service to perform administrative actions on the WordPress site. These may
 * include installing, activating, updating, or removing plugins and themes …
 * initiated from a remote panel, application, or server rather than directly
 * by the site administrator through the WordPress dashboard."* So an update
 * starts only here, from an administrator's click, and core does the writing
 * ({@see Brawnbase_Plugin_Update_Run}). The cloud never starts or continues one:
 * the administrator's open tab sends the update once the backup the click
 * started has landed.
 *
 * A plugin is offered only when core's last update check (the
 * `update_plugins` site transient core's Updates screen reads) lists a
 * WordPress.org package for it: guideline 8 and `plans/phase_112.md`
 * `112.6c`, packages from WordPress.org only. Another updater can add its own
 * entry to that transient, so the entry must carry WordPress.org's id and
 * download host.
 *
 * This class decides each finding row's state and keeps what the click
 * started (the pending update) and how it ended (the outcome). Every write to
 * the pending updates, the outcomes, what was reported and the backlog happens
 * under {@see self::STATE_LOCK}, core's own upgrader lock, so two tabs or two
 * administrators never lose each other's.
 */
final class Brawnbase_Plugin_Update {

	/**
	 * The updates administrators started, by plugin file, each waiting for
	 * the backup its click started or attached to.
	 */
	public const PENDING_OPTION = 'brawnbase_plugin_update_pending';

	/**
	 * Each plugin's last outcome, by slug, shown on its row while the cloud
	 * still lists the advisory.
	 */
	public const OUTCOMES_OPTION = 'brawnbase_plugin_update_outcomes';

	/**
	 * The ids of the outcomes the check-in has reported to the cloud. Kept
	 * apart from the outcomes so the check-in never writes those.
	 */
	public const REPORTED_OPTION = 'brawnbase_plugin_update_reported';

	/**
	 * Outcomes a newer one for the same plugin replaced before the cloud was
	 * told of them, still reported until it records them.
	 */
	public const BACKLOG_OPTION = 'brawnbase_plugin_update_backlog';

	/**
	 * The most outcomes one check-in carries, oldest first: the cloud records
	 * 20 a check-in (`sitescan.plugin_updates.max_per_check_in`) and names
	 * them back, so the rest go on the next.
	 */
	private const MAX_REPORTED_PER_CHECK_IN = 20;

	/**
	 * The most replaced outcomes kept unreported: one check-in's worth.
	 */
	private const BACKLOG_MAX = self::MAX_REPORTED_PER_CHECK_IN;

	/**
	 * Core's `WP_Upgrader::create_lock()` name held around every write to the
	 * four options above (the option is this plus `.lock`).
	 */
	public const STATE_LOCK = 'brawnbase_plugin_update_state';

	/**
	 * How long a holder of {@see self::STATE_LOCK} that died keeps it: each
	 * holder reads and writes a few options, nothing more.
	 */
	private const STATE_LOCK_SECONDS = MINUTE_IN_SECONDS;

	/**
	 * How long a writer waits for {@see self::STATE_LOCK}, and how often it
	 * looks again.
	 */
	private const STATE_LOCK_TRIES = 30;

	/**
	 * Microseconds between two tries for {@see self::STATE_LOCK}.
	 */
	private const STATE_LOCK_POLL_MICROSECONDS = 100000;

	/**
	 * How long before {@see self::STATE_LOCK_SECONDS} a holder stops renewing
	 * its row. `WP_Upgrader::create_lock()` takes a row that old as a dead
	 * holder's by deleting whatever the row then holds and inserting its
	 * own, so a renewal racing that would leave both holding it. Renewed
	 * only while younger than this, the swap lands at least a second before
	 * a writer reading the row fresh could judge it stale (one second for
	 * `time()`'s whole seconds, one for the read before the swap). It
	 * assumes the web servers sharing the database keep one clock, as core's
	 * own `create_lock()` does when it judges a row's age by `time()`. Inside
	 * {@see self::take_state_lock()}'s three-second wait, so a take-over
	 * refused here waits into core's own reclaim (`/code-review high`
	 * round 7, `112.15`).
	 */
	private const STATE_LOCK_RENEW_MARGIN_SECONDS = 2;

	/**
	 * How often {@see self::finish()} tries the lock: until one held by a
	 * request that died has expired and `WP_Upgrader::create_lock()` takes
	 * it over, with ten tries to spare.
	 */
	private const FINISH_LOCK_TRIES = ( self::STATE_LOCK_SECONDS * 1000000 / self::STATE_LOCK_POLL_MICROSECONDS ) + 10;

	/**
	 * How long a started update waits for its backup before the row offers
	 * the click again. A Back up now on a large site can take hours.
	 */
	public const PENDING_LIFETIME = DAY_IN_SECONDS;

	/**
	 * How long a row shows an outcome.
	 */
	public const OUTCOME_LIFETIME = WEEK_IN_SECONDS;

	/**
	 * The outcomes a row can show, and the check-in reports.
	 */
	public const OUTCOME_STATUSES = array( 'updated', 'put_back', 'not_put_back', 'update_failed', 'backup_failed' );

	/**
	 * Who started an outcome's update: an administrator's click here, or
	 * core's own auto-updater on the toggle they set (`105.9cm2`).
	 */
	public const OUTCOME_VIA = array( 'click', 'automatic' );

	/**
	 * The automatic updates core has begun (`pre_auto_update`) and not yet
	 * reported (`automatic_updates_complete`), by plugin file
	 * ({@see Brawnbase_Plugin_Update_Automatic}).
	 */
	public const AUTOMATIC_OPTION = 'brawnbase_plugin_update_automatic';

	/**
	 * How long core's auto-updater may hold its run: its `auto_updater` lock,
	 * taken with `WP_Upgrader::create_lock()`'s default of an hour. A begun
	 * update still unreported after it ended without
	 * `automatic_updates_complete`.
	 */
	public const AUTOMATIC_LIFETIME = HOUR_IN_SECONDS;

	/**
	 * Where WordPress.org serves a plugin's zip.
	 */
	private const WPORG_PACKAGE_PREFIX = 'https://downloads.wordpress.org/plugin/';

	/**
	 * The id core's update check gives a WordPress.org plugin.
	 */
	private const WPORG_ID_PREFIX = 'w.org/plugins/';

	/**
	 * A WordPress.org plugin slug: lowercase letters, digits and hyphens.
	 */
	private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

	/** A picture's states, as the cloud's `UpdateScreenshotStatus` names them (`105.9cm3`). */
	private const PICTURE_STATUSES = array( 'pending', 'taken', 'failed', 'removed' );

	/** Why a picture was not taken, as the cloud's `UpdateScreenshotFailure` names them. */
	private const PICTURE_FAILURES = array( 'timed_out', 'unavailable', 'not_configured', 'daily_limit', 'too_late' );

	/**
	 * Adds each row's `update` (the shape on `templates/screen-security.php`).
	 * Rows come most severe first. A plugin's update, in whatever state, is
	 * shown on its first row that does not wait on an unoffered fix, and a
	 * later row points to it (`covered`) only when the update's version
	 * reaches that row's own fix; a row whose fix it does not reach says the
	 * fix is not offered yet. One plugin with advisories fixed in 2.0 and
	 * 3.0, offered 2.5, so shows the update on the 2.0 row and 3.0 as not
	 * offered, whichever is more severe.
	 *
	 * @param list<array<string, mixed>> $rows   The Security tab's finding rows, with `component_type`, `component_slug`, `installed_version` and `fixed_in`.
	 * @param array<string, mixed>       $status The cloud's status payload, for the backup the click started and the last backup.
	 * @return list<array<string, mixed>>
	 */
	public static function annotate( array $rows, array $status ): array {
		$shown = array();

		foreach ( $rows as $index => $row ) {
			$update = self::state_for( $row, $status );

			$slug = (string) ( $row['component_slug'] ?? '' );

			if ( '' !== $slug && ! in_array( $update['state'], array( 'none', 'not_offered' ), true ) ) {
				$lead = $shown[ $slug ] ?? null;

				if ( null === $lead ) {
					$shown[ $slug ] = $update['target_version'];
				} else {
					// The update shown above covers this row's fix, or stops
					// short of it. Either way its outcome, and so its pictures
					// (`105.9cm3`), stay on the row shown above.
					$covered = '' === $lead || '' === $update['fixed_in'] || version_compare( $lead, $update['fixed_in'], '>=' );
					$update  = array_merge(
						$update,
						array(
							'state'     => $covered ? 'covered' : 'not_offered',
							'report_id' => '',
						)
					);
				}
			}

			$rows[ $index ]['update'] = $update;
		}

		return $rows;
	}

	/**
	 * Adds to each row whose update is an outcome its pictures of the site's
	 * page from before and after it (`plans/phase_105.md` `105.9cm3`), from
	 * the security report's `pluginUpdates`, matched by the outcome's id: the
	 * cloud takes them, and the row only shows them. A row the report lists
	 * no pictures for keeps `null`.
	 *
	 * @param list<array<string, mixed>> $rows     {@see self::annotate()}'s rows.
	 * @param array<string, mixed>       $security The cloud's security report.
	 * @return list<array<string, mixed>>
	 */
	public static function with_pictures( array $rows, array $security ): array {
		$pictures = self::pictures( $security );

		foreach ( $rows as $index => $row ) {
			$report_id = (string) ( $row['update']['report_id'] ?? '' );

			if ( '' !== $report_id && isset( $pictures[ $report_id ] ) ) {
				$rows[ $index ]['update']['pictures'] = $pictures[ $report_id ];
			}
		}

		return $rows;
	}

	/**
	 * The security report's `pluginUpdates` read as each update's pair of
	 * pictures, keyed by its report id. Each side is null where none was
	 * asked for; a link is kept only for a picture taken, and only an https
	 * one, since it is shown on this screen.
	 *
	 * @param array<string, mixed> $security The cloud's security report.
	 * @return array<string, array{before: array{status: string, failure: string, url: string}|null, after: array{status: string, failure: string, url: string}|null}>
	 */
	public static function pictures( array $security ): array {
		$pairs = array();

		foreach ( is_array( $security['pluginUpdates'] ?? null ) ? $security['pluginUpdates'] : array() as $update ) {
			if ( ! is_array( $update ) || ! is_string( $update['reportId'] ?? null ) || '' === $update['reportId'] ) {
				continue;
			}

			$pairs[ $update['reportId'] ] = array(
				'before' => self::picture( $update['before'] ?? null ),
				'after'  => self::picture( $update['after'] ?? null ),
			);
		}

		return $pairs;
	}

	/**
	 * One side of {@see self::pictures()}, or null for anything it cannot read.
	 * A link must be https on an https wp-admin, where the browser would
	 * block an http picture as mixed content; on a plain-http wp-admin (a
	 * local site, whose cloud may serve its storage over http) either is shown.
	 *
	 * @param mixed $picture The report's picture.
	 * @return array{status: string, failure: string, url: string}|null
	 */
	private static function picture( $picture ): ?array {
		if ( ! is_array( $picture ) || ! in_array( $picture['status'] ?? null, self::PICTURE_STATUSES, true ) ) {
			return null;
		}

		$protocols = is_ssl() ? array( 'https' ) : array( 'http', 'https' );
		$url       = 'taken' === $picture['status'] && is_string( $picture['url'] ?? null ) ? esc_url_raw( $picture['url'], $protocols ) : '';

		return array(
			// A picture taken with no link it can show reads as not shown.
			'status'  => 'taken' === $picture['status'] && '' === $url ? 'failed' : $picture['status'],
			'failure' => in_array( $picture['failure'] ?? null, self::PICTURE_FAILURES, true ) ? $picture['failure'] : '',
			'url'     => $url,
		);
	}

	/**
	 * Ends each pending update whose backup failed or finished without the
	 * whole site ({@see self::run()}), as a `backup_failed` outcome the row
	 * shows and the check-in reports, and one whose backup landed after file
	 * changes were turned off, as `update_failed`; forgets one that waited past
	 * {@see self::PENDING_LIFETIME}. A run missing from the status (a failed
	 * status read) ends nothing. Called by the Security tab before it draws
	 * the rows.
	 *
	 * @param array<string, mixed> $status The cloud's status payload.
	 */
	public static function settle( array $status ): void {
		$stored = get_option( self::PENDING_OPTION );

		if ( ! is_array( $stored ) || array() === $stored ) {
			return;
		}

		$ended = false;

		self::with_state_lock(
			static function () use ( $status, &$ended ): void {
				wp_cache_delete( self::PENDING_OPTION, 'options' );

				$pending  = self::all_pending();
				$stored   = get_option( self::PENDING_OPTION );
				$changed  = is_array( $stored ) && count( $stored ) !== count( $pending );
				$outcomes = self::stored_outcomes();

				foreach ( $pending as $plugin_file => $entry ) {
					$run = self::run( $status, $entry['backup_id'] );

					if ( null !== $run && 'landed' === $run['phase'] && ! wp_is_file_mod_allowed( 'capability_update_core' ) ) {
						// File changes turned off since the click: core denies
						// `update_plugins` to everyone, so no tab can send it, and
						// it ends here rather than lapsing unreported.
						$outcome = self::outcome_record( 'update_failed', $entry, $entry['target_version'], 'file_mods_off', '' );
					} elseif ( null !== $run && 'failed' === $run['phase'] ) {
						$outcome = self::outcome_record( 'backup_failed', $entry, $entry['target_version'], $run['check'], $run['reason'] );
					} else {
						continue;
					}

					self::keep_unreported( $outcomes, $entry['slug'] );
					$outcomes[ $entry['slug'] ] = $outcome;
					unset( $pending[ $plugin_file ] );
					$changed = true;
					$ended   = true;
				}

				if ( $changed ) {
					update_option( self::PENDING_OPTION, $pending, false );
					update_option( self::OUTCOMES_OPTION, $outcomes, false );
				}
			}
		);

		if ( $ended ) {
			// The check-in reports it, as it does every other outcome.
			require_once __DIR__ . '/class-brawnbase-check-in.php';
			Brawnbase_Check_In::owe();
		}
	}

	/**
	 * Records what an administrator's click started: the update waits for
	 * the backup `$backup_id`.
	 *
	 * @param string $plugin_file    The plugin file, relative to the plugins folder.
	 * @param string $from_version   The version installed now.
	 * @param string $target_version The version core's update check offers.
	 * @param string $backup_id      The run the update waits for.
	 * @return bool False when {@see self::STATE_LOCK} could not be taken, and nothing was recorded.
	 */
	public static function start( string $plugin_file, string $from_version, string $target_version, string $backup_id ): bool {
		return self::with_state_lock(
			static function () use ( $plugin_file, $from_version, $target_version, $backup_id ): void {
				wp_cache_delete( self::PENDING_OPTION, 'options' );

				$pending                 = self::all_pending();
				$pending[ $plugin_file ] = array(
					'slug'           => dirname( $plugin_file ),
					'from_version'   => $from_version,
					'target_version' => $target_version,
					'backup_id'      => $backup_id,
					'user_id'        => get_current_user_id(),
					'requested_at'   => time(),
				);

				update_option( self::PENDING_OPTION, $pending, false );
			}
		);
	}

	/**
	 * Moves a waiting update to the current administrator's tab, keeping the
	 * backup it waits for, while no tab has begun it. An administrator who
	 * started an update and closed their tab, or lost the right to update,
	 * would otherwise hold it for {@see self::PENDING_LIFETIME}, with the
	 * vulnerable plugin left as it is (`plans/phase_113.md` `113.6`'s review).
	 * One tab still sends the step (`105.9cm` D2): the one that took it.
	 *
	 * @param string $plugin_file The plugin file.
	 * @return bool Whether the update is now this administrator's to send.
	 */
	public static function take_over( string $plugin_file ): bool {
		$taken = false;

		self::with_state_lock(
			static function () use ( $plugin_file, &$taken ): void {
				wp_cache_delete( self::PENDING_OPTION, 'options' );

				$pending = self::all_pending();

				if ( ! isset( $pending[ $plugin_file ] ) || 0 !== $pending[ $plugin_file ]['claimed_at'] ) {
					return;
				}

				$pending[ $plugin_file ]['user_id'] = get_current_user_id();
				update_option( self::PENDING_OPTION, $pending, false );
				$taken = true;
			}
		);

		return $taken;
	}

	/**
	 * Marks a pending update as begun, before its update starts, so a run
	 * that dies before {@see self::finish()} records it is never run again:
	 * the next run ends it as `interrupted` instead
	 * ({@see Brawnbase_Plugin_Update_Run::run()}).
	 *
	 * @param string $plugin_file The plugin file.
	 * @return array{slug: string, from_version: string, target_version: string, backup_id: string, user_id: int, requested_at: int, claimed_at: int}|null The entry as it stood before the claim, or null when it is gone or {@see self::STATE_LOCK} stayed held, and nothing was claimed.
	 */
	public static function claim( string $plugin_file ): ?array {
		$claimed = null;

		self::with_state_lock(
			static function () use ( $plugin_file, &$claimed ): void {
				wp_cache_delete( self::PENDING_OPTION, 'options' );

				$pending = self::all_pending();

				if ( ! isset( $pending[ $plugin_file ] ) ) {
					return;
				}

				$claimed = $pending[ $plugin_file ];

				if ( 0 === $claimed['claimed_at'] ) {
					$pending[ $plugin_file ]['claimed_at'] = time();
					update_option( self::PENDING_OPTION, $pending, false );
				}
			}
		);

		return $claimed;
	}

	/**
	 * Ends a pending update with its outcome: the row shows it and the next
	 * check-in reports it. Waits for {@see self::STATE_LOCK} until a holder
	 * that died would have lost it, since the update has already run.
	 *
	 * @param string               $plugin_file The plugin file.
	 * @param array<string, mixed> $entry       Its pending entry ({@see self::pending()}).
	 * @param string               $status      One of {@see self::OUTCOME_STATUSES}.
	 * @param string               $to_version  The version the update installed or offered.
	 * @param string               $check       Which check failed, or `checked` or `inactive` for an update that stayed.
	 * @param string               $error       What failed, in WordPress's words.
	 * @return bool False when the lock stayed held and nothing was recorded: the claimed entry stays, and the next run ends it as `interrupted`.
	 */
	public static function finish( string $plugin_file, array $entry, string $status, string $to_version, string $check, string $error ): bool {
		$recorded = self::with_state_lock(
			static function () use ( $plugin_file, $entry, $status, $to_version, $check, $error ): void {
				wp_cache_delete( self::PENDING_OPTION, 'options' );
				wp_cache_delete( self::OUTCOMES_OPTION, 'options' );

				$pending  = self::all_pending();
				$outcomes = self::stored_outcomes();

				unset( $pending[ $plugin_file ] );
				self::keep_unreported( $outcomes, (string) $entry['slug'] );
				$outcomes[ (string) $entry['slug'] ] = self::outcome_record( $status, $entry, $to_version, $check, $error );

				update_option( self::PENDING_OPTION, $pending, false );
				update_option( self::OUTCOMES_OPTION, $outcomes, false );
			},
			self::FINISH_LOCK_TRIES
		);

		if ( $recorded ) {
			require_once __DIR__ . '/class-brawnbase-check-in.php';
			Brawnbase_Check_In::owe();
		}

		return $recorded;
	}

	/**
	 * Records that core's auto-updater is about to update `$plugin_file`
	 * (`pre_auto_update`), so an update whose run dies before
	 * `automatic_updates_complete` is still told
	 * ({@see self::automatic_interrupted()}).
	 *
	 * @param string $plugin_file    The plugin file.
	 * @param string $from_version   The version installed now.
	 * @param string $target_version The version core is installing.
	 * @param bool   $was_active     Whether the plugin is active, which decides whether core checks the site after.
	 */
	public static function automatic_started( string $plugin_file, string $from_version, string $target_version, bool $was_active ): void {
		self::with_state_lock(
			static function () use ( $plugin_file, $from_version, $target_version, $was_active ): void {
				wp_cache_delete( self::AUTOMATIC_OPTION, 'options' );

				$begun                 = self::all_automatic();
				$begun[ $plugin_file ] = array(
					'from_version'   => $from_version,
					'target_version' => $target_version,
					'was_active'     => $was_active,
					'started_at'     => time(),
				);

				update_option( self::AUTOMATIC_OPTION, $begun, false );
			}
		);
	}

	/**
	 * Ends each automatic update core reported with its outcome, `via`
	 * `automatic`: the row shows it and the next check-in reports it. Waits
	 * for {@see self::STATE_LOCK} as {@see self::finish()} does, since the
	 * updates have already run.
	 *
	 * Each outcome is dated when its update began (`began_at`), so the row
	 * offers the last backup taken before the update, never one taken after
	 * it, and the cloud's email names that time; a null result ends its begun
	 * entry with no outcome. An update core installed also ends an
	 * administrator's click for the same plugin still waiting for its backup
	 * (not yet claimed): there is nothing left for it to install.
	 *
	 * @param array<string, array{status: string, from_version: string, to_version: string, check: string, error: string, began_at: int}|null> $results By plugin file.
	 */
	public static function automatic_finished( array $results ): void {
		if ( array() === $results ) {
			return;
		}

		$recorded = self::with_state_lock(
			static function () use ( $results ): void {
				wp_cache_delete( self::AUTOMATIC_OPTION, 'options' );
				wp_cache_delete( self::OUTCOMES_OPTION, 'options' );

				wp_cache_delete( self::PENDING_OPTION, 'options' );

				$begun    = self::all_automatic();
				$outcomes = self::stored_outcomes();
				$pending  = self::all_pending();
				$waiting  = count( $pending );

				foreach ( $results as $plugin_file => $result ) {
					unset( $begun[ $plugin_file ] );

					if ( null === $result ) {
						continue;
					}

					$slug = dirname( $plugin_file );

					self::keep_unreported( $outcomes, $slug );
					$outcomes[ $slug ]       = self::outcome_record( $result['status'], array( 'from_version' => $result['from_version'] ), $result['to_version'], $result['check'], $result['error'], 'automatic' );
					$outcomes[ $slug ]['at'] = $result['began_at'];

					if ( 'updated' === $result['status'] && isset( $pending[ $plugin_file ] ) && 0 === $pending[ $plugin_file ]['claimed_at'] ) {
						unset( $pending[ $plugin_file ] );
					}
				}

				update_option( self::AUTOMATIC_OPTION, $begun, false );
				update_option( self::OUTCOMES_OPTION, $outcomes, false );

				if ( count( $pending ) !== $waiting ) {
					update_option( self::PENDING_OPTION, $pending, false );
				}
			},
			self::FINISH_LOCK_TRIES
		);

		if ( $recorded ) {
			require_once __DIR__ . '/class-brawnbase-check-in.php';
			Brawnbase_Check_In::owe();
		}
	}

	/**
	 * The automatic updates core began, by plugin file, each with what
	 * {@see self::automatic_started()} recorded.
	 *
	 * @return array<string, array{from_version: string, target_version: string, was_active: bool, started_at: int}>
	 */
	public static function automatic_begun(): array {
		return self::all_automatic();
	}

	/**
	 * The begun automatic updates whose run ended without reporting them:
	 * still recorded after {@see self::AUTOMATIC_LIFETIME}.
	 *
	 * @return array<string, array{from_version: string, target_version: string, was_active: bool, started_at: int}>
	 */
	public static function automatic_interrupted(): array {
		return array_filter( self::all_automatic(), static fn ( array $begun ): bool => $begun['started_at'] + self::AUTOMATIC_LIFETIME < time() );
	}

	/**
	 * Every well-formed begun automatic update in its option.
	 *
	 * @return array<string, array{from_version: string, target_version: string, was_active: bool, started_at: int}>
	 */
	private static function all_automatic(): array {
		$stored = get_option( self::AUTOMATIC_OPTION );
		$begun  = array();

		foreach ( is_array( $stored ) ? $stored : array() as $plugin_file => $entry ) {
			if ( ! is_string( $plugin_file ) || ! is_array( $entry ) || ! is_int( $entry['started_at'] ?? null ) ) {
				continue;
			}

			$begun[ $plugin_file ] = array(
				'from_version'   => (string) ( $entry['from_version'] ?? '' ),
				'target_version' => (string) ( $entry['target_version'] ?? '' ),
				'was_active'     => true === ( $entry['was_active'] ?? null ),
				'started_at'     => $entry['started_at'],
			);
		}

		return $begun;
	}

	/**
	 * The outcomes the cloud has not been told of, oldest first and at most
	 * {@see self::MAX_REPORTED_PER_CHECK_IN}, in the check-in's shape
	 * (`WpSiteCheckInController`'s `plugin_updates`).
	 *
	 * @return list<array{id: string, slug: string, outcome: string, from_version: string, to_version: string, check: string, error: string, backup_id: string, at: string, via: string}>
	 */
	public static function unreported(): array {
		$reported   = get_option( self::REPORTED_OPTION );
		$reported   = is_array( $reported ) ? $reported : array();
		$report     = array();
		$unreported = array_values( array_filter( self::reportable(), static fn ( array $outcome ): bool => '' !== $outcome['id'] && ! in_array( $outcome['id'], $reported, true ) ) );

		usort( $unreported, static fn ( array $a, array $b ): int => $a['at'] <=> $b['at'] );

		foreach ( array_slice( $unreported, 0, self::MAX_REPORTED_PER_CHECK_IN ) as $outcome ) {
			$report[] = array(
				'id'           => $outcome['id'],
				'slug'         => $outcome['slug'],
				'outcome'      => $outcome['status'],
				'from_version' => $outcome['from_version'],
				'to_version'   => $outcome['to_version'],
				'check'        => $outcome['check'],
				'error'        => $outcome['error'],
				'backup_id'    => $outcome['backup_id'],
				'at'           => gmdate( 'Y-m-d\TH:i:s\Z', $outcome['at'] ),
				'via'          => $outcome['via'],
			);
		}

		return $report;
	}

	/**
	 * Marks outcomes as reported, once the cloud has answered the check-in
	 * that carried them. Ids of outcomes no longer kept are dropped, so the
	 * list never grows past the outcomes themselves.
	 *
	 * @param string[] $ids The ids the cloud recorded, of those the check-in sent.
	 */
	public static function mark_reported( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}

		// A lock left held marks nothing: the cloud records each id once, so
		// the next check-in sending them again changes nothing there.
		self::with_state_lock(
			static function () use ( $ids ): void {
				wp_cache_delete( self::OUTCOMES_OPTION, 'options' );
				wp_cache_delete( self::REPORTED_OPTION, 'options' );
				wp_cache_delete( self::BACKLOG_OPTION, 'options' );

				$kept     = array_column( self::outcomes(), 'id' );
				$reported = get_option( self::REPORTED_OPTION );
				$reported = array_values( array_intersect( array_unique( array_merge( is_array( $reported ) ? $reported : array(), $ids ) ), $kept ) );

				update_option( self::REPORTED_OPTION, $reported, false );

				$backlog = self::backlog();
				$left    = array_values( array_filter( $backlog, static fn ( array $outcome ): bool => ! in_array( $outcome['id'], $ids, true ) ) );

				if ( count( $left ) !== count( $backlog ) ) {
					update_option( self::BACKLOG_OPTION, $left, false );
				}
			}
		);
	}

	/**
	 * Forgets every update waiting, every outcome and what was reported: on
	 * connect and disconnect, as each belongs to the account before.
	 */
	public static function forget(): void {
		delete_option( self::PENDING_OPTION );
		delete_option( self::OUTCOMES_OPTION );
		delete_option( self::REPORTED_OPTION );
		delete_option( self::BACKLOG_OPTION );
		delete_option( self::AUTOMATIC_OPTION );
	}

	/**
	 * One row's state.
	 *
	 * @param array<string, mixed> $row    A finding row.
	 * @param array<string, mixed> $status The cloud's status payload.
	 * @return array<string, mixed>
	 */
	private static function state_for( array $row, array $status ): array {
		$fixed_in = is_string( $row['fixed_in'] ?? null ) ? $row['fixed_in'] : null;
		$slug     = (string) ( $row['component_slug'] ?? '' );
		$base     = array(
			'state'          => 'none',
			'plugin_file'    => '',
			'fixed_in'       => (string) $fixed_in,
			'from_version'   => (string) ( $row['installed_version'] ?? '' ),
			'target_version' => '',
			'requires'       => '',
			'last_backup'    => self::last_backup_label( $status ),
			'at'             => '',
			'error'          => '',
			'check'          => '',
			'backup_id'      => '',
			'via'            => 'click',
			'report_id'      => '',
			'pictures'       => null,
			'auto_update'    => array(
				'toggle' => 'none',
				'url'    => '',
			),
		);

		if ( 'plugin' !== ( $row['component_type'] ?? '' ) || null === $fixed_in || 1 !== preg_match( self::SLUG_PATTERN, $slug ) ) {
			return $base;
		}

		// Whether an update to `$version` fixes this row's advisory: a pending
		// update or an outcome is drawn only on a row it fixes.
		$fixes = static fn ( string $version ): bool => '' === $version || '' === $fixed_in || version_compare( $version, $fixed_in, '>=' );

		$plugin_file = self::installed_plugin_file( $slug );

		if ( null === $plugin_file ) {
			$outcome = self::outcomes()[ $slug ] ?? null;

			// Core's install stopped partway and left no plugin
			// (`Brawnbase_Plugin_Update_Run::interrupted()`): the row offers the
			// backup's restore.
			if ( null !== $outcome && 'not_put_back' === $outcome['status'] && $fixes( $outcome['to_version'] ) ) {
				return array_merge( $base, self::outcome_fields( $outcome, $status ), array( 'state' => 'not_put_back' ) );
			}

			return $base;
		}

		$installed = (string) ( self::installed_plugins()[ $plugin_file ]['Version'] ?? '' );
		$base      = array_merge(
			$base,
			array(
				'plugin_file'  => $plugin_file,
				'from_version' => '' !== $installed ? $installed : $base['from_version'],
				'auto_update'  => self::auto_update_toggle( $plugin_file ),
			)
		);

		$pending = self::pending( $plugin_file );

		if ( null !== $pending && $fixes( $pending['target_version'] ) ) {
			$run = self::run( $status, $pending['backup_id'] );

			if ( null !== $run ) {
				$common = array(
					'target_version' => $pending['target_version'],
					'from_version'   => $pending['from_version'],
					'backup_id'      => $pending['backup_id'],
				);

				// D2: the update is sent by the tab of the administrator whose
				// click started it, never by whichever administrator has the
				// screen open (`plans/phase_113.md` `113.6`'s security pass,
				// finding A). Once begun, anyone's tab may record how it ended.
				// Its row offers to take the update over ({@see self::take_over()}),
				// and follows the backup while it runs.
				if ( in_array( $run['phase'], array( 'running', 'landed' ), true ) && 0 === $pending['claimed_at'] && get_current_user_id() !== $pending['user_id'] ) {
					return array_merge(
						$base,
						$common,
						array(
							'state'          => 'awaiting_starter',
							'backup_running' => 'running' === $run['phase'],
						)
					);
				}

				if ( 'running' === $run['phase'] ) {
					return array_merge( $base, $common, array( 'state' => 'backing_up' ) );
				}

				// Only a tab that can run the update draws the row it sends.
				if ( 'landed' === $run['phase'] && ! wp_is_file_mod_allowed( 'capability_update_core' ) ) {
					return array_merge( $base, $common, array( 'state' => 'file_mods_off' ) );
				}

				if ( 'landed' === $run['phase'] && ! current_user_can( 'update_plugins' ) ) {
					return array_merge( $base, $common, array( 'state' => 'no_rights' ) );
				}

				if ( 'landed' === $run['phase'] ) {
					return array_merge( $base, $common, array( 'state' => 'updating' ) );
				}

				// Until `settle()` records it: the lock was busy.
				return array_merge(
					$base,
					$common,
					array(
						'state' => 'backup_failed',
						'error' => $run['reason'],
						'check' => $run['check'],
					)
				);
			}
		}

		$outcome = self::outcomes()[ $slug ] ?? null;
		$retry   = null;

		if ( null !== $outcome && $fixes( $outcome['to_version'] ) ) {
			$common = self::outcome_fields( $outcome, $status );

			// Each outcome holds while the installed version is the one it
			// left; a version changed since (by hand, or a restore) ends it.
			$holds = array(
				'updated'       => $outcome['to_version'],
				'not_put_back'  => $outcome['to_version'],
				'put_back'      => $outcome['from_version'],
				'update_failed' => $outcome['from_version'],
				'backup_failed' => $outcome['from_version'],
			);

			if ( $installed === $holds[ $outcome['status'] ] ) {
				if ( in_array( $outcome['status'], array( 'update_failed', 'backup_failed' ), true ) ) {
					// Shown with *Try again* only where the click is still offered.
					$retry = array_merge( $common, array( 'state' => $outcome['status'] ) );
				} else {
					return array_merge( $base, $common, array( 'state' => $outcome['status'] ) );
				}
			}
		}

		// Core denies `update_plugins` to everyone under `DISALLOW_FILE_MODS`
		// (`map_meta_cap()`), so that reason is told apart first.
		if ( ! wp_is_file_mod_allowed( 'capability_update_core' ) ) {
			return array_merge( $base, array( 'state' => 'file_mods_off' ) );
		}

		$entry = self::update_entry( $plugin_file );

		if ( 'vendor' === $entry['source'] ) {
			return array_merge( $base, array( 'state' => 'vendor' ) );
		}

		if ( ! current_user_can( 'update_plugins' ) ) {
			return array_merge( $base, array( 'state' => 'no_rights' ) );
		}

		if ( null === $entry['new_version'] || version_compare( $entry['new_version'], $fixed_in, '<' ) ) {
			return array_merge( $base, array( 'state' => 'not_offered' ) );
		}

		$base['target_version'] = $entry['new_version'];
		$requires               = self::unmet_requirement( $entry );

		if ( null !== $requires ) {
			return array_merge(
				$base,
				array(
					'state'    => 'incompatible',
					'requires' => $requires,
				)
			);
		}

		if ( null !== $retry ) {
			return array_merge( $base, $retry, array( 'target_version' => $entry['new_version'] ) );
		}

		return array_merge( $base, array( 'state' => 'offer' ) );
	}

	/**
	 * A row's fields drawn from an outcome. An automatic update waited for
	 * no backup, so its row offers the last backup that landed before it
	 * (`105.9cm2`; usually the one the cloud started on the advisory).
	 *
	 * @param array{id: string, status: string, from_version: string, to_version: string, at: int, error: string, check: string, backup_id: string, via: string} $outcome The outcome.
	 * @param array<string, mixed>                                                                                                                               $status  The cloud's status payload.
	 * @return array<string, string>
	 */
	private static function outcome_fields( array $outcome, array $status ): array {
		return array(
			'from_version'   => $outcome['from_version'],
			'target_version' => $outcome['to_version'],
			'at'             => self::outcome_time_label( $outcome['at'] ),
			'error'          => $outcome['error'],
			'check'          => $outcome['check'],
			'backup_id'      => 'automatic' === $outcome['via'] && '' === $outcome['backup_id'] ? self::backup_before( $status, $outcome['at'] ) : $outcome['backup_id'],
			'via'            => $outcome['via'],
			'report_id'      => $outcome['id'],
		);
	}

	/**
	 * The newest backup in the status payload's history that landed
	 * ({@see self::backup_phase()}) and started before `$at`, or empty.
	 *
	 * @param array<string, mixed> $status The cloud's status payload.
	 * @param int                  $at     The Unix time it must start before.
	 */
	private static function backup_before( array $status, int $at ): string {
		require_once __DIR__ . '/class-brawnbase-backup-time.php';

		$found      = '';
		$found_from = PHP_INT_MIN;

		foreach ( is_array( $status['backups'] ?? null ) ? $status['backups'] : array() as $backup ) {
			if ( ! is_array( $backup ) || ! is_string( $backup['id'] ?? null ) || '' === $backup['id'] ) {
				continue;
			}

			$started_at = Brawnbase_Backup_Time::instant( $backup['startedAt'] ?? null );

			if ( null === $started_at || $started_at >= $at || $started_at <= $found_from || 'landed' !== self::backup_phase( $backup )['phase'] ) {
				continue;
			}

			$found      = $backup['id'];
			$found_from = $started_at;
		}

		return $found;
	}

	/**
	 * Core's own auto-update toggle for a plugin, as the Plugins screen draws
	 * it (`WP_Plugins_List_Table`'s auto-updates column, `105.9cm2`): shown
	 * to a user with `update_plugins`, where
	 * `wp_is_auto_update_enabled_for_type( 'plugin' )` allows it, outside a
	 * multisite (core shows it on the network's screen only), for a plugin
	 * core's update check knows from WordPress.org (guideline 8: Brawnbase
	 * offers no other plugin's update). `forced_on` and `forced_off` are a
	 * filter's answer, which core draws as unavailable. `url` is core's own
	 * link (`plugins.php`, nonce `updates`), which works without JavaScript;
	 * with it, `admin.js` posts core's `toggle-auto-updates` instead.
	 *
	 * @param string $plugin_file The plugin file.
	 * @return array{toggle: 'none'|'on'|'off'|'forced_on'|'forced_off', url: string}
	 */
	private static function auto_update_toggle( string $plugin_file ): array {
		$none = array(
			'toggle' => 'none',
			'url'    => '',
		);

		if ( is_multisite() || ! current_user_can( 'update_plugins' ) || ! wp_is_auto_update_enabled_for_type( 'plugin' ) || 'wporg' !== self::update_entry( $plugin_file )['source'] ) {
			return $none;
		}

		require_once __DIR__ . '/class-brawnbase-archive-component-resolver.php';

		$forced = Brawnbase_Archive_Component_Resolver::auto_update( $plugin_file, self::installed_plugins()[ $plugin_file ] ?? array() )['forced'];

		if ( null !== $forced ) {
			return array(
				'toggle' => $forced ? 'forced_on' : 'forced_off',
				'url'    => '',
			);
		}

		$on = in_array( $plugin_file, (array) get_site_option( 'auto_update_plugins', array() ), true );

		return array(
			'toggle' => $on ? 'on' : 'off',
			'url'    => wp_nonce_url(
				add_query_arg(
					array(
						'action' => ( $on ? 'disable' : 'enable' ) . '-auto-update',
						'plugin' => $plugin_file,
					),
					self_admin_url( 'plugins.php' )
				),
				'updates'
			),
		);
	}

	/**
	 * What core's last update check says of a plugin.
	 *
	 * `source` is `wporg` for an entry with WordPress.org's id (an update, or
	 * none, in `no_update`), `vendor` for an entry another updater added or a
	 * plugin whose `Update URI` header names another host (core 5.8+ asks
	 * WordPress.org nothing for it), and `unknown` when core has not checked.
	 *
	 * @param string $plugin_file The plugin file, relative to the plugins folder.
	 * @return array{source: 'wporg'|'vendor'|'unknown', new_version: string|null, requires: string, requires_php: string}
	 */
	public static function update_entry( string $plugin_file ): array {
		$none    = array(
			'source'       => 'unknown',
			'new_version'  => null,
			'requires'     => '',
			'requires_php' => '',
		);
		$updates = get_site_transient( 'update_plugins' );
		$header  = (string) ( self::installed_plugins()[ $plugin_file ]['UpdateURI'] ?? '' );

		// Read as `wp_update_plugins()` reads it: `w.org/plugin/<slug>` has no
		// scheme, which `sanitize_url()` adds before the host is parsed.
		if ( '' !== $header && ! in_array( wp_parse_url( sanitize_url( $header ), PHP_URL_HOST ), array( 'w.org', 'wordpress.org' ), true ) ) {
			return array_merge( $none, array( 'source' => 'vendor' ) );
		}

		if ( ! is_object( $updates ) ) {
			return $none;
		}

		$response = isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();
		$current  = isset( $updates->no_update ) && is_array( $updates->no_update ) ? $updates->no_update : array();
		$entry    = $response[ $plugin_file ] ?? null;

		if ( is_object( $entry ) ) {
			$id      = isset( $entry->id ) && is_string( $entry->id ) ? $entry->id : '';
			$package = isset( $entry->package ) && is_string( $entry->package ) ? $entry->package : '';

			if ( ! str_starts_with( $id, self::WPORG_ID_PREFIX ) || ! str_starts_with( $package, self::WPORG_PACKAGE_PREFIX ) ) {
				return array_merge( $none, array( 'source' => 'vendor' ) );
			}

			return array(
				'source'       => 'wporg',
				'new_version'  => isset( $entry->new_version ) && is_string( $entry->new_version ) ? $entry->new_version : null,
				'requires'     => isset( $entry->requires ) && is_string( $entry->requires ) ? $entry->requires : '',
				'requires_php' => isset( $entry->requires_php ) && is_string( $entry->requires_php ) ? $entry->requires_php : '',
			);
		}

		$known = $current[ $plugin_file ] ?? null;

		if ( is_object( $known ) && isset( $known->id ) && is_string( $known->id ) && str_starts_with( $known->id, self::WPORG_ID_PREFIX ) ) {
			return array_merge( $none, array( 'source' => 'wporg' ) );
		}

		return $none;
	}

	/**
	 * What an update entry needs that this site does not run, e.g.
	 * `PHP 8.3`, or null. Core's `bulk_upgrade()` refuses the same.
	 *
	 * @param array{requires: string, requires_php: string} $entry An {@see self::update_entry()} answer.
	 */
	private static function unmet_requirement( array $entry ): ?string {
		if ( '' !== $entry['requires'] && ! is_wp_version_compatible( $entry['requires'] ) ) {
			return 'WordPress ' . $entry['requires'];
		}

		if ( '' !== $entry['requires_php'] && ! is_php_version_compatible( $entry['requires_php'] ) ) {
			return 'PHP ' . $entry['requires_php'];
		}

		return null;
	}

	/**
	 * The update an administrator started for `$plugin_file`, or null when
	 * there is none or it waited past {@see self::PENDING_LIFETIME}.
	 *
	 * @param string $plugin_file The plugin file.
	 * @return array{slug: string, from_version: string, target_version: string, backup_id: string, user_id: int, requested_at: int, claimed_at: int}|null
	 */
	public static function pending( string $plugin_file ): ?array {
		return self::all_pending()[ $plugin_file ] ?? null;
	}

	/**
	 * Every update still waiting, by plugin file.
	 *
	 * @return array<string, array{slug: string, from_version: string, target_version: string, backup_id: string, user_id: int, requested_at: int, claimed_at: int}>
	 */
	private static function all_pending(): array {
		$stored  = get_option( self::PENDING_OPTION );
		$pending = array();

		foreach ( is_array( $stored ) ? $stored : array() as $plugin_file => $entry ) {
			if ( ! is_string( $plugin_file ) || ! is_array( $entry ) || ! is_string( $entry['backup_id'] ?? null ) || ! is_int( $entry['requested_at'] ?? null ) ) {
				continue;
			}

			if ( $entry['requested_at'] + self::PENDING_LIFETIME < time() ) {
				continue;
			}

			$pending[ $plugin_file ] = array(
				'slug'           => dirname( $plugin_file ),
				'from_version'   => (string) ( $entry['from_version'] ?? '' ),
				'target_version' => (string) ( $entry['target_version'] ?? '' ),
				'backup_id'      => $entry['backup_id'],
				'user_id'        => (int) ( $entry['user_id'] ?? 0 ),
				'requested_at'   => $entry['requested_at'],
				'claimed_at'     => (int) ( $entry['claimed_at'] ?? 0 ),
			);
		}

		return $pending;
	}

	/**
	 * Each plugin's last outcome still worth showing, by slug.
	 *
	 * @return array<string, array{id: string, status: string, from_version: string, to_version: string, at: int, error: string, check: string, backup_id: string, via: string}>
	 */
	public static function outcomes(): array {
		return self::stored_outcomes();
	}

	/**
	 * Every well-formed outcome in the option within its lifetime; the next
	 * write drops the rest.
	 *
	 * @return array<string, array{id: string, status: string, from_version: string, to_version: string, at: int, error: string, check: string, backup_id: string, via: string}>
	 */
	private static function stored_outcomes(): array {
		$stored   = get_option( self::OUTCOMES_OPTION );
		$outcomes = array();

		foreach ( is_array( $stored ) ? $stored : array() as $slug => $outcome ) {
			if ( ! is_string( $slug ) || ! is_array( $outcome ) || ! in_array( $outcome['status'] ?? null, self::OUTCOME_STATUSES, true ) || ! is_int( $outcome['at'] ?? null ) ) {
				continue;
			}

			if ( $outcome['at'] + self::OUTCOME_LIFETIME < time() ) {
				continue;
			}

			$outcomes[ $slug ] = array(
				'id'           => (string) ( $outcome['id'] ?? '' ),
				'status'       => $outcome['status'],
				'from_version' => (string) ( $outcome['from_version'] ?? '' ),
				'to_version'   => (string) ( $outcome['to_version'] ?? '' ),
				'at'           => $outcome['at'],
				'error'        => (string) ( $outcome['error'] ?? '' ),
				'check'        => (string) ( $outcome['check'] ?? '' ),
				'backup_id'    => (string) ( $outcome['backup_id'] ?? '' ),
				'via'          => self::via( $outcome ),
			);
		}

		return $outcomes;
	}

	/**
	 * Every outcome the check-in may report, each with its slug: the latest
	 * per plugin, then those they replaced unreported.
	 *
	 * @return list<array{id: string, slug: string, status: string, from_version: string, to_version: string, at: int, error: string, check: string, backup_id: string, via: string}>
	 */
	private static function reportable(): array {
		$reportable = array();

		foreach ( self::outcomes() as $slug => $outcome ) {
			$reportable[] = array_merge( $outcome, array( 'slug' => $slug ) );
		}

		return array_merge( $reportable, self::backlog() );
	}

	/**
	 * The replaced outcomes still unreported, within their lifetime.
	 *
	 * @return list<array{id: string, slug: string, status: string, from_version: string, to_version: string, at: int, error: string, check: string, backup_id: string, via: string}>
	 */
	private static function backlog(): array {
		$stored  = get_option( self::BACKLOG_OPTION );
		$backlog = array();

		foreach ( is_array( $stored ) ? $stored : array() as $outcome ) {
			if ( ! is_array( $outcome ) || ! is_string( $outcome['id'] ?? null ) || ! is_string( $outcome['slug'] ?? null ) || ! in_array( $outcome['status'] ?? null, self::OUTCOME_STATUSES, true ) || ! is_int( $outcome['at'] ?? null ) ) {
				continue;
			}

			if ( $outcome['at'] + self::OUTCOME_LIFETIME < time() ) {
				continue;
			}

			$backlog[] = array(
				'id'           => $outcome['id'],
				'slug'         => $outcome['slug'],
				'status'       => $outcome['status'],
				'from_version' => (string) ( $outcome['from_version'] ?? '' ),
				'to_version'   => (string) ( $outcome['to_version'] ?? '' ),
				'at'           => $outcome['at'],
				'error'        => (string) ( $outcome['error'] ?? '' ),
				'check'        => (string) ( $outcome['check'] ?? '' ),
				'backup_id'    => (string) ( $outcome['backup_id'] ?? '' ),
				'via'          => self::via( $outcome ),
			);
		}

		return $backlog;
	}

	/**
	 * Before `$slug`'s outcome is replaced, keeps it for the check-in if the
	 * cloud has not recorded it. Called holding {@see self::STATE_LOCK}.
	 *
	 * @param array<string, array<string, mixed>> $outcomes The outcomes about to be written.
	 * @param string                              $slug     The plugin whose outcome is replaced.
	 */
	private static function keep_unreported( array $outcomes, string $slug ): void {
		$replaced = $outcomes[ $slug ] ?? null;
		$reported = get_option( self::REPORTED_OPTION );

		if ( ! is_array( $replaced ) || '' === ( $replaced['id'] ?? '' ) || in_array( $replaced['id'], is_array( $reported ) ? $reported : array(), true ) ) {
			return;
		}

		$backlog   = self::backlog();
		$backlog[] = array_merge( $replaced, array( 'slug' => $slug ) );

		update_option( self::BACKLOG_OPTION, array_slice( $backlog, -self::BACKLOG_MAX ), false );
	}

	/**
	 * An outcome as stored.
	 *
	 * @param string               $status     One of {@see self::OUTCOME_STATUSES}.
	 * @param array<string, mixed> $entry      The pending entry it ends.
	 * @param string               $to_version The version installed or offered.
	 * @param string               $check      Which check failed, or how the update was checked.
	 * @param string               $error      What failed.
	 * @param string               $via        One of {@see self::OUTCOME_VIA}.
	 * @return array<string, mixed>
	 */
	private static function outcome_record( string $status, array $entry, string $to_version, string $check, string $error, string $via = 'click' ): array {
		return array(
			'id'           => wp_generate_uuid4(),
			'status'       => $status,
			'from_version' => (string) ( $entry['from_version'] ?? '' ),
			'to_version'   => $to_version,
			'at'           => time(),
			'error'        => $error,
			'check'        => $check,
			'backup_id'    => (string) ( $entry['backup_id'] ?? '' ),
			'via'          => $via,
		);
	}

	/**
	 * A stored outcome's {@see self::OUTCOME_VIA}: one stored before
	 * `105.9cm2` was an administrator's click.
	 *
	 * @param array<string, mixed> $outcome A stored outcome.
	 */
	private static function via( array $outcome ): string {
		return in_array( $outcome['via'] ?? null, self::OUTCOME_VIA, true ) ? $outcome['via'] : 'click';
	}

	/**
	 * Runs `$write` holding {@see self::STATE_LOCK}, waiting up to three
	 * seconds for it, or `$tries` polls.
	 *
	 * @param callable(): void $write The read and write of the options.
	 * @param int              $tries How many times to try the lock.
	 * @return bool False when the lock stayed held, and `$write` did not run.
	 */
	private static function with_state_lock( callable $write, int $tries = self::STATE_LOCK_TRIES ): bool {
		if ( ! self::hold_state_lock( $tries ) ) {
			return false;
		}

		try {
			$write();
		} finally {
			self::release_state_lock();
		}

		return true;
	}

	/**
	 * Takes {@see self::STATE_LOCK}, waiting up to three seconds for it, or
	 * `$tries` polls. Besides this class's own writes, a full-site restore's
	 * switch holds it from its snapshot of these options to writing them back
	 * ({@see self::take_state_lock()}, `plans/phase_112.md` `112.15`).
	 *
	 * @param int $tries How many times to try the lock.
	 * @return bool Whether it is now held, to be released with {@see self::release_state_lock()}.
	 */
	private static function hold_state_lock( int $tries = self::STATE_LOCK_TRIES ): bool {
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';

		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		for ( $try = 0; $try < $tries; $try++ ) {
			// `create_lock()` reads the row with `get_option()`, which keeps
			// this request's first copy: dropped before each try, so a writer
			// waiting sees a holder's renewals and never takes its row as
			// stale from a date read a minute before (`/code-review high`
			// round 7, `112.15`).
			Brawnbase_Fresh_Option::forget_cached( self::STATE_LOCK . '.lock' );

			if ( WP_Upgrader::create_lock( self::STATE_LOCK, self::STATE_LOCK_SECONDS ) ) {
				return true;
			}

			// No wait after the last try: nothing tries again.
			if ( $try + 1 < $tries ) {
				usleep( self::STATE_LOCK_POLL_MICROSECONDS );
			}
		}

		return false;
	}

	/**
	 * Releases {@see self::STATE_LOCK}.
	 */
	private static function release_state_lock(): void {
		WP_Upgrader::release_lock( self::STATE_LOCK );
	}

	/**
	 * Takes {@see self::STATE_LOCK} for a holder that may outlast
	 * {@see self::STATE_LOCK_SECONDS} and so renews it
	 * ({@see self::renew_state_lock()}): a full-site restore's switch.
	 *
	 * @param bool $wait Whether to wait for a holder under way, or try once.
	 * @return int The time the lock's row now holds, which names this holder; 0 when the lock stayed held.
	 */
	public static function take_state_lock( bool $wait = true ): int {
		if ( ! self::hold_state_lock( $wait ? self::STATE_LOCK_TRIES : 1 ) ) {
			return 0;
		}

		// The time `WP_Upgrader::create_lock()` dated the row with, read back
		// rather than written again: a second write that did not land would
		// name this holder by a time its row never held, so it could neither
		// renew nor release the lock (`/code-review high` round 8, `112.15`).
		$row = Brawnbase_Fresh_Option::read( self::STATE_LOCK . '.lock' );

		return is_scalar( $row ) ? max( 0, (int) $row ) : 0;
	}

	/**
	 * Dates {@see self::STATE_LOCK}'s row now, as `WP_Upgrader::create_lock()`
	 * dates it, while this holder still has it: a writer waiting in
	 * {@see self::finish()} takes a row older than
	 * {@see self::STATE_LOCK_SECONDS} as a dead holder's.
	 *
	 * @param int $since  The time {@see self::take_state_lock()} returned.
	 * @param int $latest The time this holder last wrote, from that or this.
	 * @return int The time the row now holds; 0 when another holds it (a row dated after `$latest`, which only a writer that took it as stale writes), none does, or the row is too near stale to renew without racing a writer taking it ({@see self::STATE_LOCK_RENEW_MARGIN_SECONDS}).
	 */
	public static function renew_state_lock( int $since, int $latest ): int {
		$held = self::held_state_lock( $since, $latest );

		if ( null === $held || time() - (int) $held >= self::STATE_LOCK_SECONDS - self::STATE_LOCK_RENEW_MARGIN_SECONDS ) {
			return 0;
		}

		$now = time();

		// Only over the row read: a writer that took it as stale since keeps
		// it (`Brawnbase_Tick_Lock::swap()`, `/code-review high`, `112.15`).
		require_once __DIR__ . '/class-brawnbase-tick-lock.php';

		return Brawnbase_Tick_Lock::swap( self::STATE_LOCK . '.lock', $held, (string) $now ) ? $now : 0;
	}

	/**
	 * Takes {@see self::STATE_LOCK} over from a holder that died, from what
	 * it recorded once each renewal had landed: the time it took the lock,
	 * and the last time it recorded. Its row may hold one renewal later than
	 * that (the request died between the two writes), and a writer that took
	 * it as stale wrote a time at least {@see self::STATE_LOCK_SECONDS} after
	 * the row's (`WP_Upgrader::create_lock()` takes a row that old), so a row
	 * dated less than that after the time recorded is still the dead
	 * holder's (`plans/phase_112.md` `112.15`: a full-site restore's switch
	 * that stopped).
	 *
	 * @param int $since    The time {@see self::take_state_lock()} returned to the holder that died.
	 * @param int $recorded The last time it recorded.
	 * @return int The time the row now holds, which names this holder; 0 when the row is another's, or there is none.
	 */
	public static function take_over_state_lock( int $since, int $recorded ): int {
		return 0 === $since || $recorded < $since ? 0 : self::renew_state_lock( $since, $recorded + self::STATE_LOCK_SECONDS - 1 );
	}

	/**
	 * Releases {@see self::STATE_LOCK} if this holder still has it, never a
	 * writer's that took it as stale.
	 *
	 * @param int $since  The time {@see self::take_state_lock()} returned.
	 * @param int $latest The time this holder last wrote.
	 */
	public static function release_state_lock_held( int $since, int $latest ): void {
		$held = self::held_state_lock( $since, $latest );

		// Only over the row read: core's `release_lock()` deletes whatever
		// the row holds, so a writer that took it as stale meanwhile would
		// lose its lock (`/code-review high` round 7, `112.15`).
		if ( null !== $held ) {
			require_once __DIR__ . '/class-brawnbase-tick-lock.php';

			Brawnbase_Tick_Lock::delete( self::STATE_LOCK . '.lock', $held );
		}
	}

	/**
	 * {@see self::STATE_LOCK}'s row as stored, while it holds a time this
	 * holder wrote: between when it took the lock and when it last renewed
	 * it. Another writer takes the lock only once its row is
	 * {@see self::STATE_LOCK_SECONDS} older than its own clock, so the time
	 * it writes is always later than this holder's last. Read for a renewal
	 * to swap, or a release to delete.
	 *
	 * @param int $since  The time {@see self::take_state_lock()} returned.
	 * @param int $latest The time this holder last wrote.
	 * @return string|null The row's value, or null when it is another's or there is none.
	 */
	private static function held_state_lock( int $since, int $latest ): ?string {
		if ( 0 === $since ) {
			return null;
		}

		// From the row: a writer in another request changes only the database.
		require_once __DIR__ . '/class-brawnbase-fresh-option.php';

		$row   = Brawnbase_Fresh_Option::read( self::STATE_LOCK . '.lock' );
		$dated = (int) $row;

		return is_scalar( $row ) && $dated >= $since && $dated <= $latest ? (string) $row : null;
	}

	/**
	 * Where a run in the status payload's history stands for the update
	 * waiting on it, or null when it is not among the runs listed.
	 *
	 * `landed` is a finished run (`completed`, or `completed_over_cap`, which
	 * the Backup tab also counts as finished) holding the site's files
	 * (`hasFullSiteArchive`, what *Restore full site* restores), whose files
	 * this site recorded uploading, every archive a restore reads
	 * (`Brawnbase_Archive_Checksum_Record::holds_site_files()`), and missing
	 * nothing it needs: D2's backup the update waits for. A finished run
	 * without them is `failed`, with `check` saying why
	 * (`backup_no_site_files`, `backup_incomplete`). A run missing only its
	 * content export still landed: restoring the site needs none.
	 *
	 * @param array<string, mixed> $status    The cloud's status payload.
	 * @param string               $backup_id The run.
	 * @return array{phase: 'running'|'landed'|'failed', reason: string, check: string}|null
	 */
	public static function run( array $status, string $backup_id ): ?array {
		foreach ( is_array( $status['backups'] ?? null ) ? $status['backups'] : array() as $backup ) {
			if ( is_array( $backup ) && ( $backup['id'] ?? null ) === $backup_id ) {
				return self::backup_phase( $backup );
			}
		}

		return null;
	}

	/**
	 * {@see self::run()} for one backup row.
	 *
	 * @param array<string, mixed> $backup One of the status payload's `backups`.
	 * @return array{phase: 'running'|'landed'|'failed', reason: string, check: string}
	 */
	private static function backup_phase( array $backup ): array {
		$backup_status = is_string( $backup['status'] ?? null ) ? $backup['status'] : '';

		if ( 'running' === $backup_status ) {
			return array(
				'phase'  => 'running',
				'reason' => '',
				'check'  => '',
			);
		}

		if ( ! in_array( $backup_status, array( 'completed', 'completed_over_cap' ), true ) ) {
			return array(
				'phase'  => 'failed',
				'reason' => is_string( $backup['failureReason'] ?? null ) ? $backup['failureReason'] : '',
				'check'  => '',
			);
		}

		$incomplete = is_array( $backup['incomplete'] ?? null ) ? $backup['incomplete'] : array();
		$missing    = is_string( $incomplete['missing'] ?? null ) ? $incomplete['missing'] : '';

		if ( '' !== $missing && 'content' !== $missing ) {
			$reasons = array_filter(
				is_array( $incomplete['reasons'] ?? null ) ? $incomplete['reasons'] : array(),
				static fn ( $reason ): bool => is_string( $reason ) && '' !== $reason
			);

			return array(
				'phase'  => 'failed',
				'reason' => implode( "\n", $reasons ),
				'check'  => 'backup_incomplete',
			);
		}

		if ( true !== ( $backup['hasFullSiteArchive'] ?? false ) ) {
			return array(
				'phase'  => 'failed',
				'reason' => '',
				'check'  => 'backup_no_site_files',
			);
		}

		// A1 (`plans/phase_105.md` `105.10`): landed on this site's word too,
		// never the cloud's alone. The uploader records an archive just after
		// the cloud accepts it, in the same request, so while this site's own
		// run of the backup is still going a missing record is not yet a
		// failure.
		require_once __DIR__ . '/class-brawnbase-archive-checksum-record.php';

		if ( ! Brawnbase_Archive_Checksum_Record::holds_site_files( (string) ( $backup['id'] ?? '' ) ) ) {
			require_once __DIR__ . '/class-brawnbase-archive-run-state.php';

			$own_run = Brawnbase_Archive_Run_State::get();
			$running = null !== $own_run && ( $backup['id'] ?? null ) === $own_run['site_backup_id'];

			return array(
				'phase'  => $running ? 'running' : 'failed',
				'reason' => '',
				'check'  => $running ? '' : 'backup_no_site_files',
			);
		}

		return array(
			'phase'  => 'landed',
			'reason' => '',
			'check'  => '',
		);
	}

	/**
	 * The run of this site still running, in the status payload's history,
	 * or null. A run that started before the click still captures the site
	 * before the update, so the click waits for it instead of starting one.
	 *
	 * @param array<string, mixed> $status The cloud's status payload.
	 */
	public static function running_backup_id( array $status ): ?string {
		foreach ( is_array( $status['backups'] ?? null ) ? $status['backups'] : array() as $backup ) {
			if ( is_array( $backup ) && 'running' === ( $backup['status'] ?? null ) && is_string( $backup['id'] ?? null ) && '' !== $backup['id'] ) {
				return $backup['id'];
			}
		}

		return null;
	}

	/**
	 * When the last backup ran, as the Backup tab words it, or empty.
	 *
	 * @param array<string, mixed> $status The cloud's status payload.
	 */
	private static function last_backup_label( array $status ): string {
		$last = is_array( $status['lastBackup'] ?? null ) ? $status['lastBackup'] : null;

		if ( null === $last ) {
			return '';
		}

		require_once __DIR__ . '/class-brawnbase-backup-time.php';

		return Brawnbase_Backup_Time::label( Brawnbase_Backup_Time::instant( $last['startedAt'] ?? null ), is_string( $last['dateLabel'] ?? null ) ? $last['dateLabel'] : '' );
	}

	/**
	 * When an outcome happened, as the Backup tab words a time: an outcome is
	 * kept a week, so a bare time of day would mislead.
	 *
	 * @param int $at The outcome's Unix time.
	 */
	private static function outcome_time_label( int $at ): string {
		require_once __DIR__ . '/class-brawnbase-backup-time.php';

		return Brawnbase_Backup_Time::label( $at, '' );
	}

	/**
	 * The plugin file of the installed plugin in folder `$slug`, or null.
	 *
	 * @param string $slug The plugin's folder.
	 */
	public static function installed_plugin_file( string $slug ): ?string {
		foreach ( array_keys( self::installed_plugins() ) as $plugin_file ) {
			if ( dirname( (string) $plugin_file ) === $slug ) {
				return (string) $plugin_file;
			}
		}

		return null;
	}

	/**
	 * Core's `get_plugins()`, cached by core in the `plugins` group. Every
	 * caller runs in wp-admin, where core has loaded it (as
	 * `Brawnbase_File_Fix_Links::installed_plugins()` reads it).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function installed_plugins(): array {
		return function_exists( 'get_plugins' ) ? get_plugins() : array();
	}
}
