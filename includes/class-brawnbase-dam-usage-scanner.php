<?php
/**
 * Reconciles which Brawnbase DAM assets a post's content references (Phase 4
 * session `4.10c` part 4).
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-dam-asset-url.php';
require_once __DIR__ . '/class-brawnbase-dam-delivery.php';
require_once __DIR__ . '/class-brawnbase-fresh-option.php';

/**
 * The plugin **reports** usage, and reads back only the ids of the assets its
 * own site was reported to use ({@see self::sweep()}), never another site's
 * (`4.10c`'s "Scope narrowed" human decision — see `Brawnbase_Dam_Picker`'s
 * own docblock for the cross-tenant-disclosure reasoning that drove it).
 * `wp.media` insert only ever puts a URL/attachment into
 * post content (`assets/js/dam-picker.js`'s own `brawnbaseInsertAsset()`
 * deliberately sets no numeric `id`), so nothing marks an asset "used" at
 * insert time. Scanning the saved content on every `save_post` is what
 * catches every OTHER way an asset ends up referenced too — a raw URL
 * pasted in, content restored from a template, an edit made in a completely
 * different editor session — not just the picker's own insert action.
 *
 * **Why this can't just be "found → record, not-found → nothing does
 * anything": `asset_usages` has no per-post granularity** (`UNIQUE(asset_id,
 * site_id)`, `docs/MODULAR_ARCHITECTURE.md`'s Table Ownership Map) — it
 * answers "is this asset used ANYWHERE on this site," not "in this post."
 * So removing a reference from Post A must NOT tell the cloud to drop the
 * usage record if Post B still has it. This class tracks, per post, which
 * asset ids it last saw (`self::META_KEY`, one non-unique `postmeta` row per
 * (post, asset) pair — a plain indexed `meta_key`/`meta_value` lookup, not a
 * serialized-array scan) and only asks the cloud to remove an id once NO
 * post on the site references it any more ({@see self::ids_used_elsewhere()}).
 *
 * **Local tracking state is confirmed only after the cloud confirms it, never
 * eagerly.** `/code-review high 216` (four independent finder agents) caught
 * a real bug in this class's first draft: it wrote the new tracked-id set to
 * `postmeta` synchronously in `save_post`, before the deferred WP-Cron
 * reconcile call had even been attempted. A failed/rejected reconcile then
 * had no way to ever resurface — the next save's diff was computed against a
 * baseline that had already (wrongly) assumed success. Fixed by splitting
 * "compute the diff" (here, synchronous) from "commit the diff locally"
 * ({@see self::confirm_synced()}, called only from
 * `Brawnbase_Plugin::run_dam_usage_reconcile()` on an actual
 * confirmed cloud success, with a bounded retry on failure — see that
 * method's own docblock).
 *
 * **Chunked, not sent as one all-or-nothing payload.** The cloud endpoint
 * caps `add`/`remove` at `medialibrary.max_asset_usage_ids_per_request`
 * (200 by default) and rejects an oversized array wholesale.
 * {@see self::MAX_IDS_PER_CHUNK} batches well under that so one large diff
 * (a big gallery, a bulk import) still reconciles in full via several
 * cron-scheduled calls instead of failing entirely.
 *
 * **Which URLs count is `Brawnbase_Dam_Asset_Url`'s one answer**, shared with
 * image delivery. An id it finds may name an asset's stripped copy rather than
 * the asset; `WpSiteReconcileAssetUsageController` maps it back.
 */
final class Brawnbase_Dam_Usage_Scanner {

	/**
	 * Non-unique postmeta key — `add_post_meta()`'s 4th argument is `false`
	 * everywhere this is written, so a post can carry many rows under this
	 * one key, one per asset id it currently references.
	 */
	private const META_KEY = '_brawnbase_dam_asset_id';

	/**
	 * Max asset ids per scheduled reconcile chunk — see this class's own
	 * top docblock. Deliberately well under the cloud's default 200-id cap
	 * (`config/medialibrary.php`'s `max_asset_usage_ids_per_request`) since
	 * this plugin has no live visibility into that value if a deployment
	 * overrides it downward; revisit if the cloud-side default is ever
	 * lowered below double this number.
	 */
	private const MAX_IDS_PER_CHUNK = 100;

	/**
	 * Marks a post whose asset references the cloud has not confirmed: set
	 * when a save queues a usage report, removed once a confirmation or a new
	 * diff finds nothing left to send. Deactivation unschedules the queued
	 * reports, as WordPress's cron chapter asks (*"An important place to
	 * remember to unschedule your tasks is upon plugin deactivation."*), so
	 * activation reads this to queue them again ({@see self::resync_pending()}):
	 * an addition lost there would let the Asset Library call an image unused
	 * while a post still shows it (`plans/phase_112.md` `112.7`). A save made
	 * while the site is disconnected marks the post too, so the resync a
	 * connection schedules sends it. Each mark is a fresh id
	 * (`wp_generate_uuid4()`), or a resync's pass id. A deleted post's
	 * removals, with no post left to hold a mark, wait in
	 * {@see self::PENDING_REMOVALS_OPTION}.
	 */
	public const PENDING_META_KEY = '_brawnbase_dam_usage_pending';

	/**
	 * Asset ids whose removal reports, from posts deleted for good, still wait
	 * for the cloud: with the post gone, no mark can stand for them, so an
	 * activation queues them again from here.
	 */
	public const PENDING_REMOVALS_OPTION = 'brawnbase_dam_usage_pending_removals';

	/**
	 * The arguments of the one event that reports those removals: no ids, since
	 * it sends whichever wait when it runs ({@see self::waiting_removals()}).
	 * WordPress finds a scheduled event only by its arguments, so a fixed set
	 * is found however the list has grown since, and a report waiting out a
	 * failure's delay is never sent early beside another. 1.5.0's events carry
	 * their ids instead and still send them, so an update sends those waiting
	 * out a delay once ahead of it.
	 */
	public const REMOVALS_REPORT = array( 0, array(), array() );

	/**
	 * The lock every change to {@see self::PENDING_REMOVALS_OPTION} and
	 * {@see self::SWEEP_OPTION} takes (`Brawnbase_Tick_Lock`): a deletion adds
	 * to the list while WP-Cron takes confirmed ids off it, and two
	 * read-then-write changes at once would drop what the other wrote
	 * ({@see self::change_option()}).
	 */
	public const PENDING_REMOVALS_LOCK = 'brawnbase_dam_usage_removals_lock';

	/**
	 * How long one holder may keep that lock before another change takes it
	 * over: a change holds it for milliseconds, so a holder seen holding it
	 * this long died, and is not waited on for a tick's TTL. A lock row dated
	 * the ticks' unfiltered default TTL or more from now, either way, is
	 * taken over at once ({@see Brawnbase_Tick_Lock::acquire_short()}).
	 */
	private const PENDING_REMOVALS_LOCK_SECONDS = 5;

	/**
	 * The cloud site the resync last had every tracked post report to
	 * ({@see self::resync_pending()}). A connection can land on another: a
	 * site deleted in Brawnbase and added again gets a new site record, whose
	 * usage starts empty. A reconnection to the same record, which the cloud
	 * reuses for the same address, keeps it.
	 */
	public const TRACKED_SITE_OPTION = 'brawnbase_dam_usage_site';

	/**
	 * The cloud site a post's tracking rows ({@see self::META_KEY}) were
	 * confirmed for, set by the first add that site confirms for the post
	 * ({@see self::confirm_synced()}). Rows another site confirmed, or rows
	 * kept from before the plugin recorded a site, are reported again to the
	 * connection's site ({@see self::diff()}), and until then still count as
	 * uses, so no removal goes out while a post may still show the image.
	 */
	public const SITE_META_KEY = '_brawnbase_dam_usage_site';

	/**
	 * The ids a post still shows whose rows another cloud site confirmed, and
	 * the post's site ({@see self::SITE_META_KEY}) has not yet: the first
	 * add the new site confirms covers one chunk of the post's ids, so the
	 * rest keep their rows, which count as uses meanwhile, and are still
	 * reported to it ({@see self::diff()}) until their own chunks confirm.
	 */
	public const UNCONFIRMED_META_KEY = '_brawnbase_dam_usage_unconfirmed';

	/** Posts one resync event diffs before it schedules the next. */
	private const RESYNC_BATCH = 100;

	/**
	 * Where the sweep {@see self::start_sweep()} began has got to: its id
	 * (`id`), how many posts it has read (`posts`) and the last one's id
	 * (`last`), then the last id read of the cloud's list (`reported`) and,
	 * when the cloud refused it, when to ask again (`after`). `posts_only` ends
	 * it once the posts are read. Absent when none is under way.
	 */
	public const SWEEP_OPTION = 'brawnbase_dam_usage_sweep';

	/**
	 * Every post type and status a resync has seen registered
	 * ({@see self::has_new_kinds()}).
	 */
	public const KINDS_OPTION = 'brawnbase_dam_usage_kinds';

	/**
	 * Diffs this post's current asset references against what it was last
	 * CONFIRMED (cloud-acknowledged) to reference, and schedules chunked
	 * cloud reconciliation calls for whatever changed. Adds no tracked ids
	 * itself — {@see self::confirm_synced()} is their only writer, and only
	 * ever runs after a chunk's cloud call actually succeeds; it drops only a
	 * row another post's row still covers ({@see self::diff()}), and marks the
	 * post as waiting ({@see self::PENDING_META_KEY}).
	 *
	 * @param int     $post_id The post being saved.
	 * @param WP_Post $post    The post object.
	 */
	public static function handle_save_post( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$current = self::asset_ids_in( $post );

		// Disconnected, nothing is sent, but a post whose assets changed is
		// marked, so the resync a connection schedules sends it.
		$connection = Store::get();

		if ( null === $connection ) {
			self::queue_reconcile( $post_id, $current, self::tracked_site(), '', false );

			return;
		}

		// So a post's images are ready when it is first read, not on the
		// second visit.
		Brawnbase_Dam_Delivery::enqueue( $current );

		self::queue_reconcile( $post_id, $current, $connection['site_id'] );
	}

	/**
	 * After an activation, diffs again the posts marked as waiting for a
	 * report ({@see self::PENDING_META_KEY}), a page at a time from WP-Cron:
	 * at most {@see self::RESYNC_BATCH} marked posts per event, read through
	 * `get_posts()`, each diffed as a save diffs it. A post this pass has
	 * diffed and still waits keeps its mark as `$pass`, so the next page,
	 * which reads only marks other than `$pass`, takes the posts after it.
	 *
	 * Every registered post type and status is read, since `save_post` marks
	 * them all, but attachments ({@see self::reported_post_types()}); a post
	 * whose type is no longer registered keeps its mark
	 * until a later pass reads it. The last page also queues again the
	 * removals of posts deleted for good ({@see self::PENDING_REMOVALS_OPTION}).
	 * Scheduled after an activation and after a connection
	 * ({@see Brawnbase_Plugin::schedule_dam_usage_resync()}), so a pass run
	 * while the site was disconnected, which sends nothing, is run again, and
	 * what a disconnected site's saves and deletions kept is sent.
	 *
	 * Connected to another cloud site than {@see self::TRACKED_SITE_OPTION}
	 * names, or with none recorded (rows kept from a version that recorded
	 * none may be another site's), it first marks, a page at a time, every
	 * tracked post whose rows that site has not confirmed
	 * ({@see self::SITE_META_KEY}), so the pages after it report each one's
	 * assets to the new site (the cloud takes an add it already holds as a
	 * no-op), and records the site only once every page is marked, so a pass
	 * cut short by a deactivation carries on. The rows stay: until the new
	 * site confirms a post's assets they still count as uses, so a removal
	 * waiting meanwhile is not sent for an image a post still shows, and a
	 * removal the old site's posts left is checked against them as any other
	 * (the cloud's removal of an image a site never used changes nothing). A
	 * post whose type is no longer registered is not read here; its rows
	 * keep counting, and it reports its assets when it is next saved.
	 *
	 * @param string $pass This pass's id, never a save's mark (a fresh UUID).
	 */
	public static function resync_pending( string $pass ): void {
		$connection = Store::get();

		if ( null === $connection ) {
			return;
		}

		$tracked_for = get_option( self::TRACKED_SITE_OPTION, '' );
		$tracked_for = is_string( $tracked_for ) ? $tracked_for : '';

		if ( $tracked_for !== $connection['site_id'] ) {
			if ( self::mark_a_page_for( $connection['site_id'] ) ) {
				wp_schedule_single_event( time(), Brawnbase_Plugin::DAM_USAGE_RESYNC_HOOK, array( $pass ) );

				return;
			}

			update_option( self::TRACKED_SITE_OPTION, $connection['site_id'], false );
		}

		$post_ids = self::marked_posts( $pass, self::RESYNC_BATCH );

		foreach ( $post_ids as $post_id ) {
			$post = get_post( (int) $post_id );

			if ( $post instanceof WP_Post ) {
				$current = self::asset_ids_in( $post );

				// As a save does: a post saved while disconnected has its
				// images readied once the site is connected.
				Brawnbase_Dam_Delivery::enqueue( $current );

				self::queue_reconcile( $post->ID, $current, $connection['site_id'], $pass );
				self::release_memory( $post->ID );
			}
		}

		if ( self::RESYNC_BATCH === count( $post_ids ) ) {
			wp_schedule_single_event( time(), Brawnbase_Plugin::DAM_USAGE_RESYNC_HOOK, array( $pass ) );

			return;
		}

		// The last page: the removals deleted posts still wait on, less any
		// id a post has started tracking since.
		$removals = self::pending_removals();

		if ( array() !== $removals ) {
			$used = self::ids_used_elsewhere( $removals, 0 );
			self::forget_pending_removals( $used );

			if ( array() !== array_diff( $removals, $used ) ) {
				self::schedule_removals();
			}
		}

		if ( self::has_new_kinds() ) {
			self::start_sweep( true );
		}

		self::sweep( $pass, $connection['site_id'] );
	}

	/**
	 * Up to `$limit` posts marked as waiting for a report, lowest id first,
	 * less those marked `$except`.
	 *
	 * @param string $except The mark to leave out, or '' for none.
	 * @param int    $limit  The most posts to return.
	 * @return array<int, int>
	 */
	private static function marked_posts( string $except, int $limit ): array {
		return get_posts(
			array(
				'post_type'      => self::reported_post_types(),
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => $limit,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- this plugin's own marker key, run from WP-Cron, a page at a time.
					array(
						'key'     => self::PENDING_META_KEY,
						'value'   => $except,
						'compare' => '!=',
					),
				),
			)
		);
	}

	/**
	 * Has the next resync read every post again: an edit made while the plugin
	 * was off ran none of this class's hooks, and an uninstall took the rows
	 * that say what was reported (`plans/phase_112.md` `112.7g`).
	 *
	 * @param bool $posts_only Whether to leave the cloud's list unread, unless a sweep under way has still to read it.
	 */
	public static function start_sweep( bool $posts_only = false ): void {
		self::change_option(
			self::SWEEP_OPTION,
			static fn ( $now ): array => array_merge(
				array(
					'id'    => wp_generate_uuid4(),
					'posts' => 0,
				),
				$posts_only && ( array() === $now || ! empty( $now['posts_only'] ) ) ? array( 'posts_only' => true ) : array()
			)
		);
	}

	/**
	 * After a full-site restore, starts a sweep that has every post report its
	 * images again. The restored rows say what the cloud held when the backup
	 * was taken, and it may have dropped an image since that a restored post
	 * shows, so none counts as confirmed ({@see self::SITE_META_KEY}); each
	 * still counts as a use meanwhile.
	 */
	public static function after_restore(): void {
		delete_post_meta_by_key( self::SITE_META_KEY );
		Brawnbase_Plugin::schedule_dam_usage_resync();
	}

	/**
	 * Whether a post type or status is registered that no resync had seen: a
	 * sweep run while the plugin or theme that registers it was off could not
	 * read its posts, and reported the images only they show as unused. Each
	 * counts once, so one that comes and goes starts no sweep after its first.
	 *
	 * That sweep reads the posts only. Reading the cloud's list reports images
	 * gone, and a staging copy of the site, which holds its connection, sees a
	 * new type each time a plugin is tried there: it would report gone every
	 * image the live site has come to show since the copy was made.
	 */
	private static function has_new_kinds(): bool {
		$seen = get_option( self::KINDS_OPTION );
		$new  = array_diff( array_merge( self::reported_post_types(), array_values( get_post_stati() ) ), is_array( $seen ) ? $seen : array() );

		if ( array() === $new ) {
			return false;
		}

		update_option( self::KINDS_OPTION, array_merge( is_array( $seen ) ? $seen : array(), array_values( $new ) ), false );

		return is_array( $seen );
	}

	/**
	 * One step of the sweep {@see self::start_sweep()} began, once no marked
	 * post is left for this pass to read. First every post is diffed as a save
	 * diffs it, a page at a time. Then, once no post waits for a report, the
	 * cloud's own list of what this site uses is read a page at a time, and the
	 * ids no post tracks are reported gone as a deleted post's are: an image
	 * removed before a reinstall, or shown only by a post deleted while the
	 * plugin was off.
	 *
	 * The list waits for the posts because a post whose report is still to be
	 * confirmed has no row yet, and the image it shows would read as unused. A
	 * step that fails or is lost is taken again by the archive tick
	 * ({@see Brawnbase_Archive_Cron::run()}).
	 *
	 * @param string $pass The resync's pass id.
	 * @param string $site The connection's cloud site.
	 */
	private static function sweep( string $pass, string $site ): void {
		require_once __DIR__ . '/class-brawnbase-restore-run-state.php';

		$state = get_option( self::SWEEP_OPTION );

		// A full-site restore is changing what the posts show, and starts a
		// sweep of its own once it ends ({@see self::after_restore()}).
		if ( ! is_array( $state ) || null !== Brawnbase_Restore_Run_State::get() || (int) ( $state['after'] ?? 0 ) > time() ) {
			return;
		}

		if ( is_int( $state['posts'] ?? null ) ) {
			$next = self::sweep_page( $state['posts'], (int) ( $state['last'] ?? 0 ), $pass, $site );

			if ( ! empty( $state['posts_only'] ) ) {
				self::move_sweep( $state, null === $next ? array() : $next + array( 'posts_only' => true ), null === $next ? null : $pass );

				return;
			}

			self::move_sweep( $state, $next ?? array( 'reported' => '' ), $pass );

			return;
		}

		if ( ! is_string( $state['reported'] ?? null ) || array() !== self::marked_posts( '', 1 ) ) {
			return;
		}

		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';
		$answer = Brawnbase_Dam_Cloud_Client::reported_usage( $state['reported'] );

		if ( ! is_wp_error( $answer ) && ! is_array( $answer['assets'] ?? null ) ) {
			$answer = new WP_Error( 'brawnbase_usage_unreadable', 'the list of reported images could not be read' );
		}

		if ( is_wp_error( $answer ) ) {
			Brawnbase_Plugin::log_dam_usage_failure( $answer );
			self::move_sweep(
				$state,
				array(
					'reported' => $state['reported'],
					'after'    => time() + Brawnbase_Plugin::dam_usage_retry_delay( $answer ),
				)
			);

			return;
		}

		self::queue_removals( array_values( array_filter( $answer['assets'], 'wp_is_uuid' ) ) );

		$next = $answer['next'] ?? null;

		// Only ever forwards, so no answer can keep the sweep going round.
		$more = wp_is_uuid( $next ) && strcmp( $next, $state['reported'] ) > 0;

		self::move_sweep( $state, $more ? array( 'reported' => $next ) : array(), $more ? $pass : null );
	}

	/**
	 * Takes the sweep on from `$from`, unless it is no longer there: an
	 * activation or a connection has started it again since, or another request
	 * took this step first.
	 *
	 * @param array<string, mixed> $from The state this step read.
	 * @param array<string, mixed> $to   The state it moves to, or an empty array once the sweep is done.
	 * @param string|null          $pass The resync's pass id, to schedule the next step, or null for none.
	 */
	private static function move_sweep( array $from, array $to, ?string $pass = null ): void {
		$moved = false;

		self::change_option(
			self::SWEEP_OPTION,
			static function ( $now ) use ( $from, $to, &$moved ) {
				if ( $now !== $from ) {
					return $now;
				}

				$moved = true;

				return array() === $to ? array() : array_merge( array( 'id' => $from['id'] ?? '' ), $to );
			}
		);

		if ( $moved && null !== $pass ) {
			wp_schedule_single_event( time(), Brawnbase_Plugin::DAM_USAGE_RESYNC_HOOK, array( $pass ) );
		}
	}

	/**
	 * Diffs the sweep's next {@see self::RESYNC_BATCH} posts, lowest id first.
	 *
	 * A revision is no use of an image: `save_post` skips it, and a mark
	 * written to it would land on its post. The page starts at the last post
	 * already read: if a later one stands there, posts deleted since have moved
	 * the rest up, and the sweep steps back a page so none is missed.
	 *
	 * @param int    $read How many posts the sweep has read.
	 * @param int    $last The last one's id.
	 * @param string $pass The resync's pass id.
	 * @param string $site The connection's cloud site.
	 * @return array{posts: int, last: int}|null Where it has got to, or null once every post is read.
	 */
	private static function sweep_page( int $read, int $last, string $pass, string $site ): ?array {
		$overlap  = min( 1, $read );
		$post_ids = get_posts(
			array(
				'post_type'      => array_values( array_diff( self::reported_post_types(), array( 'revision' ) ) ),
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => self::RESYNC_BATCH + $overlap,
				'offset'         => $read - $overlap,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		if ( 1 === $overlap && ( array() === $post_ids || (int) array_shift( $post_ids ) > $last ) ) {
			return array(
				'posts' => max( 0, $read - self::RESYNC_BATCH ),
				'last'  => $last,
			);
		}

		foreach ( $post_ids as $post_id ) {
			$post = get_post( (int) $post_id );

			if ( $post instanceof WP_Post ) {
				self::queue_reconcile( $post->ID, self::asset_ids_in( $post ), $site, $pass );
				self::release_memory( $post->ID );
			}
		}

		return self::RESYNC_BATCH !== count( $post_ids ) ? null : array(
			'posts' => $read + self::RESYNC_BATCH,
			'last'  => (int) end( $post_ids ),
		);
	}

	/**
	 * Lets go of a post a page of posts has read: WordPress keeps each one, and
	 * all its meta, for the rest of the request, and a hundred page-builder
	 * layouts of a megabyte or more pass a host's memory limit, at the same
	 * post every time.
	 *
	 * @param int $post_id The post.
	 */
	private static function release_memory( int $post_id ): void {
		wp_cache_delete( $post_id, 'posts' );
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * The post types whose saves report their library images: every registered
	 * one but `attachment`. Core fires no `save_post` for an attachment, and
	 * the Asset Library's importer keeps its own pointer on each attachment it
	 * copies under {@see self::META_KEY}, so a resync reading attachments would
	 * take that pointer for a use the attachment no longer shows, report the
	 * asset unused and delete the pointer the importer dedupes by
	 * (`/code-review high`, `112.7`'s seventeenth pass).
	 *
	 * @return array<int, string>
	 */
	private static function reported_post_types(): array {
		return array_values( array_diff( get_post_types(), array( 'attachment' ) ) );
	}

	/**
	 * Marks as waiting up to {@see self::RESYNC_BATCH} tracked posts whose rows
	 * this cloud site has not confirmed and that carry no mark yet, so the
	 * resync diffs each against nothing this site confirmed and reports all
	 * its assets. A marked post leaves the query, so the next page takes the
	 * posts after it.
	 *
	 * @param string $site_id The connection's cloud site.
	 * @return bool Whether the page was full, so more may follow.
	 */
	private static function mark_a_page_for( string $site_id ): bool {
		$post_ids = get_posts(
			array(
				'post_type'      => self::reported_post_types(),
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => self::RESYNC_BATCH,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- this plugin's own keys, run from WP-Cron once after a connection to another cloud site, a page at a time.
					'relation' => 'AND',
					array(
						'key'     => self::META_KEY,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => self::PENDING_META_KEY,
						'compare' => 'NOT EXISTS',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => self::SITE_META_KEY,
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => self::SITE_META_KEY,
							'value'   => $site_id,
							'compare' => '!=',
						),
					),
				),
			)
		);

		foreach ( $post_ids as $post_id ) {
			update_post_meta( (int) $post_id, self::PENDING_META_KEY, wp_generate_uuid4() );
		}

		return self::RESYNC_BATCH === count( $post_ids );
	}

	/**
	 * Schedules the reports this post's diff needs, and marks or unmarks it
	 * as waiting for them ({@see self::PENDING_META_KEY}).
	 *
	 * Each mark is its own value, and a post is unmarked only if it still
	 * holds the one read before the diff: a save in another request that
	 * marked it since, with a report of its own, keeps its mark.
	 *
	 * @param int                $post_id The post.
	 * @param array<int, string> $current The asset ids its content references now.
	 * @param string             $site    The cloud site it reports to: the connection's, or while disconnected {@see self::tracked_site()}.
	 * @param string             $mark    The mark it keeps while it waits: a resync's pass id, else a new one.
	 * @param bool               $send    Whether to schedule the reports; false marks the post only (a disconnected site).
	 */
	private static function queue_reconcile( int $post_id, array $current, string $site, string $mark = '', bool $send = true ): void {
		$seen                    = (string) get_post_meta( $post_id, self::PENDING_META_KEY, true );
		list( $added, $removed ) = self::diff( $post_id, $current, $site );

		if ( array() === $added && array() === $removed ) {
			if ( '' !== $seen ) {
				delete_post_meta( $post_id, self::PENDING_META_KEY, $seen );
			}

			return;
		}

		update_post_meta( $post_id, self::PENDING_META_KEY, '' === $mark ? wp_generate_uuid4() : $mark );

		if ( $send ) {
			self::schedule_reconcile( $post_id, $added, $removed );
		}
	}

	/**
	 * What the cloud must still be told about this post: the ids it references
	 * that it was never confirmed to, and those it was confirmed to that no
	 * post on the site references any more.
	 *
	 * Its rows count as confirmed only if the cloud site it reports to now
	 * confirmed them ({@see self::SITE_META_KEY}, less the ids that site has
	 * still to confirm, {@see self::UNCONFIRMED_META_KEY}), so after a move to
	 * another site every id it shows is added again; a row that site never
	 * confirmed and the post no longer shows is still reported gone, which
	 * changes nothing on a site that never had it.
	 *
	 * An id the post dropped that another post still tracks needs no report,
	 * since the site still uses it, so this post's row for it goes now. Kept,
	 * that row would count as a use when the last post showing the asset drops
	 * it, and the cloud would never hear that it went.
	 *
	 * @param int                $post_id The post.
	 * @param array<int, string> $current The asset ids its content references now.
	 * @param string             $site    The cloud site it reports to.
	 * @return array{0: array<int, string>, 1: array<int, string>} The ids to add, then those to remove.
	 */
	private static function diff( int $post_id, array $current, string $site ): array {
		$previous           = self::tracked_ids( $post_id );
		$confirmed          = (string) get_post_meta( $post_id, self::SITE_META_KEY, true ) === $site ? array_values( array_diff( $previous, self::unconfirmed_ids( $post_id ) ) ) : array();
		$added              = array_values( array_diff( $current, $confirmed ) );
		$removed_candidates = array_values( array_diff( $previous, $current ) );
		$used_elsewhere     = self::ids_used_elsewhere( $removed_candidates, $post_id );

		foreach ( $used_elsewhere as $asset_id ) {
			delete_post_meta( $post_id, self::META_KEY, $asset_id );
		}

		return array( $added, array_values( array_diff( $removed_candidates, $used_elsewhere ) ) );
	}

	/**
	 * Captures the post's tracked asset ids BEFORE `wp_delete_post()` wipes
	 * its `postmeta` rows — `deleted_post` (below) fires too late to read
	 * them itself. Stored on a static property scoped to this one request:
	 * `before_delete_post` and `deleted_post` fire back-to-back within the
	 * same `wp_delete_post()` call, never across separate requests.
	 *
	 * @var array<int, array<int, string>>
	 */
	private static array $pending_deletion_ids = array();

	/**
	 * Snapshots the post's currently-tracked asset ids ahead of deletion.
	 *
	 * @param int $post_id The post about to be permanently deleted.
	 */
	public static function handle_before_delete_post( int $post_id ): void {
		self::$pending_deletion_ids[ $post_id ] = self::tracked_ids( $post_id );
	}

	/**
	 * Fires after `wp_delete_post()` has already removed the post's own
	 * `postmeta` rows (core's own cleanup, not this class's) — so
	 * {@see self::ids_used_elsewhere()}'s query naturally excludes them
	 * without needing an explicit `post_id !=` exclusion, unlike the
	 * save-path reconciliation above. Scheduled with a `$post_id` of `0`
	 * (matches no real post) since there is no post left for
	 * `confirm_synced()` to write tracking rows onto.
	 *
	 * @param int $post_id The post that was just permanently deleted.
	 */
	public static function handle_deleted_post( int $post_id ): void {
		$ids = self::$pending_deletion_ids[ $post_id ] ?? array();
		unset( self::$pending_deletion_ids[ $post_id ] );

		self::queue_removals( $ids );
	}

	/**
	 * Reports these ids gone, from a post deleted for good: those no other post
	 * tracks are kept in {@see self::PENDING_REMOVALS_OPTION} until the cloud
	 * confirms them, and scheduled while the site is connected (else the
	 * resync a connection schedules sends them).
	 *
	 * @param array<int, string> $ids The ids the post was reported to use.
	 */
	private static function queue_removals( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}

		$removed = array_values( array_diff( $ids, self::ids_used_elsewhere( $ids, 0 ) ) );

		if ( array() === $removed ) {
			return;
		}

		self::change_pending_removals( static fn ( array $pending ): array => array_values( array_unique( array_merge( $pending, $removed ) ) ) );

		if ( null !== Store::get() ) {
			self::schedule_removals();
		}
	}

	/**
	 * Schedules {@see self::REMOVALS_REPORT}, unless it is scheduled already.
	 */
	public static function schedule_removals(): void {
		if ( false === wp_next_scheduled( Brawnbase_Plugin::DAM_USAGE_RECONCILE_HOOK, self::REMOVALS_REPORT ) ) {
			wp_schedule_single_event( time(), Brawnbase_Plugin::DAM_USAGE_RECONCILE_HOOK, self::REMOVALS_REPORT );
		}
	}

	/**
	 * The removals the next {@see self::REMOVALS_REPORT} sends: as many of
	 * those waiting as one report holds.
	 *
	 * @return array<int, string>
	 */
	public static function waiting_removals(): array {
		return array_slice( self::pending_removals(), 0, self::MAX_IDS_PER_CHUNK );
	}

	/**
	 * The asset ids {@see self::PENDING_REMOVALS_OPTION} holds. Anything else
	 * a tracking row held is left out: the cloud refuses a whole report over
	 * one value that is no id, and every removal behind it would wait for good.
	 *
	 * @return array<int, string>
	 */
	private static function pending_removals(): array {
		$ids = get_option( self::PENDING_REMOVALS_OPTION, array() );

		return is_array( $ids ) ? array_values( array_filter( $ids, 'wp_is_uuid' ) ) : array();
	}

	/**
	 * Drops these ids from {@see self::PENDING_REMOVALS_OPTION}, and the option
	 * once it is empty.
	 *
	 * @param array<int, string> $asset_ids The ids no longer waiting.
	 */
	private static function forget_pending_removals( array $asset_ids ): void {
		if ( array() === $asset_ids ) {
			return;
		}

		self::change_pending_removals( static fn ( array $pending ): array => array_values( array_diff( $pending, $asset_ids ) ) );
	}

	/**
	 * Changes {@see self::PENDING_REMOVALS_OPTION} under its lock.
	 *
	 * @param callable $change The list after the change, given the list before it.
	 * @phpstan-param callable(array<int, string>): array<int, string> $change
	 */
	private static function change_pending_removals( callable $change ): void {
		self::change_option( self::PENDING_REMOVALS_OPTION, static fn (): array => $change( self::pending_removals() ) );
	}

	/**
	 * Changes an option under {@see self::PENDING_REMOVALS_LOCK}, reading it
	 * past the object cache so a change another request made since is kept.
	 *
	 * A holder seen holding the lock for
	 * {@see self::PENDING_REMOVALS_LOCK_SECONDS} is taken over, and one whose
	 * row is dated the ticks' unfiltered default TTL or more from now at
	 * once, so one a dead request left, whatever the date in its row, holds
	 * up a single change by at most that long, which then holds it. Skipping
	 * the change would lose a removal a disconnected site has nowhere else
	 * to keep, so only after twice that, under changes taking the lock
	 * without a break, is the change made without it.
	 *
	 * @param string   $option The option.
	 * @param callable $change Its value after the change, given its value before; an empty array deletes it.
	 * @phpstan-param callable(mixed): mixed $change
	 */
	private static function change_option( string $option, callable $change ): void {
		require_once __DIR__ . '/class-brawnbase-tick-lock.php';

		$token = Brawnbase_Tick_Lock::acquire_short( self::PENDING_REMOVALS_LOCK, self::PENDING_REMOVALS_LOCK_SECONDS, 2 * self::PENDING_REMOVALS_LOCK_SECONDS );

		try {
			Brawnbase_Fresh_Option::forget_cached( $option );

			$before = get_option( $option, array() );
			$after  = $change( $before );

			if ( $after === $before ) {
				return;
			}

			if ( array() === $after ) {
				delete_option( $option );
			} else {
				update_option( $option, $after, false );
			}
		} finally {
			if ( null !== $token ) {
				Brawnbase_Tick_Lock::release( self::PENDING_REMOVALS_LOCK, $token );
			}
		}
	}

	/**
	 * Commits the confirmed-synced subset of a reconcile chunk to local
	 * tracking state — the ONLY writer of `self::META_KEY` postmeta (beside
	 * {@see self::diff()} dropping a row another post's covers, and
	 * the first add a new cloud site confirms dropping rows another one
	 * confirmed for ids the post no longer shows), and
	 * only ever called by
	 * `Brawnbase_Plugin::run_dam_usage_reconcile()` after the cloud
	 * has actually acknowledged this exact chunk. `$post_id = 0` (the
	 * post-deletion path — see {@see self::handle_deleted_post()}) only
	 * drops the ids from {@see self::PENDING_REMOVALS_OPTION}: there is no
	 * post left to track state for. A post deleted for good after its chunk
	 * was queued gets no rows either; its chunk's additions are reported gone
	 * ({@see self::queue_removals()}).
	 *
	 * Per-id, not whole-post-snapshot: deletes any existing row for
	 * `$asset_id` on this post before re-adding it, so confirming the same
	 * id twice (e.g. a retried chunk) never produces duplicate rows.
	 *
	 * @param int                $post_id The post this chunk applies to (0 for none — the post-deletion path).
	 * @param array<int, string> $add     Asset ids this chunk confirmed as newly referenced.
	 * @param array<int, string> $remove  Asset ids this chunk confirmed as no longer referenced anywhere on the site.
	 */
	public static function confirm_synced( int $post_id, array $add, array $remove ): void {
		if ( 0 === $post_id ) {
			self::forget_pending_removals( $remove );

			return;
		}

		// Read as the database holds it now, not as this request cached it
		// before the cloud's answer: a save during that wait otherwise goes
		// unseen by the diff below, which then reports nothing and unmarks the
		// post (`plans/phase_112.md` `112.8`'s live run, rapid saves).
		self::release_memory( $post_id );

		// Deleted for good while this chunk waited: no row is written onto a
		// post that is gone, where it would count as a use for good, and what
		// the chunk has just reported used is reported gone.
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			self::queue_removals( $add );

			return;
		}

		// The first add this cloud site confirms for the post: rows another
		// site confirmed for ids the post no longer shows go, and those it
		// still shows stay, counting as uses, until the new site confirms
		// them too; the diff below reports them to it meanwhile. A list an
		// earlier site left is replaced, never kept: it is read only once the
		// post is known to report to this site, which the first add records
		// after deleting that list, so a confirmation beside it never writes
		// the old list back; a confirmation with no add, for a post that
		// reports to another site still, leaves the list to that first add
		// (`/code-review high`, `112.7`'s tenth and eleventh passes). Two
		// confirmations for one post at once can each write the list without
		// the other's ids taken out: those ids are reported again, which the
		// cloud's add takes as a no-op for a pair it holds, and never
		// under-reported.
		$connection = Store::get();
		$site       = null !== $connection ? (string) $connection['site_id'] : self::tracked_site();
		$shown      = self::asset_ids_in( $post );

		$reports_here = (string) get_post_meta( $post_id, self::SITE_META_KEY, true ) === $site;

		if ( $reports_here ) {
			$waiting = self::unconfirmed_ids( $post_id );
		} elseif ( array() === $add ) {
			$waiting = array();
		} else {
			$tracked = self::tracked_ids( $post_id );

			foreach ( array_diff( $tracked, $shown ) as $asset_id ) {
				delete_post_meta( $post_id, self::META_KEY, $asset_id );
			}

			$waiting = array_values( array_intersect( $tracked, $shown ) );
			delete_post_meta( $post_id, self::UNCONFIRMED_META_KEY );
			update_post_meta( $post_id, self::SITE_META_KEY, $site );
		}

		foreach ( $add as $asset_id ) {
			delete_post_meta( $post_id, self::META_KEY, $asset_id );
			add_post_meta( $post_id, self::META_KEY, $asset_id, false );
		}

		foreach ( $remove as $asset_id ) {
			delete_post_meta( $post_id, self::META_KEY, $asset_id );
		}

		if ( array() !== $waiting ) {
			$still = array_values( array_diff( $waiting, $add, $remove ) );

			if ( array() === $still ) {
				delete_post_meta( $post_id, self::UNCONFIRMED_META_KEY );
			} else {
				update_post_meta( $post_id, self::UNCONFIRMED_META_KEY, $still );
			}
		}

		// What the cloud has still to hear about this post, another chunk that
		// waits or an edit made after this one was queued, is queued again
		// (an identical event already waiting is not added twice); with nothing
		// left, the post is unmarked. A site disconnected meanwhile only marks
		// it, for the resync a connection schedules (`112.7`'s seventeenth
		// pass), as a disconnected save does.
		self::queue_reconcile( $post_id, $shown, $site, '', null !== $connection );
	}

	/**
	 * Which of these ids may be reported as gone. One image can live on a site
	 * under two ids, its own and its stripped copy's, depending on when it was
	 * inserted, and `asset_usages` holds one row for both, so removing the last
	 * reference to one id must not clear an image a page still shows under the
	 * other. Asked of the cloud here, in WP-Cron, because only it knows which
	 * ids are one image; `self::ids_used_elsewhere()` then checks the site.
	 *
	 * The id itself is checked too, since the removal was queued: another
	 * post whose add was confirmed meanwhile tracks it, or this post shows it
	 * again, and either keeps it in use.
	 *
	 * @param int                $post_id The post this chunk came from, or 0.
	 * @param array<int, string> $remove  Ids no longer referenced under that id.
	 * @return array<int, string>|WP_Error The ids safe to report.
	 */
	public static function reportable_removals( int $post_id, array $remove ) {
		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$answer = Brawnbase_Dam_Cloud_Client::asset_delivery( $remove );

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		$assets = is_array( $answer['assets'] ?? null ) ? $answer['assets'] : array();
		// After the delivery read, so fresh, as in self::confirm_synced().
		if ( 0 !== $post_id ) {
			self::release_memory( $post_id );
		}

		$post  = 0 === $post_id ? null : get_post( $post_id );
		$shown = $post instanceof WP_Post ? self::asset_ids_in( $post ) : array();

		$siblings = array();

		foreach ( $remove as $id ) {
			$entry           = $assets[ $id ] ?? null;
			$ids             = is_array( $entry ) && is_array( $entry['ids'] ?? null ) ? array_filter( $entry['ids'], 'is_string' ) : array();
			$siblings[ $id ] = array_values( array_diff( array_map( 'strtolower', $ids ), $remove ) );
		}

		$elsewhere = self::ids_used_elsewhere( array_values( array_unique( array_merge( $remove, ...array_values( $siblings ) ) ) ), $post_id );
		$in_use    = array_merge( $shown, $elsewhere );

		return array_values(
			array_filter(
				$remove,
				static fn ( string $id ): bool => ! in_array( $id, $in_use, true ) && array() === array_intersect( $siblings[ $id ], $in_use )
			)
		);
	}

	/**
	 * Builder layouts kept in post meta rather than `post_content`, as
	 * `Brawnbase_Page_Builder_Reader` names them. Divi keeps its layout in
	 * `post_content` as shortcodes, so it needs none.
	 */
	private const BUILDER_LAYOUT_META_KEYS = array( '_elementor_data' );

	/**
	 * Every Brawnbase asset id a post references: in its content, its
	 * excerpt, and a builder layout kept in post meta.
	 *
	 * The excerpt is a second editor on some post types: WooCommerce's
	 * product short description is `post_excerpt`, edited in a full editor
	 * with "Add Media" (`plans/phase_87.md` `87.2k`, WooCommerce 11.2.1), so
	 * an asset picked there is stored nowhere else.
	 *
	 * Measured on Elementor 4.3.5 (`plans/phase_87.md` `87.2b`): the layout is
	 * JSON with escaped slashes (`https:\/\/…`), which the URL pattern cannot
	 * match, and the copy Elementor writes to `post_content` leaves out
	 * whatever it does not render as markup, such as a container's
	 * background image. Elementor writes the layout before it updates the
	 * post (`Document::save_elements()`), so `save_post` already sees it.
	 *
	 * @param WP_Post $post The post.
	 * @return array<int, string>
	 */
	public static function asset_ids_in( WP_Post $post ): array {
		$scanned = array( $post->post_content, $post->post_excerpt );

		foreach ( self::BUILDER_LAYOUT_META_KEYS as $key ) {
			$layout = get_post_meta( $post->ID, $key, true );

			if ( is_string( $layout ) && '' !== $layout ) {
				$scanned[] = str_replace( '\\/', '/', $layout );
			}
		}

		return Brawnbase_Dam_Asset_Url::ids_in( implode( "\n", $scanned ) );
	}

	/**
	 * The cloud site the resync last had every tracked post report to
	 * ({@see self::TRACKED_SITE_OPTION}), or '' before the first: where a
	 * disconnected site's diff marks against.
	 */
	private static function tracked_site(): string {
		$site = get_option( self::TRACKED_SITE_OPTION, '' );

		return is_string( $site ) ? $site : '';
	}

	/**
	 * The ids this post still shows that its cloud site has yet to confirm
	 * ({@see self::UNCONFIRMED_META_KEY}).
	 *
	 * @param int $post_id The post.
	 * @return array<int, string>
	 */
	private static function unconfirmed_ids( int $post_id ): array {
		$ids = get_post_meta( $post_id, self::UNCONFIRMED_META_KEY, true );

		return is_array( $ids ) ? array_values( array_filter( $ids, 'is_string' ) ) : array();
	}

	/**
	 * The asset ids this post was last CONFIRMED (cloud-acknowledged) to
	 * reference — never the merely-computed-at-save-time set, since
	 * `postmeta` is only ever written by {@see self::confirm_synced()}.
	 *
	 * @param int $post_id The post to read tracked ids for.
	 * @return array<int, string>
	 */
	private static function tracked_ids( int $post_id ): array {
		return array_values( array_unique( array_map( 'strval', get_post_meta( $post_id, self::META_KEY, false ) ) ) );
	}

	/**
	 * Of the given asset ids, which are still referenced by some post OTHER
	 * than `$excluding_post_id` — one bulk query rather than one per id
	 * (`/code-review high 216` finding: the original per-id
	 * `used_elsewhere()` issued a separate `SELECT COUNT(*)` for every
	 * removed candidate). `$excluding_post_id = 0` (the deletion path,
	 * where the post's own rows are already gone) matches no real post id,
	 * so the exclusion is a harmless no-op there.
	 *
	 * An attachment's row is never a use: it is the Asset Library importer's
	 * pointer under the same key ({@see self::reported_post_types()}), so
	 * counting it kept every image copied to the library "used" after its
	 * last post dropped it (`112.8`'s live run on brawnbase.site, 2026-12-13).
	 *
	 * @param array<int, string> $asset_ids         The candidate asset ids to check.
	 * @param int                $excluding_post_id A post id to exclude from the check (0 for none).
	 * @return array<int, string> The subset of `$asset_ids` still used elsewhere.
	 */
	private static function ids_used_elsewhere( array $asset_ids, int $excluding_post_id ): array {
		if ( array() === $asset_ids ) {
			return array();
		}

		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no WP API covers "which of these non-unique meta values does some OTHER post still carry"; a per-post get_post_meta() loop across every post on the site does not scale the way this one indexed query does. Not cached: called at most once per save/deletion, against a candidate set this method itself bounds.
		$used = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta.meta_value FROM %i AS meta INNER JOIN %i AS post ON post.ID = meta.post_id WHERE meta.meta_key = %s AND meta.meta_value IN (' . implode( ', ', array_fill( 0, count( $asset_ids ), '%s' ) ) . ') AND meta.post_id != %d AND post.post_type != %s', array_merge( array( $wpdb->postmeta, $wpdb->posts, self::META_KEY ), $asset_ids, array( $excluding_post_id, 'attachment' ) ) ) );

		return array_map( 'strval', $used );
	}

	/**
	 * Chunks `$added`/`$removed` to `self::MAX_IDS_PER_CHUNK` and schedules
	 * one WP-Cron event per chunk rather than issuing the cloud call inline
	 * — `save_post` (and `wp_delete_post()`) must not carry the latency of
	 * an outbound HTTP round trip to `app.brawnbase.com`, matching
	 * `Brawnbase_Credential_Rotator`'s own async precedent
	 * (`Brawnbase_Cron`). A no-op diff (nothing added or removed)
	 * schedules nothing. Add-chunks and remove-chunks are scheduled as
	 * separate events (each carrying only one non-empty side) — simpler to
	 * reason about than interleaving them, and each is independently small
	 * enough to never need chunking within itself.
	 *
	 * @param int                $post_id The post this reconciliation applies to.
	 * @param array<int, string> $added   Asset ids newly referenced.
	 * @param array<int, string> $removed Asset ids no longer referenced anywhere on this site.
	 */
	private static function schedule_reconcile( int $post_id, array $added, array $removed ): void {
		$events = array();

		foreach ( array_chunk( $added, self::MAX_IDS_PER_CHUNK ) as $chunk ) {
			$events[] = array( $post_id, $chunk, array() );
		}

		foreach ( array_chunk( $removed, self::MAX_IDS_PER_CHUNK ) as $chunk ) {
			$events[] = array( $post_id, array(), $chunk );
		}

		foreach ( $events as $args ) {
			// A report already waiting, a failed chunk's retry included, is
			// not queued again whenever it is due: WordPress drops a duplicate
			// only within ten minutes, and one sent now would ignore the delay
			// its failure set (`Retry-After` and the jitter,
			// `Brawnbase_Plugin::dam_usage_retry_delay()`).
			if ( false === wp_next_scheduled( Brawnbase_Plugin::DAM_USAGE_RECONCILE_HOOK, $args ) ) {
				wp_schedule_single_event( time(), Brawnbase_Plugin::DAM_USAGE_RECONCILE_HOOK, $args );
			}
		}
	}
}
