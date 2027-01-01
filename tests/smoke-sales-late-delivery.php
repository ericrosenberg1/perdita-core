<?php
/**
 * Perdita Core smoke tests: an order is dated when the customer paid, not
 * when Stripe's delivery got through.
 *
 * A fragment of tests/smoke.php (shares $ok, $pass, and $fail). Each case
 * signs an event with a real HMAC and sends it to the webhook handler.
 *
 * Regression (2027-01-01): Stripe retries a delivery for days, and we dated
 * the payment on arrival, so a December 31 sale counted in January.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';

$sld_orig     = get_option( Perdita_Sales::OPTION, null );
$sld_secret   = 'whsec_smoke_' . wp_generate_password( 12, false );
$sld_settings = Perdita_Sales::settings();

$sld_settings['webhook_secret'] = Perdita_Crypto::encrypt( $sld_secret );
update_option( Perdita_Sales::OPTION, $sld_settings );
$sld_sales = new Perdita_Sales( perdita_core() );
$sld_zone  = static function () {
	return 'America/Los_Angeles';
};
add_filter( 'pre_option_timezone_string', $sld_zone );
add_filter( 'pre_wp_mail', '__return_true', 1 );

$sld_ids  = array();
$sld_made = '2025-12-31 23:40:00';
$sld_pay  = static function ( $type, array $extra ) use ( $sld_sales, $sld_secret, $sld_made, &$sld_ids ) {
	$id        = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_ORDER, 'post_status' => 'publish', 'post_title' => 'Smoke late delivery' ) );
	$sld_ids[] = $id;
	update_post_meta( $id, '_perdita_sales_status', 'pending' );
	update_post_meta( $id, '_perdita_sales_total', 10 );
	update_post_meta( $id, '_perdita_sales_created', $sld_made );
	update_post_meta( $id, '_perdita_sales_session_id', 'cs_smoke_late_' . $id );
	$payload = wp_json_encode(
		array_merge(
			array(
				'id'   => 'evt_smoke_late_' . $id,
				'type' => $type,
				'data' => array( 'object' => array( 'id' => 'cs_smoke_late_' . $id, 'client_reference_id' => (string) $id, 'payment_status' => 'paid' ) ),
			),
			$extra
		)
	);
	$t       = time();
	$req     = new WP_REST_Request( 'POST', '/perdita/v1/sales/webhook' );
	$req->set_body( $payload );
	$req->set_header( 'stripe_signature', 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $payload, $sld_secret ) );
	$sld_sales->handle_webhook( $req );
	return $id;
};

$sld_before = Perdita_Sales::revenue_report( 30 )['count'];
// 2026-01-01 07:50 UTC is 11:50 PM on December 31 in Los Angeles.
foreach ( array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded' ) as $sld_type ) {
	$sld_id = $sld_pay( $sld_type, array( 'created' => gmmktime( 7, 50, 0, 1, 1, 2026 ) ) );
	$ok( '2025-12-31 23:50:00' === get_post_meta( $sld_id, '_perdita_sales_paid_at', true ), 'late delivery: ' . $sld_type . ' keeps the payment time, in site time' );
	$ok( 'paid' === get_post_meta( $sld_id, '_perdita_sales_status', true ) && $sld_made === get_post_meta( $sld_id, '_perdita_sales_created', true ), 'late delivery: ' . $sld_type . ' leaves the order\'s own creation date alone' );
}
$ok( $sld_before === Perdita_Sales::revenue_report( 30 )['count'], 'late delivery: a payment from a year ago stays out of the 30-day revenue' );

foreach ( array( 'missing' => array(), 'zero' => array( 'created' => 0 ), 'text' => array( 'created' => 'soon' ), 'list' => array( 'created' => array( 1 ) ), 'future' => array( 'created' => time() + DAY_IN_SECONDS ) ) as $sld_case => $sld_extra ) {
	$sld_from = current_time( 'mysql' );
	$sld_got  = (string) get_post_meta( $sld_pay( 'checkout.session.completed', $sld_extra ), '_perdita_sales_paid_at', true );
	$ok( $sld_got >= $sld_from && $sld_got <= current_time( 'mysql' ), 'late delivery: an event with a ' . $sld_case . ' time dates the payment now' );
}

foreach ( $sld_ids as $sld_id ) {
	wp_delete_post( $sld_id, true );
}
remove_filter( 'pre_wp_mail', '__return_true', 1 );
remove_filter( 'pre_option_timezone_string', $sld_zone );
if ( null === $sld_orig ) {
	delete_option( Perdita_Sales::OPTION );
} else {
	update_option( Perdita_Sales::OPTION, $sld_orig );
}
