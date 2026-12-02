<?php
/**
 * Login token generation, hashing and (optional) encryption.
 *
 * Tokens are 256-bit random values. Only a keyed HMAC-SHA256 of the token is
 * used for lookups, so a database leak alone cannot be turned into a working
 * login link. When link redisplay is enabled, the token is additionally stored
 * with authenticated encryption (libsodium secretbox) under a key derived from
 * the site's secret salts in wp-config.php.
 *
 * Rotating the AUTH/SECURE_AUTH salts invalidates every existing link.
 *
 * @package TempoGrant
 */

namespace TempoGrant\TemporaryLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Token helper.
 */
final class Token {

	/**
	 * Raw token length in bytes.
	 */
	const BYTES = 32;

	/**
	 * Generates a new URL-safe token (43 characters).
	 *
	 * @return string
	 */
	public static function generate() {
		return rtrim( strtr( base64_encode( random_bytes( self::BYTES ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe token encoding.
	}

	/**
	 * Whether a value has the exact shape of a token. Checked before any database work.
	 *
	 * @param mixed $token Candidate.
	 * @return bool
	 */
	public static function is_well_formed( $token ) {
		return is_string( $token ) && 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $token );
	}

	/**
	 * Keyed hash used for storage and lookup.
	 *
	 * @param string $token Token.
	 * @return string 64 hex characters.
	 */
	public static function hash( $token ) {
		return hash_hmac( 'sha256', $token, self::hash_key() );
	}

	/**
	 * Constant-time check of a token against a stored hash.
	 *
	 * @param string $token Token.
	 * @param string $hash  Stored hash.
	 * @return bool
	 */
	public static function verify( $token, $hash ) {
		return self::is_well_formed( $token ) && is_string( $hash ) && hash_equals( $hash, self::hash( $token ) );
	}

	/**
	 * Encrypts a token for optional redisplay.
	 *
	 * @param string $token Token.
	 * @return string Base64 payload, or '' when encryption is unavailable.
	 */
	public static function encrypt( $token ) {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return '';
		}
		try {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $token, $nonce, self::encryption_key() );
		} catch ( \Exception $e ) {
			return '';
		}
		return 'v1:' . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext storage.
	}

	/**
	 * Decrypts a stored token.
	 *
	 * @param string $payload Stored payload.
	 * @return string Token, or '' on failure (tampered data, rotated salts, ...).
	 */
	public static function decrypt( $payload ) {
		if ( ! is_string( $payload ) || 0 !== strpos( $payload, 'v1:' ) || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $payload, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext storage.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::encryption_key()
			);
		} catch ( \Exception $e ) {
			return '';
		}
		return ( is_string( $plain ) && self::is_well_formed( $plain ) ) ? $plain : '';
	}

	/**
	 * Builds the public login URL for a token.
	 *
	 * @param string $token   Token.
	 * @param int    $blog_id Site the access belongs to.
	 * @return string
	 */
	public static function login_url( $token, $blog_id = 0 ) {
		$base = ( is_multisite() && $blog_id ) ? get_home_url( (int) $blog_id, '/' ) : home_url( '/' );
		// The token goes in the fragment (#…), which browsers never send to the server: it cannot
		// end up in access logs, proxy logs or Referer headers. See Authenticator::render_open_page().
		$url = add_query_arg( 'tempogrant_login', '1', $base ) . '#' . $token;

		/**
		 * Filters a generated temporary login URL.
		 *
		 * @param string $url     Login URL.
		 * @param int    $blog_id Site ID.
		 */
		return (string) apply_filters( 'tempogrant_login_url', $url, $blog_id );
	}

	/**
	 * HMAC key derived from the wp-config salts.
	 *
	 * @return string
	 */
	private static function hash_key() {
		return hash_hmac( 'sha256', 'sectl-token-lookup', wp_salt( 'auth' ) );
	}

	/**
	 * 32-byte encryption key derived from the wp-config salts (separate from the hash key).
	 *
	 * @return string
	 */
	private static function encryption_key() {
		return hash_hmac( 'sha256', 'sectl-token-encryption', wp_salt( 'secure_auth' ), true );
	}
}
