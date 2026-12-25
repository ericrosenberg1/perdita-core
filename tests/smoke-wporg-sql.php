<?php
/**
 * Perdita Core smoke tests: queries that take their table name through the
 * %i placeholder, and a query-string read that must not warn on an array.
 *
 * Loaded by tests/smoke.php. Each block runs one changed query against the
 * real table and checks the rows it returns or changes, so a typo in a
 * placeholder fails here and not on a live site.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- wordpress.org hardening: %i queries and the author query var (tests/smoke-wporg-sql.php) ---\n";

global $wpdb;

// A private method on a class, called without running the constructor.
$wsq_call = function ( $class, $method, $args = array() ) {
	$ref = new ReflectionClass( $class );
	$obj = $ref->newInstanceWithoutConstructor();
	$m   = $ref->getMethod( $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true );
	}
	return $m->invokeArgs( $obj, $args );
};

// --- Subscriptions ---------------------------------------------------------
require_once PERDITA_CORE_DIR . 'inc/modules/subscriptions/class-perdita-subscriptions.php';
require_once PERDITA_CORE_DIR . 'inc/modules/subscriptions/class-perdita-subscriptions-admin.php';
Perdita_Subscriptions::install();
$wsq_subs  = Perdita_Subscriptions::table();
$wsq_now   = current_time( 'mysql' );
$wsq_ids   = array();
$wsq_mails = array();
foreach ( array( 'a', 'b', 'c' ) as $wsq_i => $wsq_k ) {
	$wsq_mail    = 'perdita-smoke-wsq-' . $wsq_k . '@example.com';
	$wsq_mails[] = $wsq_mail;
	$wpdb->delete( $wsq_subs, array( 'email' => $wsq_mail ) ); // phpcs:ignore WordPress.DB
	$wpdb->insert( // phpcs:ignore WordPress.DB
		$wsq_subs,
		array(
			'email'             => $wsq_mail,
			'status'            => 'confirmed',
			'confirm_token'     => 'wsqconfirm' . $wsq_k,
			'unsubscribe_token' => 'wsqunsub' . $wsq_k,
			'created'           => $wsq_now,
		)
	);
	$wsq_ids[ $wsq_k ] = (int) $wpdb->insert_id;
}

$wsq_row = $wsq_call( 'Perdita_Subscriptions', 'subscriber_by_unsubscribe_token', array( 'wsqunsubb' ) );
$ok( $wsq_row && $wsq_mails[1] === $wsq_row->email, 'wporg sql: a subscriber is found by its unsubscribe token' );
$ok( null === $wsq_call( 'Perdita_Subscriptions', 'subscriber_by_unsubscribe_token', array( "nope' OR '1'='1" ) ), 'wporg sql: an unsubscribe token with a quote matches nothing' );

$wsq_counts = Perdita_Subscriptions::counts();
$ok( $wsq_counts['confirmed'] >= 3, 'wporg sql: counts() groups the confirmed subscribers' );

$wsq_all  = $wsq_call( 'Perdita_Subscriptions', 'confirmed_subscribers_excluding', array( array(), 500 ) );
$wsq_have = array_map( 'intval', wp_list_pluck( (array) $wsq_all, 'id' ) );
$ok( 3 === count( array_intersect( $wsq_have, array_values( $wsq_ids ) ) ), 'wporg sql: the confirmed list returns all three rows with no exclusions' );

$wsq_ex   = $wsq_call( 'Perdita_Subscriptions', 'confirmed_subscribers_excluding', array( array( $wsq_ids['a'] ), 500 ) );
$wsq_have = array_map( 'intval', wp_list_pluck( (array) $wsq_ex, 'id' ) );
$ok( ! in_array( $wsq_ids['a'], $wsq_have, true ) && in_array( $wsq_ids['b'], $wsq_have, true ) && in_array( $wsq_ids['c'], $wsq_have, true ), 'wporg sql: the confirmed list leaves out an excluded id and keeps the rest' );
$ok( 1 === count( $wsq_call( 'Perdita_Subscriptions', 'confirmed_subscribers_excluding', array( array( $wsq_ids['a'], $wsq_ids['b'] ), 1 ) ) ), 'wporg sql: the confirmed list honors its limit' );

$wsq_prev_get = $_GET;
unset( $_GET['paged'] );
ob_start();
$wsq_call( 'Perdita_Subscriptions_Admin', 'box_subscriber_list' );
$wsq_html = ob_get_clean();
$_GET     = $wsq_prev_get;
$ok( false !== strpos( $wsq_html, 'perdita-smoke-wsq-' ), 'wporg sql: the admin subscriber list prints the newest rows' );

foreach ( $wsq_mails as $wsq_mail ) {
	$wpdb->delete( $wsq_subs, array( 'email' => $wsq_mail ) ); // phpcs:ignore WordPress.DB
}

// --- SMTP log ----------------------------------------------------------------
require_once PERDITA_CORE_DIR . 'inc/modules/smtp/class-perdita-smtp.php';
Perdita_SMTP::install();
Perdita_SMTP::clear_log();
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Perdita_SMTP::table() ) ), 'wporg sql: clear_log() empties the SMTP log' ); // phpcs:ignore WordPress.DB
$wsq_smtp = ( new ReflectionClass( 'Perdita_SMTP' ) )->newInstanceWithoutConstructor();
for ( $wsq_n = 1; $wsq_n <= Perdita_SMTP::LOG_LIMIT + 5; $wsq_n++ ) {
	$wsq_smtp->insert_log( 'wsq' . $wsq_n . '@example.com', 'Subject ' . $wsq_n, 'sent', '' );
}
$wsq_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Perdita_SMTP::table() ) ); // phpcs:ignore WordPress.DB
$ok( Perdita_SMTP::LOG_LIMIT === $wsq_left, 'wporg sql: the SMTP log prunes to its limit after an insert past it' );
$wsq_log = Perdita_SMTP::recent_log( 3 );
$ok( 3 === count( $wsq_log ) && 'wsq' . ( Perdita_SMTP::LOG_LIMIT + 5 ) . '@example.com' === $wsq_log[0]->recipient, 'wporg sql: recent_log() returns the newest rows first, up to the limit' );
$wsq_oldest = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT recipient FROM %i ORDER BY id ASC LIMIT 1', Perdita_SMTP::table() ) ); // phpcs:ignore WordPress.DB
$ok( 'wsq6@example.com' === $wsq_oldest, 'wporg sql: pruning deletes the oldest rows and keeps the newest ones' );
Perdita_SMTP::clear_log();
$ok( 0 === count( Perdita_SMTP::recent_log( 5 ) ), 'wporg sql: the SMTP log is empty again after clear_log()' );

// --- Forms entries and the old index -----------------------------------------
$wsq_entries = $wpdb->prefix . 'perdita_entries';
Perdita_Forms::install();
$wsq_form_id = 987654;
$wpdb->delete( $wsq_entries, array( 'form_id' => $wsq_form_id ) ); // phpcs:ignore WordPress.DB
for ( $wsq_n = 1; $wsq_n <= 3; $wsq_n++ ) {
	$wpdb->insert( // phpcs:ignore WordPress.DB
		$wsq_entries,
		array(
			'form_id' => $wsq_form_id,
			'data'    => wp_json_encode( array( 'n' => $wsq_n ) ),
			'ip'      => '127.0.0.1',
			'created' => gmdate( 'Y-m-d H:i:s', time() + $wsq_n ),
		)
	);
}
$ok( 3 === Perdita_Forms::entry_count( $wsq_form_id ), 'wporg sql: entry_count() counts the rows of one form' );
$wsq_page = Perdita_Forms::entries( $wsq_form_id, 2, 1 );
$ok( 2 === count( $wsq_page ) && '{"n":2}' === $wsq_page[0]->data, 'wporg sql: entries() applies the form id, the newest-first order, the limit and the offset' );
$wpdb->delete( $wsq_entries, array( 'form_id' => $wsq_form_id ) ); // phpcs:ignore WordPress.DB

$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD INDEX form_id (form_id)', $wsq_entries ) ); // phpcs:ignore WordPress.DB
$ok( (bool) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $wsq_entries, 'form_id' ) ), 'wporg sql: the old form_id index is in place before install()' ); // phpcs:ignore WordPress.DB
Perdita_Forms::install();
$ok( ! $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $wsq_entries, 'form_id' ) ), 'wporg sql: install() drops the old form_id index' ); // phpcs:ignore WordPress.DB
$ok( (bool) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $wsq_entries, 'form_created' ) ), 'wporg sql: install() keeps the form_created index' ); // phpcs:ignore WordPress.DB

// --- Switch to Perdita: count_rows() -----------------------------------------
$wsq_scratch = $wpdb->prefix . 'perdita_smoke_wsq_count';
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wsq_scratch ) ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id int NOT NULL, PRIMARY KEY (id))', $wsq_scratch ) ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (id) VALUES (1), (2), (3), (4)', $wsq_scratch ) ); // phpcs:ignore WordPress.DB
if ( ! class_exists( 'Perdita_Switch_Security_Source' ) ) {
	require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-source.php';
	require_once PERDITA_CORE_DIR . 'inc/switch/sources/class-perdita-switch-source-security.php';
}
$wsq_count = new ReflectionMethod( 'Perdita_Switch_Security_Source', 'count_rows' );
if ( PHP_VERSION_ID < 80100 ) {
	$wsq_count->setAccessible( true );
}
$ok( 4 === $wsq_count->invoke( null, $wsq_scratch ), 'wporg sql: count_rows() counts the rows of a table it was given' );
$ok( 0 === $wsq_count->invoke( null, '' ), 'wporg sql: count_rows() returns 0 for an empty table name' );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wsq_scratch ) ); // phpcs:ignore WordPress.DB

// --- Backups: the export reads every table through %i --------------------------
require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';
$wsq_dump = trailingslashit( get_temp_dir() ) . 'perdita-smoke-wsq-' . wp_generate_password( 8, false ) . '.sql';
$wsq_scratch2 = $wpdb->prefix . 'perdita_smoke_wsq_dump';
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wsq_scratch2 ) ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id int NOT NULL, v varchar(40), PRIMARY KEY (id))', $wsq_scratch2 ) ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (id, v) VALUES (%d, %s)', $wsq_scratch2, 7, 'wsq-dump-marker' ) ); // phpcs:ignore WordPress.DB
$wsq_export = $wsq_call( 'Perdita_Backups', 'export_database', array( $wsq_dump ) );
$wsq_sql    = is_string( $wsq_dump ) && file_exists( $wsq_dump ) ? (string) file_get_contents( $wsq_dump ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$ok( ! is_wp_error( $wsq_export ), 'wporg sql: the database export finishes with no error' );
$ok( false !== strpos( $wsq_sql, 'CREATE TABLE `' . $wsq_scratch2 . '`' ), 'wporg sql: the export carries SHOW CREATE TABLE for a scratch table' );
$ok( false !== strpos( $wsq_sql, "'wsq-dump-marker'" ) && false !== strpos( $wsq_sql, 'INSERT INTO `' . $wsq_scratch2 . '`' ), 'wporg sql: the export carries the scratch table\'s row as an INSERT' );
$ok( false !== strpos( $wsq_sql, 'CREATE TABLE `' . $wpdb->options . '`' ), 'wporg sql: the export carries the options table' );
if ( file_exists( $wsq_dump ) ) {
	wp_delete_file( $wsq_dump );
}
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wsq_scratch2 ) ); // phpcs:ignore WordPress.DB

// --- Security: an array in ?author raises no warning -----------------------------
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
$wsq_prev_struct = get_option( 'permalink_structure' );
$wsq_prev_vars   = $GLOBALS['wp']->query_vars;
update_option( 'permalink_structure', '/%postname%/' );
wp_set_current_user( 0 );
$wsq_warnings = array();
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_set_error_handler
	function ( $no, $str ) use ( &$wsq_warnings ) {
		$wsq_warnings[] = $str;
		return true;
	}
);
$GLOBALS['wp']->query_vars = array( 'author' => array( '1' ) );
$wsq_ret = $wsq_call( 'Perdita_Security', 'block_author_scan' );
$GLOBALS['wp']->query_vars = array( 'author' => array( array( '1' ), '2' ) );
$wsq_call( 'Perdita_Security', 'block_author_scan' );
$GLOBALS['wp']->query_vars = array();
$wsq_call( 'Perdita_Security', 'block_author_scan' );
restore_error_handler();
$GLOBALS['wp']->query_vars = $wsq_prev_vars;
if ( false === $wsq_prev_struct ) {
	delete_option( 'permalink_structure' );
} else {
	update_option( 'permalink_structure', $wsq_prev_struct );
}
$ok( array() === $wsq_warnings, 'security: ?author[]=1 raises no PHP warning or notice' );
$ok( null === $wsq_ret, 'security: ?author[]=1 returns with no redirect, like any value that is not a number' );
