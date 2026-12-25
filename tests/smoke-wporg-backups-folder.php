<?php
/**
 * Backups: where Perdita writes them, the web check in front of every backup,
 * and what the files archive leaves out.
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope, so $ok() and the counters are the ones
 * defined there. The web server's three answers are faked through
 * pre_http_request. Every option and file goes back at the end.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- test fixtures.

echo "\n--- backups folder (tests/smoke-wporg-backups-folder.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';
require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups-admin.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$__bf_settings_was = get_option( Perdita_Backups::OPTION, '__absent__' );
$__bf_check_was    = get_option( Perdita_Backups::FOLDER_CHECK_OPTION, '__absent__' );
$__bf_user_was     = get_current_user_id();
$__bf_up           = wp_upload_dir( null, false );
$__bf_default      = trailingslashit( wp_normalize_path( $__bf_up['basedir'] ) ) . 'perdita-core/backups/';
$__bf_wipe         = static function ( $dir ) use ( &$__bf_wipe ) {
	foreach ( (array) @scandir( $dir ) as $name ) {
		if ( '.' === $name || '..' === $name || false === $name ) {
			continue;
		}
		is_dir( $dir . $name ) ? $__bf_wipe( $dir . $name . '/' ) : unlink( $dir . $name );
	}
	@rmdir( $dir );
};

$ok( Perdita_Backups::dir() === $__bf_default && Perdita_Core::data_dir( 'backups' ) === $__bf_default, 'backups folder: the default is uploads/perdita-core/backups/' );

/* ---------- the filter ---------- */

$__bf_want   = '';
$__bf_filter = static function ( $dir ) use ( &$__bf_want ) {
	return '' === $__bf_want ? $dir : $__bf_want;
};
add_filter( 'perdita_backups_dir', $__bf_filter );

$__bf_refused = array();
foreach ( array( 'relative/path', ABSPATH, WP_CONTENT_DIR, $__bf_up['basedir'], dirname( ABSPATH ), ABSPATH . '../elsewhere' ) as $__bf_want ) {
	if ( Perdita_Backups::dir() !== $__bf_default ) {
		$__bf_refused[] = $__bf_want;
	}
}
$ok( array() === $__bf_refused, 'backups folder: a relative path, "..", and a parent of WordPress or uploads fall back to the default' . ( $__bf_refused ? ' (' . implode( ', ', $__bf_refused ) . ')' : '' ) );

/* ---------- the web check ---------- */

$__bf_mode     = 'blocked';
$__bf_requests = array();
$__bf_http     = static function ( $pre, $args, $url ) use ( &$__bf_mode, &$__bf_requests ) {
	if ( false === strpos( $url, '/perdita-check-' ) ) {
		return $pre;
	}
	$__bf_requests[] = array( $url, $args );
	$answer          = static function ( $code, $body ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	$file = Perdita_Backups::dir() . basename( $url );
	switch ( $__bf_mode ) {
		case 'readable':
			return $answer( 200, (string) file_get_contents( $file ) );
		case 'readable-zip':
			return '.zip' === substr( $url, -4 ) ? $answer( 200, (string) file_get_contents( $file ) ) : $answer( 403, 'no' );
		case 'unknown':
			return new WP_Error( 'http_request_failed', 'timed out' );
		case 'redirect':
			return $answer( 301, '' );
		case 'server-error':
			return $answer( 503, '' );
		case 'other-page':
			return $answer( 200, '<html>hello</html>' );
		default:
			return $answer( 403, 'Forbidden' );
	}
};
add_filter( 'pre_http_request', $__bf_http, 10, 3 );

// Outside every served folder: no request at all.
$__bf_outside = trailingslashit( wp_normalize_path( realpath( get_temp_dir() ) ) ) . 'perdita-bf-' . wp_generate_password( 8, false ) . '/';
$__bf_want    = $__bf_outside;
$__bf_mode    = 'readable';
$ok( Perdita_Backups::dir() === $__bf_outside && 'blocked' === Perdita_Backups::check_folder() && array() === $__bf_requests && '' === Perdita_Backups::nginx_rule(), 'backups folder: a folder outside the web root is blocked with no request' );
$__bf_wipe( $__bf_outside );

// A scratch folder under uploads, so it has a web address.
$__bf_scratch = trailingslashit( wp_normalize_path( $__bf_up['basedir'] ) ) . 'perdita-bf-' . wp_generate_password( 8, false ) . '/';
$__bf_want    = $__bf_scratch;

$__bf_results = array();
foreach ( array( 'readable', 'readable-zip', 'blocked', 'unknown', 'redirect', 'server-error', 'other-page' ) as $__bf_mode ) {
	$__bf_results[ $__bf_mode ] = Perdita_Backups::check_folder();
}
$ok(
	array(
		'readable'     => 'readable',
		'readable-zip' => 'readable',
		'blocked'      => 'blocked',
		'unknown'      => 'unknown',
		'redirect'     => 'unknown',
		'server-error' => 'unknown',
		'other-page'   => 'unknown',
	) === $__bf_results,
	'backups folder: the file sent back is readable, a 403 is blocked, and anything else is unknown (' . wp_json_encode( $__bf_results ) . ')'
);
$__bf_first = $__bf_requests[0];
$ok( 0 === $__bf_first[1]['redirection'] && $__bf_first[1]['timeout'] <= 5 && 0 === strpos( $__bf_first[0], trailingslashit( $__bf_up['baseurl'] ) . basename( $__bf_scratch ) . '/perdita-check-' ), 'backups folder: the check asks the public address, follows no redirect, and has a short timeout' );
$ok( array() === glob( $__bf_scratch . 'perdita-check-*' ), 'backups folder: every probe file is deleted' );
global $wpdb;
$__bf_autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Perdita_Backups::FOLDER_CHECK_OPTION ) ); // phpcs:ignore WordPress.DB
$__bf_saved    = get_option( Perdita_Backups::FOLDER_CHECK_OPTION );
$ok( in_array( $__bf_autoload, array( 'no', 'off', 'auto-off' ), true ) && $__bf_saved['time'] > 0 && $__bf_scratch === $__bf_saved['dir'], 'backups folder: the answer is saved with a time, autoload off' );

/* ---------- the gate ---------- */

$__bf_module = ( new ReflectionClass( 'Perdita_Backups' ) )->newInstanceWithoutConstructor();
$__bf_files  = static function () use ( $__bf_scratch ) {
	return (array) glob( $__bf_scratch . 'perdita-*.{sql,zip,json}', GLOB_BRACE );
};
update_option( Perdita_Backups::OPTION, Perdita_Backups::defaults() );

$__bf_mode = 'readable';
$__bf_made = $__bf_module->create( 'database' );
$ok( is_wp_error( $__bf_made ) && 'perdita_backups_public' === $__bf_made->get_error_code() && array() === $__bf_files(), 'backups folder: a readable folder gets no backup' );
$__bf_module->run_scheduled();
$ok( array() === $__bf_files(), 'backups folder: the scheduled run writes nothing either' );
file_put_contents( $__bf_scratch . 'perdita-old.sql', "-- none\n" );
$__bf_restore = $__bf_module->restore_set( 'perdita-old' );
$ok( is_wp_error( $__bf_restore ) && 'perdita_backups_restore_snapshot' === $__bf_restore->get_error_code(), 'backups folder: a restore stops when it can\'t write its snapshot' );
unlink( $__bf_scratch . 'perdita-old.sql' );

update_option( Perdita_Backups::OPTION, array_merge( Perdita_Backups::defaults(), array( 'allow_public' => true ) ) );
$__bf_made = $__bf_module->create( 'database' );
$ok( is_string( $__bf_made ) && 1 === preg_match( '/^perdita-\d{8}-\d{6}-[0-9a-f]{32}$/', $__bf_made ) && is_file( $__bf_scratch . $__bf_made . '.sql' ), 'backups folder: the owner\'s setting allows it, and the file name has a 32-character random token' );
$__bf_sql = is_string( $__bf_made ) ? (string) file_get_contents( $__bf_scratch . $__bf_made . '.sql' ) : '';
$ok( 0 === strpos( $__bf_sql, Perdita_Backups::DUMP_FORMAT_LINE . "\n" ) && "SET FOREIGN_KEY_CHECKS=1;\n" === substr( $__bf_sql, -26 ) && false !== strpos( $__bf_sql, 'INSERT INTO `' . $wpdb->options . '`' ), 'backups folder: the dump is whole, from the format line to the last statement' );
$__bf_sets = Perdita_Backups::list_sets();
$ok( 1 === count( $__bf_sets ) && $__bf_sets[0]['created'] > 0 && array( 'database' ) === $__bf_sets[0]['contents'], 'backups folder: the manifest reads back' );

update_option( Perdita_Backups::OPTION, Perdita_Backups::defaults() );
$__bf_mode     = 'blocked';
$__bf_requests = array();
$ok( null === Perdita_Backups::write_refusal() && 2 === count( $__bf_requests ), 'backups folder: a saved "readable" answer gets a new check' );
$__bf_requests = array();
$ok( null === Perdita_Backups::write_refusal() && array() === $__bf_requests, 'backups folder: a "blocked" answer counts for a day' );
$__bf_saved         = get_option( Perdita_Backups::FOLDER_CHECK_OPTION );
$__bf_saved['time'] = time() - DAY_IN_SECONDS - 5;
update_option( Perdita_Backups::FOLDER_CHECK_OPTION, $__bf_saved );
$__bf_mode = 'readable';
$ok( is_wp_error( Perdita_Backups::write_refusal() ) && count( $__bf_requests ) > 0, 'backups folder: an older answer gets a new check' );
$__bf_mode = 'unknown';
$ok( null === Perdita_Backups::write_refusal(), 'backups folder: an unknown answer allows the backup' );

/* ---------- settings ---------- */

update_option( Perdita_Backups::OPTION, array_merge( Perdita_Backups::defaults(), array( 'allow_public' => true ) ) );
$ok( true === Perdita_Backups::sanitize( array( 'schedule' => 'daily' ) )['allow_public'] && false === Perdita_Backups::sanitize( array( 'allow_public' => '0' ) )['allow_public'] && true === Perdita_Backups::sanitize( array( 'allow_public' => '1' ) )['allow_public'], 'backups folder: allow_public follows the box, and input without the key keeps it' );
update_option( Perdita_Backups::OPTION, Perdita_Backups::defaults() );

/* ---------- the screen ---------- */

wp_set_current_user( 1 );
$__bf_admin  = new Perdita_Backups_Admin( $__bf_module );
$__bf_screen = static function ( $mode ) use ( &$__bf_mode, $__bf_admin ) {
	$__bf_mode = $mode;
	Perdita_Backups::check_folder();
	ob_start();
	$__bf_admin->render();
	return (string) ob_get_clean();
};
$__bf_html = $__bf_screen( 'readable' );
$ok( false !== strpos( $__bf_html, 'notice-error' ) && false !== strpos( $__bf_html, 'location ^~ ' . wp_parse_url( $__bf_up['baseurl'], PHP_URL_PATH ) . '/' . basename( $__bf_scratch ) . '/ {' ) && false !== strpos( $__bf_html, 'value="perdita_backups_check"' ) && false !== strpos( $__bf_html, 'anyone who guesses a file name can download them' ), 'backups folder: the screen warns, shows the nginx rule, Check again, and the setting' );
$__bf_html = $__bf_screen( 'unknown' );
$ok( false !== strpos( $__bf_html, 'notice-warning' ) && false !== strpos( $__bf_html, 'location ^~ ' ) && false === strpos( $__bf_html, 'allow_public' ), 'backups folder: an unknown answer shows a notice with the rule and no public setting' );
$__bf_html = $__bf_screen( 'blocked' );
$ok( false === strpos( $__bf_html, 'location ^~ ' ) && false !== strpos( $__bf_html, 'value="perdita_backups_check"' ), 'backups folder: a blocked folder needs no rule and keeps Check again' );

$__bf_die = static function () {
	return static function () {
		throw new RuntimeException( 'die' );
	};
};
add_filter( 'wp_die_handler', $__bf_die, 99999 );
$__bf_dies     = static function () use ( $__bf_module ) {
	try {
		ob_start();
		$__bf_module->handle_check_folder();
		ob_end_clean();
	} catch ( RuntimeException $e ) {
		ob_end_clean();
		return 'die' === $e->getMessage();
	}
	return false;
};
$__bf_requests = array();
$_REQUEST      = array( '_wpnonce' => 'bad' );
$__bf_bad      = $__bf_dies();
wp_set_current_user( 0 );
$_REQUEST  = array( '_wpnonce' => wp_create_nonce( 'perdita_backups_check' ) );
$__bf_anon = $__bf_dies();
$ok( $__bf_bad && $__bf_anon && array() === $__bf_requests, 'backups folder: Check again needs the nonce and manage_options' );
remove_filter( 'wp_die_handler', $__bf_die, 99999 );
$_REQUEST = array();

remove_filter( 'pre_http_request', $__bf_http, 10 );
$__bf_wipe( $__bf_scratch );

/* ---------- what the files archive leaves out ---------- */

$__bf_want = '';
$__bf_skip = new ReflectionMethod( 'Perdita_Backups', 'is_excluded_path' );
if ( PHP_VERSION_ID < 80100 ) {
	$__bf_skip->setAccessible( true );
}
$__bf_tree = trailingslashit( get_temp_dir() ) . 'perdita-bf-tree-' . wp_generate_password( 8, false ) . '/';
foreach ( array( 'uploads/perdita-core/backups', 'uploads/perdita-core/cache', 'uploads/perdita-backups', 'uploads/perdita-cache', 'uploads/sites/2/perdita-core/backups', 'own', 'uploads/2026', 'themes/x/backups' ) as $__bf_rel ) {
	wp_mkdir_p( $__bf_tree . $__bf_rel );
}
$__bf_out = array();
foreach ( array( 'uploads/perdita-core/backups', 'uploads/perdita-core/cache', 'uploads/perdita-backups', 'uploads/perdita-cache', 'uploads/sites/2/perdita-core/backups', 'own', 'uploads/2026', 'themes/x/backups', 'uploads/perdita-core' ) as $__bf_rel ) {
	$__bf_out[ $__bf_rel ] = $__bf_skip->invoke( $__bf_module, new SplFileInfo( $__bf_tree . $__bf_rel ), realpath( $__bf_tree . 'own' ) );
}
$ok( array( true, true, true, true, true, true, false, false, false ) === array_values( $__bf_out ), 'backups folder: the archive skips its own folder, the cache, and the old names, and keeps the rest (' . wp_json_encode( $__bf_out ) . ')' );
$__bf_wipe( $__bf_tree );

remove_filter( 'perdita_backups_dir', $__bf_filter );
wp_set_current_user( $__bf_user_was );
foreach ( array( Perdita_Backups::OPTION => $__bf_settings_was, Perdita_Backups::FOLDER_CHECK_OPTION => $__bf_check_was ) as $__bf_name => $__bf_value ) {
	if ( '__absent__' === $__bf_value ) {
		delete_option( $__bf_name );
	} else {
		update_option( $__bf_name, $__bf_value );
	}
}
