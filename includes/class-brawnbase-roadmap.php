<?php
/**
 * The Roadmap tab's two local reads (`plans/phase_113.md` `113.4`, the
 * owner's rulings of 2026-11-30), beside the cloud's feed the settings page
 * reads itself:
 *
 * - **What's new in this plugin:** the plugin's own `readme.txt` changelog,
 *   the newest versions as WordPress.org lists them. From the release after
 *   1.3.1 each line starts `New:`, `Improved:`, `Fixed:` or `Changed:`, drawn as a chip;
 *   an older line has none. No cloud call: the changelog ships in the zip.
 * - **The rail's *New* chip:** shown only for announcements published after
 *   this person last opened the tab, with how many when there is more than
 *   one, as Elementor's notifications count theirs. Each person's own mark,
 *   in their user meta, written when the tab is open (`ajax_mark_seen()`).
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the plugin's changelog and each person's roadmap mark.
 */
final class Brawnbase_Roadmap {

	/**
	 * The user meta holding the newest announcement's publish time (a Unix
	 * timestamp) this person has opened the tab on. Removed on uninstall.
	 */
	public const SEEN_META_KEY = 'brawnbase_roadmap_seen';

	/**
	 * The nonce action of `ajax_mark_seen()`.
	 */
	public const SEEN_NONCE_ACTION = 'brawnbase_roadmap_seen';

	/**
	 * How many versions *What's new in this plugin* lists, the newest first.
	 */
	public const CHANGELOG_VERSIONS = 3;

	/**
	 * The option holding the changelog as read for this plugin version, so
	 * the readme is read once per version, not on every page load. Not
	 * autoloaded; removed on uninstall.
	 */
	public const CHANGELOG_OPTION = 'brawnbase_changelog';

	/**
	 * A changelog line's tag as written in `readme.txt`, and the chip it
	 * draws. English in the readme, as WordPress.org shows it; translated
	 * where the page labels it.
	 *
	 * @var array<string, string>
	 */
	private const CHANGELOG_TAGS = array(
		'New'      => 'new',
		'Improved' => 'improved',
		'Fixed'    => 'fixed',
		'Changed'  => 'changed',
	);

	/**
	 * How many of these announcements were published after this person last
	 * opened the tab. One with no publish time is never new.
	 *
	 * @param int[] $published Each announcement's publish time, 0 for none.
	 */
	public static function unseen_count( array $published ): int {
		$seen = (int) get_user_meta( get_current_user_id(), self::SEEN_META_KEY, true );

		return count(
			array_filter(
				$published,
				static function ( int $time ) use ( $seen ): bool {
					return $time > 0 && $time > $seen;
				}
			)
		);
	}

	/**
	 * A person's first view starts their mark at the newest announcement
	 * published, so their chip counts only what is published after it, never
	 * the whole back catalogue (the owner's ruling, 2026-11-30: *only what's
	 * new from now*). An empty or unread feed starts nothing, so a first view
	 * while the cloud is down does not settle the mark early. A person who
	 * has a mark keeps it.
	 *
	 * @param int[] $published Each announcement's publish time, 0 for none.
	 */
	public static function start_mark( array $published ): void {
		$user_id = get_current_user_id();
		$newest  = array() === $published ? 0 : (int) max( $published );

		if ( $user_id <= 0 || $newest <= 0 || metadata_exists( 'user', $user_id, self::SEEN_META_KEY ) ) {
			return;
		}

		update_user_meta( $user_id, self::SEEN_META_KEY, $newest );
	}

	/**
	 * `wp_ajax_brawnbase_roadmap_seen`: the page says the Roadmap tab is open,
	 * with the newest publish time it drew. Only ever moves the mark forward,
	 * to that time and no later, so a page drawn before a later announcement
	 * cannot hide that one. The time is the cloud's, never compared with this
	 * site's clock, which may run behind it. It is this person's own mark:
	 * whatever the request carries changes only whether their own rail shows
	 * *New*.
	 */
	public static function ajax_mark_seen(): void {
		check_ajax_referer( self::SEEN_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		$published = isset( $_POST['published'] ) ? absint( wp_unslash( $_POST['published'] ) ) : 0;
		$user_id   = get_current_user_id();

		if ( $published > (int) get_user_meta( $user_id, self::SEEN_META_KEY, true ) ) {
			update_user_meta( $user_id, self::SEEN_META_KEY, $published );
		}

		wp_send_json_success();
	}

	/**
	 * The newest versions of this plugin's own changelog, or null when it
	 * cannot be read here. Read once per plugin version and kept in
	 * `CHANGELOG_OPTION`: the readme only changes with the plugin.
	 *
	 * @return list<array{version: string, entries: list<array{tag: string, text: string}>}>|null
	 */
	public static function changelog(): ?array {
		$kept = get_option( self::CHANGELOG_OPTION );

		if ( is_array( $kept ) && BRAWNBASE_VERSION === ( $kept['version'] ?? null ) && array_key_exists( 'versions', $kept ) ) {
			if ( null === $kept['versions'] ) {
				return null;
			}

			if ( self::is_changelog( $kept['versions'] ) ) {
				return $kept['versions'];
			}
		}

		$versions = self::read_changelog();

		update_option(
			self::CHANGELOG_OPTION,
			array(
				'version'  => BRAWNBASE_VERSION,
				'versions' => $versions,
			),
			false
		);

		return $versions;
	}

	/**
	 * Whether a kept copy still has the changelog's shape: an option can
	 * hold anything by the time it is read back, and a copy that does not
	 * is read again from the readme.
	 *
	 * @param mixed $versions What the option holds.
	 * @phpstan-assert-if-true list<array{version: string, entries: list<array{tag: string, text: string}>}> $versions
	 */
	private static function is_changelog( $versions ): bool {
		if ( ! is_array( $versions ) || ! array_is_list( $versions ) ) {
			return false;
		}

		foreach ( $versions as $version ) {
			if ( ! is_array( $version ) || ! is_string( $version['version'] ?? null ) || ! is_array( $version['entries'] ?? null ) || ! array_is_list( $version['entries'] ) ) {
				return false;
			}

			foreach ( $version['entries'] as $entry ) {
				if ( ! is_array( $entry ) || ! is_string( $entry['tag'] ?? null ) || ! is_string( $entry['text'] ?? null ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The readme's changelog, read with WordPress's own filesystem and only
	 * by the `direct` method, so the page never asks for FTP credentials to
	 * show a changelog. WordPress picks the method by writing a test file
	 * in the folder it is given: the uploads folder, never the plugin's own,
	 * which a plugin must not write to (review round 1, *Writing data to
	 * disallowed or incorrect locations*).
	 *
	 * @return list<array{version: string, entries: list<array{tag: string, text: string}>}>|null
	 */
	private static function read_changelog(): ?array {
		global $wp_filesystem;

		$uploads = wp_upload_dir( null, false );
		$context = (string) $uploads['basedir'];

		if ( '' === $context || 'direct' !== get_filesystem_method( array(), $context ) || ! WP_Filesystem( false, $context ) || ! $wp_filesystem instanceof WP_Filesystem_Base ) {
			return null;
		}

		$text = $wp_filesystem->get_contents( BRAWNBASE_DIR . 'readme.txt' );

		return is_string( $text ) ? self::parse_changelog( $text, self::CHANGELOG_VERSIONS ) : null;
	}

	/**
	 * A readme's `== Changelog ==` section, as the versions it lists, newest
	 * first as written, each line's tag read off its front. Markdown a line
	 * carries (links, emphasis, code) is reduced to its text, since the page
	 * prints it as plain text.
	 *
	 * @param string $readme   The readme's text.
	 * @param int    $versions How many versions to return.
	 * @return list<array{version: string, entries: list<array{tag: string, text: string}>}>
	 */
	public static function parse_changelog( string $readme, int $versions ): array {
		$readme = str_replace( array( "\r\n", "\r" ), "\n", $readme );

		if ( ! preg_match( '/^== Changelog ==[ \t]*\n(.*?)(?=^==[^=]|\z)/ms', $readme, $section ) ) {
			return array();
		}

		preg_match_all( '/^= ([^=\n]+?) =[ \t]*\n(.*?)(?=^= |\z)/ms', $section[1], $found, PREG_SET_ORDER );

		$list = array();

		foreach ( array_slice( $found, 0, max( 0, $versions ) ) as $version ) {
			$entries = array();

			foreach ( explode( "\n", $version[2] ) as $line ) {
				if ( ! preg_match( '/^\s*[*-]\s+(.+)$/', $line, $bullet ) ) {
					continue;
				}

				$text = self::plain_text( $bullet[1] );
				$tag  = '';

				if ( preg_match( '/^(' . implode( '|', array_keys( self::CHANGELOG_TAGS ) ) . '):\s*(.+)$/', $text, $tagged ) ) {
					$tag  = self::CHANGELOG_TAGS[ $tagged[1] ];
					$text = $tagged[2];
				}

				if ( '' !== $text ) {
					$entries[] = array(
						'tag'  => $tag,
						'text' => $text,
					);
				}
			}

			if ( array() !== $entries ) {
				$list[] = array(
					'version' => trim( $version[1] ),
					'entries' => $entries,
				);
			}
		}

		return $list;
	}

	/**
	 * One readme line's Markdown, reduced to the text a reader sees.
	 *
	 * @param string $line The line, after its bullet.
	 */
	private static function plain_text( string $line ): string {
		$line = (string) preg_replace( '/\[([^\]]+)\]\([^)]*\)/', '$1', $line );

		// Code spans keep what they hold (`__construct` stays whole), set aside while emphasis is read.
		$code = array();
		$line = (string) preg_replace_callback(
			'/`([^`]+)`/',
			static function ( array $span ) use ( &$code ): string {
				$code[] = $span[1];

				return "\x00" . ( count( $code ) - 1 ) . "\x00";
			},
			$line
		);

		// Only paired emphasis around words, never the marks inside a name such as snake_case.
		$line = (string) preg_replace( '/(?<![\w*])(\*\*|\*)(?=\S)(.+?)(?<=\S)\1(?![\w*])/', '$2', $line );
		$line = (string) preg_replace( '/(?<!\w)(__|_)(?=\S)(.+?)(?<=\S)\1(?!\w)/', '$2', $line );

		$line = (string) preg_replace_callback(
			'/\x00(\d+)\x00/',
			static function ( array $slot ) use ( $code ): string {
				return $code[ (int) $slot[1] ] ?? '';
			},
			$line
		);

		return trim( wp_strip_all_tags( $line ) );
	}
}
