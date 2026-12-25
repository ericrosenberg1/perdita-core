<?php
/**
 * The uploads .htaccess block: written and removed with core's markers, only
 * on a server that reads .htaccess, and never left behind without a word.
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope, so $ok() and the counters are the ones
 * defined there. The uploads folder is a scratch folder for the whole file.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.WP.GlobalVariablesOverride -- test fixtures.

echo "\n--- uploads block (tests/smoke-wporg-uploads-block.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-admin.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';

$__ub_dir = trailingslashit( get_temp_dir() ) . 'perdita-ub-' . wp_generate_password( 8, false );
wp_mkdir_p( $__ub_dir );
$__ub_uploads = static function ( $u ) use ( $__ub_dir ) {
	$u['basedir'] = $__ub_dir;
	$u['path']    = $__ub_dir;
	$u['error']   = false;
	return $u;
};
add_filter( 'upload_dir', $__ub_uploads, 99 );
$__ub_ht         = $__ub_dir . '/.htaccess';
$__ub_was_apache = $GLOBALS['is_apache'] ?? false;
$__ub_read       = static function () use ( $__ub_ht ) {
	clearstatcache();
	return is_file( $__ub_ht ) ? (string) file_get_contents( $__ub_ht ) : null;
};
$__ub_old        = "# BEGIN Perdita Security uploads\n<FilesMatch \"x\">\n\tRequire all denied\n</FilesMatch>\n# END Perdita Security uploads\n";

$GLOBALS['is_apache'] = false;
$__ub_res             = Perdita_Security::sync_uploads_block( true );
$ok( is_wp_error( $__ub_res ) && 'perdita_uploads_server' === $__ub_res->get_error_code() && null === $__ub_read(), 'uploads block: on nginx or IIS Perdita writes no file' );

$GLOBALS['is_apache'] = true;
$__ub_res             = Perdita_Security::sync_uploads_block( true );
$__ub_text            = (string) $__ub_read();
$ok( true === $__ub_res && 1 === substr_count( $__ub_text, "# BEGIN Perdita Security\n" ) && 1 === substr_count( $__ub_text, '# END Perdita Security' ) && in_array( '<FilesMatch "(?i)\.(php[0-9]?|phtml|phar|pht|phps)(\.|$)">', extract_from_markers( $__ub_ht, 'Perdita Security' ), true ), 'uploads block: written with core\'s markers, named Perdita Security' );
touch( $__ub_ht, time() - 100 );
clearstatcache();
$__ub_time = filemtime( $__ub_ht );
Perdita_Security::sync_uploads_block( true );
clearstatcache();
$ok( $__ub_time === filemtime( $__ub_ht ), 'uploads block: a second save leaves the file alone' );
$ok( true === Perdita_Security::sync_uploads_block( false ) && null === $__ub_read(), 'uploads block: a file with only the block is deleted, empty markers included' );

file_put_contents( $__ub_ht, "Options -Indexes\n" );
Perdita_Security::sync_uploads_block( true );
Perdita_Security::sync_uploads_block( false );
$ok( "Options -Indexes\n" === $__ub_read(), 'uploads block: the owner\'s lines come back byte for byte, with no marker lines' );

file_put_contents( $__ub_ht, "A rule\n\n" . $__ub_old . "B rule\n" );
$ok( Perdita_Security::uploads_block_present(), 'uploads block: a block under the earlier markers counts' );
Perdita_Security::sync_uploads_block( true );
$__ub_text = (string) $__ub_read();
$ok( false === strpos( $__ub_text, 'Security uploads' ) && false === strpos( $__ub_text, '"x"' ) && 1 === substr_count( $__ub_text, '# BEGIN Perdita Security' ) && false !== strpos( $__ub_text, "A rule\n" ) && false !== strpos( $__ub_text, 'B rule' ), 'uploads block: the earlier block is replaced and the other rules stay' );
file_put_contents( $__ub_ht, "A rule\n\n" . $__ub_old );
Perdita_Security::sync_uploads_block( false );
$ok( "A rule\n" === $__ub_read(), 'uploads block: turning it off removes the earlier block too' );

$__ub_broken = "A\n# BEGIN Perdita Security\nDeny from all\nKEEP ME\n";
file_put_contents( $__ub_ht, $__ub_broken );
$__ub_res = Perdita_Security::sync_uploads_block( true );
$ok( is_wp_error( $__ub_res ) && $__ub_broken === $__ub_read(), 'uploads block: a BEGIN line with no END line stops the write, so no line is lost' );
unlink( $__ub_ht );

Perdita_Security::sync_uploads_block( true );
$GLOBALS['is_apache'] = false;
$ok( true === Perdita_Security::teardown() && null === $__ub_read(), 'uploads block: removal works after a move to nginx' );
$GLOBALS['is_apache'] = true;

/* ---------- module off, and a file Perdita can't change ---------- */

Perdita_Security::sync_uploads_block( true );
$__ub_down = new ReflectionMethod( 'Perdita_Core', 'shut_down_module' );
if ( PHP_VERSION_ID < 80100 ) {
	$__ub_down->setAccessible( true );
}
$__ub_down->invoke( $__ub_down->isStatic() ? null : perdita_core(), 'security' );
$ok( null === $__ub_read(), 'uploads block: the shutdown that module off and deactivation call removes the block' );

file_put_contents( $__ub_ht, "A rule\n" );
Perdita_Security::sync_uploads_block( true );
chmod( $__ub_ht, 0444 );
chmod( $__ub_dir, 0555 );
clearstatcache();
if ( ! wp_is_writable( $__ub_ht ) ) {
	$__ub_res = Perdita_Security::teardown();
	$ok( is_wp_error( $__ub_res ) && false !== strpos( $__ub_res->get_error_message(), $__ub_ht ), 'uploads block: a removal that fails returns an error naming the file' );

	$__ub_admin  = ( new ReflectionClass( 'Perdita_Security_Admin' ) )->newInstanceWithoutConstructor();
	$__ub_notice = new ReflectionMethod( 'Perdita_Security_Admin', 'uploads_leftover_notice' );
	if ( PHP_VERSION_ID < 80100 ) {
		$__ub_notice->setAccessible( true );
	}
	$__ub_print = static function ( $on ) use ( $__ub_admin, $__ub_notice ) {
		ob_start();
		$__ub_notice->invoke( $__ub_admin, array( 'block_uploads_php' => $on ) );
		return (string) ob_get_clean();
	};
	$__ub_html  = $__ub_print( false );
	$ok( false !== strpos( $__ub_html, esc_html( Perdita_Security::uploads_block_in_file() ) ) && false !== strpos( $__ub_html, '# BEGIN Perdita Security' ) && false === strpos( $__ub_html, 'A rule' ) && false !== strpos( $__ub_html, esc_html( $__ub_ht ) ), 'uploads block: the Security screen shows the exact lines to delete' );
	$ok( '' === $__ub_print( true ), 'uploads block: no notice while the setting is on' );
}
chmod( $__ub_dir, 0755 );
chmod( $__ub_ht, 0644 );

unlink( $__ub_ht );
rmdir( $__ub_dir );
remove_filter( 'upload_dir', $__ub_uploads, 99 );
$GLOBALS['is_apache'] = $__ub_was_apache;
