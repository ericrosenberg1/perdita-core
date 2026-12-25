<?php
/**
 * Perdita Core smoke tests: code rewritten so Plugin Check passes with no
 * ignore comment.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable -- a test file.
echo "\n--- strict Plugin Check rewrites (tests/smoke-wporg-strict.php) ---\n";
global $wpdb;

/* One lock for the batch switch and the OAuth store ------------------------ */
$wst_l   = 'perdita_smoke_strict_lock';
$wst_row = static function () use ( $wpdb, $wst_l ) {
	return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $wst_l ) );
};
Perdita_Core::drop_lock( $wst_l );
$ok( Perdita_Core::take_lock( $wst_l, 60 ) && ! Perdita_Core::take_lock( $wst_l, 60 ), 'strict: a second request can\'t take a lock in use' );
Perdita_Core::drop_lock( $wst_l, time() - 500 );
$ok( null !== $wst_row(), 'strict: dropping an old lock leaves a newer one alone' );
Perdita_Core::drop_lock( $wst_l );
$ok( null === $wst_row(), 'strict: drop_lock() deletes the row' );
$wpdb->insert( $wpdb->options, array( 'option_name' => $wst_l, 'option_value' => (string) ( time() - 61 ), 'autoload' => 'off' ) );
$ok( Perdita_Core::take_lock( $wst_l, 60 ) && (int) $wst_row() >= time() - 5, 'strict: a lock a dead request left behind is taken over' );
Perdita_Core::drop_lock( $wst_l );

/* llms.txt is escaped as it prints ----------------------------------------- */
$wst_md = static function ( $text ) {
	ob_start();
	Perdita_SEO_LLMs::print_markdown( $text );
	return ob_get_clean();
};
$ok( "# A &amp; B\n\n> It's 5 &gt; 4\n- [x](https://e.test/?a=1&amp;b=2): \"q\"\n" === $wst_md( "# A & B\n\n> It's 5 > 4\n- [x](https://e.test/?a=1&b=2): \"q\"\n" ), 'strict: llms.txt keeps its Markdown, with & and > escaped' );
$ok( "&lt;script&gt;x&lt;/script&gt; a &lt; b" === $wst_md( '<script>x</script> a < b' ), 'strict: a tag in llms.txt prints as text, nothing dropped' );

/* The revenue total ------------------------------------------------------- */
require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';
$wst_a     = Perdita_Sales::revenue_report( 30 );
$wst_all   = Perdita_Sales::revenue_report( 0 );
$wst_order = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_ORDER, 'post_status' => 'publish', 'post_title' => 'strict' ) );
update_post_meta( $wst_order, '_perdita_sales_total', '12.50' );
update_post_meta( $wst_order, '_perdita_sales_paid_at', current_time( 'mysql' ) );
update_post_meta( $wst_order, '_perdita_sales_status', 'paid' );
$wst_b = Perdita_Sales::revenue_report( 30 );
$ok( $wst_a['count'] + 1 === $wst_b['count'] && abs( $wst_b['revenue'] - $wst_a['revenue'] - 12.5 ) < 0.001, 'strict: a paid order shows in the revenue total at once' );
$wst_q = $wpdb->num_queries;
$ok( $wst_b === Perdita_Sales::revenue_report( 30 ) && $wst_q === $wpdb->num_queries, 'strict: a second read of the total runs no query' );
update_post_meta( $wst_order, '_perdita_sales_status', 'refunded' );
$ok( $wst_all['count'] === Perdita_Sales::revenue_report( 0 )['count'], 'strict: a refund leaves the total at once' );
wp_delete_post( $wst_order, true );

/* Contact Form 7's forms with that plugin off ------------------------------- */
require_once PERDITA_CORE_DIR . 'inc/switch/sources/class-perdita-switch-source-contact-form-7.php';
if ( ! post_type_exists( 'wpcf7_contact_form' ) ) {
	$wst_n = count( Perdita_Switch_Source_Contact_Form_7::forms() );
	$wpdb->insert( $wpdb->posts, array( 'post_type' => 'wpcf7_contact_form', 'post_status' => 'publish', 'post_title' => 'Strict form', 'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
	$wst_id = (int) $wpdb->insert_id;
	wp_cache_set_posts_last_changed();
	$wst_f = Perdita_Switch_Source_Contact_Form_7::forms();
	$ok( $wst_n + 1 === count( $wst_f ) && in_array( 'Strict form', wp_list_pluck( $wst_f, 'post_title' ), true ), 'strict: Contact Form 7 forms are found while its post type isn\'t registered' );
	$wpdb->delete( $wpdb->posts, array( 'ID' => $wst_id ) );
	wp_cache_set_posts_last_changed();
}
unset( $wst_l, $wst_row, $wst_md, $wst_a, $wst_all, $wst_order, $wst_b, $wst_q, $wst_n, $wst_id, $wst_f );
// phpcs:enable
