<?php
/**
 * The `wp-site`-guarded MediaLibrary DAM API this plugin's `wp.media` picker
 * tab calls (Phase 4 session 4.10b).
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-cloud-http.php';

/**
 * A sibling to `Brawnbase_Cloud_Client`, not a subclass — same
 * `Brawnbase_Cloud_Http` plumbing, different `wp-site`-guarded API
 * surface (`modules/MediaLibrary/routes.php`'s `api/media-library/*` group,
 * built `4.4`, extended with `folders` in `4.10b`). Every method returns the
 * decoded JSON body on success, or a `WP_Error` on failure — the picker
 * tab's JS-facing ajax handlers (`Brawnbase_Dam_Picker`) own turning
 * that into a JSON error response.
 */
final class Brawnbase_Dam_Cloud_Client {

	use Brawnbase_Cloud_Http;

	/**
	 * The header a presented read grant travels in. Hardcoded rather than
	 * shared with the cloud's `RequireDamReadGrant::HEADER` constant — this
	 * plugin and the Laravel cloud are separate deployables (this one ships
	 * to WordPress.org on its own release cycle) with no shared PHP
	 * namespace to import it from.
	 */
	private const GRANT_HEADER = 'X-Brawnbase-Dam-Grant';

	/** `WpSiteImageCdnController`'s routes. */
	private const IMAGE_CDN_PATH = '/api/media-library/v2/image-cdn';

	/**
	 * The WordPress user attribution a `wp-site`-guarded call carries into the
	 * cloud's audit trail (`DamReadGrantIssuer::issue()`'s `$requestedBy` —
	 * attribution only, never an authorisation input, per that method's own
	 * docblock). Matches the shape the cloud's own tests use as an example
	 * (`wp_user:5 editor`): the numeric id first, since a display name is not
	 * guaranteed unique, then the user's primary role if one is set. Public
	 * (not `Brawnbase_Dam_Picker`-private, its original home) since session
	 * `12.6b`'s {@see Brawnbase_Dam_Importer} needed the identical formatting
	 * for its own `mint_read_grant()` calls — this class is the natural shared
	 * home rather than either caller reaching into the other.
	 */
	public static function requested_by(): string {
		$user = wp_get_current_user();

		if ( 0 === $user->ID ) {
			return '';
		}

		$role = $user->roles[0] ?? '';

		return trim( 'wp_user:' . $user->ID . ( '' !== $role ? ' ' . $role : '' ) );
	}

	/**
	 * Mints a short-lived library read grant for this site (Phase 12.2c) —
	 * the call the picker makes when a human opens the media modal, and
	 * again whenever a held grant is refused as expired/exhausted. Never
	 * cached beyond the JS session that requested it; see
	 * `Brawnbase_Dam_Picker::ajax_mint_grant()`.
	 *
	 * @param string $requested_by The WordPress user attribution for the audit trail — never an authorisation input (`IssueDamReadGrantRequest`'s own docblock).
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{token: string, expiresAt: string, maxLimit: int, defaultLimit: int}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function mint_read_grant( string $requested_by ) {
		return self::http_post_json(
			'/api/media-library/v2/read-grants',
			array( 'requested_by' => $requested_by ),
			201
		);
	}

	/**
	 * One page of the picker's server-driven library listing (Phase 12.2c) —
	 * replaces the retired whole-library `DamPickerAssetsController` response.
	 * `$grant_token` is presented in {@see self::GRANT_HEADER}; the bearer
	 * site credential alone is refused (`RequireDamReadGrant`), matching
	 * `AGENTS.md` § Core Philosophy's ban on trusting a WP box's own
	 * self-signed claim that a human is asking.
	 *
	 * @param string               $grant_token The caller's currently-held read grant.
	 * @param array<string, mixed> $query       `sort`/`kind`/`folder_id`/`search`/`limit`/`cursor` — see `PaginateAssetsRequest`.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{assets: array<int, array<string, mixed>>, nextCursor: ?string, hasMore: bool}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function list_assets_page( string $grant_token, array $query ) {
		return self::http_get(
			'/api/media-library/v2/assets',
			$query,
			200,
			array( self::GRANT_HEADER => $grant_token )
		);
	}

	/**
	 * The picker modal's shell context (Phase 12.2c): every named folder plus
	 * the account's shared storage position. Fetched once per grant, not per
	 * page — see `LibraryContextController`'s own docblock for why folders/
	 * storage don't ride alongside each page of `list_assets_page()`.
	 *
	 * With `$incoming_bytes`, the storage summary also answers `incomingFits`:
	 * whether a batch that size would be admitted now (`plans/phase_85.md`
	 * `85.4p`). A cloud before then ignores the argument and sends no answer.
	 *
	 * @param string   $grant_token    The caller's currently-held read grant.
	 * @param int|null $incoming_bytes A batch's size to ask about, or null for the summary alone.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{folders: array<int, array<string, mixed>>, storage: array<string, mixed>}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function library_context( string $grant_token, ?int $incoming_bytes = null ) {
		return self::http_get(
			'/api/media-library/v2/library',
			null === $incoming_bytes ? array() : array( 'incomingBytes' => $incoming_bytes ),
			200,
			array( self::GRANT_HEADER => $grant_token )
		);
	}

	/**
	 * Uploads a file straight into the connected workspace's DAM library,
	 * matching `DamPickerUploadController`'s `multipart/form-data` contract
	 * (`file` required, `folder_id`/`checksum` optional).
	 *
	 * @param string      $tmp_path    Local path to the uploaded file's contents (a PHP upload tmp file, or a copy-mode import's own temp read of an existing attachment — {@see Brawnbase_Dam_Importer}).
	 * @param string      $filename    The original client filename.
	 * @param string      $mime_type   The file's MIME type.
	 * @param string|null $folder_id   The destination folder id, or null for the library root.
	 * @param string|null $checksum    Session `12.6b` — a lower-case hex SHA-256 digest of `$tmp_path`'s contents, or null. Only the copy-mode importer ever supplies one; the picker's own upload button (this class's only other caller) never has, and never should — see `UploadDamAssetRequest`'s own docblock for what the cloud does with it.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function upload_asset( string $tmp_path, string $filename, string $mime_type, ?string $folder_id, ?string $checksum = null ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local PHP upload tmp file, not a remote URL; wp_remote_get() doesn't apply here.
		$contents = file_get_contents( $tmp_path );

		if ( false === $contents ) {
			return new WP_Error( 'brawnbase_dam_upload_unreadable', __( 'Could not read the selected file.', 'brawnbase' ) );
		}

		$fields = array();

		if ( null !== $folder_id ) {
			$fields['folder_id'] = $folder_id;
		}

		if ( null !== $checksum ) {
			$fields['checksum'] = $checksum;
		}

		return self::http_post_multipart(
			'/api/media-library/assets',
			array(
				'name'     => 'file',
				'filename' => $filename,
				'mime'     => $mime_type,
			),
			$contents,
			$fields,
			201
		);
	}

	/**
	 * Reads what this site's images should serve (`docs/adr/0083` Amendment
	 * 2). `Brawnbase_Dam_Delivery`'s WP-Cron refresh is the only caller; it
	 * holds no read grant, because no person is there to ask for one, and the
	 * route answers only for ids the site already holds.
	 *
	 * @param array<int, string> $ids Ids read from image URLs on this site.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function asset_delivery( array $ids ) {
		return self::http_post_json(
			'/api/media-library/v2/assets/delivery',
			array( 'ids' => array_values( $ids ) ),
			200
		);
	}

	/**
	 * Where this site stands on the Image CDN (`docs/adr/0083` Amendments 3 to
	 * 5). Whether a plan carries it is the cloud's to say, on every call.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function image_cdn() {
		return self::http_get( self::IMAGE_CDN_PATH );
	}

	/**
	 * Turns the Image CDN on. The plugin names a path on its own host and never
	 * a host (rule 2).
	 *
	 * @param string $uploads_path Where uploads sit on this site's host.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function turn_on_image_cdn( string $uploads_path ) {
		return self::http_post_json( self::IMAGE_CDN_PATH, array( 'uploads_path' => $uploads_path ), 200 );
	}

	/**
	 * Turns the Image CDN off. Open to a paused site, as a deletion is: these
	 * stop things.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function turn_off_image_cdn() {
		return self::http_delete( self::IMAGE_CDN_PATH );
	}

	/**
	 * Switches hotlink protection (`plans/phase_74.md` `74.3m`): this site's
	 * own, and nothing else. The other sites allowed to show its images are
	 * set in Billing, and the cloud keeps them.
	 *
	 * @param bool $on Whether to refuse images embedded on other websites.
	 * @return array<string, mixed>|WP_Error The Image CDN's state, drawn again.
	 */
	public static function switch_image_cdn_hotlink( bool $on ) {
		return self::http_put_json( self::IMAGE_CDN_PATH . '/hotlink', array( 'on' => $on ) );
	}

	/**
	 * Reports files this site deleted, so every size of each goes too (rule 8).
	 *
	 * @param array<int, string> $paths Paths beneath the uploads folder.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function image_cdn_deleted_files( array $paths ) {
		return self::http_post_json( self::IMAGE_CDN_PATH . '/deleted-files', array( 'paths' => array_values( $paths ) ), 202 );
	}

	/**
	 * Reports which Brawnbase asset ids this site newly references and
	 * which it no longer does (Phase 4 session `4.10c` part 4) —
	 * `Brawnbase_Dam_Usage_Scanner`'s `save_post`/post-deletion
	 * reconciliation is the only caller. Write-only: matching
	 * `WpSiteReconcileAssetUsageController`'s own docblock, the decoded
	 * response never carries usage or site data back to this semi-trusted
	 * client, so there is nothing here to expose to picker-tab JS the way
	 * `list_assets_page()`'s result is.
	 *
	 * @param array<int, string> $add    Asset ids newly referenced.
	 * @param array<int, string> $remove Asset ids no longer referenced anywhere on this site.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function reconcile_usage( array $add, array $remove ) {
		return self::http_post_json(
			'/api/media-library/assets/usage',
			array(
				'add'    => array_values( $add ),
				'remove' => array_values( $remove ),
			),
			200
		);
	}

	/**
	 * GET /api/media-library/assets/usage: a page of the asset ids the cloud
	 * holds as used on this site, in order, and the `after` of the next page
	 * (null on the last).
	 *
	 * @param string $after The last id already read, or '' to start.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function reported_usage( string $after ) {
		return self::http_get( '/api/media-library/assets/usage', '' === $after ? array() : array( 'after' => $after ) );
	}
}
