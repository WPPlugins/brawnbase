<?php
/**
 * The checksums of the backups this site uploaded, which a restore compares against.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_112.md` `112.1` (audit F5). A full-site restore replaces this
 * site's plugins, users and settings with an archive the cloud serves, and the
 * archive's checksum arrives from the cloud with the archive itself, so that
 * checksum proves only that the bytes arrived whole. This record is the site's
 * own: each artifact's sha256, kept by backup id once its upload completed
 * (`Brawnbase_Archive_Uploader`, not the HTTP client, so an upload that never
 * finished leaves no record).
 *
 * A restore asks {@see self::verdict()} before it starts:
 *
 * - **mismatch:** the site recorded this backup, and an artifact it recorded
 *   is not what the cloud serves now. Refused: the cloud is offering
 *   different bytes under a backup this site took.
 * - **verified:** the site recorded this backup, and every artifact the
 *   restore reads is one it uploaded: this backup's own, or an earlier
 *   backup's that its files chain builds on.
 * - **unverified:** anything else, which is a backup from before this record
 *   existed, or another site's backup in a migration. Applied only after the
 *   administrator ticks an explicit confirmation that names where it came from
 *   and when (`Brawnbase_Settings_Page::handle_full_site_restore()`), never
 *   refused and never applied silently.
 *
 * Beside a files archive's checksum it keeps the SHA-256 of the archive's own
 * `manifest.json` (`plans/phase_112.md` `112.1n`), so a per-file restore,
 * which never reads a whole archive, can hold the cloud's file list to what
 * this site listed ({@see self::inventories()},
 * `Brawnbase_Restore_Inventory_Check`). A verified backup whose archives all
 * have one restores only what changed; one with an archive uploaded before
 * then restores whole archives.
 *
 * The record must survive the database import, which puts back an older
 * options table: `Brawnbase_Restore_Site_Identity` carries it across with the
 * connection's other options.
 */
final class Brawnbase_Archive_Checksum_Record {

	/** The option holding the record. Not autoloaded; `uninstall.php` removes it by this name. */
	public const OPTION = 'brawnbase_archive_checksum_record';

	public const VERIFIED = 'verified';

	public const UNVERIFIED = 'unverified';

	public const MISMATCH = 'mismatch';

	/**
	 * How many backups the record keeps, newest kept: a bound on a
	 * non-autoloaded option of about 450 bytes a backup since `112.1n` added
	 * each files archive's inventory and parent (some 225 KB at the bound),
	 * read and written once an upload completes, not a business value.
	 * Daily backups for more than a year fit; an older backup reads as not
	 * verified, which asks the administrator, never refuses.
	 */
	private const BACKUP_LIMIT = 500;

	/**
	 * The artifact kinds a restore reads, as the uploader names them
	 * (`ArtifactKind` on the cloud).
	 */
	private const KIND_FILES = 'full_site_files';

	private const KIND_DATABASE = 'full_site_database';

	/**
	 * Not artifacts: what this site knows of a files archive beyond its
	 * checksum (`plans/phase_112.md` `112.1n`), so a per-file restore, which
	 * never reads a whole archive, can hold the cloud's file list to what this
	 * site listed ({@see self::inventories()}): the SHA-256 and byte size of
	 * the archive's own `manifest.json`, and the backup whose archive a delta
	 * was diffed against (empty for a full capture), which fixes the chain a
	 * restore of it must read ({@see self::chain()}). The cloud serves none of
	 * these, so {@see self::verdict()} compares them with nothing served.
	 */
	private const KIND_FILES_INVENTORY = 'full_site_files_inventory';

	private const KIND_FILES_INVENTORY_BYTES = 'full_site_files_inventory_bytes';

	private const KIND_FILES_PARENT = 'full_site_files_parent';

	/**
	 * The kinds above, which are never artifacts.
	 */
	private const DETAILS = array( self::KIND_FILES_INVENTORY, self::KIND_FILES_INVENTORY_BYTES, self::KIND_FILES_PARENT );

	/**
	 * Records one artifact this site finished uploading. A kind uploaded
	 * again under the same backup (a run that regenerated its dump after a
	 * lost tick) replaces the earlier checksum: the cloud keeps the last
	 * upload, so the earlier one would read as a mismatch forever.
	 *
	 * @param string      $backup_id The backup (run) it belongs to.
	 * @param string      $kind      `full_site_files` or `full_site_database`.
	 * @param string      $checksum  `sha256:<hex>`, hashed from the local file.
	 * @param array|null  $inventory A files archive's `manifest.json`: `sha256` (`sha256:<hex>`) and `size_bytes`; null for a database dump, or an archive whose inventory could not be read.
	 * @param string|null $diffed_against For a files archive: the backup a delta was diffed against, `''` for a full capture, or null when not known.
	 * @phpstan-param array{sha256: string, size_bytes: int}|null $inventory
	 */
	public static function record( string $backup_id, string $kind, string $checksum, ?array $inventory = null, ?string $diffed_against = null ): void {
		$record         = self::all();
		$kinds          = $record[ $backup_id ] ?? array();
		$kinds[ $kind ] = array( $checksum );

		// What is known of the archive belongs to the archive just recorded, so
		// one uploaded again under this backup never keeps the last one's.
		if ( self::KIND_FILES === $kind ) {
			foreach ( self::DETAILS as $detail ) {
				unset( $kinds[ $detail ] );
			}

			if ( null !== $inventory ) {
				$kinds[ self::KIND_FILES_INVENTORY ]       = array( $inventory['sha256'] );
				$kinds[ self::KIND_FILES_INVENTORY_BYTES ] = array( (string) $inventory['size_bytes'] );
			}

			if ( null !== $diffed_against ) {
				$kinds[ self::KIND_FILES_PARENT ] = array( $diffed_against );
			}
		}

		// Newest last, so the oldest backups are the ones dropped.
		unset( $record[ $backup_id ] );
		$record[ $backup_id ] = $kinds;

		update_option( self::OPTION, array_slice( $record, -self::BACKUP_LIMIT, null, true ), false );
	}

	/**
	 * Whether the archives a restore of `$backup_id` would read are this
	 * site's own (this class's docblock). Where the site recorded the whole
	 * chain of `$backup_id`'s files ({@see self::chain()}), the cloud must
	 * serve exactly that chain, in order: a link left out or another put in
	 * would restore files the backup does not hold (`112.1n`'s review).
	 * Where it did not, verified only when the cloud serves exactly the one
	 * archive this backup recorded (`plans/phase_105.md` `105.10`, R2).
	 *
	 * @param string               $backup_id The backup being restored.
	 * @param array<string, mixed> $access    The cloud's access response: `files` (a list of `{checksum}`) and `database` (`{checksum}` or null).
	 * @return self::VERIFIED|self::UNVERIFIED|self::MISMATCH
	 */
	public static function verdict( string $backup_id, array $access ): string {
		$served = array(
			self::KIND_FILES    => array(),
			self::KIND_DATABASE => array(),
		);

		foreach ( is_array( $access['files'] ?? null ) ? $access['files'] : array() as $link ) {
			if ( is_array( $link ) && is_string( $link['checksum'] ?? null ) ) {
				$served[ self::KIND_FILES ][] = $link['checksum'];
			}
		}

		if ( is_array( $access['database'] ?? null ) && is_string( $access['database']['checksum'] ?? null ) ) {
			$served[ self::KIND_DATABASE ][] = $access['database']['checksum'];
		}

		$record = self::all();

		// A backup this site never recorded is never verified, even when
		// every artifact served is one it uploaded under other backups: the
		// cloud could otherwise assemble a restore from pieces the
		// administrator never chose.
		if ( ! isset( $record[ $backup_id ] ) ) {
			return self::UNVERIFIED;
		}

		foreach ( $record[ $backup_id ] as $kind => $checksums ) {
			foreach ( $checksums as $checksum ) {
				if ( isset( $served[ $kind ] ) && ! in_array( $checksum, $served[ $kind ], true ) ) {
					return self::MISMATCH;
				}
			}
		}

		$chain = self::chain( $backup_id, $record );

		if ( null !== $chain && $chain !== $served[ self::KIND_FILES ] ) {
			return self::MISMATCH;
		}

		// R2 (`plans/phase_105.md` `105.10`): with no chain recorded, the site
		// knows only this backup's own archive, so more files served, every one
		// of them this site's from other backups and in any order, are a chain
		// it never vouched for. Not refused, as an archive recorded before
		// `112.1n` kept no parent, but never verified: the administrator is
		// asked.
		if ( null === $chain && isset( $record[ $backup_id ][ self::KIND_FILES ] ) && $record[ $backup_id ][ self::KIND_FILES ] !== $served[ self::KIND_FILES ] ) {
			return self::UNVERIFIED;
		}

		// A part served that this backup's record lacks (a run that stopped
		// between its two uploads) is not this backup's on the site's word,
		// however well the site knows it from another backup: unverified, so
		// the restore waits for the administrator, never refused (`113.6`'s
		// security pass, finding B).
		foreach ( $served as $kind => $checksums ) {
			if ( array() !== $checksums && ! isset( $record[ $backup_id ][ $kind ] ) ) {
				return self::UNVERIFIED;
			}
		}

		$known = array();

		foreach ( $record as $kinds ) {
			foreach ( $kinds as $kind => $checksums ) {
				if ( ! in_array( $kind, self::DETAILS, true ) ) {
					$known = array_merge( $known, $checksums );
				}
			}
		}

		$all_served = array_merge( $served[ self::KIND_FILES ], $served[ self::KIND_DATABASE ] );

		if ( array() !== $all_served && array() === array_diff( $all_served, $known ) ) {
			return self::VERIFIED;
		}

		return self::UNVERIFIED;
	}

	/**
	 * Whether this site uploaded `$backup_id`'s files and knows every archive
	 * a restore of them reads, down to a full capture ({@see self::chain()}):
	 * what a plugin update waits for before it runs, so a backup the cloud
	 * only says landed is never taken for one (`plans/phase_105.md`
	 * `105.10`, A1).
	 *
	 * @param string $backup_id The backup.
	 */
	public static function holds_site_files( string $backup_id ): bool {
		return null !== self::chain( $backup_id, self::all() );
	}

	/**
	 * Each files archive's inventory as this site recorded it, for a restore
	 * of `$backup_id` whose chain is `$checksums`, in the chain's order
	 * (`plans/phase_112.md` `112.1n`); null unless the site recorded that
	 * whole chain ({@see self::chain()}) and every link's inventory. Asked
	 * once {@see self::verdict()} answered `verified`.
	 *
	 * @param string $backup_id The backup being restored.
	 * @param array  $checksums The chain served, each link's `sha256:<hex>`, baseline first.
	 * @phpstan-param list<string> $checksums
	 * @return list<array{sha256: string, size_bytes: int}>|null
	 */
	public static function inventories( string $backup_id, array $checksums ): ?array {
		$record = self::all();
		$chain  = self::chain( $backup_id, $record );

		if ( null === $chain || $chain !== $checksums ) {
			return null;
		}

		$by_archive = array();

		foreach ( $record as $kinds ) {
			$archive   = $kinds[ self::KIND_FILES ][0] ?? null;
			$inventory = $kinds[ self::KIND_FILES_INVENTORY ][0] ?? null;
			$bytes     = $kinds[ self::KIND_FILES_INVENTORY_BYTES ][0] ?? null;

			if ( null !== $archive && null !== $inventory && null !== $bytes && ctype_digit( $bytes ) ) {
				$by_archive[ $archive ] = array(
					'sha256'     => $inventory,
					'size_bytes' => (int) $bytes,
				);
			}
		}

		$inventories = array();

		foreach ( $checksums as $checksum ) {
			if ( ! isset( $by_archive[ $checksum ] ) ) {
				return null;
			}

			$inventories[] = $by_archive[ $checksum ];
		}

		return $inventories;
	}

	/**
	 * The chain of files archives a restore of `$backup_id` reads, baseline
	 * first, as this site recorded it: the backup's own archive, then the
	 * archive of each backup a delta was diffed against, down to a full
	 * capture. Null when any link is not known (a backup recorded before
	 * `112.1n`, or one dropped from the record by its limit).
	 *
	 * @param string                                     $backup_id The backup.
	 * @param array<string, array<string, list<string>>> $record    The record.
	 * @return list<string>|null
	 */
	private static function chain( string $backup_id, array $record ): ?array {
		$chain = array();
		$id    = $backup_id;

		// Never more links than the record holds backups, so a record that
		// names itself in a loop ends.
		for ( $links = 0; $links <= self::BACKUP_LIMIT; $links++ ) {
			$archive        = $record[ $id ][ self::KIND_FILES ][0] ?? null;
			$diffed_against = $record[ $id ][ self::KIND_FILES_PARENT ][0] ?? null;

			if ( null === $archive || null === $diffed_against ) {
				return null;
			}

			$chain[] = $archive;

			if ( '' === $diffed_against ) {
				return array_reverse( $chain );
			}

			$id = $diffed_against;
		}

		return null;
	}

	/**
	 * The record, oldest backup first, read defensively.
	 *
	 * @return array<string, array<string, list<string>>>
	 */
	private static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$record = array();

		foreach ( is_array( $stored ) ? $stored : array() as $backup_id => $kinds ) {
			if ( ! is_string( $backup_id ) || ! is_array( $kinds ) ) {
				continue;
			}

			foreach ( $kinds as $kind => $checksums ) {
				if ( is_string( $kind ) && is_array( $checksums ) ) {
					$record[ $backup_id ][ $kind ] = array_values( array_filter( $checksums, 'is_string' ) );
				}
			}
		}

		return $record;
	}
}
