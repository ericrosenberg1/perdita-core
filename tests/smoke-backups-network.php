<?php
/**
 * Perdita Core smoke tests: who may use Backups on a multisite network.
 *
 * Loaded by tests/smoke.php. A backup covers every site's tables, the shared
 * users table, and all of wp-content. Before 2026-12-29 every handler asked
 * for manage_options, which each sub-site admin has, so one of them could
 * download or restore the whole network. The handler checks run on multisite.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- backups: network capability (tests/smoke-backups-network.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';
require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups-admin.php';

$ok( 'manage_options' === Perdita_Backups::capability( false ), 'backups: a single site still asks for manage_options' );
$ok( 'manage_network' === Perdita_Backups::capability( true ), 'backups: a network asks for manage_network' );
$ok( Perdita_Backups::capability( is_multisite() ) === Perdita_Backups::capability(), 'backups: the default follows is_multisite()' );

$bkn_src = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	. (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups-admin.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$ok( false === strpos( $bkn_src, "current_user_can( 'manage_options' )" ), 'backups: no handler or screen asks for manage_options by name' );

if ( ! is_multisite() ) {
	echo "SKIP  backups network handler checks (single site)\n";
	unset( $bkn_src );
	return;
}

$bkn_was  = get_current_user_id();
$bkn_user = wp_insert_user(
	array(
		'user_login' => 'bkn' . strtolower( wp_generate_password( 8, false ) ),
		'user_pass'  => wp_generate_password( 20 ),
		'user_email' => 'bkn-' . strtolower( wp_generate_password( 8, false ) ) . '@example.test',
		'role'       => 'administrator',
	)
);
wp_set_current_user( $bkn_user );
$bkn_die = static function () {
	return static function ( $message ) {
		throw new Exception( 'died: ' . ( is_string( $message ) ? $message : 'error' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	};
};
add_filter( 'wp_die_handler', $bkn_die, 99999 );
$bkn_obj = ( new ReflectionClass( 'Perdita_Backups' ) )->newInstanceWithoutConstructor();
$ok( current_user_can( 'manage_options' ) && ! current_user_can( 'manage_network' ), 'backups network: the test user is a site admin and not a network admin' );
foreach ( array( 'handle_run_now', 'handle_delete', 'handle_restore', 'handle_save_settings', 'handle_download' ) as $bkn_method ) {
	$bkn_got = 'returned';
	try {
		$bkn_obj->$bkn_method();
	} catch ( Exception $bkn_e ) {
		$bkn_got = $bkn_e->getMessage();
	}
	$ok( 'died: Not allowed.' === $bkn_got, 'backups network: ' . $bkn_method . '() refuses a site admin' );
}
remove_filter( 'wp_die_handler', $bkn_die, 99999 );
ob_start();
( ( new ReflectionClass( 'Perdita_Backups_Admin' ) )->newInstanceWithoutConstructor() )->render();
$ok( '' === ob_get_clean(), 'backups network: the screen is empty for a site admin' );
grant_super_admin( $bkn_user );
$ok( current_user_can( Perdita_Backups::capability() ), 'backups network: a network admin keeps Backups' );
revoke_super_admin( $bkn_user );
wp_set_current_user( $bkn_was );
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';
wpmu_delete_user( $bkn_user );
unset( $bkn_src, $bkn_was, $bkn_user, $bkn_die, $bkn_obj, $bkn_method, $bkn_got, $bkn_e );
