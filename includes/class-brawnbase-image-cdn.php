<?php
/**
 * The Image CDN's switch: what this site remembers, and the cloud calls behind it.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Crypto;
use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-image-cdn-url.php';
require_once __DIR__ . '/class-brawnbase-fresh-option.php';

/**
 * A site's own images, fetched on demand (`docs/adr/0083` Amendments 3 to 5,
 * `plans/phase_105.md` `105.8i`). Off by default, and only ever turned on by a
 * person on the Asset Library tab.
 *
 * **Thin, like the rest of the plugin.** Whether a plan carries this, what it
 * includes and whether a new size may convert are all the cloud's, read
 * server-side and written to the permit the Worker reads. A site that says it
 * is on proves nothing, and the plugin never spends (Amendment 4, ruling 3).
 *
 * **Remembered in one autoloaded option, because every page view reads it** and
 * no page view may make an HTTP call. The signing key is encrypted as the site
 * credential is, so a copy of the database cannot spend the customer's
 * allowance. Off, the option stays with no key in it: the site can still tell
 * the cloud about a deleted image while its sizes wait out their grace (rule 8).
 *
 * **Turning it off works locally first.** The next page already names the
 * site's own URLs, whatever the cloud said, and a failed call is sent again by
 * {@see self::refresh()}. A page cache that still names a CDN URL falls back
 * through the disabled permit (rule 7).
 *
 * On a network each site has its own option and its own uploads path, and the
 * main site's uploads folder holds the others' `sites/` folders, which it never
 * signs. So this is safe on multisite.
 *
 * @phpstan-type State array{on: bool, signing_key: string|null, site_id: string, base_url: string, origin: string, widths: array<int, int>}
 * @phpstan-type Uploads array{url: string, path: string, host: string, dir: string}
 */
final class Brawnbase_Image_Cdn {

	/** The WP-Cron event that keeps the state current while it is on. */
	public const REFRESH_HOOK = 'brawnbase_image_cdn_refresh';

	/** The WP-Cron event that tells the cloud about deleted files. */
	public const DELETED_HOOK = 'brawnbase_image_cdn_deleted';

	/**
	 * WP-Cron hook: one read of where this site stands, after a nudge
	 * (`plans/phase_105.md` `105.9ci`, {@see self::read_once_after()}). Its own
	 * hook, so it never stands in for the daily refresh's event, whose
	 * schedule {@see self::pace_refresh()} reads.
	 */
	public const READ_ONCE_HOOK = 'brawnbase_image_cdn_read_once';

	/**
	 * Held while the cloud's drive has read the Image CDN recently
	 * (`Brawnbase_Rest_Controller::post_work_advance()`).
	 */
	public const DRIVE_READ_TRANSIENT = 'brawnbase_image_cdn_drive_read';

	/** WP-Cron hook: try a reconnect's adopt again ({@see self::adopt_after_connect()}). */
	public const ADOPT_HOOK = 'brawnbase_image_cdn_adopt';

	/**
	 * How often it reads where it stands while nothing has changed: once a
	 * day, as the plugin's idle check-in (`plans/phase_105.md` `105.9ci`). A
	 * change in the cloud (a hold at the traffic ceiling, its lift, a permit
	 * the cloud changed) sends this site a nudge, read at once
	 * ({@see self::refresh_after_nudge()}); this is the safety net for a nudge
	 * that never arrived.
	 */
	public const RECURRENCE = 'daily';

	/** The one option a page view reads. */
	private const OPTION = 'brawnbase_image_cdn';

	/** Paths waiting to be reported as deleted, oldest first. */
	private const DELETED_OPTION = 'brawnbase_image_cdn_deleted';

	/**
	 * Set while the switch is forgotten for a change of credential: the cloud
	 * may still hold sizes of this site's files, so deletions are still noted.
	 */
	private const NOTING_OPTION = 'brawnbase_image_cdn_noting';

	/** `medialibrary.site_images.max_deleted_files_per_request`. */
	private const DELETED_PER_CALL = 200;

	/** `DeletedSiteImageFilesRequest`'s limit on a path. */
	private const MAX_PATH_LENGTH = 512;

	/**
	 * The most widths a grid keeps, and the widest it keeps: an image with no
	 * `srcset` gets a candidate per narrower width, so an unbounded grid from
	 * the cloud would bloat every page (`105.10`'s security pass, V-4). The
	 * cloud sends six, up to 2560.
	 */
	private const MAX_GRID_WIDTHS = 16;

	private const MAX_GRID_WIDTH = 8192;

	/** The status of a cloud request it refused for what it held. */
	private const HTTP_UNPROCESSABLE = 422;

	/** A network's main site holds each other site's uploads beneath its own. */
	private const NETWORK_SITES_FOLDER = 'sites/';

	/** Held only while the queue is rewritten, so one request cannot lose another's. */
	private const DELETED_LOCK_OPTION = 'brawnbase_image_cdn_deleted_lock';

	/** Past this a lock is a request that died holding it. */
	private const DELETED_LOCK_TTL_SECONDS = 30;

	/** How many times to wait for the lock, and how long each wait is. */
	private const DELETED_LOCK_ATTEMPTS = 20;

	private const DELETED_LOCK_WAIT_MICROSECONDS = 50000;

	/**
	 * The file types the CDN serves. A subset of `paths.ts`' list: a GIF stays on
	 * the site, because no source confirms an animation survives AVIF, and a
	 * frozen animation would make the page worse.
	 */
	private const EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'webp' );

	/**
	 * Files this request deleted.
	 *
	 * @var array<string, true>
	 */
	private static array $deleted = array();

	/**
	 * Registers what must run on every request, wherever a file can be deleted.
	 */
	public static function register(): void {
		add_filter( 'wp_delete_file', array( __CLASS__, 'note_deleted_file' ) );
		add_action( 'shutdown', array( __CLASS__, 'persist_deleted' ) );
		add_action( self::DELETED_HOOK, array( __CLASS__, 'run_deleted' ) );
		add_action( self::REFRESH_HOOK, array( __CLASS__, 'run_refresh' ) );
		add_action( self::ADOPT_HOOK, array( __CLASS__, 'run_adopt' ) );
		add_action( self::READ_ONCE_HOOK, array( __CLASS__, 'refresh_after_nudge' ) );
	}

	/**
	 * What this site remembers, or null when it has never been on. A delivery
	 * address an earlier version kept that is not https on a plain host name
	 * counts as nothing remembered, so it never reaches a page, and the Image
	 * CDN stays off here until a person turns it on again.
	 *
	 * @phpstan-return State|null
	 */
	public static function state(): ?array {
		$state = get_option( self::OPTION );

		if ( ! is_array( $state ) || ! isset( $state['on'], $state['site_id'], $state['base_url'], $state['origin'], $state['widths'] ) ) {
			return null;
		}

		if ( ! is_string( $state['base_url'] ) || Brawnbase_Image_Cdn_Url::https_origin( $state['base_url'] ) !== $state['base_url'] ) {
			return null;
		}

		/**
		 * Only {@see self::store()} writes this option.
		 *
		 * @phpstan-var State $state
		 */
		return $state;
	}

	/**
	 * Whether this site is on, as far as it remembers.
	 */
	public static function is_on(): bool {
		return true === ( self::state()['on'] ?? false );
	}

	/**
	 * The signing key, decrypted, or null when nothing should be signed: off,
	 * a plan that ended, or a key this site can no longer read.
	 */
	public static function signing_key(): ?string {
		$state = self::state();

		if ( null === $state || ! $state['on'] || null === $state['signing_key'] ) {
			return null;
		}

		return Crypto::decrypt( $state['signing_key'] );
	}

	/**
	 * Where this site's uploads are, or null when WordPress cannot say.
	 *
	 * @phpstan-return Uploads|null
	 */
	public static function uploads(): ?array {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$host = wp_parse_url( $uploads['baseurl'], PHP_URL_HOST );
		$path = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );

		if ( ! is_string( $host ) || ! is_string( $path ) || '' === $host || '' === trim( $path, '/' ) ) {
			return null;
		}

		return array(
			'url'  => trailingslashit( (string) preg_replace( '#^https?:#i', '', $uploads['baseurl'] ) ),
			'path' => untrailingslashit( $path ),
			'host' => strtolower( $host ),
			'dir'  => untrailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . '/',
		);
	}

	/**
	 * Whether a file of this name is one the CDN serves.
	 *
	 * @param string $path A path or a file name.
	 */
	public static function serves_file_type( string $path ): bool {
		return in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true );
	}

	/**
	 * Whether a path beneath the uploads folder is one this site signs and reports.
	 * The one rule for both, held to `paths.ts` and to `DeletedSiteImageFilesRequest`,
	 * the stricter of the two: a file served and then refused deletion would leave
	 * a public copy of an image its owner deleted (rule 8), and a name that is
	 * refused here simply stays on the site.
	 *
	 * @param string $path Beneath the uploads folder, decoded.
	 */
	public static function is_held_path( string $path ): bool {
		return strlen( $path ) <= self::MAX_PATH_LENGTH
			&& self::serves_file_type( $path )
			&& ! ( is_multisite() && is_main_site() && str_starts_with( $path, self::NETWORK_SITES_FOLDER ) )
			&& '' !== wp_check_invalid_utf8( $path )
			&& 1 !== preg_match( '/[\x00-\x1f\x7f\\\\?#]/', $path )
			&& 1 !== preg_match( '#(?:^|/)\.{0,2}(?:/|$)#', $path );
	}

	/**
	 * Turns it on: the switch's only way in, and only ever from a person.
	 *
	 * @param array<string, mixed>|null $before The cloud's answer the caller has just read, so it is not read twice.
	 * @return array<string, mixed>|WP_Error The cloud's answer.
	 */
	public static function turn_on( ?array $before = null ) {
		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$uploads = self::uploads();

		if ( null === $uploads ) {
			return new WP_Error( 'brawnbase_image_cdn_uploads', __( 'WordPress could not say where this site keeps its uploads.', 'brawnbase' ) );
		}

		$before = $before ?? Brawnbase_Dam_Cloud_Client::image_cdn();

		if ( is_wp_error( $before ) ) {
			return $before;
		}

		// Rule 2: the Worker fetches from the site's verified host and the plugin
		// names only a path. Uploads on any other host would 404 there, and the
		// fallback would send the visitor to a file that was never on it.
		if ( ! self::is_on_host( self::origin_of( $before ), $uploads['host'] ) ) {
			return new WP_Error(
				'brawnbase_image_cdn_host',
				sprintf(
					/* translators: %s: the host this site's uploads are on. */
					__( 'This site keeps its uploads on %s, so the Image CDN cannot fetch them from this site.', 'brawnbase' ),
					$uploads['host']
				)
			);
		}

		$result = Brawnbase_Dam_Cloud_Client::turn_on_image_cdn( $uploads['path'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! self::store( $result, true ) ) {
			return new WP_Error( 'brawnbase_image_cdn_state', __( 'This site could not keep the Image CDN’s settings, so it stays off.', 'brawnbase' ) );
		}

		if ( ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			self::schedule_refresh();
		}

		self::pace_refresh();

		return $result;
	}

	/**
	 * Takes the cloud's switch as this site's own once a person has just
	 * connected it, so reconnecting a site never turns its Image CDN off (owner,
	 * 2026-11-13, `plans/phase_105.md` `105.9p`: *"If a site is restored or
	 * reconnected why do we change anything"*). Connecting forgets the old
	 * connection's key and switch, and the cloud keeps the site's own record of
	 * whether it is on; until now a reconnected site remembered nothing, and its
	 * next refresh switched the cloud off to match (measured on a shared host
	 * the same day).
	 *
	 * Only here, straight after a person completes connect on this site: every
	 * other read keeps the rule that the cloud saying on never turns a site on
	 * ({@see self::refresh()}). It turns on through {@see self::turn_on()}, as
	 * the person's own switch does, so the cloud gets this site's uploads path
	 * as it is now and an origin on another host is refused (rule 2): a site
	 * that moved host or uploads folder before reconnecting is never pointed at
	 * the old one. A site the cloud holds off stays off.
	 *
	 * **The two sides end up agreeing.** A read or turn-on the cloud did not
	 * answer is tried again an hour later ({@see self::run_adopt()}), until the
	 * site is on or the cloud says off. A turn-on this site refuses itself (its
	 * uploads on another host, or nowhere WordPress can say, or settings it
	 * cannot keep) tells the cloud off, since this site cannot serve it: the
	 * cloud would otherwise show it on while no page names it.
	 */
	public static function adopt_after_connect(): void {
		wp_clear_scheduled_hook( self::ADOPT_HOOK );

		// Deletions kept through the change of credential report under this one.
		self::schedule_after_activation();

		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$cloud = Brawnbase_Dam_Cloud_Client::image_cdn();

		if ( is_wp_error( $cloud ) ) {
			self::retry_adopt();
			return;
		}

		if ( true !== ( $cloud['on'] ?? false ) ) {
			return;
		}

		$result = self::turn_on( $cloud );

		if ( ! is_wp_error( $result ) ) {
			return;
		}

		if ( ! in_array( $result->get_error_code(), array( 'brawnbase_image_cdn_host', 'brawnbase_image_cdn_uploads', 'brawnbase_image_cdn_state' ), true ) ) {
			self::retry_adopt();
			return;
		}

		if ( is_wp_error( Brawnbase_Dam_Cloud_Client::turn_off_image_cdn() ) ) {
			self::retry_adopt();
		}
	}

	/**
	 * The WP-Cron event: a reconnect's adopt, again, while nothing has
	 * happened since. A site a person has turned on or off meanwhile, or that
	 * is no longer connected, is left as it is.
	 */
	public static function run_adopt(): void {
		if ( null === Store::get() || null !== self::state() ) {
			return;
		}

		self::adopt_after_connect();
	}

	/** One adopt waiting, an hour from now. */
	private static function retry_adopt(): void {
		if ( ! wp_next_scheduled( self::ADOPT_HOOK ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::ADOPT_HOOK );
		}
	}

	/**
	 * After a full-site restore concludes: its import replaced WP-Cron's
	 * schedule with the backup's, so the events go back as after an
	 * activation, and a site that is on reads the cloud soon. That read
	 * re-encrypts the signing key, which the import can leave unreadable on a
	 * site whose salts live in the database, and paces the next refresh by the
	 * account's traffic. On the next tick, never in this one: `wp_salt()`
	 * keeps each salt for the rest of the process, so a key written here
	 * would be encrypted with the salt from before the import.
	 * `plans/phase_105.md` `105.9p`.
	 */
	public static function after_restore(): void {
		self::schedule_after_activation();

		if ( self::is_on() ) {
			self::schedule_refresh_soon();
		}
	}

	/**
	 * Turns it off, here first. Every image is back on the site's own URLs
	 * before the cloud is asked anything, and {@see self::refresh()} sends a
	 * call that failed again.
	 *
	 * @return array<string, mixed>|WP_Error The cloud's answer.
	 */
	public static function turn_off() {
		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$state = self::state();

		if ( null !== $state ) {
			$state['on']          = false;
			$state['signing_key'] = null;

			update_option( self::OPTION, $state, true );
			Brawnbase_Image_Cdn_Rewriter::forget_request();
		}

		$result = Brawnbase_Dam_Cloud_Client::turn_off_image_cdn();

		if ( is_wp_error( $result ) ) {
			self::schedule_refresh_soon();
		} elseif ( null !== $state ) {
			wp_clear_scheduled_hook( self::REFRESH_HOOK );
		}

		return $result;
	}

	/**
	 * Reads where this site stands. The cloud decides everything but one thing:
	 * a site that is off here stays off. That includes a site with nothing
	 * remembered, after a reinstall or a reconnection, because the cloud saying on
	 * never turns a site on: only a person does. The cloud is told by the refresh
	 * event, never from here, because this runs when an admin page is drawn.
	 *
	 * @return array<string, mixed>|WP_Error The cloud's answer.
	 */
	public static function refresh() {
		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$cloud = Brawnbase_Dam_Cloud_Client::image_cdn();

		if ( is_wp_error( $cloud ) ) {
			return $cloud;
		}

		return self::settle( $cloud );
	}

	/**
	 * Switches hotlink protection (`plans/phase_74.md` `74.3m`). The cloud
	 * decides who may (this site's credential, for this site alone) and keeps
	 * the other sites Billing allowed; its answer is where the site stands, so
	 * it is read as a refresh reads it.
	 *
	 * @param bool $on Whether to refuse images embedded on other websites.
	 * @return array<string, mixed>|WP_Error The cloud's answer.
	 */
	public static function switch_hotlink( bool $on ) {
		// The card draws the switch only while the CDN is on here.
		if ( ! self::is_on() ) {
			return new WP_Error( 'brawnbase_image_cdn_off', __( 'Turn on the Image CDN first.', 'brawnbase' ) );
		}

		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$cloud = Brawnbase_Dam_Cloud_Client::switch_image_cdn_hotlink( $on );

		return is_wp_error( $cloud ) ? $cloud : self::settle( $cloud );
	}

	/**
	 * Keeps what the cloud said, but for the one thing it never decides: a site
	 * that is off here stays off ({@see self::refresh()}).
	 *
	 * @param array<string, mixed> $cloud The decoded response.
	 * @return array<string, mixed> The answer, as this site stands.
	 */
	private static function settle( array $cloud ): array {
		$state = self::state();

		if ( ! ( $state['on'] ?? false ) && true === ( $cloud['on'] ?? false ) ) {
			self::schedule_refresh_soon();

			$cloud['on'] = false;

			return $cloud;
		}

		if ( null !== $state ) {
			self::store( $cloud );
			self::pace_refresh();
		}

		return $cloud;
	}

	/**
	 * Keeps the refresh at {@see self::RECURRENCE}. Until `105.9ci` it read
	 * twice a day, and hourly while the account was near or held at its
	 * monthly traffic ceiling (`plans/phase_74.md` `74.3e`), since a hold only
	 * reached this site's pages when it read that the key was withheld; a hold
	 * and its lift now reach it by the cloud's nudge, and the Worker's
	 * disabled permit covers any URL written meanwhile (rule 7). An event left
	 * at the old pace by an earlier build is moved here, the next time
	 * anything reads.
	 *
	 * Only while this site is on: off, the event exists only to tell the cloud
	 * so, and {@see self::run_refresh()} owns it. An event that went missing
	 * (a reschedule that failed) is put back here, the next time anything reads.
	 */
	private static function pace_refresh(): void {
		if ( ! self::is_on() || wp_get_schedule( self::REFRESH_HOOK ) === self::RECURRENCE ) {
			return;
		}

		self::schedule_refresh_soon();
	}

	/**
	 * Reads where this site stands once, `$seconds` from now, on WP-Cron: a
	 * nudge for a hold or its lift that arrived among a drive's requests, too
	 * soon after the drive's last read (`plans/phase_105.md` `105.9ci`), still
	 * lands if the drive stops before reading again. A read already waiting
	 * covers it, so a drive's many requests leave one.
	 *
	 * @param int $seconds How long from now.
	 */
	public static function read_once_after( int $seconds ): void {
		if ( false === wp_next_scheduled( self::READ_ONCE_HOOK ) ) {
			wp_schedule_single_event( time() + $seconds, self::READ_ONCE_HOOK );
		}
	}

	/**
	 * Makes that one read due now: a nudge's own read where the server cannot
	 * end the response early (`Brawnbase_Work_Runner::defer()`'s fallback),
	 * whose request `spawn_cron()` then sends. One waiting for later is moved
	 * up, never kept beside it.
	 */
	public static function read_once_now(): void {
		wp_clear_scheduled_hook( self::READ_ONCE_HOOK );
		wp_schedule_single_event( time(), self::READ_ONCE_HOOK );
	}

	/**
	 * Reads where this site stands after the cloud nudged it
	 * (`plans/phase_105.md` `105.9ci`, `POST brawnbase/v1/work/advance` with
	 * no work waiting): the cloud sends one on a change this site acts on,
	 * such as a hold at the traffic ceiling or its lift, so the next page
	 * already names the right URLs. Only while on: off, nothing a page names
	 * depends on the cloud. A read that fails changes nothing, and the daily
	 * refresh reads again.
	 */
	public static function refresh_after_nudge(): void {
		if ( null === Store::get() || ! self::is_on() ) {
			return;
		}

		// A read that lands covers one waiting for later
		// ({@see self::read_once_after()}); one that fails leaves it.
		if ( ! is_wp_error( self::refresh() ) ) {
			wp_clear_scheduled_hook( self::READ_ONCE_HOOK );
		}
	}

	/**
	 * Puts back what deactivating the plugin cleared: the refresh for a site with
	 * something remembered, on or waiting to tell the cloud it is off, and any
	 * deletions still to report (rule 8).
	 */
	public static function schedule_after_activation(): void {
		if ( null !== self::state() && ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			self::schedule_refresh();
		}

		if ( array() !== self::deleted_queue() && ! wp_next_scheduled( self::DELETED_HOOK ) ) {
			wp_schedule_single_event( time(), self::DELETED_HOOK );
		}
	}

	/**
	 * The WP-Cron event. A failure leaves everything as it was, and the Worker's
	 * disabled permit covers a plan that ended meanwhile. Off here, this event
	 * only exists to tell the cloud, and it does so without reading first: the
	 * switch-off route stays open to a site that may read nothing.
	 */
	public static function run_refresh(): void {
		if ( null === Store::get() ) {
			return;
		}

		if ( self::is_on() ) {
			self::refresh();
		} else {
			require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

			if ( is_wp_error( Brawnbase_Dam_Cloud_Client::turn_off_image_cdn() ) ) {
				self::schedule_refresh_soon();
				return;
			}
		}

		if ( ! self::is_on() ) {
			wp_clear_scheduled_hook( self::REFRESH_HOOK );
		}
	}

	/**
	 * The `wp_delete_file` filter, which every deletion of a size or an original
	 * passes through: core's, an image editor's and another plugin's. Rule 8: a
	 * public copy of an image its owner deleted is a privacy defect.
	 *
	 * @param mixed $file The file being deleted.
	 * @return mixed The same file.
	 */
	public static function note_deleted_file( $file ) {
		if ( is_string( $file ) && ( null !== self::state() || get_option( self::NOTING_OPTION, false ) ) ) {
			$path = self::path_beneath_uploads( $file );

			if ( null !== $path ) {
				self::$deleted[ $path ] = true;
			}
		}

		return $file;
	}

	/**
	 * Writes this request's deletions to the queue once the request has ended:
	 * a bulk delete in the media library makes one write and no cloud call.
	 */
	public static function persist_deleted(): void {
		if ( array() === self::$deleted ) {
			return;
		}

		self::keep_deleted( array_keys( self::$deleted ) );

		self::$deleted = array();

		if ( ! wp_next_scheduled( self::DELETED_HOOK ) ) {
			wp_schedule_single_event( time(), self::DELETED_HOOK );
		}
	}

	/**
	 * Adds deleted files to the queue, under its lock: a request's own, and a
	 * restore's carried queue (`Brawnbase_Restore_Site_Identity`).
	 *
	 * @param array<int, string> $paths Paths beneath the uploads folder.
	 */
	public static function keep_deleted( array $paths ): void {
		if ( array() === $paths ) {
			return;
		}

		self::with_deleted_lock(
			static function () use ( $paths ): void {
				update_option( self::DELETED_OPTION, array_values( array_unique( array_merge( self::deleted_queue(), $paths ) ) ), false );
			}
		);
	}

	/**
	 * The WP-Cron event: one cloud call, then another event if paths remain.
	 */
	public static function run_deleted(): void {
		$queue = self::deleted_queue();

		if ( array() === $queue ) {
			return;
		}

		// Disconnected: kept for the next connection, which schedules this again
		// (`adopt_after_connect()`). Dropped, the cloud would keep serving an
		// image its owner deleted (rule 8, `105.9p`).
		if ( null === Store::get() ) {
			return;
		}

		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$paths  = array_slice( $queue, 0, self::DELETED_PER_CALL );
		$result = Brawnbase_Dam_Cloud_Client::image_cdn_deleted_files( $paths );

		$done = $paths;

		if ( is_wp_error( $result ) ) {
			$done = self::refused_paths( $result, $paths );

			if ( array() === $done ) {
				wp_schedule_single_event( time() + Brawnbase_Plugin::dam_usage_retry_delay( $result ), self::DELETED_HOOK );
				return;
			}
		}

		// Read again: a request may have queued more during the call.
		self::with_deleted_lock(
			static function () use ( $done ): void {
				update_option( self::DELETED_OPTION, array_values( array_diff( self::deleted_queue(), $done ) ), false );
			}
		);

		if ( array() !== self::deleted_queue() ) {
			wp_schedule_single_event( time(), self::DELETED_HOOK );
		}
	}

	/**
	 * Rewrites the queue with the lock held. A deleted file never comes back to be
	 * noted again, so a lost entry is a public copy that stays (rule 8). Past the
	 * wait it writes anyway, because a page must not hang on a lock and the race
	 * is then no worse than having none.
	 *
	 * @param callable(): void $write The rewrite.
	 */
	private static function with_deleted_lock( callable $write ): void {
		for ( $attempt = 0; $attempt < self::DELETED_LOCK_ATTEMPTS; $attempt++ ) {
			if ( self::acquire_deleted_lock() ) {
				try {
					$write();
				} finally {
					delete_option( self::DELETED_LOCK_OPTION );
				}

				return;
			}

			usleep( self::DELETED_LOCK_WAIT_MICROSECONDS );
		}

		$write();
	}

	/**
	 * {@see Brawnbase_Credential_Rotator}'s lock: `add_option()` writes for one
	 * caller, and a lock past its time belonged to a request that died.
	 */
	private static function acquire_deleted_lock(): bool {
		if ( add_option( self::DELETED_LOCK_OPTION, (string) time(), '', false ) ) {
			return true;
		}

		if ( time() - (int) Brawnbase_Fresh_Option::read( self::DELETED_LOCK_OPTION ) < self::DELETED_LOCK_TTL_SECONDS ) {
			return false;
		}

		delete_option( self::DELETED_LOCK_OPTION );

		return (bool) add_option( self::DELETED_LOCK_OPTION, (string) time(), '', false );
	}

	/**
	 * The paths a validation error names. Asking again would only be refused
	 * again, and the whole queue behind them would wait for ever. {@see self::is_held_path()}
	 * keeps these out, so this is what stops a future change on either side from
	 * ending every report this site makes.
	 *
	 * @param WP_Error           $error The cloud's refusal.
	 * @param array<int, string> $paths What the call sent.
	 * @return array<int, string>
	 */
	private static function refused_paths( WP_Error $error, array $paths ): array {
		$data   = $error->get_error_data();
		$errors = is_array( $data ) && self::HTTP_UNPROCESSABLE === ( $data['status'] ?? null ) ? ( $data['body']['errors'] ?? null ) : null;
		$named  = array();

		foreach ( array_keys( is_array( $errors ) ? $errors : array() ) as $field ) {
			if ( 1 === preg_match( '/^paths\.(\d+)$/', (string) $field, $matches ) && isset( $paths[ (int) $matches[1] ] ) ) {
				$named[] = $paths[ (int) $matches[1] ];
			}
		}

		return $named;
	}

	/**
	 * For a change of credential (disconnect, connect): drops the key and the
	 * switch, which were the old connection's, and keeps the deleted files still
	 * to report with their event (rule 8). The cloud keeps serving those copies
	 * until it is told, and a reconnect now resumes the same CDN
	 * ({@see self::adopt_after_connect()}), so a report dropped here would
	 * leave an image its owner deleted public. Reported under the next
	 * credential: a disconnected site holds them ({@see self::run_deleted()}).
	 * `plans/phase_105.md` `105.9p`.
	 */
	public static function forget_switch(): void {
		// The cloud keeps this site's sizes through its disconnection and a
		// reconnect resumes them, so a file deleted meanwhile is still noted.
		if ( null !== self::state() ) {
			update_option( self::NOTING_OPTION, true, false );
		}

		delete_option( self::OPTION );

		wp_clear_scheduled_hook( self::REFRESH_HOOK );
		wp_clear_scheduled_hook( self::ADOPT_HOOK );
		wp_clear_scheduled_hook( self::READ_ONCE_HOOK );
		delete_transient( self::DRIVE_READ_TRANSIENT );
		Brawnbase_Image_Cdn_Rewriter::forget_request();
	}

	/**
	 * Removes everything this site remembers, deletions to report included: for
	 * an uninstall, after which nothing could report them.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
		delete_option( self::NOTING_OPTION );
		delete_option( self::DELETED_OPTION );
		delete_option( self::DELETED_LOCK_OPTION );

		self::$deleted = array();

		wp_clear_scheduled_hook( self::REFRESH_HOOK );
		wp_clear_scheduled_hook( self::DELETED_HOOK );
		wp_clear_scheduled_hook( self::ADOPT_HOOK );
		Brawnbase_Image_Cdn_Rewriter::forget_request();
	}

	/**
	 * Keeps what the cloud said, once each field has been checked: nothing the
	 * cloud sends reaches a page unexamined. A value that cannot be used stores
	 * nothing, and the site stays as it was.
	 *
	 * The delivery address is https on a plain host name
	 * ({@see Brawnbase_Image_Cdn_Url::https_origin()}), since it reaches
	 * visitors' CSS, and a new host is taken only when a person turns the
	 * Image CDN on: a refresh that names another keeps the one held
	 * (`plans/phase_105.md` 1.6.1's L1).
	 *
	 * @param array<string, mixed> $cloud         The decoded response.
	 * @param bool                 $person_choice Whether a person's turn-on asked for it, which alone may take a new host.
	 * @return bool Whether it was stored.
	 */
	private static function store( array $cloud, bool $person_choice = false ): bool {
		$connection = Store::get();
		$delivery   = is_array( $cloud['delivery'] ?? null ) ? $cloud['delivery'] : array();
		$given_base = $delivery['base_url'] ?? null;
		$base_url   = is_string( $given_base ) ? Brawnbase_Image_Cdn_Url::https_origin( $given_base ) : null;
		$origin     = self::origin_of( $cloud );
		$widths     = self::widths_from( $delivery['widths'] ?? null );
		$site_id    = $connection['site_id'] ?? '';

		// The whole value is the origin: a path, query or fragment is refused.
		if ( ! wp_is_uuid( $site_id ) || null === $base_url || 0 !== strcasecmp( $base_url, (string) $given_base ) || '' === $origin || array() === $widths ) {
			return false;
		}

		$held_base = self::state()['base_url'] ?? null;

		if ( ! $person_choice && is_string( $held_base ) && $held_base !== $base_url ) {
			$base_url = $held_base;
		}

		$on    = true === ( $cloud['on'] ?? false );
		$given = $cloud['signing_key'] ?? null;
		$key   = null;

		if ( $on && is_string( $given ) && '' !== $given ) {
			$held = self::state()['signing_key'] ?? null;

			// Encryption is salted, so writing it again would rewrite the option
			// on every refresh for nothing; a key held in Crypto's pre-112.5f
			// format is written again once, in the current one.
			$key = is_string( $held ) && Crypto::is_current( $held ) && Crypto::decrypt( $held ) === $given ? $held : Crypto::encrypt( $given );

			if ( null === $key ) {
				return false;
			}
		}

		update_option(
			self::OPTION,
			array(
				'on'          => $on,
				'signing_key' => $key,
				'site_id'     => $site_id,
				'base_url'    => $base_url,
				'origin'      => $origin,
				'widths'      => $widths,
			),
			true
		);

		Brawnbase_Image_Cdn_Rewriter::forget_request();

		return true;
	}

	/**
	 * The host the cloud says this site is on.
	 *
	 * @param array<string, mixed> $cloud The decoded response.
	 */
	private static function origin_of( array $cloud ): string {
		$delivery = is_array( $cloud['delivery'] ?? null ) ? $cloud['delivery'] : array();
		$origin   = $delivery['origin'] ?? null;

		return is_string( $origin ) ? $origin : '';
	}

	/**
	 * Whether an origin is on this host.
	 *
	 * @param string $origin The origin.
	 * @param string $host   A lower-case host.
	 */
	public static function is_on_host( string $origin, string $host ): bool {
		$origin_host = wp_parse_url( $origin, PHP_URL_HOST );

		return is_string( $origin_host ) && strtolower( $origin_host ) === $host;
	}

	/**
	 * The grid, ascending: each width once, none wider than
	 * `MAX_GRID_WIDTH`, and the narrowest `MAX_GRID_WIDTHS` of them.
	 *
	 * @param mixed $widths What the cloud sent.
	 * @return array<int, int>
	 */
	private static function widths_from( $widths ): array {
		if ( ! is_array( $widths ) ) {
			return array();
		}

		$grid = array_values( array_unique( array_filter( $widths, static fn ( $width ): bool => is_int( $width ) && $width > 0 && $width <= self::MAX_GRID_WIDTH ) ) );

		sort( $grid );

		return array_slice( $grid, 0, self::MAX_GRID_WIDTHS );
	}

	/**
	 * A file's path beneath the uploads folder, if it is one the CDN could hold.
	 *
	 * @param string $file An absolute path.
	 */
	private static function path_beneath_uploads( string $file ): ?string {
		$uploads = self::uploads();
		$file    = wp_normalize_path( $file );

		if ( null === $uploads || ! str_starts_with( $file, $uploads['dir'] ) ) {
			return null;
		}

		$path = substr( $file, strlen( $uploads['dir'] ) );

		return self::is_held_path( $path ) ? $path : null;
	}

	/**
	 * The paths waiting to be reported.
	 *
	 * @return array<int, string>
	 */
	private static function deleted_queue(): array {
		$queue = Brawnbase_Fresh_Option::read( self::DELETED_OPTION );

		return is_array( $queue ) ? array_values( array_filter( $queue, 'is_string' ) ) : array();
	}

	/**
	 * Asks again within the hour: a switch-off the cloud has not heard about.
	 */
	private static function schedule_refresh_soon(): void {
		wp_clear_scheduled_hook( self::REFRESH_HOOK );
		self::schedule_refresh();
	}

	/**
	 * The refresh event, starting within the hour.
	 */
	private static function schedule_refresh(): void {
		wp_schedule_event( time() + HOUR_IN_SECONDS, self::RECURRENCE, self::REFRESH_HOOK );
	}
}
