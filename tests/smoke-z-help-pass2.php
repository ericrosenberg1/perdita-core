<?php
/**
 * Perdita Core smoke tests: bugs the 2026-12-03 help pass 2 found (handoff A221).
 *
 * (a) Breadcrumbs "Show the trail on the front page too" printed nothing on
 *     page 1, because the trail there is Home alone and render() dropped
 *     every trail under 2 items.
 * (b) The SEO screens' other-plugin notice listed Yoast, AIOSEO, and Rank
 *     Math, while the check also stands down for SEOPress.
 * (d) The PageSpeed screen said a reload won't rerun the test, and after the
 *     6-hour cache ran out, opening the screen called the API.
 * (f) Related posts lists stayed stale until each older post was edited.
 * (k) The Store menu showed two items named Store, the product list and
 *     the settings.
 *
 * The "z" in the name runs this file after smoke-perf.php, which checks that
 * a page view never loads an admin class. This file loads three of them.
 *
 * Loaded by tests/smoke.php.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- help pass 2 (tests/smoke-z-help-pass2.php) ---\n";

$hp2_user = get_current_user_id();
$hp2_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) ( $hp2_admins[0] ?? 1 ) );

/* (a) Breadcrumbs on the front page -------------------------------- */

require_once PERDITA_CORE_DIR . 'inc/modules/breadcrumbs/class-perdita-breadcrumbs.php';
$hp2_bc_opt   = get_option( Perdita_Breadcrumbs::OPTION );
$hp2_sof      = get_option( 'show_on_front' );
$hp2_q        = $GLOBALS['wp_query'];
$hp2_tq       = $GLOBALS['wp_the_query'];
update_option( 'show_on_front', 'posts' );
delete_option( Perdita_Breadcrumbs::OPTION );
$GLOBALS['wp_query']     = new WP_Query( array( 'posts_per_page' => 1 ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test stands in a front-page query, restored below.
$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
$ok( is_front_page() && 1 === count( Perdita_Breadcrumbs::trail() ), 'help pass 2 (a): page 1 of the front page has a one-item trail (the case the bug hid)' );
$ok( '' === Perdita_Breadcrumbs::render(), 'help pass 2 (a): with the front page box unticked, the front page prints no trail' );
$hp2_html = Perdita_Breadcrumbs::render( array( 'show_on_front' => true ) );
$ok( false !== strpos( $hp2_html, '<nav class="perdita-breadcrumbs"' ) && false !== strpos( $hp2_html, 'aria-current="page"' ) && false === strpos( $hp2_html, '<a ' ), 'help pass 2 (a): with "Show the trail on the front page too" ticked, page 1 prints the Home item as the current page' );
$hp2_html = Perdita_Breadcrumbs::render( array( 'show_on_front' => true, 'show_current' => false ) );
$ok( false !== strpos( $hp2_html, 'aria-current="page"' ), 'help pass 2 (a): hiding the current item never empties the front page trail' );
$GLOBALS['wp_query']     = $hp2_q; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
$GLOBALS['wp_the_query'] = $hp2_tq; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
update_option( 'show_on_front', $hp2_sof );
if ( false === $hp2_bc_opt ) {
	delete_option( Perdita_Breadcrumbs::OPTION );
} else {
	update_option( Perdita_Breadcrumbs::OPTION, $hp2_bc_opt );
}

/* (b) The other-SEO-plugin notice names the plugin found ----------- */

require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-admin.php';
$hp2_only = function ( $constant ) {
	return function ( $name ) use ( $constant ) {
		return $name === $constant;
	};
};
$ok( 'SEOPress' === Perdita_SEO::other_seo_name( $hp2_only( 'SEOPRESS_VERSION' ) ), 'help pass 2 (b): the check names SEOPress when SEOPress is the plugin it found' );
$ok( 'Rank Math' === Perdita_SEO::other_seo_name( $hp2_only( 'RANK_MATH_VERSION' ) ) && 'Yoast SEO' === Perdita_SEO::other_seo_name( $hp2_only( 'WPSEO_VERSION' ) ) && 'All in One SEO' === Perdita_SEO::other_seo_name( $hp2_only( 'AIOSEO_VERSION' ) ), 'help pass 2 (b): the check names Rank Math, Yoast SEO, and All in One SEO the same way' );
$ok( '' === Perdita_SEO::other_seo_name( '__return_false' ), 'help pass 2 (b): no other SEO plugin, no name' );
$ok( Perdita_SEO::other_seo_active() === ( '' !== Perdita_SEO::other_seo_name() ), 'help pass 2 (b): other_seo_active() and the name always agree' );
$hp2_notice = Perdita_SEO_Admin::other_seo_notice( 'SEOPress' );
$ok( 0 === strpos( $hp2_notice, 'SEOPress is active' ) && false !== strpos( $hp2_notice, 'Switch to Perdita' ), 'help pass 2 (b): the notice opens with the plugin it found and points SEOPress at Switch to Perdita' );
$hp2_src = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/class-perdita-seo-admin.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading this plugin's own file.
$ok( false === strpos( $hp2_src, 'Yoast, AIOSEO, or Rank Math' ), 'help pass 2 (b): the old three-plugin list is gone from the SEO screens' );

/* (d) PageSpeed: opening the screen never calls the API ------------ */

require_once PERDITA_CORE_DIR . 'inc/modules/pagespeed/class-perdita-pagespeed.php';
require_once PERDITA_CORE_DIR . 'inc/modules/pagespeed/class-perdita-pagespeed-admin.php';
$hp2_ps_opt = get_option( Perdita_Pagespeed::OPTION );
update_option( Perdita_Pagespeed::OPTION, Perdita_Pagespeed::sanitize( array( 'api_key' => 'AIza-smoke-psi-key' ), '' ) );
Perdita_Pagespeed::clear_cache();
$hp2_calls = 0;
$hp2_http  = function ( $pre, $args, $url ) use ( &$hp2_calls ) {
	if ( 0 === strpos( $url, Perdita_Pagespeed::API_URL ) ) {
		$hp2_calls++;
		return new WP_Error( 'smoke', 'blocked by the smoke test' );
	}
	return $pre;
};
add_filter( 'pre_http_request', $hp2_http, 10, 3 );
$hp2_admin = ( new ReflectionClass( 'Perdita_Pagespeed_Admin' ) )->newInstanceWithoutConstructor();
ob_start();
$hp2_admin->render();
$hp2_page = (string) ob_get_clean();
$ok( 0 === $hp2_calls, 'help pass 2 (d): opening the PageSpeed screen with an empty cache makes no API call (made ' . $hp2_calls . ')' );
$ok( false !== strpos( $hp2_page, 'Opening this page never runs a test' ) && false !== strpos( $hp2_page, 'No result from the last 6 hours' ), 'help pass 2 (d): the screen says a page load never runs a test, and asks for Run test now when the cache is empty' );
$ok( null === Perdita_Pagespeed::cached_result( 'mobile' ), 'help pass 2 (d): cached_result() is null with nothing stored' );
remove_filter( 'pre_http_request', $hp2_http, 10 );
Perdita_Pagespeed::clear_cache();
if ( false === $hp2_ps_opt ) {
	delete_option( Perdita_Pagespeed::OPTION );
} else {
	update_option( Perdita_Pagespeed::OPTION, $hp2_ps_opt );
}

/* (f) Related posts rebuild after another post publishes ----------- */

require_once PERDITA_CORE_DIR . 'inc/modules/related-posts/class-perdita-related-posts.php';
$hp2_hooked = array();
foreach ( array( 'transition_post_status' => array( 'on_transition', 3 ), 'set_object_terms' => array( 'on_terms_changed', 6 ) ) as $hp2_hook => $hp2_def ) {
	if ( false === has_action( $hp2_hook, array( 'Perdita_Related_Posts', $hp2_def[0] ) ) ) {
		add_action( $hp2_hook, array( 'Perdita_Related_Posts', $hp2_def[0] ), 10, $hp2_def[1] );
		$hp2_hooked[ $hp2_hook ] = $hp2_def[0];
	}
}
$hp2_gen_opt = get_option( Perdita_Related_Posts::GENERATION_OPTION );
$hp2_cat     = wp_insert_term( 'Perdita HP2 related ' . wp_rand(), 'category' );
$hp2_cat     = is_array( $hp2_cat ) ? (int) $hp2_cat['term_id'] : 0;
$hp2_a       = wp_insert_post( array( 'post_title' => 'HP2 related A', 'post_status' => 'publish', 'post_category' => array( $hp2_cat ), 'post_date' => '2020-01-01 10:00:00' ) );
$hp2_b       = wp_insert_post( array( 'post_title' => 'HP2 related B', 'post_status' => 'publish', 'post_category' => array( $hp2_cat ), 'post_date' => '2020-01-02 10:00:00' ) );
$hp2_rp      = ( new ReflectionClass( 'Perdita_Related_Posts' ) )->newInstanceWithoutConstructor();
$hp2_find    = new ReflectionMethod( 'Perdita_Related_Posts', 'find_related' );
if ( PHP_VERSION_ID < 80100 ) {
	$hp2_find->setAccessible( true );
}
$hp2_ids = wp_list_pluck( $hp2_find->invoke( $hp2_rp, $hp2_a, 1, 'category' ), 'ID' );
$ok( array( $hp2_b ) === array_map( 'intval', $hp2_ids ), 'help pass 2 (f): A\'s list holds B, the one other post in its category' );
$hp2_c   = wp_insert_post( array( 'post_title' => 'HP2 related C', 'post_status' => 'publish', 'post_category' => array( $hp2_cat ), 'post_date' => '2020-01-03 10:00:00' ) );
$hp2_ids = wp_list_pluck( $hp2_find->invoke( $hp2_rp, $hp2_a, 1, 'category' ), 'ID' );
$ok( array( $hp2_c ) === array_map( 'intval', $hp2_ids ), 'help pass 2 (f): after C publishes in the same category, A\'s list shows C without A being edited' );
wp_update_post( array( 'ID' => $hp2_c, 'post_status' => 'draft' ) );
$hp2_ids = wp_list_pluck( $hp2_find->invoke( $hp2_rp, $hp2_a, 1, 'category' ), 'ID' );
$ok( array( $hp2_b ) === array_map( 'intval', $hp2_ids ), 'help pass 2 (f): after C goes back to draft, A\'s list fills with B again instead of showing one card fewer' );
$hp2_gen = Perdita_Related_Posts::generation();
wp_update_post( array( 'ID' => $hp2_b, 'post_content' => 'An ordinary edit.' ) );
$ok( $hp2_gen === Perdita_Related_Posts::generation(), 'help pass 2 (f): an ordinary edit to a published post keeps every cached list (no generation bump)' );
wp_set_post_tags( $hp2_b, 'hp2-new-tag', true );
$ok( $hp2_gen + 1 === Perdita_Related_Posts::generation(), 'help pass 2 (f): a new tag on a published post makes every list rebuild' );
$hp2_key = new ReflectionMethod( 'Perdita_Related_Posts', 'cache_key' );
if ( PHP_VERSION_ID < 80100 ) {
	$hp2_key->setAccessible( true );
}
$hp2_meta_key = $hp2_key->invoke( null );
update_post_meta( $hp2_a, $hp2_meta_key, array( 999999 ) );
$hp2_ids = wp_list_pluck( $hp2_find->invoke( $hp2_rp, $hp2_a, 1, 'category' ), 'ID' );
$hp2_now = get_post_meta( $hp2_a, $hp2_meta_key, true );
$ok( array( $hp2_b ) === array_map( 'intval', $hp2_ids ) && is_array( $hp2_now ) && isset( $hp2_now['gen'] ), 'help pass 2 (f): a list cached by an older Core (a plain id list) rebuilds in place' );
foreach ( array( $hp2_a, $hp2_b, $hp2_c ) as $hp2_id ) {
	wp_delete_post( $hp2_id, true );
}
if ( $hp2_cat ) {
	wp_delete_term( $hp2_cat, 'category' );
}
foreach ( $hp2_hooked as $hp2_hook => $hp2_cb ) {
	remove_action( $hp2_hook, array( 'Perdita_Related_Posts', $hp2_cb ), 10 );
}
if ( false === $hp2_gen_opt ) {
	delete_option( Perdita_Related_Posts::GENERATION_OPTION );
} else {
	update_option( Perdita_Related_Posts::GENERATION_OPTION, $hp2_gen_opt );
}

/* (k) One Store item per screen in the Store menu ------------------ */

require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';
require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales-admin.php';
$hp2_registered = post_type_exists( Perdita_Sales::CPT_PRODUCT );
if ( ! $hp2_registered ) {
	( new ReflectionClass( 'Perdita_Sales' ) )->newInstanceWithoutConstructor()->register_cpts();
}
$hp2_labels = get_post_type_object( Perdita_Sales::CPT_PRODUCT )->labels;
$ok( 'Store' === $hp2_labels->menu_name && 'Products' === $hp2_labels->all_items, 'help pass 2 (k): the Store menu\'s product list reads Products, not a second Store' );
if ( ! $hp2_registered ) {
	unregister_post_type( Perdita_Sales::CPT_PRODUCT );
	unregister_post_type( Perdita_Sales::CPT_ORDER );
}
global $submenu;
$hp2_parent  = 'edit.php?post_type=' . Perdita_Sales::CPT_PRODUCT;
$hp2_before  = $submenu[ $hp2_parent ] ?? null;
( new ReflectionClass( 'Perdita_Sales_Admin' ) )->newInstanceWithoutConstructor()->menu();
$hp2_titles = wp_list_pluck( (array) ( $submenu[ $hp2_parent ] ?? array() ), 0 );
$ok( in_array( 'Settings', $hp2_titles, true ) && ! in_array( 'Store', $hp2_titles, true ), 'help pass 2 (k): the settings item reads Settings (items: ' . implode( ', ', $hp2_titles ) . ')' );
if ( null === $hp2_before ) {
	unset( $submenu[ $hp2_parent ] );
} else {
	$submenu[ $hp2_parent ] = $hp2_before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restore.
}

wp_set_current_user( $hp2_user );
unset( $hp2_user, $hp2_admins, $hp2_bc_opt, $hp2_sof, $hp2_q, $hp2_tq, $hp2_html, $hp2_only, $hp2_notice, $hp2_src, $hp2_ps_opt, $hp2_calls, $hp2_http, $hp2_admin, $hp2_page, $hp2_hooked, $hp2_hook, $hp2_def, $hp2_gen_opt, $hp2_cat, $hp2_a, $hp2_b, $hp2_c, $hp2_rp, $hp2_find, $hp2_ids, $hp2_key, $hp2_meta_key, $hp2_now, $hp2_gen, $hp2_id, $hp2_cb, $hp2_registered, $hp2_labels, $hp2_parent, $hp2_before, $hp2_titles );
