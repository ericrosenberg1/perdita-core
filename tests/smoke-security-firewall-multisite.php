<?php
/**
 * Perdita Core smoke tests: the firewall on multisite, and its nginx rule.
 *
 * The firewall folder, the bootstrap, and the loaders serve every site in a
 * network, so the main site's settings alone build them. On a single site
 * these checks cover the nginx rule and the helpers. On multisite (run the
 * suite against the network's main site), they also cover a sub-site's
 * save, compile, and screen, every handler a plain sub-site admin can
 * reach, Switch to Perdita on a sub-site, the hosts rfi-002 accepts, and
 * the order, network, and large network rules of a network deactivation.
 *
 * Loaded by tests/smoke.php's fragment loop. The compiler and the loaders
 * write into a temp folder through the perdita_firewall_* path filters.
 * Every option, uploads .htaccess, and cron list goes back at the end, and
 * so does the temporary admin, network, and site domain.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- firewall on multisite (tests/smoke-security-firewall-multisite.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-config.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-loader.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-firewall-admin.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-admin.php';
foreach ( array( 'Perdita_Switch_Source' => 'class-perdita-switch-source.php', 'Perdita_Switch_Target' => 'class-perdita-switch-target.php', 'Perdita_Switch_Security_Source' => 'sources/class-perdita-switch-source-security.php' ) as $pfms_class => $pfms_file ) {
	if ( ! class_exists( $pfms_class ) ) {
		require_once PERDITA_CORE_DIR . 'inc/switch/' . $pfms_file;
	}
}

// The checks call the new helpers through this guard, so a build without
// them reports failures instead of stopping the suite with a fatal error.
$pfms_call = static function ( $method, ...$args ) {
	return method_exists( 'Perdita_Firewall_Config', $method ) ? call_user_func_array( array( 'Perdita_Firewall_Config', $method ), $args ) : null;
};

/* ---------- nginx rule (every install) ---------- */

// The folder's URL path at the origin: the home path plus the folder's
// place under the site root, or its public URL's path outside the root.
$pfms_site_url = is_multisite() ? get_site_url( get_main_site_id( get_main_network_id() ), '/' ) : site_url( '/' );
$pfms_abs      = trailingslashit( wp_normalize_path( ABSPATH ) );
$pfms_cdir     = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
$pfms_content  = 0 === strpos( $pfms_cdir, $pfms_abs ) ? trim( trim( (string) wp_parse_url( $pfms_site_url, PHP_URL_PATH ), '/' ) . '/' . substr( $pfms_cdir, strlen( $pfms_abs ) ), '/' ) : trim( (string) wp_parse_url( content_url( '/' ), PHP_URL_PATH ), '/' );
$pfms_updir    = wp_get_upload_dir();
$pfms_root     = Perdita_Core::site_root();
$pfms_base     = Perdita_Firewall_Config::base_dir();
$pfms_prefix   = '/' !== $pfms_root && 0 === strpos( $pfms_base, $pfms_root ) ? '/' . trim( trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/' . substr( $pfms_base, strlen( $pfms_root ) ), '/' ) . '/' : trailingslashit( (string) wp_parse_url( $pfms_updir['baseurl'], PHP_URL_PATH ) ) . 'perdita-core/';
$pfms_rule     = (string) $pfms_call( 'nginx_rule' );
$ok( 'location ^~ ' . $pfms_prefix . ' { deny all; }' === $pfms_rule, 'firewall nginx: the rule denies ' . $pfms_prefix . ', the folder at the origin' );
$ok( '/perdita-core/' === substr( $pfms_prefix, -14 ) && 0 === strpos( Perdita_Firewall_Config::bootstrap_path(), $pfms_base ), 'firewall nginx: the one rule covers the bootstrap, the config, the tokens, and the log' );
$pfms_cdn = static function ( $dirs ) {
	$dirs['baseurl'] = 'https://cdn.example.test';
	return $dirs;
};
add_filter( 'upload_dir', $pfms_cdn );
$pfms_rule_cdn = (string) $pfms_call( 'nginx_rule' );
remove_filter( 'upload_dir', $pfms_cdn );
$ok( '/' === $pfms_root || 0 !== strpos( $pfms_base, $pfms_root ) || $pfms_rule === $pfms_rule_cdn, 'firewall nginx: a CDN uploads URL keeps the rule on the origin\'s folder (' . $pfms_rule_cdn . ')' );
$pfms_layouts = array(
	'/wp-content/uploads/perdita-core/'    => array( '/', '/srv/www/', '/srv/www/wp-content/uploads/perdita-core', '' ),
	'/wp/wp-content/uploads/perdita-core/' => array( '/', '/srv/www/', '/srv/www/wp/wp-content/uploads/perdita-core/', '/x/' ),
	'/blog/content/up/perdita-core/'       => array( '/blog', '/srv/www/blog/', '/srv/www/blog/content/up/perdita-core/', '/' ),
	'/media/perdita-core/'                 => array( '/', '/srv/web/', '/srv/media/perdita-core/', '/media/perdita-core/' ),
	'/up/perdita-core/'                    => array( '/', '/', '/srv/web/up/perdita-core/', '/up/perdita-core/' ),
);
foreach ( $pfms_layouts as $pfms_want => $pfms_args ) {
	$ok( $pfms_want === $pfms_call( 'url_path', ...$pfms_args ), 'firewall nginx: ' . $pfms_args[2] . ' under the site root ' . $pfms_args[1] . ' and home path ' . $pfms_args[0] . ' serves at ' . $pfms_want );
}

ob_start();
Perdita_Security_Firewall_Admin::render_section( Perdita_Firewall_Config::defaults() );
$pfms_html = (string) ob_get_clean();
$ok( '' !== $pfms_rule && false !== strpos( $pfms_html, '<code>' . esc_html( $pfms_rule ) . '</code>' ), 'firewall nginx: the Security screen prints the rule for nginx owners' );

if ( ! is_multisite() ) {
	$ok( false === $pfms_call( 'on_sub_site' ) && 0 === $pfms_call( 'main_site_id' ), 'firewall multisite: a single site is never a sub-site' );
	$ok( ! array_key_exists( 'hosts', Perdita_Firewall_Config::build( Perdita_Firewall_Config::settings(), false ) ), 'firewall multisite: a single site\'s config carries no hosts list' );
	echo "SKIP  firewall multisite network checks (single site)\n";
	return;
}

/* ---------- multisite ---------- */

$pfms_start = (int) get_current_blog_id();
$pfms_main  = (int) get_main_site_id( get_main_network_id() );
$pfms_sub   = 0;
$pfms_ids   = array_map( 'intval', get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) );
foreach ( $pfms_ids as $pfms_id ) {
	if ( $pfms_id !== $pfms_main ) {
		$pfms_sub = $pfms_id;
		break;
	}
}
if ( ! $pfms_sub ) {
	echo "SKIP  firewall multisite network checks (the network has one site)\n";
	return;
}

// Everything the checks change, per site. perdita_core goes back first,
// since its hook recompiles on the main site.
$pfms_opt_names = array( 'perdita_core', 'perdita_security_settings', Perdita_Firewall_Config::KEY_OPTION, Perdita_Firewall_Config::STATE_OPTION );
$pfms_orig      = array();
foreach ( $pfms_ids as $pfms_id ) {
	switch_to_blog( $pfms_id );
	foreach ( $pfms_opt_names as $pfms_name ) {
		$pfms_orig[ $pfms_id ]['opt'][ $pfms_name ] = get_option( $pfms_name, '__pfms_absent__' );
	}
	$pfms_up                           = wp_get_upload_dir();
	$pfms_ht                           = trailingslashit( $pfms_up['basedir'] ) . '.htaccess';
	$pfms_orig[ $pfms_id ]['ht']       = $pfms_ht;
	$pfms_orig[ $pfms_id ]['ht_value'] = is_file( $pfms_ht ) ? (string) file_get_contents( $pfms_ht ) : null;
	$pfms_orig[ $pfms_id ]['cron']     = get_option( 'cron', array() );
	restore_current_blog();
}
$pfms_sub_domain  = (string) get_site( $pfms_sub )->domain;
$pfms_live_config = is_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' );
$pfms_live_mu     = is_file( WP_CONTENT_DIR . '/mu-plugins/0-perdita-firewall.php' );

$pfms_tmp = trailingslashit( get_temp_dir() ) . 'pfms-smoke-' . wp_generate_password( 8, false ) . '/';
wp_mkdir_p( $pfms_tmp . 'root' );
wp_mkdir_p( $pfms_tmp . 'mu' );
$pfms_force   = function ( $value ) {
	$value                        = is_array( $value ) ? $value : array();
	$value['modules']['security'] = true;
	return $value;
};
$pfms_filters = array(
	'perdita_firewall_base_dir'       => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'uploads/perdita-core/';
	},
	'perdita_firewall_sapi'           => function () {
		// A web request. The command line leaves a site's first compile to one.
		return 'cli-server';
	},
	'perdita_firewall_old_dir'        => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'content/perdita-firewall/';
	},
	'perdita_firewall_old_bootstrap_path' => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'content/perdita-firewall-bootstrap.php';
	},
	'perdita_firewall_mu_dir'         => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'mu';
	},
	'perdita_firewall_user_ini_path'  => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'root/.user.ini';
	},
	'perdita_firewall_htaccess_path'  => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'root/.htaccess';
	},
);
foreach ( $pfms_filters as $pfms_hook => $pfms_cb ) {
	add_filter( $pfms_hook, $pfms_cb );
}
// Security on for every site, whatever each site stored.
add_filter( 'option_perdita_core', $pfms_force );
$pfms_mu     = $pfms_tmp . 'mu/0-perdita-firewall.php';
// The network option that names the config, made ahead so the path is known.
$pfms_store_was = get_network_option( get_main_network_id(), Perdita_Firewall_Config::STORE_OPTION, '__pfms_absent__' );
$pfms_store_mk  = new ReflectionMethod( 'Perdita_Firewall_Config', 'save_store' );
if ( PHP_VERSION_ID < 80100 ) {
	$pfms_store_mk->setAccessible( true );
}
$pfms_store_mk->invoke( null );
$pfms_cfg    = Perdita_Firewall_Config::config_path();
$pfms_hash   = static function () use ( $pfms_cfg ) {
	return is_file( $pfms_cfg ) ? md5_file( $pfms_cfg ) : '';
};
$pfms_config = static function () use ( $pfms_cfg ) {
	$c = is_file( $pfms_cfg ) ? Perdita_Firewall::read_config( $pfms_cfg ) : array();
	return is_array( $c ) ? $c : array();
};
$pfms_save   = static function ( array $values ) {
	$s = get_option( 'perdita_security_settings', array() );
	update_option( 'perdita_security_settings', array_merge( is_array( $s ) ? $s : array(), $values ) );
};
$pfms_catch  = static function ( $location ) {
	throw new RuntimeException( 'redirect ' . (string) $location );
};
$pfms_try    = static function ( $fn ) {
	try {
		$r = $fn();
		return is_scalar( $r ) ? (string) $r : wp_json_encode( $r );
	} catch ( Throwable $e ) {
		return $e->getMessage();
	}
};

// The main site turns the firewall on in block mode with the mu-plugin loader.
switch_to_blog( $pfms_main );
$ok( false === $pfms_call( 'on_sub_site' ) && $pfms_main === $pfms_call( 'main_site_id' ), 'firewall multisite: the main site builds the firewall' );
$pfms_save(
	array(
		'firewall'      => true,
		'firewall_mode' => 'block',
		'firewall_load' => 'mu',
		'trust_proxy'   => false,
	)
);
Perdita_Firewall_Config::compile();
$pfms_main_hash = $pfms_hash();
$ok( '' !== $pfms_main_hash && is_file( $pfms_mu ) && false !== strpos( (string) file_get_contents( $pfms_cfg ), '"mode":"block"' ), 'firewall multisite: the main site writes the config in block mode and the mu-plugin' );
$pfms_hosts = isset( $pfms_config()['hosts'] ) ? (array) $pfms_config()['hosts'] : array();
$pfms_miss  = array();
foreach ( $pfms_ids as $pfms_id ) {
	if ( ! isset( $pfms_hosts[ strtolower( (string) get_site( $pfms_id )->domain ) ] ) ) {
		$pfms_miss[] = $pfms_id;
	}
}
$ok( $pfms_hosts && ! $pfms_miss, 'firewall multisite: the config lists every site\'s domain for rfi-002' . ( $pfms_miss ? ' (missing ' . implode( ',', $pfms_miss ) . ')' : '' ) );
restore_current_blog();

// A sub-site compiles, turns its own firewall off, then on in monitor mode.
switch_to_blog( $pfms_sub );
$ok( true === $pfms_call( 'on_sub_site' ), 'firewall multisite: site ' . $pfms_sub . ' is a sub-site' );
$pfms_state = Perdita_Firewall_Config::compile();
$ok( isset( $pfms_state['result'] ) && 'network' === $pfms_state['result'] && $pfms_hash() === $pfms_main_hash && is_file( $pfms_mu ), 'firewall multisite: compile() on a sub-site changes no file' );
$pfms_save(
	array(
		'firewall'     => false,
		'login_max'    => 7,
		'ip_allowlist' => array( '198.51.100.77' ),
	)
);
$ok( $pfms_hash() === $pfms_main_hash && is_file( $pfms_mu ), 'firewall multisite: a sub-site save with its firewall off keeps the network config and the mu-plugin' );
$ok( is_file( $pfms_cfg ) && false === strpos( (string) file_get_contents( $pfms_cfg ), '198.51.100.77' ), 'firewall multisite: a sub-site\'s allowlist never reaches the network config' );
$pfms_save(
	array(
		'firewall'      => true,
		'firewall_mode' => 'monitor',
		'firewall_load' => 'plugin',
	)
);
$ok( $pfms_hash() === $pfms_main_hash && is_file( $pfms_mu ), 'firewall multisite: a sub-site save in monitor mode with the plugin loader keeps the main site\'s block mode and mu-plugin' );
$ok( 7 === (int) get_option( 'perdita_security_settings' )['login_max'], 'firewall multisite: the sub-site keeps its own login settings' );
$ok( get_option( Perdita_Firewall_Config::STATE_OPTION, '__pfms_absent__' ) === $pfms_orig[ $pfms_sub ]['opt'][ Perdita_Firewall_Config::STATE_OPTION ] && get_option( Perdita_Firewall_Config::KEY_OPTION, '__pfms_absent__' ) === $pfms_orig[ $pfms_sub ]['opt'][ Perdita_Firewall_Config::KEY_OPTION ], 'firewall multisite: a sub-site save writes no loader state and no key' );

// PER-4's proxy settings: a sub-site's Trust my proxy and its proxy ranges
// filter never reach the network config.
$pfms_ranges = static function ( $ranges ) {
	$ranges[] = '203.0.113.0/24';
	return $ranges;
};
add_filter( 'perdita_trusted_proxy_ranges', $pfms_ranges );
$pfms_save( array( 'trust_proxy' => true ) );
Perdita_Firewall_Config::compile_quiet();
remove_filter( 'perdita_trusted_proxy_ranges', $pfms_ranges );
$pfms_c = $pfms_config();
$ok( $pfms_hash() === $pfms_main_hash && isset( $pfms_c['trust_proxy'] ) && false === $pfms_c['trust_proxy'] && false === strpos( (string) file_get_contents( $pfms_cfg ), '203.0.113' ), 'firewall multisite: a sub-site\'s Trust my proxy and proxy ranges never reach the network config' );

ob_start();
Perdita_Security_Firewall_Admin::render_section( get_option( 'perdita_security_settings' ) );
$pfms_sub_html = (string) ob_get_clean();
$pfms_message  = (string) $pfms_call( 'network_message' );
$ok( '' !== $pfms_message && false !== strpos( $pfms_sub_html, esc_html( $pfms_message ) ), 'firewall multisite: the sub-site screen says the main site manages the firewall' );
$ok( false !== strpos( $pfms_message, 'Your network admin manages the firewall' ), 'firewall multisite: the note names the network admin, since a sub-site admin can\'t open the main site\'s screen' );
$ok( false === strpos( $pfms_sub_html, 'perdita_fw_section' ) && false === strpos( $pfms_sub_html, 'name="firewall_mode"' ), 'firewall multisite: the sub-site screen has no firewall field, so its save keeps the stored firewall keys' );
$pfms_user   = get_current_user_id();
$pfms_supers = get_super_admins();
$pfms_super  = $pfms_supers ? get_user_by( 'login', $pfms_supers[0] ) : false;
$pfms_link   = 'href="' . esc_url( get_admin_url( $pfms_main, 'admin.php?page=perdita-security' ) ) . '"';
$pfms_render = static function () {
	ob_start();
	Perdita_Security_Firewall_Admin::render_section( get_option( 'perdita_security_settings' ) );
	return (string) ob_get_clean();
};
if ( $pfms_super ) {
	wp_set_current_user( $pfms_super->ID );
	$ok( false !== strpos( $pfms_render(), $pfms_link ), 'firewall multisite: a super admin on a sub-site gets a link to the main site\'s Security screen' );
	// Core off on the main site: no link to a screen that isn't there.
	$pfms_core_file = plugin_basename( PERDITA_CORE_FILE );
	$pfms_no_core   = static function ( $plugins ) use ( $pfms_core_file ) {
		$plugins = is_array( $plugins ) ? $plugins : array();
		unset( $plugins[ $pfms_core_file ] );
		return array_values( $plugins ) === $plugins ? array_values( array_diff( $plugins, array( $pfms_core_file ) ) ) : $plugins;
	};
	add_filter( 'site_option_active_sitewide_plugins', $pfms_no_core );
	add_filter( 'option_active_plugins', $pfms_no_core );
	$pfms_html_off = $pfms_render();
	remove_filter( 'site_option_active_sitewide_plugins', $pfms_no_core );
	remove_filter( 'option_active_plugins', $pfms_no_core );
	$ok( false === strpos( $pfms_html_off, $pfms_link ) && false !== strpos( $pfms_html_off, esc_html( $pfms_message ) ), 'firewall multisite: with Core off on the main site, a super admin gets the note and no link' );
	$pfms_main_off = static function ( $value ) use ( $pfms_main ) {
		if ( get_current_blog_id() === $pfms_main && is_array( $value ) ) {
			$value['modules']['security'] = false;
		}
		return $value;
	};
	add_filter( 'option_perdita_core', $pfms_main_off, 20 );
	$pfms_html_off = $pfms_render();
	remove_filter( 'option_perdita_core', $pfms_main_off, 20 );
	$ok( false === strpos( $pfms_html_off, $pfms_link ), 'firewall multisite: with Security off on the main site, a super admin gets no link' );
	wp_set_current_user( $pfms_user );
} else {
	echo "SKIP  firewall multisite super admin link (no super admin)\n";
}
restore_current_blog();

// The main site still decides: off removes the files, on writes them again,
// and its Trust my proxy reaches the config.
switch_to_blog( $pfms_main );
$pfms_save( array( 'firewall' => false ) );
$ok( ! is_file( $pfms_cfg ) && ! is_file( $pfms_mu ), 'firewall multisite: the main site turning the firewall off removes the config and the mu-plugin' );
$pfms_save( array( 'firewall' => true ) );
$ok( is_file( $pfms_cfg ) && is_file( $pfms_mu ), 'firewall multisite: the main site turning it back on writes them again' );
$pfms_save( array( 'trust_proxy' => true ) );
$ok( ! empty( $pfms_config()['trust_proxy'] ), 'firewall multisite: the main site\'s Trust my proxy reaches the network config' );
$pfms_save( array( 'trust_proxy' => false ) );
$pfms_boot_before = is_file( Perdita_Firewall_Config::bootstrap_path() );
$pfms_hash_on     = $pfms_hash();
restore_current_blog();

// Uninstall runs once per site: a sub-site's pass leaves the network's files.
switch_to_blog( $pfms_sub );
Perdita_Firewall_Config::uninstall();
restore_current_blog();
$ok( '' !== $pfms_hash_on && $pfms_hash() === $pfms_hash_on && is_file( $pfms_mu ) && is_file( Perdita_Firewall_Config::bootstrap_path() ) === $pfms_boot_before, 'firewall multisite: a sub-site\'s uninstall pass leaves the network\'s config, mu-plugin, and bootstrap alone' );

/* ---------- rfi-002 on every site's domain ---------- */

$pfms_alpha  = 'pfms-alpha.example.test';
$pfms_rfi    = static function ( $host ) use ( $pfms_config ) {
	$server = array(
		'REQUEST_URI'     => '/?file=x',
		'REQUEST_METHOD'  => 'GET',
		'REMOTE_ADDR'     => '203.0.113.50',
		'SERVER_ADDR'     => '10.0.0.5',
		'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
	);
	$v      = Perdita_Firewall::run( $pfms_config(), $server, array( 'file' => 'https://' . $host . '/a.pdf' ), array(), array(), array() );
	return (string) $v['rule'];
};
// The network admin moves the sub-site to its own domain.
switch_to_blog( $pfms_main );
wp_update_site( $pfms_sub, array( 'domain' => $pfms_alpha ) );
restore_current_blog();
$ok( isset( $pfms_config()['hosts'][ $pfms_alpha ] ), 'firewall multisite: a new domain joins the config on the main site\'s request' );
$ok( '' === $pfms_rfi( $pfms_alpha ) && '' === $pfms_rfi( strtoupper( $pfms_alpha ) ), 'firewall multisite: rfi-002 lets a URL to a sub-site\'s own domain through' );
$ok( 'rfi-002' === $pfms_rfi( 'evil.example' ), 'firewall multisite: rfi-002 still blocks a URL to any other host' );
// From the sub-site's own request, the main site recompiles on its next cron run.
switch_to_blog( $pfms_sub );
wp_update_site( $pfms_sub, array( 'domain' => $pfms_sub_domain ) );
restore_current_blog();
switch_to_blog( $pfms_main );
$pfms_event = defined( 'Perdita_Firewall_Config::RECOMPILE_EVENT' ) ? (string) constant( 'Perdita_Firewall_Config::RECOMPILE_EVENT' ) : 'perdita_firewall_recompile';
$ok( false !== wp_next_scheduled( $pfms_event ) && isset( $pfms_config()['hosts'][ $pfms_alpha ] ), 'firewall multisite: a domain change on a sub-site\'s request books the main site\'s recompile and writes nothing yet' );
do_action( $pfms_event );
wp_clear_scheduled_hook( $pfms_event );
$ok( ! isset( $pfms_config()['hosts'][ $pfms_alpha ] ) && isset( $pfms_config()['hosts'][ strtolower( $pfms_sub_domain ) ] ), 'firewall multisite: the main site\'s recompile drops the old domain' );
restore_current_blog();

/* ---------- a plain sub-site admin ---------- */

// Every handler a sub-site's administrator can reach, with forged fields,
// leaves the network's files, the main site's options, and its cron alone.
$pfms_log = Perdita_Firewall_Config::log_dir();
wp_mkdir_p( $pfms_log );
$pfms_ref = 'a1b2c3d4e5f6';
file_put_contents( $pfms_log . gmdate( 'Y-m-d' ) . '-' . str_repeat( 'b', 32 ) . '.log', wp_json_encode( array( 'ref' => $pfms_ref, 'time' => time(), 'action' => 'block', 'rule' => 'sqli-001', 'category' => 'sqli', 'field' => 'query:id', 'match' => 'union select', 'ip' => '198.51.100.50', 'method' => 'GET', 'uri' => '/?id=1', 'ua' => 'smoke' ) ) . "\n" );
$pfms_snap = static function () use ( $pfms_main, $pfms_mu ) {
	$f = array();
	foreach ( array( Perdita_Firewall_Config::config_path(), $pfms_mu, Perdita_Firewall_Config::bootstrap_path(), Perdita_Firewall_Config::dir() . '.htaccess' ) as $p ) {
		$f[ $p ] = is_file( $p ) ? md5_file( $p ) : 'absent';
	}
	foreach ( array( 'perdita_security_settings', 'perdita_security_pro_settings', Perdita_Firewall_Config::KEY_OPTION, Perdita_Firewall_Config::STATE_OPTION ) as $o ) {
		$f[ 'main:' . $o ] = md5( serialize( get_blog_option( $pfms_main, $o, '__absent__' ) ) );
	}
	$f['main:cron'] = md5( serialize( get_blog_option( $pfms_main, 'cron' ) ) );
	return $f;
};
switch_to_blog( $pfms_sub );
$pfms_admin = wp_insert_user(
	array(
		'user_login' => 'pfms_admin_' . strtolower( wp_generate_password( 6, false, false ) ),
		'user_pass'  => wp_generate_password( 32 ),
		'user_email' => 'pfms-' . strtolower( wp_generate_password( 6, false, false ) ) . '@example.test',
		'role'       => 'administrator',
	)
);
if ( is_wp_error( $pfms_admin ) ) {
	$ok( false, 'firewall multisite: a plain sub-site admin for the handler checks (' . $pfms_admin->get_error_message() . ')' );
} else {
	wp_set_current_user( $pfms_admin );
	$ok( ! is_super_admin() && current_user_can( 'manage_options' ), 'firewall multisite: the handler checks run as a sub-site administrator who isn\'t a super admin' );
	// A trust token from a sub-site is good for that site alone.
	$pfms_ck   = $_COOKIE;
	$pfms_tdir = Perdita_Firewall_Config::trust_dir();
	wp_mkdir_p( $pfms_tdir );
	$_COOKIE = array( 'x' => '1' );
	Perdita_Firewall_Config::refresh_trust_cookie();
	$pfms_tok  = isset( $_COOKIE[ Perdita_Firewall::TRUST_COOKIE ] ) ? $_COOKIE[ Perdita_Firewall::TRUST_COOKIE ] : '';
	$pfms_here = get_site();
	$pfms_at   = static function ( $host, $uri ) use ( $pfms_tdir, &$pfms_tok ) {
		return Perdita_Firewall::trust_user( $pfms_tdir, $pfms_tok, null, array( 'HTTP_HOST' => $host, 'REQUEST_URI' => $uri ) );
	};
	$ok( $pfms_admin === $pfms_at( $pfms_here->domain, $pfms_here->path . 'wp-admin/admin-ajax.php' ), 'firewall multisite: init gives a sub-site\'s own editor a token that verifies on that site' );
	$ok( 0 === $pfms_at( 'other.example', $pfms_here->path ) && 0 === $pfms_at( $pfms_here->domain, '/pfms-other/' ) && 0 === Perdita_Firewall::trust_user( $pfms_tdir, $pfms_tok ), 'firewall multisite: and on no other site, so a role on one site earns nothing on another' );
	$pfms_rec = Perdita_Firewall::trust_record( $pfms_tdir, $pfms_tok );
	switch_to_blog( $pfms_main );
	Perdita_Firewall_Config::refresh_trust_cookie();
	restore_current_blog();
	$ok( $pfms_rec['sites'] && $pfms_rec === Perdita_Firewall::trust_record( $pfms_tdir, $pfms_tok ) && isset( $_COOKIE[ Perdita_Firewall::TRUST_COOKIE ] ), 'firewall multisite: a visit to a site where the user has no role keeps the token for the first one' );
	wp_update_user( array( 'ID' => $pfms_admin, 'role' => 'subscriber' ) );
	wp_set_current_user( 0 );
	wp_set_current_user( $pfms_admin );
	Perdita_Firewall_Config::refresh_trust_cookie();
	$ok( ! isset( $_COOKIE[ Perdita_Firewall::TRUST_COOKIE ] ) && 0 === $pfms_at( $pfms_here->domain, $pfms_here->path ), 'firewall multisite: a user who lost the role loses the token' );
	wp_update_user( array( 'ID' => $pfms_admin, 'role' => 'administrator' ) );
	wp_set_current_user( 0 );
	wp_set_current_user( $pfms_admin );
	$_COOKIE = $pfms_ck;
	$pfms_before   = $pfms_snap();
	$pfms_own      = get_option( 'perdita_security_settings', array() );
	$pfms_own_keys = array();
	foreach ( array( 'firewall', 'firewall_mode', 'firewall_load', 'fw_rules' ) as $pfms_key ) {
		$pfms_own_keys[ $pfms_key ] = isset( $pfms_own[ $pfms_key ] ) ? $pfms_own[ $pfms_key ] : null;
	}
	add_filter( 'wp_redirect', $pfms_catch, 1 );
	$pfms_method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- restored below.
	$pfms_out    = array();
	// Security save with forged firewall fields: prepend loader, every rule off, a wide allowlist.
	$_POST                        = array(
		'perdita_fw_section' => '1',
		'firewall'           => '1',
		'firewall_mode'      => 'monitor',
		'firewall_load'      => 'prepend',
		'fw_rules'           => array(),
		'ip_allowlist'       => '0.0.0.0/0',
		'_wpnonce'           => wp_create_nonce( Perdita_Security_Admin::SAVE_ACTION ),
	);
	$_REQUEST                     = $_POST;
	$_SERVER['REQUEST_METHOD']    = 'POST';
	$pfms_out['security save']    = $pfms_try(
		function () {
			( new ReflectionClass( 'Perdita_Security_Admin' ) )->newInstanceWithoutConstructor()->save();
		}
	);
	$pfms_own                     = get_option( 'perdita_security_settings', array() );
	$pfms_own_after               = array();
	foreach ( array_keys( $pfms_own_keys ) as $pfms_key ) {
		$pfms_own_after[ $pfms_key ] = isset( $pfms_own[ $pfms_key ] ) ? $pfms_own[ $pfms_key ] : null;
	}
	// The Allow link on a network log entry.
	$_POST                        = array();
	$_GET                         = array(
		'ref'      => $pfms_ref,
		'_wpnonce' => wp_create_nonce( 'perdita_firewall_allow_' . $pfms_ref ),
	);
	$_REQUEST                     = $_GET;
	$_SERVER['REQUEST_METHOD']    = 'GET';
	$pfms_out['allow']            = $pfms_try(
		function () {
			Perdita_Firewall_Config::handle_allow();
		}
	);
	$_GET                         = array();
	$_REQUEST                     = array();
	// The Security module off and back on, as the Modules screen saves it.
	remove_filter( 'option_perdita_core', $pfms_force );
	$pfms_out['module off/on']    = $pfms_try(
		function () {
			$c                        = get_option( 'perdita_core', array() );
			$c                        = is_array( $c ) ? $c : array();
			$c['modules']['security'] = false;
			update_option( 'perdita_core', $c );
			$c['modules']['security'] = true;
			update_option( 'perdita_core', $c );
			return 'done';
		}
	);
	add_filter( 'option_perdita_core', $pfms_force );
	$pfms_out['compile_quiet']    = $pfms_try(
		function () {
			return Perdita_Firewall_Config::compile_quiet()['result'];
		}
	);
	$pfms_out['on_activate']      = $pfms_try(
		function () {
			Perdita_Firewall_Config::on_activate();
			return 'done';
		}
	);
	remove_filter( 'wp_redirect', $pfms_catch, 1 );
	if ( null === $pfms_method ) {
		unset( $_SERVER['REQUEST_METHOD'] );
	} else {
		$_SERVER['REQUEST_METHOD'] = $pfms_method;
	}
	$pfms_after = $pfms_snap();
	$pfms_diff                 = array();
	foreach ( $pfms_before as $pfms_key => $pfms_value ) {
		if ( $pfms_after[ $pfms_key ] !== $pfms_value ) {
			$pfms_diff[] = str_replace( $pfms_tmp, '', $pfms_key );
		}
	}
	$ok( ! $pfms_diff && 0 === strpos( $pfms_out['security save'], 'redirect ' ) && 0 === strpos( $pfms_out['allow'], 'redirect ' ), 'firewall multisite: the Security save, the Allow link, the module toggle, compile_quiet(), and on_activate() from a sub-site admin change no network file, main site option, or main site cron' . ( $pfms_diff ? ' (changed ' . implode( ', ', $pfms_diff ) . ')' : '' ) );
	$ok( $pfms_own_keys === $pfms_own_after, 'firewall multisite: forged firewall fields on a sub-site\'s Security save leave the site\'s own firewall keys as stored' );

	// Switch to Perdita on a sub-site: no firewall key, and the network note on the card.
	$pfms_sw_before = get_option( 'perdita_security_settings', array() );
	Perdita_Switch_Target::write(
		'security',
		array(
			'firewall'      => true,
			'firewall_mode' => 'block',
			'fw_rules'      => array( 'sqli' => false ),
		)
	);
	$pfms_sw_after = get_option( 'perdita_security_settings', array() );
	$pfms_sw_same  = true;
	foreach ( array( 'firewall', 'firewall_mode', 'fw_rules' ) as $pfms_key ) {
		$pfms_sw_same = $pfms_sw_same && ( isset( $pfms_sw_before[ $pfms_key ] ) ? $pfms_sw_before[ $pfms_key ] : null ) === ( isset( $pfms_sw_after[ $pfms_key ] ) ? $pfms_sw_after[ $pfms_key ] : null );
	}
	$ok( $pfms_sw_same, 'firewall multisite: a Switch import on a sub-site leaves its firewall keys as stored' );
	$pfms_source = new class() extends Perdita_Switch_Security_Source {
		public function id() {
			return 'pfms';
		}
		public function label() {
			return 'pfms';
		}
		public function plugin_files() {
			return array();
		}
		public function has_settings() {
			return true;
		}
		public function plan() {
			$this->begin();
			$this->offer_firewall( 'Firewall', true, array( 'sqli' => 'SQL injection' ) );
			return $this->finish();
		}
	};
	$pfms_plan = $pfms_source->plan();
	$ok( empty( $pfms_plan['patch']['firewall'] ) && empty( $pfms_plan['patch']['fw_rules'] ) && in_array( $pfms_message, (array) $pfms_plan['notes'], true ), 'firewall multisite: Switch offers no firewall row on a sub-site and shows the network note on the card' );

	wp_set_current_user( $pfms_user );
	require_once ABSPATH . 'wp-admin/includes/ms.php';
	wpmu_delete_user( $pfms_admin );
}
restore_current_blog();
foreach ( (array) glob( $pfms_log . '*.log' ) as $pfms_f ) {
	unlink( $pfms_f );
}

/* ---------- deactivation ---------- */

$pfms_was_apache      = $GLOBALS['is_apache'] ?? false;
$GLOBALS['is_apache'] = true; // A command line has no server name.
$pfms_arm    = static function ( array $ids ) {
	foreach ( $ids as $id ) {
		switch_to_blog( $id );
		Perdita_Security::sync_uploads_block( true );
		if ( ! wp_next_scheduled( Perdita_Security::CORE_CHECK_CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Perdita_Security::CORE_CHECK_CRON );
		}
		restore_current_blog();
	}
};
$pfms_armed  = static function ( $id ) {
	switch_to_blog( $id );
	$block = Perdita_Security::uploads_block_present();
	$cron  = false !== wp_next_scheduled( Perdita_Security::CORE_CHECK_CRON );
	restore_current_blog();
	return array( $block, $cron );
};
$pfms_rearm  = static function () use ( $pfms_main ) {
	switch_to_blog( $pfms_main );
	Perdita_Firewall_Config::compile();
	restore_current_blog();
};
$pfms_hook   = 'deactivate_' . plugin_basename( PERDITA_CORE_FILE );
$pfms_others = array_values( array_diff( $pfms_ids, array( $pfms_main ) ) );

// One sub-site deactivates on its own: its teardown only.
$pfms_arm( array( $pfms_main, $pfms_sub ) );
switch_to_blog( $pfms_sub );
Perdita_Firewall_Config::on_deactivate( false );
restore_current_blog();
$ok( array( false, false ) === $pfms_armed( $pfms_sub ), 'firewall multisite: a sub-site deactivation removes that site\'s uploads block and core check event' );
$ok( array( true, true ) === $pfms_armed( $pfms_main ) && is_file( $pfms_cfg ) && is_file( $pfms_mu ), 'firewall multisite: a sub-site deactivation leaves the main site and the network firewall alone' );

// The network deactivates through WordPress's hook: every site's teardown
// runs while the shared files still stand, and the files go last.
$pfms_arm( $pfms_ids );
$pfms_seen = array();
$pfms_spy  = static function ( $new_id, $old_id, $context = 'switch' ) use ( &$pfms_seen, $pfms_main, $pfms_cfg ) {
	if ( 'switch' === $context && (int) $new_id !== $pfms_main ) {
		$pfms_seen[] = is_file( $pfms_cfg );
	}
};
add_action( 'switch_blog', $pfms_spy, 10, 3 );
do_action( $pfms_hook, true );
remove_action( 'switch_blog', $pfms_spy, 10 );
$pfms_left = array();
foreach ( $pfms_ids as $pfms_id ) {
	if ( array( false, false ) !== $pfms_armed( $pfms_id ) ) {
		$pfms_left[] = $pfms_id;
	}
}
$ok( $pfms_seen && ! in_array( false, $pfms_seen, true ), 'firewall multisite: a network deactivation tears down each site while the config still stands (' . count( array_filter( $pfms_seen ) ) . ' of ' . count( $pfms_seen ) . ' site passes)' );
$ok( array() === $pfms_left, 'firewall multisite: a network deactivation removes the uploads block and the core check event on every site' . ( $pfms_left ? ' (left on ' . implode( ',', $pfms_left ) . ')' : '' ) );
$ok( ! is_file( $pfms_cfg ) && ! is_file( $pfms_mu ), 'firewall multisite: a network deactivation removes the config and the mu-plugin' );
$ok( get_current_blog_id() === $pfms_start, 'firewall multisite: a network deactivation returns to the site it started on' );
$GLOBALS['is_apache'] = $pfms_was_apache;

// A large network skips the pass over every site and still removes the files.
$pfms_rearm();
$pfms_arm( $pfms_ids );
$pfms_seen = array();
add_filter( 'wp_is_large_network', '__return_true' );
add_action( 'switch_blog', $pfms_spy, 10, 3 );
do_action( $pfms_hook, true );
remove_action( 'switch_blog', $pfms_spy, 10 );
remove_filter( 'wp_is_large_network', '__return_true' );
$ok( ! $pfms_seen && array( true, true ) === $pfms_armed( $pfms_sub ), 'firewall multisite: a large network\'s deactivation visits no sub-site' );
$ok( ! is_file( $pfms_cfg ) && ! is_file( $pfms_mu ), 'firewall multisite: a large network\'s deactivation still removes the config and the mu-plugin' );

// A second network deactivates: its own sites only, and the main network's
// firewall keeps running.
$pfms_rearm();
$pfms_arm( $pfms_ids );
global $wpdb;
$wpdb->insert(
	$wpdb->site,
	array(
		'domain' => 'pfms-net2.example.test',
		'path'   => '/',
	)
);
$pfms_net2 = (int) $wpdb->insert_id;
if ( $pfms_net2 ) {
	wp_update_site( $pfms_sub, array( 'network_id' => $pfms_net2 ) );
	$pfms_net_prev           = $GLOBALS['current_site'];
	$GLOBALS['current_site'] = WP_Network::get_instance( $pfms_net2 );
	switch_to_blog( $pfms_sub );
	do_action( $pfms_hook, true );
	restore_current_blog();
	$GLOBALS['current_site'] = $pfms_net_prev;
	$pfms_still              = array();
	foreach ( array_diff( $pfms_ids, array( $pfms_sub ) ) as $pfms_id ) {
		if ( array( true, true ) !== $pfms_armed( $pfms_id ) ) {
			$pfms_still[] = $pfms_id;
		}
	}
	$ok( array( false, false ) === $pfms_armed( $pfms_sub ) && ! $pfms_still, 'firewall multisite: a second network\'s deactivation tears down its own sites only' . ( $pfms_still ? ' (also tore down ' . implode( ',', $pfms_still ) . ')' : '' ) );
	$ok( is_file( $pfms_cfg ) && is_file( $pfms_mu ), 'firewall multisite: a second network\'s deactivation leaves the main network\'s config and mu-plugin' );
	wp_update_site( $pfms_sub, array( 'network_id' => (int) get_main_network_id() ) );
	$wpdb->delete( $wpdb->sitemeta, array( 'site_id' => $pfms_net2 ) );
	$wpdb->delete( $wpdb->site, array( 'id' => $pfms_net2 ) );
	clean_network_cache( $pfms_net2 );
	$ok( (int) get_site( $pfms_sub )->network_id === (int) get_main_network_id() && ! WP_Network::get_instance( $pfms_net2 ), 'firewall multisite: the second network is gone and the sub-site is back' );
} else {
	$ok( false, 'firewall multisite: a second network for the deactivation check' );
}

/* ---------- restore ---------- */

remove_filter( 'option_perdita_core', $pfms_force );
foreach ( $pfms_ids as $pfms_id ) {
	switch_to_blog( $pfms_id );
	foreach ( $pfms_opt_names as $pfms_name ) {
		// The settings restore recompiles on the main site, which may write
		// the key and the state again, so those two go back after it.
		$pfms_value = $pfms_orig[ $pfms_id ]['opt'][ $pfms_name ];
		if ( '__pfms_absent__' === $pfms_value ) {
			delete_option( $pfms_name );
		} else {
			update_option( $pfms_name, $pfms_value );
		}
	}
	$pfms_ht = $pfms_orig[ $pfms_id ]['ht'];
	if ( null === $pfms_orig[ $pfms_id ]['ht_value'] ) {
		if ( is_file( $pfms_ht ) ) {
			unlink( $pfms_ht );
		}
	} elseif ( ! is_file( $pfms_ht ) || file_get_contents( $pfms_ht ) !== $pfms_orig[ $pfms_id ]['ht_value'] ) {
		file_put_contents( $pfms_ht, $pfms_orig[ $pfms_id ]['ht_value'] );
	}
	update_option( 'cron', $pfms_orig[ $pfms_id ]['cron'] );
	restore_current_blog();
}
if ( (string) get_site( $pfms_sub )->domain !== $pfms_sub_domain ) {
	wp_update_site( $pfms_sub, array( 'domain' => $pfms_sub_domain ) );
}
foreach ( $pfms_filters as $pfms_hook => $pfms_cb ) {
	remove_filter( $pfms_hook, $pfms_cb );
}
$pfms_rm = function ( $dir ) use ( &$pfms_rm ) {
	foreach ( (array) glob( rtrim( $dir, '/' ) . '/{,.}[!.,!..]*', GLOB_BRACE ) as $pfms_f ) {
		is_dir( $pfms_f ) ? $pfms_rm( $pfms_f ) : unlink( $pfms_f );
	}
	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- test cleanup.
};
$pfms_rm( $pfms_tmp );
if ( '__pfms_absent__' === $pfms_store_was ) {
	delete_network_option( get_main_network_id(), Perdita_Firewall_Config::STORE_OPTION );
} else {
	update_network_option( get_main_network_id(), Perdita_Firewall_Config::STORE_OPTION, $pfms_store_was );
}

$pfms_drift = array();
foreach ( $pfms_ids as $pfms_id ) {
	switch_to_blog( $pfms_id );
	foreach ( $pfms_opt_names as $pfms_name ) {
		if ( get_option( $pfms_name, '__pfms_absent__' ) !== $pfms_orig[ $pfms_id ]['opt'][ $pfms_name ] ) {
			$pfms_drift[] = $pfms_id . ':' . $pfms_name;
		}
	}
	$pfms_ht = $pfms_orig[ $pfms_id ]['ht'];
	if ( ( is_file( $pfms_ht ) ? (string) file_get_contents( $pfms_ht ) : null ) !== $pfms_orig[ $pfms_id ]['ht_value'] ) {
		$pfms_drift[] = $pfms_id . ':uploads .htaccess';
	}
	if ( get_option( 'cron', array() ) !== $pfms_orig[ $pfms_id ]['cron'] ) {
		$pfms_drift[] = $pfms_id . ':cron';
	}
	restore_current_blog();
}
$ok( array() === $pfms_drift && ! is_dir( $pfms_tmp ) && (string) get_site( $pfms_sub )->domain === $pfms_sub_domain, 'firewall multisite: every option, uploads .htaccess, cron list, and site domain is back, and the temp folder is gone' . ( $pfms_drift ? ' (' . implode( ', ', $pfms_drift ) . ')' : '' ) );
$ok( is_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' ) === $pfms_live_config && is_file( WP_CONTENT_DIR . '/mu-plugins/0-perdita-firewall.php' ) === $pfms_live_mu, 'firewall multisite: the live config and mu-plugin are as they were' );
