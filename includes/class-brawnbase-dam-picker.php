<?php
/**
 * The native `wp.media` "Brawnbase Library" picker tab (Phase 4 session
 * 4.10b, split out of session 4.10 per its own pre-authorized escape valve —
 * see `plans/phase_4.md`'s `4.10`/`4.10b` entries).
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the picker tab's JS/CSS and the thin `admin-ajax.php` proxy the
 * JS calls. `ADR-0011`/`docs/TECHNICAL_FOUNDATION.md` §3 forbid exposing the
 * site's own bearer `site_credential` to browser JS, so the tab's JS never
 * calls the Brawnbase cloud directly — it calls this plugin's own
 * nonce-protected ajax actions, which call
 * `Brawnbase_Dam_Cloud_Client` server-side, exactly the
 * "thin `wp_remote_get` PHP proxy" option `4.10`'s own task text named.
 */
final class Brawnbase_Dam_Picker {

	private const NONCE_ACTION = 'brawnbase_dam_picker';

	/**
	 * The listing query the JS forwards for one page (session `12.2c`);
	 * `PaginateAssetsRequest` re-validates each one.
	 */
	private const LISTING_QUERY_KEYS = array( 'sort', 'kind', 'folder_id', 'search', 'limit', 'cursor' );

	/**
	 * Registers the enqueue hook and the two ajax actions. Called from
	 * `Brawnbase_Plugin::boot()`, inside the same `is_admin()` guard
	 * as the settings page — the media modal only ever opens in wp-admin.
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_media', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_brawnbase_dam_mint_grant', array( __CLASS__, 'ajax_mint_grant' ) );
		add_action( 'wp_ajax_brawnbase_dam_list_page', array( __CLASS__, 'ajax_list_page' ) );
		add_action( 'wp_ajax_brawnbase_dam_library_context', array( __CLASS__, 'ajax_library_context' ) );
		add_action( 'wp_ajax_brawnbase_dam_upload', array( __CLASS__, 'ajax_upload' ) );
		add_action( 'wp_ajax_brawnbase_dam_containment', array( __CLASS__, 'ajax_containment' ) );
	}

	/**
	 * Fires on `wp_enqueue_media` — the action WordPress core itself fires
	 * at the end of `wp_enqueue_media()`, specifically so plugins can attach
	 * additional media-modal assets. Skipped entirely when this site isn't
	 * connected yet or the user can't upload — no broken always-empty tab.
	 */
	public static function enqueue_assets(): void {
		if ( ! self::available() ) {
			return;
		}

		wp_register_style(
			'brawnbase-brand-tokens',
			BRAWNBASE_URL . 'assets/css/brand-tokens.css',
			array(),
			BRAWNBASE_VERSION
		);

		wp_enqueue_style(
			'brawnbase-dam-picker',
			BRAWNBASE_URL . 'assets/css/dam-picker.css',
			array( 'brawnbase-brand-tokens' ),
			BRAWNBASE_VERSION
		);

		wp_enqueue_script(
			'brawnbase-dam-picker',
			BRAWNBASE_URL . 'assets/js/dam-picker.js',
			array( 'media-views', 'underscore', 'jquery' ),
			BRAWNBASE_VERSION,
			true
		);

		wp_localize_script(
			'brawnbase-dam-picker',
			'brawnbaseDamPicker',
			array(
				'ajaxUrl'                  => admin_url( 'admin-ajax.php' ),
				'nonce'                    => wp_create_nonce( self::NONCE_ACTION ),
				// Deep-link target for every action this tab deliberately
				// does NOT offer (folder create/rename/delete, asset delete,
				// metadata editing). Built from the same `BRAWNBASE_API_BASE`
				// constant the settings page's own `dashboard_url()` uses, so
				// a self-hosted or staging Brawnbase resolves correctly rather
				// than being hardcoded to production.
				'dashboardUrl'             => untrailingslashit( BRAWNBASE_API_BASE ) . '/assets',
				// `12.10a`: a paused site's library is refused by the cloud
				// (uploads and the read grant), so the tab says why instead of
				// failing a request. Null when the site is not paused.
				'paused'                   => Brawnbase_Containment::paused_view_model(),
				// `26.3d`: a lift revoked this site's credential, so the tab
				// sends the admin to reconnect. Null unless a lift is waiting.
				'reconnect'                => Brawnbase_Containment::reconnect_view_model( Brawnbase_Settings_Page::page_url() ),
				'tabTitle'                 => __( 'Brawnbase Library', 'brawnbase' ),
				'uploadLabel'              => __( 'Upload to Brawnbase', 'brawnbase' ),
				'searchPlaceholder'        => __( 'Search assets by filename', 'brawnbase' ),
				'foldersLabel'             => __( 'Folders', 'brawnbase' ),
				'allAssetsLabel'           => __( 'All assets', 'brawnbase' ),
				'allTypesLabel'            => __( 'All types', 'brawnbase' ),
				'loadingLabel'             => __( 'Loading your Brawnbase library…', 'brawnbase' ),
				'errorLabel'               => __( 'Could not load your Brawnbase library. Please try again.', 'brawnbase' ),
				// Session `12.2c` — the list is now server-paged, so loading a
				// LATER page must not blank out the assets already on screen
				// the way the initial `loadingLabel`/`errorLabel` states do.
				'loadingMoreLabel'         => __( 'Loading more…', 'brawnbase' ),
				'loadMoreLabel'            => __( 'Load more', 'brawnbase' ),
				'loadMoreErrorLabel'       => __( 'Could not load more assets.', 'brawnbase' ),
				'retryLabel'               => __( 'Retry', 'brawnbase' ),
				'endOfResultsLabel'        => __( "You've reached the end of your library.", 'brawnbase' ),
				'uploadErrorLabel'         => __( 'Could not upload that file. Please try again.', 'brawnbase' ),
				'emptyLabel'               => __( 'No assets match here.', 'brawnbase' ),
				'detailsLabel'             => __( 'Details', 'brawnbase' ),
				'noSelectionLabel'         => __( 'Select an asset to see its details.', 'brawnbase' ),
				'justNowLabel'             => __( 'Just now', 'brawnbase' ),
				'typeLabel'                => __( 'Type', 'brawnbase' ),
				'sizeLabel'                => __( 'Size', 'brawnbase' ),
				'dimensionsLabel'          => __( 'Dimensions', 'brawnbase' ),
				'folderLabel'              => __( 'Folder', 'brawnbase' ),
				'uploadedLabel'            => __( 'Uploaded', 'brawnbase' ),
				'altTextLabel'             => __( 'Alt text', 'brawnbase' ),
				'descriptionLabel'         => __( 'Caption', 'brawnbase' ),
				'tagsLabel'                => __( 'Tags', 'brawnbase' ),
				'noAltTextLabel'           => __( 'Not set', 'brawnbase' ),
				'noDescriptionLabel'       => __( 'Not set', 'brawnbase' ),
				'manageLibraryLabel'       => __( 'Manage library in Brawnbase →', 'brawnbase' ),
				'openDashboardLabel'       => __( 'Open the library', 'brawnbase' ),
				'editInDashboardNote'      => __( 'Editing details, renaming folders and deleting assets happens in Brawnbase.', 'brawnbase' ),
				/* translators: %s: asset filename. */
				'selectAssetLabel'         => __( 'Select %s', 'brawnbase' ),
				/* translators: %1$s: storage used, e.g. "2.1 GB". %2$s: storage cap, e.g. "10 GB". */
				'storageUsedLabel'         => __( '%1$s of %2$s used', 'brawnbase' ),
				/* translators: %s: storage used, e.g. "2.1 GB". */
				'storageUncappedLabel'     => __( '%s used', 'brawnbase' ),
				/* translators: %1$s: number of assets. %2$s: their combined size, e.g. "48.2 MB". */
				'resultCountLabel'         => __( '%1$s assets · %2$s', 'brawnbase' ),
				/* translators: %1$s: always "1". %2$s: the asset's size, e.g. "1.4 MB". */
				'resultCountSingularLabel' => __( '%1$s asset · %2$s', 'brawnbase' ),
				// Session `12.2c`: the server no longer reports a total match
				// count (only the current page plus `hasMore`), so while more
				// pages remain the count can only honestly claim what has
				// LOADED so far, not the filter's true total — the exact
				// wording above is reserved for once the list is exhausted.
				// No singular variant: "N+" already reads correctly at N=1.
				/* translators: %1$s: number of assets loaded so far. %2$s: their combined size, e.g. "48.2 MB". */
				'resultCountPartialLabel'  => __( '%1$s+ loaded · %2$s', 'brawnbase' ),
				// Counted in binary, matching `UsageApi`'s own `1024 ** 3`
				// arithmetic and the dashboard's storage card, and labelled
				// with the familiar units, as the dashboard and WordPress's own
				// `size_format()` both do — translatable because several
				// locales localise the abbreviations.
				'byteUnits'                => array(
					__( 'B', 'brawnbase' ),
					__( 'KB', 'brawnbase' ),
					__( 'MB', 'brawnbase' ),
					__( 'GB', 'brawnbase' ),
					__( 'TB', 'brawnbase' ),
				),
				'sortLabels'               => array(
					'newest'  => __( 'Newest first', 'brawnbase' ),
					'oldest'  => __( 'Oldest first', 'brawnbase' ),
					// Verbatim from the dashboard's own `SORT_LABELS`
					// (`resources/js/features/dam/dam-library.tsx`) — same
					// library, so the same action must not be named two ways.
					'name'    => __( 'Name A–Z', 'brawnbase' ),
					'largest' => __( 'Largest first', 'brawnbase' ),
				),
				'kindLabels'               => array(
					'image'    => __( 'Images', 'brawnbase' ),
					'video'    => __( 'Video', 'brawnbase' ),
					'audio'    => __( 'Audio', 'brawnbase' ),
					'document' => __( 'Documents', 'brawnbase' ),
				),
			)
		);
	}

	/**
	 * `wp_ajax_brawnbase_dam_mint_grant` — proxies
	 * `Brawnbase_Dam_Cloud_Client::mint_read_grant()`. Called by the JS on
	 * modal open, and again whenever a held grant is refused mid-session
	 * (session `12.2c`) — the plugin never falls back to a grant-free read
	 * on expiry, which is exactly the standing capability the grant exists
	 * to remove (`DamReadGrantIssuer`'s own docblock).
	 */
	public static function ajax_mint_grant(): void {
		self::verified_request();

		self::respond( Brawnbase_Dam_Cloud_Client::mint_read_grant( Brawnbase_Dam_Cloud_Client::requested_by() ) );
	}

	/**
	 * `wp_ajax_brawnbase_dam_list_page` — proxies
	 * `Brawnbase_Dam_Cloud_Client::list_assets_page()` (session `12.2c`).
	 * Replaces the retired `wp_ajax_brawnbase_dam_list`/`list_library()`
	 * whole-library proxy.
	 */
	public static function ajax_list_page(): void {
		$request = self::verified_request();

		self::respond( self::cleaned_page( Brawnbase_Dam_Cloud_Client::list_assets_page( self::require_grant( $request['grant'] ), $request['query'] ) ) );
	}

	/**
	 * `wp_ajax_brawnbase_dam_library_context` — proxies
	 * `Brawnbase_Dam_Cloud_Client::library_context()` (session `12.2c`).
	 * Called once per grant, on modal open, never per page — see
	 * `LibraryContextController`'s own docblock for why folders/storage are
	 * split from the paged listing.
	 */
	public static function ajax_library_context(): void {
		$request = self::verified_request();

		self::respond( Brawnbase_Dam_Cloud_Client::library_context( self::require_grant( $request['grant'] ) ) );
	}

	/**
	 * `wp_ajax_brawnbase_dam_upload` — proxies `Brawnbase_Dam_Cloud_Client::upload_asset()`.
	 * Takes a real upload (this ajax action IS the multipart request
	 * target, not a raw-body proxy), read by `verified_request()`. The
	 * browser's type falls back to `application/octet-stream` when a browser
	 * sends none, as it does for an extension it does not know.
	 */
	public static function ajax_upload(): void {
		$request = self::verified_request();
		$file    = $request['file'];

		if ( UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No file was uploaded.', 'brawnbase' ) ), 422 );
		}

		self::respond(
			self::cleaned_upload(
				Brawnbase_Dam_Cloud_Client::upload_asset(
					$file['tmp_name'],
					$file['name'],
					self::upload_mime_type( $file['type'] ),
					'' === $request['folder_id'] ? null : $request['folder_id']
				)
			)
		);
	}

	/**
	 * A listing page with each asset made safe for the editor
	 * ({@see self::cleaned_asset()}), dropping any asset it refuses. A
	 * `WP_Error`, or a page with no `assets` list, is returned as it came.
	 *
	 * @param array<string, mixed>|WP_Error $result The cloud's listing page.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function cleaned_page( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['assets'] ) || ! is_array( $result['assets'] ) ) {
			return $result;
		}

		$result['assets'] = array_values( array_filter( array_map( array( self::class, 'cleaned_asset' ), $result['assets'] ) ) );

		return $result;
	}

	/**
	 * An upload's answer with its asset made safe for the editor
	 * ({@see self::cleaned_asset()}), or a `WP_Error` when it refuses the
	 * asset. A `WP_Error`, or an answer with no `asset`, is returned as it came.
	 *
	 * @param array<string, mixed>|WP_Error $result The cloud's upload answer.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function cleaned_upload( $result ) {
		if ( ! is_array( $result ) || ! array_key_exists( 'asset', $result ) ) {
			return $result;
		}

		$asset = self::cleaned_asset( $result['asset'] );

		if ( null === $asset ) {
			return new WP_Error( 'brawnbase_dam_asset_refused', __( 'The file was added to your Brawnbase library, but Brawnbase sent back an address this site cannot use, so it was not inserted.', 'brawnbase' ) );
		}

		$result['asset'] = $asset;

		return $result;
	}

	/**
	 * One asset from the cloud, as the picker may hand it to the editor
	 * (`plans/phase_105.md` `105.10`'s security pass, V-1). The picker passes
	 * `url`, the alt text, the filename and the description to
	 * `wp.media.model.Attachment`, and core's classic-editor markup
	 * (`wp.media.string.image()`, `link()`) writes them into post content
	 * unescaped: `url` and the alt text into attributes through
	 * `wp.html.string()`, which escapes nothing, the filename as link text and
	 * the description as the caption's HTML, where a shortcode also runs.
	 * Those are typed by anyone in the Brawnbase workspace, who need not be a
	 * user of this site.
	 *
	 * So `url` keeps only an `http` or `https` address (`esc_url_raw()`, which
	 * also drops quotes and spaces, and percent-encodes a `[` or `]` after
	 * the host), and an asset without one is refused (`null`), as is one
	 * whose host holds a `[` or `]`, which the editor would write into an
	 * audio or video shortcode, and which no asset's host has. What the editor gets of the three is `forEditor`: each without
	 * markup (`wp_strip_all_tags()`) or a shortcode's `[` and `]`, and the alt
	 * text and title, which reach an attribute, on one line and without `"`.
	 * The fields themselves are left as the cloud sent them: the picker shows
	 * them only as text (`textContent`).
	 *
	 * @param mixed $asset One entry of the cloud's answer.
	 * @return array<string, mixed>|null
	 */
	public static function cleaned_asset( $asset ): ?array {
		if ( ! is_array( $asset ) || ! isset( $asset['url'] ) || ! is_string( $asset['url'] ) ) {
			return null;
		}

		$asset['url'] = esc_url_raw( $asset['url'], array( 'http', 'https' ) );

		if ( '' === $asset['url'] || str_contains( $asset['url'], '[' ) || str_contains( $asset['url'], ']' ) ) {
			return null;
		}

		$title = self::editor_text( $asset['filename'] ?? null, true );

		$asset['forEditor'] = array(
			'alt'     => self::editor_text( $asset['altText'] ?? null, true ),
			'title'   => $title,
			'caption' => self::editor_text( $asset['description'] ?? null, false ),
		);

		return $asset;
	}

	/**
	 * One of the cloud's text fields as the editor may write it into a post:
	 * no markup and no `[` or `]`, and for an attribute on one line and
	 * without `"` ({@see self::cleaned_asset()}).
	 *
	 * @param mixed $text         The cloud's field.
	 * @param bool  $in_attribute Whether the editor writes it into an attribute.
	 */
	private static function editor_text( $text, bool $in_attribute ): string {
		if ( ! is_string( $text ) ) {
			return '';
		}

		$text = str_replace( array( '[', ']' ), '', wp_strip_all_tags( $text, $in_attribute ) );

		return $in_attribute ? str_replace( '"', '', $text ) : $text;
	}

	/**
	 * The type `ajax_upload()` sends the cloud for a browser-sent one:
	 * `sanitize_mime_type()`'s copy, or `application/octet-stream` when
	 * nothing is left, as when a browser sends no type for an extension it
	 * does not know. Its own method so a test can reach it:
	 * `ajax_upload()` reads only a real upload (`is_uploaded_file()`).
	 *
	 * @param string $browser_type The upload's `type`, as the browser sent it.
	 */
	public static function upload_mime_type( string $browser_type ): string {
		$mime_type = sanitize_mime_type( $browser_type );

		return '' !== $mime_type ? $mime_type : 'application/octet-stream';
	}

	/**
	 * Whether the current request may touch the connected DAM library at
	 * all: the user can upload, and this site is connected. Public — session
	 * `12.6b`'s {@see Brawnbase_Dam_Importer} shares this exact predicate
	 * (`/code-review high` finding: it was independently re-derived there,
	 * with no code linking the two copies) rather than re-deriving it, since
	 * this class already owned it first.
	 */
	public static function available(): bool {
		return current_user_can( 'upload_files' ) && null !== Store::get();
	}

	/**
	 * Shared guard for every ajax action, and the one place that reads the
	 * request: verifies its nonce, then that the current user can use the
	 * media library at all, then reads each field an action uses
	 * (`plans/phase_112.md` `112.1d`: the nonce check sits in the same
	 * function as every read, so a reader of this function, or WordPress.org's
	 * scan, sees it). Matches `Brawnbase_Settings_Page::authorize()`'s
	 * two-step guard for its own admin-post handlers. Both refusals call
	 * `wp_die()` under `DOING_AJAX` and never return.
	 *
	 * The upload's `name` goes through `sanitize_file_name()` and its browser
	 * type is kept for `upload_mime_type()`. `tmp_name` is PHP's own path,
	 * which `ajax_upload()` checks with `is_uploaded_file()` (PHP's
	 * upload-provenance check); `wp_check_filetype()` does not apply, since
	 * this plugin never writes the file into `wp-content`. The listing
	 * fields only lose WordPress's slashes and stray markup:
	 * `PaginateAssetsRequest` and `UploadDamAssetRequest` (Phase 4.4)
	 * re-validate every value server-side, the same trust boundary every
	 * other `wp-site`-guarded write already crosses.
	 *
	 * @return array{grant: string, query: array<string, string>, folder_id: string, file: array{name: string, type: string, tmp_name: string, error: int}}
	 */
	private static function verified_request(): array {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'brawnbase' ) ), 403 );
		}

		$query = array();

		foreach ( self::LISTING_QUERY_KEYS as $key ) {
			if ( isset( $_POST[ $key ] ) && '' !== $_POST[ $key ] ) {
				$query[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}

		return array(
			'grant'     => isset( $_POST['grant'] ) ? sanitize_text_field( wp_unslash( $_POST['grant'] ) ) : '',
			'query'     => $query,
			'folder_id' => isset( $_POST['folder_id'] ) ? sanitize_text_field( wp_unslash( $_POST['folder_id'] ) ) : '',
			'file'      => array(
				'name'     => isset( $_FILES['file']['name'] ) && is_string( $_FILES['file']['name'] ) ? sanitize_file_name( $_FILES['file']['name'] ) : '',
				'type'     => isset( $_FILES['file']['type'] ) && is_string( $_FILES['file']['type'] ) ? sanitize_mime_type( $_FILES['file']['type'] ) : '',
				'tmp_name' => isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP's own temp path, checked by is_uploaded_file(); kept by 112.1d's vote.
				'error'    => isset( $_FILES['file']['error'] ) ? (int) $_FILES['file']['error'] : UPLOAD_ERR_NO_FILE,
			),
		);
	}

	/**
	 * `wp_ajax_brawnbase_dam_containment` (`plans/phase_26.md` `26.3d`): a tab
	 * that opens on a remembered pause sends nothing else, so it asks once
	 * whether the pause still holds. The status read keeps the answer
	 * (`Brawnbase_Cloud_Client::status()`): still paused, lifted (refused
	 * outright, so a reconnect), or over. A read that fails keeps what was
	 * remembered, and the tab stays as it is.
	 */
	public static function ajax_containment(): void {
		self::verified_request();

		Brawnbase_Cloud_Client::status();

		wp_send_json_success( self::containment_payload() );
	}

	/**
	 * The paused and reconnect cards as the tab draws them; at most one is
	 * set.
	 *
	 * @return array{paused: array<string, mixed>|null, reconnect: array<string, mixed>|null}
	 */
	private static function containment_payload(): array {
		return array(
			'paused'    => Brawnbase_Containment::paused_view_model(),
			'reconnect' => Brawnbase_Containment::reconnect_view_model( Brawnbase_Settings_Page::page_url() ),
		);
	}

	/**
	 * The shared `is_wp_error() → error/success` tail every ajax handler in
	 * this class ends with — extracted once a fourth call site (this
	 * session's three new handlers, alongside `ajax_upload()`) made it real
	 * duplication rather than a coincidence.
	 *
	 * A paused site's refusal (`plans/phase_26.md` `26.3d`) also carries the
	 * paused card's words as `paused`, so the tab draws the pause in place of
	 * the library, and the JS knows not to re-mint its grant on that 403. A
	 * credential refused outright after a pause is the lift, and carries the
	 * reconnect card's as `reconnect`.
	 *
	 * @param array<string, mixed>|WP_Error $result The cloud call's result.
	 */
	private static function respond( $result ): void {
		if ( is_wp_error( $result ) ) {
			$payload = array( 'message' => $result->get_error_message() );

			if ( Brawnbase_Containment::is_credential_refusal( $result ) ) {
				Brawnbase_Containment::credential_refused();
			}

			Brawnbase_Containment::paused_after( $result );

			wp_send_json_error( array_merge( $payload, array_filter( self::containment_payload() ) ), self::error_status( $result ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * The read grant the JS is currently holding (`verified_request()`'s
	 * `grant`), refusing the request with a 403 if none was presented. The JS always sends one for a listing/
	 * library call (session `12.2c`), so an empty value here means a stale
	 * build or a tampered request, never an expected state. Never falls back
	 * to proceeding grant-free.
	 *
	 * @param string $grant The grant the request carried, or an empty string.
	 */
	private static function require_grant( string $grant ): string {
		if ( '' === $grant ) {
			wp_send_json_error( array( 'message' => __( 'This request needs a current library read grant.', 'brawnbase' ) ), 403 );
		}

		return $grant;
	}

	/**
	 * The HTTP status to answer the browser with for a failed cloud call —
	 * the cloud's own status when the `WP_Error` carries one (e.g. a 403
	 * from a revoked credential), else a generic 502 (this plugin reached
	 * the cloud's front door but got back something it couldn't use, or
	 * never reached it at all).
	 *
	 * @param WP_Error $error The failed cloud call's error.
	 */
	private static function error_status( WP_Error $error ): int {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? ( $data['status'] ?? null ) : null;

		return is_int( $status ) ? $status : 502;
	}
}
