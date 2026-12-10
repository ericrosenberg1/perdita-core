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
/* Notices: screens, dismissal, and the theme notice                    */
/* ------------------------------------------------------------------ */

require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
$__wd_user = get_current_user_id();
wp_set_current_user( 1 );
$__wd_screen_was = isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen'] : null;

set_current_screen( 'dashboard' );
$ok( Perdita_Core::notice_screen_ok(), 'wporg: a site-wide notice may show on the Dashboard' );
set_current_screen( 'edit-post' );
$ok( ! Perdita_Core::notice_screen_ok( array( 'perdita' ) ), 'wporg: a site-wide notice stays off the Posts screen' );
set_current_screen( 'toplevel_page_perdita' );
$ok( Perdita_Core::notice_screen_ok( array( 'perdita' ) ), 'wporg: a notice may show on its own Perdita screen' );
Perdita_Core::force_directory_build( false );
set_current_screen( 'edit-post' );
$ok( Perdita_Core::notice_screen_ok(), 'wporg: the self-hosted build keeps notices on every screen' );
Perdita_Core::force_directory_build( true );

// Turnstile key error: the Dashboard and its own screens only.
$__wd_ts_before = get_option( Perdita_Forms::TURNSTILE_KEY_ERROR_OPTION, null );
update_option( Perdita_Forms::TURNSTILE_KEY_ERROR_OPTION, 1, false );
set_current_screen( 'edit-post' );
ob_start();
Perdita_Forms::turnstile_key_error_notice();
$ok( '' === trim( (string) ob_get_clean() ), 'wporg: the Turnstile key notice stays off the Posts screen' );
set_current_screen( 'dashboard' );
ob_start();
Perdita_Forms::turnstile_key_error_notice();
$ok( false !== strpos( (string) ob_get_clean(), 'Spam Protection' ), 'wporg: the Turnstile key notice shows on the Dashboard with the screen that fixes it' );
if ( null === $__wd_ts_before ) {
	delete_option( Perdita_Forms::TURNSTILE_KEY_ERROR_OPTION );
} else {
	update_option( Perdita_Forms::TURNSTILE_KEY_ERROR_OPTION, $__wd_ts_before, false );
}

// Version notice: a dismissal holds for one mix of versions.
$__wd_drift = array( 'theme' => '9.9.9', 'core' => '9.9.8' );
delete_user_meta( 1, PERDITA_CORE_VERSION_NOTICE_META );
$ok( ! perdita_core_version_notice_dismissed( $__wd_drift ), 'wporg: the out-of-step notice shows before a dismissal' );
update_user_meta( 1, PERDITA_CORE_VERSION_NOTICE_META, perdita_core_version_notice_key( $__wd_drift ) );
$ok( perdita_core_version_notice_dismissed( $__wd_drift ), 'wporg: a dismissal hides the out-of-step notice for the same versions' );
$ok( ! perdita_core_version_notice_dismissed( array( 'theme' => '9.9.9', 'core' => '9.9.7' ) ), 'wporg: the out-of-step notice comes back for a new mix of versions' );
ob_start();
perdita_core_render_version_notice( $__wd_drift );
$__wd_vn = (string) ob_get_clean();
$ok( false !== strpos( $__wd_vn, 'perdita_core_dismiss_version_notice' ) && false !== strpos( $__wd_vn, '_wpnonce' ), 'wporg: the out-of-step notice carries a nonced Dismiss link' );
delete_user_meta( 1, PERDITA_CORE_VERSION_NOTICE_META );

// Theme notice: plain text, this site's own theme screens, no off-site link.
ob_start();
perdita_core_directory_theme_notice();
$__wd_tn = (string) ob_get_clean();
$ok( false !== strpos( $__wd_tn, 'themes.php?search=perdita' ) || false !== strpos( $__wd_tn, 'theme-install.php?search=perdita' ), 'wporg: the theme notice links to this site\'s theme screens' );
preg_match_all( '/href="([^"]+)"/', $__wd_tn, $__wd_hrefs );
$__wd_offsite = array_filter(
	$__wd_hrefs[1],
	function ( $h ) {
		return 0 !== strpos( html_entity_decode( $h ), admin_url() );
	}
);
$ok( ! $__wd_offsite, 'wporg: the theme notice has no off-site link' );

if ( $__wd_screen_was ) {
	$GLOBALS['current_screen'] = $__wd_screen_was;
} else {
	unset( $GLOBALS['current_screen'] );
}
wp_set_current_user( $__wd_user );

/* ------------------------------------------------------------------ */
/* llms.txt: the directory build deletes nothing                        */
/* ------------------------------------------------------------------ */

require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-llms.php';
$__wd_llms = ABSPATH . 'llms.txt';
if ( ! file_exists( $__wd_llms ) && wp_is_writable( ABSPATH ) ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-admin.php';
	$__wd_seo_before = perdita_core()->seo->get( 'llms_txt', true );
	$__wd_render     = function () {
		$admin = new Perdita_SEO_Admin( perdita_core()->seo );
		ob_start();
		$admin->page_tools();
		return (string) ob_get_clean();
	};

	file_put_contents( $__wd_llms, "# Site\n\n> Generated by All in One SEO v5.0.3, this is an llms.txt file\n" );
	$__wd_removed = Perdita_SEO_Llms::remove_foreign_static_files( true );
	$ok( array() === $__wd_removed && file_exists( $__wd_llms ), 'wporg: the directory build keeps an llms.txt AIOSEO wrote' );
	$ok( array( 'llms.txt' => 'All in One SEO' ) === Perdita_SEO_Llms::static_files(), 'wporg: static_files() names the generator of a marked llms.txt' );
	$__wd_tools = $__wd_render();
	$ok( false !== strpos( $__wd_tools, 'physical llms.txt file that All in One SEO wrote' ), 'wporg: the SEO Tools tab tells the owner about the marked llms.txt and its generator' );

	file_put_contents( $__wd_llms, "# Written by hand\n" );
	Perdita_SEO_Llms::remove_foreign_static_files( true );
	$ok( file_exists( $__wd_llms ), 'wporg: the directory build keeps an llms.txt the owner wrote' );
	$__wd_tools = $__wd_render();
	$ok( false !== strpos( $__wd_tools, 'physical llms.txt file. The web server' ), 'wporg: the SEO Tools tab tells the owner about an unmarked llms.txt' );

	Perdita_Core::force_directory_build( false );
	file_put_contents( $__wd_llms, "# Site\n\n> Generated by Yoast SEO v26, this is an llms.txt file\n" );
	$__wd_removed = Perdita_SEO_Llms::remove_foreign_static_files( true );
	$ok( in_array( 'llms.txt', $__wd_removed, true ) && ! file_exists( $__wd_llms ), 'wporg: the self-hosted build still deletes a marked llms.txt' );
	Perdita_Core::force_directory_build( true );
	if ( file_exists( $__wd_llms ) ) {
		wp_delete_file( $__wd_llms );
	}
	$ok( '' === trim( preg_replace( '/[\s\S]*<h2>llms\.txt<\/h2>([\s\S]*?)<p>An index[\s\S]*/', '$1', $__wd_render() ) ), 'wporg: the SEO Tools tab shows no llms.txt warning with no file' );
} else {
	echo "SKIP  wporg: llms.txt already exists in the site root, leaving it alone\n";
}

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
