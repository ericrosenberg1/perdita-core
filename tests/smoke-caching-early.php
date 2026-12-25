<?php
/**
 * Page cache without a drop-in: serve early on wp_loaded, the .htaccess
 * blocks, and the CDN extension list.
 *
 * Serve early runs behind PHP's own web server, so the headers are the ones a
 * visitor gets. The .htaccess checks write into a temp file through the
 * perdita_core_htaccess_path filter. Every option, event, and file goes back
 * at the end.
 *
 * Loaded by tests/smoke.php's fragment loop.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.PHP.NoSilencedErrors, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, Generic.PHP.ForbiddenFunctions.Found -- test fixtures.

require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching-admin.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';

$cea_tmp = trailingslashit( wp_normalize_path( realpath( get_temp_dir() ) ) ) . 'perdita-early-' . wp_generate_password( 8, false ) . '/';
wp_mkdir_p( $cea_tmp );
$cea_names = array( Perdita_Core::OPTION, Perdita_Caching::OPTION, 'perdita_cache_litespeed', 'rewrite_rules' );
$cea_was   = array();
foreach ( $cea_names as $cea_n ) {
	$cea_was[ $cea_n ] = get_option( $cea_n, '__absent__' );
}
$cea_cron    = _get_cron_array();
$cea_user    = get_current_user_id();
$cea_server  = $_SERVER;
$cea_post    = $_POST;
$cea_request = $_REQUEST;
$cea_screen  = isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen'] : null;
$cea_up_ht   = trailingslashit( wp_get_upload_dir()['basedir'] ) . '.htaccess';
$cea_up_was  = is_file( $cea_up_ht ) ? (string) file_get_contents( $cea_up_ht ) : null;

/* ---------- serve early, over HTTP ---------- */

$cea_php = defined( 'PHP_BINARY' ) && is_executable( PHP_BINARY ) && 'cli' === PHP_SAPI ? PHP_BINARY : '';
if ( '' !== $cea_php && function_exists( 'proc_open' ) ) {
	$cea_cfg   = $cea_tmp . 'cfg.json';
	$cea_set   = static function ( array $settings ) use ( $cea_cfg ) {
		file_put_contents( $cea_cfg, (string) wp_json_encode( array_merge( array( 'enabled' => true ), $settings ) ) );
	};
	$cea_route = $cea_tmp . 'router.php';
	file_put_contents(
		$cea_route,
		implode(
			"\n",
			array(
				'<?php',
				'$cea_cfg = json_decode( (string) file_get_contents( ' . var_export( $cea_cfg, true ) . ' ), true );',
				'$GLOBALS["wp_filter"] = array();',
				'$cea_add = function ( $hook, $cb, $prio = 10 ) { $GLOBALS["wp_filter"][ $hook ][ $prio ][] = array( "function" => $cb, "accepted_args" => 1 ); };',
				'$cea_add( "pre_option_perdita_caching_settings", function () use ( $cea_cfg ) { return $cea_cfg; } );',
				'$cea_core = function ( $v ) { $v = is_array( $v ) ? $v : array(); if ( empty( $v["modules"] ) || ! is_array( $v["modules"] ) ) { $v["modules"] = array(); } $v["modules"]["caching"] = true; return $v; };',
				'$cea_add( "option_perdita_core", $cea_core );',
				'$cea_add( "default_option_perdita_core", $cea_core );',
				// A header only template_redirect sends, so an early hit can only have it from the saved list.
				'$cea_add( "template_redirect", function () { header( "Permissions-Policy: camera=()" ); }, 0 );',
				'chdir( ' . var_export( ABSPATH, true ) . ' );',
				'require ' . var_export( ABSPATH . 'index.php', true ) . ';',
			)
		)
	);
	$cea_set( array( 'early_serve' => true ) );
	$cea_proc = null;
	$cea_port = 0;
	for ( $cea_try = 0; $cea_try < 5 && ! is_resource( $cea_proc ); $cea_try++ ) {
		$cea_port  = wp_rand( 20000, 40000 );
		$cea_probe = @fsockopen( '127.0.0.1', $cea_port, $cea_en, $cea_es, 0.2 );
		if ( $cea_probe ) {
			fclose( $cea_probe );
			continue;
		}
		$cea_pipes = array();
		$cea_proc  = proc_open(
			array( $cea_php, '-S', '127.0.0.1:' . $cea_port, '-t', ABSPATH, $cea_route ),
			array(
				0 => array( 'file', '/dev/null', 'r' ),
				1 => array( 'file', $cea_tmp . 'server.log', 'a' ),
				2 => array( 'file', $cea_tmp . 'server.log', 'a' ),
			),
			$cea_pipes
		);
	}
	$cea_up = false;
	for ( $cea_i = 0; $cea_i < 50 && is_resource( $cea_proc ) && ! $cea_up; $cea_i++ ) {
		$cea_sock = @fsockopen( '127.0.0.1', $cea_port, $cea_en, $cea_es, 0.2 );
		if ( $cea_sock ) {
			fclose( $cea_sock );
			$cea_up = true;
		} else {
			usleep( 100000 );
		}
	}
	$cea_host = Perdita_Caching::site_host();
	$cea_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
	$cea_get  = static function ( $cookie = '' ) use ( &$cea_port, $cea_host, $cea_path ) {
		$out  = array( 'status' => 0 );
		$sock = @fsockopen( '127.0.0.1', $cea_port, $en, $es, 5 );
		if ( ! $sock ) {
			return $out;
		}
		stream_set_timeout( $sock, 60 );
		fwrite( $sock, 'GET ' . ( '' === $cea_path ? '/' : $cea_path ) . " HTTP/1.0\r\nHost: " . $cea_host . "\r\nUser-Agent: Mozilla/5.0 (Macintosh) Safari/605\r\n" . ( '' !== $cookie ? 'Cookie: ' . $cookie . "\r\n" : '' ) . "Connection: close\r\n\r\n" );
		$raw = (string) stream_get_contents( $sock );
		fclose( $sock );
		$lines         = explode( "\r\n", (string) strstr( $raw, "\r\n\r\n", true ) );
		$out['status'] = (int) substr( $lines[0], 9, 3 );
		foreach ( array_slice( $lines, 1 ) as $line ) {
			list( $name, $value )        = array_pad( explode( ':', $line, 2 ), 2, '' );
			$out[ strtolower( $name ) ] = trim( $value );
		}
		return $out;
	};
	if ( $cea_up ) {
		Perdita_Caching::purge_everything();
		$cea_miss = $cea_get();
		$cea_hit  = $cea_get();
		$ok( 200 === $cea_miss['status'] && 'MISS' === ( $cea_miss['x-cache'] ?? '' ) && ! isset( $cea_miss['x-perdita-cache'] ), 'serve early: the first request builds the page and stores it' );
		$ok( 'early' === ( $cea_hit['x-perdita-cache'] ?? '' ) && 'HIT' === ( $cea_hit['x-cache'] ?? '' ), 'serve early: a hit goes out on wp_loaded with X-Perdita-Cache: early' );
		$ok( 'camera=()' === ( $cea_hit['permissions-policy'] ?? '' ), 'serve early: a hit has the headers saved with the page' );
		$cea_member = $cea_get( 'wordpress_logged_in_cea=1' );
		$ok( 200 === $cea_member['status'] && ! isset( $cea_member['x-perdita-cache'] ) && 'HIT' !== ( $cea_member['x-cache'] ?? '' ), 'serve early: a visitor with a wordpress_ cookie gets no saved page' );
		$cea_set( array( 'early_serve' => false ) );
		$cea_late = $cea_get();
		$ok( 'HIT' === ( $cea_late['x-cache'] ?? '' ) && ! isset( $cea_late['x-perdita-cache'] ), 'serve early: with the setting off, the hit comes from template_redirect with no early header' );
		Perdita_Caching::purge_everything();
	} else {
		echo "SKIP  serve early: the test server did not start\n";
	}
	if ( is_resource( $cea_proc ) ) {
		proc_terminate( $cea_proc );
		proc_close( $cea_proc );
	}
} else {
	echo "SKIP  serve early: needs a CLI PHP binary and proc_open\n";
}

/* ---------- the .htaccess blocks go when they should ---------- */

$cea_ht      = $cea_tmp . '.htaccess';
$cea_own     = "# BEGIN Other\nHeader set X-Other 1\n# END Other\n";
$cea_filter  = static function () use ( $cea_ht ) {
	return $cea_ht;
};
$cea_nohttp  = static function () {
	return new WP_Error( 'cea_offline', 'offline' );
};
$cea_catch   = static function () {
	throw new Exception( 'cea-redirect' );
};
add_filter( 'perdita_core_htaccess_path', $cea_filter, 999 );
add_filter( 'pre_http_request', $cea_nohttp );
add_filter( 'pre_option_permalink_structure', '__return_empty_string' );
add_filter( 'wp_redirect', $cea_catch, 1 );
$_SERVER['SERVER_SOFTWARE'] = 'LiteSpeed';
$cea_admins                 = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) reset( $cea_admins ) );
$cea_screen_obj = ( new ReflectionClass( 'Perdita_Caching_Admin' ) )->newInstanceWithoutConstructor();
$cea_save       = static function ( array $post ) use ( $cea_screen_obj ) {
	$_POST    = array_merge( array( 'enabled' => '1' ), $post );
	$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'perdita_caching_save' ) );
	try {
		$cea_screen_obj->handle_save();
	} catch ( Exception $e ) {
		unset( $e );
	}
};
$cea_blocks = static function () use ( $cea_ht ) {
	$text = is_file( $cea_ht ) ? (string) file_get_contents( $cea_ht ) : '';
	return array( substr_count( $text, "# BEGIN Perdita Cache\n" ), substr_count( $text, "# BEGIN Perdita LiteSpeed\n" ) );
};
$cea_fill   = static function () use ( $cea_ht, $cea_own, $cea_save ) {
	file_put_contents( $cea_ht, $cea_own );
	delete_option( Perdita_Caching::OPTION );
	delete_option( 'perdita_cache_litespeed' );
	$cea_save( array( 'browser_cache' => '1', 'litespeed' => '1' ) );
};

$cea_fill();
$ok( array( 1, 1 ) === $cea_blocks(), 'htaccess: saving with both settings on writes the Perdita Cache and Perdita LiteSpeed blocks' );
$cea_save( array( 'litespeed' => '1' ) );
$ok( array( 0, 1 ) === $cea_blocks(), 'htaccess: browser cache off removes the Perdita Cache block' );
$cea_save( array() );
$ok( array( 0, 0 ) === $cea_blocks() && rtrim( $cea_own ) === rtrim( (string) file_get_contents( $cea_ht ) ), 'htaccess: LiteSpeed off removes its block and leaves the other lines' );

$cea_fill();
Perdita_Core::set_module_state( 'caching', false );
$ok( array( 0, 0 ) === $cea_blocks() && false !== strpos( (string) file_get_contents( $cea_ht ), 'X-Other' ), 'htaccess: turning the module off removes both blocks' );
Perdita_Core::set_module_state( 'caching', true );

$cea_fill();
Perdita_Core::on_deactivate( false );
$ok( array( 0, 0 ) === $cea_blocks() && false !== strpos( (string) file_get_contents( $cea_ht ), 'X-Other' ), 'htaccess: deactivating Perdita Core removes both blocks' );

/* ---------- a file PHP can't change ---------- */

$cea_fill();
$cea_lines = Perdita_Core_Htaccess::block( $cea_ht, 'Perdita Cache' ) . "\n\n" . Perdita_Core_Htaccess::block( $cea_ht, 'Perdita LiteSpeed' );
chmod( $cea_ht, 0444 );
clearstatcache();
if ( ! wp_is_writable( $cea_ht ) ) {
	set_current_screen( 'plugins' );
	ob_start();
	Perdita_Core_Htaccess::plugins_notice();
	$cea_html = (string) ob_get_clean();
	$cea_want = '<pre>' . esc_html( $cea_lines ) . '</pre>';
	$ok( false !== strpos( $cea_html, $cea_want ) && false !== strpos( $cea_html, esc_html( $cea_ht ) ) && 0 === strpos( $cea_lines, "# BEGIN Perdita Cache\n" ) && false !== strpos( $cea_lines, '# END Perdita LiteSpeed' ), 'htaccess: the Plugins screen shows the file and the exact lines to delete' );
	set_current_screen( 'dashboard' );
	ob_start();
	Perdita_Core_Htaccess::plugins_notice();
	$ok( '' === (string) ob_get_clean(), 'htaccess: no notice outside the Plugins screen' );
} else {
	echo "SKIP  htaccess notice: this user can write a read-only file\n";
}
chmod( $cea_ht, 0644 );

remove_filter( 'wp_redirect', $cea_catch, 1 );
remove_filter( 'pre_option_permalink_structure', '__return_empty_string' );
remove_filter( 'pre_http_request', $cea_nohttp );
remove_filter( 'perdita_core_htaccess_path', $cea_filter, 999 );

/* ---------- the CDN list takes no script or style sheet ---------- */

Perdita_Caching::load( 'cdn' );
$cea_more = static function ( $list ) {
	return array_merge( $list, array( 'css', 'js' ) );
};
add_filter( 'perdita_cache_cdn_extensions', $cea_more );
Perdita_Core::force_directory_build( true );
$cea_exts = Perdita_Caching_CDN::extensions();
Perdita_Core::force_directory_build( null );
remove_filter( 'perdita_cache_cdn_extensions', $cea_more );
$ok( ! in_array( 'css', $cea_exts, true ) && ! in_array( 'js', $cea_exts, true ) && in_array( 'jpg', $cea_exts, true ), 'cdn: perdita_cache_cdn_extensions can\'t add css or js to the directory build\'s list' );

/* ---------- restore ---------- */

$_SERVER  = $cea_server;
$_POST    = $cea_post;
$_REQUEST = $cea_request;
wp_set_current_user( $cea_user );
$GLOBALS['current_screen'] = $cea_screen;
foreach ( $cea_was as $cea_n => $cea_v ) {
	if ( '__absent__' === $cea_v ) {
		delete_option( $cea_n );
	} else {
		update_option( $cea_n, $cea_v );
	}
}
_set_cron_array( $cea_cron );
if ( null !== $cea_up_was ) {
	file_put_contents( $cea_up_ht, $cea_up_was );
}
foreach ( (array) glob( $cea_tmp . '{,.}[!.]*', GLOB_BRACE ) as $cea_f ) {
	unlink( $cea_f );
}
rmdir( $cea_tmp );
$ok( ! is_dir( $cea_tmp ), 'serve early: the temp folder is gone' );
// phpcs:enable
