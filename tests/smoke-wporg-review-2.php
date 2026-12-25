<?php
/**
 * Checks for the second wordpress.org review round (2026-12-15).
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope, so $ok() and the counters are the ones
 * defined there.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

/* Request URI helpers --------------------------------------------------- */
$__r2_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- saved and put back below.
$_SERVER['REQUEST_URI'] = '/hello-world/?page=2';
$ok( '/hello-world/?page=2' === Perdita_Core::request_uri() && '/hello-world/?page=2' === Perdita_Core::request_uri_exact(), 'review 2: a plain request URI comes back unchanged from both helpers' );
$_SERVER['REQUEST_URI'] = '/hello"world/';
$ok( '' === Perdita_Core::request_uri_exact() && false === strpos( Perdita_Core::request_uri(), '"' ), 'review 2: a URI the sanitizer would change is refused whole for the cache key and cleaned for parsing' );
unset( $_SERVER['REQUEST_URI'] );
$ok( '' === Perdita_Core::request_uri() && '' === Perdita_Core::request_uri_exact(), 'review 2: no request URI reads as an empty string' );
if ( null === $__r2_uri ) {
	unset( $_SERVER['REQUEST_URI'] );
} else {
	$_SERVER['REQUEST_URI'] = $__r2_uri;
}
$ok( '' !== Perdita_Core::site_root() && '/' === substr( Perdita_Core::site_root(), -1 ), 'review 2: site_root() names a folder with a trailing slash' );

/* Firewall log fields --------------------------------------------------- */
$ok( 'scriptalert(1)/script' === Perdita_Core_Firewall::log_text( "<script>alert(1)</script>\x00", 120 ), 'review 2: a firewall log field loses angle brackets and control characters' );
$__r2_had_log = Perdita_Core_Firewall::DB_VERSION === get_option( Perdita_Core_Firewall::DB_OPTION );
$__r2_ref     = Perdita_Core_Firewall::log(
	array( 'action' => 'block', 'rule' => 'xss-001', 'category' => 'xss', 'field' => "json:user.name<img src=x>\n", 'match' => 'x', 'ip' => '203.0.113.9' ),
	array( 'method' => 'POST', 'uri' => '/', 'ua' => 'ua' )
);
$__r2_entry   = Perdita_Core_Firewall::recent( 1 );
$ok( 'json:user.nameimgsrcx' === ( $__r2_entry[0]['field'] ?? '' ), 'review 2: a firewall log field name keeps only safe characters' );
if ( $__r2_had_log ) {
	$GLOBALS['wpdb']->delete( Perdita_Core_Firewall::table(), array( 'ref' => $__r2_ref ) );
} else {
	Perdita_Core_Firewall::uninstall();
}
$ok( 5 === strlen( Perdita_Core_Firewall::log_text( 'abcdefgh', 5 ) ), 'review 2: a firewall log field is cut to its cap' );

/* The CDN rewrite in the directory build ------------------------------- */
Perdita_Caching::load( 'cdn' );
Perdita_Core::force_directory_build( true );
$__r2_dir_exts = Perdita_Caching_CDN::extensions();
Perdita_Core::force_directory_build( false );
$__r2_self_exts = Perdita_Caching_CDN::extensions();
Perdita_Core::force_directory_build( null );
$ok( ! array_intersect( $__r2_dir_exts, array( 'css', 'js', 'mjs', 'svg' ) ) && in_array( 'webp', $__r2_dir_exts, true ), 'review 2: the directory build moves images to the CDN and no script, stylesheet, or SVG' );
$ok( in_array( 'js', $__r2_self_exts, true ), 'review 2: the self-hosted build keeps scripts on the CDN' );
$__r2_cdn = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching-cdn.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
$ok( false === strpos( $__r2_cdn, 'ob_start' ) && false !== strpos( $__r2_cdn, "'wp_template_enhancement_output_buffer'" ), 'review 2: the CDN rewrite is a template enhancement filter, with no buffer of its own' );

/* Backups put the time limit back -------------------------------------- */
$__r2_bk = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
$ok( 2 === substr_count( $__r2_bk, 'set_time_limit(' ) && false !== strpos( $__r2_bk, 'set_time_limit( $limit );' ), 'review 2: backups lift the time limit in one helper and put it back' );
$__r2_wt = new ReflectionMethod( 'Perdita_Backups', 'without_time_limit' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r2_wt->setAccessible( true );
}
$__r2_limit = (int) ini_get( 'max_execution_time' );
$__r2_seen  = $__r2_wt->invoke(
	null,
	static function () {
		return (int) ini_get( 'max_execution_time' );
	}
);
$ok( 0 === $__r2_seen && (int) ini_get( 'max_execution_time' ) === $__r2_limit, 'review 2: the job runs with no limit and the old limit comes back after' );

/* OAuth login return URL ----------------------------------------------- */
$__r2_oauth = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp-oauth.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
$ok( false === strpos( $__r2_oauth, 'urlencode_deep( wp_unslash( $_GET ) )' ) && false !== strpos( $__r2_oauth, "'code_challenge_method' => \$code_challenge_method," ), 'review 2: the OAuth login return URL carries only the checked fields' );

/* Lost password redirect ----------------------------------------------- */
$__r2_sec = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
$ok( false !== strpos( $__r2_sec, "esc_url_raw( wp_unslash( \$_REQUEST['redirect_to'] ) )" ), 'review 2: redirect_to is sanitized before lostpassword_redirect sees it' );
