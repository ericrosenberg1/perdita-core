<?php
/**
 * Perdita Core smoke tests: the limit on one visitor's open checkouts.
 *
 * Loaded by tests/smoke.php. Checkout reserves stock before payment. Before
 * 2026-12-29 a visitor could start any number of checkouts, pay for none, and
 * hold the stock behind all of them.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- sales: open checkout limit (tests/smoke-sales-open-checkouts.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';

$ok( '203.0.113.9' === Perdita_Client_IP::bucket( '203.0.113.9' ), 'client ip: an IPv4 address is its own bucket' );
$ok( Perdita_Client_IP::bucket( '2001:db8:1:2::1' ) === Perdita_Client_IP::bucket( '2001:db8:1:2:ffff::9' ), 'client ip: one IPv6 /64 is one bucket' );
$ok( Perdita_Client_IP::bucket( '2001:db8:1:2::1' ) !== Perdita_Client_IP::bucket( '2001:db8:1:3::1' ), 'client ip: two /64s are two buckets' );
$ok( '203.0.113.9' === Perdita_Client_IP::bucket( '::ffff:203.0.113.9' ), 'client ip: an IPv4-mapped address counts as its IPv4 address' );

$soc_server = $_SERVER;
unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
$soc_cap    = static function () {
	return 2;
};
$soc_orders = array();
$soc_order  = static function ( $age = 0 ) use ( &$soc_orders ) {
	$gmt = gmdate( 'Y-m-d H:i:s', time() - $age );
	$id  = wp_insert_post(
		array(
			'post_type'     => Perdita_Sales::CPT_ORDER,
			'post_status'   => 'publish',
			'post_title'    => 'Smoke open checkout',
			'post_date'     => get_date_from_gmt( $gmt ),
			'post_date_gmt' => $gmt,
		)
	);
	update_post_meta( $id, '_perdita_sales_status', 'pending' );
	Perdita_Sales::assign_checkout_slot( $id );
	$soc_orders[] = $id;
	return $id;
};
add_filter( 'perdita_sales_open_checkout_limit', $soc_cap );

$ok( Perdita_Sales::claim_checkout_slot(), 'sales holds: a first checkout starts' );
$soc_a = $soc_order();
$ok( Perdita_Sales::claim_checkout_slot(), 'sales holds: a second checkout starts under a limit of 2' );
$soc_b = $soc_order();
$ok( ! Perdita_Sales::claim_checkout_slot(), 'sales holds: a third open checkout is refused' );
$ok( false === strpos( (string) get_post_meta( $soc_a, Perdita_Sales::META_CLIENT, true ), $_SERVER['REMOTE_ADDR'] ), 'sales holds: the order keeps a hash, never the address' );

$soc_home = $_SERVER['REMOTE_ADDR'];
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
$ok( Perdita_Sales::claim_checkout_slot(), 'sales holds: another visitor can still check out' );
$soc_order( 0 );
$_SERVER['REMOTE_ADDR'] = $soc_home;

update_post_meta( $soc_a, '_perdita_sales_status', 'paid' );
$ok( Perdita_Sales::claim_checkout_slot(), 'sales holds: a paid order stops counting' );
$soc_old = $soc_order( Perdita_Sales::CHECKOUT_TTL + 60 );
$ok( Perdita_Sales::claim_checkout_slot(), 'sales holds: a checkout past its hold time stops counting' );
$soc_c = $soc_order();
$ok( ! Perdita_Sales::claim_checkout_slot(), 'sales holds: two live checkouts reach the limit again' );
Perdita_Sales::free_checkout_slot( $soc_c );
$ok( Perdita_Sales::claim_checkout_slot(), 'sales holds: a checkout that never reached Stripe stops counting' );
Perdita_Sales::assign_checkout_slot( $soc_c );
remove_filter( 'perdita_sales_open_checkout_limit', $soc_cap );

// The checkout handler itself refuses at the limit, before it takes stock.
$soc_product = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_PRODUCT, 'post_title' => 'Smoke held mug', 'post_status' => 'publish' ) );
update_post_meta( $soc_product, '_perdita_sales_price', '10' );
update_post_meta( $soc_product, '_perdita_sales_type', 'physical' );
update_post_meta( $soc_product, '_perdita_sales_stock', 5 );
$soc_cart_id = md5( 'soc' . wp_rand() );
$soc_cookie  = $_COOKIE;
$soc_post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
$soc_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$soc_sales   = new Perdita_Sales( perdita_core() );
$soc_get_id  = new ReflectionMethod( 'Perdita_Sales', 'cart_transient' );
if ( PHP_VERSION_ID < 80100 ) {
	$soc_get_id->setAccessible( true );
}
$_COOKIE[ Perdita_Sales::COOKIE ] = $soc_cart_id;
set_transient( $soc_get_id->invoke( $soc_sales, $soc_cart_id ), array( $soc_product => 5 ), HOUR_IN_SECONDS );
$_REQUEST['_wpnonce'] = wp_create_nonce( 'perdita_sales_checkout' );
$_POST                = array(
	'email'         => 'buyer@example.test',
	'ship_line1'    => '1 Main St',
	'ship_city'     => 'Ventura',
	'ship_postcode' => '93001',
);
$soc_die = static function () {
	return static function ( $message ) {
		throw new Exception( is_string( $message ) ? $message : 'error' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	};
};
$soc_run = static function () use ( $soc_sales ) {
	try {
		$soc_sales->handle_checkout_post();
	} catch ( Exception $e ) {
		return $e->getMessage();
	}
	return 'returned';
};
$soc_one = static function () {
	return 1;
};
$soc_http = static function () {
	return new WP_Error( 'offline', 'offline' );
};
add_filter( 'wp_die_handler', $soc_die, 99999 );
add_filter( 'pre_http_request', $soc_http );
$ok( ! empty( $soc_sales->get_cart() ), 'sales holds: the test cart has the product' );
add_filter( 'perdita_sales_open_checkout_limit', $soc_one );
$ok( esc_html( Perdita_Sales::checkout_limit_message() ) === $soc_run(), 'sales holds: the checkout handler refuses a visitor at the limit' );
$ok( 5 === (int) get_post_meta( $soc_product, '_perdita_sales_stock', true ), 'sales holds: a refused checkout takes no stock' );
remove_filter( 'perdita_sales_open_checkout_limit', $soc_one );
$soc_msg = $soc_run();
$ok( esc_html( Perdita_Sales::checkout_limit_message() ) !== $soc_msg && 'returned' !== $soc_msg, 'sales holds: under the default limit the same checkout goes on to Stripe' );
wp_cache_delete( $soc_product, 'post_meta' );
$ok( 5 === (int) get_post_meta( $soc_product, '_perdita_sales_stock', true ), 'sales holds: the stock comes back when Stripe is unreachable' );
remove_filter( 'wp_die_handler', $soc_die, 99999 );
remove_filter( 'pre_http_request', $soc_http );
$ok( Perdita_Sales::CHECKOUT_TTL > 30 * MINUTE_IN_SECONDS && Perdita_Sales::CHECKOUT_TTL < HOUR_IN_SECONDS, 'sales holds: an unpaid checkout holds stock for under an hour and over the 30 minutes Stripe requires' );

$soc_left = get_posts( array( 'post_type' => Perdita_Sales::CPT_ORDER, 'post_status' => 'any', 'numberposts' => 5, 'fields' => 'ids', 'meta_key' => '_perdita_sales_email', 'meta_value' => 'buyer@example.test' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
foreach ( array_merge( $soc_orders, $soc_left, array( $soc_product ) ) as $soc_id ) {
	wp_delete_post( $soc_id, true );
}
delete_transient( $soc_get_id->invoke( $soc_sales, $soc_cart_id ) );
$_COOKIE  = $soc_cookie;
$_POST    = $soc_post;
$_REQUEST = $soc_request;
$_SERVER  = $soc_server;
