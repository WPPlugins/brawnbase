<?php
/**
 * Persistence for the shared connection option.
 *
 * @package Brawnbase_Connect
 */

declare(strict_types=1);

namespace Brawnbase\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns the single `brawnbase_connection` option — the shared connection
 * state every bundled Brawnbase plugin reads (ADR-0010: "owned by the
 * connection state, not by any single plugin"). autoload = no: this is only
 * read on the settings screen and immediately before an outbound API call,
 * never on every front-end request.
 */
final class Store {

	private const OPTION = 'brawnbase_connection';

	/**
	 * Why the last connection ended without the administrator ending it,
	 * {@see self::forget_because()}.
	 */
	private const LOST_OPTION = 'brawnbase_connection_lost';

	/** What {@see self::LOST_OPTION} may hold. */
	private const LOST_REASONS = array( 'expired', 'undecryptable' );

	/**
	 * Whether a connection option is present at all, independent of whether
	 * it can still be decrypted. Lets a caller distinguish "never connected"
	 * from "connected once, but the stored credential is no longer readable"
	 * (e.g. `wp_salt('auth')` changed under a host migration or a security
	 * plugin's key rotation) — `get()` alone returns null for both.
	 */
	public static function exists(): bool {
		return null !== get_option( self::OPTION, null );
	}

	/**
	 * Reads and decrypts the stored connection, if any.
	 *
	 * @return array{token: string, site_id: string, site_url: string, connected_at: int}|null
	 */
	public static function get(): ?array {
		$raw = get_option( self::OPTION, null );

		if ( ! is_array( $raw ) || ! isset( $raw['token'] ) || ! is_string( $raw['token'] ) ) {
			return null;
		}

		$token = Crypto::decrypt( $raw['token'] );

		if ( null === $token ) {
			return null;
		}

		return array(
			'token'        => $token,
			'site_id'      => isset( $raw['site_id'] ) ? (string) $raw['site_id'] : '',
			'site_url'     => isset( $raw['site_url'] ) ? (string) $raw['site_url'] : '',
			'connected_at' => isset( $raw['connected_at'] ) ? (int) $raw['connected_at'] : 0,
		);
	}

	/**
	 * {@see self::get()}, read from the database rather than this request's
	 * object cache: for a long request, such as a WP-Cron event waiting on the
	 * cloud, that must know whether another request connected, reconnected or
	 * disconnected meanwhile. Drops only this option from `notoptions`, as
	 * core does, since that list is the whole site's.
	 *
	 * @return array{token: string, site_id: string, site_url: string, connected_at: int}|null
	 */
	public static function get_from_database(): ?array {
		self::drop_cached();

		return self::get();
	}

	/**
	 * Drops this request's cached copy of the connection, and its cached
	 * absence, so the next read goes to the database.
	 */
	private static function drop_cached(): void {
		wp_cache_delete( self::OPTION, 'options' );

		$missing = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $missing ) && isset( $missing[ self::OPTION ] ) ) {
			unset( $missing[ self::OPTION ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}

	/**
	 * Encrypts and persists the connection, autoload disabled.
	 *
	 * @param string $token    The plaintext site credential.
	 * @param string $site_id  The cloud-side site id the credential belongs to.
	 * @param string $site_url This site's own URL, for display only.
	 * @return bool Whether the option was written.
	 */
	public static function put( string $token, string $site_id, string $site_url ): bool {
		$encrypted = Crypto::encrypt( $token );

		if ( null === $encrypted ) {
			return false;
		}

		$written = update_option(
			self::OPTION,
			array(
				'token'        => $encrypted,
				'site_id'      => $site_id,
				'site_url'     => $site_url,
				'connected_at' => time(),
			),
			false
		);

		if ( $written ) {
			delete_option( self::LOST_OPTION );
		}

		return $written;
	}

	/**
	 * Deletes the stored connection entirely: the administrator's own
	 * disconnect, so nothing about why it ended is kept.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
		delete_option( self::LOST_OPTION );
	}

	/**
	 * Deletes the stored connection and keeps why, until the site connects
	 * again or is disconnected on purpose. The read that finds a credential
	 * refused or unreadable is often not the one the administrator sees (the
	 * daily address read, another open tab), so the reason must outlive it
	 * (`plans/phase_112.md` `112.8`'s live run, 2026-12-13).
	 *
	 * @param 'expired'|'undecryptable' $reason Why the credential is gone.
	 */
	public static function forget_because( string $reason ): void {
		delete_option( self::OPTION );
		update_option( self::LOST_OPTION, $reason, false );

		// A reconnect in another request between the two writes cleared the
		// reason before it was written ({@see self::put()}): the site is
		// connected, so no reason applies. One after this check clears it
		// itself.
		self::drop_cached();

		if ( self::exists() ) {
			delete_option( self::LOST_OPTION );
		}
	}

	/**
	 * Why the last connection ended, when it was not the administrator's
	 * doing; null otherwise.
	 *
	 * @return 'expired'|'undecryptable'|null
	 */
	public static function lost_reason(): ?string {
		$reason = get_option( self::LOST_OPTION, null );

		return in_array( $reason, self::LOST_REASONS, true ) ? $reason : null;
	}
}
