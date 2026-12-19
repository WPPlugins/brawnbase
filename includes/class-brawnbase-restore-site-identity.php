<?php
/**
 * Keeps this site's own Brawnbase cloud identity through a full-site restore.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Found by Phase 27 session `27.1b` while carrying its own options through the
 * same import: a full-site restore rolled the site's cloud credential back.
 *
 * The database import replaces `wp_options` with the backup's, and the
 * connection credential lives there (`Brawnbase\Connection\Store`, option
 * `brawnbase_connection`). Taken back with the content, restoring any backup
 * older than the last credential rotation — weekly by default
 * (`Brawnbase_Cron`), with the cloud revoking the previous token 300 seconds
 * after each rotation (`wp_connect.rotation_grace_seconds`) — left the site
 * holding a revoked token and silently disconnected, including from the
 * restore's own reports to the cloud. A host migration was worse: the target
 * site took on the SOURCE site's stored credential.
 *
 * A site's cloud identity is not content, so the LIVE value wins. It is
 * snapshotted before every restore tick and written back after — unless the
 * credential genuinely changed during the tick (a rotation or a reconnect,
 * both of which stamp a fresh `connected_at`), which is kept, never rolled back.
 *
 * **The rest of the site's link to Brawnbase goes with it** (owner,
 * 2026-11-13, `plans/phase_105.md` `105.9p`: *"If a site is restored or
 * reconnected why do we change anything"*). Measured on a shared host the
 * same day: everything else the plugin keeps about its connection lived in
 * `wp_options` too, so a restore of a backup made before the Image CDN was
 * turned on turned it off again, and its next refresh switched the cloud off
 * to match. {@see self::LINK_OPTIONS} names them, drawn from what
 * disconnecting forgets or keeps for the next connection
 * (`Brawnbase_Settings_Page::handle_disconnect()`): what belongs to the
 * connection rather than to the site's content. Each is carried as it is
 * live, and one absent live is removed, so a restore never brings back a
 * pause, a key or a switch the site no longer had; the deletion queue is
 * merged instead.
 */
final class Brawnbase_Restore_Site_Identity {

	/**
	 * Mirrors `Brawnbase\Connection\Store`'s own private option name — the same
	 * literal `uninstall.php` already deletes. Read and written raw, never
	 * decrypted: the exact stored value is what must survive. The plugin's one
	 * home of that name, which `Brawnbase_Address_Pause` listens on too: the
	 * shared library's copies load by version at runtime, so a constant added
	 * there could be missing from the copy that loaded.
	 */
	public const CONNECTION_OPTION = 'brawnbase_connection';

	/**
	 * The connection's other options, each with the autoload its owner stores it
	 * with: the Image CDN's switch and signing key, and the deleted files it
	 * still has to report (`Brawnbase_Image_Cdn`); the mirrored settings
	 * document (`Brawnbase_Settings_Sync`); the last check-in's answer and
	 * when the next is due (`Brawnbase_Check_In`, `plans/phase_105.md`
	 * `105.9ci`), whose backup copy would put this site back on the interval,
	 * and the run, of the moment the backup was taken, and a check-in owed,
	 * which a nudge during the restore wrote and the import would wipe; the
	 * cloud's pause
	 * (`Brawnbase_Containment`); and the address pause
	 * (`Brawnbase_Address_Pause`, `plans/phase_112.md` `112.9`), which is the
	 * cloud's answer about where this install runs, not the backup's; and the last scan inventory reported, which a
	 * backup's copy would mark as already sent though the cloud last saw the
	 * site before the restore; and the checksums of the backups this site uploaded
	 * (`Brawnbase_Archive_Checksum_Record`, `plans/phase_112.md` `112.1`), which a
	 * backup's copy would roll back to before every later backup; and the
	 * scratch folder's name (`Brawnbase_Scratch_Directory`), which a backup's
	 * copy would change in the middle of the run whose dump is in it, and the
	 * redraw of that name still due (`plans/phase_105.md` `105.10` R3), which
	 * a backup's copy would drop, and the mark of a name it left behind still
	 * to be emptied (`105.9dm`), whose backup copy would leave the old folder,
	 * under a name the account the site left could know, unemptied; and the
	 * staging folder the run resolved and holds (`plans/phase_112.md`
	 * `112.5b`), which the backup's copy would drop, or name another site's
	 * folder, while the run's files are in it; and the
	 * paths a command-line tick left for the web server's opcode cache
	 * (`Brawnbase_Restore_Opcache`, `112.1g`), stored by the swap the tick
	 * before the import and still to be cleared; and the swap's journal
	 * (`Brawnbase_Restore_Swap`), which a backup taken while one stood would
	 * otherwise bring back to a site it never described; and the core-integrity
	 * result still to be delivered (`Brawnbase_Core_Integrity_Checker`,
	 * `112.7`), whose backup copy describes core files as they were then, with
	 * when the check last asked WordPress.org, whose backup copy would ask
	 * again the same day; and why the last connection ended
	 * (`Brawnbase\Connection\Store::forget_because()`, `112.8`), which a
	 * backup's copy would drop from a site still disconnected, or give back to
	 * one its administrator disconnected on purpose; and the plugin updates the
	 * Security tab ran (`Brawnbase_Plugin_Update`, `plans/phase_112.md` `112.8`'s
	 * live run): the update waiting on its backup, which *Back up and update*
	 * writes before that backup is taken, so restoring the backup from before
	 * an update brought the wait back and the next admin page ran the update
	 * again, with the outcomes, those reported and still to report, and core's
	 * automatic updates begun, which the backup's copy would drop or end a
	 * second time; and when the check-in last sent the capture preference
	 * (`Brawnbase_Check_In`), forgotten with the two above; and the backup
	 * run's own state, the run last finished and the baseline that names the
	 * manifest (`Brawnbase_Archive_Run_State`, `Brawnbase_Archive_Baseline`),
	 * which describe files under `uploads/brawnbase` the restore keeps as they
	 * are, so the backup's copy would name another run's, with when an
	 * administrator last disconnected the site (`105.9dm`), which a backup's
	 * copy would drop from a site still disconnected, so a run it holds would
	 * be kept for an account it left; and the count of
	 * open security issues the cloud last reported, behind the menu's bubble.
	 * Literals, as their owners write them (`uninstall.php`
	 * deletes most by the same names), so this class loads nothing;
	 * `RestoreSiteIdentityTest` holds each to its owner.
	 *
	 * Left with the backup, on purpose: the cloud's read identity
	 * (`brawnbase_cloud_read_user`) is a WordPress user ID, and the import
	 * brings back the backup's users, so the live ID may name nobody, or
	 * someone else, in the restored site, while the backup's names a user who
	 * is in it; and the per-image delivery cache (`Brawnbase_Dam_Delivery`),
	 * keyed by attachment, whose restored entries are the ones that match the
	 * restored library.
	 *
	 * @var array<string, bool>
	 */
	public const LINK_OPTIONS = array(
		'brawnbase_image_cdn'                      => true,
		'brawnbase_image_cdn_deleted'              => false,
		'brawnbase_image_cdn_noting'               => false,
		'brawnbase_settings_document'              => false,
		'brawnbase_check_in'                       => false,
		'brawnbase_check_in_owed'                  => false,
		'brawnbase_containment'                    => false,
		'brawnbase_address_pause'                  => false,
		'brawnbase_scan_inventory_fingerprint'     => false,
		'brawnbase_archive_checksum_record'        => false,
		'brawnbase_scratch_directory'              => false,
		'brawnbase_scratch_redraw_due'             => false,
		'brawnbase_scratch_left_behind'            => false,
		'brawnbase_restore_staging'                => false,
		'brawnbase_restore_opcache_pending'        => false,
		'brawnbase_restore_swap_journal'           => false,
		'brawnbase_core_integrity_pending'         => false,
		'brawnbase_core_integrity_last_checked_at' => false,
		'brawnbase_connection_lost'                => false,
		'brawnbase_plugin_update_pending'          => false,
		'brawnbase_plugin_update_outcomes'         => false,
		'brawnbase_plugin_update_reported'         => false,
		'brawnbase_plugin_update_backlog'          => false,
		'brawnbase_plugin_update_automatic'        => false,
		'brawnbase_check_in_attempted'             => false,
		'brawnbase_archive_run_state'              => false,
		'brawnbase_archive_finished_run_id'        => false,
		'brawnbase_archive_departed_at'            => false,
		'brawnbase_archive_baseline_meta'          => false,
		'brawnbase_security_issue_count'           => true,
	);

	/**
	 * A queue that other requests append to: merged with what is there after
	 * the tick, never replaced, as `Brawnbase_Restore_Window` merges its own.
	 * A path reported twice is harmless; a path dropped leaves an image its
	 * owner deleted public (`Brawnbase_Image_Cdn`, rule 8).
	 */
	private const MERGED_LINK_OPTION = 'brawnbase_image_cdn_deleted';

	/**
	 * Snapshots the live connection before a tick that may replace `wp_options`.
	 *
	 * The link options only when `$with_link`: the orchestrator asks on an
	 * import tick, the only one that can replace them. Carried on every tick,
	 * a switch a person flipped in another request during a download tick
	 * would be put back when that tick ended.
	 *
	 * @param bool $with_link Whether to carry {@see self::LINK_OPTIONS} too.
	 * @return array{present: bool, value: mixed, carried_at: int, link: array<string, array{present: bool, value: mixed}>}
	 */
	public static function carry( bool $with_link = false ): array {
		$value = get_option( self::CONNECTION_OPTION, null );
		$link  = array();

		foreach ( $with_link ? array_keys( self::LINK_OPTIONS ) : array() as $option ) {
			$live            = get_option( $option, null );
			$link[ $option ] = array(
				'present' => null !== $live,
				'value'   => $live,
			);
		}

		return array(
			'present'    => null !== $value,
			'value'      => $value,
			'carried_at' => time(),
			'link'       => $link,
		);
	}

	/**
	 * What {@see self::carry()} returned, read back from where the restore's
	 * switch kept it (`plans/phase_112.md` `112.5c`), or null when it is not
	 * that shape.
	 *
	 * @param mixed $value The stored snapshot.
	 * @return array{present: bool, value: mixed, carried_at: int, link: array<string, array{present: bool, value: mixed}>}|null
	 */
	public static function carried_from( $value ): ?array {
		if ( ! is_array( $value ) || ! is_bool( $value['present'] ?? null ) || ! is_int( $value['carried_at'] ?? null ) || ! array_key_exists( 'value', $value ) ) {
			return null;
		}

		$link = array();

		foreach ( is_array( $value['link'] ?? null ) ? $value['link'] : array() as $option => $carried ) {
			if ( is_string( $option ) && is_array( $carried ) && is_bool( $carried['present'] ?? null ) ) {
				$link[ $option ] = array(
					'present' => $carried['present'],
					'value'   => $carried['value'] ?? null,
				);
			}
		}

		return array(
			'present'    => $value['present'],
			'value'      => $value['value'],
			'carried_at' => $value['carried_at'],
			'link'       => $link,
		);
	}

	/**
	 * Restores the live connection after the tick, unless it genuinely changed
	 * during it.
	 *
	 * Reads the live value, so a caller whose tick replaced `wp_options` must
	 * flush the object cache first, as {@see Brawnbase_Restore_Orchestrator}
	 * does. Clearing only this option's cache entry is not enough: WordPress
	 * also caches an option's ABSENCE, which hid a connection the import brought
	 * in and kept this method from ever deleting it (fourth `/code-review high`
	 * pass).
	 *
	 * @param array{present: bool, value: mixed, carried_at: int, link?: array<string, array{present: bool, value: mixed}>} $carried The snapshot.
	 */
	public static function restore( array $carried ): void {
		// A credential that changed during the tick brought its own link: a
		// reconnect's forgotten switch and adopted CDN are the new connection's,
		// and the snapshot is the old one's.
		if ( self::restore_connection( $carried ) ) {
			return;
		}

		self::restore_link( $carried['link'] ?? array() );
	}

	/**
	 * Writes each carried link option back as it was live, with its own
	 * autoload, and removes one that was absent live. Only a value that
	 * differs is touched; the deletion queue is merged.
	 *
	 * @param array<string, array{present: bool, value: mixed}> $link The snapshot's link options.
	 */
	private static function restore_link( array $link ): void {
		foreach ( $link as $option => $carried ) {
			$current = get_option( $option, null );
			$value   = $carried['value'];

			// Merged under the queue's own lock, always: a restore that runs
			// with the site open can meet a request adding to the queue. The
			// plugin loads the class on every request; a tick loads it here
			// if not, as the orchestrator does, so there is one merge.
			if ( self::MERGED_LINK_OPTION === $option ) {
				if ( $carried['present'] && is_array( $value ) ) {
					if ( ! class_exists( 'Brawnbase_Image_Cdn', false ) ) {
						require_once __DIR__ . '/class-brawnbase-image-cdn.php';
					}

					Brawnbase_Image_Cdn::keep_deleted( array_values( array_filter( $value, 'is_string' ) ) );
				}

				continue;
			}

			if ( $current === $value ) {
				continue;
			}

			if ( $carried['present'] ) {
				update_option( $option, $value, self::LINK_OPTIONS[ $option ] ?? false );
			} else {
				delete_option( $option );
			}
		}
	}

	/**
	 * The credential's own rule, as before the link options joined it.
	 *
	 * @param array{present: bool, value: mixed, carried_at: int} $carried The snapshot.
	 * @return bool Whether the credential genuinely changed during the tick.
	 */
	private static function restore_connection( array $carried ): bool {
		$current = get_option( self::CONNECTION_OPTION, null );

		if ( $current === $carried['value'] ) {
			return false;
		}

		// A rotation or reconnect during this tick stamps `connected_at` at or
		// after the snapshot. A value the import brought back from the backup
		// can only be older than that — it was written when the backup ran.
		if ( null !== $current && self::connected_at( $current ) >= $carried['carried_at'] ) {
			return true;
		}

		if ( ! $carried['present'] ) {
			// The site was not connected when the tick began, so the connection
			// now present came from the backup. A restore must not hand a site
			// an identity it did not have.
			delete_option( self::CONNECTION_OPTION );

			return false;
		}

		update_option( self::CONNECTION_OPTION, $carried['value'], false );

		return false;
	}

	/**
	 * The `connected_at` a stored connection records, or 0 when it has none.
	 *
	 * @param mixed $connection A raw stored connection value.
	 */
	private static function connected_at( $connection ): int {
		return is_array( $connection ) && isset( $connection['connected_at'] ) ? (int) $connection['connected_at'] : 0;
	}
}
