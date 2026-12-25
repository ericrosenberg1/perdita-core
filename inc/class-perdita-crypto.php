<?php
/**
 * Secret encryption at rest.
 *
 * Some modules (SMTP, payment gateways) need a secret a beginner can just
 * type into the admin. This encrypts those values with a random key Perdita
 * creates for the site and saves in an option of its own, so a settings export,
 * a log, or a screen that prints a setting never shows the secret itself.
 *
 * The key sits in the same database as the values. A site that wants the two
 * apart can define PERDITA_SECRET_KEY (32 or more random bytes, base64) in
 * wp-config.php, and Perdita uses that key for every value it saves from then
 * on. It still reads the values it saved before.
 *
 * @package Perdita
 */

defined( 'ABSPATH' ) || exit;

/**
 * Secret encryption at rest.
 *
 * @package Perdita
 */
class Perdita_Crypto {

	const PREFIX = 'psx1:'; // Versioned so the scheme can change later.

	/**
	 * Option with the site's key, as hex. A network has one, since a user's
	 * two-factor secret works on every site in it.
	 */
	const KEY_OPTION = 'perdita_secret_token';

	/**
	 * Encrypt a string for storage. Returns '' for an empty input so a blank
	 * field stays blank rather than storing an encrypted empty string.
	 *
	 * WordPress loads sodium_compat on a host without the sodium extension,
	 * so these functions exist on every site.
	 *
	 * @param string $plaintext Secret value.
	 * @return string Prefixed, base64 ciphertext, or '' on empty input.
	 */
	public static function encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;
		if ( '' === $plaintext ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . sodium_bin2base64( $nonce . sodium_crypto_secretbox( $plaintext, $nonce, self::key() ), SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	/**
	 * Decrypt a value produced by encrypt(). Returns '' if the value isn't
	 * ours or can't be authenticated.
	 *
	 * The '' return is deliberately ambiguous -- it means BOTH "nothing was
	 * ever stored" and "something was stored but we could not read it" --
	 * which is why decrypt_strict() exists alongside it. Every caller that
	 * makes a security decision on the result (is this check enabled? do we
	 * have a secret to verify with?) must use decrypt_strict() and handle
	 * false, or it will silently treat an unreadable secret as an absent
	 * one. Callers where '' and "unreadable" genuinely lead to the same
	 * safe outcome (no password, so no authenticated send) can keep using
	 * this. The plugin ecosystem depends on the string return type, so the
	 * contract here does not change.
	 *
	 * Failures are recorded (see record_failure()) so the site owner gets an
	 * admin notice instead of a feature that just quietly stops working.
	 *
	 * @param string $stored  Stored value.
	 * @param string $context Optional human-readable feature name, used in
	 *                        the admin notice to say what stopped working.
	 * @return string
	 */
	public static function decrypt( $stored, $context = '' ) {
		$plain = self::decrypt_strict( $stored );
		if ( false === $plain ) {
			// A non-empty value we cannot read is always worth naming,
			// whether it is one of our blobs that no longer authenticates
			// (the changed-key case) or something that was never ours. An
			// empty stored value is not a failure, it is an empty setting,
			// and decrypt_strict() returns '' for that rather than false.
			self::record_failure( $context );
			return '';
		}
		return $plain;
	}

	/**
	 * Decrypt with an unambiguous failure signal: false when the value
	 * cannot be read (not one of our blobs, or it fails authentication
	 * because the key changed), and '' only when nothing was stored in the
	 * first place.
	 *
	 * A changed PERDITA_SECRET_KEY is the realistic case, and it makes every
	 * stored secret unreadable at once.
	 * With decrypt()'s string contract alone, a caller cannot tell that
	 * from "the owner never filled this in", so anti-spam and payment
	 * checks silently turn themselves off.
	 *
	 * @param string $stored Stored value.
	 * @return string|false Plaintext, '' if nothing was stored, false on failure.
	 */
	public static function decrypt_strict( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return false;
		}
		foreach ( self::keys() as $key ) {
			$plain = self::open( $stored, $key );
			if ( false !== $plain ) {
				return $plain;
			}
		}
		return false;
	}

	/**
	 * Open one value with one key.
	 *
	 * @param string $stored Prefixed value.
	 * @param string $key    32 raw bytes.
	 * @return string|false
	 */
	private static function open( $stored, $key ) {
		try {
			$raw = sodium_base642bin( substr( $stored, strlen( self::PREFIX ) ), SODIUM_BASE64_VARIANT_ORIGINAL );
			if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
				return false;
			}
			return sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		} catch ( Exception $e ) {
			return false; // Not base64.
		}
	}

	/**
	 * A stored value encrypted again with the current key, when an older key
	 * wrote it. Anything else comes back unchanged.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function reencrypt( $stored ) {
		$stored = (string) $stored;
		if ( ! self::is_encrypted( $stored ) || false !== self::open( $stored, self::key() ) ) {
			return $stored;
		}
		$plain = self::decrypt_strict( $stored );
		return is_string( $plain ) && '' !== $plain ? self::encrypt( $plain ) : $stored;
	}

	/**
	 * Feature names whose stored secret could not be decrypted during this
	 * request. Request-scoped on purpose: this is a "tell the owner what
	 * just happened" signal, not persisted state to clean up later.
	 *
	 * @var string[]
	 */
	private static $failures = array();

	/**
	 * Whether the admin_notices callback has already been registered, so a
	 * page that decrypts several secrets only ever hooks it once.
	 *
	 * @var bool
	 */
	private static $notice_hooked = false;

	/**
	 * Record an unreadable secret and make sure the admin notice is wired up.
	 *
	 * @param string $context Human-readable feature name, or '' if unknown.
	 */
	private static function record_failure( $context ) {
		$context = trim( (string) $context );
		if ( '' === $context ) {
			$context = __( 'an encrypted setting', 'perdita-core' );
		}
		if ( ! in_array( $context, self::$failures, true ) ) {
			self::$failures[] = $context;
		}
		if ( ! self::$notice_hooked && function_exists( 'add_action' ) ) {
			self::$notice_hooked = true;
			add_action( 'admin_notices', array( __CLASS__, 'render_failure_notice' ) );
		}
	}

	/**
	 * Feature names that failed to decrypt in this request.
	 *
	 * @return string[]
	 */
	public static function failures() {
		return self::$failures;
	}

	/**
	 * Whether anything failed to decrypt in this request.
	 *
	 * @return bool
	 */
	public static function had_failure() {
		return ! empty( self::$failures );
	}

	/**
	 * Admin notice: an encrypted setting could not be read. Names the
	 * affected features and the one thing that actually causes this, so the
	 * owner re-enters the secret rather than hunting a phantom bug.
	 */
	public static function render_failure_notice() {
		if ( empty( self::$failures ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>';
		esc_html_e( 'Perdita could not read one of its encrypted settings.', 'perdita-core' );
		echo '</strong> ';
		printf(
			/* translators: %s: comma-separated list of affected feature names. */
			esc_html__( 'Affected: %s.', 'perdita-core' ),
			esc_html( implode( ', ', self::$failures ) )
		);
		echo ' ';
		esc_html_e( 'The key Perdita saved these secrets with is gone or changed. Check PERDITA_SECRET_KEY in wp-config.php if you use one. Otherwise, re-enter and save each affected secret.', 'perdita-core' );
		echo '</p></div>';
	}

	/**
	 * Whether a stored value is one of our encrypted blobs (vs a blank or a
	 * value that predates encryption).
	 *
	 * @param string $stored Stored value.
	 * @return bool
	 */
	public static function is_encrypted( $stored ) {
		return 0 === strpos( (string) $stored, self::PREFIX );
	}

	/**
	 * The key for every new value: PERDITA_SECRET_KEY when the site defines
	 * one, else the site's own random key.
	 *
	 * @return string 32 raw bytes.
	 */
	private static function key() {
		$key = self::constant_key();
		$key = '' !== $key ? $key : self::saved_key();
		if ( '' !== $key ) {
			return $key;
		}
		// One request at a time creates the key. With two keys, whatever the
		// first request encrypted could never be read again.
		global $wpdb;
		$network = get_main_network_id();
		$lock    = substr( self::KEY_OPTION . $wpdb->base_prefix . DB_NAME, 0, 64 );
		$wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no lock of its own.
		wp_cache_delete( self::KEY_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( $network . ':' . self::KEY_OPTION, 'site-options' );
		wp_cache_delete( $network . ':notoptions', 'site-options' );
		if ( '' === self::saved_key() ) {
			add_network_option( $network, self::KEY_OPTION, bin2hex( random_bytes( 32 ) ) );
		}
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the lock above.
		return self::saved_key();
	}

	/**
	 * Every key a stored value may have been written with, the current one
	 * first.
	 *
	 * @return string[] Each 32 raw bytes.
	 */
	private static function keys() {
		/**
		 * Keys to try on a value the current key can't open, 32 raw bytes
		 * each. After you change PERDITA_SECRET_KEY, return the old one here
		 * and Perdita reads the values it wrote.
		 *
		 * @param string[] $keys Default none.
		 */
		$old  = apply_filters( 'perdita_crypto_old_keys', array() );
		$keys = array_merge( array( self::constant_key(), self::saved_key() ), is_array( $old ) ? array_values( $old ) : array() );
		return array_filter(
			$keys,
			static function ( $key ) {
				return is_string( $key ) && SODIUM_CRYPTO_SECRETBOX_KEYBYTES === strlen( $key );
			}
		);
	}

	/**
	 * PERDITA_SECRET_KEY, or ''.
	 *
	 * @return string 32 raw bytes, or ''.
	 */
	private static function constant_key() {
		if ( ! defined( 'PERDITA_SECRET_KEY' ) || ! PERDITA_SECRET_KEY ) {
			return '';
		}
		try {
			// With or without the = signs at the end, and across lines.
			$raw = sodium_base642bin( rtrim( (string) preg_replace( '/\s+/', '', (string) PERDITA_SECRET_KEY ), '=' ), SODIUM_BASE64_VARIANT_ORIGINAL_NO_PADDING );
		} catch ( Exception $e ) {
			return '';
		}
		return strlen( $raw ) >= 32 ? substr( $raw, 0, 32 ) : '';
	}

	/**
	 * The random key in the options table, or '' before the first secret.
	 *
	 * @return string 32 raw bytes, or ''.
	 */
	private static function saved_key() {
		$hex = get_network_option( get_main_network_id(), self::KEY_OPTION, '' );
		return is_string( $hex ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $hex ) ? (string) hex2bin( $hex ) : '';
	}
}
