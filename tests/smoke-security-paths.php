<?php
/**
 * Perdita Core smoke tests: which script a request reaches, the log's
 * reserved space, the lockout key, units per order, downloads another plugin
 * refuses, and the folder above the web root.
 *
 * Loaded by tests/smoke.php. Regressions from the 2026-12-29 review.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- request paths, log space, and limits (tests/smoke-security-paths.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-config.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';
require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';

/* ---------- which script a request reaches ---------- */

$spt_paths = array(
	'/'                              => '/',
	''                               => '/',
	'/wp-login.php'                  => '/wp-login.php',
	'//wp-login.php'                 => '/wp-login.php',
	'/x/../wp-login.php'             => '/wp-login.php',
	'/./blog/./a/'                   => '/blog/a/',
	'/blog\\..\\wp-login.php'        => '/wp-login.php',
	'/../../wp-login.php'            => '/wp-login.php',
	'/blog/a.b/c'                    => '/blog/a.b/c',
	'/.well-known/acme-challenge/x'  => '/.well-known/acme-challenge/x',
);
$spt_bad   = array();
foreach ( $spt_paths as $spt_in => $spt_out ) {
	if ( Perdita_Firewall::request_path( $spt_in ) !== $spt_out ) {
		$spt_bad[] = $spt_in . ' => ' . Perdita_Firewall::request_path( $spt_in );
	}
}
$ok( array() === $spt_bad, 'firewall paths: request_path() resolves a path the way a server does ' . implode( ' | ', $spt_bad ) );

$spt_cfg = Perdita_Firewall_Config::build(
	array_merge(
		Perdita_Firewall_Config::defaults(),
		array(
			'firewall'       => true,
			'firewall_mode'  => 'block',
			'disable_xmlrpc' => true,
			'fw_exclusions'  => array( array( 'rule' => 'sqli-005', 'path' => '/wp-json/shop', 'param' => 'q' ) ),
		)
	),
	true
);
$spt_run = static function ( $uri, $get = array(), $server = array() ) use ( $spt_cfg ) {
	$verdict = Perdita_Firewall::run(
		$spt_cfg,
		array_merge(
			array(
				'REQUEST_URI'     => $uri,
				'REQUEST_METHOD'  => 'GET',
				'REMOTE_ADDR'     => '203.0.113.50',
				'SERVER_ADDR'     => '10.0.0.5',
				'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/537.36 Chrome/131.0 Safari/537.36',
			),
			$server
		),
		$get,
		array(),
		array(),
		array(),
		null
	);
	remove_action( 'init', array( 'Perdita_Firewall', 'settle' ), Perdita_Firewall::SETTLE_PRIORITY );
	remove_action( 'init', array( 'Perdita_Firewall', 'settle_early' ), Perdita_Firewall::SETTLE_PRIORITY );
	remove_action( 'wp', array( 'Perdita_Firewall', 'settle' ), Perdita_Firewall::SETTLE_PRIORITY );
	remove_filter( 'rest_authentication_errors', array( 'Perdita_Firewall', 'settle_rest' ), Perdita_Firewall::REST_SETTLE_PRIORITY );
	return $verdict;
};
$spt_sqli = array( 'q' => "1' OR '1'='1" );
$spt_loop = array( 'REMOTE_ADDR' => '127.0.0.1' );

$spt_v = $spt_run( '/index.php/wp-cron.php', $spt_sqli, $spt_loop + array( 'SCRIPT_FILENAME' => ABSPATH . 'index.php' ) );
$ok( 'sqli-005' === $spt_v['rule'], 'firewall paths: a /wp-cron.php suffix on another script gets inspected (got ' . $spt_v['rule'] . ')' );
$spt_v = $spt_run( '/wp-cron.php', $spt_sqli, $spt_loop + array( 'SCRIPT_FILENAME' => ABSPATH . 'wp-cron.php' ) );
$ok( '' === (string) $spt_v['rule'], 'firewall paths: WordPress\'s own cron loopback still passes' );

foreach ( array( '/xmlrpc.php', '//xmlrpc.php', '/x/../xmlrpc.php', '/xmlrpc.php/', '/xmlrpc.php/x' ) as $spt_uri ) {
	$spt_v = $spt_run( $spt_uri );
	$ok( 'xmlrpc-001' === $spt_v['rule'], 'firewall paths: XML-RPC off covers ' . $spt_uri . ' (got ' . $spt_v['rule'] . ')' );
}
$spt_v = $spt_run( '/about-xmlrpc.php-in-wordpress/' );
$ok( '' === (string) $spt_v['rule'], 'firewall paths: a post named after xmlrpc.php still loads' );

$ok( '' === (string) $spt_run( '/wp-json/shop/v1', $spt_sqli )['rule'], 'firewall paths: an owner\'s exclusion works on its own path' );
$ok( 'sqli-005' === $spt_run( '/wp-json/shop/../index.php', $spt_sqli )['rule'], 'firewall paths: a path that climbs out with .. gets no exclusion' );
$ok( count( Perdita_Firewall::builtin_exclusions( '/wp-comments-post.php', array( 'SCRIPT_FILENAME' => ABSPATH . 'index.php' ) ) ) < count( Perdita_Firewall::builtin_exclusions( '/wp-comments-post.php', array( 'SCRIPT_FILENAME' => ABSPATH . 'wp-comments-post.php' ) ) ), 'firewall paths: the comment form\'s exclusions need the comment script' );

$ok( 'trav-005' === $spt_run( '/', array( 'file' => 'wp-config.php' ) )['rule'], 'firewall: a bare wp-config.php in a parameter is a match' );
$ok( '' === (string) $spt_run( '/', array( 'file' => 'config-notes.php' ) )['rule'], 'firewall: another file name is not' );

/* ---------- the log keeps room for blocks ---------- */

$spt_dir = trailingslashit( get_temp_dir() ) . 'spt-' . strtolower( wp_generate_password( 8, false ) ) . '/';
wp_mkdir_p( $spt_dir );
$spt_log   = $spt_dir . gmdate( 'Y-m-d' ) . '.log.php';
$spt_write = static function ( $action, $ip ) use ( $spt_dir, $spt_cfg ) {
	$cfg     = array_merge( $spt_cfg, array( 'log_dir' => $spt_dir ) );
	$verdict = array(
		'action'   => $action,
		'rule'     => 'sqli-005',
		'category' => 'sqli',
		'field'    => 'query:q',
		'match'    => 'x',
		'ip'       => $ip,
		'status'   => 403,
		'reason'   => '',
		'logged'   => array(),
	);
	return '' !== Perdita_Firewall::log( $cfg, $verdict, array( 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET' ) );
};
$spt_fill = static function ( $bytes ) use ( $spt_log ) {
	file_put_contents( $spt_log, "<?php exit; ?>\n" . str_repeat( str_repeat( 'x', 99 ) . "\n", (int) ceil( $bytes / 100 ) ) );
	clearstatcache();
};
$spt_fill( Perdita_Firewall::LOG_CAP + 1000 );
$ok( ! $spt_write( 'monitor', '203.0.113.9' ), 'firewall log: a full log takes no more monitored requests' );
$ok( $spt_write( 'block', '203.0.113.9' ), 'firewall log: a full log still records a block' );
$spt_n = 1;
while ( $spt_n < 60 && $spt_write( 'block', '203.0.113.9' ) ) {
	++$spt_n;
	clearstatcache();
}
$ok( Perdita_Firewall::LOG_REPEAT === $spt_n, 'firewall log: one address repeating one rule stops at ' . Perdita_Firewall::LOG_REPEAT . ' lines (got ' . $spt_n . ')' );
$ok( $spt_write( 'block', '203.0.113.10' ), 'firewall log: another address still gets its line' );
$spt_fill( Perdita_Firewall::LOG_CAP + Perdita_Firewall::LOG_RESERVE + 1000 );
$ok( ! $spt_write( 'block', '203.0.113.11' ), 'firewall log: the reserved space has its own end' );
array_map( 'unlink', array_filter( (array) glob( $spt_dir . '{,.}*', GLOB_BRACE ), 'is_file' ) );
rmdir( $spt_dir );

/* ---------- the lockout key ---------- */

$ok( Perdita_Security::record_key( '2001:db8:1:2::1' ) === Perdita_Security::record_key( '2001:db8:1:2:ffff::9' ) && Perdita_Security::record_key( '2001:db8:1:2::1' ) !== Perdita_Security::record_key( '2001:db8:1:3::1' ), 'security: one IPv6 /64 has one lockout key' );
$ok( Perdita_Security::TRANSIENT_PREFIX . md5( '203.0.113.9' ) === Perdita_Security::record_key( '203.0.113.9' ), 'security: an IPv4 address keeps the key it had' );

/* ---------- units per order ---------- */

$spt_sales   = new Perdita_Sales( perdita_core() );
$spt_product = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_PRODUCT, 'post_title' => 'Smoke capped mug', 'post_status' => 'publish' ) );
update_post_meta( $spt_product, '_perdita_sales_price', '10' );
update_post_meta( $spt_product, '_perdita_sales_type', 'physical' );
$spt_totals = new ReflectionMethod( 'Perdita_Sales', 'compute_totals' );
if ( PHP_VERSION_ID < 80100 ) {
	$spt_totals->setAccessible( true );
}
$spt_cap = static function () {
	return 3;
};
$spt_qty = static function () use ( $spt_totals, $spt_sales, $spt_product ) {
	$t = $spt_totals->invoke( $spt_sales, array( $spt_product => 50 ) );
	return array( (int) $t['lines'][0]['qty'], (float) $t['subtotal'] );
};
$ok( 0 === Perdita_Sales::defaults()['max_per_order'], 'sales: units per order has no limit until the owner sets one' );
$ok( array( 50, 500.0 ) === $spt_qty(), 'sales: with no limit an order keeps its quantity' );
add_filter( 'perdita_sales_max_per_order', $spt_cap );
$ok( array( 3, 30.0 ) === $spt_qty(), 'sales: with a limit of 3, an order for 50 holds and charges 3' );
update_post_meta( $spt_product, '_perdita_sales_type', 'digital' );
$ok( 50 === $spt_qty()[0], 'sales: the limit is for physical products only' );
remove_filter( 'perdita_sales_max_per_order', $spt_cap );

/* ---------- a paid order whose downloads another plugin refuses ---------- */

$spt_order = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_ORDER, 'post_title' => 'Smoke refused order', 'post_status' => 'publish' ) );
update_post_meta( $spt_order, '_perdita_sales_status', 'paid' );
$spt_stream = new ReflectionMethod( 'Perdita_Sales', 'stream_download' );
if ( PHP_VERSION_ID < 80100 ) {
	$spt_stream->setAccessible( true );
}
$spt_get = static function () use ( $spt_stream, $spt_sales, $spt_order, $spt_product ) {
	$exp = time() + 600;
	$res = $spt_stream->invoke( $spt_sales, $spt_order, $spt_product, 0, $exp, Perdita_Sales::download_token( $spt_order, $spt_product, 0, $exp ) );
	return is_wp_error( $res ) ? $res->get_error_code() : 'other';
};
$ok( 'denied' === $spt_get(), 'sales: an order without the product downloads nothing, as before' );
add_filter( 'perdita_sales_download_allowed', '__return_false' );
$ok( 'refused' === $spt_get(), 'sales: perdita_sales_download_allowed can refuse a paid order' );
remove_filter( 'perdita_sales_download_allowed', '__return_false' );
wp_delete_post( $spt_order, true );
wp_delete_post( $spt_product, true );

/* ---------- a folder above the web root ---------- */

$spt_site = is_multisite() ? 'site-' . get_current_blog_id() . '/' : '';
$ok( '/srv/private/' . $spt_site === Perdita_Backups::private_base( '/srv/private' ), 'backups: PERDITA_PRIVATE_DIR moves the folder' );
$ok( '' === Perdita_Backups::private_base( 'private' ) && '' === Perdita_Backups::private_base( '' ) && '' === Perdita_Backups::private_base( true ), 'backups: a relative or empty PERDITA_PRIVATE_DIR is ignored' );
