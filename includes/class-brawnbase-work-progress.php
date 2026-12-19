<?php
/**
 * The steps of a backup or a full-site restore in progress, as the Backup screen shows them.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `plans/phase_105.md` `105.9q`: the running card names each step, the current
 * one's numbers and the time so far, where it once said only "Backing up…"
 * for 18 minutes. Read from the run's own local state, so drawing it needs no
 * cloud call: the uploader's parts, the dumper's tables and the walker's tally
 * of the files it has written.
 *
 * The same counts go to the cloud in the plugin's answer to its request to
 * carry on (`summary()`, `POST brawnbase/v1/work/advance`), so the dashboard
 * shows the step the card shows, with no request of the site's own.
 *
 * @phpstan-type Step array{label: string, detail: string, state: 'done'|'now'|'todo'}
 * @phpstan-type Bar array{done: int, total: int, label: string}
 * @phpstan-type Progress array{steps: list<Step>, bar: Bar|null, elapsed: string, leave: string, unreachable: string}
 * @phpstan-type Counts array{done?: int, total?: int, files?: int, bytes?: int}
 * @phpstan-type Current array{kind: 'backup'|'restore', keys: list<string>, position: int, counts: list<Counts>, started_at: mixed}
 * @phpstan-type Summary array{kind: 'backup'|'restore', step: string, steps: list<string>, done: int|null, total: int|null, files: int|null, bytes: int|null}
 */
final class Brawnbase_Work_Progress {

	private const DONE = 'done';

	private const NOW = 'now';

	private const TODO = 'todo';

	/**
	 * Which step each archive phase is: `Brawnbase_Archive_Run_State`'s
	 * `PHASE_*` values, written out because a constant cannot wait for that
	 * class's lazy require.
	 */
	private const BACKUP_PHASES = array(
		'walking'                    => 'copying_files',
		'uploading_files'            => 'uploading_files',
		'dumping_database'           => 'saving_database',
		'uploading_database'         => 'uploading_database',
		// A failed dump is being reported to the cloud: still the database's
		// step, never its upload.
		'reporting_database_failure' => 'saving_database',
	);

	/**
	 * Which step each restore phase is: `Brawnbase_Restore_Run_State`'s
	 * `PHASE_*` values, written out for the same reason.
	 */
	private const RESTORE_PHASES = array(
		'checking_files'       => 'checking_files',
		'fetching_files'       => 'fetching_files',
		'downloading_files'    => 'downloading_files',
		'downloading_database' => 'downloading_database',
		'unpacking_files'      => 'unpacking_files',
		// `docs/adr/0129`: comparing the plugins and themes with the site's
		// is part of putting the files back, as 1.5.x's WordPress.org check
		// was, which a run state begun before the update may still name.
		'comparing_code'       => 'unpacking_files',
		'fetching_packages'    => 'unpacking_files',
		'importing_database'   => 'importing_database',
	);

	/**
	 * The restore's steps while one is in progress, else the backup's while one
	 * runs, else null.
	 *
	 * @param string|null $running_backup_id The run the cloud lists as running on this site, if any.
	 * @param bool        $drive_unreachable Whether the cloud could not reach this site to keep its work moving (`driveUnreachable`).
	 * @return Progress|null
	 */
	public static function view_model( ?string $running_backup_id, bool $drive_unreachable ): ?array {
		self::load();

		$current = null !== Brawnbase_Restore_Run_State::get() ? self::current() : null;

		if ( null === $current && null !== $running_backup_id ) {
			$backup  = Brawnbase_Archive_Run_State::get();
			$current = null !== $backup
				? self::backup_current( $backup )
				: self::backup_waiting( Brawnbase_Archive_Run_State::is_finished( $running_backup_id ) );
		}

		if ( null === $current ) {
			return null;
		}

		$labels  = self::labels( $current['keys'] );
		$details = array();

		foreach ( $current['keys'] as $position => $key ) {
			$details[] = self::detail( $key, $current['counts'][ $position ] );
		}

		$counts = $current['counts'][ $current['position'] ] ?? array();

		return self::with_words(
			self::steps( $labels, $details, $current['position'] ),
			self::bar( $counts ),
			$current['started_at'],
			$drive_unreachable
		);
	}

	/**
	 * The step this site is on and its numbers, for the cloud's dashboard, from
	 * local state alone; null while this site has no backup or restore under
	 * way.
	 *
	 * @return Summary|null
	 */
	public static function summary(): ?array {
		self::load();

		$current = self::current();

		if ( null === $current ) {
			return null;
		}

		$counts = $current['counts'][ $current['position'] ] ?? array();

		return array(
			'kind'  => $current['kind'],
			'step'  => $current['keys'][ $current['position'] ] ?? 'finishing',
			// `105.9ae`: which steps this run has, since a restore of only what
			// changed has two the whole-archive one does not.
			'steps' => $current['keys'],
			'done'  => $counts['done'] ?? null,
			'total' => $counts['total'] ?? null,
			'files' => $counts['files'] ?? null,
			'bytes' => $counts['bytes'] ?? null,
		);
	}

	/**
	 * The work under way on this site: a restore first, since a backup yields
	 * to one.
	 *
	 * @return Current|null
	 */
	private static function current(): ?array {
		$restore = Brawnbase_Restore_Run_State::get();

		if ( null !== $restore ) {
			return self::restore_current( $restore );
		}

		$backup = Brawnbase_Archive_Run_State::get();

		return null === $backup ? null : self::backup_current( $backup );
	}

	/**
	 * A backup's steps from its local state.
	 *
	 * @param array<string, mixed> $state The archive run state.
	 * @return Current
	 */
	private static function backup_current( array $state ): array {
		$keys   = self::backup_keys();
		$counts = array(
			'copying_files'      => self::walk_counts( is_array( $state['walker'] ?? null ) ? $state['walker'] : null ),
			'uploading_files'    => self::upload_counts( is_array( $state['files_upload'] ?? null ) ? $state['files_upload'] : null ),
			'saving_database'    => self::dump_counts( is_array( $state['dumper'] ?? null ) ? $state['dumper'] : null ),
			'uploading_database' => self::upload_counts( is_array( $state['database_upload'] ?? null ) ? $state['database_upload'] : null ),
		);

		return array(
			'kind'       => 'backup',
			'keys'       => $keys,
			'position'   => max( 0, self::position( array_slice( $keys, 0, -1 ), self::BACKUP_PHASES[ (string) ( $state['phase'] ?? '' ) ] ?? '' ) ),
			'counts'     => array_map( static fn ( string $key ): array => $counts[ $key ] ?? array(), $keys ),
			'started_at' => $state['started_at'] ?? null,
		);
	}

	/**
	 * A running backup with no local state: it has not reached this site yet,
	 * or this site has finished its part and the cloud is finishing.
	 *
	 * @param bool $finished Whether this site has finished its part of the run.
	 * @return Current
	 */
	private static function backup_waiting( bool $finished ): array {
		$keys = self::backup_keys();

		return array(
			'kind'       => 'backup',
			'keys'       => $keys,
			'position'   => $finished ? count( $keys ) - 1 : 0,
			'counts'     => array_fill( 0, count( $keys ), array() ),
			'started_at' => null,
		);
	}

	/**
	 * A full-site restore's steps from its local state.
	 *
	 * @param array<string, mixed> $state The restore run state.
	 * @return Current
	 */
	private static function restore_current( array $state ): array {
		$chain  = is_array( $state['files_chain'] ?? null ) ? $state['files_chain'] : array();
		$counts = array(
			'downloading_files' => count( $chain ) > 1
				? array(
					'done'  => min( (int) ( $state['files_chain_index'] ?? 0 ), count( $chain ) ),
					'total' => count( $chain ),
				)
				: array(),
		);

		// `plans/phase_105.md` `105.9ae`: a restore of only what changed checks
		// the site's files, then downloads the changed ones, in place of
		// downloading every archive.
		if ( 'per_file' === ( $state['files_mode'] ?? null ) && is_array( $state['per_file'] ?? null ) ) {
			$keys                     = array( 'checking_files', 'fetching_files', 'downloading_database', 'unpacking_files', 'importing_database' );
			$counts['checking_files'] = self::check_counts( $state['per_file'] );
			$counts['fetching_files'] = self::fetch_counts( $state );
		} else {
			$keys = array( 'downloading_files', 'downloading_database', 'unpacking_files', 'importing_database' );
		}

		// `docs/adr/0129`: the plugins and themes compared with the site's,
		// part of putting the files back.
		if ( 'comparing_code' === ( $state['phase'] ?? null ) && is_array( $state['code_compared'] ?? null ) && array() !== $state['code_compared'] ) {
			require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-code-comparison.php';

			$counts['unpacking_files'] = Brawnbase_Restore_Code_Comparison::counts( $state['code_compared'] );
		}

		return array(
			'kind'       => 'restore',
			'keys'       => $keys,
			'position'   => self::position( $keys, self::RESTORE_PHASES[ (string) ( $state['phase'] ?? '' ) ] ?? '' ),
			'counts'     => array_map( static fn ( string $key ): array => $counts[ $key ] ?? array(), $keys ),
			'started_at' => $state['started_at'] ?? null,
		);
	}

	/**
	 * The site files checked, of all the list names, once the list is in.
	 *
	 * @param array<string, mixed> $check The run's `per_file` state.
	 * @return Counts
	 */
	private static function check_counts( array $check ): array {
		$total = (int) ( $check['file_count'] ?? 0 );

		if ( empty( $check['listed'] ) || $total < 1 ) {
			return array();
		}

		return array(
			'done'  => min( (int) ( $check['checked'] ?? 0 ), $total ),
			'total' => $total,
		);
	}

	/**
	 * The bytes downloaded, of all the changed files need, as they arrive.
	 *
	 * @param array<string, mixed> $state The restore's run state.
	 * @return Counts
	 */
	private static function fetch_counts( array $state ): array {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-file-fetch.php';

		$progress = Brawnbase_Restore_File_Fetch::progress( $state );

		return $progress['total'] < 1 ? array() : $progress;
	}

	/**
	 * A backup's step keys, in order: only the parts this site captures, as
	 * the cloud's dashboard lists them (`/code-review high`, third pass). A
	 * content-only backup leaves the site nothing to do, so it shows only
	 * Brawnbase finishing; with the database switched off, no database steps.
	 *
	 * @return list<string>
	 */
	private static function backup_keys(): array {
		// The cloud's `/work/advance` builds this summary in a REST request,
		// where the bootstrap loads neither class (it loads them for wp-admin).
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-sync.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-page.php';

		$components = Brawnbase_Settings_Page::capture_components_option();
		$keys       = array();

		if ( in_array( true, $components, true ) ) {
			$keys[] = 'copying_files';
			$keys[] = 'uploading_files';

			if ( ! empty( $components['database'] ) ) {
				$keys[] = 'saving_database';
				$keys[] = 'uploading_database';
			}
		}

		$keys[] = 'finishing';

		return $keys;
	}

	/**
	 * Each step's name, in the order of `$keys`.
	 *
	 * @param string[] $keys The steps shown.
	 * @phpstan-param list<string> $keys
	 * @return string[]
	 */
	private static function labels( array $keys ): array {
		$names = array(
			'checking_files'       => __( 'Checking your site\'s files', 'brawnbase' ),
			'fetching_files'       => __( 'Downloading changed files', 'brawnbase' ),
			'downloading_files'    => __( 'Downloading the files', 'brawnbase' ),
			'downloading_database' => __( 'Downloading the database', 'brawnbase' ),
			'unpacking_files'      => __( 'Restoring the files', 'brawnbase' ),
			'importing_database'   => __( 'Restoring the database', 'brawnbase' ),
			'copying_files'        => __( 'Copying files', 'brawnbase' ),
			'uploading_files'      => __( 'Uploading files', 'brawnbase' ),
			'saving_database'      => __( 'Saving the database', 'brawnbase' ),
			'uploading_database'   => __( 'Uploading the database', 'brawnbase' ),
			'finishing'            => __( 'Finishing in Brawnbase', 'brawnbase' ),
		);

		return array_map( static fn ( string $key ): string => $names[ $key ] ?? $key, $keys );
	}

	/**
	 * The files written so far, from the walker's tally (`count_written()`).
	 *
	 * @param array<string, mixed>|null $walker The walker's state.
	 * @return Counts
	 */
	private static function walk_counts( ?array $walker ): array {
		$files = 0;
		$bytes = 0;

		foreach ( (array) ( $walker['tally'] ?? array() ) as $counted ) {
			$files += (int) ( $counted['files'] ?? 0 );
			$bytes += (int) ( $counted['bytes'] ?? 0 );
		}

		return 0 === $files ? array() : array(
			'files' => $files,
			'bytes' => $bytes,
		);
	}

	/**
	 * The parts uploaded, once the cloud has said how many there are.
	 *
	 * @param array<string, mixed>|null $upload The uploader's state.
	 * @return Counts
	 */
	private static function upload_counts( ?array $upload ): array {
		$parts = (int) ( $upload['part_count'] ?? 0 );

		if ( $parts < 2 ) {
			return array();
		}

		return array(
			'done'  => max( 0, min( (int) ( $upload['next_part_number'] ?? 1 ) - 1, $parts ) ),
			'total' => $parts,
		);
	}

	/**
	 * The tables saved, of all of them.
	 *
	 * @param array<string, mixed>|null $dumper The dumper's state.
	 * @return Counts
	 */
	private static function dump_counts( ?array $dumper ): array {
		if ( null === $dumper ) {
			return array();
		}

		$left  = count( (array) ( $dumper['tables_remaining'] ?? array() ) ) + ( null !== ( $dumper['current_table'] ?? null ) ? 1 : 0 );
		$saved = (int) ( $dumper['tables_dumped'] ?? 0 );

		return array(
			'done'  => $saved,
			'total' => $saved + $left,
		);
	}

	/**
	 * A step's numbers in words.
	 *
	 * @param string $key    The step.
	 * @param array  $counts Its counts.
	 * @phpstan-param Counts $counts
	 */
	private static function detail( string $key, array $counts ): string {
		if ( isset( $counts['files'], $counts['bytes'] ) ) {
			return sprintf(
				/* translators: 1: number of files, 2: their size, e.g. "14.5 MB". */
				_n( '%1$s file · %2$s', '%1$s files · %2$s', $counts['files'], 'brawnbase' ),
				number_format_i18n( $counts['files'] ),
				Brawnbase_Byte_Size::label( $counts['bytes'] )
			);
		}

		if ( ! isset( $counts['done'], $counts['total'] ) ) {
			return '';
		}

		if ( 'saving_database' === $key ) {
			return sprintf(
				/* translators: 1: tables saved so far, 2: tables in all. */
				__( '%1$s of %2$s tables', 'brawnbase' ),
				number_format_i18n( $counts['done'] ),
				number_format_i18n( $counts['total'] )
			);
		}

		if ( 'checking_files' === $key ) {
			return sprintf(
				/* translators: 1: files checked so far, 2: files in all. */
				__( '%1$s of %2$s files', 'brawnbase' ),
				number_format_i18n( $counts['done'] ),
				number_format_i18n( $counts['total'] )
			);
		}

		if ( 'fetching_files' === $key ) {
			return sprintf(
				/* translators: 1: size downloaded so far, 2: size in all, e.g. "38 MB of 41 MB". */
				__( '%1$s of %2$s', 'brawnbase' ),
				Brawnbase_Byte_Size::label( $counts['done'] ),
				Brawnbase_Byte_Size::label( $counts['total'] )
			);
		}

		if ( 'downloading_files' === $key ) {
			return sprintf(
				/* translators: 1: the archive being downloaded, 2: how many there are. */
				__( 'archive %1$s of %2$s', 'brawnbase' ),
				number_format_i18n( min( $counts['done'] + 1, $counts['total'] ) ),
				number_format_i18n( $counts['total'] )
			);
		}

		return sprintf(
			/* translators: 1: the part being uploaded, 2: how many parts there are. */
			__( 'part %1$s of %2$s', 'brawnbase' ),
			number_format_i18n( min( $counts['done'] + 1, $counts['total'] ) ),
			number_format_i18n( $counts['total'] )
		);
	}

	/**
	 * The current step's bar, where it has a total to count against.
	 *
	 * @param array $counts The current step's counts.
	 * @phpstan-param Counts $counts
	 * @return Bar|null
	 */
	private static function bar( array $counts ): ?array {
		if ( ! isset( $counts['done'], $counts['total'] ) || $counts['total'] < 1 ) {
			return null;
		}

		return array(
			'done'  => $counts['done'],
			'total' => $counts['total'],
			'label' => __( 'Progress of the current step', 'brawnbase' ),
		);
	}

	/**
	 * Each step marked done, now or still to come.
	 *
	 * @param string[] $labels  Each step's name.
	 * @param string[] $details Each step's numbers, shown on the current step only.
	 * @param int      $current The current step's position.
	 * @return list<Step>
	 */
	private static function steps( array $labels, array $details, int $current ): array {
		$steps = array();

		foreach ( $labels as $position => $label ) {
			$state   = $position < $current ? self::DONE : ( $position === $current ? self::NOW : self::TODO );
			$steps[] = array(
				'label'  => $label,
				'detail' => self::NOW === $state ? ( $details[ $position ] ?? '' ) : '',
				'state'  => $state,
			);
		}

		return $steps;
	}

	/**
	 * Where `$key` falls in `$order`; a phase off the list (a failure being
	 * reported) reads as the last step listed.
	 *
	 * @param string[] $order The steps in order.
	 * @param string   $key   The run's step.
	 */
	private static function position( array $order, string $key ): int {
		$position = array_search( $key, $order, true );

		return false === $position ? count( $order ) - 1 : (int) $position;
	}

	/**
	 * The run states this class reads.
	 */
	private static function load(): void {
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-settings-page.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-archive-run-state.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-local-paths.php';
		require_once BRAWNBASE_DIR . 'includes/class-brawnbase-restore-run-state.php';
	}

	/**
	 * The steps with the time so far and the card's closing words.
	 *
	 * @param array      $steps             The steps.
	 * @param array|null $bar               The current step's bar, if it has one.
	 * @param mixed      $started_at        When this site began its part, a Unix time.
	 * @param bool       $drive_unreachable Whether the cloud could not reach this site.
	 * @phpstan-param list<Step> $steps
	 * @phpstan-param Bar|null $bar
	 * @return Progress
	 */
	private static function with_words( array $steps, ?array $bar, $started_at, bool $drive_unreachable ): array {
		$elapsed = '';

		if ( is_int( $started_at ) && $started_at > 0 ) {
			$seconds = max( 0, time() - $started_at );
			$elapsed = sprintf(
				/* translators: %s: minutes and seconds, e.g. "2:05". */
				__( '%s elapsed', 'brawnbase' ),
				sprintf( '%d:%02d', intdiv( $seconds, 60 ), $seconds % 60 )
			);
		}

		return array(
			'steps'       => $steps,
			'bar'         => $bar,
			'elapsed'     => $elapsed,
			'leave'       => __( 'You can leave this page. The work carries on, and this card updates while it is open.', 'brawnbase' ),
			'unreachable' => $drive_unreachable
				? __( 'Brawnbase can\'t reach this site, so the work moves only when WordPress runs its scheduled tasks. This can take a few minutes per step.', 'brawnbase' )
				: '',
		);
	}
}
