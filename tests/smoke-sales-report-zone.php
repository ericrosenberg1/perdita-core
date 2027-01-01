<?php
/**
 * Perdita Core smoke tests: the "last N days" revenue report reads its cutoff
 * in the site's time zone, the zone _perdita_sales_paid_at is stored in.
 *
 * A fragment of tests/smoke.php (shares $ok, $pass, and $fail).
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Perdita_Sales' ) ) {
	require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';
}

foreach ( array( 'America/Los_Angeles', 'Asia/Tokyo' ) as $srz_zone ) {
	$srz_filter = static function () use ( $srz_zone ) {
		return $srz_zone;
	};
	add_filter( 'pre_option_timezone_string', $srz_filter );
	$srz_before = Perdita_Sales::revenue_report( 1 )['count'];
	$srz_ids    = array();
	foreach ( array( 23, 25 ) as $srz_hours ) {
		$srz_id = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_ORDER, 'post_title' => 'Smoke report zone', 'post_status' => 'publish' ) );
		update_post_meta( $srz_id, '_perdita_sales_status', 'paid' );
		update_post_meta( $srz_id, '_perdita_sales_total', 10 );
		update_post_meta( $srz_id, '_perdita_sales_paid_at', wp_date( 'Y-m-d H:i:s', time() - $srz_hours * HOUR_IN_SECONDS ) );
		$srz_ids[] = $srz_id;
	}
	$ok( $srz_before + 1 === Perdita_Sales::revenue_report( 1 )['count'], 'sales report: the last day counts an order paid 23 hours ago and not one paid 25 hours ago, in ' . $srz_zone );
	remove_filter( 'pre_option_timezone_string', $srz_filter );
	foreach ( $srz_ids as $srz_id ) {
		wp_delete_post( $srz_id, true );
	}
}
unset( $srz_zone, $srz_filter, $srz_before, $srz_ids, $srz_hours, $srz_id );
