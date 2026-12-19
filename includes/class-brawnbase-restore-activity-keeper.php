<?php
/**
 * Keeps a site's members and their activity through a full-site restore.
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-brawnbase-archive-log.php';
require_once __DIR__ . '/class-brawnbase-restore-scratch-tables.php';
require_once __DIR__ . '/class-brawnbase-restore-staged-tables.php';
require_once __DIR__ . '/class-brawnbase-restore-keep-map.php';

/**
 * "Restore content, keep members and their activity" (`docs/adr/0098`), built
 * around `Brawnbase_Database_Importer` in three parts, each surviving a tick
 * that ends anywhere:
 *
 * 1. **Keep** ({@see self::prepare()}), its own tick before the dump's first
 *    statement: the live rows to keep are copied into the
 *    `Brawnbase_Restore_Scratch_Tables::kept()` tables, and the tables kept
 *    whole are listed so the import skips their statements. Nothing on the
 *    site changes, so a tick that dies here is simply run again.
 * 2. **Restore**: the dump imports as before, without the skipped tables.
 * 3. **Merge** ({@see self::merge()}): one step at a time, each one either
 *    reading only what no later step changes or deleting what it then
 *    writes, so a step run twice ends as it did run once.
 *
 * Every table's counter is also recorded in part 1 and set past the live
 * site's in part 3, in both modes (d5.4): an order number, a post id or a
 * member id the live site handed out is never handed out again.
 *
 * **The account rule (d4) is this class's own, and nothing switches it off.**
 * A member account is one whose every role is a member role in
 * {@see Brawnbase_Restore_Keep_Map::member_roles()}, with no user level.
 * Every key of its capabilities counts, whatever its value: `WP_User` grants
 * a role's capabilities for any key that names a role, `false` included
 * (`WP_User::get_role_caps()`, WordPress 7.1), so a key set to false is no
 * proof of no privilege. Only member accounts are kept from the live site,
 * and only when the backup holds the same account as a member or does not
 * hold it at all. Kept accounts lose their reset keys and application
 * passwords, and every account loses its sessions.
 *
 * **Two tables' text columns are compared as bytes** (`CAST( … AS BINARY )`):
 * a restored table has the backup's collation and a bookkeeping table the
 * server's default, and MariaDB 11.4 refuses to compare its
 * `utf8mb4_uca1400_ai_ci` default with WordPress's `utf8mb4_unicode_520_ci`
 * (measured, `plans/phase_87.md` `87.2o`). Post types are slugs, so bytes are
 * what they are compared on anyway.
 *
 * Runs only on this site's own database (the plugin's own scratch tables and
 * the rows it held a moment before), so it trusts nothing the cloud sends:
 * the map is compiled in, and the mode was chosen in wp-admin.
 *
 * @phpstan-type Plan array{keep: bool, groups: list<string>, held_back: list<array{group: string, reason: string, from: string, to: string}>}
 * @phpstan-type Prepared array<string, mixed>
 */
final class Brawnbase_Restore_Activity_Keeper {

	use Brawnbase_Archive_Log;

	/**
	 * Users read per query while sorting accounts, bounding memory on a site
	 * with many members.
	 */
	private const ACCOUNT_BATCH = 1000;

	/**
	 * Posts recounted per query (`wp_update_comment_count_now()`).
	 */
	private const RECOUNT_BATCH = 500;

	/**
	 * How many set-aside rows and orphaned kept rows the result names one by
	 * one; the rest are counted.
	 */
	private const LISTED_LIMIT = 50;

	/**
	 * The merge's steps, in order. "Restore everything" ends every session
	 * too, as the screen promises whichever is chosen (d4.6: a session stolen
	 * before the backup is otherwise still good, and a flagged site restores
	 * everything by default). The counters (d5.4) are moved by the switch,
	 * past the old copy of each table it replaced, so they also pass what
	 * visitors added while the import ran (`plans/phase_112.md` `112.5c`,
	 * `Brawnbase_Restore_Staged_Tables::carry_counters()`).
	 */
	private const KEEP_STEPS = array( 'decide_accounts', 'replace_accounts', 'credentials', 'sessions', 'posts', 'host_meta', 'comment_counts', 'term_counts', 'plugin_counts', 'orphans' );

	private const EVERYTHING_STEPS = array( 'sessions' );

	/**
	 * This site's installed plugins, as `folder/main-file.php` by folder,
	 * active or not: the one list the plan (d9) and the restore dialog (d6)
	 * read, so what the dialog says is kept is what the restore keeps.
	 *
	 * @return array<string, string>
	 */
	public static function installed_plugin_files(): array {
		// A persistent object cache may still hold the list from before.
		wp_cache_delete( 'plugins', 'plugins' );

		$files = array();

		foreach ( array_keys( get_plugins() ) as $file ) {
			$folder = strstr( (string) $file, '/', true );

			if ( false !== $folder ) {
				$files[ $folder ] = (string) $file;
			}
		}

		return $files;
	}

	/**
	 * Which groups of the keep map this restore keeps (d9): a group with no
	 * plugin folder always; a plugin's group only when that plugin is
	 * installed and every installed plugin of the group has the same version
	 * in the backup as on the live site. With no copy of the backup's plugins
	 * (a backup without files), no plugin group is kept, since what the
	 * backup's database expects of a plugin's tables cannot be known.
	 *
	 * @param bool                       $keep            The mode chosen in wp-admin.
	 * @param array<string, string>      $live_versions   Each plugin folder's version before the restore.
	 * @param array<string, string>|null $backup_versions Each plugin folder's version in the backup's files, or null when the backup holds no files.
	 * @return Plan
	 */
	public static function plan( bool $keep, array $live_versions, ?array $backup_versions ): array {
		$plan = array(
			'keep'      => $keep,
			'groups'    => array(),
			'held_back' => array(),
		);

		if ( ! $keep ) {
			return $plan;
		}

		foreach ( Brawnbase_Restore_Keep_Map::groups() as $key => $group ) {
			if ( array() === $group['plugin_folders'] ) {
				$plan['groups'][] = $key;

				continue;
			}

			$installed = array_values( array_intersect( $group['plugin_folders'], array_keys( $live_versions ) ) );

			if ( array() === $installed ) {
				continue;
			}

			if ( null === $backup_versions ) {
				$plan['held_back'][] = array(
					'group'  => $key,
					'reason' => 'no_files',
					'from'   => '',
					'to'     => '',
				);

				continue;
			}

			$changed = null;

			foreach ( $installed as $folder ) {
				if ( ( $backup_versions[ $folder ] ?? null ) !== $live_versions[ $folder ] ) {
					$changed = $folder;

					break;
				}
			}

			if ( null === $changed ) {
				$plan['groups'][] = $key;

				continue;
			}

			$plan['held_back'][] = array(
				'group'  => $key,
				'reason' => 'version',
				'from'   => (string) ( $backup_versions[ $changed ] ?? '' ),
				'to'     => $live_versions[ $changed ],
			);
		}

		return $plan;
	}

	/**
	 * The folders kept from the live site's files under `$plan`, as the
	 * unpacker's rules (relative to `ABSPATH`).
	 *
	 * @param array{keep: bool, groups: array<int, string>, held_back: array<int, array{group: string, reason: string, from: string, to: string}>} $plan {@see self::plan()}.
	 * @return list<string>
	 */
	public static function kept_folders( array $plan ): array {
		if ( ! $plan['keep'] ) {
			return array();
		}

		$groups  = Brawnbase_Restore_Keep_Map::groups();
		$folders = array();

		foreach ( $plan['groups'] as $key ) {
			$folders = array_merge( $folders, $groups[ $key ]['folders'] ?? array() );
		}

		return array_values( array_unique( $folders ) );
	}

	/**
	 * Part 1, keep: records every counter and, in the keep mode, copies the
	 * live rows to keep. Run before the dump's first statement, as a tick of
	 * its own; nothing here changes the site's own tables.
	 *
	 * @param array{keep: bool, groups: array<int, string>, held_back: array<int, array{group: string, reason: string, from: string, to: string}>} $plan {@see self::plan()}.
	 * @param string|null                                                                                                                          $source_prefix The prefix the dump records, or null when it records none.
	 * @return Prepared The importer keeps it in its state and hands it back.
	 */
	public static function prepare( array $plan, ?string $source_prefix ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		Brawnbase_Restore_Scratch_Tables::drop();

		$prepared = array(
			'keep'       => false,
			'steps_done' => array(),
			'failed'     => 0,
			'held_back'  => $plan['held_back'],
			'report'     => array(),
		);

		if ( ! $plan['keep'] ) {
			return $prepared;
		}

		// Keeping merges rows into tables the dump writes under the prefix it
		// records; a dump from before the site changed its prefix, or one that
		// records none, writes tables this cannot name. Restoring everything
		// instead would restore more than the owner chose, so the restore is
		// refused while nothing has changed, as d10 refuses what it cannot
		// keep.
		if ( $source_prefix !== $wpdb->prefix ) {
			self::log_archive_message( 'restore that keeps members: the backup records another table prefix, or none, so the database was not restored.' );
			$prepared['abort'] = 'prefix';

			return $prepared;
		}

		$groups      = Brawnbase_Restore_Keep_Map::groups();
		$kept_groups = array_values( array_intersect( $plan['groups'], array_keys( $groups ) ) );
		$held_keys   = array_column( $plan['held_back'], 'group' );

		$held_tables     = array();
		$held_post_types = array();
		$backup_meta     = array();

		foreach ( $held_keys as $key ) {
			$held_tables     = array_merge( $held_tables, self::table_names( $groups[ $key ]['tables'] ?? array() ) );
			$held_post_types = array_merge( $held_post_types, array_column( $groups[ $key ]['post_types'] ?? array(), 'name' ) );
			$backup_meta     = array_merge( $backup_meta, $groups[ $key ]['user_meta'] ?? array() );
		}

		$skip       = array();
		$post_types = array();
		$refers_to  = array();
		$host_meta  = array();
		$type_group = array();
		$live       = self::live_tables();

		foreach ( $kept_groups as $key ) {
			foreach ( self::table_names( $groups[ $key ]['tables'] ) as $table ) {
				if ( in_array( $table, $live, true ) && ! in_array( $table, $held_tables, true ) ) {
					$skip[] = $table;
				}
			}

			foreach ( $groups[ $key ]['post_types'] as $type ) {
				if ( in_array( $type['name'], $held_post_types, true ) ) {
					continue;
				}

				$post_types[]                  = $type['name'];
				$refers_to[ $type['name'] ]    = $type['refers_to'];
				$type_group[ $type['name'] ][] = $key;
			}

			foreach ( $groups[ $key ]['post_meta'] as $meta ) {
				$host_meta[] = $meta;
			}
		}

		$prepared['keep']             = true;
		$prepared['skip_tables']      = array_values( array_unique( $skip ) );
		$prepared['post_types']       = array_values( array_unique( $post_types ) );
		$prepared['refers_to']        = $refers_to;
		$prepared['type_group']       = $type_group;
		$prepared['host_meta']        = $host_meta;
		$prepared['backup_user_meta'] = array_values( array_unique( $backup_meta ) );
		$prepared['groups']           = $kept_groups;

		// Nothing the dump writes has run yet. A copy the database refused
		// here would lose what it should have kept once the dump replaces the
		// tables, so any refusal stops the restore before its first statement.
		if ( ! self::create_kept_tables() ) {
			$prepared['abort'] = 'keep_failed';

			return $prepared;
		}

		$failed                      = 0;
		$prepared['privileged_live'] = self::keep_member_accounts( $failed );
		$failed                     += self::keep_posts( $prepared['post_types'] );
		$failed                     += self::keep_host_meta( $host_meta );

		if ( 0 < $failed ) {
			$prepared['abort'] = 'keep_failed';

			return $prepared;
		}

		$prepared['report']['kept'] = self::kept_counts( $prepared, $kept_groups );

		if ( in_array( $wpdb->comments, $prepared['skip_tables'], true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for the result.
			$prepared['report']['comments_kept'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->comments ) );
		}

		return $prepared;
	}

	/**
	 * Whether the import skips the dump's statements for `$table`: a table
	 * kept whole, as the live site has it (d2).
	 *
	 * @param array<string, mixed> $prepared {@see self::prepare()}.
	 * @param string               $table    The table a statement writes.
	 */
	public static function skips( array $prepared, string $table ): bool {
		return ! empty( $prepared['keep'] ) && in_array( $table, (array) ( $prepared['skip_tables'] ?? array() ), true );
	}

	/**
	 * Part 3, merge: runs steps until `$deadline`, at least one.
	 *
	 * @param array<string, mixed> $prepared {@see self::prepare()}, as the last tick left it.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return array{done: bool, prepared: Prepared}
	 */
	public static function merge( array $prepared, float $deadline ): array {
		$steps = empty( $prepared['keep'] ) ? self::EVERYTHING_STEPS : self::KEEP_STEPS;
		$first = true;

		// The recounts below read posts and terms through WordPress, from the
		// staged tables: `Brawnbase_Restore_Staged_Tables::against_staged()`,
		// the merge's only caller, empties this request's cache around it.

		// Steps are recorded by name, never by position: a plugin updated
		// between two ticks may run a list with a step added, and every step
		// is safe to run twice, but none may be skipped.
		$done = array_values( array_filter( (array) ( $prepared['steps_done'] ?? array() ), 'is_string' ) );
		$next = self::next_step( $steps, $done );

		while ( null !== $next && ( $first || microtime( true ) < $deadline ) ) {
			$first = false;

			if ( self::run_step( $next, $prepared, $deadline ) ) {
				$done[]                 = $next;
				$prepared['steps_done'] = $done;
			}

			$next = self::next_step( $steps, $done );
		}

		return array(
			'done'     => null === $next,
			'prepared' => $prepared,
		);
	}

	/**
	 * The first step not yet done, or null when every one is.
	 *
	 * @param array<int, string> $steps The steps, in order.
	 * @param array<int, string> $done  The steps done.
	 */
	private static function next_step( array $steps, array $done ): ?string {
		foreach ( $steps as $step ) {
			if ( ! in_array( $step, $done, true ) ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * What the restore kept, set aside and held back, for its result (d6).
	 *
	 * @param array<string, mixed> $prepared {@see self::merge()}'s, once done.
	 * @return array<string, mixed>
	 */
	public static function report( array $prepared ): array {
		return array_merge(
			(array) ( $prepared['report'] ?? array() ),
			array(
				'keep'      => ! empty( $prepared['keep'] ),
				'held_back' => (array) ( $prepared['held_back'] ?? array() ),
			)
		);
	}

	/**
	 * Runs one merge step.
	 *
	 * @param string               $step     One of {@see self::KEEP_STEPS}.
	 * @param array<string, mixed> $prepared Updated in place.
	 * @param float                $deadline A `microtime( true )` value, for the steps that loop.
	 * @return bool Whether the step finished; a looping step returns false to be called again.
	 */
	private static function run_step( string $step, array &$prepared, float $deadline ): bool {
		switch ( $step ) {
			case 'decide_accounts':
				return self::decide_accounts( $prepared );
			case 'replace_accounts':
				$prepared['failed'] += self::replace_accounts( $prepared );

				return true;
			case 'credentials':
				$prepared['failed'] += self::end_credentials();

				return true;
			case 'sessions':
				$prepared['failed']                  += self::end_sessions();
				$prepared['report']['sessions_ended'] = true;

				return true;
			case 'posts':
				$prepared['failed'] += self::merge_posts( $prepared );

				return true;
			case 'host_meta':
				$prepared['failed'] += self::merge_host_meta( $prepared );

				return true;
			case 'comment_counts':
				return self::recount_comments( $prepared, $deadline );
			case 'term_counts':
				self::recount_terms( array_values( array_map( 'intval', (array) ( $prepared['term_taxonomy_ids'] ?? array() ) ) ) );

				return true;
			case 'plugin_counts':
				self::recount_plugins( array_values( array_filter( (array) ( $prepared['groups'] ?? array() ), 'is_string' ) ) );

				return true;
			case 'orphans':
				$prepared['report']['orphans'] = self::orphans( $prepared );

				return true;
		}

		return true;
	}

	/**
	 * The live site's tables on this prefix, the scratch ones left out.
	 *
	 * @return list<string>
	 */
	private static function live_tables(): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the site's own table list.
		$tables = array_map( 'strval', $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) );

		return array_values( array_diff( $tables, Brawnbase_Restore_Scratch_Tables::all() ) );
	}

	/**
	 * The map's `{prefix}` names, on this site's prefix.
	 *
	 * @param array<int, string> $names Table names from the map.
	 * @return list<string>
	 */
	private static function table_names( array $names ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		return array_values(
			array_map(
				static function ( string $name ) use ( $wpdb ): string {
					return str_replace( '{prefix}', $wpdb->prefix, $name );
				},
				$names
			)
		);
	}

	/**
	 * Creates the kept-row tables, each shaped like the live table it holds
	 * rows of; the three bookkeeping ones hold ids.
	 */
	private static function create_kept_tables(): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$like = array(
			'posts'              => $wpdb->posts,
			'postmeta'           => $wpdb->postmeta,
			'hostmeta'           => $wpdb->postmeta,
			'term_relationships' => $wpdb->term_relationships,
			'term_taxonomy'      => $wpdb->term_taxonomy,
			'terms'              => $wpdb->terms,
			'termmeta'           => $wpdb->termmeta,
			'users'              => $wpdb->users,
			'usermeta'           => $wpdb->usermeta,
		);

		$failed = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the restore's own scratch tables; no WordPress API makes a table like another.
		foreach ( $like as $name => $source ) {
			$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', Brawnbase_Restore_Scratch_Tables::kept( $name ), $source ) );
			$failed += self::refused( "making the kept {$name} table" );
		}

		foreach ( array( 'accounts', 'take' ) as $name ) {
			$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( ID bigint(20) unsigned NOT NULL, PRIMARY KEY (ID) )', Brawnbase_Restore_Scratch_Tables::kept( $name ) ) );
			$failed += self::refused( "making the kept {$name} table" );
		}

		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( ID bigint(20) unsigned NOT NULL, post_type varchar(20) NOT NULL, PRIMARY KEY (ID) )', Brawnbase_Restore_Scratch_Tables::kept( 'hosts' ) ) );
		$failed += self::refused( 'making the kept hosts table' );

		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( tbl varchar(64) NOT NULL, ID bigint(20) unsigned NOT NULL, PRIMARY KEY (tbl, ID) )', Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' ) ) );
		$failed += self::refused( 'making the set-aside table' );
		// phpcs:enable

		return 0 === $failed;
	}

	/**
	 * Copies every live member account, with all its user meta, and returns
	 * the live accounts that are not members, which the result may name
	 * (d4.4).
	 *
	 * @param int $failed Raised by every statement the database refused.
	 * @return list<array{id: int, login: string, email: string, roles: list<string>}>
	 */
	private static function keep_member_accounts( int &$failed ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$privileged = array();
		$after      = 0;
		$accounts   = Brawnbase_Restore_Scratch_Tables::kept( 'accounts' );

		do {
			$batch   = self::accounts_after( $after );
			$members = array();

			foreach ( $batch as $account ) {
				$after = $account['id'];

				if ( $account['member'] ) {
					$members[] = $account['id'];

					continue;
				}

				$privileged[] = array(
					'id'    => $account['id'],
					'login' => $account['login'],
					'email' => $account['email'],
					'roles' => $account['roles'],
				);
			}

			if ( array() !== $members ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch table.
				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (ID) SELECT ID FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $members ), '%d' ) ) . ')', array_merge( array( $accounts, $wpdb->users ), $members ) ) );
				$failed += self::refused( 'listing member accounts' );
			}
			$full = count( $batch ) === self::ACCOUNT_BATCH;
		} while ( $full );

		$failed += self::copy_rows_listed( $wpdb->users, Brawnbase_Restore_Scratch_Tables::kept( 'users' ), 'ID', $accounts, 'ID' );
		$failed += self::copy_rows_listed( $wpdb->usermeta, Brawnbase_Restore_Scratch_Tables::kept( 'usermeta' ), 'user_id', $accounts, 'ID' );

		return $privileged;
	}

	/**
	 * One batch of accounts after `$after`, each with its standing as every
	 * one of its capability and level rows gives it ({@see self::standing()}).
	 *
	 * @param int    $after  The last id read.
	 * @param string $users  The users table to read.
	 * @param string $meta   Its user meta table.
	 * @return list<array{id: int, login: string, email: string, registered: string, member: bool, roles: list<string>}>
	 */
	private static function accounts_after( int $after, string $users = '', string $meta = '' ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$users = '' === $users ? $wpdb->users : $users;
		$meta  = '' === $meta ? $wpdb->usermeta : $meta;

		// The accounts first, then their capability rows: a JOIN returns an
		// account once per row, and an account can hold two (a buggy role
		// plugin, or an attacker's subscriber row beside an administrator's),
		// which listed it twice and split the batch's limit between them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a keyed scan of every account; get_users() would load each one's whole meta.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, user_login, user_email, user_registered FROM %i WHERE ID > %d ORDER BY ID LIMIT %d', $users, $after, self::ACCOUNT_BATCH ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		$standing = self::standing( $meta, array_map( 'intval', array_column( $rows, 'ID' ) ) );
		$accounts = array();

		foreach ( $rows as $row ) {
			$id         = (int) $row['ID'];
			$accounts[] = array(
				'id'         => $id,
				'login'      => (string) $row['user_login'],
				'email'      => (string) $row['user_email'],
				'registered' => (string) $row['user_registered'],
				'member'     => $standing[ $id ]['member'] ?? true,
				'roles'      => $standing[ $id ]['roles'] ?? array(),
			);
		}

		return $accounts;
	}

	/**
	 * Each account's standing from every capability and level row it holds:
	 * a member only when every one is a member's (d4.1), and every role key
	 * any of them names. WordPress reads one row; whichever it reads, an
	 * account with a privileged one is not kept as a member.
	 *
	 * @param string          $meta The user meta table.
	 * @param array<int, int> $ids  Account ids.
	 * @return array<int, array{member: bool, roles: list<string>}>
	 */
	private static function standing( string $meta, array $ids ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		$caps = $wpdb->prefix . 'capabilities';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every capability and level row of a batch of accounts.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, meta_key, meta_value FROM %i WHERE meta_key IN (%s, %s) AND user_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $meta, $caps, $wpdb->prefix . 'user_level' ), $ids ) ), ARRAY_A );

		$standing = array();

		foreach ( $ids as $id ) {
			$standing[ $id ] = array(
				'member' => true,
				'roles'  => array(),
			);
		}

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id = (int) $row['user_id'];

			if ( ! isset( $standing[ $id ] ) ) {
				continue;
			}

			$value = null === $row['meta_value'] ? null : (string) $row['meta_value'];
			$now   = $standing[ $id ];

			$standing[ $id ] = $caps === $row['meta_key']
				? array(
					'member' => $now['member'] && self::is_member( $value, null ),
					'roles'  => array_values( array_unique( array_merge( $now['roles'], self::roles_of( $value ) ) ) ),
				)
				: array(
					'member' => $now['member'] && self::is_member( null, $value ),
					'roles'  => $now['roles'],
				);
		}

		return $standing;
	}

	/**
	 * Whether an account is a member account (d4.1): every key of its stored
	 * capabilities is a member role, and its user level is 0 or absent. A
	 * value that is not a serialized array is never read as a member's.
	 *
	 * @param string|null $caps  The stored `{prefix}capabilities` value.
	 * @param string|null $level The stored `{prefix}user_level` value.
	 */
	public static function is_member( ?string $caps, ?string $level ): bool {
		if ( null !== $level && '' !== $level && '0' !== trim( $level ) ) {
			return false;
		}

		if ( null === $caps ) {
			return true;
		}

		$roles = self::capability_keys( $caps );

		return null !== $roles && array() === array_diff( $roles, Brawnbase_Restore_Keep_Map::member_roles() );
	}

	/**
	 * The keys of a stored capabilities value, or null when it is not an
	 * array. Objects are never revived.
	 *
	 * @param string $caps The stored value.
	 * @return list<string>|null
	 */
	private static function capability_keys( string $caps ): ?array {
		if ( ! is_serialized( $caps ) ) {
			return null;
		}

		$value = @unserialize( trim( $caps ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- a stored WordPress meta value, read as WordPress's maybe_unserialize() reads it, objects refused; a malformed one reads as no array.

		return is_array( $value ) ? array_map( 'strval', array_keys( $value ) ) : null;
	}

	/**
	 * The role keys an account holds, for the result to name.
	 *
	 * @param string|null $caps The stored value.
	 * @return list<string>
	 */
	private static function roles_of( ?string $caps ): array {
		return null === $caps ? array() : ( self::capability_keys( $caps ) ?? array() );
	}

	/**
	 * Copies the live rows of every kept post type, with their revisions,
	 * meta, term relationships and the terms those name.
	 *
	 * @param array<int, string> $types The kept post types.
	 * @return int How many copies the database refused.
	 */
	private static function keep_posts( array $types ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( array() === $types ) {
			return 0;
		}

		$kept   = array( Brawnbase_Restore_Scratch_Tables::class, 'kept' );
		$failed = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a server-side copy into the restore's own scratch table, made LIKE the live one.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT src.* FROM %i src WHERE src.post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')', array_merge( array( $kept( 'posts' ), $wpdb->posts ), $types ) ) );
		$failed += self::refused( "copying {$wpdb->posts} into " . $kept( 'posts' ) );

		$wpdb->query( $wpdb->prepare( "INSERT INTO %i SELECT src.* FROM %i src WHERE src.post_type = 'revision' AND src.post_parent IN (SELECT parent.ID FROM %i parent WHERE parent.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . '))', array_merge( array( $kept( 'posts' ), $wpdb->posts, $wpdb->posts ), $types ) ) );
		$failed += self::refused( "copying {$wpdb->posts} into " . $kept( 'posts' ) );
		// phpcs:enable

		$failed += self::copy_rows_listed( $wpdb->postmeta, $kept( 'postmeta' ), 'post_id', $kept( 'posts' ), 'ID' );
		$failed += self::copy_rows_listed( $wpdb->term_relationships, $kept( 'term_relationships' ), 'object_id', $kept( 'posts' ), 'ID' );
		$failed += self::copy_rows_listed( $wpdb->term_taxonomy, $kept( 'term_taxonomy' ), 'term_taxonomy_id', $kept( 'term_relationships' ), 'term_taxonomy_id' );
		$failed += self::copy_rows_listed( $wpdb->terms, $kept( 'terms' ), 'term_id', $kept( 'term_taxonomy' ), 'term_id' );
		$failed += self::copy_rows_listed( $wpdb->termmeta, $kept( 'termmeta' ), 'term_id', $kept( 'terms' ), 'term_id' );

		return $failed;
	}

	/**
	 * Copies the live values of every kept meta key on content (a product's
	 * stock), and which posts held the key's post types live.
	 *
	 * @param list<array{name: string, on: list<string>}> $selectors The kept post meta.
	 * @return int How many copies the database refused.
	 */
	private static function keep_host_meta( array $selectors ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( array() === $selectors ) {
			return 0;
		}

		$failed = 0;
		$on     = array();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a server-side copy into the restore's own scratch tables, made LIKE the live ones.
		foreach ( $selectors as $selector ) {
			$on = array_merge( $on, $selector['on'] );

			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT src.* FROM %i src WHERE src.meta_key = %s AND src.post_id IN (SELECT ID FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $selector['on'] ), '%s' ) ) . '))', array_merge( array( Brawnbase_Restore_Scratch_Tables::kept( 'hostmeta' ), $wpdb->postmeta, $selector['name'], $wpdb->posts ), $selector['on'] ) ) );
			$failed += self::refused( "copying {$wpdb->postmeta} into " . Brawnbase_Restore_Scratch_Tables::kept( 'hostmeta' ) );
		}

		$on = array_values( array_unique( $on ) );

		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (ID, post_type) SELECT ID, post_type FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $on ), '%s' ) ) . ')', array_merge( array( Brawnbase_Restore_Scratch_Tables::kept( 'hosts' ), $wpdb->posts ), $on ) ) );
		// phpcs:enable

		return $failed + self::refused( 'listing the posts kept meta sits on' );
	}

	/**
	 * How much each kept group holds, for the result (d6): rows of its tables
	 * kept whole, and its kept posts.
	 *
	 * @param array<string, mixed> $prepared    {@see self::prepare()} so far.
	 * @param array<int, string>   $kept_groups The groups kept.
	 * @return array<string, int>
	 */
	private static function kept_counts( array $prepared, array $kept_groups ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$groups = Brawnbase_Restore_Keep_Map::groups();
		$counts = array();

		foreach ( $kept_groups as $key ) {
			// WordPress's own: accounts and comments are counted on their own.
			if ( 'core' === $key ) {
				continue;
			}

			$count = 0;

			foreach ( self::table_names( $groups[ $key ]['tables'] ) as $table ) {
				if ( in_array( $table, (array) $prepared['skip_tables'], true ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for the result.
					$count += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
				}
			}

			$types = array_values( array_intersect( array_column( $groups[ $key ]['post_types'], 'name' ), (array) $prepared['post_types'] ) );

			if ( array() !== $types ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for the result.
				$count += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')', array_merge( array( Brawnbase_Restore_Scratch_Tables::kept( 'posts' ) ), $types ) ) );
			}

			$counts[ $key ] = $count;
		}

		return $counts;
	}

	/**
	 * Decides which kept accounts replace the restored ones (d4.2, d4.3), and
	 * which live accounts the result names (d4.4). Reads only the restored
	 * tables, which no step before it changes, and writes only the `take`
	 * list, which it empties first: run twice, it decides the same.
	 *
	 * @param array<string, mixed> $prepared Updated in place.
	 */
	private static function decide_accounts( array &$prepared ): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$take = Brawnbase_Restore_Scratch_Tables::kept( 'take' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $take ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE tbl = %s', Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' ), $wpdb->users ) );

		$after   = 0;
		$taken   = 0;
		$kept    = Brawnbase_Restore_Scratch_Tables::kept( 'users' );
		$keptmet = Brawnbase_Restore_Scratch_Tables::kept( 'usermeta' );

		do {
			$batch    = self::accounts_after( $after, $kept, $keptmet );
			$restored = self::restored_accounts( array_column( $batch, 'id' ) );
			$takes    = array();

			foreach ( $batch as $account ) {
				$after = $account['id'];
				$there = $restored[ $account['id'] ] ?? null;

				if ( null === $there ) {
					$takes[] = $account['id'];
				} elseif ( $there['login'] !== $account['login'] ) {
					// Another account under the same id: the backup's stays (d5.3).
					self::set_aside( $wpdb->users, $account['id'] );
				} elseif ( $there['member'] ) {
					$takes[] = $account['id'];
				}
			}

			if ( array() !== $takes ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch tables.
				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (ID) SELECT ID FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $takes ), '%d' ) ) . ')', array_merge( array( $take, $kept ), $takes ) ) );
				$prepared['failed'] += self::refused( 'listing the accounts to keep' );
				$taken              += count( $takes );
			}
			$full = count( $batch ) === self::ACCOUNT_BATCH;
		} while ( $full );

		$taken -= self::set_aside_colliding_accounts( $prepared );

		$dropped  = array();
		$restored = self::restored_accounts( array_column( (array) ( $prepared['privileged_live'] ?? array() ), 'id' ) );

		foreach ( (array) ( $prepared['privileged_live'] ?? array() ) as $account ) {
			$there = $restored[ $account['id'] ] ?? null;

			// Privileged in the backup too: it comes back as the backup has it.
			if ( null !== $there && $there['login'] === $account['login'] && ! $there['member'] ) {
				continue;
			}

			$dropped[] = $account;
		}

		$prepared['report']['accounts_kept']    = $taken;
		$prepared['report']['accounts_dropped'] = $dropped;

		return true;
	}

	/**
	 * Takes back the kept accounts the backup does not have whose login or
	 * email an account the backup brings back already uses. WordPress keeps
	 * neither unique by key, so both would stand, and `get_user_by()` would
	 * find whichever came first: the member locked out, or a reset sent to
	 * the wrong account. The backup's account stays and the kept one is named
	 * (d5.3). Compared by the restored table's own collation, as WordPress
	 * compares them, and in batches.
	 *
	 * @param array<string, mixed> $prepared Updated in place.
	 * @return int How many accounts were taken back.
	 */
	private static function set_aside_colliding_accounts( array &$prepared ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$take  = Brawnbase_Restore_Scratch_Tables::kept( 'take' );
		$kept  = Brawnbase_Restore_Scratch_Tables::kept( 'users' );
		$after = 0;
		$back  = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch tables against the restored accounts, by id.
			$batch               = $wpdb->get_results( $wpdb->prepare( 'SELECT t.ID, k.user_login, k.user_email FROM %i t JOIN %i k ON k.ID = t.ID LEFT JOIN %i u ON u.ID = t.ID WHERE u.ID IS NULL AND t.ID > %d ORDER BY t.ID LIMIT %d', $take, $kept, $wpdb->users, $after, self::ACCOUNT_BATCH ), ARRAY_A );
			$prepared['failed'] += self::refused( 'reading the new accounts to keep' );
			$batch               = is_array( $batch ) ? $batch : array();

			if ( array() === $batch ) {
				break;
			}

			$after     = (int) end( $batch )['ID'];
			$colliding = array();

			// One question per new account, answered by the restored table's
			// own collation, as WordPress's lookups compare (case and accents
			// folded): PHP's strtolower() folds neither accents nor every
			// case, and dropped collisions the database had found.
			foreach ( $batch as $account ) {
				$login = (string) $account['user_login'];
				$email = (string) $account['user_email'];

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed lookup per account the backup does not have.
				$used                = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ID NOT IN (SELECT ID FROM %i) AND ( user_login = %s OR ( %s <> \'\' AND user_email = %s ) )', $wpdb->users, $take, $login, $email, $email ) );
				$prepared['failed'] += self::refused( 'comparing a new account with the restored ones' );

				if ( 0 < $used ) {
					$colliding[] = (int) $account['ID'];
				}
			}

			if ( array() !== $colliding ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch table.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $colliding ), '%d' ) ) . ')', array_merge( array( $take ), $colliding ) ) );
				$prepared['failed'] += self::refused( 'taking back accounts the backup has another of' );

				foreach ( $colliding as $id ) {
					self::set_aside( $wpdb->users, $id );
				}

				$back += count( $colliding );
			}

			$full = count( $batch ) === self::ACCOUNT_BATCH;
		} while ( $full );

		return $back;
	}

	/**
	 * The restored accounts with these ids, each with its login and its
	 * standing ({@see self::standing()}).
	 *
	 * @param array<int, int> $ids Account ids.
	 * @return array<int, array{login: string, member: bool}>
	 */
	private static function restored_accounts( array $ids ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a batch of restored accounts by id.
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, user_login FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->users ), $ids ) ), ARRAY_A );
		$rows     = is_array( $rows ) ? $rows : array();
		$standing = self::standing( $wpdb->usermeta, array_map( 'intval', array_column( $rows, 'ID' ) ) );
		$accounts = array();

		foreach ( $rows as $row ) {
			$id              = (int) $row['ID'];
			$accounts[ $id ] = array(
				'login'  => (string) $row['user_login'],
				'member' => $standing[ $id ]['member'] ?? true,
			);
		}

		return $accounts;
	}

	/**
	 * Puts each kept account in place of the restored one: its `users` row
	 * and its user meta, except the meta of a plugin held back (d9), which
	 * stays as the backup has it, and credentials, which are never kept
	 * (d4.5). Deletes before it writes, so run twice it ends the same.
	 *
	 * @param array<string, mixed> $prepared {@see self::prepare()}.
	 * @return int How many statements the database refused.
	 */
	private static function replace_accounts( array $prepared ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$take      = Brawnbase_Restore_Scratch_Tables::kept( 'take' );
		$held      = array_values( array_filter( (array) ( $prepared['backup_user_meta'] ?? array() ), 'is_string' ) );
		$from_back = self::meta_key_pattern( $held );
		$never     = self::meta_key_pattern( array_merge( $held, Brawnbase_Restore_Keep_Map::never_kept_user_meta() ) );
		$failed    = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a merge of whole account rows.
		if ( null === $from_back ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id IN (SELECT ID FROM %i)', $wpdb->usermeta, $take ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id IN (SELECT ID FROM %i) AND meta_key NOT REGEXP %s', $wpdb->usermeta, $take, $from_back ) );
		}
		$failed += self::refused( 'removing the restored meta of kept accounts' );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ID IN (SELECT ID FROM %i)', $wpdb->users, $take ) );
		$failed += self::refused( 'removing the restored kept accounts' );
		// phpcs:enable

		$failed += self::merge_rows_listed( Brawnbase_Restore_Scratch_Tables::kept( 'users' ), $wpdb->users, 'ID', 'ID', $take, null );
		$failed += self::merge_rows_listed( Brawnbase_Restore_Scratch_Tables::kept( 'usermeta' ), $wpdb->usermeta, 'umeta_id', 'user_id', $take, $never );

		return $failed;
	}

	/**
	 * Ends what a restore never keeps from the live site (d4.5): a kept
	 * account's reset key and application passwords.
	 *
	 * @return int How many statements the database refused.
	 */
	private static function end_credentials(): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$take   = Brawnbase_Restore_Scratch_Tables::kept( 'take' );
		$failed = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a bulk end to credentials; WP_Session_Tokens::destroy_all_for_all_users() does the same for sessions, one manager per request.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET user_activation_key = '' WHERE ID IN (SELECT ID FROM %i)", $wpdb->users, $take ) );
		$failed += self::refused( 'clearing kept accounts\' reset keys' );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id IN (SELECT ID FROM %i) AND meta_key IN (%s, %s)', $wpdb->usermeta, $take, '_application_passwords', 'using_application_passwords' ) );
		$failed += self::refused( 'removing kept accounts\' application passwords' );
		// phpcs:enable

		return $failed;
	}

	/**
	 * Ends every account's sessions (d4.6), kept or not, in either mode.
	 *
	 * @return int 1 when the database refused, else 0.
	 */
	private static function end_sessions(): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WP_Session_Tokens::destroy_all_for_all_users() does the same, one manager per request.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $wpdb->usermeta, 'session_tokens' ) );

		return self::refused( 'ending every session' );
	}

	/**
	 * Puts every kept post type's rows in place of the backup's (d2): the
	 * backup's rows of those types, their revisions, meta and term
	 * relationships are removed, then the kept ones written, a row whose id
	 * the backup's content holds set aside (d5.3). The terms a kept row uses
	 * that the backup lacks come with it.
	 *
	 * @param array<string, mixed> $prepared Updated in place: the terms to recount.
	 * @return int How many statements the database refused.
	 */
	private static function merge_posts( array &$prepared ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$types = array_values( array_filter( (array) ( $prepared['post_types'] ?? array() ), 'is_string' ) );

		if ( array() === $types ) {
			return 0;
		}

		$aside  = Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' );
		$kept   = array( Brawnbase_Restore_Scratch_Tables::class, 'kept' );
		$failed = 0;

		// The backup's rows of the kept types and their revisions, written
		// out in each statement below: every row of a kept type, and every
		// revision whose parent is one.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a merge of whole rows.
		$recount = array_map(
			'intval',
			array_merge(
				$wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT tr.term_taxonomy_id FROM %i tr WHERE tr.object_id IN (SELECT ID FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") UNION SELECT r.ID FROM %i r JOIN %i parent ON parent.ID = r.post_parent WHERE r.post_type = 'revision' AND parent.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . '))', array_merge( array( $wpdb->term_relationships, $wpdb->posts ), $types, array( $wpdb->posts, $wpdb->posts ), $types ) ) ),
				$wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT term_taxonomy_id FROM %i', $kept( 'term_relationships' ) ) )
			)
		);

		$prepared['term_taxonomy_ids'] = array_values( array_unique( array_merge( (array) ( $prepared['term_taxonomy_ids'] ?? array() ), $recount ) ) );

		// MySQL refuses a DELETE whose subquery reads the same table, so the
		// ids are listed once, in a derived table it materialises.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id IN (SELECT ID FROM (SELECT ID FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") UNION SELECT r.ID FROM %i r JOIN %i parent ON parent.ID = r.post_parent WHERE r.post_type = 'revision' AND parent.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')) AS doomed)', array_merge( array( $wpdb->postmeta, $wpdb->posts ), $types, array( $wpdb->posts, $wpdb->posts ), $types ) ) );
		$failed += self::refused( 'removing the backup\'s meta of kept post types' );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_id IN (SELECT ID FROM (SELECT ID FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") UNION SELECT r.ID FROM %i r JOIN %i parent ON parent.ID = r.post_parent WHERE r.post_type = 'revision' AND parent.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')) AS doomed)', array_merge( array( $wpdb->term_relationships, $wpdb->posts ), $types, array( $wpdb->posts, $wpdb->posts ), $types ) ) );
		$failed += self::refused( 'removing the backup\'s terms of kept post types' );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ID IN (SELECT ID FROM (SELECT ID FROM %i WHERE post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ") UNION SELECT r.ID FROM %i r JOIN %i parent ON parent.ID = r.post_parent WHERE r.post_type = 'revision' AND parent.post_type IN (" . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')) AS doomed)', array_merge( array( $wpdb->posts, $wpdb->posts ), $types, array( $wpdb->posts, $wpdb->posts ), $types ) ) );
		$failed += self::refused( 'removing the backup\'s rows of kept post types' );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE tbl = %s', $aside, $wpdb->posts ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (tbl, ID) SELECT %s, k.ID FROM %i k JOIN %i p ON p.ID = k.ID', $aside, $wpdb->posts, $kept( 'posts' ), $wpdb->posts ) );
		$failed += self::refused( 'setting aside kept posts whose id the backup uses' );

		$failed += self::set_aside_foreign_terms();

		$failed += self::merge_rows_not_set_aside( $kept( 'posts' ), $wpdb->posts, 'ID', 'ID', $wpdb->posts, true );
		$failed += self::merge_rows_not_set_aside( $kept( 'postmeta' ), $wpdb->postmeta, 'meta_id', 'post_id', $wpdb->posts, true );

		// Relationships have no single key: one the restored table holds is
		// skipped, and one naming a set-aside post or term taxonomy is not
		// written.
		$columns = self::shared_columns( $kept( 'term_relationships' ), $wpdb->term_relationships );
		$to      = $wpdb->term_relationships;

		if ( array() !== $columns ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE src.object_id NOT IN (SELECT ID FROM %i WHERE tbl = %s) AND src.term_taxonomy_id NOT IN (SELECT ID FROM %i WHERE tbl = %s)', $kept( 'term_relationships' ), $aside, $wpdb->posts, $aside, $wpdb->term_taxonomy ) );
			$failed += self::refused( "writing kept rows into {$to}" );
		}

		// A term's meta comes along only with a term the backup lacks, before
		// the kept terms join the restored ones: a term the backup has is
		// content, and keeps the backup's meta.
		$columns = self::shared_columns( $kept( 'termmeta' ), $wpdb->termmeta );
		$to      = $wpdb->termmeta;

		if ( array() !== $columns ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE src.term_id IN (SELECT term_id FROM %i) AND src.term_id NOT IN (SELECT term_id FROM %i) AND NOT EXISTS (SELECT 1 FROM %i dst WHERE dst.meta_id = src.meta_id)', $kept( 'termmeta' ), $kept( 'terms' ), $wpdb->terms, $to ) );
			$failed += self::refused( "writing kept rows into {$to}" );
		}

		$columns = self::shared_columns( $kept( 'terms' ), $wpdb->terms );
		$to      = $wpdb->terms;

		if ( array() !== $columns ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE NOT EXISTS (SELECT 1 FROM %i dst WHERE dst.term_id = src.term_id)', $kept( 'terms' ), $to ) );
			$failed += self::refused( "writing kept rows into {$to}" );
		}
		// phpcs:enable

		$failed += self::merge_rows_not_set_aside( $kept( 'term_taxonomy' ), $wpdb->term_taxonomy, 'term_taxonomy_id', 'term_taxonomy_id', $wpdb->term_taxonomy, false );

		return $failed;
	}

	/**
	 * Names the kept terms whose id the backup gives a different term, and
	 * the kept term taxonomies that are not the backup's under their id or
	 * name such a term (d5.3), possible only where an earlier restore wound a
	 * counter back. The backup's stays, and no kept relationship is attached
	 * to that id, which now means the backup's term: a kept order would
	 * otherwise be filed under an unrelated one. A kept term the backup has
	 * under its own id is the same term, and is not named. Compared as bytes,
	 * since the two tables' collations may differ.
	 *
	 * @return int How many statements the database refused.
	 */
	private static function set_aside_foreign_terms(): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$aside  = Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' );
		$k_term = Brawnbase_Restore_Scratch_Tables::kept( 'terms' );
		$k_tt   = Brawnbase_Restore_Scratch_Tables::kept( 'term_taxonomy' );
		$failed = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch tables against the restored terms.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE tbl IN (%s, %s)', $aside, $wpdb->terms, $wpdb->term_taxonomy ) );

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) SELECT %s, k.term_id FROM %i k JOIN %i t ON t.term_id = k.term_id WHERE CAST( t.slug AS BINARY ) <> CAST( k.slug AS BINARY )', $aside, $wpdb->terms, $k_term, $wpdb->terms ) );
		$failed += self::refused( 'naming kept terms the backup has another of' );

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) SELECT %s, k.term_taxonomy_id FROM %i k JOIN %i t ON t.term_taxonomy_id = k.term_taxonomy_id WHERE t.term_id <> k.term_id OR CAST( t.taxonomy AS BINARY ) <> CAST( k.taxonomy AS BINARY )', $aside, $wpdb->term_taxonomy, $k_tt, $wpdb->term_taxonomy ) );
		$failed += self::refused( 'naming kept term taxonomies the backup has another of' );

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) SELECT %s, k.term_taxonomy_id FROM %i k WHERE k.term_id IN (SELECT ID FROM %i WHERE tbl = %s)', $aside, $wpdb->term_taxonomy, $k_tt, $aside, $wpdb->terms ) );
		$failed += self::refused( 'naming kept term taxonomies of those terms' );
		// phpcs:enable

		return $failed;
	}

	/**
	 * Puts each kept meta key's live value on content the backup brings back
	 * (d2): for a post the live site had of that type, the backup's values of
	 * the key are removed and the live ones written, so a key the live post
	 * lacked stays absent; a post the live site no longer had keeps the
	 * backup's.
	 *
	 * @param array<string, mixed> $prepared {@see self::prepare()}.
	 * @return int How many statements the database refused.
	 */
	private static function merge_host_meta( array $prepared ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$failed = 0;
		$hosts  = Brawnbase_Restore_Scratch_Tables::kept( 'hosts' );
		$from   = Brawnbase_Restore_Scratch_Tables::kept( 'hostmeta' );
		$aside  = Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' );
		$to     = $wpdb->postmeta;

		foreach ( (array) ( $prepared['host_meta'] ?? array() ) as $selector ) {
			if ( ! is_array( $selector ) || ! is_string( $selector['name'] ?? null ) || ! is_array( $selector['on'] ?? null ) ) {
				continue;
			}

			// The posts the live site had of these types, still of that type
			// in the backup: written out in each statement below.
			$on      = array_values( array_filter( $selector['on'], 'is_string' ) );
			$columns = self::shared_columns( $from, $to );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a merge of whole meta rows.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s AND post_id IN (SELECT p.ID FROM %i p JOIN %i h ON h.ID = p.ID AND CAST( h.post_type AS BINARY ) = CAST( p.post_type AS BINARY ) WHERE p.post_type IN (' . implode( ', ', array_fill( 0, count( $on ), '%s' ) ) . '))', array_merge( array( $to, $selector['name'], $wpdb->posts, $hosts ), $on ) ) );
			$failed += self::refused( "removing the backup's {$selector['name']}" );

			if ( array() !== $columns ) {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) SELECT %s, src.meta_id FROM %i src WHERE src.meta_key = %s AND src.post_id IN (SELECT p.ID FROM %i p JOIN %i h ON h.ID = p.ID AND CAST( h.post_type AS BINARY ) = CAST( p.post_type AS BINARY ) WHERE p.post_type IN (' . implode( ', ', array_fill( 0, count( $on ), '%s' ) ) . ')) AND EXISTS (SELECT 1 FROM %i dst WHERE dst.meta_id = src.meta_id)', array_merge( array( $aside, $to, $from, $selector['name'], $wpdb->posts, $hosts ), $on, array( $to ) ) ) );
				$failed += self::refused( "setting aside kept rows of {$to}" );

				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE src.meta_key = %s AND src.post_id IN (SELECT p.ID FROM %i p JOIN %i h ON h.ID = p.ID AND CAST( h.post_type AS BINARY ) = CAST( p.post_type AS BINARY ) WHERE p.post_type IN (' . implode( ', ', array_fill( 0, count( $on ), '%s' ) ) . ')) AND NOT EXISTS (SELECT 1 FROM %i dst WHERE dst.meta_id = src.meta_id)', array_merge( array( $from, $selector['name'], $wpdb->posts, $hosts ), $on, array( $to ) ) ) );
				$failed += self::refused( "writing kept rows into {$to}" );
			}
			// phpcs:enable
		}

		return $failed;
	}

	/**
	 * Recounts each post's approved comments where the stored count differs,
	 * through WordPress's own routine (d5.5), a batch per call, in id order
	 * from a cursor: a post whose routine settles on another number (a filter
	 * on `pre_wp_update_comment_count_now`) is recounted once, never again.
	 *
	 * @param array<string, mixed> $prepared Updated in place: the cursor.
	 * @param float                $deadline A `microtime( true )` value.
	 * @return bool Whether every post has been visited.
	 */
	private static function recount_comments( array &$prepared, float $deadline ): bool {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		do {
			$after = (int) ( $prepared['comment_cursor'] ?? 0 );

			// The next window of posts by id, and only their comments
			// counted, through comment_post_ID's index: aggregating the
			// whole comments table for every window cost a full scan each
			// (`/code-review high` on `87.2o`).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the window's last id.
			$upper = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(ID) FROM ( SELECT ID FROM %i WHERE ID > %d ORDER BY ID LIMIT %d ) AS window_ids', $wpdb->posts, $after, self::RECOUNT_BATCH ) );

			if ( $upper <= $after ) {
				return true;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- finds the window's posts whose stored count disagrees; WordPress recounts one post at a time.
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p LEFT JOIN ( SELECT comment_post_ID, COUNT(*) AS approved FROM %i WHERE comment_approved = '1' AND comment_post_ID > %d AND comment_post_ID <= %d GROUP BY comment_post_ID ) c ON c.comment_post_ID = p.ID WHERE p.ID > %d AND p.ID <= %d AND p.comment_count <> COALESCE( c.approved, 0 )", $wpdb->posts, $wpdb->comments, $after, $upper, $after, $upper ) ) );

			foreach ( $ids as $id ) {
				wp_update_comment_count_now( $id );
			}

			$prepared['comment_cursor'] = $upper;
		} while ( microtime( true ) < $deadline );

		return false;
	}

	/**
	 * Recounts the terms kept rows use or the backup's rows of kept types
	 * used, through WordPress's own routine, for each taxonomy WordPress has
	 * registered on this request (d5.5).
	 *
	 * @param array<int, int> $term_taxonomy_ids The terms to recount.
	 */
	private static function recount_terms( array $term_taxonomy_ids ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( array() === $term_taxonomy_ids ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- each term's taxonomy, for WordPress's own recount.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT term_taxonomy_id, taxonomy FROM %i WHERE term_taxonomy_id IN (' . implode( ', ', array_fill( 0, count( $term_taxonomy_ids ), '%d' ) ) . ')', array_merge( array( $wpdb->term_taxonomy ), $term_taxonomy_ids ) ), ARRAY_A );

		$by_taxonomy = array();

		foreach ( $rows as $row ) {
			$by_taxonomy[ (string) $row['taxonomy'] ][] = (int) $row['term_taxonomy_id'];
		}

		foreach ( $by_taxonomy as $taxonomy => $ids ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				wp_update_term_count_now( $ids, $taxonomy );
			}
		}
	}

	/**
	 * Rebuilds the values a kept plugin derives from what was kept (d5.5),
	 * through the plugin's own routines, on the request the merge runs in
	 * (WP-Cron's, with the restored plugins loaded):
	 *
	 * - WooCommerce: its product lookup table's stock, stock status, sales and
	 *   rating columns, from the product meta the restore kept
	 *   (`wc_update_product_lookup_tables_column()`, WooCommerce 11.2.1).
	 * - bbPress, and BuddyBoss Platform's forums, which carry bbPress's own
	 *   functions: each forum's topic and reply counts, hidden ones included,
	 *   and its last topic, reply and activity, since forums are content and
	 *   topics and replies were kept (`bbp_update_forum_*()`, bbPress 2.6,
	 *   BuddyBoss Platform 3.6.1).
	 *
	 * A plugin whose routine is not loaded is left as it is.
	 *
	 * @param array<int, string> $groups The groups kept.
	 */
	private static function recount_plugins( array $groups ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( in_array( 'woocommerce', $groups, true ) && function_exists( 'wc_update_product_lookup_tables_column' ) ) {
			foreach ( array( 'stock_quantity', 'stock_status', 'total_sales', 'average_rating' ) as $column ) {
				wc_update_product_lookup_tables_column( $column );
			}
		}

		// Each routine only where it is defined: BuddyBoss Platform 3.6.1 has
		// no `bbp_update_forum_reply_count_hidden()` (measured in `87.2o`),
		// and requiring it skipped every forum's recount there.
		if ( array() !== array_intersect( array( 'bbpress', 'buddyboss' ), $groups ) && function_exists( 'bbp_update_forum' ) && function_exists( 'bbp_get_forum_post_type' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every forum, each recounted by bbPress itself.
			$forums = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s', $wpdb->posts, bbp_get_forum_post_type() ) );

			foreach ( array_map( 'intval', $forums ) as $forum ) {
				if ( function_exists( 'bbp_update_forum_topic_count' ) ) {
					bbp_update_forum_topic_count( $forum );
				}
				if ( function_exists( 'bbp_update_forum_reply_count' ) ) {
					bbp_update_forum_reply_count( $forum );
				}
				if ( function_exists( 'bbp_update_forum_topic_count_hidden' ) ) {
					bbp_update_forum_topic_count_hidden( $forum );
				}
				if ( function_exists( 'bbp_update_forum_reply_count_hidden' ) ) {
					bbp_update_forum_reply_count_hidden( $forum );
				}

				bbp_update_forum( array( 'forum_id' => $forum ) );
			}
		}
	}

	/**
	 * Kept rows that point at content the restore does not have (d8),
	 * counted by kept post type, and the comments that do. Nothing is
	 * deleted: the owner can recreate what they point at.
	 *
	 * @param array<string, mixed> $prepared {@see self::prepare()}.
	 * @return list<array{group: string, type: string, count: int}>
	 */
	private static function orphans( array $prepared ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$orphans = array();
		$posts   = $wpdb->posts;
		$kept    = Brawnbase_Restore_Scratch_Tables::kept( 'posts' );

		foreach ( (array) ( $prepared['refers_to'] ?? array() ) as $type => $refers_to ) {
			$refers_to = array_values( array_filter( (array) $refers_to, 'is_string' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for the result.
			if ( array() === $refers_to ) {
				$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i k JOIN %i p ON p.ID = k.ID AND CAST( p.post_type AS BINARY ) = CAST( k.post_type AS BINARY ) LEFT JOIN %i parent ON parent.ID = k.post_parent WHERE k.post_parent > 0 AND k.post_type = %s AND ( parent.ID IS NULL )', $kept, $posts, $posts, (string) $type ) );
			} else {
				$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i k JOIN %i p ON p.ID = k.ID AND CAST( p.post_type AS BINARY ) = CAST( k.post_type AS BINARY ) LEFT JOIN %i parent ON parent.ID = k.post_parent WHERE k.post_parent > 0 AND k.post_type = %s AND ( parent.ID IS NULL OR parent.post_type NOT IN (' . implode( ', ', array_fill( 0, count( $refers_to ), '%s' ) ) . ') )', array_merge( array( $kept, $posts, $posts, (string) $type ), $refers_to ) ) );
			}
			// phpcs:enable

			if ( $count > 0 ) {
				$orphans[] = array(
					'group' => (string) ( $prepared['type_group'][ $type ][0] ?? '' ),
					'type'  => (string) $type,
					'count' => $count,
				);
			}
		}

		if ( in_array( $wpdb->comments, (array) ( $prepared['skip_tables'] ?? array() ), true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for the result.
			$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i c LEFT JOIN %i p ON p.ID = c.comment_post_ID WHERE c.comment_post_ID > 0 AND p.ID IS NULL', $wpdb->comments, $wpdb->posts ) );

			if ( $count > 0 ) {
				$orphans[] = array(
					'group' => 'core',
					'type'  => 'comment',
					'count' => $count,
				);
			}
		}

		return $orphans;
	}

	/**
	 * Copies into a kept table, made LIKE `$from`, every row of `$from` whose
	 * `$column` is listed in `$listing`'s `$list_column`.
	 *
	 * @param string $from        The table read.
	 * @param string $to          The kept table written.
	 * @param string $column      The column of `$from` matched.
	 * @param string $listing     The table listing the values to copy.
	 * @param string $list_column Its column holding them.
	 * @return int 1 when the database refused, else 0.
	 */
	private static function copy_rows_listed( string $from, string $to, string $column, string $listing, string $list_column ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// By the columns both tables have, never by position: the kept table
		// is made `LIKE` its source, but a copy that names its columns stays
		// right if either changes shape.
		$columns = self::shared_columns( $from, $to );

		if ( array() === $columns ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a server-side copy between this site's own tables.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE src.%i IN (SELECT %i FROM %i)', $from, $column, $list_column, $listing ) );

		return self::refused( "copying {$from} into {$to}" );
	}

	/**
	 * Writes the kept rows whose `$column` is listed in `$listing`'s `ID` back
	 * into a restored table (d5.3), by the columns both have: the restored
	 * table's structure is the backup's. A kept row whose key the restored
	 * table already holds is a different record (the same row was removed
	 * first), so the backup's stays and the kept one is set aside and named;
	 * except in `posts` and `users`, whose set-aside rows are decided before.
	 * With `$not_matching`, a row whose `meta_key` matches it is not written.
	 *
	 * @param string      $from         A kept-row table.
	 * @param string      $to           The restored table.
	 * @param string      $key          Its single-column primary key.
	 * @param string      $column       The column matched against the list.
	 * @param string      $listing        The table listing the ids to write.
	 * @param string|null $not_matching A MySQL regular expression of meta keys never written, or null.
	 * @return int How many statements the database refused.
	 */
	private static function merge_rows_listed( string $from, string $to, string $key, string $column, string $listing, ?string $not_matching ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$columns = self::shared_columns( $from, $to );

		if ( array() === $columns ) {
			return 0;
		}

		$failed = 0;
		$aside  = Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a server-side merge between this site's own tables.
		if ( $to !== $wpdb->posts && $to !== $wpdb->users ) {
			if ( null === $not_matching ) {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) SELECT %s, src.%i FROM %i src WHERE src.%i IN (SELECT ID FROM %i) AND EXISTS (SELECT 1 FROM %i dst WHERE dst.%i = src.%i)', $aside, $to, $key, $from, $column, $listing, $to, $key, $key ) );
			} else {
				$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) SELECT %s, src.%i FROM %i src WHERE src.%i IN (SELECT ID FROM %i) AND src.meta_key NOT REGEXP %s AND EXISTS (SELECT 1 FROM %i dst WHERE dst.%i = src.%i)', $aside, $to, $key, $from, $column, $listing, $not_matching, $to, $key, $key ) );
			}
			$failed += self::refused( "setting aside kept rows of {$to}" );
		}

		if ( null === $not_matching ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE src.%i IN (SELECT ID FROM %i) AND NOT EXISTS (SELECT 1 FROM %i dst WHERE dst.%i = src.%i)', $from, $column, $listing, $to, $key, $key ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE src.%i IN (SELECT ID FROM %i) AND src.meta_key NOT REGEXP %s AND NOT EXISTS (SELECT 1 FROM %i dst WHERE dst.%i = src.%i)', $from, $column, $listing, $not_matching, $to, $key, $key ) );
		}
		// phpcs:enable

		return $failed + self::refused( "writing kept rows into {$to}" );
	}

	/**
	 * Writes the kept rows whose `$column` names no row set aside from
	 * `$aside_of` back into a restored table, as `merge_rows_listed()` does.
	 * With `$set_aside` false, a kept row whose key the restored table holds
	 * is skipped silently, for terms, which share ids with the backup's own.
	 *
	 * @param string $from      A kept-row table.
	 * @param string $to        The restored table.
	 * @param string $key       Its single-column primary key.
	 * @param string $column    The column naming the set-aside rows.
	 * @param string $aside_of  The restored table whose set-aside rows are left out.
	 * @param bool   $set_aside Whether a key collision is named in the result.
	 * @return int How many statements the database refused.
	 */
	private static function merge_rows_not_set_aside( string $from, string $to, string $key, string $column, string $aside_of, bool $set_aside ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$columns = self::shared_columns( $from, $to );

		if ( array() === $columns ) {
			return 0;
		}

		$failed = 0;
		$aside  = Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a server-side merge between this site's own tables.
		if ( $set_aside && $to !== $wpdb->posts && $to !== $wpdb->users ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) SELECT %s, src.%i FROM %i src WHERE src.%i NOT IN (SELECT ID FROM %i WHERE tbl = %s) AND EXISTS (SELECT 1 FROM %i dst WHERE dst.%i = src.%i)', $aside, $to, $key, $from, $column, $aside, $aside_of, $to, $key, $key ) );
			$failed += self::refused( "setting aside kept rows of {$to}" );
		}

		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (', $to ) . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), '%i' ) ), $columns ) . ') SELECT ' . $wpdb->prepare( implode( ', ', array_fill( 0, count( $columns ), 'src.%i' ) ), $columns ) . $wpdb->prepare( ' FROM %i src WHERE src.%i NOT IN (SELECT ID FROM %i WHERE tbl = %s) AND NOT EXISTS (SELECT 1 FROM %i dst WHERE dst.%i = src.%i)', $from, $column, $aside, $aside_of, $to, $key, $key ) );
		// phpcs:enable

		return $failed + self::refused( "writing kept rows into {$to}" );
	}

	/**
	 * Notes a row set aside by its key.
	 *
	 * @param string $table The restored table.
	 * @param int    $id    The kept row's id.
	 */
	private static function set_aside( string $table, int $id ): void {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch table.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (tbl, ID) VALUES (%s, %d)', Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' ), $table, $id ) );
	}

	/**
	 * Every kept row the merge set aside, for the result: counted per table,
	 * the first few by id.
	 *
	 * @return array{count: int, rows: list<array{table: string, id: int}>}
	 */
	public static function set_aside_rows(): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$table = Brawnbase_Restore_Scratch_Tables::kept( 'set_aside' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the restore's own scratch table.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array(
				'count' => 0,
				'rows'  => array(),
			);
		}

		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT tbl, ID FROM %i ORDER BY tbl, ID LIMIT %d', $table, self::LISTED_LIMIT ), ARRAY_A );
		// phpcs:enable

		return array(
			'count' => $count,
			'rows'  => array_values(
				array_map(
					static function ( array $row ): array {
						// The merge ran on the staged tables (`plans/phase_112.md`
						// `112.5c`): the result names the table the site has
						// once it switches.
						return array(
							'table' => Brawnbase_Restore_Staged_Tables::live_name( (string) $row['tbl'] ) ?? (string) $row['tbl'],
							'id'    => (int) $row['ID'],
						);
					},
					$rows
				)
			),
		);
	}

	/**
	 * The columns two tables share, in the order the first has them.
	 *
	 * @param string $a A table.
	 * @param string $b Another.
	 * @return list<string>
	 */
	private static function shared_columns( string $a, string $b ): array {
		return array_values( array_intersect( self::columns( $a ), self::columns( $b ) ) );
	}

	/**
	 * A table's column names, or an empty list when it does not exist.
	 *
	 * @param string $table A table.
	 * @return list<string>
	 */
	private static function columns( string $table ): array {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a table's shape, read once per merge.
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$wpdb->suppress_errors( $suppressed );

		return array_map( 'strval', $columns );
	}

	/**
	 * A MySQL regular expression matching any of the map's user meta names,
	 * `{prefix}` as this site's and `{id}` as a number, or null for none.
	 *
	 * @param array<int, string> $names Names from the map.
	 */
	private static function meta_key_pattern( array $names ): ?string {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		if ( array() === $names ) {
			return null;
		}

		$alternatives = array_map(
			static function ( string $name ) use ( $wpdb ): string {
				$literal = preg_quote( str_replace( '{prefix}', $wpdb->prefix, $name ), '/' );

				return str_replace( preg_quote( '{id}', '/' ), '[0-9]+', $literal );
			},
			$names
		);

		return '^(' . implode( '|', $alternatives ) . ')$';
	}

	/**
	 * 1 and a log line when the last statement was refused, else 0.
	 *
	 * @param string $what What the statement did.
	 */
	private static function refused( string $what ): int {
		/**
		 * WordPress's database object.
		 *
		 * @var wpdb $wpdb
		 */
		global $wpdb;

		$error = (string) $wpdb->last_error;

		if ( '' === $error ) {
			return 0;
		}

		self::log_archive_message( "restore that keeps members: {$what} failed: {$error}" );

		return 1;
	}
}
