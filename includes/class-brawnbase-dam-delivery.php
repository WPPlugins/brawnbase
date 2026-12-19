<?php
/**
 * Serves a page's images: Asset Library copies, and a site's own through the CDN.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-dam-asset-url.php';
require_once __DIR__ . '/class-brawnbase-image-cdn-rewriter.php';
require_once __DIR__ . '/class-brawnbase-fresh-option.php';

/**
 * Gives a page's Asset Library images the copies the cloud already makes for
 * them (`docs/adr/0083` Amendment 2, `plans/phase_105.md` `105.8b`): WebP at
 * the widths the browser needs, with the metadata-free copy as `src`.
 *
 * **At render time, because nothing else works.** A picked image has no
 * attachment id on purpose (`dam-picker.js`), and core adds `srcset` only to a
 * `wp-image-{id}` tag, so neither `sizes` on the picker's attachment nor a
 * `wp_calculate_image_srcset` filter ever runs for one. Writing the markup into
 * post content fails too: `core/image` would read it as invalid, and a copy can
 * be retired (`docs/adr/0083` decision 6) while the post keeps naming it.
 * `wp_content_img_tag` runs on every `<img>` of post content, excerpts, widgets
 * and block templates, old posts included, and it is the hook WordPress's own
 * Modern Image Formats plugin wraps its `<picture>` from.
 *
 * **No page view makes an HTTP call.** Each image's copies are cached in an
 * option of their own. A page that meets an unknown or stale image serves what
 * it has and queues the id, and WP-Cron asks the cloud after the visitor has
 * gone. A failure of any kind leaves today's plain image, which still works,
 * so this can only ever improve a page. `save_post` queues a post's images, so
 * they are ready when it is first read.
 *
 * **An entry stops being used at `expires_at`**, which the cloud holds to half
 * of a retired copy's grace, so a site that stopped refreshing falls back to
 * plain images well before any copy it names is deleted.
 *
 * **Idempotent, because `wp_filter_content_tags()` runs twice on a block
 * theme:** once on `the_content` and again over the whole template
 * (`get_the_block_template_html()`). The second pass sees the inner `<img>`
 * alone, so {@see self::MARKER} is what stops a second `<picture>`.
 *
 * **A site's own images pass through here too** when the Image CDN is on
 * (`plans/phase_105.md` `105.8i`, `docs/adr/0083` Amendments 3 to 5), on the same
 * hooks, because they are the hooks every image reaches:
 * `wp_calculate_image_srcset` for whatever core lists, whoever asked,
 * `wp_get_attachment_image_attributes` for a featured image or a gallery's,
 * `wp_content_img_tag` for everything in content, and core's own template output
 * buffer for whatever a theme or a builder printed itself.
 * {@see Brawnbase_Image_Cdn_Rewriter} holds the rules; `Brawnbase_Image_Cdn` decides whether any of this runs, and
 * off, none of it does, so every image is back on the site's own URLs at once.
 *
 * On a network each site keeps its own entries, so this is safe on multisite.
 *
 * @phpstan-type Entry array{asset_id: string, url: string, width: int|null, height: int|null, srcset: string, webp_srcset: string, refresh_at: int, expires_at: int}
 * @phpstan-type NoEntry array{none: true, refresh_at: int, expires_at: int}
 */
final class Brawnbase_Dam_Delivery {

	/** The WP-Cron event that reads queued images from the cloud. */
	public const REFRESH_HOOK = 'brawnbase_dam_delivery_refresh';

	/** One `autoload = no` option per id, named by the id. */
	private const OPTION_PREFIX = 'brawnbase_dam_delivery_';

	/** The ids waiting for a read, oldest first. Shares the prefix, so an uninstall takes it too. */
	private const QUEUE_OPTION = 'brawnbase_dam_delivery_queue';

	/** The most a queue holds; a later page view queues whatever did not fit. */
	private const MAX_QUEUED_IDS = 500;

	/** Ids per cloud call, well under `medialibrary.max_asset_usage_ids_per_request`. */
	private const IDS_PER_CALL = 100;

	/** On an `<img>` delivery is finished with: names the asset, and tells a later pass to leave it. */
	private const MARKER = 'data-brawnbase-asset';

	/** On an `<img>` only until {@see self::filter_img_tag()} reads it: its block's alignment. */
	private const LAYOUT_MARKER = 'data-brawnbase-layout';

	/** {@see self::LAYOUT_MARKER}'s value for an image block in the theme's column. */
	private const LAYOUT_COLUMN = 'column';

	/** Set on a parsed `core/image` that sits inside another block. */
	private const NESTED_KEY = 'brawnbaseNested';

	/**
	 * Ids to queue when this request ends.
	 *
	 * @var array<string, true>
	 */
	private static array $pending = array();

	/**
	 * Registers the render path and the refresh.
	 */
	public static function register(): void {
		add_filter( 'the_content', array( __CLASS__, 'prime_entries' ), 11 );

		// Ahead of `wp_filter_content_tags()` at 12, on each surface it runs on
		// that can hold an author's markup. `core/html` carries it from a block
		// template and a block widget.
		add_filter( 'the_content', array( __CLASS__, 'leave_authors_pictures' ), 11 );
		add_filter( 'the_excerpt', array( __CLASS__, 'leave_authors_pictures' ), 11 );
		add_filter( 'widget_text_content', array( __CLASS__, 'leave_authors_pictures' ), 11 );
		add_filter( 'render_block_core/html', array( __CLASS__, 'leave_authors_pictures' ) );

		add_filter( 'render_block_data', array( __CLASS__, 'note_nesting' ), 10, 3 );
		add_filter( 'render_block_core/image', array( __CLASS__, 'mark_block_layout' ), 10, 2 );
		add_filter( 'wp_content_img_tag', array( __CLASS__, 'filter_img_tag' ), 20, 3 );
		add_filter( 'wp_calculate_image_srcset', array( __CLASS__, 'filter_srcset' ), 20 );
		add_filter( 'wp_get_attachment_image_attributes', array( __CLASS__, 'filter_attachment_attributes' ), 20 );

		// Only while it is on: core buffers a page only for a filter that exists,
		// so a site with this off never pays for the buffer.
		if ( Brawnbase_Image_Cdn::is_on() ) {
			add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'filter_page' ) );
		}
		add_action( 'shutdown', array( __CLASS__, 'persist_queue' ) );
		add_action( self::REFRESH_HOOK, array( __CLASS__, 'run_refresh' ) );
	}

	/**
	 * Reads a post's entries in one query, ahead of `wp_filter_content_tags()`
	 * at priority 12, which would otherwise read them one image at a time.
	 *
	 * Untyped, like every front-end callback here: another plugin's filter can
	 * hand on anything, and a type error would take the page down.
	 *
	 * @param mixed $content The post content.
	 * @return mixed The same content.
	 */
	public static function prime_entries( $content ) {
		if ( is_string( $content ) && str_contains( $content, '<img' ) && self::serves_this_request() ) {
			$ids = Brawnbase_Dam_Asset_Url::ids_in( $content );

			if ( array() !== $ids ) {
				wp_prime_option_caches( array_map( array( __CLASS__, 'option_name' ), $ids ) );
			}
		}

		return $content;
	}

	/**
	 * Marks each `<img>` of ours inside a `<picture>` an author wrote as
	 * finished with. Wrapping one in a `<picture>` of our own would leave the
	 * author's with no `<img>` child, so the browser would ignore their
	 * `<source>`s and a phone would get the desktop crop. `wp_content_img_tag`
	 * sees only the tag, so this has to run on the markup around it first.
	 *
	 * @param mixed $content The markup.
	 * @return mixed The same markup.
	 */
	public static function leave_authors_pictures( $content ) {
		if ( ! is_string( $content ) || false === stripos( $content, '<picture' ) || ! self::serves_this_request() ) {
			return $content;
		}

		$tag   = new WP_HTML_Tag_Processor( $content );
		$depth = 0;

		while ( $tag->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'PICTURE' === $tag->get_tag() ) {
				$depth = max( 0, $depth + ( $tag->is_tag_closer() ? -1 : 1 ) );
				continue;
			}

			if ( 0 === $depth || 'IMG' !== $tag->get_tag() || null !== $tag->get_attribute( self::MARKER ) ) {
				continue;
			}

			$src = $tag->get_attribute( 'src' );
			$ids = is_string( $src ) ? Brawnbase_Dam_Asset_Url::ids_in( $src ) : array();

			if ( array() !== $ids ) {
				$tag->set_attribute( self::MARKER, $ids[0] );
			}
		}

		return $tag->get_updated_html();
	}

	/**
	 * Records that an image block sits inside another block, because
	 * `render_block_core/image` is not told its parent and
	 * {@see self::mark_block_layout()} needs to know.
	 *
	 * @param mixed $parsed_block The block.
	 * @param mixed $source_block The block as it was parsed.
	 * @param mixed $parent_block The block it sits in, or null at the top level.
	 * @return mixed The block.
	 */
	public static function note_nesting( $parsed_block, $source_block = null, $parent_block = null ) {
		unset( $source_block );

		if ( null !== $parent_block && is_array( $parsed_block ) && 'core/image' === ( $parsed_block['blockName'] ?? null ) ) {
			$parsed_block[ self::NESTED_KEY ] = true;
		}

		return $parsed_block;
	}

	/**
	 * Tells {@see self::filter_img_tag()} what an image block lays out at,
	 * which the `<img>` alone cannot say and `sizes` depends on. Only a block at
	 * the top of the content is known to sit in the column, or one aligned to
	 * `full` or `wide`: anything else, a cover, a builder's image, an image in a
	 * full-width group or a column of `core/columns`, gets no mark, because
	 * offering a full-bleed image the column's width renders it soft, which is
	 * worse than the plain image it had.
	 *
	 * @param mixed $block_content The block's markup.
	 * @param mixed $block         The parsed block.
	 * @return mixed
	 */
	public static function mark_block_layout( $block_content, $block ) {
		if ( ! is_string( $block_content ) || ! is_array( $block ) || array() === Brawnbase_Dam_Asset_Url::ids_in( $block_content ) ) {
			return $block_content;
		}

		$attributes = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$align      = $attributes['align'] ?? '';
		$layout     = 'full' === $align || 'wide' === $align ? $align : self::LAYOUT_COLUMN;

		if ( self::LAYOUT_COLUMN === $layout && isset( $block[ self::NESTED_KEY ] ) ) {
			return $block_content;
		}

		$tag = new WP_HTML_Tag_Processor( $block_content );

		if ( ! $tag->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			return $block_content;
		}

		$tag->set_attribute( self::LAYOUT_MARKER, $layout );

		return $tag->get_updated_html();
	}

	/**
	 * The `wp_content_img_tag` filter. An Asset Library image has no attachment
	 * id and gets its copies. Anything else is the site's own, which goes to the
	 * CDN when that is on and is left to WordPress when it is not.
	 *
	 * @param mixed $image         The `<img>` tag.
	 * @param mixed $context       Where it was found.
	 * @param mixed $attachment_id Its attachment, or 0.
	 * @return mixed The tag, or a `<picture>` around it.
	 */
	public static function filter_img_tag( $image, $context = '', $attachment_id = 0 ) {
		unset( $context );

		if ( ! is_string( $image ) ) {
			return $image;
		}

		$tag = new WP_HTML_Tag_Processor( $image );

		if ( ! $tag->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			return $image;
		}

		$layout = $tag->get_attribute( self::LAYOUT_MARKER );
		$tag->remove_attribute( self::LAYOUT_MARKER );

		$src = $tag->get_attribute( 'src' );

		if ( ! is_string( $src ) || null !== $tag->get_attribute( self::MARKER ) || ! self::serves_this_request() ) {
			return $tag->get_updated_html();
		}

		$ids = (int) $attachment_id > 0 ? array() : Brawnbase_Dam_Asset_Url::ids_in( $src );

		if ( array() === $ids ) {
			return self::deliver_site_image( $tag, $src );
		}

		if ( null !== $tag->get_attribute( 'srcset' ) ) {
			return $tag->get_updated_html();
		}

		$id    = $ids[0];
		$entry = self::read( $id );

		self::enqueue( array( $id ) );

		if ( null === $entry || time() >= $entry['expires_at'] || isset( $entry['none'] ) ) {
			return $tag->get_updated_html();
		}

		return self::deliver( $tag, $entry, is_string( $layout ) ? $layout : '' );
	}

	/**
	 * The finished page (`wp_template_enhancement_output_buffer`, WordPress 6.9):
	 * what no earlier hook saw. A theme that prints `wp_get_attachment_image_url()`
	 * into an `<img>` or a background, a builder's inline `style`, a style
	 * element, a `<picture>`'s `<source>`, and the preload that asks for the same
	 * image, which would otherwise fetch the site's copy as well as ours.
	 * Anything already on the CDN no longer looks like this site's, so nothing is
	 * done twice, and core hands back the original page if this throws.
	 *
	 * @param mixed $html The page.
	 * @return mixed
	 */
	public static function filter_page( $html ) {
		if ( ! is_string( $html ) || ! Brawnbase_Image_Cdn_Rewriter::page_names_uploads( $html ) || ! self::serves_this_request() ) {
			return $html;
		}

		$tag = new WP_HTML_Tag_Processor( $html );

		while ( $tag->next_tag() ) {
			$name = $tag->get_tag();

			if ( 'IMG' === $name && null === $tag->get_attribute( self::MARKER ) && is_string( $tag->get_attribute( 'src' ) ) ) {
				self::point_at_cdn( $tag, (string) $tag->get_attribute( 'src' ) );
			} elseif ( 'SOURCE' === $name ) {
				self::sign_attribute( $tag, 'srcset', array( Brawnbase_Image_Cdn_Rewriter::class, 'sign_srcset' ) );
			} elseif ( 'LINK' === $name && 'image' === $tag->get_attribute( 'as' ) && null === $tag->get_attribute( 'crossorigin' ) ) {
				self::sign_attribute( $tag, 'imagesrcset', array( Brawnbase_Image_Cdn_Rewriter::class, 'sign_srcset' ) );
				self::sign_attribute( $tag, 'href', static fn ( string $url ): string => Brawnbase_Image_Cdn_Rewriter::sign( $url )['url'] ?? $url );
			} elseif ( 'STYLE' === $name ) {
				$css    = $tag->get_modifiable_text();
				$signed = Brawnbase_Image_Cdn_Rewriter::sign_css( $css );

				if ( $signed !== $css ) {
					$tag->set_modifiable_text( $signed );
				}
			}

			self::sign_attribute( $tag, 'style', array( Brawnbase_Image_Cdn_Rewriter::class, 'sign_css' ) );
		}

		return $tag->get_updated_html();
	}

	/**
	 * Runs one attribute through a signer, when the tag has it.
	 *
	 * @param WP_HTML_Tag_Processor $tag       Positioned on the tag.
	 * @param string                $attribute The attribute.
	 * @param callable              $sign      Takes the value and answers it signed.
	 */
	private static function sign_attribute( WP_HTML_Tag_Processor $tag, string $attribute, callable $sign ): void {
		$value = $tag->get_attribute( $attribute );

		if ( is_string( $value ) && '' !== $value ) {
			$signed = $sign( $value );

			if ( $signed !== $value ) {
				$tag->set_attribute( $attribute, $signed );
			}
		}
	}

	/**
	 * The `wp_calculate_image_srcset` filter: whatever core lists goes to the
	 * CDN, for any caller. Here rather than on the tag because a theme can print
	 * `wp_get_attachment_image_srcset()` itself, and because a block theme's
	 * second pass of the tag would otherwise add the site's own URLs back.
	 *
	 * @param mixed $sources Core's candidates, by width.
	 * @return mixed
	 */
	public static function filter_srcset( $sources ) {
		if ( ! is_array( $sources ) || ! Brawnbase_Image_Cdn_Rewriter::is_serving() || ! self::serves_this_request() ) {
			return $sources;
		}

		return Brawnbase_Image_Cdn_Rewriter::sign_sources( $sources );
	}

	/**
	 * The `wp_get_attachment_image_attributes` filter: `wp_get_attachment_image()`'s
	 * `src`, which is how a featured image and a gallery reach the page and which
	 * `wp_filter_content_tags()` never sees on a classic theme.
	 *
	 * @param mixed $attributes The `<img>`'s attributes.
	 * @return mixed
	 */
	public static function filter_attachment_attributes( $attributes ) {
		if ( ! is_array( $attributes ) || ! is_string( $attributes['src'] ?? null ) || ! Brawnbase_Image_Cdn_Rewriter::is_serving() || ! self::serves_this_request() ) {
			return $attributes;
		}

		if ( isset( $attributes['crossorigin'] ) ) {
			if ( is_string( $attributes['srcset'] ?? null ) ) {
				$attributes['srcset'] = Brawnbase_Image_Cdn_Rewriter::back_to_site( $attributes['srcset'] );
			}

			return $attributes;
		}

		$signed = Brawnbase_Image_Cdn_Rewriter::sign( $attributes['src'] );

		if ( null !== $signed ) {
			$attributes['src'] = $signed['url'];
		}

		if ( is_string( $attributes['srcset'] ?? null ) ) {
			$attributes['srcset'] = Brawnbase_Image_Cdn_Rewriter::sign_srcset( $attributes['srcset'] );
		}

		return $attributes;
	}

	/**
	 * Queues whichever of these ids have no entry, or one due a refresh or
	 * past its end: nothing else asks again once an entry has stopped serving.
	 *
	 * @param array<int, string> $ids Ids read from image URLs.
	 */
	public static function enqueue( array $ids ): void {
		$now = time();

		foreach ( $ids as $id ) {
			$entry = self::read( $id );

			if ( null === $entry || $now >= min( $entry['refresh_at'], $entry['expires_at'] ) ) {
				self::$pending[ $id ] = true;
			}
		}
	}

	/**
	 * Writes this request's ids to the queue at the end of the request, after
	 * the page has gone, and only when it has something new: a page of queued
	 * images read by a thousand visitors writes once.
	 */
	public static function persist_queue(): void {
		if ( array() === self::$pending ) {
			return;
		}

		$queue  = self::queue();
		$merged = array_slice( array_values( array_unique( array_merge( $queue, array_keys( self::$pending ) ) ) ), 0, self::MAX_QUEUED_IDS );

		self::$pending = array();

		if ( $merged !== $queue ) {
			// `get()`, the test `run_refresh()` applies: `exists()` is true of a
			// credential that can no longer be decrypted, and each page view
			// would then write a queue for WP-Cron to delete. Only here: where
			// WP-Cron never runs, every page view reaches this method.
			if ( null === Store::get() ) {
				return;
			}

			update_option( self::QUEUE_OPTION, $merged, false );
		}

		if ( ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK );
		}
	}

	/**
	 * The WP-Cron event: one cloud call, then another event if ids remain. On
	 * a failure the ids stay queued and the page keeps its plain images.
	 */
	public static function run_refresh(): void {
		$queue = self::queue();

		if ( array() === $queue ) {
			return;
		}

		$connection = Store::get();

		if ( null === $connection ) {
			delete_option( self::QUEUE_OPTION );
			return;
		}

		require_once __DIR__ . '/class-brawnbase-dam-cloud-client.php';

		$ids    = array_slice( $queue, 0, self::IDS_PER_CALL );
		$result = Brawnbase_Dam_Cloud_Client::asset_delivery( $ids );

		// A connect, reconnect or disconnect during the call ran
		// {@see self::forget_everything()}: this answer is the old account's,
		// and storing it would undo that reset. A rotation keeps the site id.
		if ( ! self::still_connected_as( $connection['site_id'] ) ) {
			return;
		}

		if ( is_wp_error( $result ) || ! self::store( $ids, $result ) ) {
			$delay = is_wp_error( $result ) ? Brawnbase_Plugin::dam_usage_retry_delay( $result ) : HOUR_IN_SECONDS;

			wp_schedule_single_event( time() + $delay, self::REFRESH_HOOK );
			return;
		}

		// Read again: a page view may have queued more during the call, which
		// `queue()` reads from the database, not this process's cache.
		$remaining = array_values( array_diff( self::queue(), $ids ) );

		update_option( self::QUEUE_OPTION, $remaining, false );

		if ( array() !== $remaining ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK );
		}
	}

	/**
	 * Removes every entry and the queue. For the plugin's uninstall, which
	 * cannot name ids it no longer knows, and for a change of credential: each
	 * entry is one workspace's answer, and "none" entries would hold the next
	 * workspace's images on the plain tag until they came due.
	 *
	 * One `DELETE` takes the rows, as core's `delete_expired_transients()`
	 * does. Core makes that `DELETE` only with no persistent object cache in
	 * use (`wp_using_ext_object_cache()`), because `update_option()` cached
	 * each entry, and a persistent cache would go on serving them with no row
	 * behind them. So the names are read first, and each leaves the cache as
	 * {@see delete_option()} takes it out. `notoptions` is left alone: it
	 * names options known to be missing, and a `DELETE` makes none of those
	 * wrong.
	 */
	public static function forget_everything(): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the names the DELETE below takes, so each leaves the object cache too; no API lists options by prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, autoload FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ), ARRAY_A );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no API deletes options by prefix, and each entry is this plugin's own cache.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( self::OPTION_PREFIX ) . '%' ) );

		self::$pending = array();

		self::forget_cached( is_array( $rows ) ? $rows : array() );
		wp_clear_scheduled_hook( self::REFRESH_HOOK );
	}

	/**
	 * Whether the site is still connected as the cloud site a refresh asked
	 * for, read from the database, since the reset ran in another request.
	 *
	 * @param string $site_id The cloud site id the refresh asked as.
	 */
	private static function still_connected_as( string $site_id ): bool {
		$connection = Store::get_from_database();

		return null !== $connection && $connection['site_id'] === $site_id;
	}

	/**
	 * Drops deleted options from the object cache as {@see delete_option()}
	 * does: an autoloaded one from `alloptions`, any other by its own key. No
	 * entry is written autoloaded, but a row's own `autoload` is what decides
	 * where core cached it, and core's `wp_set_option_autoload_values()` (or a
	 * plugin that tunes autoload with it) can turn it on for any option.
	 *
	 * @param array<int|string, mixed> $rows The deleted rows' `option_name` and `autoload`.
	 */
	private static function forget_cached( array $rows ): void {
		$own        = array();
		$autoloaded = array();

		foreach ( $rows as $row ) {
			$name = is_array( $row ) ? ( $row['option_name'] ?? null ) : null;

			if ( ! is_string( $name ) ) {
				continue;
			}

			if ( in_array( $row['autoload'] ?? null, wp_autoload_values_to_autoload(), true ) ) {
				$autoloaded[ $name ] = true;
			} else {
				$own[] = $name;
			}
		}

		if ( array() !== $own ) {
			wp_cache_delete_multiple( $own, 'options' );
		}

		if ( array() === $autoloaded ) {
			return;
		}

		$alloptions = wp_load_alloptions( true );

		if ( array() !== array_intersect_key( $alloptions, $autoloaded ) ) {
			wp_cache_set( 'alloptions', array_diff_key( $alloptions, $autoloaded ), 'options' );
		}
	}

	/**
	 * Keeps WP-admin, REST, feeds and AJAX on the URL the post holds. A feed
	 * reader's `<picture>` support is its own, and an editor must see what
	 * the author wrote.
	 */
	private static function serves_this_request(): bool {
		return ! is_admin() && ! wp_doing_ajax() && ! wp_is_serving_rest_request() && ! is_feed();
	}

	/**
	 * A site's own image in content.
	 *
	 * @param WP_HTML_Tag_Processor $tag Positioned on the `<img>`.
	 * @param string                $src The tag's `src`.
	 * @return string
	 */
	private static function deliver_site_image( WP_HTML_Tag_Processor $tag, string $src ): string {
		if ( ! Brawnbase_Image_Cdn_Rewriter::is_serving() ) {
			return $tag->get_updated_html();
		}

		return self::point_at_cdn( $tag, $src ) ? wp_img_tag_add_auto_sizes( $tag->get_updated_html() ) : $tag->get_updated_html();
	}

	/**
	 * Points an `<img>` at the CDN: its `src`, any `srcset`, and a `srcset` of its
	 * own when it has none, which is an image with no attachment for core to
	 * read, like one pasted in or printed by a theme. A later pass of the same
	 * tag finds the CDN's URL and leaves it. An `<img crossorigin>` stays, with any
	 * `srcset` core already signed put back: it is fetched in CORS mode, which the
	 * Worker's fallback to the site cannot answer.
	 *
	 * @param WP_HTML_Tag_Processor $tag Positioned on the `<img>`.
	 * @param string                $src The tag's `src`.
	 * @return bool Whether it gained a `srcset`.
	 */
	private static function point_at_cdn( WP_HTML_Tag_Processor $tag, string $src ): bool {
		$srcset = $tag->get_attribute( 'srcset' );

		if ( null !== $tag->get_attribute( 'crossorigin' ) ) {
			if ( is_string( $srcset ) ) {
				$tag->set_attribute( 'srcset', Brawnbase_Image_Cdn_Rewriter::back_to_site( $srcset ) );
			}

			return false;
		}

		if ( is_string( $srcset ) ) {
			$tag->set_attribute( 'srcset', Brawnbase_Image_Cdn_Rewriter::sign_srcset( $srcset ) );
		}

		$signed = Brawnbase_Image_Cdn_Rewriter::sign( $src );

		if ( null === $signed ) {
			return false;
		}

		$tag->set_attribute( 'src', $signed['url'] );

		$grid = null === $srcset ? Brawnbase_Image_Cdn_Rewriter::grid_srcset( $src, $signed['width'] ) : '';

		if ( '' === $grid ) {
			return false;
		}

		$sizes = self::sizes( $tag, $signed['width'], '' );

		$tag->set_attribute( 'srcset', $grid );

		if ( '' !== $sizes ) {
			$tag->set_attribute( 'sizes', $sizes );
		}

		return true;
	}

	/**
	 * Applies an entry to the tag.
	 *
	 * @param WP_HTML_Tag_Processor $tag    Positioned on the `<img>`.
	 * @param array                 $entry  The image's entry.
	 * @param string                $layout `full`, `wide`, `column`, or empty when unknown.
	 * @phpstan-param Entry $entry
	 * @return string
	 */
	private static function deliver( WP_HTML_Tag_Processor $tag, array $entry, string $layout ): string {
		$sizes = self::sizes( $tag, $entry['width'], $layout );

		$tag->set_attribute( 'src', $entry['url'] );
		$tag->set_attribute( self::MARKER, $entry['asset_id'] );

		// A picked image's markup usually names no size, so WordPress cannot
		// reserve its space and the page shifts when it loads. One sized by its
		// `style`, which is how `core/image` resizes, keeps that: a full-size
		// `height` beside `style="width:150px"` would stretch it.
		if (
			null !== $entry['width']
			&& null !== $entry['height']
			&& null === $tag->get_attribute( 'width' )
			&& null === $tag->get_attribute( 'height' )
			&& 1 !== preg_match( '/(?:^|;)\s*(?:width|height)\s*:/i', self::style_of( $tag ) )
		) {
			$tag->set_attribute( 'width', (string) $entry['width'] );
			$tag->set_attribute( 'height', (string) $entry['height'] );
		}

		if ( '' !== $entry['srcset'] ) {
			$tag->set_attribute( 'srcset', $entry['srcset'] );

			if ( '' !== $sizes ) {
				$tag->set_attribute( 'sizes', $sizes );
			}

			return wp_img_tag_add_auto_sizes( $tag->get_updated_html() );
		}

		if ( '' === $entry['webp_srcset'] ) {
			return $tag->get_updated_html();
		}

		$sizes_attribute = '' === $sizes ? '' : ' sizes="' . esc_attr( $sizes ) . '"';

		return '<picture><source type="image/webp" srcset="' . esc_attr( $entry['webp_srcset'] ) . '"' . $sizes_attribute . '>' . $tag->get_updated_html() . '</picture>';
	}

	/**
	 * The width the image lays out at, as a `sizes` value. Through core's own
	 * function, so a theme's `wp_calculate_image_sizes` filter applies here as
	 * it does to the media library's images.
	 *
	 * @param WP_HTML_Tag_Processor $tag       Positioned on the `<img>`.
	 * @param int|null              $intrinsic The image's own width, when known.
	 * @param string                $layout    `full`, `wide`, `column`, or empty when unknown.
	 * @return string Empty when no width can be told, leaving the browser's default.
	 */
	private static function sizes( WP_HTML_Tag_Processor $tag, ?int $intrinsic, string $layout ): string {
		if ( 'full' === $layout ) {
			return '100vw';
		}

		$named = self::named_width( $tag );
		$width = $named > 0 ? $named : (int) $intrinsic;

		if ( '' !== $layout ) {
			$column = self::column_width( 'wide' === $layout ? 'wideSize' : 'contentSize' );

			if ( $column > 0 ) {
				$width = $width > 0 ? min( $width, $column ) : $column;
			}
		}

		$sizes = wp_calculate_image_sizes( array( $width, 0 ) );

		return is_string( $sizes ) ? $sizes : '';
	}

	/**
	 * The width the markup gives the image in pixels, from `style` or from a
	 * `width` attribute of digits. `width="100%"` names no pixels, and reading
	 * it as 100 would fetch the narrowest copy for an image filling its column.
	 *
	 * @param WP_HTML_Tag_Processor $tag Positioned on the `<img>`.
	 * @return int Pixels, or 0 when none is named.
	 */
	private static function named_width( WP_HTML_Tag_Processor $tag ): int {
		if ( 1 === preg_match( '/(?:^|;)\s*width\s*:\s*(\d+)px/i', self::style_of( $tag ), $matches ) ) {
			return (int) $matches[1];
		}

		$named = $tag->get_attribute( 'width' );

		return is_string( $named ) && ctype_digit( $named ) ? (int) $named : 0;
	}

	/**
	 * The tag's `style` attribute.
	 *
	 * @param WP_HTML_Tag_Processor $tag Positioned on the `<img>`.
	 */
	private static function style_of( WP_HTML_Tag_Processor $tag ): string {
		$style = $tag->get_attribute( 'style' );

		return is_string( $style ) ? $style : '';
	}

	/**
	 * The theme's column: its `theme.json` layout, else its `$content_width`,
	 * else the width WordPress's own "Large" images are inserted at. A wide
	 * image has only the first, as those two name the narrow column, and a size
	 * in any unit but pixels cannot be told from here: an unknown width caps
	 * nothing, because a cap that is too narrow renders the image soft.
	 *
	 * @param string $setting `contentSize` or `wideSize`.
	 * @return int Pixels, or 0 when none is known.
	 */
	private static function column_width( string $setting ): int {
		$size = wp_get_global_settings( array( 'layout', $setting ) );

		if ( is_string( $size ) && '' !== $size ) {
			return 1 === preg_match( '/^(\d+)px$/', $size, $matches ) ? (int) $matches[1] : 0;
		}

		if ( 'wideSize' === $setting ) {
			return 0;
		}

		$content_width = $GLOBALS['content_width'] ?? 0;

		if ( is_int( $content_width ) && $content_width > 0 ) {
			return $content_width;
		}

		$large = get_option( 'large_size_w' );

		return is_numeric( $large ) ? (int) $large : 0;
	}

	/**
	 * Stores one cloud answer: an entry for each id it answered and a "none"
	 * for each it left out, so a third party's look-alike URL is not asked
	 * about on every page view.
	 *
	 * @param array<int, string>  $ids    The ids asked about.
	 * @param array<string,mixed> $result The decoded response.
	 * @return bool False when the response was not the expected shape.
	 */
	private static function store( array $ids, array $result ): bool {
		$assets  = $result['assets'] ?? null;
		$refresh = $result['refreshAfterSeconds'] ?? null;
		$pending = $result['pendingRefreshAfterSeconds'] ?? null;
		$expires = $result['expiresAfterSeconds'] ?? null;

		if ( ! is_array( $assets ) || ! is_int( $refresh ) || ! is_int( $pending ) || ! is_int( $expires ) ) {
			return false;
		}

		$now = time();

		foreach ( $ids as $id ) {
			$raw   = $assets[ $id ] ?? null;
			$entry = self::entry_from( $raw );
			$after = is_array( $raw ) && true === ( $raw['copiesPending'] ?? null ) ? $pending : $refresh;

			if ( null === $entry ) {
				$entry = array( 'none' => true );
				$after = $refresh;
			}

			$entry['refresh_at'] = $now + $after;
			$entry['expires_at'] = $now + $expires;

			update_option( self::option_name( $id ), $entry, false );
		}

		return true;
	}

	/**
	 * Checks each field of one answer: nothing the cloud sends reaches a page
	 * unexamined. The image's URL is https on a plain host name, as the Image
	 * CDN's address is ({@see Brawnbase_Image_Cdn_Url::https_origin()}), and
	 * every candidate of its two srcsets is on that same host
	 * ({@see self::is_on_origin()}; `105.10`'s security pass, V-3), since a
	 * browser fetches a candidate in preference to `src`.
	 *
	 * @param mixed $raw One entry of the response's `assets`.
	 * @return array{asset_id: string, url: string, width: int|null, height: int|null, srcset: string, webp_srcset: string}|null
	 */
	private static function entry_from( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$asset_id = $raw['assetId'] ?? null;
		$url      = $raw['url'] ?? null;
		$srcset   = $raw['srcset'] ?? null;
		$webp     = $raw['webpSrcset'] ?? null;
		$width    = $raw['width'] ?? null;
		$height   = $raw['height'] ?? null;

		if ( ! is_string( $asset_id ) || ! is_string( $url ) || ! is_string( $srcset ) || ! is_string( $webp ) ) {
			return null;
		}

		if ( ! self::on_one_host( $url, $srcset, $webp ) ) {
			return null;
		}

		return array(
			'asset_id'    => $asset_id,
			'url'         => $url,
			'width'       => is_int( $width ) && $width > 0 ? $width : null,
			'height'      => is_int( $height ) && $height > 0 ? $height : null,
			'srcset'      => $srcset,
			'webp_srcset' => $webp,
		);
	}

	/**
	 * Whether an image's URL is https on a plain host name and every
	 * candidate of its two srcsets is on that host ({@see self::entry_from()}).
	 *
	 * @param string $url    The image's URL.
	 * @param string $srcset Its srcset.
	 * @param string $webp   Its WebP srcset.
	 */
	private static function on_one_host( string $url, string $srcset, string $webp ): bool {
		$origin = Brawnbase_Image_Cdn_Url::https_origin( $url );

		return null !== $origin && self::is_on_origin( $srcset, $origin ) && self::is_on_origin( $webp, $origin );
	}

	/**
	 * Whether every candidate of a srcset is an address on `$origin`. An
	 * empty srcset has none, so it is. A candidate is its address and an
	 * optional descriptor (`640w`, `2x`), split as the cloud writes them, by a
	 * comma; an address holding a comma splits into a part that is no address,
	 * so the srcset is refused.
	 *
	 * @param string $srcset The cloud's srcset.
	 * @param string $origin The image URL's origin, from `https_origin()`.
	 */
	private static function is_on_origin( string $srcset, string $origin ): bool {
		if ( '' === trim( $srcset ) ) {
			return true;
		}

		foreach ( explode( ',', $srcset ) as $candidate ) {
			$address = (string) strtok( trim( $candidate ), " \t\n\r\f" );

			if ( Brawnbase_Image_Cdn_Url::https_origin( $address ) !== $origin ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One id's stored entry.
	 *
	 * @param string $id The id.
	 * @return array|null Null when none is stored.
	 * @phpstan-return (Entry&array<string, mixed>)|(NoEntry&array<string, mixed>)|null
	 */
	private static function read( string $id ): ?array {
		$entry = get_option( self::option_name( $id ) );

		if ( ! is_array( $entry ) || ! isset( $entry['refresh_at'], $entry['expires_at'] ) ) {
			return null;
		}

		// An entry stored before its srcsets were checked (1.6.0 and earlier)
		// is checked as it is read, and one that fails is read again from the
		// cloud, as an unknown image is (`105.10`'s security pass, V-3).
		if ( ! isset( $entry['none'] ) && ! ( is_string( $entry['url'] ?? null ) && is_string( $entry['srcset'] ?? null ) && is_string( $entry['webp_srcset'] ?? null ) && self::on_one_host( $entry['url'], $entry['srcset'], $entry['webp_srcset'] ) ) ) {
			return null;
		}

		/**
		 * Only {@see self::store()} writes this option.
		 *
		 * @phpstan-var (Entry&array<string, mixed>)|(NoEntry&array<string, mixed>) $entry
		 */
		return $entry;
	}

	/**
	 * The ids waiting for a read.
	 *
	 * @return array<int, string>
	 */
	private static function queue(): array {
		$queue = Brawnbase_Fresh_Option::read( self::QUEUE_OPTION );

		return is_array( $queue ) ? array_values( array_filter( $queue, 'is_string' ) ) : array();
	}

	/**
	 * The option an id's entry lives in.
	 *
	 * @param string $id The id.
	 */
	private static function option_name( string $id ): string {
		return self::OPTION_PREFIX . $id;
	}
}
