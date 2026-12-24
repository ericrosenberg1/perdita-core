<?php
/**
 * Signed admin notices.
 *
 * Admin screens report the result of a save by redirecting with the message
 * in the query string (?perdita_msg=Settings%20saved.). Any link could carry
 * any text there, and it rendered as a green success notice on a real
 * wp-admin screen: a ready-made phishing prop ("Your license expired, sign
 * in again at ..."). Redirects this plugin family makes are now signed on
 * their way out (the wp_redirect filter below), and a screen shows the text
 * only when the signature matches the current user. A crafted link shows
 * nothing.
 *
 * The signature is a WordPress nonce for that exact text, so it also expires.
 *
 * The Perdita theme and Perdita Pro ship the same functions. Whichever file
 * loads first defines them, and that's this one: Core loads before both.
 *
 * @package Perdita
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'perdita_notice_params' ) ) {

	/**
	 * Query parameters that report the result of a save: free text, and the
	 * short codes a screen turns into its own text.
	 *
	 * @return string[]
	 */
	function perdita_notice_params() {
		return array( 'perdita_msg', 'perdita_err', 'perdita_mcp_msg', 'perdita_mcp_err', 'perdita_sc_msg', 'perdita_smtp_err', 'perdita_saved', 'perdita_bad_id', 'perdita_bad_color', 'perdita_psi_ran', 'perdita_sc_status', 'perdita_sales_msg', 'perdita_smtp_msg', 'perdita_backups', 'perdita_wpc' );
	}

	/**
	 * The nonce action for one notice value.
	 *
	 * @param string $param Parameter name.
	 * @param string $value Decoded value.
	 * @return string
	 */
	function perdita_notice_action( $param, $value ) {
		return 'perdita_notice_' . $param . '_' . md5( $value );
	}

	/**
	 * Signature for one notice value: a nonce, bound to the current user.
	 *
	 * @param string $param Parameter name.
	 * @param string $value Decoded value.
	 * @return string
	 */
	function perdita_notice_signature( $param, $value ) {
		return wp_create_nonce( perdita_notice_action( $param, $value ) );
	}

	/**
	 * Filter wp_redirect to add a signature for every notice parameter in a
	 * redirect this request makes. Runs on the already-sanitized location
	 * and signs the value after sanitize_text_field(), the same function
	 * perdita_notice_text() reads it through, so both sides sign one string.
	 *
	 * @param string $location Redirect target.
	 * @return string
	 */
	function perdita_sign_notice_redirect( $location ) {
		if ( ! is_string( $location ) || false === strpos( $location, 'perdita_' ) || ! is_user_logged_in() ) {
			return $location;
		}
		$location = wp_sanitize_redirect( $location );
		$query    = (string) wp_parse_url( $location, PHP_URL_QUERY );
		if ( '' === $query ) {
			return $location;
		}
		parse_str( $query, $args );
		$sigs = array();
		foreach ( perdita_notice_params() as $param ) {
			if ( isset( $args[ $param ] ) && is_string( $args[ $param ] ) ) {
				$sigs[ $param . '_sig' ] = perdita_notice_signature( $param, sanitize_text_field( $args[ $param ] ) );
			}
		}
		return $sigs ? add_query_arg( $sigs, $location ) : $location;
	}
	add_filter( 'wp_redirect', 'perdita_sign_notice_redirect', 99 );

	/**
	 * The notice text in $_GET[ $param ], or '' when it is missing or was not
	 * signed for this user by one of our own redirects.
	 *
	 * @param string $param Parameter name.
	 * @return string Sanitized text, still to be escaped on output.
	 */
	function perdita_notice_text( $param ) {
		if ( ! isset( $_GET[ $param ], $_GET[ $param . '_sig' ] ) || ! is_string( $_GET[ $param ] ) || ! is_string( $_GET[ $param . '_sig' ] ) ) {
			return '';
		}
		$value = sanitize_text_field( wp_unslash( $_GET[ $param ] ) );
		$sig   = sanitize_text_field( wp_unslash( $_GET[ $param . '_sig' ] ) );
		return wp_verify_nonce( $sig, perdita_notice_action( $param, $value ) ) ? $value : '';
	}
}
