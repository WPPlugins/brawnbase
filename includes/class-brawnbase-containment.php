<?php
/**
 * A contained site, as wp-admin shows it (`plans/phase_12.md` `12.10a`, the
 * states `plans/phase_26.md` `26.3d` wires).
 *
 * @package Brawnbase
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the plugin knows about a containment, and the words for it.
 *
 * When the Brawnbase cloud finds changed files and nobody reviews them, or an
 * owner pauses the site, the site is paused (`flagged`, `plans/phase_26.md`
 * § *The containment policy*): backups, media uploads and plugin updates stop,
 * while restores and the security report keep working. Lifting the pause in
 * the dashboard switches the old connection off, so the site must reconnect.
 * The cloud enforces all of this; the plugin only explains it.
 *
 * `12.10a` draws the states and `26.3d` sources them (`plans/phase_26.md`):
 *
 * - **Paused** comes from the cloud on two paths, so wp-admin shows it on load
 *   and not only after a click: every status read carries `containment`
 *   (`WpSiteBackupStatusController`), which {@see self::record()} keeps, and
 *   every refusal from a gated route carries `siteStatus`
 *   (`EnsureSiteIsActive`), which {@see self::paused_after()} turns into a
 *   fresh read.
 * - **Reconnect** cannot come from the cloud. Lifting the pause revokes this
 *   site's credential (`26.1` ruling 6), so the cloud stops answering it at
 *   all, the same as for a token it never issued. The plugin infers it
 *   instead: a credential refused while the last read said paused
 *   ({@see self::credential_refused()}). One edge reads wrong: a credential
 *   switched off for a conflict (`26.2`) during a pause also shows the
 *   reconnect card, whose advice, to reconnect, is still right.
 *
 * What the plugin knows lives in one option, never autoloaded, cleared by a
 * fresh connection or a disconnect ({@see self::forget()}). The
 * `brawnbase_containment_state` filter sees it last, for previews and tests.
 * Both are display-only: refusals happen in the cloud, so a filter or an
 * option that fakes or hides a pause changes nothing the cloud allows.
 *
 * The words are `26.1c`'s approved copy, the same the dashboard's
 * `containment-notice.tsx` and the emails use, so no surface disagrees.
 */
final class Brawnbase_Containment {

	/**
	 * What the cloud last said: `array{stage: 'paused', cause: string, paused_at: string|null, review_url: string}`,
	 * or `array{stage: 'reconnect'}` once a paused site's credential is refused.
	 */
	public const OPTION = 'brawnbase_containment';

	/**
	 * The cloud's link to the review that lifts the pause, kept only when it
	 * is on the cloud's own address: `BRAWNBASE_API_BASE`'s scheme and host,
	 * where the cloud builds it (`route('site-security')`). Any other host,
	 * or a value that is not http(s) (the picker assigns it to `href` in JS,
	 * past any template escaping), is '', and each caller draws its own link
	 * or none (`plans/phase_105.md` 1.6.1's L4).
	 *
	 * @param string $url The cloud's `reviewUrl`.
	 */
	private static function review_url( string $url ): string {
		$url    = esc_url_raw( $url, array( 'http', 'https' ) );
		$origin = self::origin( $url );

		return null !== $origin && self::origin( BRAWNBASE_API_BASE ) === $origin ? $url : '';
	}

	/**
	 * A URL's scheme, host and port, lowercased, or null when it has no
	 * scheme or host, or names a user.
	 *
	 * @param string $url An absolute URL.
	 */
	private static function origin( string $url ): ?string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		return strtolower( $parts['scheme'] . '://' . $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/** The status a paused site's refusal names (`Site::FLAGGED_STATUS` cloud-side). */
	private const PAUSED_SITE_STATUS = 'flagged';

	/**
	 * The current containment, validated, or null when the site is not
	 * contained.
	 *
	 * @return array{stage: 'paused', cause: 'owner'|'window'|'unknown', paused_by: string|null, paused_on: string|null, review_url: string}|array{stage: 'reconnect', lifted_by: string|null}|null
	 */
	public static function state(): ?array {
		/**
		 * Filters the site's containment: what the cloud last said, for
		 * previews and tests to replace. Display-only; see the class docblock.
		 *
		 * @param array<string, mixed>|null $state Null when not contained.
		 */
		$state = apply_filters( 'brawnbase_containment_state', self::stored() );

		if ( ! is_array( $state ) ) {
			return null;
		}

		$name = static fn( $value ): ?string => is_string( $value ) && '' !== trim( $value ) ? $value : null;

		if ( 'paused' === ( $state['stage'] ?? null ) ) {
			return array(
				'stage'      => 'paused',
				'cause'      => self::cause( $state['cause'] ?? null ),
				'paused_by'  => $name( $state['paused_by'] ?? null ),
				'paused_on'  => $name( $state['paused_on'] ?? null ),
				'review_url' => is_string( $state['review_url'] ?? null ) ? self::review_url( $state['review_url'] ) : '',
			);
		}

		if ( 'reconnect' === ( $state['stage'] ?? null ) ) {
			return array(
				'stage'     => 'reconnect',
				'lifted_by' => $name( $state['lifted_by'] ?? null ),
			);
		}

		return null;
	}

	/**
	 * Keeps what a successful status read says (`Brawnbase_Cloud_Client::status()`
	 * calls this on every one): the pause, or nothing, which also ends a
	 * remembered reconnect, since a working credential is a reconnected one.
	 *
	 * @param array<string, mixed> $status The decoded status payload.
	 */
	public static function record( array $status ): void {
		$containment = is_array( $status['containment'] ?? null ) ? $status['containment'] : null;

		if ( null === $containment || 'paused' !== ( $containment['stage'] ?? null ) ) {
			delete_option( self::OPTION );

			return;
		}

		update_option(
			self::OPTION,
			array(
				'stage'      => 'paused',
				'cause'      => is_string( $containment['cause'] ?? null ) ? $containment['cause'] : '',
				'paused_at'  => is_string( $containment['pausedAt'] ?? null ) ? $containment['pausedAt'] : null,
				'review_url' => is_string( $containment['reviewUrl'] ?? null ) ? $containment['reviewUrl'] : '',
			),
			false
		);
	}

	/**
	 * Whether a failed cloud call was refused because the site is paused: a
	 * 403 whose body names the paused status (`EnsureSiteIsActive`).
	 *
	 * @param mixed $result A cloud call's result.
	 * @phpstan-assert-if-true =WP_Error $result
	 */
	public static function is_pause_refusal( $result ): bool {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}

		$data = $result->get_error_data();

		return is_array( $data )
			&& 403 === ( $data['status'] ?? null )
			&& is_array( $data['body'] ?? null )
			&& self::PAUSED_SITE_STATUS === ( $data['body']['siteStatus'] ?? null );
	}

	/**
	 * Whether a failed cloud call was refused because the cloud no longer
	 * knows this site's credential: a 401 the cloud sent, which a lift's
	 * revocation gives. Not the plugin's own "not connected", which carries a
	 * 401 too (`Brawnbase_Cloud_Http::token()`) but asked the cloud nothing.
	 *
	 * @param mixed $result A cloud call's result.
	 */
	public static function is_credential_refusal( $result ): bool {
		if ( ! is_wp_error( $result ) || 'brawnbase_not_connected' === $result->get_error_code() ) {
			return false;
		}

		$data = $result->get_error_data();

		return is_array( $data ) && 401 === ( $data['status'] ?? null );
	}

	/**
	 * The paused card's words after a refused action, or null when the
	 * refusal was not a pause.
	 *
	 * A pause already remembered is shown as it is: the refusal confirms it,
	 * and parallel refusals (the picker's first two calls) must not each
	 * cost a status read. Otherwise the status is re-read once, so the card
	 * names the cause the dashboard does. If that read cannot say (it
	 * failed, or an older cloud sends no `containment`), the pause is
	 * remembered without a cause rather than not shown; a read refused
	 * outright is a lift racing the click, and {@see self::credential_refused()}
	 * has already turned it into a reconnect.
	 *
	 * @param mixed $result A cloud call's result; anything but a pause refusal is null.
	 * @return array<string, mixed>|null {@see self::paused_view_model()}'s shape.
	 */
	public static function paused_after( $result ): ?array {
		if ( ! self::is_pause_refusal( $result ) ) {
			return null;
		}

		if ( 'paused' === self::stored_stage() ) {
			return self::paused_view_model();
		}

		// `status()` records the site's containment itself, so it is read again.
		$status = Brawnbase_Cloud_Client::status();

		if ( 'paused' !== self::stored_stage() && ! self::is_credential_refusal( $status ) ) {
			update_option(
				self::OPTION,
				array(
					'stage'      => 'paused',
					'cause'      => '',
					'paused_at'  => null,
					'review_url' => '',
				),
				false
			);
		}

		return self::paused_view_model();
	}

	/**
	 * A refused action's message: the pause's own words when it was a pause,
	 * the reconnect card's when a lift raced it, else the cloud's message.
	 * Plain text: callers escape it.
	 *
	 * @param WP_Error $error The refused call.
	 */
	public static function explain( WP_Error $error ): string {
		$paused = self::paused_after( $error );

		if ( null === $paused ) {
			$reconnect = self::is_pause_refusal( $error ) ? self::reconnect_card() : null;

			return null === $reconnect ? $error->get_error_message() : $reconnect['desc'];
		}

		return sprintf(
			/* translators: 1: the pause's title, e.g. "This site is paused to protect it". 2: what is paused and what still works. */
			__( '%1$s. %2$s', 'brawnbase' ),
			$paused['title'],
			$paused['body']
		);
	}

	/**
	 * The cloud refused this site's credential outright: a 401 on a status
	 * read (the settings page's `Connection::status()`, which forgets the
	 * token, or `Brawnbase_Cloud_Client::status()` from the screens and the
	 * picker), on the tick's check-in (`Brawnbase_Check_In`) or on a picker
	 * call. If the last read said paused, that is the
	 * lift revoking it, so the site now needs a reconnect, wherever wp-admin
	 * looks next.
	 */
	public static function credential_refused(): void {
		if ( 'paused' === self::stored_stage() ) {
			update_option( self::OPTION, array( 'stage' => 'reconnect' ), false );
		}
	}

	/** A fresh connection or a disconnect: nothing remembered applies any more. */
	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * The cause as the card words it: `unreviewed` is the cloud's name for
	 * the window running out (`ContainmentCause`), `window` the fixtures'.
	 * Anything else, including the cause-less pause {@see self::paused_after()}
	 * remembers when it cannot read one, claims no reason at all.
	 *
	 * @param mixed $cause The stored or filtered cause.
	 * @return 'owner'|'window'|'unknown'
	 */
	private static function cause( $cause ): string {
		if ( 'owner' === $cause ) {
			return 'owner';
		}

		return in_array( $cause, array( 'unreviewed', 'window' ), true ) ? 'window' : 'unknown';
	}

	/**
	 * The remembered containment's stage, or null. Read fresh on every call:
	 * a status read in between records a new one (`paused_after()`).
	 *
	 * @phpstan-impure
	 */
	private static function stored_stage(): mixed {
		return self::stored()['stage'] ?? null;
	}

	/**
	 * The remembered containment in `state()`'s input shape, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function stored(): ?array {
		$stored = get_option( self::OPTION, null );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		if ( 'reconnect' === ( $stored['stage'] ?? null ) ) {
			return array( 'stage' => 'reconnect' );
		}

		if ( 'paused' !== ( $stored['stage'] ?? null ) ) {
			return null;
		}

		$paused_at = is_string( $stored['paused_at'] ?? null ) ? strtotime( $stored['paused_at'] ) : false;

		return array(
			'stage'      => 'paused',
			'cause'      => $stored['cause'] ?? '',
			// No name travels through a site token (`26.3b`): the copy says "A teammate".
			'paused_by'  => null,
			'paused_on'  => false === $paused_at ? null : wp_date( (string) get_option( 'date_format' ), $paused_at ),
			'review_url' => $stored['review_url'] ?? '',
		);
	}

	/**
	 * The paused card's words, or null when the site is not paused.
	 *
	 * @return array{title: string, body: string, paused_label: string, paused_items: list<string>, working_label: string, working_items: list<string>, review_label: string, review_url: string, chip: string}|null
	 */
	public static function paused_view_model(): ?array {
		$state = self::state();

		if ( null === $state || 'paused' !== $state['stage'] ) {
			return null;
		}

		$teammate = __( 'A teammate', 'brawnbase' );

		if ( 'owner' === $state['cause'] ) {
			$title = sprintf(
				/* translators: %s: the name of the person who paused the site. */
				__( '%s paused this site', 'brawnbase' ),
				$state['paused_by'] ?? $teammate
			);
			$body = __( 'Backups, media uploads and plugin updates are off; restores and the security report still work.', 'brawnbase' );
		} elseif ( 'unknown' === $state['cause'] ) {
			// No cause to name, so no claim about one.
			$title = __( 'This site is paused to protect it', 'brawnbase' );
			$body  = __( 'Backups, media uploads and plugin updates are off; restores and the security report still work.', 'brawnbase' );
		} else {
			$title = __( 'This site is paused to protect it', 'brawnbase' );
			$body  = null === $state['paused_on']
				// Without a date, the same sentence with no blank where it goes.
				? __( "Changed files weren't reviewed in time, so backups, media uploads and plugin updates are paused. Restores and the security report still work. Review the files, then lift the pause in Brawnbase.", 'brawnbase' )
				: sprintf(
					/* translators: %s: the date the review window ran out. */
					__( "Changed files weren't reviewed by %s, so backups, media uploads and plugin updates are paused. Restores and the security report still work. Review the files, then lift the pause in Brawnbase.", 'brawnbase' ),
					$state['paused_on']
				);
		}

		return array(
			'title'         => $title,
			'body'          => $body,
			'paused_label'  => __( 'Paused', 'brawnbase' ),
			'paused_items'  => array(
				__( 'Backups', 'brawnbase' ),
				__( 'Media uploads', 'brawnbase' ),
				__( 'Plugin updates', 'brawnbase' ),
			),
			'working_label' => __( 'Still working', 'brawnbase' ),
			'working_items' => array(
				__( 'Restores, of one file or the whole site', 'brawnbase' ),
				__( 'The security report and its checks', 'brawnbase' ),
			),
			'review_label'  => __( 'Review in Brawnbase', 'brawnbase' ),
			'review_url'    => $state['review_url'],
			'chip'          => __( 'Paused', 'brawnbase' ),
		);
	}

	/**
	 * The reconnect card in the picker's card shape, or null when no lift is
	 * waiting for a reconnect: the same words as {@see self::reconnect_card()},
	 * with a link to the settings page, where reconnecting happens.
	 *
	 * @param string $settings_url The settings page's URL.
	 * @return array{title: string, body: string, review_label: string, review_url: string}|null
	 */
	public static function reconnect_view_model( string $settings_url ): ?array {
		$card = self::reconnect_card();

		if ( null === $card ) {
			return null;
		}

		return array(
			'title'        => $card['title'],
			'body'         => $card['desc'],
			'review_label' => __( 'Reconnect the site', 'brawnbase' ),
			'review_url'   => $settings_url,
		);
	}

	/**
	 * The reconnect card, in `Brawnbase_Settings_Page::state_card_definitions()`'s
	 * shape, or null when no lift is waiting for a reconnect.
	 *
	 * @return array{tag: string, icon: string, class: string, title: string, desc: string}|null
	 */
	public static function reconnect_card(): ?array {
		$state = self::state();

		if ( null === $state || 'reconnect' !== $state['stage'] ) {
			return null;
		}

		return array(
			'tag'   => __( 'Reconnect needed', 'brawnbase' ),
			'icon'  => 'plug',
			'class' => 'reconnect',
			'title' => __( 'The pause is lifted: reconnect the site', 'brawnbase' ),
			'desc'  => sprintf(
				/* translators: %s: the name of the person who lifted the pause. */
				__( '%s lifted the pause. Its old connection was switched off because it may have been exposed; reconnect to resume backups.', 'brawnbase' ),
				$state['lifted_by'] ?? __( 'A teammate', 'brawnbase' )
			),
		);
	}
}
