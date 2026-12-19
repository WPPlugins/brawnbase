<?php
/**
 * Copy-mode WP→DAM import (Phase 12 session `12.6b`, `docs/adr/0026` §A).
 *
 * @package Brawnbase
 */

declare(strict_types=1);

use Brawnbase\Connection\Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-byte-size.php';

/**
 * The two approved surfaces (`docs/adr/0026` § Consequences) for copying an
 * EXISTING WordPress media attachment into the connected workspace's DAM
 * library: a bulk action on the Media Library list view, and a per-attachment
 * button in the attachment detail pane (`attachment_fields_to_edit` — the
 * same WP core extension point that backs both the classic Edit Media screen
 * and the `wp.media` grid modal's own details form, so one field covers
 * both contexts).
 *
 * **Copy only — this never modifies or deletes the WordPress original**, and
 * never reads anything but the attachment's ORIGINAL file
 * (`get_attached_file()`, never a generated thumbnail size). Offload
 * (delete-from-WP) is deliberately not built here; see `docs/adr/0026` §A.
 *
 * **Reuses the already-shipped `POST /api/media-library/assets` endpoint**
 * (`Brawnbase_Dam_Cloud_Client::upload_asset()`, session 4.4/4.10b) — no new
 * cloud endpoint, per `docs/adr/0026`'s own Consequences. Idempotency is a
 * checksum, not the WP attachment id (`assets_workspace_checksum_unique`'s
 * own migration docblock explains why an attachment id is not a portable
 * dedup key), so a re-import of an already-imported file is a no-op both
 * locally (`self::META_ASSET_ID` postmeta, checked before any cloud call at
 * all) and cloud-side (`EloquentAssetLibrary::store()`'s own checksum lookup,
 * which catches the case where the SAME bytes reach the cloud under a
 * DIFFERENT attachment id — two WP attachments can share identical content,
 * e.g. the same image uploaded twice).
 *
 * **Cap pre-flight, matching backups' own "whole batch or nothing"
 * contract** (`docs/adr/0023` §B, `AssetUploadCapacityGate`'s identical
 * precedent on the dashboard's own multi-file upload) — {@see
 * self::would_fit_batch()} sums the local file sizes of everything a batch
 * would actually upload and compares against the workspace's live storage
 * summary (`Brawnbase_Dam_Cloud_Client::library_context()`, the SAME call the
 * `wp.media` picker tab already makes for its own storage card — no new
 * cloud endpoint here either) BEFORE a single byte leaves this site. A batch
 * that will not fit is refused in full, with the reason shown up front —
 * never a partial import that stops silently halfway. That pre-flight is
 * advisory against a concurrent write from elsewhere (another upload
 * finishing between the check and this batch's own uploads); the cloud's own
 * per-file `AssetUploadCapacityGate` inside `DamPickerUploadController`
 * remains the authoritative backstop for that narrow residual case, exactly
 * as `SiteBackupCapacityGate`'s own docblock describes for backups.
 *
 * **A pre-flight lookup failure (network, a stale connection) fails OPEN,
 * deliberately** — {@see self::would_fit_batch()} proceeds with the import
 * rather than refusing outright, mirroring `AssetUploadCapacityGate`'s own
 * "an unresolvable account is our data problem, not a customer's over-use"
 * reasoning. The cloud's per-file cap check is still there as the real
 * backstop in that residual case.
 */
final class Brawnbase_Dam_Importer {

	private const NONCE_ACTION = 'brawnbase_dam_import';

	/**
	 * The nonce the bulk action's redirect carries in `brawnbase_dam_import`,
	 * which the notice checks before it reads this user's result
	 * (`plans/phase_112.md` `112.1d`).
	 */
	private const NOTICE_NONCE_ACTION = 'brawnbase_dam_import_notice';

	/**
	 * Mirrors `medialibrary.max_files_per_upload`'s own reasoning
	 * (`UploadDamAssetsRequest`, session 4.9): the bulk-action handler runs
	 * synchronously inside one admin request (WP core's own
	 * `handle_bulk_actions-{screen}` contract gives no queued-job seam), so
	 * an unbounded selection risks a gateway/`max_execution_time` timeout
	 * mid-batch — which for THIS feature would be worse than a slow request,
	 * since a timeout mid-loop is exactly the silent partial import this
	 * class's own docblock promises never happens. Refusing the whole batch
	 * above this ceiling keeps that promise; it does not process the first N
	 * and drop the rest.
	 *
	 * **This ceiling is sized for upload/HTTP time alone — it does not budget
	 * for `hash_file('sha256', ...)`'s own cost** (`/code-review high`
	 * finding): every candidate file is read and hashed once, synchronously,
	 * before any upload begins. On large originals (video, RAW/high-res
	 * photos) on slow shared hosting, 20 full-file hashes could themselves
	 * approach the same timeout this constant exists to avoid. Not tightened
	 * here without real profiling data on what hashing actually costs on
	 * representative hosting — logged as a concrete revisit trigger for the
	 * next session that touches this constant, not guessed at now.
	 */
	private const MAX_BULK_BATCH_SIZE = 20;

	/** Points this attachment at the Brawnbase asset it was copied to, or is absent if never imported. */
	private const META_ASSET_ID = '_brawnbase_dam_asset_id';

	/** The checksum this attachment was imported under — diagnostic only; {@see self::META_ASSET_ID}'s presence is what "already imported" actually checks. */
	private const META_CHECKSUM = '_brawnbase_dam_checksum';

	/**
	 * Registers every hook this feature needs. Called from
	 * `Brawnbase_Plugin::boot()`'s existing `is_admin()` block, alongside
	 * `Brawnbase_Dam_Picker::register()` — this feature is exactly as
	 * admin-only as that one.
	 */
	public static function register(): void {
		add_filter( 'bulk_actions-upload', array( __CLASS__, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-upload', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'render_bulk_action_notice' ) );

		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'add_attachment_field' ), 10, 2 );

		add_filter( 'manage_upload_columns', array( __CLASS__, 'register_list_column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'render_list_column' ), 10, 2 );

		add_action( 'wp_ajax_brawnbase_dam_import_attachment', array( __CLASS__, 'ajax_import_attachment' ) );

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		// The button is drawn wherever WordPress draws an attachment's fields:
		// in every media window, not only Media → Library's (`105.9p`).
		add_action( 'wp_enqueue_media', array( __CLASS__, 'enqueue_for_media_window' ) );
	}

	/**
	 * `bulk_actions-upload` — adds the action label, only when this site is
	 * connected and the current user can upload. Skipped entirely rather than
	 * shown-then-refused: a disconnected site's Media Library should not
	 * advertise an action that can never succeed.
	 *
	 * @param array<string, string> $bulk_actions The list table's own registered bulk actions.
	 * @return array<string, string>
	 */
	public static function register_bulk_action( array $bulk_actions ): array {
		if ( ! self::available() ) {
			return $bulk_actions;
		}

		$bulk_actions['brawnbase_dam_import'] = __( 'Copy to Brawnbase Library', 'brawnbase' );

		return $bulk_actions;
	}

	/**
	 * `handle_bulk_actions-upload` — WP core has already verified this
	 * request's own `_wpnonce` (the `bulk-media` action) before this filter
	 * ever fires (`WP_List_Table::current_action()`'s own dispatch inside
	 * `wp-admin/upload.php`), so there is no second nonce to check here —
	 * only the same capability/connection guard every other entry point in
	 * this class applies.
	 *
	 * @param string                 $redirect_to The list table's own redirect target.
	 * @param string                 $doaction    The bulk action key that was submitted.
	 * @param array<int, int|string> $post_ids The selected attachment ids.
	 */
	public static function handle_bulk_action( string $redirect_to, string $doaction, array $post_ids ): string {
		if ( 'brawnbase_dam_import' !== $doaction || ! self::available() ) {
			return $redirect_to;
		}

		if ( count( $post_ids ) > self::MAX_BULK_BATCH_SIZE ) {
			self::store_result_transient(
				array(
					'refused' => sprintf(
					/* translators: %d: maximum number of attachments per import batch. */
						esc_html__( 'Select %d attachments or fewer per import, then run it again for the rest.', 'brawnbase' ),
						self::MAX_BULK_BATCH_SIZE
					),
				)
			);

			return add_query_arg( 'brawnbase_dam_import', wp_create_nonce( self::NOTICE_NONCE_ACTION ), $redirect_to );
		}

		self::store_result_transient( self::import_batch( array_map( 'absint', $post_ids ) ) );

		return add_query_arg( 'brawnbase_dam_import', wp_create_nonce( self::NOTICE_NONCE_ACTION ), $redirect_to );
	}

	/**
	 * `admin_notices` — reads back this user's own just-stored batch result
	 * (never the query string itself, which carries only the redirect's
	 * nonce) and renders it once. `delete_transient()` runs on every page
	 * load whose nonce checks, so a replayed URL shows nothing rather than a
	 * second, wrong notice.
	 */
	public static function render_bulk_action_notice(): void {
		$screen = get_current_screen();

		if ( ! $screen || 'upload' !== $screen->id ) {
			return;
		}

		if ( ! isset( $_GET['brawnbase_dam_import'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['brawnbase_dam_import'] ) ), self::NOTICE_NONCE_ACTION ) ) {
			return;
		}

		$results = get_transient( self::transient_key() );
		delete_transient( self::transient_key() );

		if ( ! is_array( $results ) ) {
			return;
		}

		if ( isset( $results['refused'] ) && is_string( $results['refused'] ) ) {
			// The one deliberately-constructed message that may carry an
			// `<a href>` (the cap-reached refusal's link to billing) — built
			// entirely by this class from `esc_url()`-escaped/translated
			// parts, never from unescaped user or cloud input, so
			// `wp_kses_post()` here allows the link through without opening
			// this notice to arbitrary markup.
			printf( '<div class="notice notice-error"><p>%s</p></div>', wp_kses_post( $results['refused'] ) );

			return;
		}

		$items = is_array( $results['items'] ?? null ) ? $results['items'] : array();

		if ( array() === $items ) {
			return;
		}

		$imported = 0;
		$already  = 0;
		$failed   = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			switch ( $item['status'] ?? '' ) {
				case 'imported':
					++$imported;
					break;
				case 'already_imported':
					++$already;
					break;
				default:
					$failed[] = $item;
			}
		}

		$notice_class = array() === $failed ? 'notice-success' : 'notice-warning';

		echo '<div class="notice ' . esc_attr( $notice_class ) . '"><p>';
		printf(
			/* translators: 1: number of attachments copied. 2: number already in the library. 3: number that failed. */
			esc_html__( 'Brawnbase import: %1$d copied, %2$d already in your library, %3$d failed.', 'brawnbase' ),
			(int) $imported,
			(int) $already,
			count( $failed )
		);
		echo '</p>';

		if ( array() !== $failed ) {
			echo '<ul style="list-style:disc;margin-left:1.5em;">';
			foreach ( $failed as $item ) {
				printf(
					'<li>%s — %s</li>',
					esc_html( (string) ( $item['filename'] ?? '' ) ),
					esc_html( (string) ( $item['message'] ?? '' ) )
				);
			}
			echo '</ul>';
		}

		echo '</div>';
	}

	/**
	 * `attachment_fields_to_edit` — the second approved surface. Backs BOTH
	 * the classic Edit Media screen and the `wp.media` grid modal's own
	 * "Attachment Details" compat form (WP core routes both through this one
	 * filter via `get_media_item()`), so this single field covers both
	 * contexts with no separate Backbone view of its own.
	 *
	 * @param array<string, array<string, mixed>> $form_fields The compat form's existing fields.
	 * @param WP_Post                             $post        The attachment being edited.
	 * @return array<string, array<string, mixed>>
	 */
	public static function add_attachment_field( array $form_fields, WP_Post $post ): array {
		if ( ! self::available() || 'attachment' !== $post->post_type ) {
			return $form_fields;
		}

		$asset_id = get_post_meta( $post->ID, self::META_ASSET_ID, true );

		if ( is_string( $asset_id ) && '' !== $asset_id ) {
			$html = '<span class="brawnbase-dam-import-status is-done">'
				. esc_html__( 'Already in your Brawnbase library', 'brawnbase' )
				. '</span>';
		} else {
			$html = sprintf(
				'<div class="brawnbase-dam-import-field"><button type="button" class="button brawnbase-dam-import-button" data-attachment-id="%d">%s</button><span class="brawnbase-dam-import-status"></span></div>',
				(int) $post->ID,
				esc_html__( 'Copy to Brawnbase Library', 'brawnbase' )
			);
		}

		$form_fields['brawnbase_dam_import'] = array(
			'label' => __( 'Brawnbase', 'brawnbase' ),
			'input' => 'html',
			'html'  => $html,
		);

		return $form_fields;
	}

	/**
	 * `manage_upload_columns` — the list-view legibility half of "surface
	 * already-imported state in both surfaces" (`plans/phase_12.md` `12.6b`):
	 * a bulk action has no per-row affordance of its own, so this column is
	 * what makes already-imported rows visible before the user ever runs it.
	 *
	 * @param array<string, string> $columns The list table's existing columns.
	 * @return array<string, string>
	 */
	public static function register_list_column( array $columns ): array {
		if ( ! self::available() ) {
			return $columns;
		}

		$columns['brawnbase_dam'] = __( 'Brawnbase', 'brawnbase' );

		return $columns;
	}

	/**
	 * `manage_media_custom_column` — the per-row cell for {@see
	 * self::register_list_column()}'s column.
	 *
	 * @param string $column_name    The column WP is currently rendering.
	 * @param int    $attachment_id  The row's attachment id.
	 */
	public static function render_list_column( string $column_name, int $attachment_id ): void {
		if ( 'brawnbase_dam' !== $column_name ) {
			return;
		}

		$asset_id = get_post_meta( $attachment_id, self::META_ASSET_ID, true );

		if ( is_string( $asset_id ) && '' !== $asset_id ) {
			printf(
				'<span class="brawnbase-dam-import-badge is-done" title="%s">%s</span>',
				esc_attr__( 'Already copied to your Brawnbase library', 'brawnbase' ),
				'&#10003;'
			);

			return;
		}

		echo '<span class="brawnbase-dam-import-badge is-muted">&#8212;</span>';
	}

	/**
	 * `wp_ajax_brawnbase_dam_import_attachment` — the per-attachment button's
	 * endpoint. Runs the SAME `import_batch()` core the bulk handler does,
	 * over a single-element batch, so the cap pre-flight and the dedup logic
	 * never diverge between the two surfaces.
	 *
	 * **The nonce+capability+403-JSON shape below parallels
	 * `Brawnbase_Dam_Picker::authorize()`, deliberately left un-merged
	 * (`/code-review high` finding, considered and rejected).** The two are
	 * not actually equivalent: `authorize()` checks capability alone,
	 * trusting that its own ajax actions are only ever reachable after
	 * `enqueue_assets()` already gated the JS that calls them on `available()`
	 * (capability AND connection). This handler is reached from a button
	 * rendered by `attachment_fields_to_edit`, on the SAME two-part gate at
	 * render time — but a direct ajax POST could still arrive after the site
	 * disconnects mid-session, so re-checking `available()` here (not just
	 * capability) is intentionally MORE defensive than the picker's own
	 * check, not an accidental fork of it. Weakening this to match
	 * `authorize()`, or widening `authorize()` to match this, is a real
	 * behavior change to picker code this session doesn't own — logged as a
	 * unification opportunity, not made here.
	 */
	public static function ajax_import_attachment(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! self::available() ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'brawnbase' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$attachment_id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;

		if ( 0 === $attachment_id || 'attachment' !== get_post_type( $attachment_id ) ) {
			wp_send_json_error( array( 'message' => __( 'That attachment could not be found.', 'brawnbase' ) ), 404 );
		}

		// A refusal, not a failed copy: `import_batch()` reports it as a failed
		// item, which this would answer 502 (`plans/phase_105.md` `105.9ak`).
		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to copy this file.', 'brawnbase' ) ), 403 );
		}

		$results = self::import_batch( array( $attachment_id ) );

		if ( isset( $results['refused'] ) ) {
			wp_send_json_error( array( 'message' => wp_strip_all_tags( $results['refused'] ) ), 422 );
		}

		$item = $results['items'][ $attachment_id ] ?? null;

		if ( null === $item || 'failed' === $item['status'] ) {
			$message = null !== $item && '' !== $item['message']
				? $item['message']
				: __( 'Could not copy that file. Please try again.', 'brawnbase' );

			wp_send_json_error( array( 'message' => $message ), 502 );
		}

		wp_send_json_success(
			array(
				'alreadyImported' => 'already_imported' === $item['status'],
			)
		);
	}

	/**
	 * `admin_enqueue_scripts` — on Media → Library and the Edit Media screen,
	 * only when this site is connected and the user can upload, matching
	 * `Brawnbase_Dam_Picker::enqueue_assets()`'s identical gate.
	 *
	 * **Wherever the button is drawn (`plans/phase_105.md` `105.9p`).** The
	 * button comes from `attachment_fields_to_edit`, which WordPress draws on
	 * Media → Library, the Edit Media screen and in every media window an
	 * editor opens; this loaded only on Media → Library, so on brawnbase.site
	 * the button on the other two sent nothing when clicked.
	 * {@see self::enqueue_for_media_window()} covers the media windows.
	 */
	public static function enqueue_assets(): void {
		$screen = get_current_screen();

		if ( ! $screen || ! in_array( $screen->id, array( 'upload', 'attachment' ), true ) ) {
			return;
		}

		self::enqueue();
	}

	/**
	 * `wp_enqueue_media` — any admin screen that opens a media window, the
	 * block editor's included. See {@see self::enqueue_assets()}.
	 */
	public static function enqueue_for_media_window(): void {
		if ( is_admin() ) {
			self::enqueue();
		}
	}

	/**
	 * The importer's script and style, once per request, behind the same
	 * connected/can-upload gate as the button itself.
	 */
	private static function enqueue(): void {
		if ( wp_script_is( 'brawnbase-dam-importer', 'enqueued' ) || ! self::available() ) {
			return;
		}

		wp_register_style(
			'brawnbase-brand-tokens',
			BRAWNBASE_URL . 'assets/css/brand-tokens.css',
			array(),
			BRAWNBASE_VERSION
		);

		wp_enqueue_style(
			'brawnbase-dam-importer',
			BRAWNBASE_URL . 'assets/css/dam-importer.css',
			array( 'brawnbase-brand-tokens' ),
			BRAWNBASE_VERSION
		);

		wp_enqueue_script(
			'brawnbase-dam-importer',
			BRAWNBASE_URL . 'assets/js/dam-importer.js',
			array(),
			BRAWNBASE_VERSION,
			true
		);

		wp_localize_script(
			'brawnbase-dam-importer',
			'brawnbaseDamImporter',
			array(
				'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
				'nonce'                => wp_create_nonce( self::NONCE_ACTION ),
				'importingLabel'       => __( 'Copying…', 'brawnbase' ),
				'importedLabel'        => __( 'Copied to your Brawnbase library', 'brawnbase' ),
				'alreadyImportedLabel' => __( 'Already in your Brawnbase library', 'brawnbase' ),
				'errorLabel'           => __( 'Could not copy that file. Please try again.', 'brawnbase' ),
			)
		);
	}

	/**
	 * The shared core both surfaces call: partitions `$attachment_ids` into
	 * already-imported / unreadable / importable, pre-flights the importable
	 * set's total size against the workspace's live storage allowance, and —
	 * only if it fits — imports each one.
	 *
	 * Checksums are computed HERE, once, up front — rather than inside
	 * {@see self::import_one()} — so {@see self::would_fit_batch()} can see
	 * them too (`/code-review high` finding): two attachments selected in
	 * the SAME batch can share identical bytes (the same image uploaded
	 * twice), in which case only the first upload actually writes anything —
	 * the second dedupes against it cloud-side for free. Summing both files'
	 * full size against the allowance would overstate what this batch will
	 * actually cost and could refuse a batch that would, in truth, fit.
	 *
	 * @param array<int, int> $attachment_ids The candidate attachment ids selected by either surface.
	 * @return array{items: array<int, array{status: string, filename: string, message: string}>, refused?: string}
	 */
	private static function import_batch( array $attachment_ids ): array {
		$items            = array();
		$importable_paths = array();
		$checksums        = array();

		foreach ( $attachment_ids as $attachment_id ) {
			if ( 'attachment' !== get_post_type( $attachment_id ) ) {
				$items[ $attachment_id ] = self::result( 'failed', '', __( 'Not a media attachment.', 'brawnbase' ) );
				continue;
			}

			$filename = wp_basename( (string) get_attached_file( $attachment_id ) );

			// `upload_files` lets an Author open the media library, not change
			// another person's file; copying one marks it with the asset's id,
			// so each file needs the right to edit it (`12.11`'s security pass).
			if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
				$items[ $attachment_id ] = self::result( 'failed', $filename, __( 'You do not have permission to copy this file.', 'brawnbase' ) );
				continue;
			}

			$existing_asset_id = get_post_meta( $attachment_id, self::META_ASSET_ID, true );

			if ( is_string( $existing_asset_id ) && '' !== $existing_asset_id ) {
				$items[ $attachment_id ] = self::result( 'already_imported', $filename, '' );
				continue;
			}

			$path = get_attached_file( $attachment_id );

			if ( false === $path || ! is_readable( $path ) ) {
				$items[ $attachment_id ] = self::result(
					'failed',
					$filename,
					__( 'The original file could not be read from this server.', 'brawnbase' )
				);
				continue;
			}

			$checksum = hash_file( 'sha256', $path );

			if ( false === $checksum ) {
				$items[ $attachment_id ] = self::result( 'failed', $filename, __( 'Could not read this file to import it.', 'brawnbase' ) );
				continue;
			}

			$importable_paths[ $attachment_id ] = $path;
			$checksums[ $attachment_id ]        = $checksum;
		}

		if ( array() === $importable_paths ) {
			return array( 'items' => $items );
		}

		$fit = self::would_fit_batch( $importable_paths, $checksums );

		if ( is_wp_error( $fit ) ) {
			return array(
				'items'   => $items,
				'refused' => $fit->get_error_message(),
			);
		}

		foreach ( $importable_paths as $attachment_id => $path ) {
			$items[ $attachment_id ] = self::import_one( $attachment_id, $path, $checksums[ $attachment_id ] );
		}

		return array( 'items' => $items );
	}

	/**
	 * Imports one attachment's original file — uploads it under its
	 * already-computed checksum, and records the result locally so a future
	 * call sees it via {@see self::import_batch()}'s own fast,
	 * cloud-call-free postmeta check.
	 *
	 * @param int    $attachment_id The attachment being imported.
	 * @param string $path          Its original file's local path (never a generated size).
	 * @param string $checksum      Its SHA-256 digest, already computed by {@see self::import_batch()}.
	 * @return array{status: string, filename: string, message: string}
	 */
	private static function import_one( int $attachment_id, string $path, string $checksum ): array {
		$filename = wp_basename( $path );

		$mime_type = (string) get_post_mime_type( $attachment_id );

		$result = Brawnbase_Dam_Cloud_Client::upload_asset(
			$path,
			$filename,
			'' !== $mime_type ? $mime_type : 'application/octet-stream',
			null,
			$checksum
		);

		if ( is_wp_error( $result ) ) {
			return self::result( 'failed', $filename, Brawnbase_Containment::explain( $result ) );
		}

		$asset    = is_array( $result['asset'] ?? null ) ? $result['asset'] : array();
		$asset_id = is_string( $asset['id'] ?? null ) ? $asset['id'] : '';

		if ( '' === $asset_id ) {
			return self::result( 'failed', $filename, __( 'Brawnbase did not return the imported asset.', 'brawnbase' ) );
		}

		// Written regardless of whether THIS request created a new asset or
		// matched an existing one under a different attachment id — either
		// way, THIS attachment now has a known Brawnbase asset, and the next
		// click on it must take the fast, cloud-call-free path above.
		update_post_meta( $attachment_id, self::META_ASSET_ID, $asset_id );
		update_post_meta( $attachment_id, self::META_CHECKSUM, $checksum );

		$already_imported = ! empty( $result['alreadyImported'] );

		return self::result( $already_imported ? 'already_imported' : 'imported', $filename, '' );
	}

	/**
	 * Whether `$paths`' combined size still fits the workspace's storage
	 * allowance, using the SAME storage summary the `wp.media` picker tab's
	 * own header already fetches (`Brawnbase_Dam_Cloud_Client::
	 * library_context()`), asked about this batch's size (`85.4p`) — no new
	 * cloud endpoint, per `docs/adr/0026`.
	 *
	 * @param array<int, string> $paths     Attachment id => local file path, for everything this batch would actually upload.
	 * @param array<int, string> $checksums Attachment id => SHA-256 digest, same keys as `$paths` — used to dedupe identical bytes WITHIN this batch before summing (see the loop's own comment for what this does and does not catch).
	 */
	private static function would_fit_batch( array $paths, array $checksums ): true|WP_Error {
		$total_bytes      = 0;
		$counted_checksum = array();

		foreach ( $paths as $attachment_id => $path ) {
			$checksum = $checksums[ $attachment_id ] ?? null;

			// Two attachments in the SAME batch sharing identical bytes
			// dedupe against EACH OTHER cloud-side — only the first upload
			// actually writes anything. Counting both full sizes here would
			// overstate this batch's real cost and could refuse a batch that
			// would, in truth, fit (`/code-review high` finding).
			//
			// What this does NOT catch: a checksum that already exists in
			// the cloud under a DIFFERENT attachment id — imported by an
			// earlier batch, the picker's own upload button, or another site
			// in the same workspace. Seeing that would need a way to ask the
			// cloud "do you already have this checksum" for the whole batch
			// up front, which is a new cloud endpoint — deliberately not
			// built here, per `docs/adr/0026`'s "no new cloud endpoint"
			// scope for this session. The estimate can therefore still
			// OVER-refuse in that narrower cross-batch case; it can never
			// UNDER-refuse, and the cloud's own per-file cap check
			// (`AssetUploadCapacityGate` inside `DamPickerUploadController`)
			// remains the authoritative backstop either way.
			if ( null !== $checksum && isset( $counted_checksum[ $checksum ] ) ) {
				continue;
			}

			if ( null !== $checksum ) {
				$counted_checksum[ $checksum ] = true;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a size this pre-flight can't read is dropped from the estimate rather than aborting the whole check; the per-file read in import_one() surfaces the real failure for that file.
			$size = @filesize( $path );

			if ( false !== $size ) {
				$total_bytes += $size;
			}
		}

		$grant = Brawnbase_Dam_Cloud_Client::mint_read_grant( Brawnbase_Dam_Cloud_Client::requested_by() );

		// A paused site (`plans/phase_26.md` `26.3d`) refuses the whole batch
		// once, in the pause's own words, rather than failing every file on
		// the cloud's generic refusal below.
		if ( Brawnbase_Containment::is_pause_refusal( $grant ) ) {
			// Escaped: `render_bulk_action_notice()` passes `refused` through
			// `wp_kses_post()`, which only plugin-built markup may reach.
			return new WP_Error( 'brawnbase_paused', esc_html( Brawnbase_Containment::explain( $grant ) ) );
		}

		if ( is_wp_error( $grant ) ) {
			return true;
		}

		$token = is_string( $grant['token'] ?? null ) ? $grant['token'] : '';

		if ( '' === $token ) {
			return true;
		}

		$context = Brawnbase_Dam_Cloud_Client::library_context( $token, $total_bytes );

		if ( is_wp_error( $context ) ) {
			return true;
		}

		return self::fits_storage( is_array( $context['storage'] ?? null ) ? $context['storage'] : array(), $total_bytes );
	}

	/**
	 * Whether `$total_bytes` more fits the storage summary the cloud sent
	 * (`usedBytes`/`capBytes`/`billedByUsage`, the envelope
	 * `Brawnbase_Settings_Page::backup_view_model()` also reads, plus
	 * `incomingFits` for this batch).
	 *
	 * The cloud's own answer decides when it sends one (`plans/phase_85.md`
	 * `85.4p`): an account billed by usage stores past its allowance up to the
	 * monthly cap it chose, which only the cloud can price, so the batch is
	 * still refused whole and up front rather than file by file once the cap
	 * is reached. A cloud too old to answer is compared against the allowance,
	 * the check this always made, unless it says the account is billed by
	 * usage: then the per-file check decides, rather than refusing what the
	 * cloud would admit.
	 *
	 * @param array<string, mixed> $storage     The cloud's storage summary.
	 * @param int                  $total_bytes This batch's estimated size.
	 */
	private static function fits_storage( array $storage, int $total_bytes ): true|WP_Error {
		$used            = (int) ( $storage['usedBytes'] ?? 0 );
		$cap             = $storage['capBytes'] ?? null;
		$billed_by_usage = true === ( $storage['billedByUsage'] ?? false );
		$fits            = $storage['incomingFits'] ?? null;

		if ( ! is_bool( $fits ) ) {
			$fits = ! is_int( $cap ) || $billed_by_usage || ( $used + $total_bytes ) <= $cap;
		}

		if ( $fits ) {
			return true;
		}

		$url = esc_url( untrailingslashit( BRAWNBASE_API_BASE ) . Brawnbase_Settings_Page::STORAGE_BILLING_PATH );

		if ( $billed_by_usage ) {
			return new WP_Error(
				'brawnbase_dam_import_cap_reached',
				sprintf(
					/* translators: 1: this import's total size. 2: URL to the dashboard's storage billing. */
					__( 'This import (%1$s) would take your storage past the monthly spending cap you set — nothing was imported. Free up space or <a href="%2$s">raise your cap</a>, then try again.', 'brawnbase' ),
					Brawnbase_Byte_Size::label( $total_bytes ),
					$url
				)
			);
		}

		return new WP_Error(
			'brawnbase_dam_import_cap_reached',
			is_int( $cap )
				? sprintf(
					/* translators: 1: this import's total size. 2: storage used so far. 3: storage allowance. 4: URL to the dashboard's storage billing. */
					__( 'This import (%1$s) would exceed your storage allowance (%2$s of %3$s used) — nothing was imported. Free up space or <a href="%4$s">store more than your plan includes</a>, then try again.', 'brawnbase' ),
					Brawnbase_Byte_Size::label( $total_bytes ),
					Brawnbase_Byte_Size::label( $used ),
					Brawnbase_Byte_Size::label( $cap ),
					$url
				)
				: sprintf(
					/* translators: 1: this import's total size. 2: URL to the dashboard's storage billing. */
					__( 'This import (%1$s) would exceed your storage — nothing was imported. Free up space or <a href="%2$s">store more than your plan includes</a>, then try again.', 'brawnbase' ),
					Brawnbase_Byte_Size::label( $total_bytes ),
					$url
				)
		);
	}

	/**
	 * Builds one {@see self::import_batch()} result entry.
	 *
	 * @param string $status   `imported`|`already_imported`|`failed`.
	 * @param string $filename The attachment's own filename, for the batch notice.
	 * @param string $message  A failure reason, or `''` for a success.
	 * @return array{status: string, filename: string, message: string}
	 */
	private static function result( string $status, string $filename, string $message ): array {
		return array(
			'status'   => $status,
			'filename' => $filename,
			'message'  => $message,
		);
	}

	/**
	 * Stashes one batch's result for {@see self::render_bulk_action_notice()} to read back and delete on the next page load.
	 *
	 * **Parallels `Brawnbase_Settings_Page`'s own `redirect_with_notice()`/
	 * `consume_flash()`/`flash_key()` (`/code-review high` finding,
	 * considered and rejected as a merge target).** Both are "per-user
	 * transient, read-once-and-delete" — but that class's version always
	 * redirects to its OWN fixed settings-page URL and stores a single plain
	 * STRING message, while this one stores a structured `{items, refused?}`
	 * payload and never redirects at all (WP core's own bulk-action handling
	 * already owns the redirect here). Genuinely unifying the two would mean
	 * generalising `Brawnbase_Settings_Page`'s methods to take an arbitrary
	 * payload shape and an optional redirect target — a real change to
	 * shipped, already-tested code this session doesn't own, for a reuse
	 * payoff (a shared 4-line read/write pair) disproportionate to that
	 * risk. Logged as a future cleanup, not made here.
	 *
	 * @param array<string, mixed> $results The batch result to stash — either `items` entries, or a `refused` summary.
	 */
	private static function store_result_transient( array $results ): void {
		set_transient( self::transient_key(), $results, MINUTE_IN_SECONDS );
	}

	/** Per-user, matching the notice's own single-reader lifecycle — a batch this user just ran, read back on the very next page load and then discarded. */
	private static function transient_key(): string {
		return 'brawnbase_dam_import_' . get_current_user_id();
	}

	/**
	 * Delegates to `Brawnbase_Dam_Picker::available()` — the same two-part
	 * guard (capability, then connection), owned in one place rather than
	 * re-derived here (`/code-review high` finding).
	 */
	private static function available(): bool {
		return Brawnbase_Dam_Picker::available();
	}
}
