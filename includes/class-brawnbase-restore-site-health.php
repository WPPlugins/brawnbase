<?php
/**
 * What a restore left that needs a person, reported through Site Health.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-brawnbase-restore-local-paths.php';

/**
 * `plans/phase_112.md` `112.1g` (Vote 35 V7), through WordPress's own Site
 * Health (`site_status_tests`): a restore's pre-restore copy of the site's
 * files, left in the staging folder. It is never deleted automatically, since
 * it can be the only copy of what the site held before the restore; the
 * person decides. Listed only while one is there, so every other site sees
 * nothing. What 1.3.1 and earlier left outside the uploads folder is not
 * read: no public install ran them (`112.6d`).
 *
 * Paths a command-line tick left for the web server's opcode cache
 * (`Brawnbase_Restore_Opcache`) get no finding: every wp-admin page clears
 * them on `admin_init`, before Site Health could list them.
 */
final class Brawnbase_Restore_Site_Health {

	/**
	 * The one-off event that deletes a copy the Backup screen asked to delete
	 * (`plans/phase_113.md` `113.1`, V7). A copy can hold every file the site
	 * had, so it is deleted on WP-Cron, never in the click's request.
	 */
	public const REMOVE_HOOK = 'brawnbase_remove_leftover_copy';

	/**
	 * The copies being deleted, each key with the tries it has had, so the
	 * screen says so until they are gone.
	 */
	public const REMOVING_OPTION = 'brawnbase_removing_leftover_copies';

	/**
	 * The keys of the copies whose deletion gave up, so the screen says the
	 * last delete did not finish and offers it again.
	 */
	public const FAILED_OPTION = 'brawnbase_failed_leftover_copies';

	/**
	 * How many runs a deletion gets before it gives up and says so: enough
	 * for a large copy a host's time limit splits over several runs, and
	 * never a retry every minute for good when a file cannot be removed.
	 */
	private const MAX_TRIES = 10;

	/**
	 * How long after a deletion starts the next try waits, should that run
	 * end before the copy is gone (a host's time limit).
	 */
	private const RETRY_SECONDS = 60;

	/**
	 * Adds the tests WordPress's Site Health screen runs.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( __CLASS__, 'add_tests' ) );
	}

	/**
	 * `site_status_tests`: the findings that hold now, as direct tests.
	 *
	 * @param mixed $tests The tests so far, as another plugin's filter left them.
	 * @return array<string, mixed>
	 */
	public static function add_tests( $tests ): array {
		$tests = is_array( $tests ) ? $tests : array();

		if ( array() !== self::leftover_copies() ) {
			$tests['direct']['brawnbase_restore_leftover_copy'] = array(
				'label' => __( 'A restore left a copy of this site\'s files', 'brawnbase' ),
				'test'  => array( __CLASS__, 'leftover_copy' ),
			);
		}

		return $tests;
	}

	/**
	 * The leftover copies' finding: first the one a restore that could not be
	 * put back left, which is never to be deleted ({@see self::copies()}),
	 * then those a person may delete.
	 *
	 * @return array<string, mixed>
	 */
	public static function leftover_copy(): array {
		$deletable   = self::copies();
		$waiting     = array_values( array_diff( self::leftover_copies(), $deletable ) );
		$description = '';

		if ( array() !== $waiting ) {
			$description .= '<p>' . esc_html__( 'A restore could not restore this site\'s previous files, and this folder can be the only copy of them. Do not delete it: contact support.', 'brawnbase' ) . '</p>' . self::path_list( $waiting );
		}

		if ( array() !== $deletable ) {
			$description .= '<p>' . esc_html__( 'A restore left files this site had before it in these folders: it kept this site\'s previous copies of the files it restored, moved aside plugins, themes and must-use plugins added since the backup, was interrupted, could not restore something, or set aside something made while it ran. Brawnbase never deletes them on its own, since they can be the only copy of those files. Once you have checked that the site is working, delete them, on Brawnbase\'s Backup tab while this site is connected, or with your host\'s file manager.', 'brawnbase' ) . '</p>' . self::path_list( $deletable );
		}

		return array(
			'label'       => __( 'A restore left a copy of this site\'s files', 'brawnbase' ),
			'status'      => 'recommended',
			'badge'       => array(
				'label' => __( 'Brawnbase', 'brawnbase' ),
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => '',
			'test'        => 'brawnbase_restore_leftover_copy',
		);
	}

	/**
	 * Folders as a list, escaped.
	 *
	 * @param array<int, string> $paths The folders.
	 */
	private static function path_list( array $paths ): string {
		$items = '';

		foreach ( $paths as $path ) {
			$items .= '<li><code>' . esc_html( $path ) . '</code></li>';
		}

		return '<ul>' . $items . '</ul>';
	}

	/**
	 * The leftover copies the Backup screen offers to delete: every one
	 * Site Health lists except the snapshot and set-aside copy a swap's
	 * journal names (`plans/phase_112.md` `112.14`). A swap
	 * that could not be put back (`STATE_STUCK`) keeps restores off and
	 * tells the person its snapshot holds the site's previous files, so that
	 * copy waits for support; deleting it would leave the journal pointing at
	 * nothing (`plans/phase_113.md` `113.1`).
	 *
	 * @return array<int, string>
	 */
	public static function copies(): array {
		require_once __DIR__ . '/class-brawnbase-restore-swap.php';

		$journal = Brawnbase_Restore_Swap::journal();

		if ( null === $journal ) {
			return self::leftover_copies();
		}

		$journal_copies = array_map(
			static fn ( string $path ): string => wp_normalize_path( untrailingslashit( $path ) ),
			array_values( array_filter( array( $journal['snapshot'], $journal['set_aside'] ) ) )
		);

		return array_values(
			array_filter(
				self::leftover_copies(),
				static function ( string $path ) use ( $journal_copies ): bool {
					return ! in_array( untrailingslashit( $path ), $journal_copies, true );
				}
			)
		);
	}

	/**
	 * Queues the deletion of the copy a key names, refused when none does.
	 *
	 * @param string $key A key from `copy_key()`.
	 * @return true|WP_Error
	 */
	public static function queue_removal( string $key ) {
		if ( null === self::copy_for_key( $key ) ) {
			return new WP_Error( 'brawnbase_copy_unknown', __( 'That copy is no longer listed, so nothing was deleted.', 'brawnbase' ) );
		}

		$removing = self::removing_tries();

		if ( ! array_key_exists( $key, $removing ) ) {
			$removing[ $key ] = 0;
			update_option( self::REMOVING_OPTION, $removing, false );
		}

		self::forget_failure( $key );

		if ( false === wp_next_scheduled( self::REMOVE_HOOK, array( $key ) ) ) {
			wp_schedule_single_event( time(), self::REMOVE_HOOK, array( $key ) );
		}

		return true;
	}

	/**
	 * The keys of the copies being deleted.
	 *
	 * @return list<string>
	 */
	public static function removing_keys(): array {
		return array_keys( self::removing_tries() );
	}

	/**
	 * The keys of the copies whose last deletion gave up.
	 *
	 * @return list<string>
	 */
	public static function failed_keys(): array {
		$value = get_option( self::FAILED_OPTION, array() );

		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * The copies being deleted, each key with the runs it has had.
	 *
	 * @return array<string, int>
	 */
	private static function removing_tries(): array {
		$value = get_option( self::REMOVING_OPTION, array() );
		$tries = array();

		foreach ( is_array( $value ) ? $value : array() as $key => $count ) {
			if ( is_string( $key ) && is_int( $count ) ) {
				$tries[ $key ] = $count;
			}
		}

		return $tries;
	}

	/**
	 * `REMOVE_HOOK`: deletes the copy, with the next try queued first, so a
	 * run the host stops part way is picked up again; waits while a restore
	 * runs, since that restore may be using the scratch folder. After
	 * `MAX_TRIES` runs that leave the copy in place it stops and marks it
	 * failed, so the screen says so instead of "Deleting…" for good.
	 *
	 * @param mixed $key The key the event was queued with.
	 */
	public static function remove_queued( $key ): void {
		$key  = is_string( $key ) ? $key : '';
		$path = self::copy_for_key( $key );

		if ( null === $path ) {
			self::forget_removal( $key );

			return;
		}

		wp_schedule_single_event( time() + self::RETRY_SECONDS, self::REMOVE_HOOK, array( $key ) );

		require_once __DIR__ . '/class-brawnbase-restore-run-state.php';

		if ( null !== Brawnbase_Restore_Run_State::get() ) {
			return;
		}

		$removing         = self::removing_tries();
		$tries            = ( $removing[ $key ] ?? 0 ) + 1;
		$removing[ $key ] = $tries;
		update_option( self::REMOVING_OPTION, $removing, false );

		Brawnbase_Restore_Local_Paths::remove_directory_recursive( $path );

		if ( ! is_dir( $path ) ) {
			wp_clear_scheduled_hook( self::REMOVE_HOOK, array( $key ) );
			self::forget_removal( $key );

			return;
		}

		if ( $tries >= self::MAX_TRIES ) {
			wp_clear_scheduled_hook( self::REMOVE_HOOK, array( $key ) );
			self::forget_removal( $key );

			$failed = self::failed_keys();

			if ( ! in_array( $key, $failed, true ) ) {
				$failed[] = $key;
				update_option( self::FAILED_OPTION, $failed, false );
			}
		}
	}

	/**
	 * Stops every queued deletion and forgets them, for the plugin's
	 * deactivation: no event of a plugin that is off is left to fire, and a
	 * copy never reads "Deleting…" when nothing is deleting it.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::REMOVE_HOOK );
		delete_option( self::REMOVING_OPTION );
	}

	/**
	 * Drops a key from the copies being deleted.
	 *
	 * @param string $key The key.
	 */
	private static function forget_removal( string $key ): void {
		$removing = self::removing_tries();
		unset( $removing[ $key ] );

		if ( array() === $removing ) {
			delete_option( self::REMOVING_OPTION );
		} else {
			update_option( self::REMOVING_OPTION, $removing, false );
		}

		self::forget_failure_unless_listed( $key );
	}

	/**
	 * Drops a key from the failed deletions.
	 *
	 * @param string $key The key.
	 */
	private static function forget_failure( string $key ): void {
		$failed = array_values( array_diff( self::failed_keys(), array( $key ) ) );

		if ( array() === $failed ) {
			delete_option( self::FAILED_OPTION );

			return;
		}

		update_option( self::FAILED_OPTION, $failed, false );
	}

	/**
	 * Drops a failed key once its copy is no longer listed, so the option
	 * never holds keys for copies that are gone.
	 *
	 * @param string $key The key.
	 */
	private static function forget_failure_unless_listed( string $key ): void {
		if ( null === self::copy_for_key( $key ) ) {
			self::forget_failure( $key );
		}
	}

	/**
	 * The key the Backup screen names a copy by: its path's hash, so a delete
	 * request carries no path of its own (`plans/phase_113.md` `113.1`, V7).
	 *
	 * @param string $path A path `copies()` returned.
	 */
	public static function copy_key( string $path ): string {
		return hash( 'sha256', $path );
	}

	/**
	 * The listed copy a key names, or null when none does: the delete
	 * request's only way to a path.
	 *
	 * @param string $key A key from `copy_key()`.
	 */
	public static function copy_for_key( string $key ): ?string {
		foreach ( self::copies() as $path ) {
			if ( hash_equals( self::copy_key( $path ), $key ) ) {
				return $path;
			}
		}

		return null;
	}

	/**
	 * Every leftover copy: every snapshot a restore since `112.1g` left in the
	 * scratch folder (`-kept-<time>`, one a swap that could not be put back
	 * names in its journal, or one an uninstall kept, whose journal went with
	 * it), except the one a swap that is still running is using. The scratch
	 * folder is read only once it has a name, so this never creates one.
	 *
	 * @return array<int, string>
	 */
	private static function leftover_copies(): array {
		$copies = array();

		require_once __DIR__ . '/class-brawnbase-restore-swap.php';

		$journal = Brawnbase_Restore_Swap::journal();
		$in_use  = null !== $journal && Brawnbase_Restore_Swap::STATE_STUCK !== $journal['state']
			? array_map( static fn ( string $path ): string => wp_normalize_path( untrailingslashit( $path ) ), array_values( array_filter( array( $journal['snapshot'], $journal['set_aside'] ) ) ) )
			: array();

		foreach ( Brawnbase_Scratch_Directory::snapshots() as $snapshot ) {
			if ( ! in_array( wp_normalize_path( untrailingslashit( $snapshot ) ), $in_use, true ) ) {
				$copies[] = $snapshot;
			}
		}

		return array_values( array_unique( array_map( 'wp_normalize_path', $copies ) ) );
	}
}
