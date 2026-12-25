<?php
/**
 * Perdita Core smoke tests: the MCP OAuth /authorize page never sends a
 * browser to a client's address before consent.
 *
 * Loaded by tests/smoke.php. Client registration is open to anyone (RFC 7591),
 * so a "registered" redirect address can belong to an attacker. Until
 * 2026-12-10 a malformed request (bad response_type, missing or plain PKCE, a
 * foreign resource) bounced an anonymous visitor straight to that address, and
 * a signed-in user without the capability went there with access_denied: an
 * open redirect on the site's own domain. Every one of those now renders the
 * on-site error page. Only an Allow or Deny press on the consent screen sends
 * the browser back to the client.
 *
 * authorize() ends every path with exit, so each request runs in a child
 * php-cgi process that loads this WordPress, records every wp_redirect()
 * attempt, and prints the headers PHP would send. The block skips without a
 * php-cgi binary beside the CLI one.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- mcp oauth authorize (tests/smoke-mcp-oauth-authorize.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp.php';
require_once PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp-oauth.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$oaa_cgi = ( defined( 'PHP_BINARY' ) && 'cli' === PHP_SAPI ) ? dirname( PHP_BINARY ) . '/php-cgi' : '';
if ( '' === $oaa_cgi || ! is_executable( $oaa_cgi ) ) {
	echo "SKIP  mcp oauth authorize (no php-cgi beside the CLI PHP binary)\n";
	return;
}

$oaa_orig_clients = get_option( Perdita_MCP_OAuth::OPTION_CLIENTS );
$oaa_orig_grants  = get_option( Perdita_MCP_OAuth::OPTION_GRANTS );
$oaa_orig_open    = get_option( Perdita_MCP_OAuth::OPTION_REGISTRATION, '' );
Perdita_MCP_OAuth::set_registration( true );
$oaa_host         = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$oaa_evil         = 'https://evil.example/cb';

// An attacker's client: registration needs no account at all.
delete_transient( Perdita_MCP::rate_limit_key( Perdita_MCP_OAuth::REGISTER_RATE_LIMIT_PREFIX, Perdita_MCP::client_ip() ) );
$oaa_oauth = new Perdita_MCP_OAuth( perdita_core() );
$oaa_reg   = new WP_REST_Request( 'POST', '/perdita/v1/oauth/register' );
$oaa_reg->set_body( wp_json_encode( array( 'client_name' => 'Smoke Evil Client', 'redirect_uris' => array( $oaa_evil ), 'token_endpoint_auth_method' => 'none' ) ) );
$oaa_client = (string) ( $oaa_oauth->handle_register( $oaa_reg )->get_data()['client_id'] ?? '' );
delete_transient( Perdita_MCP::rate_limit_key( Perdita_MCP_OAuth::REGISTER_RATE_LIMIT_PREFIX, Perdita_MCP::client_ip() ) );
$ok( '' !== $oaa_client, 'mcp oauth authorize: (setup) with registration on, anyone can register a client with an outside redirect address' );

$oaa_stale = get_user_by( 'login', 'perdita_smoke_oaa_sub' );
if ( $oaa_stale ) {
	wp_delete_user( $oaa_stale->ID ); // Left behind by an interrupted run.
}
$oaa_sub = wp_insert_user( array( 'user_login' => 'perdita_smoke_oaa_sub', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );

/**
 * Run one /authorize request in a child process.
 *
 * @return array{body: string, redirects: string[], headers: string[], code: int}
 */
$oaa_run = function ( $user, $method, array $get, array $post = array(), $cap = '' ) use ( $oaa_cgi, $oaa_host ) {
	$spec   = array(
		'user'   => (int) $user,
		'method' => $method,
		'get'    => $get,
		'post'   => $post,
		'cap'    => $cap,
	);
	$script = trailingslashit( get_temp_dir() ) . 'perdita-oaa-' . wp_generate_password( 8, false ) . '.php';
	file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$script,
		implode(
			"\n",
			array(
				'<?php',
				'define( "WP_DISABLE_FATAL_ERROR_HANDLER", true );',
				'$perdita_oaa = json_decode( base64_decode( ' . var_export( base64_encode( wp_json_encode( $spec ) ), true ) . ' ), true );', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'$_SERVER["HTTP_HOST"] = $_SERVER["SERVER_NAME"] = ' . var_export( $oaa_host, true ) . ';', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				'require ' . var_export( ABSPATH . 'wp-load.php', true ) . ';', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
				'require_once PERDITA_CORE_DIR . "inc/modules/mcp/class-perdita-mcp.php";',
				'require_once PERDITA_CORE_DIR . "inc/modules/mcp/class-perdita-mcp-oauth.php";',
				'$GLOBALS["perdita_oaa_redirects"] = array();',
				'add_filter( "wp_redirect", function ( $l ) { $GLOBALS["perdita_oaa_redirects"][] = $l; return $l; }, -1000 );',
				'register_shutdown_function( function () { echo "\n@@PERDITA_OAA@@" . json_encode( array( "redirects" => $GLOBALS["perdita_oaa_redirects"], "headers" => headers_list(), "code" => http_response_code() ) ); } );',
				'if ( "" !== $perdita_oaa["cap"] ) { add_filter( "perdita_mcp_oauth_required_cap", function () use ( $perdita_oaa ) { return $perdita_oaa["cap"]; } ); }',
				'wp_set_current_user( $perdita_oaa["user"] );',
				'$_SERVER["REQUEST_METHOD"] = $perdita_oaa["method"];',
				'$_GET     = $perdita_oaa["get"];',
				'$_POST    = $perdita_oaa["post"];',
				'$_REQUEST = array_merge( $_GET, $_POST );',
				'$perdita_oaa_m = new ReflectionMethod( "Perdita_MCP_OAuth", "authorize" );',
				'$perdita_oaa_m->invoke( new Perdita_MCP_OAuth( perdita_core() ) );',
				'',
			)
		)
	);
	// authorize() reads the query with filter_input(), which sees the CGI
	// request and not a $_GET set at run time, so the query goes in for real.
	$env = 'REDIRECT_STATUS=200 REQUEST_METHOD=GET SCRIPT_FILENAME=' . escapeshellarg( $script ) . ' QUERY_STRING=' . escapeshellarg( http_build_query( $get, '', '&', PHP_QUERY_RFC3986 ) ) . ' ';
	$out = (string) shell_exec( $env . escapeshellarg( $oaa_cgi ) . ' 2>/dev/null' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.shell_exec_shell_exec -- authorize() exits, so it runs in a child.
	wp_delete_file( $script );
	$cut  = strrpos( $out, "\n@@PERDITA_OAA@@" );
	$tail = false === $cut ? array() : json_decode( substr( $out, $cut + strlen( "\n@@PERDITA_OAA@@" ) ), true );
	return array(
		'body'      => false === $cut ? $out : substr( $out, 0, $cut ),
		'redirects' => (array) ( $tail['redirects'] ?? array( 'no result from the child' ) ),
		'headers'   => (array) ( $tail['headers'] ?? array() ),
		'code'      => (int) ( $tail['code'] ?? 0 ),
	);
};

$oaa_has_header = function ( array $res, $name, $value = null ) {
	foreach ( $res['headers'] as $h ) {
		$parts = explode( ':', $h, 2 );
		if ( 0 === strcasecmp( trim( $parts[0] ), $name ) && ( null === $value || trim( $parts[1] ?? '' ) === $value ) ) {
			return true;
		}
	}
	return false;
};

// Whether a response stayed on the site: no redirect attempt at all, no
// Location header, the error page with the given status, and the frame guard.
$oaa_stayed = function ( array $res, $status, $needle ) use ( $oaa_has_header ) {
	return array() === $res['redirects']
		&& ! $oaa_has_header( $res, 'Location' )
		&& $status === $res['code']
		&& false !== strpos( $res['body'], $needle )
		&& $oaa_has_header( $res, 'X-Frame-Options', 'DENY' );
};

$oaa_valid = array(
	'client_id'             => $oaa_client,
	'redirect_uri'          => $oaa_evil,
	'response_type'         => 'code',
	'code_challenge'        => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
	'code_challenge_method' => 'S256',
	'state'                 => 'smoke state 42',
);

// --- An anonymous visitor with a malformed request stays on the site. ---
$oaa_r = $oaa_run( 0, 'GET', array_merge( $oaa_valid, array( 'response_type' => 'bogus' ) ) );
$ok( $oaa_stayed( $oaa_r, 400, 'response_type=code' ), 'mcp oauth authorize: an anonymous bad response_type renders a 400 error page on the site, no redirect to the client' );

$oaa_r = $oaa_run( 0, 'GET', array_merge( $oaa_valid, array( 'code_challenge' => '' ) ) );
$ok( $oaa_stayed( $oaa_r, 400, 'code_challenge_method=S256' ), 'mcp oauth authorize: an anonymous request without PKCE renders a 400 error page, no redirect to the client' );

$oaa_r = $oaa_run( 0, 'GET', array_merge( $oaa_valid, array( 'code_challenge_method' => 'plain' ) ) );
$ok( $oaa_stayed( $oaa_r, 400, 'code_challenge_method=S256' ), 'mcp oauth authorize: an anonymous request with plain PKCE renders a 400 error page, no redirect to the client' );

$oaa_r = $oaa_run( 0, 'GET', array_merge( $oaa_valid, array( 'resource' => 'https://evil.example/mcp' ) ) );
$ok( $oaa_stayed( $oaa_r, 400, 'resource' ), 'mcp oauth authorize: an anonymous request for a foreign resource renders a 400 error page, no redirect to the client' );

// --- A signed-in user without the capability stays on the site. ---
$oaa_r = $oaa_run( $oaa_sub, 'GET', $oaa_valid );
$ok( $oaa_stayed( $oaa_r, 403, 'permission to connect an application' ), 'mcp oauth authorize: a Subscriber gets a 403 error page on the site, no access_denied redirect to the client' );

// --- A well-formed anonymous request goes to the site's own login page. ---
$oaa_r     = $oaa_run( 0, 'GET', $oaa_valid );
$oaa_login = (string) ( $oaa_r['redirects'][0] ?? '' );
$ok( 1 === count( $oaa_r['redirects'] ) && $oaa_host === wp_parse_url( $oaa_login, PHP_URL_HOST ) && false !== strpos( $oaa_login, 'wp-login.php' ), 'mcp oauth authorize: a valid anonymous request goes to this site\'s login page, never the client' );

// --- The happy path: consent screen, then Allow and Deny. ---
$oaa_consent = function () use ( $oaa_run, $oaa_valid ) {
	$res = $oaa_run( 1, 'GET', $oaa_valid );
	preg_match( '/name="pending_id" value="([a-f0-9]{32})"/', $res['body'], $pid );
	preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', $res['body'], $nonce );
	$res['pending_id'] = $pid[1] ?? '';
	$res['nonce']      = $nonce[1] ?? '';
	return $res;
};
$oaa_query = function ( $url ) {
	$q = array();
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	return $q;
};

$oaa_c = $oaa_consent();
$ok( array() === $oaa_c['redirects'] && false !== strpos( $oaa_c['body'], 'wants to connect to this site' ) && '' !== $oaa_c['pending_id'] && '' !== $oaa_c['nonce'] && $oaa_has_header( $oaa_c, 'X-Frame-Options', 'DENY' ), 'mcp oauth authorize: an administrator with a valid request reaches the consent screen' );

$oaa_r   = $oaa_run( 1, 'POST', array(), array( 'pending_id' => $oaa_c['pending_id'], 'decision' => 'allow', '_wpnonce' => $oaa_c['nonce'] ) );
$oaa_loc = (string) ( $oaa_r['redirects'][0] ?? '' );
$oaa_q   = $oaa_query( $oaa_loc );
$ok( 0 === strpos( $oaa_loc, $oaa_evil . '?' ) && 0 === strpos( (string) ( $oaa_q['code'] ?? '' ), Perdita_MCP_OAuth::ACCESS_TOKEN_PREFIX . 'code_' ) && 'smoke state 42' === ( $oaa_q['state'] ?? '' ), 'mcp oauth authorize: Allow sends the browser to the registered address with a code and the state' );

$oaa_c   = $oaa_consent();
$oaa_r   = $oaa_run( 1, 'POST', array(), array( 'pending_id' => $oaa_c['pending_id'], 'decision' => 'deny', '_wpnonce' => $oaa_c['nonce'] ) );
$oaa_loc = (string) ( $oaa_r['redirects'][0] ?? '' );
$oaa_q   = $oaa_query( $oaa_loc );
$ok( 0 === strpos( $oaa_loc, $oaa_evil . '?' ) && 'access_denied' === ( $oaa_q['error'] ?? '' ) && 'smoke state 42' === ( $oaa_q['state'] ?? '' ) && ! isset( $oaa_q['code'] ), 'mcp oauth authorize: Deny sends the browser to the registered address with access_denied and the state' );

// --- A user who loses the capability between the consent screen and Allow
// stays on the site. ---
$oaa_c = $oaa_consent();
$oaa_r = $oaa_run( 1, 'POST', array(), array( 'pending_id' => $oaa_c['pending_id'], 'decision' => 'allow', '_wpnonce' => $oaa_c['nonce'] ), 'perdita_smoke_no_such_cap' );
$ok( $oaa_stayed( $oaa_r, 403, 'permission to connect an application' ), 'mcp oauth authorize: a user who lost the capability before pressing Allow gets a 403 error page, no redirect to the client' );

// A forged decision with no valid nonce never redirects either.
$oaa_r = $oaa_run( 0, 'POST', array(), array( 'pending_id' => str_repeat( 'a', 32 ), 'decision' => 'deny', '_wpnonce' => 'x' ) );
$ok( array() === $oaa_r['redirects'] && ! $oaa_has_header( $oaa_r, 'Location' ), 'mcp oauth authorize: an anonymous forged decision gets no redirect' );

// Cleanup.
wp_delete_user( $oaa_sub );
if ( false === $oaa_orig_clients ) {
	delete_option( Perdita_MCP_OAuth::OPTION_CLIENTS );
} else {
	update_option( Perdita_MCP_OAuth::OPTION_CLIENTS, $oaa_orig_clients, false );
}
if ( false === $oaa_orig_grants ) {
	delete_option( Perdita_MCP_OAuth::OPTION_GRANTS );
} else {
	update_option( Perdita_MCP_OAuth::OPTION_GRANTS, $oaa_orig_grants, false );
}
if ( '' === $oaa_orig_open ) {
	delete_option( Perdita_MCP_OAuth::OPTION_REGISTRATION );
} else {
	update_option( Perdita_MCP_OAuth::OPTION_REGISTRATION, $oaa_orig_open, false );
}
unset( $oaa_r, $oaa_c, $oaa_q, $oaa_loc, $oaa_login, $oaa_run, $oaa_consent, $oaa_stayed );
