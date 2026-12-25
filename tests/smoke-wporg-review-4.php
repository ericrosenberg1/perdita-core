<?php
/**
 * Checks from the full pass before the fourth wordpress.org submission.
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope, so $ok() and the counters are the ones
 * defined there. Every option, user, and post goes back at the end.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- test fixtures.

$__r4_user_was = get_current_user_id();
$__r4_was      = array( $_GET, $_POST, $_REQUEST, $_SERVER );
$__r4_die      = static function () {
	return static function ( $message ) {
		throw new RuntimeException( 'die:' . ( is_scalar( $message ) ? $message : '' ) );
	};
};
$__r4_redirect = static function ( $to ) {
	throw new RuntimeException( 'redirect:' . $to );
};
add_filter( 'wp_die_handler', $__r4_die, 99999 );
add_filter( 'wp_redirect', $__r4_redirect, 1 );
$__r4_run = static function ( $fn ) {
	$level = ob_get_level();
	ob_start();
	try {
		$fn();
		$out = 'returned';
	} catch ( RuntimeException $e ) {
		$out = $e->getMessage();
	}
	while ( ob_get_level() > $level ) {
		ob_end_clean();
	}
	return $out;
};
// A name of its own each run: one a stopped run left behind would make this
// a WP_Error, and (int) of that is user 1.
$__r4_admin = wp_insert_user( array( 'user_login' => 'perdita_r4_' . strtolower( wp_generate_password( 8, false ) ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
if ( is_wp_error( $__r4_admin ) ) {
	throw new RuntimeException( $__r4_admin->get_error_message() );
}
if ( is_multisite() ) {
	grant_super_admin( $__r4_admin ); // A network keeps the file editors for super admins, and one passes every user_has_cap filter, so this ends below.
}
wp_set_current_user( $__r4_admin );

/* ---------- the file editors ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
$__r4_sec = ( new ReflectionClass( 'Perdita_Security' ) )->newInstanceWithoutConstructor();
$__r4_had = current_user_can( 'edit_plugins' );
add_filter( 'map_meta_cap', array( $__r4_sec, 'block_file_editors' ), 10, 2 );
$ok( ! current_user_can( 'edit_plugins' ) && ! current_user_can( 'edit_themes' ) && ! current_user_can( 'edit_files' ) && current_user_can( 'manage_options' ) && current_user_can( 'activate_plugins' ), 'review 4: the editor switch denies the three file editor capabilities and no other' );
remove_filter( 'map_meta_cap', array( $__r4_sec, 'block_file_editors' ), 10 );
$ok( $__r4_had === current_user_can( 'edit_plugins' ), 'review 4: with the switch off, the capability is as it was' );
if ( is_multisite() ) {
	revoke_super_admin( $__r4_admin );
}
$ok( false === strpos( (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php' ), "define( 'DISALLOW_FILE_EDIT'" ), 'review 4: no core constant gets defined' );

/* ---------- every save handler checks its own nonce ---------- */

require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-admin.php';
$__r4_seo = ( new ReflectionClass( 'Perdita_SEO_Admin' ) )->newInstanceWithoutConstructor();
$__r4_open = array();
foreach ( array( 'save_general', 'save_titles', 'save_robots', 'save_social', 'save_webmaster', 'save_feeds', 'save_tools', 'do_import' ) as $__r4_m ) {
	$_POST    = array( '_wpnonce' => 'bad' );
	$_REQUEST = $_POST;
	if ( 0 !== strpos( $__r4_run( array( $__r4_seo, $__r4_m ) ), 'die:' ) ) {
		$__r4_open[] = $__r4_m;
	}
}
$ok( array() === $__r4_open, 'review 4: each SEO save refuses a bad nonce (' . implode( ', ', $__r4_open ) . ')' );

/* ---------- unsubscribe ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/subscriptions/class-perdita-subscriptions.php';
Perdita_Subscriptions::install();
global $wpdb;
$__r4_table = Perdita_Subscriptions::table();
$__r4_token = str_repeat( 'd', 40 );
$wpdb->insert( $__r4_table, array( 'email' => 'perdita-r4-sub@example.com', 'status' => 'confirmed', 'unsubscribe_token' => $__r4_token ) );
$__r4_id     = (int) $wpdb->insert_id;
$__r4_status = static function () use ( $wpdb, $__r4_table, $__r4_id ) {
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', $__r4_table, $__r4_id ) );
};
$__r4_subs = ( new ReflectionClass( 'Perdita_Subscriptions' ) )->newInstanceWithoutConstructor();
$_GET      = array();
$_POST     = array( 'perdita_unsubscribe' => $__r4_token );
$__r4_page = $__r4_run( array( $__r4_subs, 'maybe_handle_unsubscribe' ) );
$ok( $__r4_id > 0 && 'confirmed' === $__r4_status() && false !== strpos( $__r4_page, '<button type="submit">' ) && 1 === preg_match( '/<input\b[^>]*name="_wpnonce"/', $__r4_page ), 'review 4: an unsubscribe post with no nonce changes nothing and shows the confirm page again' );
$_POST = array( 'perdita_unsubscribe' => $__r4_token, '_wpnonce' => wp_create_nonce( 'perdita_unsubscribe' ) );
$__r4_run( array( $__r4_subs, 'maybe_handle_unsubscribe' ) );
$ok( 'unsubscribed' === $__r4_status(), 'review 4: the confirm page\'s own post unsubscribes' );
$wpdb->delete( $__r4_table, array( 'id' => $__r4_id ) );

/* ---------- the unlock request form ---------- */

$_GET  = array();
$_POST = array( 'perdita_unlock_user' => get_userdata( $__r4_admin )->user_login );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR']    = '203.0.113.77';
$__r4_mails = 0;
$__r4_mail  = static function () use ( &$__r4_mails ) {
	++$__r4_mails;
	return true;
};
add_filter( 'pre_wp_mail', $__r4_mail );
$__r4_out = $__r4_run( array( new Perdita_Security( perdita_core() ), 'handle_unlock' ) );
remove_filter( 'pre_wp_mail', $__r4_mail );
$ok( 0 === $__r4_mails && 0 === strpos( $__r4_out, 'redirect:' ) && false === strpos( $__r4_out, 'perdita_unlock=sent' ), 'review 4: an unlock request with no nonce sends no email' );

/* ---------- the firewall reads two parts of an upload ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-firewall-rules.php';
$__r4_files_was = $_FILES;
$_FILES         = array(
	'one'  => array( 'name' => 'a.jpg', 'type' => 'image/jpeg', 'tmp_name' => '/tmp/x', 'error' => 0, 'size' => 3 ),
	'many' => array( 'name' => array( 'x' => array( 'b.php' ) ), 'type' => array( 'x' => array( '' ) ), 'tmp_name' => array( 'x' => array( '/tmp/y' ) ) ),
	'bad'  => 'text',
);
$__r4_files     = Perdita_Core_Firewall::request()['files'];
$_FILES         = $__r4_files_was;
$ok( array( 'one' => array( 'name' => 'a.jpg', 'tmp_name' => '/tmp/x' ), 'many' => array( 'name' => array( 'x' => array( 'b.php' ) ), 'tmp_name' => array( 'x' => array( '/tmp/y' ) ) ) ) === $__r4_files, 'review 4: the firewall keeps the name and the temp path of each upload, nested ones included' );
$__r4_cfg = Perdita_Core_Firewall::config( array_merge( Perdita_Core_Firewall::settings(), array( 'firewall' => true, 'firewall_mode' => 'block', 'fw_exclusions' => array(), 'ip_allowlist' => array() ) ) );
$__r4_v   = Perdita_Firewall_Rules::run(
	$__r4_cfg,
	array( 'uri' => '/x', 'method' => 'POST', 'type' => '', 'ua' => 'Mozilla/5.0', 'ip' => '203.0.113.77', 'server_ip' => '', 'get' => array(), 'post' => array(), 'cookie' => array(), 'files' => $__r4_files, 'body' => null, 'known' => false )
);
$ok( 'block' === $__r4_v['action'] && 'upload-001' === $__r4_v['rule'], 'review 4: a nested PHP upload is still blocked' );

/* ---------- MCP: a page needs publish_pages ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp.php';
$__r4_mcp = ( new ReflectionClass( 'Perdita_MCP' ) )->newInstanceWithoutConstructor();
$__r4_res = new ReflectionMethod( 'Perdita_MCP', 'resolve_requested_status' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r4_res->setAccessible( true );
}
$__r4_nopages = static function ( $caps ) {
	$caps['publish_pages'] = false;
	return $caps;
};
add_filter( 'user_has_cap', $__r4_nopages );
$ok( array( 'draft', true ) === $__r4_res->invoke( $__r4_mcp, array( 'status' => 'publish' ), 'page' ) && array( 'publish', false ) === $__r4_res->invoke( $__r4_mcp, array( 'status' => 'publish' ), 'post' ), 'review 4: MCP publishes a page only for a user with publish_pages' );
remove_filter( 'user_has_cap', $__r4_nopages );

/* ---------- related posts leave out the post itself ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/related-posts/class-perdita-related-posts.php';
$__r4_cat   = (int) wp_insert_term( 'perdita-r4-cat', 'category' )['term_id'];
$__r4_posts = array();
for ( $__r4_i = 0; $__r4_i < 4; $__r4_i++ ) {
	$__r4_posts[] = (int) wp_insert_post( array( 'post_title' => 'R4 ' . $__r4_i, 'post_status' => 'publish', 'post_category' => array( $__r4_cat ) ) );
}
$__r4_rel = ( new ReflectionClass( 'Perdita_Related_Posts' ) )->newInstanceWithoutConstructor();
$__r4_q   = new ReflectionMethod( 'Perdita_Related_Posts', 'query_related' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r4_q->setAccessible( true );
}
$__r4_three = $__r4_q->invoke( $__r4_rel, $__r4_posts[3], 3, 'category' );
$__r4_five  = $__r4_q->invoke( $__r4_rel, $__r4_posts[3], 5, 'category' );
$ok( 3 === count( $__r4_three ) && ! in_array( $__r4_posts[3], $__r4_three, true ) && array() === array_diff( $__r4_three, $__r4_posts ), 'review 4: related posts fill the count from the category and skip the post itself' );
$ok( ! in_array( $__r4_posts[3], $__r4_five, true ) && count( $__r4_five ) === count( array_unique( $__r4_five ) ) && count( $__r4_five ) <= 5, 'review 4: the backfill adds no duplicate and never the post itself' );
foreach ( $__r4_posts as $__r4_p ) {
	wp_delete_post( $__r4_p, true );
}
wp_delete_term( $__r4_cat, 'category' );

/* ---------- turning Sales on clears the rewrite rules ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';
$__r4_sales_was = get_option( Perdita_Sales::OPTION, '__absent__' );
$__r4_rules_was = get_option( 'rewrite_rules' );
update_option( 'rewrite_rules', array( 'stale' => 'index.php' ) );
Perdita_Sales::install();
$ok( false === get_option( 'rewrite_rules' ), 'review 4: turning Sales on has WordPress rebuild its rewrite rules, so a product page is no 404' );
update_option( 'rewrite_rules', $__r4_rules_was );
if ( '__absent__' === $__r4_sales_was ) {
	delete_option( Perdita_Sales::OPTION );
} else {
	update_option( Perdita_Sales::OPTION, $__r4_sales_was );
}

/* ---------- breadcrumbs keep their style tag ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/breadcrumbs/class-perdita-breadcrumbs.php';
$__r4_head = isset( $GLOBALS['wp_actions']['wp_head'] ) ? $GLOBALS['wp_actions']['wp_head'] : null;
$__r4_post = (int) wp_insert_post( array( 'post_title' => 'R4 trail', 'post_status' => 'publish' ) );
$GLOBALS['wp_actions']['wp_head'] = 1;
wp_styles()->done = array_diff( wp_styles()->done, array( Perdita_Breadcrumbs::STYLE_HANDLE ) );
ob_start();
perdita_breadcrumbs( array( 'post' => $__r4_post ) );
$__r4_trail = (string) ob_get_clean();
if ( null === $__r4_head ) {
	unset( $GLOBALS['wp_actions']['wp_head'] );
} else {
	$GLOBALS['wp_actions']['wp_head'] = $__r4_head;
}
wp_delete_post( $__r4_post, true );
$ok( 1 === preg_match( '~<style[^>]*>[^<]*\.perdita-breadcrumbs ol\{~', $__r4_trail ) && false === strpos( wp_strip_all_tags( $__r4_trail ), 'list-style' ), 'review 4: the template tag prints its CSS inside a style tag, never as text' );

/* ---------- asset folders come from WordPress's URLs ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
$__r4_url = static function () {
	return 'https://example.com/assets/media';
};
$__r4_std = Perdita_Caching::asset_dirs();
add_filter( 'content_url', $__r4_url );
$__r4_moved = Perdita_Caching::asset_dirs();
remove_filter( 'content_url', $__r4_url );
$ok( array( 'wp-content', 'wp-includes' ) === $__r4_std && 'assets/media' === $__r4_moved[0], 'review 4: the CDN folders follow content_url() and includes_url()' );

/* ---------- backups ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';
$__r4_bk_was = get_option( Perdita_Backups::OPTION, '__absent__' );
$__r4_next   = wp_next_scheduled( Perdita_Backups::CRON_HOOK );
update_option( Perdita_Backups::OPTION, array_merge( Perdita_Backups::settings(), array( 'schedule' => 'daily' ) ) );
wp_unschedule_hook( Perdita_Backups::CRON_HOOK );
$__r4_bk = new Perdita_Backups();
$__r4_bk->restore_schedule();
$ok( false !== wp_next_scheduled( Perdita_Backups::CRON_HOOK ), 'review 4: a saved backup schedule comes back after the plugin was off' );
wp_unschedule_hook( Perdita_Backups::CRON_HOOK );
if ( '__absent__' === $__r4_bk_was ) {
	delete_option( Perdita_Backups::OPTION );
} else {
	update_option( Perdita_Backups::OPTION, $__r4_bk_was );
	if ( $__r4_next ) {
		Perdita_Backups::sync_schedule( Perdita_Backups::settings()['schedule'] );
	}
}
$__r4_src = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php' );
$__r4_src = substr( $__r4_src, (int) strpos( $__r4_src, 'private function restore_set_now(' ) );
$__r4_src = substr( $__r4_src, 0, (int) strpos( $__r4_src, 'private function restore_failure(' ) );
$ok( '' !== $__r4_src && false === strpos( $__r4_src, 'enforce_retention' ), 'review 4: a restore never runs retention, which could delete the set it reads' );

/* ---------- the core file check names no site ---------- */

$__r4_ua  = '';
$__r4_pre = static function ( $pre, $args ) use ( &$__r4_ua ) {
	$__r4_ua = (string) $args['user-agent'];
	return new WP_Error( 'r4', 'stop' );
};
add_filter( 'pre_http_request', $__r4_pre, 1, 2 );
$__r4_sums = new ReflectionMethod( 'Perdita_Security', 'core_checksums' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r4_sums->setAccessible( true );
}
$__r4_sums->invoke( null, '0.0.0', 'en_US', true );
remove_filter( 'pre_http_request', $__r4_pre, 1 );
$ok( 0 === strpos( $__r4_ua, 'Perdita Core/' ) && false === strpos( $__r4_ua, 'http' ), 'review 4: the core file check sends no site address in its user agent' );

remove_filter( 'wp_die_handler', $__r4_die, 99999 );
remove_filter( 'wp_redirect', $__r4_redirect, 1 );
list( $_GET, $_POST, $_REQUEST, $_SERVER ) = $__r4_was;
wp_set_current_user( $__r4_user_was );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $__r4_admin );
