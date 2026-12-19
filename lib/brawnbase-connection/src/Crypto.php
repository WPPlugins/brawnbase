<?php
/**
 * At-rest encryption for the site credential.
 *
 * @package Brawnbase_Connect
 */

declare(strict_types=1);

namespace Brawnbase\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * At-rest encryption for the secrets the plugin keeps in wp_options (the site
 * credential, the Image CDN's signing key), with the sodium WordPress itself
 * ships (`plans/phase_112.md` `112.5f`).
 *
 * Core loads `sodium_compat` on every request where PHP's own sodium
 * extension is missing (`wp-includes/compat.php`: *"sodium_crypto_box() was
 * introduced with Sodium in PHP 7.2, but the extension may not be enabled"*,
 * then `require ABSPATH . WPINC . '/sodium_compat/autoload.php'`). So
 * `sodium_crypto_secretbox()` (XSalsa20-Poly1305, authenticated) exists on
 * every site this plugin supports, `openssl` or not: in every build of the
 * extension, and in the polyfill. The XChaCha20-Poly1305 AEAD does not: an
 * extension built against libsodium older than 1.0.12 lacks it, and core
 * then loads no polyfill, since `sodium_crypto_box()` exists. Until 112.5f
 * this class used PHP's `openssl` and refused to store anything without it.
 *
 * The key is derived from wp_salt('auth'), unique per install and the salt
 * WordPress keys its cookies with. Where AUTH_KEY and AUTH_SALT are set in
 * wp-config.php, it is a secret only the filesystem knows. Where they are
 * missing or left at core's placeholder, core generates the salt and keeps
 * it as a site option (`wp_salt()`), beside the value in the database, and
 * the encryption then guards only against the option row read on its own.
 *
 * A value written before 112.5f (AES-256-GCM through `openssl`, no prefix) is
 * still read, and is written in this format the next time it is saved: the
 * credential at its weekly rotation (`Brawnbase_Credential_Rotator`), the
 * Image CDN's key at its next refresh. Never on a read, which would race a
 * rotation or a disconnect writing the same option. Remove that reader in
 * the first plugin release after `plans/phase_105.md` `105.10`'s first SVN
 * commit: no install outside Brawnbase's own test sites exists before it
 * (sign-up is closed), and each of those has rotated by then (a site whose
 * rotation keeps failing is reconnected, which saves it anew). Owned by
 * `Project Issues/preexisting-issues.md` `wp-plugin/crypto-openssl-reader`.
 */
final class Crypto {

	/**
	 * Marks a value this format wrote. The old format was bare base64, which
	 * never contains a colon.
	 *
	 * The rest is hex through core's sodium (`sodium_bin2hex()`, constant
	 * time), not base64, which WordPress's coding standards discourage.
	 */
	private const PREFIX = 'bb2:';

	/**
	 * The pre-112.5f cipher, read only.
	 */
	private const LEGACY_CIPHER = 'aes-256-gcm';

	/**
	 * The pre-112.5f format's GCM tag length, in bytes.
	 */
	private const LEGACY_TAG_BYTES = 16;

	/**
	 * Encrypts a secret for storage.
	 *
	 * @param string $plaintext The secret to encrypt.
	 * @return string|null The stored form (prefix, then hex of nonce and ciphertext), or null if sodium refused, which the caller treats as "do not store".
	 */
	public static function encrypt( string $plaintext ): ?string {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) || ! function_exists( 'sodium_bin2hex' ) ) {
			return null;
		}

		try {
			$nonce      = random_bytes( \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, self::derive_key() );
		} catch ( \Exception $exception ) {
			// No entropy source (random_bytes) or sodium refusing (SodiumException).
			return null;
		}

		return self::PREFIX . sodium_bin2hex( $nonce . $ciphertext );
	}

	/**
	 * Decrypts a secret `encrypt()` produced, or one the pre-112.5f format did.
	 *
	 * @param string $stored The stored form.
	 * @return string|null The original plaintext, or null if it cannot be decrypted (tampered with, another install's salt, or damaged).
	 */
	public static function decrypt( string $stored ): ?string {
		if ( ! self::is_current( $stored ) ) {
			return self::decrypt_legacy( $stored );
		}

		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) || ! function_exists( 'sodium_hex2bin' ) ) {
			return null;
		}

		try {
			$raw = sodium_hex2bin( substr( $stored, strlen( self::PREFIX ) ) );
		} catch ( \Exception $exception ) {
			// Not hex: the extension throws SodiumException, core's polyfill RangeException.
			return null;
		}

		if ( strlen( $raw ) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}

		$nonce      = substr( $raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = substr( $raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		try {
			$plaintext = sodium_crypto_secretbox_open( $ciphertext, $nonce, self::derive_key() );
		} catch ( \SodiumException $exception ) {
			return null;
		}

		return is_string( $plaintext ) ? $plaintext : null;
	}

	/**
	 * Whether a stored value is in the current format. One that is not still
	 * reads, and is written in this format the next time its owner saves it.
	 *
	 * @param string $stored The stored form.
	 */
	public static function is_current( string $stored ): bool {
		return 0 === strpos( $stored, self::PREFIX );
	}

	/**
	 * Reads the pre-112.5f format: base64 of IV, GCM tag and ciphertext. Only
	 * a site with `openssl` could have written one, so a site without it has
	 * none to read.
	 *
	 * @param string $encoded The base64 payload.
	 * @return string|null The plaintext, or null if it cannot be decrypted.
	 */
	private static function decrypt_legacy( string $encoded ): ?string {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return null;
		}

		$raw = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage encoding, not obfuscation.

		if ( false === $raw ) {
			return null;
		}

		$iv_length = openssl_cipher_iv_length( self::LEGACY_CIPHER );

		// Below 1 also covers the false that PHP returns for a cipher it lacks.
		if ( $iv_length < 1 || strlen( $raw ) < $iv_length + self::LEGACY_TAG_BYTES ) {
			return null;
		}

		$iv         = substr( $raw, 0, $iv_length );
		$tag        = substr( $raw, $iv_length, self::LEGACY_TAG_BYTES );
		$ciphertext = substr( $raw, $iv_length + self::LEGACY_TAG_BYTES );

		$plaintext = openssl_decrypt( $ciphertext, self::LEGACY_CIPHER, self::derive_key(), OPENSSL_RAW_DATA, $iv, $tag );

		return false === $plaintext ? null : $plaintext;
	}

	/**
	 * Derives this install's symmetric key, as before 112.5f, so a value of
	 * either format reads with it.
	 *
	 * @return string A 32-byte key, derived from this install's own auth salt.
	 */
	private static function derive_key(): string {
		return hash( 'sha256', wp_salt( 'auth' ), true );
	}
}
