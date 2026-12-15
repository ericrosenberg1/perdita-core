<?php
/**
 * Checks for the wordpress.org build of Perdita Core (bin/build-release.sh
 * --wporg).
 *
 * Not part of tests/smoke.php: the full suite tests the updater, the Pro
 * catalog, and the Switch deactivation that this build removes. Run it
 * against a WordPress whose plugins/perdita-core is the EXTRACTED wporg zip,
 * loaded as an admin request so every module builds its screens:
 *
 *   php -r 'define( "WP_ADMIN", true ); require "/path/to/wp-load.php";
 *           require ABSPATH . "wp-admin/includes/admin.php";
 *           require "/path/to/perdita-core-repo/tests/wporg-build.php";'
 *
 * Turn on every module first (wp eval, or the Modules screen) to render
 * every module's screen. Exits non-zero on any failure.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

$wc_pass = 0;
$wc_fail = 0;
$wc_ok   = static function ( $cond, $label ) use ( &$wc_pass, &$wc_fail ) {
	if ( $cond ) {
		++$wc_pass;
		echo 'PASS  ' . $label . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI harness.
	} else {
		++$wc_fail;
		echo 'FAIL  ' . $label . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI harness.
	}
};

// --- the build itself ------------------------------------------------------------
$wc_ok( function_exists( 'perdita_core' ) && Perdita_Core::is_booted(), 'Perdita Core boots' );
$wc_ok( Perdita_Core::is_directory_build(), 'Perdita Core knows it is the directory build' );
Perdita_Core::force_directory_build( false );
$wc_forced = Perdita_Core::is_directory_build();
Perdita_Core::force_directory_build( null );
$wc_ok( false === $wc_forced && Perdita_Core::is_directory_build(), 'force_directory_build() still overrides the answer, and null returns to true' );
$wc_method = new ReflectionMethod( 'Perdita_Core', 'is_directory_build' );
$wc_body   = implode( '', array_slice( (array) file( $wc_method->getFileName() ), $wc_method->getStartLine() - 1, $wc_method->getEndLine() - $wc_method->getStartLine() + 1 ) );
$wc_ok( false === strpos( $wc_body, 'file_exists' ) && false === strpos( $wc_body, '$directory = false' ) && false !== strpos( $wc_body, '$directory = true' ), 'is_directory_build() answers true from the build itself, with no file check and no self-hosted answer left' );
$wc_ok( ! file_exists( PERDITA_CORE_DIR . 'inc/class-perdita-core-updater.php' ) && ! class_exists( 'Perdita_Core_Updater' ), 'stripped: the updater file and class' );
foreach ( array( 'tests', 'bin', 'README.md', 'CLAUDE.md' ) as $wc_path ) {
	$wc_ok( ! file_exists( PERDITA_CORE_DIR . $wc_path ), "stripped: $wc_path is not in the build" );
}
$wc_header = get_file_data( PERDITA_CORE_DIR . 'perdita-core.php', array( 'v' => 'Version', 'u' => 'Update URI' ) );
$wc_ok( 1 === preg_match( '/^\d+\.\d+\.\d+$/', $wc_header['v'] ), 'the plugin header declares a plain X.Y.Z version (' . $wc_header['v'] . ')' );
$wc_ok( '' === $wc_header['u'], 'the plugin header has no Update URI' );
$wc_ok( 0 === strpos( PERDITA_CORE_VERSION, $wc_header['v'] ), 'PERDITA_CORE_VERSION keeps the lock-step string (' . PERDITA_CORE_VERSION . ')' );

// Every PHP, JS, and CSS file: no marker text, no updater name, no call that
// changes a plugin's activation, no Pro-only catalog.
$wc_hits = array(
	'marker'     => array(),
	'updater'    => array(),
	'activation' => array(),
	'catalog'    => array(),
);
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PERDITA_CORE_DIR, FilesystemIterator::SKIP_DOTS ) ) as $wc_file ) {
	if ( ! $wc_file->isFile() || ! preg_match( '/\.(php|js|css|txt)$/', $wc_file->getFilename() ) ) {
		continue;
	}
	$wc_rel = substr( $wc_file->getPathname(), strlen( PERDITA_CORE_DIR ) );
	$wc_src = (string) file_get_contents( $wc_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
	if ( false !== strpos( $wc_src, 'wporg-strip' ) ) {
		$wc_hits['marker'][] = $wc_rel;
	}
	if ( preg_match( '/Perdita_Core_Updater|Update URI|pre_set_site_transient_update_plugins|perdita_core_update_manifest/', $wc_src ) ) {
		$wc_hits['updater'][] = $wc_rel;
	}
	if ( preg_match( '/\b(deactivate_plugins|activate_plugins?)\s*\(/', $wc_src ) ) {
		$wc_hits['activation'][] = $wc_rel;
	}
	if ( preg_match( '/function (pro_sources|render_locked|pro_state)\b|--deactivate/', $wc_src ) ) {
		$wc_hits['catalog'][] = $wc_rel;
	}
}
$wc_ok( ! $wc_hits['marker'], 'build: no strip marker text left (' . implode( ', ', $wc_hits['marker'] ) . ')' );
$wc_ok( ! $wc_hits['updater'], 'build: no updater name, Update URI, or update filter (' . implode( ', ', $wc_hits['updater'] ) . ')' );
$wc_ok( ! $wc_hits['activation'], 'build: no call that changes a plugin\'s activation (' . implode( ', ', $wc_hits['activation'] ) . ')' );
$wc_ok( ! $wc_hits['catalog'], 'build: no Pro-only catalog, locked card, or --deactivate flag (' . implode( ', ', $wc_hits['catalog'] ) . ')' );
$wc_ok( ! method_exists( 'Perdita_Switch_Catalog', 'pro_sources' ) || ! class_exists( 'Perdita_Switch_Catalog' ), 'build: Perdita_Switch_Catalog has no pro_sources()' );

// --- no dormant feature code (wordpress.org review, 2026-12-15) ----------------------
$wc_fw = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
$wc_ok( ! preg_match( '/function (check_custom|check_rate_limits|check_country|auto_blocked|country_code|custom_match)\b|ip_blocklist|rate_limits|custom_rules/', $wc_fw ), 'build: the firewall engine carries no block list, country, rate limit, or custom rule code' );
$wc_fwc = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-config.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
$wc_ok( false === strpos( $wc_fwc, 'perdita_security_pro_settings' ) && false === strpos( $wc_fwc, 'ip_blocklist' ), 'build: the firewall compiler has no Pro settings hook or block list plumbing' );
$wc_ok( ! preg_match( '/Perdita Pro|Pro\'s|Perdita_Firewall_Geo|login_paths|blocked_file|\$legacy/', $wc_fw ), 'build: the firewall engine names no Pro feature' );

// The extension point: neutral, and it runs an evaluator the config names.
Perdita_Firewall_Config::load_engine();
$wc_ok( method_exists( 'Perdita_Firewall', 'run_extensions' ) && method_exists( 'Perdita_Firewall', 'safe_file' ) && defined( 'Perdita_Firewall::EXTENSION_MAX' ), 'firewall: the directory engine has run_extensions(), safe_file(), and EXTENSION_MAX' );
$wc_fwdir = Perdita_Firewall_Config::dir();
wp_mkdir_p( $wc_fwdir );
$wc_probe = $wc_fwdir . 'wc-ext-probe.php';
file_put_contents( $wc_probe, '<?php class Wc_Ext_Probe { public static function evaluate( array $config, array $request, array &$verdict ) { return "/wc-probe/" === $request["npath"] ? array( "action" => $request["block_action"], "rule" => "wcprobe-001", "category" => "wcprobe", "field" => "uri", "match" => $request["npath"], "status" => 403 ) : null; } }' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
$wc_cfg               = Perdita_Firewall_Config::build( array_merge( Perdita_Firewall_Config::settings(), array( 'firewall' => true, 'firewall_mode' => 'block' ) ), true );
$wc_cfg['extensions'] = array( array( 'file' => $wc_probe, 'class' => 'Wc_Ext_Probe' ) );
$wc_srv               = array( 'REQUEST_URI' => '/wc-probe/', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '203.0.113.50', 'HTTP_USER_AGENT' => 'Mozilla/5.0' );
$wc_v                 = Perdita_Firewall::run( $wc_cfg, $wc_srv, array(), array(), array(), array() );
$wc_ok( 'block' === $wc_v['action'] && 'wcprobe-001' === $wc_v['rule'], 'firewall: the directory engine runs an evaluator the compiled config names' );
$wc_srv['REQUEST_URI'] = '/shop/';
$wc_ok( 'allow' === Perdita_Firewall::run( $wc_cfg, $wc_srv, array(), array(), array(), array() )['action'], 'firewall: a null answer lets the request through' );
$wc_old = array_merge(
	$wc_cfg,
	array(
		'extensions'   => array(),
		'blocklist'    => Perdita_Firewall::parse_ranges( array( '203.0.113.50' ) ),
		'custom_rules' => array( array( 'id' => 'x', 'field' => 'uri', 'op' => 'contains', 'value' => '/', 'action' => 'block', 'enabled' => true ) ),
	)
);
$wc_ok( 'allow' === Perdita_Firewall::run( $wc_old, $wc_srv, array(), array(), array(), array() )['action'], 'firewall: the directory engine reads no block list or custom rule section itself' );
unlink( $wc_probe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture.
$wc_ok( array() === Perdita_Switch_Catalog::module_labels() || ! class_exists( 'Perdita_Switch_Catalog' ), 'build: the Switch catalog names no Pro group' );
require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching-cdn.php';
$wc_ok( ! array_intersect( Perdita_Caching_CDN::extensions(), array( 'css', 'js', 'mjs', 'svg' ) ), 'build: the CDN rewrite moves no script, stylesheet, or SVG' );

// --- IndexNow is opt-in ------------------------------------------------------------
$wc_state = Perdita_Core::state();
if ( ! isset( $wc_state['modules']['indexnow'] ) ) {
	$wc_ok( ! perdita_core()->modules->is_enabled( 'indexnow' ), 'indexnow: off on a site that never chose' );
} else {
	echo 'SKIP  indexnow: this site stored a choice (' . ( $wc_state['modules']['indexnow'] ? 'on' : 'off' ) . ")\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI harness.
}

// --- MCP: no SEO fields while nothing stores them -----------------------------------
$wc_mcp = PERDITA_CORE_DIR . 'inc/modules/mcp/class-perdita-mcp.php';
require_once $wc_mcp;
if ( ! has_action( 'perdita_seo_update_post_fields' ) ) {
	$wc_defs = array();
	foreach ( Perdita_MCP::tool_definitions( perdita_core() ) as $wc_def ) {
		$wc_defs[ $wc_def['name'] ] = $wc_def;
	}
	$wc_ok( ! isset( $wc_defs['create_post']['inputSchema']['properties']['seo_title'] ) && ! isset( $wc_defs['update_post']['inputSchema']['properties']['seo_title'] ), 'mcp: no SEO fields in the schemas while nothing stores them' );
	$wc_ok( false === strpos( (string) wp_json_encode( $wc_defs ), 'Perdita Pro' ), 'mcp: no tool definition names Perdita Pro' );
} else {
	echo "SKIP  mcp: a module on this site stores the SEO fields\n";
}

// --- every admin screen renders as an administrator, with no PHP notice ---------------
$wc_admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) reset( $wc_admins ) );
if ( ! is_admin() ) {
	echo "SKIP  screens: load WordPress with WP_ADMIN defined to render the admin screens\n";
} else {
	$wc_notices = array();
	set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- CLI harness.
		static function ( $errno, $errstr, $errfile, $errline ) use ( &$wc_notices ) {
			if ( 0 === strpos( (string) realpath( $errfile ), (string) realpath( PERDITA_CORE_DIR ) ) ) {
				$wc_notices[] = basename( $errfile ) . ':' . $errline . ' ' . $errstr;
			}
			return false;
		}
	);
	do_action( 'admin_menu' );
	$wc_pages = array( array( 'perdita', 'perdita' ) );
	foreach ( (array) $GLOBALS['submenu'] as $wc_parent => $wc_items ) {
		foreach ( (array) $wc_items as $wc_item ) {
			if ( false !== strpos( (string) $wc_item[2], 'perdita' ) && false === strpos( (string) $wc_item[2], '.php' ) ) {
				$wc_pages[] = array( $wc_parent, $wc_item[2] );
			}
		}
	}
	$wc_pro_by_screen = array();
	$wc_rendered = array();
	$wc_all_html = '';
	foreach ( $wc_pages as $wc_page ) {
		$wc_hook = get_plugin_page_hookname( $wc_page[1], $wc_page[0] );
		if ( isset( $wc_rendered[ $wc_page[1] ] ) || ! has_action( $wc_hook ) ) {
			continue;
		}
		$wc_rendered[ $wc_page[1] ] = true;
		set_current_screen( $wc_hook );
		$wc_before = count( $wc_notices );
		ob_start();
		try {
			do_action( $wc_hook );
			$wc_err = '';
		} catch ( Throwable $wc_e ) {
			$wc_err = get_class( $wc_e ) . ': ' . $wc_e->getMessage();
		}
		$wc_html      = (string) ob_get_clean();
		$wc_all_html .= $wc_html;
		if ( substr_count( $wc_html, 'Perdita Pro' ) ) {
			$wc_pro_by_screen[] = $wc_page[1] . ' (' . substr_count( $wc_html, 'Perdita Pro' ) . ')';
		}
		$wc_ok( '' === $wc_err && '' !== trim( $wc_html ) && count( $wc_notices ) === $wc_before, "screens: admin.php?page={$wc_page[1]} renders with no PHP notice" . ( $wc_err ? " ($wc_err)" : '' ) . ( count( $wc_notices ) > $wc_before ? ' (' . implode( '; ', array_slice( $wc_notices, $wc_before, 3 ) ) . ')' : '' ) );
	}
	restore_error_handler();
	echo 'INFO  screens rendered: ' . implode( ', ', array_keys( $wc_rendered ) ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI harness.
	$wc_ok( count( $wc_rendered ) >= 2, 'screens: the Perdita menu has its screens' );
	$wc_ok( false === strpos( $wc_all_html, 'pds-locked' ), 'screens: no locked card anywhere' );
	$wc_ok( false === strpos( $wc_all_html, 'value="deactivate"' ) && false === strpos( $wc_all_html, 'value="reactivate"' ), 'screens: no Deactivate or Reactivate form anywhere' );
	$wc_ok( false === strpos( $wc_all_html, 'Everything on this page is free' ), 'screens: no "Everything on this page is free" line' );
	$wc_ok( false === strpos( $wc_all_html, 'Cloudflare without Pro' ), 'screens: no "Cloudflare without Pro" label' );
	preg_match_all( '/Perdita Pro/', $wc_all_html, $wc_pro );
	echo 'INFO  "Perdita Pro" appears ' . count( $wc_pro[0] ) . ' times across the rendered screens: ' . implode( ', ', $wc_pro_by_screen ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI harness.
}

echo "\n$wc_pass passed, $wc_fail failed\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI harness.
if ( $wc_fail > 0 ) {
	exit( 1 );
}
