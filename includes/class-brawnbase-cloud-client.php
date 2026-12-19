<?php
/**
 * The `wp-site`-guarded SiteBackup API this plugin calls (Phase 4 session
 * 4.10) — a second, plugin-owned client alongside the shared
 * `Brawnbase\Connection\Client`, which only knows the connect handshake
 * itself. `Client` is `final` (deliberately, per its own docblock: "the only
 * place this library speaks HTTP to the Brawnbase cloud"), so this is a
 * sibling, not a subclass — it reuses `Brawnbase\Connection\Store` for the
 * already-connected credential rather than re-implementing storage.
 *
 * Its own `get()`/`post()`/`decode()`/`token()`/`api_base()` plumbing moved
 * into `Brawnbase_Cloud_Http` (session `4.10b`) once a second cloud
 * client (`Brawnbase_Dam_Cloud_Client`, the `wp.media` picker tab's
 * caller) needed the identical mechanics against a different API surface —
 * pure extraction, no behavior change.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-cloud-http.php';
require_once __DIR__ . '/class-brawnbase-containment.php';
require_once __DIR__ . '/class-brawnbase-address-pause.php';

/**
 * Every method returns the decoded JSON body (or, for the report download, a
 * raw `array{body: string, filename: string}`) on success, or a `WP_Error`
 * on failure — the settings page owns turning that into a notice, matching
 * `Brawnbase\Connection\Connection`'s own error-surfacing convention.
 */
final class Brawnbase_Cloud_Client {

	use Brawnbase_Cloud_Http;

	/**
	 * `abandon_archive_upload()`'s own short timeout (`/code-review high`,
	 * Phase 27 session `27.5`) — well under `Brawnbase_Cloud_Http::DEFAULT_TIMEOUT_SECONDS`
	 * (15s), because EVERY caller of that method treats it as purely
	 * best-effort with the cloud's own `sitebackup.ingest.session_ttl_seconds`
	 * sweep as the accepted backstop for a report that does not land: a
	 * WP-Cron tick that calls it is not covered by `Brawnbase_Archive_Orchestrator`'s
	 * own `tick_time_budget_seconds()`, and `uninstall.php`'s call runs
	 * synchronously inside a user-triggered "Delete plugin" admin request.
	 * Two such calls back to back (both upload slots holding a session) must
	 * still land well inside a typical shared host's `max_execution_time`.
	 */
	private const ABANDON_TIMEOUT_SECONDS = 5;

	/**
	 * `full_site_restore_file_list()`'s timeout: the cloud reads each archive's
	 * index by range before it answers, and the list for a site's whole chain
	 * runs to megabytes, so it gets the restore's range downloads' allowance
	 * (`Brawnbase_Restore_Downloader::RANGE_TIMEOUT_SECONDS`), not a JSON call's.
	 */
	private const FILE_LIST_TIMEOUT_SECONDS = 120;

	/**
	 * The most of the file list written to disk (`113.6`'s security pass,
	 * finding C). The cloud lists at most 100,000 files
	 * (`sitebackup.restore_file_list.max_files`), each line a path and a few
	 * numbers, so a real list stays far under this; a list cut here reads as
	 * incomplete and the restore downloads its archives whole.
	 */
	private const FILE_LIST_MAX_BYTES = 128 * 1024 * 1024;

	/**
	 * The status read's `history` value that asks for every run
	 * (`WpSiteBackupStatusRequest::SHOW_ALL`, cloud-side).
	 */
	public const ALL_HISTORY = 'all';

	/**
	 * The kinds the Roadmap tab draws, named in its feed request so the
	 * cloud sends each as it is (`product_updates_feed()`).
	 */
	private const ROADMAP_KINDS = 'shipped,in_progress,coming';

	/**
	 * The combined hero/storage/plan/portability/history read
	 * (`modules/SiteBackup/Http/Controllers/WpSiteBackupStatusController.php`).
	 *
	 * Every successful read also keeps the site's pause, or its absence
	 * (`Brawnbase_Containment::record()`, `plans/phase_26.md` `26.3d`), and a
	 * read refused outright turns a kept pause into a reconnect
	 * (`Brawnbase_Containment::credential_refused()`), so whichever caller
	 * reads first, the settings page, the archive cron or the picker, leaves
	 * the others knowing.
	 *
	 * `$all_history` is the Backup screen's *Show all* (`plans/phase_113.md`
	 * `113.1`): the cloud then sends every run up to its own cap, instead of
	 * the newest ten. Only the person's click asks for it, never a poll. The
	 * cloud limits it per site, and a read that fails for that or any other
	 * reason (a timeout, a 5xx on a long history) falls back to the newest
	 * ten, so a busy click costs the list, never the page. A refused
	 * credential is the one failure not read twice: the newest ten would be
	 * refused the same way.
	 *
	 * @param bool $all_history Whether to ask for every run.
	 * @return array<string, mixed>|WP_Error
	 * @phpstan-impure
	 */
	public static function status( bool $all_history = false ) {
		$status = $all_history ? self::http_get( '/api/site-backup/status', array( 'history' => self::ALL_HISTORY ) ) : null;

		if ( null === $status || ( is_wp_error( $status ) && ! Brawnbase_Containment::is_credential_refusal( $status ) ) ) {
			$status = self::http_get( '/api/site-backup/status' );
		}

		if ( ! is_wp_error( $status ) ) {
			Brawnbase_Containment::record( $status );
		} elseif ( Brawnbase_Containment::is_credential_refusal( $status ) ) {
			Brawnbase_Containment::credential_refused();
		}

		return $status;
	}

	/**
	 * The Security tab's read — findings, the honest coverage gap, and how
	 * fresh the assessment behind them is
	 * (`modules/SiteScan/Http/Controllers/WpSiteScanStatusController.php`).
	 *
	 * Its OWN call rather than more keys on `status()` above: the two are
	 * served by different modules behind different credential scopes
	 * (`backup:access` vs `scan:access`, `docs/adr/0025` decision 7), so
	 * merging them would mean a credential missing either scope failing BOTH
	 * screens. Kept separate, a site whose credential predates `scan:access`
	 * still renders its backup tab normally and degrades only the security one.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function security_status() {
		return self::http_get( '/api/site-scan/status' );
	}

	/**
	 * The Roadmap tab's read — every published "What's New" / roadmap
	 * announcement, most recent first
	 * (`modules/ProductUpdates/Http/Controllers/WpSiteProductUpdatesFeedController.php`).
	 *
	 * Its OWN call, matching {@see self::security_status()}'s own reasoning:
	 * this content is not site-specific at all (every connected site reads
	 * the identical platform-global list), so it has nothing to do with
	 * `status()`'s per-site payload and is guarded by the baseline
	 * `site:connect` scope alone — no credential can ever lack it.
	 *
	 * It names the kinds the Roadmap tab draws (`plans/phase_113.md`
	 * `113.4`): the cloud sends an `in_progress` item only to a plugin that
	 * asks for it, and as `coming` to a release before this one, which has
	 * no In progress column.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function product_updates_feed() {
		return self::http_get( '/api/product-updates/feed', array( 'kinds' => self::ROADMAP_KINDS ) );
	}

	/**
	 * "Back up now" — fire-and-forget dispatch.
	 *
	 * @param bool $for_update Whether it is the backup before a plugin update
	 *                         (`plans/phase_105.md` `105.9cm3`): the cloud then
	 *                         photographs the site's page before the update, and
	 *                         a backup already running (its 409) is photographed
	 *                         in its place.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function backup_now( bool $for_update = false ) {
		return self::http_post_json( '/api/site-backup/backup', $for_update ? array( 'for_update' => true ) : array() );
	}

	/**
	 * The plugin's check-in (`plans/phase_105.md` `105.9ci`,
	 * `WpSiteCheckInController` cloud-side): reports what this site captures
	 * and answers its run and settings in one call, in place of the four the
	 * archive tick once made
	 * ({@see Brawnbase_Check_In}).
	 *
	 * @param bool                        $full_site_capture_enabled Whether `brawnbase_capture_components` has anything enabled, which `SiteBackupRunCloser` reads to keep a run open for this site's archive (session `12.5b`).
	 * @param bool                        $database_capture_enabled  Whether it captures the database (`plans/phase_87.md` `87.2f`): without it the cloud waited for a database copy from every capturing site.
	 * @param string|null                 $version                   The version of the last answer this site applied, or null to ask for all of it.
	 * @param list<array<string, string>> $plugin_updates Plugin updates' outcomes the cloud has not been told of (`105.9cm`, {@see Brawnbase_Plugin_Update::unreported()}), sent only when there are any.
	 * @return array<string, mixed>|WP_Error The decoded answer, unchecked here: {@see Brawnbase_Check_In} checks each field it reads.
	 */
	public static function check_in( bool $full_site_capture_enabled, bool $database_capture_enabled, ?string $version, array $plugin_updates = array() ) {
		$body = array(
			'full_site_capture_enabled' => $full_site_capture_enabled,
			'database_capture_enabled'  => $database_capture_enabled,
		);

		if ( null !== $version ) {
			$body['version'] = $version;
		}

		if ( array() !== $plugin_updates ) {
			$body['plugin_updates'] = $plugin_updates;
		}

		return self::http_post_json( '/api/site-backup/check-in', $body, 200 );
	}

	/**
	 * Reports that this run's database copy failed and will not arrive
	 * (`plans/phase_87.md` `87.2f`) — `POST api/site-backup/backups/{backup}/database-failure`.
	 * The cloud records the run's database part as failed, worded from the
	 * reason, so the backup is never shown as complete without it.
	 *
	 * @param string      $site_backup_id The run the dump belonged to.
	 * @param string      $reason         One of `Brawnbase_Database_Dumper`'s `FAILURE_*` codes.
	 * @param string|null $table          The table whose rows could not be read, for `table_rows_unreadable`.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function report_database_capture_failure( string $site_backup_id, string $reason, ?string $table ) {
		return self::http_post_json(
			'/api/site-backup/backups/' . rawurlencode( $site_backup_id ) . '/database-failure',
			array(
				'reason' => $reason,
				'table'  => $table,
			),
			200
		);
	}

	/**
	 * Reports this site's component inventory for the cloud's security scan
	 * (Phase 12 session `12.8b`, `docs/adr/0025`).
	 *
	 * Sent on the archive-capture cron tick beside the check-in above, rather
	 * than on its own schedule: the inventory changes when
	 * a plugin is installed or updated, which is not frequent enough to warrant
	 * a second timer, and the cloud rate-limits this route more tightly than its
	 * siblings precisely because each accepted report enrols work against a
	 * third-party feed.
	 *
	 * A 403 here means the site's credential predates the `scan:access` scope
	 * (`docs/adr/0025` decision 7). That is not a failure to surface — scanning
	 * is simply unavailable until the site reconnects or rotates, and no other
	 * capability depends on it.
	 *
	 * @param array<int, array{type: string, slug: string, name: string|null, version: string|null, origin: string}>                                                                                                                                                                                             $components From `Brawnbase_Archive_Component_Resolver::inventory()`.
	 * @param array{wp_version: string, locale: string, modified_paths: list<string>, missing_paths: list<string>, added_files: list<array{path: string, sha256: string|null}>, leftover_files: list<array{path: string, sha256: string|null, md5: string|null, removed_in: string|null}>, truncated: bool}|null $core_integrity From `Brawnbase_Core_Integrity_Checker::check()` (Phase 13 session `13.1`). Omitted from the request body entirely when null, rather than sent as a JSON `null` — the cloud's own `sometimes` validation rule treats "key absent" and "key null" identically, but omitting is what makes a request from an OLDER plugin build (which never sends this key at all) indistinguishable from one that checked and found nothing to report, which is the honest reading either way.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function report_inventory( array $components, ?array $core_integrity = null ) {
		$body = array( 'components' => $components );

		if ( null !== $core_integrity ) {
			$body['core_integrity'] = $core_integrity;
		}

		return self::http_post_json( '/api/site-scan/inventory', $body, 200 );
	}

	/**
	 * Pulls this site's settings document (`docs/adr/0024`, session `12.8`).
	 *
	 * Every key arrives WITH its owner, which is what lets this plugin render
	 * editability from the cloud's own declaration rather than from a second
	 * hardcoded list that could disagree with it.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function settings() {
		return self::http_get( '/api/site-backup/settings' );
	}

	/**
	 * Pushes site-owned values and reports what this site observes locally for
	 * cloud-owned ones (`docs/adr/0024`, session `12.8`).
	 *
	 * A 409 means the document moved since `$base_version` — the returned
	 * `WP_Error` carries the winning document under its `body` data key, and
	 * the caller re-renders from it rather than retrying blind.
	 *
	 * @param int                  $base_version The document version these values were composed against.
	 * @param array<string, mixed> $values       Site-owned values only; anything else is refused with a 403.
	 * @param array<string, mixed> $observed     What this site sees locally for cloud-owned keys. Reported, never written.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function sync_settings( int $base_version, array $values, array $observed ) {
		return self::http_put_json(
			'/api/site-backup/settings',
			array(
				'base_version' => $base_version,
				'values'       => $values,
				'observed'     => $observed,
			),
			200
		);
	}

	/**
	 * Opens a chunked archive upload session (`docs/adr/0037`, session `12.4`).
	 *
	 * @param string                    $site_backup_id      The run this artifact belongs to.
	 * @param string                    $kind                One of `ArtifactKind`'s plugin-produced values — `full_site_files` or `full_site_database`.
	 * @param int                       $declared_size_bytes The local archive's own measured size — untrusted by the server (`docs/adr/0037` decision 3), but required to give the pre-flight capacity check something to weigh.
	 * @param string                    $checksum            `sha256:<hex>` over the finished local file.
	 * @param bool                      $is_delta            Phase 12 session `12.7` — declares this archive is a diff against the site's previous `full_site_files` capture. The server re-checks entitlement and chains it only onto `$baseline_backup_id`'s run, refusing a delta that names another (`105.9ae`'s close).
	 * @param array<string, mixed>|null $contents What the archive holds (`plans/phase_105.md` `105.9g`): the files archive's parts or the dump's table and comment counts. Left out of the request when `null`.
	 * @param string|null               $baseline_backup_id The run {@see Brawnbase_Archive_Baseline} came from, sent with a delta.
	 * @param array<string, mixed>|null $table_index Where each table sits in the database dump (`plans/phase_105.md` `105.9i4`). Left out of the request when `null`.
	 * @param string|null               $baseline_digest The files archive's next baseline, digested (`105.9az`). Left out of the request when `null`.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{uploadSessionId: string, partSizeBytes: int, partCount: int, expiresAt: string, artifactId: string}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function initiate_archive_upload( string $site_backup_id, string $kind, int $declared_size_bytes, string $checksum, bool $is_delta = false, ?array $contents = null, ?string $baseline_backup_id = null, ?array $table_index = null, ?string $baseline_digest = null ) {
		$body = array(
			'site_backup_id'      => $site_backup_id,
			'kind'                => $kind,
			'declared_size_bytes' => $declared_size_bytes,
			'checksum'            => $checksum,
			'is_delta'            => $is_delta,
		);

		// Never sent as null: a run that kept no record says nothing, and a
		// cloud that predates the key ignores it either way.
		if ( null !== $contents ) {
			$body['contents'] = $contents;
		}

		// The run the delta was diffed against, which the cloud makes it chain
		// onto or refuses (`105.9ae`'s close). Only on a delta.
		if ( $is_delta && null !== $baseline_backup_id ) {
			$body['baseline_backup_id'] = $baseline_backup_id;
		}

		// Where each table sits in the database dump (`plans/phase_105.md`
		// `105.9i4`), so chosen tables can be downloaded. Only on a dump that
		// kept one; a cloud that predates the key ignores it.
		if ( null !== $table_index ) {
			$body['table_index'] = $table_index;
		}

		// The next baseline's digest (`plans/phase_105.md` `105.9az`), which
		// the cloud checks the chain this files archive ends against. A cloud
		// that predates the key ignores it.
		if ( null !== $baseline_digest ) {
			$body['baseline_digest'] = $baseline_digest;
		}

		return self::http_post_json( '/api/site-backup/archive-uploads', $body, 201 );
	}

	/**
	 * Mints presigned `UploadPart` URLs for `$part_numbers` and reports which
	 * parts R2 already holds for this session — the combined resume/upload
	 * endpoint `WpSiteArchiveUploadPartsController`'s own docblock describes.
	 *
	 * @param string          $upload_session_id The upload session to mint URLs for.
	 * @param array<int, int> $part_numbers      The part numbers to request URLs for.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{urls: array<string, string>, expiresInSeconds: int, landed: list<array{partNumber: int, sizeBytes: int}>}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function archive_upload_parts( string $upload_session_id, array $part_numbers ) {
		return self::http_post_json(
			'/api/site-backup/archive-uploads/' . rawurlencode( $upload_session_id ) . '/parts',
			array( 'part_numbers' => $part_numbers ),
			200
		);
	}

	/**
	 * Assembles the completed upload and settles its artifact.
	 *
	 * @param string $upload_session_id The upload session to complete.
	 * @param string $checksum `sha256:<hex>` — re-presented so a resumable
	 *                         producer that rebuilt its local archive mid-run
	 *                         is caught here rather than assembling a spliced
	 *                         object (`docs/adr/0037` decision 3).
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{uploadSessionId: string, artifactId: string, status: string, sizeBytes: int, withinCap: bool}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function complete_archive_upload( string $upload_session_id, string $checksum ) {
		return self::http_post_json(
			'/api/site-backup/archive-uploads/' . rawurlencode( $upload_session_id ) . '/complete',
			array( 'checksum' => $checksum ),
			200
		);
	}

	/**
	 * Reports that this site has given up on an in-flight archive upload it
	 * will never finish (Phase 27 session `27.5`, `docs/adr/0015`'s
	 * 2026-09-15 Amendment) — an uninstall, or capture switched off mid-run.
	 * Idempotent and 404-tolerant on the cloud side, so every call site
	 * treats this as best-effort: an error here means the sweep's
	 * `sitebackup.ingest.session_ttl_seconds` ceiling reclaims it later
	 * instead, never a reason to block whatever the caller is doing.
	 *
	 * `$reason` says why, when the owner should know (`plans/phase_112.md`
	 * `112.1h`): only `upload_url_refused`, which the cloud words for them. A
	 * cloud from before it ignores the field.
	 *
	 * @param string      $upload_session_id The upload session to abandon.
	 * @param string|null $reason            `upload_url_refused`, or null to give none.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{uploadSessionId: string, status: string}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function abandon_archive_upload( string $upload_session_id, ?string $reason = null ) {
		return self::http_post_json(
			'/api/site-backup/archive-uploads/' . rawurlencode( $upload_session_id ) . '/abandon',
			null === $reason ? array() : array( 'reason' => $reason ),
			200,
			self::ABANDON_TIMEOUT_SECONDS
		);
	}

	/**
	 * Full-site restore/host-migration download discovery (session 12.6) —
	 * `GET api/site-backup/backups/{backup}/full-site-download`. Stateless
	 * and safe to call again for a fresh presigned URL if a previous one's
	 * TTL elapsed mid-download; see
	 * `Modules\SiteBackup\Services\FullSiteRestoreAccessResolver`'s own
	 * docblock for why this endpoint needs no session concept.
	 *
	 * @param string $backup_id The backup to restore in place, or migrate FROM (a different, already-connected site's backup, gated server-side by `EntitlementsApi::canWedge('host_migration')`).
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{backupId: string, isHostMigration: bool, oldSiteUrl: string|null, newSiteUrl: string, files: list<array{checksum: string, sizeBytes: int, downloadUrl: string}>, database: array{checksum: string, sizeBytes: int, downloadUrl: string}|null}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function full_site_restore_access( string $backup_id ) {
		return self::http_get( '/api/site-backup/backups/' . rawurlencode( $backup_id ) . '/full-site-download' );
	}

	/**
	 * Tells the cloud a full-site restore is about to write to this site (Phase 27
	 * session `27.1b`) — `POST api/site-backup/full-site-restores`. The cloud keeps
	 * the window so it can discard any backup capture that overlapped it. The
	 * response never decides whether the restore may proceed; see
	 * {@see Brawnbase_Restore_Window}.
	 *
	 * `$restore_key` is generated once per restore and re-sent on every retry, so a
	 * lost response never leaves a duplicate window and a later restore can never
	 * inherit this one.
	 *
	 * `$backup_id` names the backup being restored, so the dashboard can say
	 * which (`plans/phase_105.md` `105.9q`).
	 *
	 * @param string      $restore_key This restore's idempotency key (32 lowercase hex characters).
	 * @param string|null $backup_id   The backup being restored, when known.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{restoreRunId: string}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function open_full_site_restore_window( string $restore_key, ?string $backup_id = null ) {
		$body = array( 'restore_key' => $restore_key );

		if ( null !== $backup_id && '' !== $backup_id ) {
			$body['backup_id'] = $backup_id;
		}

		return self::http_post_json( '/api/site-backup/full-site-restores', $body, 201 );
	}

	/**
	 * Tells the cloud a full-site restore has concluded, so this site's backups
	 * resume (Phase 27 session `27.1b`). Addressed by the restore's KEY, never the
	 * window id: the id arrives only in the open report's response, which can be
	 * lost after the cloud has recorded the window. A 404 means nothing is open
	 * under that key for this site.
	 *
	 * `$outcome` says how the restore ended, `completed` or `failed`, for the
	 * dashboard (`plans/phase_105.md` `105.9q`) and a site move (`105.9o`), and
	 * `$reason` why it failed, so the dashboard can say so.
	 *
	 * @param string      $restore_key The key this restore's window was opened under.
	 * @param string|null $outcome     `completed`, `failed`, or null when unknown.
	 * @param string|null $reason      One of `Brawnbase_Restore_Window::FAILURE_REASONS`, or null.
	 * @return array<string, mixed>|WP_Error The decoded response. Expected as `array{status: string}`, but unchecked here: the cloud is semi-trusted, so every caller checks each field it reads.
	 */
	public static function close_full_site_restore_window( string $restore_key, ?string $outcome = null, ?string $reason = null ) {
		$body = array( 'restore_key' => $restore_key );

		if ( null !== $outcome ) {
			$body['outcome'] = $outcome;
		}

		if ( null !== $reason ) {
			$body['reason'] = $reason;
		}

		return self::http_post_json( '/api/site-backup/full-site-restores/close', $body, 200 );
	}

	/**
	 * Streams a full-site restore's file list to `$destination` (`plans/phase_105.md`
	 * `105.9ae`) — `GET api/site-backup/backups/{backup}/full-site-files`, NDJSON,
	 * written straight to disk so a host with little memory never holds it.
	 *
	 * The cloud answers `422` with `fallback: whole_archives` when it has no
	 * list for this backup (a chain over its caps, an archive it cannot read
	 * exactly): that is `brawnbase_restore_file_list_unavailable`, and the
	 * restore downloads whole archives as before. Any other failure is
	 * transient as far as this method knows, and the caller may ask again.
	 *
	 * @param string $backup_id   The backup being restored.
	 * @param string $destination Where to write the list.
	 * @return true|WP_Error
	 */
	public static function full_site_restore_file_list( string $backup_id, string $destination ) {
		$token = self::token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			self::api_base() . '/api/site-backup/backups/' . rawurlencode( $backup_id ) . '/full-site-files',
			array(
				'headers'             => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/x-ndjson, application/json',
				),
				'timeout'             => self::FILE_LIST_TIMEOUT_SECONDS,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection'         => 0,
				'stream'              => true,
				'filename'            => $destination,
				'limit_response_size' => self::FILE_LIST_MAX_BYTES,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );

		if ( 200 === $status ) {
			return true;
		}

		// A refusal is a small JSON body, in the response where a transport
		// did not stream it, else streamed to the list's own file, which
		// WordPress's own JSON file reader reads back (`112.1l`). Only the
		// cloud's 422 is JSON; any other answer needs no body.
		$body    = wp_remote_retrieve_body( $response );
		$decoded = '' !== $body ? json_decode( $body, true ) : null;

		if ( null === $decoded && 422 === $status && file_exists( $destination ) && filesize( $destination ) <= Brawnbase_Address_Pause::STREAMED_REFUSAL_MAX_BYTES ) {
			$decoded = wp_json_file_decode( $destination, array( 'associative' => true ) );
		}

		if ( file_exists( $destination ) ) {
			wp_delete_file( $destination );
		}

		if ( 422 === $status && is_array( $decoded ) && 'whole_archives' === ( $decoded['fallback'] ?? null ) ) {
			return new WP_Error( 'brawnbase_restore_file_list_unavailable', is_string( $decoded['message'] ?? null ) ? $decoded['message'] : '' );
		}

		return new WP_Error(
			'brawnbase_http_' . $status,
			/* translators: %d: HTTP status code returned by the Brawnbase cloud. */
			sprintf( __( 'Unexpected response from Brawnbase (HTTP %d).', 'brawnbase' ), $status )
		);
	}

	/**
	 * One backup's report as the Backup screen's "What's captured" card draws
	 * the latest one (`SiteBackupStatusPresenter::portability()`, cloud-side):
	 * each type under Brawnbase's own label, and each note, so the details
	 * panel and the card read the same (`plans/phase_113.md` `113.1`,
	 * `/code-review high`).
	 *
	 * @param string $backup_id The backup.
	 * @return array<string, mixed>|WP_Error Expected as `array{stats: list<array{label: string, count: int}>, gaps: list<array{subject: string, reason: string, notCaptured: bool}>}`, unchecked here: the caller checks each field it reads.
	 */
	public static function report_summary( string $backup_id ) {
		return self::http_get( '/api/site-backup/backups/' . rawurlencode( $backup_id ) . '/report', array( 'summary' => '1' ) );
	}

	/**
	 * Downloads one backup's portability report.
	 *
	 * @param string $backup_id The backup whose report to download.
	 * @return array{body: string, filename: string}|WP_Error
	 */
	public static function download_report( string $backup_id ) {
		$token = self::token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			self::api_base() . '/api/site-backup/backups/' . rawurlencode( $backup_id ) . '/report',
			array(
				'headers'     => array( 'Authorization' => 'Bearer ' . $token ),
				'timeout'     => self::DEFAULT_TIMEOUT_SECONDS,
				// Brawnbase's API never redirects; following one would send the credential to another host (`105.10`'s security pass).
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $status ) {
			return new WP_Error(
				'brawnbase_http_' . $status,
				/* translators: %d: HTTP status code returned by the Brawnbase cloud. */
				sprintf( __( 'Unexpected response from Brawnbase (HTTP %d).', 'brawnbase' ), $status )
			);
		}

		return array(
			'body'     => wp_remote_retrieve_body( $response ),
			'filename' => sprintf( 'backup-report-%s.json', gmdate( 'Y-m-d-His' ) ),
		);
	}
}
