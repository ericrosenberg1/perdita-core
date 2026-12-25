<?php
/**
 * Perdita Core smoke tests: request fields read with filter_input().
 *
 * filter_input() sees the request PHP got, never a $_GET set at run time, so
 * each check here sends a request through php-cgi in a child process.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable -- a test file that writes and runs its own child script.
echo "\n--- request fields through a request of their own (tests/smoke-wporg-real-requests.php) ---\n";

$wrr_cgi = ( defined( 'PHP_BINARY' ) && 'cli' === PHP_SAPI ) ? dirname( PHP_BINARY ) . '/php-cgi' : '';
if ( '' === $wrr_cgi || ! is_executable( $wrr_cgi ) || ! function_exists( 'proc_open' ) ) {
	echo "SKIP  request fields (no php-cgi beside the CLI PHP binary)\n";
	return;
}

/**
 * Run $code inside WordPress, in a request with these fields.
 *
 * @param string $code PHP that fills $out.
 * @param array  $get  Query args.
 * @param array  $post Posted fields. An empty array sends a GET.
 * @return mixed $out.
 */
$wrr_run = static function ( $code, array $get = array(), array $post = array() ) use ( $wrr_cgi ) {
	$script = trailingslashit( get_temp_dir() ) . 'perdita-wrr-' . wp_generate_password( 8, false ) . '.php';
	file_put_contents(
		$script,
		'<?php define( "WP_DISABLE_FATAL_ERROR_HANDLER", true ); define( "DISABLE_WP_CRON", true );'
		. '$_SERVER["HTTP_HOST"] = $_SERVER["SERVER_NAME"] = ' . var_export( (string) wp_parse_url( home_url(), PHP_URL_HOST ), true ) . ';'
		. 'require ' . var_export( ABSPATH . 'wp-load.php', true ) . ';'
		. 'require_once PERDITA_CORE_DIR . "inc/modules/security/class-perdita-security.php";'
		. '$GLOBALS["pagenow"] = "wp-login.php"; $out = null;'
		. '$sec = static function ( array $set ) { $i = new Perdita_Security( perdita_core() ); $p = new ReflectionProperty( "Perdita_Security", "settings" ); if ( PHP_VERSION_ID < 80100 ) { $p->setAccessible( true ); } $p->setValue( $i, array_merge( Perdita_Security::defaults(), $set ) ); return $i; };'
		. $code
		. ' echo "@@WRR@@" . json_encode( $out );'
	);
	$body = http_build_query( $post );
	$env  = array(
		'REDIRECT_STATUS' => '200',
		'REQUEST_METHOD'  => $post ? 'POST' : 'GET',
		'SCRIPT_FILENAME' => $script,
		'QUERY_STRING'    => http_build_query( $get ),
	);
	if ( $post ) {
		$env['CONTENT_TYPE']   = 'application/x-www-form-urlencoded';
		$env['CONTENT_LENGTH'] = (string) strlen( $body );
	}
	$proc = proc_open( array( $wrr_cgi ), array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'file', '/dev/null', 'w' ) ), $pipes, null, $env );
	fwrite( $pipes[0], $body );
	fclose( $pipes[0] );
	$res = (string) stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	proc_close( $proc );
	wp_delete_file( $script );
	$cut = strrpos( $res, '@@WRR@@' );
	return false === $cut ? 'no result: ' . substr( $res, -300 ) : json_decode( substr( $res, $cut + 7 ), true );
};

/* Lost password: the same address core uses ------------------------------ */
$wrr_lp = 'add_filter( "wp_redirect", static function ( $to ) { throw new Exception( $to ); }, 1 );'
	. 'try { $sec( array( "login_generic_errors" => true ) )->hide_unknown_account( new WP_Error( "invalid_email", "x" ), false ); } catch ( Exception $e ) { $out = $e->getMessage(); }';
$wrr_to = admin_url( 'profile.php?a=1%2F2' );
$ok( $wrr_to === $wrr_run( $wrr_lp, array( 'redirect_to' => $wrr_to ), array( 'user_login' => 'x' ) ), 'real request: an unknown account follows a redirect_to from the query string, %XX and all, as core does for a known one' );
$ok( $wrr_to === $wrr_run( $wrr_lp, array( 'redirect_to' => admin_url() ), array( 'redirect_to' => $wrr_to ) ), 'real request: a posted redirect_to wins over the query string, as in core' );
$ok( false !== strpos( (string) $wrr_run( $wrr_lp, array( 'redirect_to' => $wrr_to ), array( 'redirect_to' => '' ) ), 'checkemail=confirm' ), 'real request: a posted empty redirect_to means the default screen, whatever the query string says, as in core' );
$ok( false !== strpos( (string) $wrr_run( $wrr_lp, array(), array( 'redirect_to' => array( 'x' ) ) ), 'checkemail=confirm' ), 'real request: an array in redirect_to means the default screen' );

/* Login Turnstile: the token comes from the posted form ------------------- */
$wrr_ts = 'add_filter( "pre_option_perdita_forms_settings", static function () { return array( "turnstile_site_key" => "k", "turnstile_secret_key" => Perdita_Crypto::encrypt( "s" ) ); } );'
	. '$out = array(); add_filter( "pre_http_request", static function ( $pre, $args, $url ) use ( &$out ) { $out[] = $args["body"]["response"] ?? ""; return array( "headers" => array(), "body" => "{\"success\":true}", "response" => array( "code" => 200, "message" => "" ), "cookies" => array(), "filename" => null ); }, 10, 3 );'
	. '$u = new WP_User(); $r = $sec( array( "login_turnstile" => true ) )->check_login_turnstile( $u, "admin", "pw" ); $out[] = $r === $u ? "in" : $r->get_error_code();';
$ok( array( 'tok-1', 'in' ) === $wrr_run( $wrr_ts, array(), array( 'cf-turnstile-response' => 'tok-1' ) ), 'real request: the login form\'s Turnstile token goes to Cloudflare' );
$ok( array( 'perdita_turnstile' ) === $wrr_run( $wrr_ts, array( 'cf-turnstile-response' => 'tok-1' ), array( 'log' => 'admin' ) ), 'real request: a token in the address is no posted token, so the login stops' );

/* Unlock notice, and the page cache's query ------------------------------- */
$wrr_un = '$out = $sec( array() )->unlock_login_message( "" );';
$ok( false !== strpos( (string) $wrr_run( $wrr_un, array( 'perdita_unlock' => 'invalid' ) ), 'That link expired' ) && '' === $wrr_run( $wrr_un, array( 'perdita_unlock' => '<b>x' ) ), 'real request: the unlock notice shows for a known state and nothing else' );
$wrr_q = 'require_once PERDITA_CORE_DIR . "inc/modules/caching/class-perdita-caching.php"; $m = new ReflectionMethod( "Perdita_Caching", "significant_query" ); if ( PHP_VERSION_ID < 80100 ) { $m->setAccessible( true ); }'
	. '$out = array( array_map( "strval", array_keys( $_GET ) ), array_map( "strval", array_keys( $m->invoke( ( new ReflectionClass( "Perdita_Caching" ) )->newInstanceWithoutConstructor() ) ) ) );';
$wrr_r = $wrr_run( $wrr_q, array( 'paged' => '2', 'a.b' => '1', 'list' => array( 'x' ), '7' => 'n' ) );
$ok( is_array( $wrr_r ) && $wrr_r[0] === $wrr_r[1] && 4 === count( $wrr_r[0] ), 'real request: the page cache reads the same query names PHP does' );

unset( $wrr_cgi, $wrr_run, $wrr_lp, $wrr_to, $wrr_ts, $wrr_un, $wrr_q, $wrr_r );
// phpcs:enable
