<?php
/**
 * Perdita Core smoke tests: the firewall on multisite, and its nginx rule.
 *
 * The firewall folder, the bootstrap, and the loaders serve every site in a
 * network, so the main site's settings alone build them. On a single site
 * these checks cover the nginx rule and the helpers. On multisite (run the
 * suite against the network's main site), they also cover a sub-site's
 * save, compile, and screen, and the per-site teardown a network
 * deactivation runs.
 *
 * Loaded by tests/smoke.php's fragment loop. The compiler and the loaders
 * write into a temp folder through the perdita_firewall_* path filters.
 * Every option, uploads .htaccess, and cron event goes back at the end.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- firewall on multisite (tests/smoke-security-firewall-multisite.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-config.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-loader.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-firewall-admin.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';

// The checks call the new helpers through this guard, so a build without
// them reports failures instead of stopping the suite with a fatal error.
$pfms_call = static function ( $method, ...$args ) {
	return method_exists( 'Perdita_Firewall_Config', $method ) ? call_user_func_array( array( 'Perdita_Firewall_Config', $method ), $args ) : null;
};

/* ---------- nginx rule (every install) ---------- */

$pfms_content = trim( (string) wp_parse_url( content_url( '/' ), PHP_URL_PATH ), '/' );
$pfms_prefix  = '/' . ( '' === $pfms_content ? '' : $pfms_content . '/' ) . 'perdita-firewall/';
$pfms_rule    = (string) $pfms_call( 'nginx_rule' );
$ok( 'location ^~ ' . $pfms_prefix . ' { deny all; }' === $pfms_rule, 'firewall nginx: the rule denies ' . $pfms_prefix . ', the folder under content_url()' );
$ok( 0 !== strpos( '/' . ( '' === $pfms_content ? '' : $pfms_content . '/' ) . 'perdita-firewall-bootstrap.php', $pfms_prefix ), 'firewall nginx: the rule leaves the bootstrap beside the folder alone' );
$pfms_moved = static function ( $url, $path ) {
	return home_url( '/assets/c' . ( '' === (string) $path ? '' : '/' . ltrim( (string) $path, '/' ) ) );
};
add_filter( 'content_url', $pfms_moved, 10, 2 );
$pfms_rule_moved = (string) $pfms_call( 'nginx_rule' );
remove_filter( 'content_url', $pfms_moved, 10 );
$pfms_home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
$ok( 'location ^~ /' . ( '' === $pfms_home ? '' : $pfms_home . '/' ) . 'assets/c/perdita-firewall/ { deny all; }' === $pfms_rule_moved, 'firewall nginx: a moved content folder moves the rule with it' );

ob_start();
Perdita_Security_Firewall_Admin::render_section( Perdita_Firewall_Config::defaults() );
$pfms_html = (string) ob_get_clean();
$ok( '' !== $pfms_rule && false !== strpos( $pfms_html, '<code>' . esc_html( $pfms_rule ) . '</code>' ), 'firewall nginx: the Security screen prints the rule for nginx owners' );

if ( ! is_multisite() ) {
	$ok( false === $pfms_call( 'on_sub_site' ) && 0 === $pfms_call( 'main_site_id' ), 'firewall multisite: a single site is never a sub-site' );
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

// Everything the checks change, per site.
$pfms_opt_names = array( 'perdita_security_settings', Perdita_Firewall_Config::KEY_OPTION, Perdita_Firewall_Config::STATE_OPTION );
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
	$pfms_orig[ $pfms_id ]['cron']     = wp_next_scheduled( Perdita_Security::CORE_CHECK_CRON );
	restore_current_blog();
}
$pfms_live_config = is_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' );
$pfms_live_mu     = is_file( WP_CONTENT_DIR . '/mu-plugins/0-perdita-firewall.php' );

$pfms_tmp = trailingslashit( get_temp_dir() ) . 'pfms-smoke-' . wp_generate_password( 8, false ) . '/';
wp_mkdir_p( $pfms_tmp . 'root' );
wp_mkdir_p( $pfms_tmp . 'mu' );
$pfms_filters = array(
	'perdita_firewall_dir'            => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'perdita-firewall/';
	},
	'perdita_firewall_bootstrap_path' => function () use ( $pfms_tmp ) {
		return $pfms_tmp . 'perdita-firewall-bootstrap.php';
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
	// Security on for every site, whatever each site stored.
	'option_perdita_core'             => function ( $value ) {
		$value                        = is_array( $value ) ? $value : array();
		$value['modules']['security'] = true;
		return $value;
	},
);
foreach ( $pfms_filters as $pfms_hook => $pfms_cb ) {
	add_filter( $pfms_hook, $pfms_cb );
}
$pfms_mu     = $pfms_tmp . 'mu/0-perdita-firewall.php';
$pfms_cfg    = Perdita_Firewall_Config::config_path();
$pfms_hash   = static function () use ( $pfms_cfg ) {
	return is_file( $pfms_cfg ) ? md5_file( $pfms_cfg ) : '';
};
$pfms_save   = static function ( array $values ) {
	$s = get_option( 'perdita_security_settings', array() );
	update_option( 'perdita_security_settings', array_merge( is_array( $s ) ? $s : array(), $values ) );
};

// The main site turns the firewall on in block mode with the mu-plugin loader.
switch_to_blog( $pfms_main );
$ok( false === $pfms_call( 'on_sub_site' ) && $pfms_main === $pfms_call( 'main_site_id' ), 'firewall multisite: the main site builds the firewall' );
$pfms_save(
	array(
		'firewall'      => true,
		'firewall_mode' => 'block',
		'firewall_load' => 'mu',
	)
);
Perdita_Firewall_Config::compile();
$pfms_main_hash = $pfms_hash();
$ok( '' !== $pfms_main_hash && is_file( $pfms_mu ) && false !== strpos( (string) file_get_contents( $pfms_cfg ), "'mode' => 'block'" ), 'firewall multisite: the main site writes the config in block mode and the mu-plugin' );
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

ob_start();
Perdita_Security_Firewall_Admin::render_section( get_option( 'perdita_security_settings' ) );
$pfms_sub_html = (string) ob_get_clean();
$ok( false !== strpos( $pfms_sub_html, esc_html( (string) $pfms_call( 'network_message' ) ) ) && '' !== (string) $pfms_call( 'network_message' ), 'firewall multisite: the sub-site screen says the main site manages the firewall' );
$ok( false === strpos( $pfms_sub_html, 'perdita_fw_section' ) && false === strpos( $pfms_sub_html, 'name="firewall_mode"' ), 'firewall multisite: the sub-site screen has no firewall field, so its save keeps the stored firewall keys' );
$pfms_user    = get_current_user_id();
$pfms_supers  = get_super_admins();
$pfms_super   = $pfms_supers ? get_user_by( 'login', $pfms_supers[0] ) : false;
if ( $pfms_super ) {
	wp_set_current_user( $pfms_super->ID );
	ob_start();
	Perdita_Security_Firewall_Admin::render_section( get_option( 'perdita_security_settings' ) );
	$pfms_super_html = (string) ob_get_clean();
	wp_set_current_user( $pfms_user );
	$ok( false !== strpos( $pfms_super_html, 'href="' . esc_url( get_admin_url( $pfms_main, 'admin.php?page=perdita-security' ) ) . '"' ), 'firewall multisite: a super admin on a sub-site gets a link to the main site\'s Security screen' );
} else {
	echo "SKIP  firewall multisite super admin link (no super admin)\n";
}
restore_current_blog();

// The main site still decides: off removes the files, on writes them again.
switch_to_blog( $pfms_main );
$pfms_save( array( 'firewall' => false ) );
$ok( ! is_file( $pfms_cfg ) && ! is_file( $pfms_mu ), 'firewall multisite: the main site turning the firewall off removes the config and the mu-plugin' );
$pfms_save( array( 'firewall' => true ) );
$ok( is_file( $pfms_cfg ) && is_file( $pfms_mu ), 'firewall multisite: the main site turning it back on writes them again' );
$pfms_boot_before = is_file( Perdita_Firewall_Config::bootstrap_path() );
$pfms_hash_on     = $pfms_hash();
restore_current_blog();

// Uninstall runs once per site: a sub-site's pass leaves the network's files.
switch_to_blog( $pfms_sub );
Perdita_Firewall_Config::uninstall();
restore_current_blog();
$ok( '' !== $pfms_hash_on && $pfms_hash() === $pfms_hash_on && is_file( $pfms_mu ) && is_file( Perdita_Firewall_Config::bootstrap_path() ) === $pfms_boot_before, 'firewall multisite: a sub-site\'s uninstall pass leaves the network\'s config, mu-plugin, and bootstrap alone' );

/* ---------- deactivation ---------- */

$pfms_arm = static function ( array $ids ) {
	foreach ( $ids as $id ) {
		switch_to_blog( $id );
		Perdita_Security::sync_uploads_block( true );
		if ( ! wp_next_scheduled( Perdita_Security::CORE_CHECK_CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Perdita_Security::CORE_CHECK_CRON );
		}
		restore_current_blog();
	}
};
$pfms_armed = static function ( $id ) {
	switch_to_blog( $id );
	$up    = wp_get_upload_dir();
	$ht    = trailingslashit( $up['basedir'] ) . '.htaccess';
	$block = is_file( $ht ) && false !== strpos( (string) file_get_contents( $ht ), Perdita_Security::uploads_block() );
	$cron  = false !== wp_next_scheduled( Perdita_Security::CORE_CHECK_CRON );
	restore_current_blog();
	return array( $block, $cron );
};

// One sub-site deactivates on its own: its teardown only.
$pfms_arm( array( $pfms_main, $pfms_sub ) );
switch_to_blog( $pfms_sub );
Perdita_Firewall_Config::on_deactivate( false );
restore_current_blog();
$ok( array( false, false ) === $pfms_armed( $pfms_sub ), 'firewall multisite: a sub-site deactivation removes that site\'s uploads block and core check event' );
$ok( array( true, true ) === $pfms_armed( $pfms_main ) && is_file( $pfms_cfg ) && is_file( $pfms_mu ), 'firewall multisite: a sub-site deactivation leaves the main site and the network firewall alone' );

// The network deactivates: the loaders and every site's teardown.
$pfms_arm( $pfms_ids );
Perdita_Firewall_Config::on_deactivate( true );
$pfms_left = array();
foreach ( $pfms_ids as $pfms_id ) {
	if ( array( false, false ) !== $pfms_armed( $pfms_id ) ) {
		$pfms_left[] = $pfms_id;
	}
}
$ok( array() === $pfms_left, 'firewall multisite: a network deactivation removes the uploads block and the core check event on every site' . ( $pfms_left ? ' (left on ' . implode( ',', $pfms_left ) . ')' : '' ) );
$ok( ! is_file( $pfms_cfg ) && ! is_file( $pfms_mu ), 'firewall multisite: a network deactivation removes the config and the mu-plugin' );
$ok( get_current_blog_id() === $pfms_start, 'firewall multisite: a network deactivation returns to the site it started on' );

/* ---------- restore ---------- */

foreach ( $pfms_ids as $pfms_id ) {
	switch_to_blog( $pfms_id );
	foreach ( array( 'perdita_security_settings', Perdita_Firewall_Config::KEY_OPTION, Perdita_Firewall_Config::STATE_OPTION ) as $pfms_name ) {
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
	wp_clear_scheduled_hook( Perdita_Security::CORE_CHECK_CRON );
	if ( $pfms_orig[ $pfms_id ]['cron'] ) {
		wp_schedule_event( $pfms_orig[ $pfms_id ]['cron'], 'daily', Perdita_Security::CORE_CHECK_CRON );
	}
	restore_current_blog();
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
	if ( (bool) wp_next_scheduled( Perdita_Security::CORE_CHECK_CRON ) !== (bool) $pfms_orig[ $pfms_id ]['cron'] ) {
		$pfms_drift[] = $pfms_id . ':cron';
	}
	restore_current_blog();
}
$ok( array() === $pfms_drift && ! is_dir( $pfms_tmp ), 'firewall multisite: every option, uploads .htaccess, and cron event is back, and the temp folder is gone' . ( $pfms_drift ? ' (' . implode( ', ', $pfms_drift ) . ')' : '' ) );
$ok( is_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' ) === $pfms_live_config && is_file( WP_CONTENT_DIR . '/mu-plugins/0-perdita-firewall.php' ) === $pfms_live_mu, 'firewall multisite: the live config and mu-plugin are as they were' );
