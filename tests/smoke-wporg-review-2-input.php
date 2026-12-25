<?php
/**
 * Request input checks for the second wordpress.org review round
 * (2026-12-15): sanitized reads that keep their behavior, the query arg
 * refusal in the page cache, and the drop-in capability gate.
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php, so $ok() and the counters are the ones defined there.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification -- the checks below set and restore request globals on purpose.
$r2i_saved = array(
	'get'    => $_GET,
	'cookie' => $_COOKIE,
	'server' => $_SERVER,
	'user'   => get_current_user_id(),
);
$r2i_m     = static function ( $method ) {
	$m = new ReflectionMethod( 'Perdita_Caching', $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m;
};
$r2i_cache = ( new ReflectionClass( 'Perdita_Caching' ) )->newInstanceWithoutConstructor();

/* Drop-in sync on admin_init needs the capability ----------------------- */
$r2i_reads = 0;
$r2i_count = static function ( $pre ) use ( &$r2i_reads ) {
	++$r2i_reads;
	return $pre;
};
$r2i_src   = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
$ok( false !== strpos( $r2i_src, "add_action( 'admin_init', array( __CLASS__, 'sync_dropin_for_admin' ) );" ) && false === strpos( $r2i_src, "add_action( 'admin_init', array( __CLASS__, 'sync_dropin' ) );" ), 'review 2 input: admin_init reaches sync_dropin() only through the capability gate' );
$r2i_state = Perdita_Caching::dropin_state();
$r2i_flag  = Perdita_Caching::cache_dir() . 'early-serve.on';
if ( in_array( $r2i_state, array( 'ours', 'stale' ), true ) || is_file( $r2i_flag ) ) {
	// sync_dropin() would change this site's drop-in, so the call checks wait for a clean rig.
	$ok( true, 'review 2 input: drop-in gate call checks skipped, this site runs Perdita\'s drop-in' );
} else {
	add_filter( 'pre_option_' . Perdita_Caching::OPTION, $r2i_count );
	wp_set_current_user( 0 );
	Perdita_Caching::sync_dropin_for_admin();
	$ok( 0 === $r2i_reads, 'review 2 input: a visitor with no login never runs sync_dropin() from admin_init' );
	$r2i_sub = wp_insert_user(
		array(
			'user_login' => 'r2i_sub_' . wp_generate_password( 6, false, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'role'       => 'subscriber',
		)
	);
	if ( ! is_wp_error( $r2i_sub ) ) {
		wp_set_current_user( $r2i_sub );
		Perdita_Caching::sync_dropin_for_admin();
		$ok( 0 === $r2i_reads, 'review 2 input: a subscriber\'s admin page never runs sync_dropin()' );
	}
	$r2i_admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	if ( $r2i_admins ) {
		wp_set_current_user( (int) $r2i_admins[0] );
		Perdita_Caching::sync_dropin_for_admin();
		$ok( $r2i_reads > 0 && $r2i_state === Perdita_Caching::dropin_state(), 'review 2 input: an administrator\'s admin page still runs sync_dropin()' );
	}
	remove_filter( 'pre_option_' . Perdita_Caching::OPTION, $r2i_count );
	if ( ! is_wp_error( $r2i_sub ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $r2i_sub );
	}
}

/* Query args are validated, never rewritten, before the cache keys on them */
$r2i_lang = static function ( $args ) {
	$args[] = 'lang';
	return $args;
};
add_filter( 'perdita_cache_query_whitelist', $r2i_lang );
$r2i_dis = static function ( array $get ) use ( $r2i_m, $r2i_cache ) {
	$_GET = $get;
	return $r2i_m( 'has_disallowed_query' )->invoke( $r2i_cache );
};
$ok( false === $r2i_dis( array( 'lang' => 'en' ) ) && false === $r2i_dis( array( 'paged' => '2' ) ), 'review 2 input: plain whitelisted args still cache' );
$ok( true === $r2i_dis( array( 'lang' => 'en%41' ) ), 'review 2 input: a value a sanitizer would shorten to another URL\'s value is refused, not keyed as lang=en' );
$ok( true === $r2i_dis( array( 'lang' => 'en<b>' ) ) && true === $r2i_dis( array( 'paged' => "2\n" ) ), 'review 2 input: a value with a tag or a trailing newline is refused' );
$ok( true === $r2i_dis( array( 'la%6Eg' => 'en' ) ), 'review 2 input: an arg name outside letters, digits, "_" and "-" is refused' );
$ok( false === $r2i_dis( array( 'utm_source' => 'news <letter> %41' ) ), 'review 2 input: a tracking arg is still dropped whatever its value holds' );
$_GET = array( 'lang' => 'en%41' );
$ok( '' === $r2i_m( 'whitelisted_query' )->invoke( $r2i_cache ), 'review 2 input: a refused value never reaches the cache key' );
remove_filter( 'perdita_cache_query_whitelist', $r2i_lang );
$_GET = $r2i_saved['get'];

/* Cookie names: one sanitizing would change refuses the page ------------- */
$r2i_cookie = static function ( array $cookies ) use ( $r2i_m, $r2i_cache ) {
	$_COOKIE = $cookies;
	return $r2i_m( 'has_no_cache_cookie' )->invoke( $r2i_cache, false );
};
$ok( false === $r2i_cookie( array( 'perdita_consent' => 'yes' ) ), 'review 2 input: an ordinary cookie still caches' );
$ok( true === $r2i_cookie( array( 'wordpress_logged_in_abc' => 'x' ) ), 'review 2 input: a login cookie still refuses the page' );
$ok( true === $r2i_cookie( array( "wordpress_logged_in_\xff" => 'x' ) ), 'review 2 input: a login cookie name with an invalid UTF-8 byte refuses the page instead of reading as empty' );
$_COOKIE = $r2i_saved['cookie'];

/* Phone test reads only the two headers, sanitized ---------------------- */
unset( $_SERVER['HTTP_SEC_CH_UA_MOBILE'] );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148';
$ok( true === $r2i_m( 'request_is_mobile' )->invoke( null ), 'review 2 input: a phone user agent still reads as a phone' );
$_SERVER['HTTP_SEC_CH_UA_MOBILE'] = '?0';
$ok( false === $r2i_m( 'request_is_mobile' )->invoke( null ), 'review 2 input: the Sec-CH-UA-Mobile hint still wins over the user agent' );
$_SERVER = $r2i_saved['server'];

/* CF-Connecting-IP: sanitized, and a stripped tag never makes an address -- */
$_SERVER['REMOTE_ADDR']           = '173.245.48.5';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.77';
$ok( '198.51.100.77' === Perdita_Client_IP::from_cloudflare(), 'review 2 input: a Cloudflare edge still reports the visitor address' );
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.77<x>';
$ok( '' === Perdita_Client_IP::from_cloudflare(), 'review 2 input: an address with a tag after it stays invalid, as the firewall reads it' );
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.77%41';
$ok( '' === Perdita_Client_IP::from_cloudflare(), 'review 2 input: an address with a %XX octet after it stays invalid' );
$_SERVER = $r2i_saved['server'];

/* Signed notices: both sides sign the sanitized text -------------------- */
$r2i_admins = isset( $r2i_admins ) ? $r2i_admins : get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
if ( $r2i_admins ) {
	wp_set_current_user( (int) $r2i_admins[0] );
	$r2i_loc = perdita_core_sign_notice_redirect( admin_url( 'admin.php?page=perdita&perdita_msg=' . rawurlencode( 'Settings saved.' ) ) );
	parse_str( (string) wp_parse_url( $r2i_loc, PHP_URL_QUERY ), $r2i_args );
	$_GET = wp_slash( $r2i_args );
	$ok( 'Settings saved.' === perdita_core_notice_text( 'perdita_msg' ), 'review 2 input: a signed notice still shows its text' );
	$_GET['perdita_msg'] = wp_slash( 'Your license expired' );
	$ok( '' === perdita_core_notice_text( 'perdita_msg' ), 'review 2 input: changed notice text fails the signature' );
	$r2i_loc = perdita_core_sign_notice_redirect( admin_url( 'admin.php?page=perdita&perdita_msg=' . rawurlencode( 'Saved <b>now</b>' ) ) );
	parse_str( (string) wp_parse_url( $r2i_loc, PHP_URL_QUERY ), $r2i_args );
	$_GET = wp_slash( $r2i_args );
	$ok( 'Saved now' === perdita_core_notice_text( 'perdita_msg' ), 'review 2 input: notice text a sanitizer changes still verifies, since both sides sign the sanitized text' );
	$_GET = $r2i_saved['get'];
}

/* SEO: templates keep %category%, a pasted meta tag keeps its token ------- */
if ( ! class_exists( 'Perdita_SEO_Admin', false ) ) {
	require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-admin.php';
}
$ok( '%category% %sep% %sitename%' === Perdita_SEO_Store::sanitize_template( wp_strip_all_tags( '%category% <b>%sep%</b> %sitename%' ) ), 'review 2 input: a title template keeps %category% through the read' );
$ok( 'abc_DEF-123=' === Perdita_SEO_Store::sanitize_verification( wp_kses( '<meta name="google-site-verification" content="abc_DEF-123=" />', Perdita_SEO_Admin::VERIFY_TAG ) ), 'review 2 input: a pasted verification meta tag still gives its token' );
$ok( 'tok123' === Perdita_SEO_Store::sanitize_verification( wp_kses( 'tok123<script>x</script>', Perdita_SEO_Admin::VERIFY_TAG ) ), 'review 2 input: a verification box drops any tag but the meta tag' );

/* MCP OAuth state: validated as it's read -------------------------------- */
$ok( 'xyz%20abc' === filter_var( 'xyz%20abc', FILTER_VALIDATE_REGEXP, Perdita_MCP_OAuth::STATE_FILTER ), 'review 2 input: an OAuth state with %XX goes back untouched' );
$ok( '' === filter_var( "xyz\n", FILTER_VALIDATE_REGEXP, Perdita_MCP_OAuth::STATE_FILTER ) && '' === filter_var( str_repeat( 'a', 1025 ), FILTER_VALIDATE_REGEXP, Perdita_MCP_OAuth::STATE_FILTER ), 'review 2 input: an OAuth state with a newline or over 1 KB reads as empty' );

$_GET    = $r2i_saved['get'];
$_COOKIE = $r2i_saved['cookie'];
$_SERVER = $r2i_saved['server'];
wp_set_current_user( $r2i_saved['user'] );
// phpcs:enable
