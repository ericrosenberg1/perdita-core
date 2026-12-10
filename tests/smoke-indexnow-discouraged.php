<?php
/**
 * Perdita Core smoke tests: IndexNow sends nothing while the site
 * discourages search engines, on every path.
 *
 * The automatic path checked blog_public before it queued a post, but
 * Perdita_IndexNow::submit(), which the manual Submit form and
 * `wp perdita indexnow submit` call, sent anyway, while the IndexNow screen
 * told the owner Perdita submits nothing. Now submit() sends nothing, and
 * the form and the command name the Reading setting instead of the "no
 * valid URLs" message.
 *
 * Loaded by tests/smoke.php. blog_public changes only through a
 * pre_option filter, a pre_http_request stub answers every engine call, and
 * the IndexNow option goes back at the end. The WP-CLI command runs in a
 * child process with a stand-in WP_CLI class.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- IndexNow with search engines discouraged (tests/smoke-indexnow-discouraged.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/indexnow/class-perdita-indexnow.php';
require_once PERDITA_CORE_DIR . 'inc/modules/indexnow/class-perdita-indexnow-admin.php';

$ind_opt_was = get_option( Perdita_IndexNow::OPTION, null );
$ind_req_was = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- saved to restore.
$ind_pst_was = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- saved to restore.
$ind_usr_was = get_current_user_id();
$ind_public  = '0';
$ind_pub_f   = function () use ( &$ind_public ) {
	return $ind_public;
};
$ind_calls   = array();
$ind_http    = function ( $pre, $args, $url ) use ( &$ind_calls ) {
	if ( false === strpos( (string) $url, '/indexnow' ) ) {
		return $pre;
	}
	$ind_calls[] = $url;
	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
$ind_stop    = function ( $location ) {
	throw new RuntimeException( 'perdita-smoke-redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught below, never printed.
};
add_filter( 'pre_option_blog_public', $ind_pub_f );
add_filter( 'pre_http_request', $ind_http, 10, 3 );
add_filter( 'wp_redirect', $ind_stop, 1 );
wp_set_current_user( 1 );

$ind_url   = home_url( '/perdita-smoke-indexnow-discouraged/' );
$ind_admin = ( new ReflectionClass( 'Perdita_IndexNow_Admin' ) )->newInstanceWithoutConstructor();
$ind_form  = function () use ( $ind_admin, $ind_url ) {
	$_POST                = array( 'urls' => $ind_url );
	$_REQUEST             = $_POST;
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'perdita_indexnow_submit' );
	try {
		$ind_admin->submit();
	} catch ( RuntimeException $e ) {
		parse_str( (string) wp_parse_url( substr( $e->getMessage(), strlen( 'perdita-smoke-redirect:' ) ), PHP_URL_QUERY ), $q );
		return isset( $q['perdita_msg'] ) ? (string) $q['perdita_msg'] : '';
	}
	return '(no redirect)';
};

// Discouraged: nothing goes out, whoever asks.
$ok( Perdita_IndexNow::search_engines_discouraged(), 'indexnow discouraged: (setup) blog_public 0 reads as discouraged' );
$ind_calls = array();
$ok( array() === Perdita_IndexNow::submit( array( $ind_url ) ) && array() === $ind_calls, 'indexnow discouraged: submit() sends no HTTP request and returns an empty array' );
$ind_calls = array();
$ind_msg   = $ind_form();
$ok( Perdita_IndexNow::discouraged_message() === $ind_msg && array() === $ind_calls, 'indexnow discouraged: the Submit form sends nothing and names the Reading setting (' . $ind_msg . ')' );
$ok( false === strpos( $ind_msg, 'no valid URLs' ), 'indexnow discouraged: the Submit form never blames the URLs' );

// Public again: the same calls send.
$ind_public = '1';
$ind_calls  = array();
$ind_rows   = Perdita_IndexNow::submit( array( $ind_url ) );
$ok( 1 <= count( $ind_calls ) && ! empty( $ind_rows ) && 200 === (int) $ind_rows[0]['status'], 'indexnow discouraged: with search engines allowed, submit() still sends' );
$ind_calls = array();
$ind_msg   = $ind_form();
$ok( 0 === strpos( $ind_msg, 'Submitted 1 URL(s).' ) && 1 <= count( $ind_calls ), 'indexnow discouraged: with search engines allowed, the Submit form still sends (' . $ind_msg . ')' );

// The WP-CLI command, in a child process.
$ind_php = defined( 'PHP_BINARY' ) && is_executable( PHP_BINARY ) && 'cli' === PHP_SAPI ? PHP_BINARY : '';
if ( '' !== $ind_php ) {
	$ind_script = trailingslashit( get_temp_dir() ) . 'perdita-ind-' . wp_generate_password( 8, false ) . '.php';
	file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$ind_script,
		implode(
			"\n",
			array(
				'<?php',
				'error_reporting( E_ALL & ~E_DEPRECATED );',
				'define( "WP_USE_THEMES", false );',
				'require ' . var_export( ABSPATH . 'wp-load.php', true ) . ';', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				'class WP_CLI {',
				'	public static $out = array();',
				'	public static function success( $m ) { self::$out[] = "success: " . $m; }',
				'	public static function log( $m ) { self::$out[] = "log: " . $m; }',
				'	public static function error( $m ) { self::$out[] = "error: " . $m; throw new Exception( $m ); }',
				'}',
				'$calls = 0;',
				'add_filter( "pre_http_request", function ( $pre, $args, $url ) use ( &$calls ) { if ( false === strpos( (string) $url, "/indexnow" ) ) { return $pre; } ++$calls; return array( "headers" => array(), "body" => "", "response" => array( "code" => 200, "message" => "OK" ), "cookies" => array(), "filename" => null ); }, 10, 3 );',
				'$opt = get_option( "perdita_indexnow", null );',
				'register_shutdown_function( function () use ( $opt ) { if ( null === $opt ) { delete_option( "perdita_indexnow" ); } else { update_option( "perdita_indexnow", $opt ); } } );',
				'require_once PERDITA_CORE_DIR . "inc/modules/indexnow/class-perdita-indexnow.php";',
				'require_once PERDITA_CORE_DIR . "inc/modules/indexnow/class-perdita-indexnow-cli.php";',
				'$r = array();',
				'foreach ( array( "0", "1" ) as $pub ) {',
				'	$f = function () use ( $pub ) { return $pub; };',
				'	add_filter( "pre_option_blog_public", $f );',
				'	WP_CLI::$out = array(); $calls = 0;',
				'	try { ( new Perdita_IndexNow_CLI() )->submit( array( home_url( "/perdita-smoke-indexnow-cli/" ) ), array() ); } catch ( Exception $e ) {}',
				'	$r[ $pub ] = array( "out" => WP_CLI::$out, "calls" => $calls );',
				'	remove_filter( "pre_option_blog_public", $f );',
				'}',
				'echo "IND_JSON:" . wp_json_encode( $r ) . "\n";',
			)
		)
	);
	$ind_out = (string) shell_exec( escapeshellarg( $ind_php ) . ' ' . escapeshellarg( $ind_script ) . ' 2>&1' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.shell_exec_shell_exec -- the WP-CLI command needs a WP_CLI class this process must not get.
	unlink( $ind_script ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	$ind_r = preg_match( '/^IND_JSON:(.*)$/m', $ind_out, $ind_m ) ? json_decode( $ind_m[1], true ) : null;
	$ok( is_array( $ind_r ) && array( 'error: ' . Perdita_IndexNow::discouraged_message() ) === $ind_r['0']['out'] && 0 === $ind_r['0']['calls'], 'indexnow discouraged: wp perdita indexnow submit sends nothing and names the Reading setting' . ( is_array( $ind_r ) ? '' : ' (' . substr( $ind_out, -300 ) . ')' ) );
	$ok( is_array( $ind_r ) && 1 <= $ind_r['1']['calls'] && in_array( 'success: Submitted.', $ind_r['1']['out'], true ), 'indexnow discouraged: with search engines allowed, wp perdita indexnow submit still sends' );
} else {
	echo "SKIP  indexnow discouraged: WP-CLI command (no CLI PHP binary)\n";
}

remove_filter( 'pre_option_blog_public', $ind_pub_f );
remove_filter( 'pre_http_request', $ind_http, 10 );
remove_filter( 'wp_redirect', $ind_stop, 1 );
if ( null === $ind_opt_was ) {
	delete_option( Perdita_IndexNow::OPTION );
} else {
	update_option( Perdita_IndexNow::OPTION, $ind_opt_was );
}
$_REQUEST = $ind_req_was;
$_POST    = $ind_pst_was;
wp_set_current_user( $ind_usr_was );
