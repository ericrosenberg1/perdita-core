<?php
/**
 * Directory-build checks.
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope, so $ok() and the counters are the ones
 * defined there.
 *
 * The source tree carries the self-hosted build, so these checks force
 * Perdita_Core::is_directory_build() on, run the directory branch, and reset
 * the override at the end. tests/wporg-build.php runs against the real
 * directory zip.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . 'wp-admin/includes/file.php';
$__wd_tmp = trailingslashit( get_temp_dir() ) . 'perdita-wd-' . wp_generate_password( 8, false ) . '/';
wp_mkdir_p( $__wd_tmp );
$__wd_live_config = (string) @file_get_contents( ABSPATH . 'wp-config.php' ); // phpcs:ignore
$__wd_live_root   = get_home_path() . '.htaccess';
$__wd_live_ht     = is_file( $__wd_live_root ) ? (string) file_get_contents( $__wd_live_root ) : null;

Perdita_Core::force_directory_build( true );
$ok( Perdita_Core::is_directory_build(), 'wporg: force_directory_build( true ) turns the directory branch on' );

/* ------------------------------------------------------------------ */
/* Deactivation takes back only what Perdita wrote                      */
/* ------------------------------------------------------------------ */

require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-backups.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-leftovers.php';

$__wd_cfg = $__wd_tmp . 'wp-config.php';
$__wd_ht  = $__wd_tmp . '.htaccess';
$__wd_cfg_filter = function () use ( $__wd_cfg ) {
	return $__wd_cfg;
};
$__wd_ht_filter  = function () use ( $__wd_ht ) {
	return $__wd_ht;
};
add_filter( 'perdita_switch_wp_config_path', $__wd_cfg_filter, 999 );
add_filter( 'perdita_core_browser_cache_htaccess_path', $__wd_ht_filter, 999 );

$__wd_cfg_base = "<?php\ndefine( 'DB_NAME', 'x' );\n";
$__wd_cfg_tail = "/* That's all, stop editing! */\nrequire_once ABSPATH . 'wp-settings.php';\n";
$__wd_ht_wp    = "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n";
$__wd_ht_ours  = "# BEGIN Perdita Cache\n<IfModule mod_expires.c>\nExpiresActive On\n</IfModule>\n# END Perdita Cache\n";
$__wd_dropin   = trailingslashit( WP_CONTENT_DIR ) . 'advanced-cache.php';
$__wd_dropin_before = is_file( $__wd_dropin ) ? (string) file_get_contents( $__wd_dropin ) : null;
if ( null !== $__wd_dropin_before ) {
	rename( $__wd_dropin, $__wd_dropin . '.wd-hold' );
}

// 1. Perdita's own line and block come out.
file_put_contents( $__wd_cfg, $__wd_cfg_base . Perdita_Switch_Leftovers::WP_CACHE_LINE . "\n" . $__wd_cfg_tail );
file_put_contents( $__wd_ht, $__wd_ht_ours . $__wd_ht_wp );
update_option( Perdita_Switch_Leftovers::WP_CACHE_ADDED, array( 'caching-screen' => time() ), false );
$__wd_out = Perdita_Core::undo_config_writes();
$ok( ! empty( $__wd_out['wp_cache'] ) && file_get_contents( $__wd_cfg ) === $__wd_cfg_base . $__wd_cfg_tail, 'wporg: deactivation takes out the WP_CACHE line Perdita wrote' );
$ok( false === get_option( Perdita_Switch_Leftovers::WP_CACHE_ADDED ), 'wporg: deactivation clears the WP_CACHE record with the line' );
$ok( ! empty( $__wd_out['htaccess'] ) && file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg: deactivation takes out the Perdita Cache block and keeps WordPress\'s block byte for byte' );

// 2. A line someone else wrote stays.
$__wd_foreign = $__wd_cfg_base . "define( 'WP_CACHE', true ); // Added by WP Rocket\n" . $__wd_cfg_tail;
file_put_contents( $__wd_cfg, $__wd_foreign );
file_put_contents( $__wd_ht, "# BEGIN WP Rocket\nX\n# END WP Rocket\n" . $__wd_ht_wp );
$__wd_out = Perdita_Core::undo_config_writes();
$ok( empty( $__wd_out['wp_cache'] ) && file_get_contents( $__wd_cfg ) === $__wd_foreign, 'wporg: deactivation leaves a WP_CACHE line another tool wrote' );
$ok( empty( $__wd_out['htaccess'] ) && file_get_contents( $__wd_ht ) === "# BEGIN WP Rocket\nX\n# END WP Rocket\n" . $__wd_ht_wp, 'wporg: deactivation leaves another plugin\'s .htaccess block' );

// 3. Perdita's line stays while another plugin's drop-in still needs it.
file_put_contents( $__wd_cfg, $__wd_cfg_base . Perdita_Switch_Leftovers::WP_CACHE_LINE . "\n" . $__wd_cfg_tail );
file_put_contents( $__wd_dropin, "<?php\n// another cache plugin\n" );
$__wd_out = Perdita_Core::undo_config_writes();
$ok( empty( $__wd_out['wp_cache'] ) && false !== strpos( (string) file_get_contents( $__wd_cfg ), Perdita_Switch_Leftovers::WP_CACHE_LINE ), 'wporg: deactivation keeps Perdita\'s WP_CACHE line while another advanced-cache.php sits in wp-content' );
unlink( $__wd_dropin );

// 4. Two copies of the line prove nothing, so both stay.
$__wd_twice = $__wd_cfg_base . Perdita_Switch_Leftovers::WP_CACHE_LINE . "\n" . Perdita_Switch_Leftovers::WP_CACHE_LINE . "\n" . $__wd_cfg_tail;
file_put_contents( $__wd_cfg, $__wd_twice );
Perdita_Core::undo_config_writes();
$ok( file_get_contents( $__wd_cfg ) === $__wd_twice, 'wporg: deactivation leaves wp-config.php alone when Perdita\'s line shows up twice' );

if ( null !== $__wd_dropin_before ) {
	rename( $__wd_dropin . '.wd-hold', $__wd_dropin );
}
remove_filter( 'perdita_switch_wp_config_path', $__wd_cfg_filter, 999 );
remove_filter( 'perdita_core_browser_cache_htaccess_path', $__wd_ht_filter, 999 );
delete_option( Perdita_Switch_Leftovers::WP_CACHE_ADDED );

/* ------------------------------------------------------------------ */
/* IndexNow is opt-in in the directory build                            */
/* ------------------------------------------------------------------ */

$__wd_state_before = get_option( Perdita_Core::OPTION );
$__wd_state        = is_array( $__wd_state_before ) ? $__wd_state_before : array();
unset( $__wd_state['modules']['indexnow'] );
update_option( Perdita_Core::OPTION, $__wd_state, true );
$ok( false === perdita_core()->modules->is_enabled( 'indexnow' ), 'wporg: on a fresh install the directory build leaves IndexNow off' );
Perdita_Core::force_directory_build( false );
$ok( true === perdita_core()->modules->is_enabled( 'indexnow' ), 'wporg: on a fresh install the self-hosted build keeps IndexNow on' );
Perdita_Core::force_directory_build( true );
$__wd_state['modules']['indexnow'] = true;
update_option( Perdita_Core::OPTION, $__wd_state, true );
$ok( true === perdita_core()->modules->is_enabled( 'indexnow' ), 'wporg: a stored "on" from a self-hosted site stays on in the directory build' );
$__wd_state['modules']['indexnow'] = false;
update_option( Perdita_Core::OPTION, $__wd_state, true );
$ok( false === perdita_core()->modules->is_enabled( 'indexnow' ), 'wporg: a stored "off" stays off' );
update_option( Perdita_Core::OPTION, $__wd_state_before, true );

$__wd_desc = include PERDITA_CORE_DIR . 'inc/modules/indexnow/module.php';
$ok( isset( $__wd_desc['directory_default'] ) && false === $__wd_desc['directory_default'], 'wporg: the IndexNow descriptor sets directory_default to false' );
$ok( isset( $__wd_desc['disclosure']['link'] ) && 'https://www.indexnow.org/' === $__wd_desc['disclosure']['link'] && false !== strpos( $__wd_desc['disclosure']['text'], 'URL of each post you publish or update' ), 'wporg: the Modules screen says what IndexNow sends and to whom, with a link to indexnow.org' );

/* ------------------------------------------------------------------ */
/* Done                                                                 */
/* ------------------------------------------------------------------ */

Perdita_Core::force_directory_build( null );
$ok( ! Perdita_Core::is_directory_build(), 'wporg: force_directory_build( null ) returns to the file check' );
$ok( (string) @file_get_contents( ABSPATH . 'wp-config.php' ) === $__wd_live_config, 'wporg: the live wp-config.php never changed' ); // phpcs:ignore
$ok( ( is_file( $__wd_live_root ) ? (string) file_get_contents( $__wd_live_root ) : null ) === $__wd_live_ht, 'wporg: the live .htaccess never changed' );
foreach ( (array) glob( $__wd_tmp . '{,.}*', GLOB_BRACE ) as $__wd_f ) {
	if ( is_file( $__wd_f ) ) {
		unlink( $__wd_f );
	}
}
@rmdir( $__wd_tmp ); // phpcs:ignore
