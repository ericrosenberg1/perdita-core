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

/* ------------------------------------------------------------------ */
/* Activation puts the browser cache block back, once                  */
/* ------------------------------------------------------------------ */

require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
$__wd_server_was = isset( $_SERVER['SERVER_SOFTWARE'] ) ? $_SERVER['SERVER_SOFTWARE'] : null; // phpcs:ignore
$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';
$__wd_core_was  = get_option( Perdita_Core::OPTION, null );
$__wd_cache_was = get_option( Perdita_Caching::OPTION, null );
$__wd_set_cache = function ( $browser_cache ) {
	$state = get_option( Perdita_Core::OPTION, array() );
	$state = is_array( $state ) ? $state : array();
	$state['modules']['caching'] = true;
	update_option( Perdita_Core::OPTION, $state, true );
	$cache = get_option( Perdita_Caching::OPTION, array() );
	$cache = is_array( $cache ) ? $cache : array();
	$cache['browser_cache'] = (bool) $browser_cache;
	update_option( Perdita_Caching::OPTION, $cache );
};
$__wd_put_back = function ( $core, $cache ) {
	if ( null === $core ) {
		delete_option( Perdita_Core::OPTION );
	} else {
		update_option( Perdita_Core::OPTION, $core, true );
	}
	if ( null === $cache ) {
		delete_option( Perdita_Caching::OPTION );
	} else {
		update_option( Perdita_Caching::OPTION, $cache );
	}
};
$__wd_writes = 0;
$__wd_count  = function ( $path ) use ( &$__wd_writes ) {
	++$__wd_writes;
	return $path;
};
// What the settings save's writer puts in the same file.
$__wd_expect_file = $__wd_tmp . 'expected.htaccess';
file_put_contents( $__wd_expect_file, $__wd_ht_wp );
Perdita_Caching::put_htaccess_rules( $__wd_expect_file );
$__wd_expect = (string) file_get_contents( $__wd_expect_file );
unlink( $__wd_expect_file );
$ok( 1 === substr_count( $__wd_expect, '# BEGIN Perdita Cache' ), 'wporg: put_htaccess_rules() writes one Perdita Cache block into the file it gets' );

if ( ! is_multisite() ) {
	$__wd_set_cache( true );
	file_put_contents( $__wd_ht, $__wd_ht_wp );
	Perdita_Core::on_activate( false );
	$ok( file_get_contents( $__wd_ht ) === $__wd_expect, 'wporg: a single site\'s activation puts back the block the settings save writes' );
	Perdita_Core::restore_network_browser_cache_block();
	$ok( file_get_contents( $__wd_ht ) === $__wd_expect, 'wporg: a second restore leaves one block, byte for byte' );

	$__wd_set_cache( false );
	file_put_contents( $__wd_ht, $__wd_ht_wp );
	Perdita_Core::on_activate( false );
	$ok( file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg: activation writes no block while the browser cache setting is off' );

	$__wd_set_cache( true );
	Perdita_Core::force_directory_build( false );
	Perdita_Core::on_activate( false );
	Perdita_Core::force_directory_build( true );
	$ok( file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg: the self-hosted build\'s activation leaves .htaccess alone' );
	$__wd_put_back( $__wd_core_was, $__wd_cache_was );
	// A single site can't run the network branch, so read its source.
	$__wd_m    = new ReflectionMethod( 'Perdita_Core', 'on_activate' );
	$__wd_body = implode( '', array_slice( (array) file( $__wd_m->getFileName() ), $__wd_m->getStartLine() - 1, $__wd_m->getEndLine() - $__wd_m->getStartLine() + 1 ) );
	$ok( (bool) preg_match( '/restore_current_blog\(\);\s*\}.*?if \( ! self::is_directory_build\(\) \) \{\s*return;\s*\}.*?self::restore_network_browser_cache_block\(\);\s*return;/s', $__wd_body ) && (bool) preg_match( '/if \( ! is_multisite\(\) \) \{\s*self::restore_browser_cache_block\(\);/', $__wd_body ), 'wporg: on_activate() restores the block once after the network loop, and a per-site pass on a network never writes it' );
	echo "SKIP  wporg: network activation checks (single site)\n";
} else {
	$__wd_main = (int) get_main_site_id();
	$__wd_sub  = 0;
	foreach ( array_map( 'intval', get_sites( array( 'fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id() ) ) ) as $__wd_id ) {
		if ( $__wd_id !== $__wd_main ) {
			$__wd_sub = $__wd_id;
			break;
		}
	}
	if ( ! $__wd_sub || get_current_blog_id() !== $__wd_main ) {
		echo "SKIP  wporg: network activation checks (run against the main site of a network with a sub-site)\n";
	} else {
		switch_to_blog( $__wd_sub );
		$__wd_sub_core  = get_option( Perdita_Core::OPTION, null );
		$__wd_sub_cache = get_option( Perdita_Caching::OPTION, null );
		$__wd_set_cache( true );
		file_put_contents( $__wd_ht, $__wd_ht_wp );
		Perdita_Core::on_activate( false );
		restore_current_blog();
		$ok( file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg multisite: a sub-site\'s own activation leaves the shared .htaccess alone' );

		$__wd_set_cache( true );
		Perdita_Core::on_activate( false );
		$ok( file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg multisite: the main site\'s per-site activation leaves the shared .htaccess alone' );

		// The round trip: the network deactivation's undo, then a network activation.
		file_put_contents( $__wd_ht, $__wd_expect );
		Perdita_Core::undo_config_writes();
		$ok( file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg multisite: the network deactivation\'s undo takes the block out' );
		add_filter( 'perdita_core_browser_cache_htaccess_path', $__wd_count, 1000 );
		$__wd_writes = 0;
		Perdita_Core::on_activate( true );
		remove_filter( 'perdita_core_browser_cache_htaccess_path', $__wd_count, 1000 );
		$ok( file_get_contents( $__wd_ht ) === $__wd_expect && 1 === $__wd_writes, 'wporg multisite: a network activation puts the block back once, from the main site (' . $__wd_writes . ' write)' );

		$__wd_set_cache( false );
		file_put_contents( $__wd_ht, $__wd_ht_wp );
		Perdita_Core::on_activate( true );
		$ok( file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg multisite: with the main site\'s browser cache off, a network activation writes no block though a sub-site has it on' );

		$__wd_set_cache( true );
		Perdita_Core::force_directory_build( false );
		Perdita_Core::on_activate( true );
		Perdita_Core::force_directory_build( true );
		$ok( file_get_contents( $__wd_ht ) === $__wd_ht_wp, 'wporg multisite: the self-hosted build\'s network activation leaves .htaccess alone' );

		switch_to_blog( $__wd_sub );
		$__wd_put_back( $__wd_sub_core, $__wd_sub_cache );
		restore_current_blog();
	}
	$__wd_put_back( $__wd_core_was, $__wd_cache_was );
}
if ( null === $__wd_server_was ) {
	unset( $_SERVER['SERVER_SOFTWARE'] );
} else {
	$_SERVER['SERVER_SOFTWARE'] = $__wd_server_was;
}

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
$ok( false === $__wd_desc['default'], 'wporg: the IndexNow descriptor is off by default' );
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

// The proxy notices from Forms and Subscriptions: the Dashboard, the Plugins
// screen, and Perdita's own screens in the directory build, everywhere in
// the self-hosted build.
require_once PERDITA_CORE_DIR . 'inc/modules/subscriptions/class-perdita-subscriptions.php';
$__wd_proxy = array(
	'Forms'         => array( 'Perdita_Forms', 'edit-perdita_form' ),
	'Subscriptions' => array( 'Perdita_Subscriptions', 'perdita_page_perdita-subscriptions' ),
);
foreach ( $__wd_proxy as $__wd_label => $__wd_p ) {
	list( $__wd_class, $__wd_own ) = $__wd_p;
	$__wd_was = get_option( $__wd_class::PROXY_IP_NOTICE_OPTION, null );
	update_option( $__wd_class::PROXY_IP_NOTICE_OPTION, 1, false );
	$__wd_show = function ( $screen ) use ( $__wd_class ) {
		set_current_screen( $screen );
		ob_start();
		call_user_func( array( $__wd_class, 'proxy_ip_notice' ) );
		return false !== strpos( (string) ob_get_clean(), 'perdita_dismiss_proxy_ip_notice' );
	};
	$ok( ! $__wd_show( 'edit-post' ) && ! $__wd_show( 'upload' ), 'wporg: the ' . $__wd_label . ' proxy notice stays off the Posts and Media screens' );
	$ok( $__wd_show( 'dashboard' ) && $__wd_show( 'plugins' ) && $__wd_show( $__wd_own ), 'wporg: the ' . $__wd_label . ' proxy notice shows on the Dashboard, the Plugins screen, and ' . $__wd_own );
	Perdita_Core::force_directory_build( false );
	$ok( $__wd_show( 'edit-post' ), 'wporg: the self-hosted build keeps the ' . $__wd_label . ' proxy notice on every screen' );
	Perdita_Core::force_directory_build( true );
	if ( null === $__wd_was ) {
		delete_option( $__wd_class::PROXY_IP_NOTICE_OPTION );
	} else {
		update_option( $__wd_class::PROXY_IP_NOTICE_OPTION, $__wd_was, false );
	}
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

// Theme notice: plain text and this site's own theme screens. With the theme
// installed (this rig), no off-site link. With no Perdita theme on the site,
// one link to the theme's download page, since the Add Themes search finds
// nothing until the directory lists the theme.
ob_start();
perdita_core_missing_theme_notice();
$__wd_tn = (string) ob_get_clean();
$ok( false !== strpos( $__wd_tn, 'themes.php?search=perdita' ) || false !== strpos( $__wd_tn, 'theme-install.php?search=perdita' ), 'wporg: the theme notice links to this site\'s theme screens' );
preg_match_all( '/href="([^"]+)"/', $__wd_tn, $__wd_hrefs );
$__wd_offsite = array_filter(
	$__wd_hrefs[1],
	function ( $h ) {
		return 0 !== strpos( html_entity_decode( $h ), admin_url() );
	}
);
$ok( ! $__wd_offsite, 'wporg: the theme notice has no off-site link while the theme is installed' );
$__wd_main = (string) file_get_contents( PERDITA_CORE_DIR . 'perdita-core.php' );
$ok( 1 === substr_count( $__wd_main, "esc_url( 'https://perdita.app/download' )" ) && (bool) preg_match( '/! \$installed && current_user_can\( \'install_themes\' \).*?perdita\.app\/download.*?\} else \{/s', $__wd_main ), 'wporg: the theme notice links to the download page once, only when no Perdita theme is installed' );
unset( $__wd_main );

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

	// The warning's wording, true in each build and state.
	$__wd_alone = 'Perdita leaves the file alone';
	$__wd_later = 'Perdita deletes the file for you once no other SEO plugin is active.';
	$__wd_cant  = 'Perdita couldn\'t delete the file, so delete it yourself';
	file_put_contents( $__wd_llms, "# Site\n\n> Generated by Yoast SEO v26, this is an llms.txt file\n" );
	$__wd_w = Perdita_SEO_Admin::llms_warning( 'llms.txt', 'Yoast SEO', true );
	$ok( false !== strpos( $__wd_w, $__wd_later ) && false === strpos( $__wd_w, $__wd_alone ), 'wporg: self-hosted, with another SEO plugin active, the llms.txt warning says Perdita deletes the marked file once no other SEO plugin is active' );
	$__wd_w = Perdita_SEO_Admin::llms_warning( 'llms.txt', 'Yoast SEO', false );
	$ok( false !== strpos( $__wd_w, $__wd_cant ) && false === strpos( $__wd_w, $__wd_alone ), 'wporg: self-hosted, with no other SEO plugin active, a marked llms.txt that still stands gets the "couldn\'t delete" wording' );
	$ok( false !== strpos( $__wd_render(), esc_html( $__wd_cant ) ), 'wporg: self-hosted, the SEO Tools tab prints the "couldn\'t delete" wording for a marked llms.txt' );
	chmod( $__wd_llms, 0444 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	clearstatcache();
	if ( ! is_writable( $__wd_llms ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		$__wd_w = Perdita_SEO_Admin::llms_warning( 'llms.txt', 'Yoast SEO', true );
		$ok( false !== strpos( $__wd_w, $__wd_cant ), 'wporg: self-hosted, a marked llms.txt Perdita can\'t write gets the "delete it yourself" wording, even with another SEO plugin active' );
	} else {
		echo "SKIP  wporg: llms.txt read-only wording (this user can write a 0444 file)\n";
	}
	chmod( $__wd_llms, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	$__wd_w = Perdita_SEO_Admin::llms_warning( 'llms.txt', '', true ) . Perdita_SEO_Admin::llms_warning( 'llms.txt', '', false );
	$ok( 2 === substr_count( $__wd_w, $__wd_alone ), 'wporg: self-hosted, an unmarked llms.txt keeps the "leaves the file alone" wording in every state' );
	Perdita_Core::force_directory_build( true );
	$__wd_w = Perdita_SEO_Admin::llms_warning( 'llms.txt', 'Yoast SEO', true ) . Perdita_SEO_Admin::llms_warning( 'llms.txt', 'Yoast SEO', false ) . Perdita_SEO_Admin::llms_warning( 'llms.txt', '', false );
	$ok( 3 === substr_count( $__wd_w, $__wd_alone ) && false === strpos( $__wd_w, $__wd_later ) && false === strpos( $__wd_w, $__wd_cant ), 'wporg: the directory build says "Perdita leaves the file alone" for a marked and an unmarked llms.txt in every state' );
	if ( file_exists( $__wd_llms ) ) {
		wp_delete_file( $__wd_llms );
	}
	$ok( '' === trim( preg_replace( '/[\s\S]*<h2>llms\.txt<\/h2>([\s\S]*?)<p>An index[\s\S]*/', '$1', $__wd_render() ) ), 'wporg: the SEO Tools tab shows no llms.txt warning with no file' );
} else {
	echo "SKIP  wporg: llms.txt already exists in the site root, leaving it alone\n";
}

/* ------------------------------------------------------------------ */
/* MCP: the SEO fields appear only while something stores them          */
/* ------------------------------------------------------------------ */

require_once PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp.php';
$__wd_seo_listeners = isset( $GLOBALS['wp_filter']['perdita_seo_update_post_fields'] ) ? $GLOBALS['wp_filter']['perdita_seo_update_post_fields'] : null;
unset( $GLOBALS['wp_filter']['perdita_seo_update_post_fields'] );
$__wd_tools = function () {
	$out = array();
	foreach ( Perdita_MCP::tool_definitions( perdita_core() ) as $def ) {
		$out[ $def['name'] ] = $def;
	}
	return $out;
};
$__wd_defs = $__wd_tools();
$__wd_all  = wp_json_encode( $__wd_defs );
$ok( ! isset( $__wd_defs['create_post']['inputSchema']['properties']['seo_title'] ) && ! isset( $__wd_defs['update_post']['inputSchema']['properties']['focus_keyphrase'] ), 'wporg: with nothing storing them, the MCP schemas list no SEO fields' );
$ok( false === strpos( (string) $__wd_all, 'Perdita Pro' ), 'wporg: no MCP tool definition names Perdita Pro' );
$__wd_mcp    = ( new ReflectionClass( 'Perdita_MCP' ) )->newInstanceWithoutConstructor();
$__wd_update = ( new ReflectionClass( 'Perdita_MCP' ) )->getMethod( 'tool_update_post' );
$__wd_create = ( new ReflectionClass( 'Perdita_MCP' ) )->getMethod( 'tool_create_post' );
if ( PHP_VERSION_ID < 80100 ) {
	$__wd_update->setAccessible( true );
	$__wd_create->setAccessible( true );
}
$__wd_user2 = get_current_user_id();
wp_set_current_user( 1 );
$__wd_post = wp_insert_post( array( 'post_title' => 'Perdita wporg MCP', 'post_content' => 'x', 'post_status' => 'draft' ) );
$__wd_res  = $__wd_update->invoke( $__wd_mcp, array( 'id' => $__wd_post, 'seo_title' => 'x' ) );
$ok( ! empty( $__wd_res['isError'] ) && false !== strpos( (string) wp_json_encode( $__wd_res ), 'seo_title' ), 'wporg: update_post refuses SEO fields nothing stores, and names them' );
$__wd_count = (int) wp_count_posts()->draft;
$__wd_res   = $__wd_create->invoke( $__wd_mcp, array( 'title' => 'Perdita wporg MCP 2', 'content' => 'x', 'seo_description' => 'y' ) );
$ok( ! empty( $__wd_res['isError'] ) && (int) wp_count_posts()->draft === $__wd_count, 'wporg: create_post refuses SEO fields nothing stores, before it makes a post' );
$__wd_listener = function () {};
add_action( 'perdita_seo_update_post_fields', $__wd_listener, 10, 2 );
$__wd_defs = $__wd_tools();
$ok( isset( $__wd_defs['create_post']['inputSchema']['properties']['seo_title'] ) && 8 === count( array_intersect( array( 'seo_title', 'seo_description', 'focus_keyphrase', 'canonical', 'noindex', 'og_title', 'og_description', 'schema_type' ), array_keys( $__wd_defs['update_post']['inputSchema']['properties'] ) ) ), 'wporg: with a module storing them, the MCP schemas list all eight SEO fields' );
$__wd_res = $__wd_update->invoke( $__wd_mcp, array( 'id' => $__wd_post, 'seo_title' => 'x' ) );
$ok( empty( $__wd_res['isError'] ), 'wporg: update_post accepts SEO fields once a module stores them' );
remove_action( 'perdita_seo_update_post_fields', $__wd_listener, 10 );
wp_delete_post( $__wd_post, true );
if ( null !== $__wd_seo_listeners ) {
	$GLOBALS['wp_filter']['perdita_seo_update_post_fields'] = $__wd_seo_listeners;
}
wp_set_current_user( $__wd_user2 );

/* ------------------------------------------------------------------ */
/* Switch: no plugin's activation changes                               */
/* ------------------------------------------------------------------ */

foreach ( array( 'source', 'target', 'php-config', 'backups', 'leftovers', '', 'admin', 'catalog' ) as $__wd_part ) {
	$__wd_file = PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch' . ( '' === $__wd_part ? '' : '-' . $__wd_part ) . '.php';
	if ( is_readable( $__wd_file ) ) {
		require_once $__wd_file;
	}
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$__wd_stub_dir = WP_PLUGIN_DIR . '/wp-super-cache';
if ( ! file_exists( $__wd_stub_dir ) ) {
	wp_mkdir_p( $__wd_stub_dir );
	file_put_contents( $__wd_stub_dir . '/wp-cache.php', "<?php\n/**\n * Plugin Name: WP Super Cache\n */\n" );
	wp_clean_plugins_cache( false );
	activate_plugin( 'wp-super-cache/wp-cache.php' );
	$__wd_state_was = get_option( Perdita_Switch::STATE, null );
	update_option( Perdita_Switch::STATE, array( 'wp-super-cache' => array( 'skipped' => time() ) ), false );
	wp_set_current_user( 1 );

	$__wd_ans = Perdita_Switch::deactivate( 'wp-super-cache' );
	$ok( is_plugin_active( 'wp-super-cache/wp-cache.php' ) && empty( $__wd_ans['ok'] ) && false !== strpos( (string) $__wd_ans['message'], 'Plugins screen' ), 'wporg: Switch deactivate leaves the plugin active and points to the Plugins screen' );

	$__wd_ui = new Perdita_Switch_Admin();
	ob_start();
	$__wd_ui->page();
	$__wd_html = (string) ob_get_clean();
	$ok( false !== strpos( $__wd_html, 'WP Super Cache is still active' ) && false !== strpos( $__wd_html, 'plugins.php?s=WP' ), 'wporg: the Switch card says the old plugin is still active and links to the Plugins screen searched for it' );
	$ok( false === strpos( $__wd_html, 'value="deactivate"' ) && false === strpos( $__wd_html, 'pds-locked' ) && false === strpos( $__wd_html, 'Perdita Pro' ), 'wporg: the Switch screen has no Deactivate form, no locked card, and no Perdita Pro line' );

	deactivate_plugins( 'wp-super-cache/wp-cache.php', true );
	unlink( $__wd_stub_dir . '/wp-cache.php' );
	rmdir( $__wd_stub_dir );
	wp_clean_plugins_cache( false );
	if ( null === $__wd_state_was ) {
		delete_option( Perdita_Switch::STATE );
	} else {
		update_option( Perdita_Switch::STATE, $__wd_state_was, false );
	}
	wp_set_current_user( $__wd_user2 );
} else {
	echo "SKIP  wporg: a wp-super-cache folder already exists, leaving it alone\n";
}

/* ------------------------------------------------------------------ */
/* The strip step                                                       */
/* ------------------------------------------------------------------ */

$__wd_node   = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
$__wd_python = trim( (string) shell_exec( 'command -v python3 2>/dev/null' ) );
if ( '' !== $__wd_node && '' !== $__wd_python ) {
	$__wd_out  = array();
	$__wd_code = 1;
	exec( escapeshellarg( $__wd_node ) . ' --test ' . escapeshellarg( PERDITA_CORE_DIR . 'tests/wporg-strip.test.mjs' ) . ' 2>&1', $__wd_out, $__wd_code );
	$ok( 0 === $__wd_code, 'wporg: node strip-step tests pass (tests/wporg-strip.test.mjs)' . ( 0 === $__wd_code ? '' : "\n" . implode( "\n", array_slice( $__wd_out, -30 ) ) ) );
} else {
	echo "SKIP  wporg strip-step tests (node or python3 not on PATH)\n";
}

/* ------------------------------------------------------------------ */
/* The build, never a file on disk, decides is_directory_build()        */
/* ------------------------------------------------------------------ */

// Each copy of the class loads in a child PHP process from a folder with no
// updater file. The self-hosted source still answers false there, and the
// copy the strip step cut has no build check left at all.
$__wd_php = defined( 'PHP_BINARY' ) && is_executable( PHP_BINARY ) && 'cli' === PHP_SAPI ? PHP_BINARY : '';
if ( '' !== $__wd_php && '' !== $__wd_python ) {
	$__wd_runner = "<?php\ndefine( 'ABSPATH', __DIR__ . '/' );\ndefine( 'PERDITA_CORE_DIR', __DIR__ . '/' );\nrequire __DIR__ . '/inc/class-perdita-core.php';\nif ( ! method_exists( 'Perdita_Core', 'is_directory_build' ) ) {\n\techo 'none';\n\texit;\n}\n\$a = Perdita_Core::is_directory_build();\nPerdita_Core::force_directory_build( ! \$a );\n\$b = Perdita_Core::is_directory_build();\nPerdita_Core::force_directory_build( null );\necho var_export( \$a, true ) . ' ' . var_export( \$b, true ) . ' ' . var_export( Perdita_Core::is_directory_build(), true );\n";
	foreach ( array( 'selfhosted' => 'false true false', 'wporg' => 'none' ) as $__wd_variant => $__wd_want ) {
		$__wd_dir = $__wd_tmp . 'build-' . $__wd_variant . '/';
		wp_mkdir_p( $__wd_dir . 'inc' );
		copy( PERDITA_CORE_DIR . 'inc/class-perdita-core.php', $__wd_dir . 'inc/class-perdita-core.php' );
		file_put_contents( $__wd_dir . 'run.php', $__wd_runner );
		$__wd_code = 0;
		if ( 'wporg' === $__wd_variant ) {
			$__wd_out = array();
			exec( escapeshellarg( $__wd_python ) . ' ' . escapeshellarg( PERDITA_CORE_DIR . 'bin/wporg-strip.py' ) . ' strip ' . escapeshellarg( $__wd_dir . 'inc' ) . ' 2>&1', $__wd_out, $__wd_code );
		}
		$__wd_src = (string) file_get_contents( $__wd_dir . 'inc/class-perdita-core.php' );
		$__wd_out = array();
		$__wd_lint = 1;
		exec( escapeshellarg( $__wd_php ) . ' -l ' . escapeshellarg( $__wd_dir . 'inc/class-perdita-core.php' ) . ' 2>&1', $__wd_out, $__wd_lint );
		$__wd_got = trim( (string) shell_exec( escapeshellarg( $__wd_php ) . ' ' . escapeshellarg( $__wd_dir . 'run.php' ) . ' 2>&1' ) );
		$ok( 0 === $__wd_code && 0 === $__wd_lint && ! file_exists( $__wd_dir . 'inc/class-perdita-core-updater.php' ), 'wporg: the ' . $__wd_variant . ' copy of the core class passes php -l with no updater file beside it' );
		$ok( $__wd_want === $__wd_got, 'wporg: with no updater file, the ' . $__wd_variant . ' copy ' . ( 'none' === $__wd_want ? 'has no is_directory_build() left' : 'answers is_directory_build() false, and force_directory_build() flips it' ) . ' (got ' . $__wd_got . ')' );
		if ( 'wporg' === $__wd_variant ) {
			$ok( false === strpos( $__wd_src, 'wporg-strip' ) && false === strpos( $__wd_src, 'directory_build' ), 'wporg: the strip step leaves no marker text and no build check in the core class' );
		}
		foreach ( array( 'inc/class-perdita-core.php', 'run.php' ) as $__wd_f ) {
			if ( is_file( $__wd_dir . $__wd_f ) ) {
				unlink( $__wd_dir . $__wd_f );
			}
		}
		@rmdir( $__wd_dir . 'inc' ); // phpcs:ignore
		@rmdir( $__wd_dir ); // phpcs:ignore
	}
} else {
	echo "SKIP  wporg: is_directory_build() build checks (no CLI PHP or python3)\n";
}

/* ------------------------------------------------------------------ */
/* Done                                                                 */
/* ------------------------------------------------------------------ */

Perdita_Core::force_directory_build( null );
$ok( ! Perdita_Core::is_directory_build(), 'wporg: force_directory_build( null ) returns to the build\'s own answer' );
$ok( (string) @file_get_contents( ABSPATH . 'wp-config.php' ) === $__wd_live_config, 'wporg: the live wp-config.php never changed' ); // phpcs:ignore
$ok( ( is_file( $__wd_live_root ) ? (string) file_get_contents( $__wd_live_root ) : null ) === $__wd_live_ht, 'wporg: the live .htaccess never changed' );
foreach ( (array) glob( $__wd_tmp . '{,.}*', GLOB_BRACE ) as $__wd_f ) {
	if ( is_file( $__wd_f ) ) {
		unlink( $__wd_f );
	}
}
@rmdir( $__wd_tmp ); // phpcs:ignore
