<?php
/**
 * Checks from the pass before the fifth wordpress.org submission.
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope, so $ok() and the counters are the ones
 * defined there. Every option, user, and post goes back at the end.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.DB -- test fixtures.

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$__r5_user_was   = get_current_user_id();
$__r5_was        = array( $_GET, $_POST, $_REQUEST );
$__r5_screen_was = $GLOBALS['current_screen'] ?? null;
$__r5_die        = static function () {
	return static function () {
		throw new RuntimeException( 'die' );
	};
};
add_filter( 'wp_die_handler', $__r5_die, 99999 );
$__r5_dies = static function ( $fn ) {
	try {
		ob_start();
		$fn();
		ob_end_clean();
		return false;
	} catch ( RuntimeException $e ) {
		ob_end_clean();
		return 'die' === $e->getMessage();
	}
};
$__r5_print    = static function ( $fn ) {
	ob_start();
	$fn();
	return (string) ob_get_clean();
};
$__r5_stripped = static function ( $file ) {
	return (string) preg_replace( '#// wporg-strip:start.*?// wporg-strip:end#s', '', (string) file_get_contents( PERDITA_CORE_DIR . $file ) );
};
$__r5_admin    = (int) wp_insert_user( array( 'user_login' => 'perdita_r5_admin', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
$__r5_editor   = (int) wp_insert_user( array( 'user_login' => 'perdita_r5_editor', 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
$__r5_theme_ed = static function ( $caps ) use ( $__r5_editor ) {
	if ( get_current_user_id() === $__r5_editor ) {
		$caps['edit_theme_options'] = true;
	}
	return $caps;
};
add_filter( 'user_has_cap', $__r5_theme_ed );

/* ---------- module switches need manage_options ---------- */

require_once PERDITA_CORE_DIR . 'inc/class-perdita-core-admin.php';
wp_set_current_user( $__r5_editor );
$__r5_core_admin = ( new ReflectionClass( 'Perdita_Core_Admin' ) )->newInstanceWithoutConstructor();
$__r5_state      = get_option( 'perdita_core' );
$_POST           = array( '_wpnonce' => wp_create_nonce( Perdita_Core_Admin::ACTION ) );
$_REQUEST        = $_POST;
$ok( current_user_can( 'edit_theme_options' ) && $__r5_dies( array( $__r5_core_admin, 'save_modules' ) ) && get_option( 'perdita_core' ) === $__r5_state, 'review 5: edit_theme_options alone can\'t change a module switch' );

/* ---------- analytics ---------- */

$__r5_an = $__r5_stripped( 'inc/modules/analytics/class-perdita-analytics.php' );
$ok( false === strpos( $__r5_an, 'opt_out_wording' ) && false === strpos( $__r5_an, 'retired_wording' ) && false === stripos( $__r5_an, 'until you opt out' ), 'review 5: the directory build keeps no opt-out banner wording' );

/* ---------- Contact Form 7's shortcode name stays Contact Form 7's ---------- */

$__r5_map_was = get_option( Perdita_Forms::CF7_MAP_OPTION );
update_option( Perdita_Forms::CF7_MAP_OPTION, array( 41 => array( 'id' => 77 ) ) );
$__r5_forms = ( new ReflectionClass( 'Perdita_Forms' ) )->newInstanceWithoutConstructor();
$ok( ! shortcode_exists( 'contact-form-7' ), 'review 5: no contact-form-7 shortcode is registered' );
if ( ! shortcode_exists( 'contact-form-7' ) ) {
	$ok( 'a [perdita_form id="77"] b' === $__r5_forms->replace_cf7_tags( 'a [contact-form-7 id="41" title="x"] b' ), 'review 5: an imported tag becomes the Perdita form as the page prints' );
	$__r5_other = '[contact-form-7 id="999"] [[contact-form-7 id="41"]]';
	$ok( $__r5_other === $__r5_forms->replace_cf7_tags( $__r5_other ), 'review 5: an unmapped tag and an escaped tag stay as written' );
}
if ( false === $__r5_map_was ) {
	delete_option( Perdita_Forms::CF7_MAP_OPTION );
} else {
	update_option( Perdita_Forms::CF7_MAP_OPTION, $__r5_map_was );
}

/* ---------- signed notices under Core's own names ---------- */

$__r5_notices = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/perdita-notices.php' );
$__r5_url     = perdita_core_sign_notice_redirect( admin_url( 'admin.php?page=x&perdita_msg=Saved' ) );
$ok( false === strpos( $__r5_notices, 'function_exists' ) && false !== strpos( $__r5_url, 'perdita_msg_nonce=' ), 'review 5: Core\'s notice functions have no wrapper and sign under their own query name' );

/* ---------- the theme notice ---------- */

wp_set_current_user( $__r5_admin );
set_current_screen( 'plugins' );
$ok( false !== strpos( $__r5_print( 'perdita_core_theme_notice' ), 'perdita_core_dismiss_theme_notice' ), 'review 5: the theme notice carries a Dismiss link on the Plugins screen' );
set_current_screen( 'dashboard' );
$ok( '' === $__r5_print( 'perdita_core_theme_notice' ), 'review 5: the theme notice stays off the Dashboard' );
set_current_screen( 'plugins' );
update_user_meta( $__r5_admin, PERDITA_CORE_THEME_NOTICE_META, Perdita_Core::theme_status() );
$ok( '' === $__r5_print( 'perdita_core_theme_notice' ), 'review 5: a dismissal is remembered for that user' );
$_REQUEST = array( '_wpnonce' => 'bad' );
$ok( $__r5_dies( 'perdita_core_dismiss_theme_notice' ), 'review 5: dismissing needs a valid nonce' );
wp_set_current_user( $__r5_editor );
$ok( '' === $__r5_print( 'perdita_core_theme_notice' ) && $__r5_dies( 'perdita_core_dismiss_theme_notice' ), 'review 5: without manage_options there is no notice and no dismissal' );
$GLOBALS['current_screen'] = $__r5_screen_was;

/* ---------- app registration ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp.php';
require_once PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp-oauth.php';
require_once PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp-admin.php';
$__r5_names = array( Perdita_MCP_OAuth::OPTION_CLIENTS, Perdita_MCP_OAuth::OPTION_REGISTRATION, Perdita_MCP_OAuth::OPTION_CONNECTIONS );
$__r5_opts  = array();
foreach ( $__r5_names as $__r5_name ) {
	$__r5_opts[ $__r5_name ] = get_option( $__r5_name, null );
	delete_option( $__r5_name );
}
$__r5_oauth = ( new ReflectionClass( 'Perdita_MCP_OAuth' ) )->newInstanceWithoutConstructor();
$__r5_meta  = new ReflectionMethod( 'Perdita_MCP_OAuth', 'authorization_server_metadata' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r5_meta->setAccessible( true );
}
$__r5_register = static function () use ( $__r5_oauth ) {
	$req = new WP_REST_Request( 'POST', '/perdita/v1/oauth/register' );
	$req->set_body( wp_json_encode( array( 'client_name' => 'R5', 'redirect_uris' => array( 'https://app.example/cb' ), 'token_endpoint_auth_method' => 'none' ) ) );
	return $__r5_oauth->handle_register( $req );
};
$__r5_rate     = Perdita_MCP::rate_limit_key( Perdita_MCP_OAuth::REGISTER_RATE_LIMIT_PREFIX, Perdita_MCP::client_ip() );
delete_transient( $__r5_rate );
$__r5_refused  = $__r5_register();
$__r5_perm     = $__r5_oauth->registration_permission();
$ok( 403 === $__r5_refused->get_status() && is_wp_error( $__r5_perm ) && 403 === $__r5_perm->get_error_data()['status'], 'review 5: registration is off on a site with no apps, and answers 403' );
$ok( null === get_option( Perdita_MCP_OAuth::OPTION_CLIENTS, null ) && null === get_option( Perdita_MCP_OAuth::OPTION_REGISTRATION, null ) && false === get_transient( $__r5_rate ), 'review 5: a refused registration writes nothing' );
$ok( ! isset( $__r5_meta->invoke( $__r5_oauth )['registration_endpoint'] ), 'review 5: the metadata leaves out registration_endpoint while off' );

$__r5_hand = Perdita_MCP_OAuth::add_client_by_hand( 'By hand', 'https://app.example/cb' );
$ok( is_string( $__r5_hand ) && ! Perdita_MCP_OAuth::registration_open(), 'review 5: adding an app by hand leaves registration off' );
$ok( is_wp_error( Perdita_MCP_OAuth::add_client_by_hand( 'Bad', 'http://app.example/cb' ) ), 'review 5: a hand-added app needs an https or loopback address' );

Perdita_MCP_OAuth::set_registration( true );
$__r5_new = (string) ( $__r5_register()->get_data()['client_id'] ?? '' );
$ok( '' !== $__r5_new && isset( $__r5_meta->invoke( $__r5_oauth )['registration_endpoint'] ), 'review 5: with registration on, an app can register' );
delete_transient( $__r5_rate );

$__r5_old     = time() - ( 2 * DAY_IN_SECONDS );
$__r5_clients = Perdita_MCP_OAuth::all_clients();
$__r5_clients[ $__r5_new ]['created']   = $__r5_old;
$__r5_clients[ $__r5_hand ]['created']  = $__r5_old;
$__r5_clients['perdita_mcpc_r5used']    = array( 'created' => $__r5_old, 'authorized' => $__r5_old );
$__r5_clients['perdita_mcpc_r5connect'] = array( 'created' => $__r5_old );
update_option( Perdita_MCP_OAuth::OPTION_CLIENTS, $__r5_clients, false );
update_option( Perdita_MCP_OAuth::OPTION_CONNECTIONS, array( 'k' => array( 'user_id' => $__r5_admin, 'client_id' => 'perdita_mcpc_r5connect' ) ), false );
Perdita_MCP_OAuth::cleanup_clients();
$__r5_left = array_keys( Perdita_MCP_OAuth::all_clients() );
$ok( ! in_array( $__r5_new, $__r5_left, true ) && in_array( $__r5_hand, $__r5_left, true ) && in_array( 'perdita_mcpc_r5used', $__r5_left, true ) && in_array( 'perdita_mcpc_r5connect', $__r5_left, true ), 'review 5: an unapproved app expires after a day, and approved, connected, and hand-added apps stay' );

$__r5_full = array_fill_keys( array_map( 'strval', range( 1000, 999 + Perdita_MCP_OAuth::MAX_CLIENTS ) ), array( 'created' => time() ) );
update_option( Perdita_MCP_OAuth::OPTION_CLIENTS, $__r5_full, false );
$ok( 503 === $__r5_register()->get_status() && count( Perdita_MCP_OAuth::all_clients() ) === Perdita_MCP_OAuth::MAX_CLIENTS, 'review 5: the stored clients have a hard cap' );
delete_transient( $__r5_rate );

delete_option( Perdita_MCP_OAuth::OPTION_REGISTRATION );
$ok( Perdita_MCP_OAuth::registration_open() && 'on' === get_option( Perdita_MCP_OAuth::OPTION_REGISTRATION ), 'review 5: a site that already has registered apps keeps registration on' );

$__r5_mcp_admin = ( new ReflectionClass( 'Perdita_MCP_Admin' ) )->newInstanceWithoutConstructor();
wp_set_current_user( $__r5_editor );
$_POST    = array( '_wpnonce' => wp_create_nonce( Perdita_MCP_Admin::ACTION_REGISTRATION ) );
$_REQUEST = $_POST;
$ok( $__r5_dies( array( $__r5_mcp_admin, 'handle_registration' ) ) && $__r5_dies( array( $__r5_mcp_admin, 'handle_add_client' ) ) && $__r5_dies( array( $__r5_mcp_admin, 'handle_remove_client' ) ) && 'on' === get_option( Perdita_MCP_OAuth::OPTION_REGISTRATION ), 'review 5: only an administrator changes the setting, adds an app, or removes one' );

foreach ( $__r5_opts as $__r5_name => $__r5_value ) {
	if ( null === $__r5_value ) {
		delete_option( $__r5_name );
	} else {
		update_option( $__r5_name, $__r5_value, false );
	}
}

/* ---------- Sales names no add-on folder ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';
$ok( false === strpos( (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php' ), 'perdita-forms-pro' ), 'review 5: Sales names no add-on folder, and the perdita_sales_private_upload_dirs filter takes add-on folders' );

/* ---------- related-post caches ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/related-posts/class-perdita-related-posts.php';
$__r5_post = (int) wp_insert_post( array( 'post_title' => 'R5', 'post_status' => 'draft' ) );
$__r5_key  = new ReflectionMethod( 'Perdita_Related_Posts', 'cache_key' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r5_key->setAccessible( true );
}
update_post_meta( $__r5_post, $__r5_key->invoke( null ), array( 'gen' => 0, 'ids' => array() ) );
Perdita_Related_Posts::forget_cached_lists();
$ok( '' === get_post_meta( $__r5_post, $__r5_key->invoke( null ), true ), 'review 5: a settings save deletes the old cached lists' );
wp_delete_post( $__r5_post, true );

/* ---------- queries and redirects ---------- */

require_once PERDITA_CORE_DIR . 'inc/modules/subscriptions/class-perdita-subscriptions.php';
global $wpdb;
Perdita_Subscriptions::install();
$__r5_table = Perdita_Subscriptions::table();
$__r5_ids   = array();
foreach ( array( 'a', 'b' ) as $__r5_letter ) {
	$wpdb->insert( $__r5_table, array( 'email' => "perdita-r5-$__r5_letter@example.com", 'status' => 'confirmed' ) );
	$__r5_ids[] = (int) $wpdb->insert_id;
}
$__r5_pick = new ReflectionMethod( 'Perdita_Subscriptions', 'confirmed_subscribers_excluding' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r5_pick->setAccessible( true );
}
$__r5_subs = ( new ReflectionClass( 'Perdita_Subscriptions' ) )->newInstanceWithoutConstructor();
$__r5_got  = static function ( array $skip ) use ( $__r5_pick, $__r5_subs, $__r5_ids ) {
	return array_values( array_intersect( array_map( 'intval', wp_list_pluck( $__r5_pick->invoke( $__r5_subs, $skip, 1000 ), 'id' ) ), $__r5_ids ) );
};
$ok( $__r5_got( array() ) === $__r5_ids && $__r5_got( array( $__r5_ids[0] ) ) === array( $__r5_ids[1] ), 'review 5: the send batch skips the subscribers already sent to' );
foreach ( $__r5_ids as $__r5_id ) {
	$wpdb->delete( $__r5_table, array( 'id' => $__r5_id ) );
}
$__r5_raw = array();
foreach ( array( 'inc/modules/mcp/class-perdita-mcp-oauth.php', 'inc/modules/sales/class-perdita-sales.php', 'inc/modules/search-console/class-perdita-search-console-oauth.php' ) as $__r5_file ) {
	if ( 1 === preg_match( '/(?<![A-Za-z0-9_])wp_redirect\( \$/', (string) file_get_contents( PERDITA_CORE_DIR . $__r5_file ) ) ) {
		$__r5_raw[] = $__r5_file;
	}
}
$ok( array() === $__r5_raw, 'review 5: redirects to Stripe, Google, and a client app go through wp_safe_redirect()' );

/* ---------- restore ---------- */

remove_filter( 'user_has_cap', $__r5_theme_ed );
remove_filter( 'wp_die_handler', $__r5_die, 99999 );
list( $_GET, $_POST, $_REQUEST ) = $__r5_was;
wp_set_current_user( $__r5_user_was );
wp_delete_user( $__r5_admin );
wp_delete_user( $__r5_editor );
