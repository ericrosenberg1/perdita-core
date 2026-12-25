<?php
/**
 * Perdita Core smoke tests: Switch to Perdita, the registry, the PHP config
 * reader, the page cache sources leftovers, deactivate and reactivate, the
 * screen's handler and notices.
 *
 * Loaded by tests/smoke.php. Every option, file, plugin and cron event this
 * touches is put back at the end, and by a shutdown function too if a test
 * dies on the way.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- Switch to Perdita: registry, page cache, leftovers and the screen (tests/smoke-switch.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-source.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-target.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-php-config.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-leftovers.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-admin.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
Perdita_Switch_Target::load( 'caching' );

/* ---------- sandbox: never the live wp-config.php or .htaccess ---------- */

// Switch only reads. wp-config.php, .htaccess, and advanced-cache.php are
// hashed here and again at the end. The .htaccess it reads is a copy in a
// temp folder, through the plugin's own path filter.
$pdsw_live_cfg = is_file( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
$pdsw_live_ht  = trailingslashit( get_home_path() ) . '.htaccess';
$pdsw_live_was = array();
foreach ( array( $pdsw_live_cfg, $pdsw_live_ht, Perdita_Switch_Leftovers::dropin_path() ) as $pdsw_p ) {
	$pdsw_live_was[ $pdsw_p ] = is_file( $pdsw_p ) ? md5_file( $pdsw_p ) : null;
}
$pdsw_sandbox = trailingslashit( get_temp_dir() ) . 'pdsw-files-' . wp_generate_password( 10, false );
wp_mkdir_p( $pdsw_sandbox );
$pdsw_ht_copy = $pdsw_sandbox . '/.htaccess';
file_put_contents( $pdsw_ht_copy, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
$pdsw_ht_filter = static function () use ( $pdsw_ht_copy ) {
	return $pdsw_ht_copy;
};
add_filter( 'perdita_switch_htaccess_path', $pdsw_ht_filter );
register_shutdown_function(
	static function () use ( $pdsw_sandbox ) {
		foreach ( (array) glob( $pdsw_sandbox . '/{,.}[!.]*', GLOB_BRACE ) as $f ) {
			if ( is_file( $f ) || is_link( $f ) ) {
				unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		if ( is_dir( $pdsw_sandbox ) ) {
			rmdir( $pdsw_sandbox ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
);

/* ---------- snapshot and restore ---------- */

$pdsw_missing = '__pdsw_missing__';
$pdsw_names   = array(
	'perdita_core',
	'perdita_settings',
	'perdita_caching_settings',
	'perdita_switch_state',
	'perdita_switch_snapshots',
	'active_plugins',
	'cron',
	'ossdl_off_cdn_url',
	'ossdl_off_include_dirs',
	'ossdl_off_exclude',
	'ossdl_cname',
	'WpFastestCache',
	'WpFastestCacheExclude',
	'WpFastestCacheCDN',
	'litespeed.conf.cache',
	'litespeed.conf.cache-ttl_pub',
	'litespeed.conf.cache-mobile',
	'litespeed.conf.cache-exc',
	'litespeed.conf.cache-exc_useragents',
	'litespeed.conf.cache-exc_cookies',
	'litespeed.conf.crawler',
	'litespeed.conf.crawler-crawl_interval',
	'litespeed.conf.cdn',
	'litespeed.conf.cdn-mapping',
	'cache_enabler',
);
$pdsw_saved = array();
foreach ( $pdsw_names as $pdsw_n ) {
	$pdsw_saved[ $pdsw_n ] = get_option( $pdsw_n, $pdsw_missing );
}
$pdsw_wpsc_cfg = WP_CONTENT_DIR . '/wp-cache-config.php';
$pdsw_w3_dir   = WP_CONTENT_DIR . '/w3tc-config';
$pdsw_files    = array(
	$pdsw_wpsc_cfg,
	$pdsw_w3_dir . '/master.php',
	Perdita_Switch_Leftovers::dropin_path(),
	$pdsw_ht_copy,
);
$pdsw_file_was = array();
foreach ( $pdsw_files as $pdsw_f ) {
	$pdsw_file_was[ $pdsw_f ] = is_file( $pdsw_f ) ? (string) file_get_contents( $pdsw_f ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
}
$pdsw_had_w3_dir = is_dir( $pdsw_w3_dir );
$pdsw_stub_dirs  = array();
$pdsw_users      = array();
$pdsw_user_was   = get_current_user_id();

$GLOBALS['pdsw_cleanup_done'] = false;
$pdsw_cleanup                 = static function () use ( $pdsw_saved, $pdsw_missing, $pdsw_file_was, $pdsw_had_w3_dir, $pdsw_w3_dir, &$pdsw_stub_dirs, &$pdsw_users, $pdsw_user_was ) {
	if ( $GLOBALS['pdsw_cleanup_done'] ) {
		return;
	}
	$GLOBALS['pdsw_cleanup_done'] = true;
	delete_transient( Perdita_Switch::JOB );
	foreach ( $pdsw_saved as $name => $value ) {
		if ( $pdsw_missing === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}
	foreach ( $pdsw_file_was as $path => $body ) {
		if ( null === $body ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		} elseif ( ! is_file( $path ) || (string) file_get_contents( $path ) !== $body ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}
	if ( ! $pdsw_had_w3_dir && is_dir( $pdsw_w3_dir ) ) {
		rmdir( $pdsw_w3_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	foreach ( $pdsw_stub_dirs as $dir ) {
		foreach ( (array) glob( $dir . '/*' ) as $stub ) {
			unlink( $stub ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
	wp_clean_plugins_cache( false );
	foreach ( $pdsw_users as $uid ) {
		if ( is_multisite() ) {
			revoke_super_admin( $uid );
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
	}
	wp_set_current_user( $pdsw_user_was );
	Perdita_Switch::sources( true );
};
register_shutdown_function( $pdsw_cleanup );

$pdsw_rows = static function ( array $plan, $target = null, $status = null ) {
	$out = array();
	foreach ( $plan['rows'] as $row ) {
		if ( ( null === $target || $row['target'] === $target ) && ( null === $status || $row['status'] === $status ) ) {
			$out[] = $row;
		}
	}
	return $out;
};
$pdsw_plan = static function ( $id ) {
	Perdita_Switch::sources( true );
	return Perdita_Switch::get( $id )->plan();
};
$pdsw_put  = static function ( $path, $body ) {
	file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};

/* =============================================================
 * The registry.
 * ============================================================= */

$pdsw_all = Perdita_Switch::sources( true );
$ok( 26 === count( $pdsw_all ), 'registry: Core registers 26 sources' );
$pdsw_bad_ok = true;
foreach ( $pdsw_all as $pdsw_id => $pdsw_src ) {
	if ( $pdsw_id !== $pdsw_src->id() || ! in_array( $pdsw_src->module(), array( 'caching', 'seo', 'smtp', 'analytics', 'security', 'forms' ), true ) || ! $pdsw_src->plugin_files() ) {
		$pdsw_bad_ok = false;
	}
}
$ok( $pdsw_bad_ok, 'registry: every source has a matching id, a Core module and plugin files' );

$pdsw_filter = static function ( $list ) {
	$list['not-a-source'] = new stdClass();
	$list['mismatch']     = $list['yoast'];
	$list['Bad Id']       = $list['yoast'];
	unset( $list['loginizer'] );
	return $list;
};
add_filter( 'perdita_switch_sources', $pdsw_filter );
$pdsw_f = Perdita_Switch::sources( true );
remove_filter( 'perdita_switch_sources', $pdsw_filter );
$ok( ! isset( $pdsw_f['not-a-source'], $pdsw_f['mismatch'], $pdsw_f['Bad Id'], $pdsw_f['loginizer'] ) && isset( $pdsw_f['yoast'] ), 'registry: the filter can remove a source, and anything that isn\'t a source under its own id is dropped' );

/* =============================================================
 * The PHP config reader never runs the file.
 * ============================================================= */

$pdsw_canary = get_temp_dir() . 'pdsw-canary-' . wp_generate_password( 8, false );
$pdsw_cfg    = Perdita_Switch_PHP_Config::parse(
	implode(
		"\n",
		array(
			'<?php',
			'$cache_enabled = true;',
			'$cache_max_time = 7200; // two hours',
			'$cache_rejected_uri = array ( 0 => \'wp-.*\\\\.php\', 1 => \'index\\\\.php\', 2 => \'/cart/\', );',
			'$wp_cache_pages[ "feed" ] = 0;',
			'$neg = -5;',
			'$pi = 3.5;',
			'$short = [ "a", [ "b" => null ] ];',
			'$called = system( "touch ' . $pdsw_canary . '" );',
			'$tick = `touch ' . $pdsw_canary . '`;',
			'include "' . $pdsw_canary . '";',
			'$interp = "x{$cache_enabled}";',
			'$const = ABSPATH;',
			'$obj = new ArrayObject( array() );',
			'$concat = "a" . "b";',
			'if ( true ) { $cache_enabled = false; }',
			'$after = "kept";',
			'$heredoc = <' . '<<EOT',
			'text',
			'EOT;',
			'$last = 1;',
		)
	)
);
$ok( true === $pdsw_cfg['cache_enabled'] && 7200 === $pdsw_cfg['cache_max_time'] && array( 'wp-.*\\.php', 'index\\.php', '/cart/' ) === $pdsw_cfg['cache_rejected_uri'], 'php config: scalars and arrays read as literals, escapes decoded' );
$ok( array( 'feed' => 0 ) === $pdsw_cfg['wp_cache_pages'] && -5 === $pdsw_cfg['neg'] && 3.5 === $pdsw_cfg['pi'] && array( 'a', array( 'b' => null ) ) === $pdsw_cfg['short'], 'php config: keyed assignment, negatives, floats and short arrays' );
$ok( ! array_intersect( array( 'called', 'tick', 'interp', 'const', 'obj', 'concat', 'heredoc' ), array_keys( $pdsw_cfg ) ), 'php config: calls, backticks, interpolation, constants, objects, concatenation and heredocs are skipped' );
$ok( 'kept' === $pdsw_cfg['after'] && 1 === $pdsw_cfg['last'] && true === $pdsw_cfg['cache_enabled'], 'php config: an assignment inside an if block doesn\'t count, and reading carries on after it' );
$ok( ! file_exists( $pdsw_canary ), 'php config: nothing in the file ran' );
$ok( array() === Perdita_Switch_PHP_Config::parse( '<?php $x = 1;' . str_repeat( ' ', Perdita_Switch_PHP_Config::MAX_BYTES ) ) && array() === Perdita_Switch_PHP_Config::parse_file( WP_CONTENT_DIR . '/no-such-file.php' ), 'php config: an oversize source or a missing file reads as empty' );
$pdsw_deep = '<?php $d = ' . str_repeat( 'array(', 12 ) . '1' . str_repeat( ')', 12 ) . '; $e = 2;';
$pdsw_dp   = Perdita_Switch_PHP_Config::parse( $pdsw_deep );
$ok( ! isset( $pdsw_dp['d'] ) && 2 === $pdsw_dp['e'], 'php config: nesting past the limit is skipped' );

/* =============================================================
 * WP Super Cache.
 * ============================================================= */

update_option( 'ossdl_off_cdn_url', 'https://cdn.example.com' );
update_option( 'ossdl_off_include_dirs', 'wp-content,wp-includes' );
update_option( 'ossdl_off_exclude', '.php,.js' );
update_option( 'ossdl_cname', '' );
$pdsw_put(
	$pdsw_wpsc_cfg,
	implode(
		"\n",
		array(
			'<?php',
			'$cache_enabled = true;',
			'$cache_max_time = 5400;',
			'$cache_schedule_type = \'interval\';',
			'$cache_time_interval = 600;',
			'$cache_rejected_uri = array ( 0 => \'wp-.*\\\\.php\', 1 => \'index\\\\.php\', 2 => \'/cart/\', 3 => \'\\/checkout\\/\', 4 => \'shop.*\', 5 => \'my-account\', );',
			'$cache_rejected_user_agent = array ( 0 => \'bot\', 1 => \'"><img src=x onerror=alert(1)>\', );',
			'$wpsc_rejected_cookies = array ( 0 => \'wordpress_logged_in\', 1 => \'wp_woocommerce_.*\', );',
			'$wp_cache_mobile_enabled = 1;',
			'$cache_compression = 1;',
			'$wp_cache_preload_on = 1;',
			'$wp_cache_preload_interval = 90;',
			'$wp_cache_pages[ "feed" ] = 0;',
			'$wp_cache_not_logged_in = 0;',
			'$ossdlcdn = 1;',
			'$cache_path = WP_CONTENT_DIR . \'/cache/\';',
		)
	)
);
$pdsw_p     = $pdsw_plan( 'wp-super-cache' );
$pdsw_patch = $pdsw_p['patch'];
$ok( true === $pdsw_patch['enabled'] && ! isset( $pdsw_patch['early_serve'] ) && 2 === $pdsw_patch['ttl_hours'], 'wpsc: on, and 5,400 seconds rounds to 2 hours' );
$ok( 'hourly' === $pdsw_patch['gc_schedule'], 'wpsc: a 10 minute sweep maps to hourly' );
$ok( array( '/cart/', '/checkout/' ) === $pdsw_patch['exclude_paths'], 'wpsc: plain paths import, with escaped slashes unescaped and WordPress\'s defaults left out' );
$ok( 2 === count( $pdsw_rows( $pdsw_p, 'Never cache these paths', 'skip' ) ), 'wpsc: a pattern and a path without a leading slash show as refused' );
$ok( array( 'wordpress_logged_in' ) === $pdsw_patch['reject_cookies'] && 1 === count( $pdsw_rows( $pdsw_p, 'Skip the cache for these cookies', 'skip' ) ), 'wpsc: a plain cookie name imports and a pattern doesn\'t' );
$ok( true === $pdsw_patch['mobile_cache'] && true === $pdsw_patch['gzip'] && true === $pdsw_patch['preload'] && 2 === $pdsw_patch['preload_interval_hours'] && true === $pdsw_patch['cache_feeds'], 'wpsc: phones, gzip, preload every 90 minutes as 2 hours, and feeds' );
$ok( true === $pdsw_patch['cdn_enabled'] && 'cdn.example.com' === $pdsw_patch['cdn_host'] && array( 'wp-content', 'wp-includes' ) === $pdsw_patch['cdn_dirs'] && array( '.php', '.js' ) === $pdsw_patch['cdn_exclude'], 'wpsc: the CDN settings import from the ossdl options' );
$ok( (bool) $pdsw_rows( $pdsw_p, '', 'none' ), 'wpsc: caching for known users shows as no match' );
$ok( array( 'bot' ) === $pdsw_patch['reject_user_agents'] && 1 === count( $pdsw_rows( $pdsw_p, 'Skip the cache for these user agents', 'skip' ) ), 'wpsc: a user agent the module would store altered (markup stripped) is refused, not imported changed' );
$ok( ! isset( $pdsw_patch['cache_path'] ), 'wpsc: a value built from a constant never reaches the plan' );

$pdsw_caching_before = get_option( 'perdita_caching_settings', $pdsw_missing );
$pdsw_module_before  = Perdita_Core::module_state( 'caching' );
$pdsw_res            = Perdita_Switch::import( 'wp-super-cache', array( 'enable_module' => true ) );
$pdsw_now            = Perdita_Caching::settings();
$ok( $pdsw_res['ok'] && true === $pdsw_now['enabled'] && 2 === $pdsw_now['ttl_hours'] && array( '/cart/', '/checkout/' ) === $pdsw_now['exclude_paths'], 'wpsc: import saves through the caching module\'s own sanitize' );
$ok( true === Perdita_Core::module_state( 'caching' ), 'wpsc: "turn on Caching too" turns the module on' );
$ok( is_file( $pdsw_wpsc_cfg ) && false !== strpos( (string) file_get_contents( $pdsw_wpsc_cfg ), '$cache_max_time = 5400;' ), 'wpsc: its config file is untouched' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$pdsw_snap = Perdita_Switch::snapshot( 'wp-super-cache' );
update_option( 'perdita_caching_settings', array_merge( $pdsw_now, array( 'ttl_hours' => 33 ) ) );
Perdita_Switch::import( 'wp-super-cache' );
$ok( Perdita_Switch::snapshot( 'wp-super-cache' ) === $pdsw_snap, 'wpsc: importing again keeps the first snapshot' );
$pdsw_res = Perdita_Switch::undo( 'wp-super-cache' );
$ok( $pdsw_res['ok'] && get_option( 'perdita_caching_settings', $pdsw_missing ) === $pdsw_caching_before, 'wpsc: undo puts the caching settings back to before the first import' );
$ok( Perdita_Core::module_state( 'caching' ) === $pdsw_module_before, 'wpsc: undo puts the module back the way it was' );

/* =============================================================
 * W3 Total Cache, WP Fastest Cache, LiteSpeed Cache, Cache Enabler.
 * ============================================================= */

wp_mkdir_p( $pdsw_w3_dir );
$pdsw_put(
	$pdsw_w3_dir . '/master.php',
	'<?php exit; ?>' . wp_json_encode(
		array(
			'pgcache.enabled'               => true,
			'pgcache.lifetime'              => 3600,
			'pgcache.file.gc'               => 86400,
			'pgcache.reject.uri'            => array( 'wp-.*\\.php', 'index\\.php', '/members/' ),
			'pgcache.reject.ua'             => array( 'curl' ),
			'pgcache.reject.cookie'         => array( 'wptouch_switch_toggle' ),
			'pgcache.cache.feed'            => false,
			'pgcache.prime.enabled'         => true,
			'pgcache.prime.interval'        => 900,
			'browsercache.enabled'          => true,
			'browsercache.html.compression' => true,
			'mobile.enabled'                => true,
			'mobile.rgroups'                => array( 'phones' => array( 'enabled' => true ) ),
			'minify.enabled'                => true,
			'cdn.enabled'                   => true,
			'cdn.engine'                    => 'mirror',
			'cdn.mirror.domain'             => array( 'cdn1.example.net', 'cdn2.example.net' ),
			'cdn.reject.files'              => array( '{uploads_dir}/wpcf7_captcha/*' ),
		)
	)
);
$pdsw_p     = $pdsw_plan( 'w3-total-cache' );
$pdsw_patch = $pdsw_p['patch'];
$ok( true === $pdsw_patch['enabled'] && 1 === $pdsw_patch['ttl_hours'] && 'daily' === $pdsw_patch['gc_schedule'] && array( '/members/' ) === $pdsw_patch['exclude_paths'], 'w3tc: the JSON after the exit line reads, with lifetime, sweep and exclusions' );
$ok( true === $pdsw_patch['gzip'] && true === $pdsw_patch['mobile_cache'] && true === $pdsw_patch['preload'] && 1 === $pdsw_patch['preload_interval_hours'] && false === $pdsw_patch['cache_feeds'], 'w3tc: gzip, phones, priming and feeds' );
$ok( 'cdn1.example.net' === $pdsw_patch['cdn_host'] && (bool) $pdsw_rows( $pdsw_p, '', 'none' ), 'w3tc: the first mirror host imports and the second shows as no match' );

update_option( 'WpFastestCache', wp_json_encode( array( 'wpFastestCacheStatus' => 'on', 'wpFastestCacheMobileTheme' => 'on', 'wpFastestCachePreload' => 'on', 'wpFastestCacheLBC' => 'on' ) ) );
update_option(
	'WpFastestCacheExclude',
	wp_json_encode(
		array(
			array( 'prefix' => 'startwith', 'content' => 'members', 'type' => 'page' ),
			array( 'prefix' => 'exact', 'content' => 'about', 'type' => 'page' ),
			array( 'prefix' => 'contain', 'content' => 'Lighthouse', 'type' => 'useragent' ),
			array( 'prefix' => 'contain', 'content' => 'cart_hash', 'type' => 'cookie' ),
			array( 'prefix' => 'homepage', 'content' => 'homepage', 'type' => 'page' ),
		)
	)
);
update_option( 'WpFastestCacheCDN', wp_json_encode( array( array( 'cdnurl' => 'cdn.fastest.example', 'status' => 'true' ) ) ) );
$pdsw_p     = $pdsw_plan( 'wp-fastest-cache' );
$pdsw_patch = $pdsw_p['patch'];
$ok( true === $pdsw_patch['enabled'] && true === $pdsw_patch['mobile_cache'] && true === $pdsw_patch['preload'], 'wp fastest cache: status, mobile theme and preload from the JSON option' );
$ok( array( '/members' ) === $pdsw_patch['exclude_paths'] && array( 'Lighthouse' ) === $pdsw_patch['reject_user_agents'] && array( 'cart_hash' ) === $pdsw_patch['reject_cookies'], 'wp fastest cache: "starts with" pages, user agents and cookies import' );
$ok( 'cdn.fastest.example' === $pdsw_patch['cdn_host'] && (bool) $pdsw_rows( $pdsw_p, 'Never cache these paths', 'skip' ), 'wp fastest cache: the CDN imports and an exact-address rule shows as refused' );

update_option( 'litespeed.conf.cache', 1 );
update_option( 'litespeed.conf.cache-ttl_pub', 604800 );
update_option( 'litespeed.conf.cache-mobile', 0 );
update_option( 'litespeed.conf.cache-exc', wp_json_encode( array( '/basket/', '^/exact$' ) ) );
update_option( 'litespeed.conf.cache-exc_useragents', wp_json_encode( array( 'Pingdom' ) ) );
update_option( 'litespeed.conf.cache-exc_cookies', wp_json_encode( array( 'nocache_cookie' ) ) );
update_option( 'litespeed.conf.crawler', 1 );
update_option( 'litespeed.conf.crawler-crawl_interval', 302400 );
update_option( 'litespeed.conf.cdn', 1 );
update_option( 'litespeed.conf.cdn-mapping', wp_json_encode( array( array( 'url' => 'https://ls.cdn.example/', 'inc_img' => 1 ) ) ) );
$pdsw_p     = $pdsw_plan( 'litespeed-cache' );
$pdsw_patch = $pdsw_p['patch'];
$ok( true === $pdsw_patch['enabled'] && 168 === $pdsw_patch['ttl_hours'] && false === $pdsw_patch['mobile_cache'], 'litespeed: on, a week as 168 hours, and no phone copy' );
$ok( array( '/basket/', '/exact' ) === $pdsw_patch['exclude_paths'] && array( 'Pingdom' ) === $pdsw_patch['reject_user_agents'] && array( 'nocache_cookie' ) === $pdsw_patch['reject_cookies'], 'litespeed: URIs, user agents and cookies from JSON lists' );
$ok( 84 === $pdsw_patch['preload_interval_hours'] && 'ls.cdn.example' === $pdsw_patch['cdn_host'], 'litespeed: the crawler interval and the CDN mapping' );

update_option(
	'cache_enabler',
	array(
		'cache_expires'       => 1,
		'cache_expiry_time'   => 48,
		'mobile_cache'        => 1,
		'compress_cache'      => 0,
		'excluded_page_paths' => '/^(\/basket\/|\/checkout\/)$/',
		'excluded_cookies'    => '/^(?!wordpress_test_cookie)(comment_author|wp-postpass|wordpress_logged_in)/',
	)
);
$pdsw_p     = $pdsw_plan( 'cache-enabler' );
$pdsw_patch = $pdsw_p['patch'];
$ok( 48 === $pdsw_patch['ttl_hours'] && true === $pdsw_patch['mobile_cache'] && false === $pdsw_patch['gzip'], 'cache enabler: expiry, phones and compression' );
$ok( array( '/basket/', '/checkout/' ) === $pdsw_patch['exclude_paths'], 'cache enabler: a delimited regex of plain alternatives becomes plain paths' );
$ok( ! isset( $pdsw_patch['reject_cookies'] ) && (bool) $pdsw_rows( $pdsw_p, 'Skip the cache for these cookies', 'skip' ), 'cache enabler: a regex with a lookahead is refused whole' );
// Cache Enabler's own examples: a shared prefix or suffix around the group.
update_option( 'cache_enabler', array( 'excluded_page_paths' => '/^\/(cart|shop)\//', 'excluded_cookies' => '/^(comment_author|shop_session)_?/' ) );
$pdsw_patch = $pdsw_plan( 'cache-enabler' )['patch'];
$ok( array( '/cart/', '/shop/' ) === ( $pdsw_patch['exclude_paths'] ?? null ) && array( 'comment_author', 'shop_session' ) === ( $pdsw_patch['reject_cookies'] ?? null ), 'cache enabler: /^\/(cart|shop)\// and a cookie group with a _? suffix import as plain entries' );

// W3 Total Cache matches a rejected URI anywhere, so the row says so, and
// its CDN masks fill in their folder tokens or stay out.
$pdsw_w3c                     = json_decode( substr( (string) file_get_contents( $pdsw_w3_dir . '/master.php' ), strlen( '<?php exit; ?>' ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$pdsw_w3c['cdn.reject.files'] = array( '{uploads_dir}/wpcf7_captcha/*', '*.zip' );
$pdsw_put( $pdsw_w3_dir . '/master.php', '<?php exit; ?>' . wp_json_encode( $pdsw_w3c ) );
$pdsw_p   = $pdsw_plan( 'w3-total-cache' );
$pdsw_up  = (string) wp_parse_url( (string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
$pdsw_exc = $pdsw_rows( $pdsw_p, 'Never cache these paths' );
$ok( array( $pdsw_up . '/wpcf7_captcha/' ) === ( $pdsw_p['patch']['cdn_exclude'] ?? null ) && (bool) $pdsw_rows( $pdsw_p, 'CDN exclusions', 'skip' ), 'w3tc: {uploads_dir} fills in, a trailing /* becomes the folder, and *.zip is refused' );
$ok( $pdsw_exc && false !== strpos( (string) ( $pdsw_exc[0]['reason'] ?? '' ), '/shop/cart/' ), 'w3tc: the exclusions row says the plugin matched anywhere in an address' );

// WP Fastest Cache's free "Mobile" box keeps phones off the desktop copy.
update_option( 'WpFastestCache', wp_json_encode( array( 'wpFastestCacheStatus' => 'on', 'wpFastestCacheMobile' => 'on' ) ) );
$ok( true === ( $pdsw_plan( 'wp-fastest-cache' )['patch']['mobile_cache'] ?? null ), 'wp fastest cache: the free Mobile box turns on the phone copy' );

/* =============================================================
 * Deactivate, reactivate and leftovers, with a stand-in plugin.
 * ============================================================= */

$pdsw_stub_dir    = WP_PLUGIN_DIR . '/wp-super-cache';
$pdsw_stub_exists = is_dir( $pdsw_stub_dir );
if ( ! $pdsw_stub_exists ) {
	wp_mkdir_p( $pdsw_stub_dir );
	$pdsw_stub_dirs[] = $pdsw_stub_dir;
	$pdsw_put( $pdsw_stub_dir . '/wp-cache.php', "<?php\n/**\n * Plugin Name: WP Super Cache (Perdita test stand-in)\n */\n" );
	wp_clean_plugins_cache( false );
}
if ( $pdsw_stub_exists ) {
	echo "SKIP  deactivate and leftovers (a real wp-super-cache folder is installed)\n";
} else {
	activate_plugin( 'wp-super-cache/wp-cache.php' );
	$pdsw_det = Perdita_Switch::get( 'wp-super-cache' )->detect();
	$ok( $pdsw_det['installed'] && $pdsw_det['active'] && $pdsw_det['has_settings'], 'deactivate: the stand-in shows as installed, active and with settings' );
	$ok( true !== Perdita_Switch::deactivate_allowed( 'wp-super-cache' ), 'deactivate: not offered before an import or a skip' );
	$ok( 0 === count( Perdita_Switch_Leftovers::find( Perdita_Switch::get( 'wp-super-cache' ), array( 'WP SUPER CACHE' ), array( 'WPSuperCache' ) ) ), 'leftovers: nothing is reported while the plugin is active' );

	// Notices: one line while it's active with settings, gone once dismissed.
	$pdsw_admin = wp_insert_user(
		array(
			'user_login' => 'pdsw_admin_' . wp_generate_password( 6, false ),
			'user_email' => 'pdsw-admin-' . wp_generate_password( 6, false ) . '@example.com',
			'user_pass'  => wp_generate_password(),
			'role'       => 'administrator',
		)
	);
	if ( is_multisite() ) {
		grant_super_admin( $pdsw_admin ); // A network gives plugin and file work to super admins alone.
	}
	$pdsw_sub   = wp_insert_user(
		array(
			'user_login' => 'pdsw_sub_' . wp_generate_password( 6, false ),
			'user_email' => 'pdsw-sub-' . wp_generate_password( 6, false ) . '@example.com',
			'user_pass'  => wp_generate_password(),
			'role'       => 'subscriber',
		)
	);
	$pdsw_users = array( $pdsw_admin, $pdsw_sub );
	$ok( isset( Perdita_Switch::nudges( $pdsw_admin )['wp-super-cache'] ), 'notices: an active plugin with settings gets a notice' );
	Perdita_Switch::dismiss( $pdsw_admin, 'wp-super-cache' );
	$ok( ! isset( Perdita_Switch::nudges( $pdsw_admin )['wp-super-cache'] ) && isset( Perdita_Switch::nudges( $pdsw_sub )['wp-super-cache'] ), 'notices: dismissing hides it for that person only, for good' );

	// The handler: subscriber, bad nonce, then the real thing.
	$pdsw_admin_ui = new Perdita_Switch_Admin();
	$pdsw_die      = static function () {
		return static function ( $message, $title = '', $args = array() ) {
			throw new RuntimeException( 'die:' . ( is_array( $args ) && isset( $args['response'] ) ? $args['response'] : '' ) );
		};
	};
	$pdsw_redirect = static function ( $location ) {
		throw new RuntimeException( 'redirect:' . $location );
	};
	add_filter( 'wp_die_handler', $pdsw_die );
	add_filter( 'wp_redirect', $pdsw_redirect, 1 );
	$pdsw_call = static function ( array $req ) use ( $pdsw_admin_ui ) {
		$_POST    = $req;
		$_REQUEST = $req;
		try {
			$pdsw_admin_ui->handle();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'returned';
	};
	wp_set_current_user( $pdsw_sub );
	$pdsw_out = $pdsw_call( array( 'do' => 'skip', 'source' => 'wp-super-cache', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'skip', 'wp-super-cache' ) ) ) );
	$ok( 0 === strpos( $pdsw_out, 'die:403' ) && ! Perdita_Switch::state( 'wp-super-cache' )['skipped'], 'handler: a subscriber is refused, even with a nonce of their own' );
	wp_set_current_user( $pdsw_admin );
	$pdsw_out = $pdsw_call( array( 'do' => 'skip', 'source' => 'wp-super-cache', '_wpnonce' => 'bad' ) );
	$ok( 0 === strpos( $pdsw_out, 'die:' ) && ! Perdita_Switch::state( 'wp-super-cache' )['skipped'], 'handler: a bad nonce is refused' );
	$pdsw_out = $pdsw_call( array( 'do' => 'skip', 'source' => 'wp-super-cache', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'import', 'wp-super-cache' ) ) ) );
	$ok( 0 === strpos( $pdsw_out, 'die:' ), 'handler: a nonce for another action is refused' );

	// One notice for every plugin waiting, and one Dismiss for all of them.
	set_current_screen( 'plugins' );
	delete_user_meta( $pdsw_admin, Perdita_Switch::DISMISSED );
	ob_start();
	$pdsw_admin_ui->notices();
	$pdsw_note = (string) ob_get_clean();
	$ok( 1 === substr_count( $pdsw_note, 'class="notice' ) && false !== strpos( $pdsw_note, 'WP Super Cache' ) && false === strpos( $pdsw_note, 'Perdita Perdita' ), 'notices: one notice names every plugin waiting' );
	$pdsw_out = $pdsw_call( array( 'do' => 'dismiss', 'source' => 'all', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'dismiss', 'all' ) ) ) );
	$ok( 0 === strpos( $pdsw_out, 'redirect:' ) && ! Perdita_Switch::nudges( $pdsw_admin ), 'notices: its Dismiss hides all of them for that person' );
	$pdsw_out = $pdsw_call( array( 'do' => 'dismiss', 'source' => 'all', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'dismiss', 'wp-super-cache' ) ) ) );
	$ok( 0 === strpos( $pdsw_out, 'die:' ), 'notices: dismissing all needs its own nonce' );
	set_current_screen( 'front' );
	$pdsw_out = $pdsw_call( array( 'do' => 'skip', 'source' => 'wp-super-cache', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'skip', 'wp-super-cache' ) ) ) );
	$ok( 0 === strpos( $pdsw_out, 'redirect:' ) && Perdita_Switch::state( 'wp-super-cache' )['skipped'], 'handler: an admin with the right nonce skips the import' );
	$ok( true === Perdita_Switch::deactivate_allowed( 'wp-super-cache' ), 'deactivate: offered after the skip' );

	// An add-on that needs the plugin goes off with it, and comes back with it.
	$pdsw_addon_dir = WP_PLUGIN_DIR . '/pdsw-addon-stub';
	wp_mkdir_p( $pdsw_addon_dir );
	$pdsw_stub_dirs[] = $pdsw_addon_dir;
	$pdsw_put( $pdsw_addon_dir . '/pdsw-addon-stub.php', "<?php\n/**\n * Plugin Name: Pdsw Addon Stub\n */\n" );
	wp_clean_plugins_cache( false );
	$pdsw_addon_map = static function ( $list, $basename ) {
		return 'wp-super-cache/wp-cache.php' === $basename ? array( 'pdsw-addon-stub/pdsw-addon-stub.php' => 'Pdsw Addon Stub' ) : $list;
	};
	add_filter( 'perdita_switch_addons', $pdsw_addon_map, 10, 2 );
	activate_plugin( 'pdsw-addon-stub/pdsw-addon-stub.php' );
	ob_start();
	$pdsw_admin_ui->page();
	$pdsw_addon_html = (string) ob_get_clean();
	$ok( false !== strpos( html_entity_decode( $pdsw_addon_html, ENT_QUOTES ), 'You\'ll deactivate Pdsw Addon Stub too, an add-on for WP Super Cache.' ), 'screen: the Deactivate box names the add-on that goes off too' );
	$pdsw_out = $pdsw_call( array( 'do' => 'deactivate', 'source' => 'wp-super-cache', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'deactivate', 'wp-super-cache' ) ) ) );
	$ok( is_plugin_active( 'wp-super-cache/wp-cache.php' ) && false !== strpos( $pdsw_out, 'perdita_err' ), 'handler: deactivate without the confirmation box does nothing' );
	$pdsw_out = $pdsw_call( array( 'do' => 'deactivate', 'confirm' => '1', 'source' => 'wp-super-cache', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'deactivate', 'wp-super-cache' ) ) ) );
	$ok( ! is_plugin_active( 'wp-super-cache/wp-cache.php' ) && is_file( $pdsw_stub_dir . '/wp-cache.php' ) && is_file( $pdsw_wpsc_cfg ), 'handler: confirmed deactivate deactivates, and deletes nothing' );
	$ok( ! is_plugin_active( 'pdsw-addon-stub/pdsw-addon-stub.php' ) && isset( Perdita_Switch::state( 'wp-super-cache' )['addons']['pdsw-addon-stub/pdsw-addon-stub.php'] ), 'deactivate: the add-on goes off with the plugin, and the screen remembers it' );

	// WP Super Cache writes $cache_enabled = false on deactivation, so an
	// inactive copy that says "off" must not switch Perdita's cache off.
	$pdsw_cfg_now = (string) file_get_contents( $pdsw_wpsc_cfg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$pdsw_put( $pdsw_wpsc_cfg, preg_replace( '/^\$cache_enabled = [^;]*;/m', '$cache_enabled = false;', $pdsw_cfg_now ) );
	$pdsw_p = Perdita_Switch::get( 'wp-super-cache' )->plan();
	$ok( ! array_key_exists( 'enabled', $pdsw_p['patch'] ) && (bool) $pdsw_rows( $pdsw_p, 'Page cache', 'skip' ), 'wpsc: "off" on an inactive copy leaves Perdita\'s cache switch alone' );
	$pdsw_put( $pdsw_wpsc_cfg, $pdsw_cfg_now );

	// Rendering: the screen escapes what the other plugin stored.
	ob_start();
	$pdsw_admin_ui->page();
	$pdsw_html = (string) ob_get_clean();
	$ok( false !== strpos( $pdsw_html, 'id="pds-wp-super-cache"' ) && false !== strpos( $pdsw_html, 'Reactivate WP Super Cache' ), 'screen: the card renders and offers Reactivate' );
	$ok( false === strpos( $pdsw_html, 'id="_wpnonce"' ) && false === strpos( $pdsw_html, 'id="submit"' ), 'screen: no repeated id attributes across its many forms' );
	$ok( false === strpos( $pdsw_html, 'page optimization, ' ) && false === strpos( $pdsw_html, 'Each post&#039;s own SEO fields,' ) && false === strpos( $pdsw_html, 'Contact Form 7, uploads' ), 'screen: the lists of other plugins give plugin names, never card labels with commas of their own' );
	$ok( 1 >= substr_count( $pdsw_html, 'W3 Total Cache, ' ), 'screen: a plugin is named once across both lists' );
	$ok( false === strpos( $pdsw_html, '<img src=x' ) && false === strpos( $pdsw_html, 'onerror=alert(1)>' ), 'screen: a hostile value from the other plugin is never printed as markup' );

	// Leftovers after deactivation: steps for the owner, and no writes.
	$pdsw_put( Perdita_Switch_Leftovers::dropin_path(), "<?php\n# WP SUPER CACHE 1.2\nreturn;\n" );
	$pdsw_ht = Perdita_Switch_Leftovers::htaccess_path();
	$pdsw_put( $pdsw_ht, "# BEGIN WPSuperCache\nRewriteEngine On\n# END WPSuperCache\n# BEGIN WordPress\nkeep me\n# END WordPress\n" );
	$pdsw_hashes = static function () use ( $pdsw_live_cfg, $pdsw_ht ) {
		return array( md5_file( $pdsw_live_cfg ), md5_file( $pdsw_ht ), md5_file( Perdita_Switch_Leftovers::dropin_path() ) );
	};
	$pdsw_before = $pdsw_hashes();
	$pdsw_left   = Perdita_Switch::get( 'wp-super-cache' )->leftovers();
	$pdsw_items  = array_column( $pdsw_left, null, 'id' );
	$ok( isset( $pdsw_items['dropin'], $pdsw_items['htaccess:WPSuperCache'] ) && 2 === count( $pdsw_left ), 'leftovers: its advanced-cache.php and .htaccess block show once it\'s inactive' );
	$pdsw_drop = isset( $pdsw_items['dropin'] ) ? $pdsw_items['dropin'] : array( 'label' => '', 'detail' => '' );
	$pdsw_blk  = isset( $pdsw_items['htaccess:WPSuperCache'] ) ? $pdsw_items['htaccess:WPSuperCache'] : array( 'line' => '', 'detail' => '' );
	$ok( 'wp-content/advanced-cache.php' === $pdsw_drop['label'] && false !== strpos( $pdsw_drop['detail'], 'delete the file yourself' ), 'leftovers: the drop-in item names the file, relative to the site, and says the owner deletes it' );
	$ok( "# BEGIN WPSuperCache\n# END WPSuperCache" === $pdsw_blk['line'] && false !== strpos( $pdsw_blk['detail'], 'old cached files' ), 'leftovers: the .htaccess item gives the exact BEGIN and END lines to look for' );
	ob_start();
	$pdsw_admin_ui->page();
	$pdsw_html = (string) ob_get_clean();
	$ok( false !== strpos( $pdsw_html, 'Left behind' ) && false !== strpos( $pdsw_html, '<pre class="pds-lines"># BEGIN WPSuperCache' ) && false === strpos( $pdsw_html, 'value="leftover"' ) && false === strpos( $pdsw_html, 'pds-backups' ), 'screen: leftovers show as steps, with no button and no backup list' );
	$pdsw_out = $pdsw_call( array( 'do' => 'leftover', 'item' => 'dropin', 'confirm' => '1', 'source' => 'wp-super-cache', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'leftover', 'wp-super-cache' ) ) ) );
	$ok( false !== strpos( $pdsw_out, 'perdita_err' ) && $pdsw_hashes() === $pdsw_before, 'handler: no leftover action is left, and wp-config.php, .htaccess, and advanced-cache.php stay as they were' );
	// A plugin that empties its block on deactivation leaves the markers.
	$pdsw_put( $pdsw_ht, "# BEGIN WPSuperCache\n# The directives here are written by WP Super Cache.\n\n# END WPSuperCache\n# BEGIN WordPress\nkeep me\n# END WordPress\n" );
	$pdsw_det = wp_list_pluck( Perdita_Switch::get( 'wp-super-cache' )->leftovers(), 'detail', 'id' );
	$ok( isset( $pdsw_det['htaccess:WPSuperCache'] ) && false !== strpos( $pdsw_det['htaccess:WPSuperCache'], 'empty block' ) && false === strpos( $pdsw_det['htaccess:WPSuperCache'], 'old cached files' ), 'leftovers: an empty block says it has no rules, not that visitors get old cached files' );
	$pdsw_put( $pdsw_ht, "# BEGIN WPSuperCacheX\nA\n# END WPSuperCacheX\n" );
	$ok( ! in_array( 'htaccess:WPSuperCache', wp_list_pluck( Perdita_Switch::get( 'wp-super-cache' )->leftovers(), 'id' ), true ), 'leftovers: a marker that only starts with the name isn\'t the block' );

	// The screen fires the three hooks in place.
	$pdsw_hooks = array();
	$pdsw_h_before = static function ( $sources ) use ( &$pdsw_hooks ) {
		$pdsw_hooks[] = array( 'before', is_array( $sources ) && isset( $sources['wp-super-cache'] ) );
		echo '<div id="pdsw-hook-before"></div>';
	};
	$pdsw_h_card = static function ( $source, $state ) use ( &$pdsw_hooks ) {
		$pdsw_hooks[] = array( 'card', $source instanceof Perdita_Switch_Source ? $source->id() : '', is_array( $state ) && array_key_exists( 'imported', $state ) );
		echo '<div class="pdsw-hook-card" data-id="' . esc_attr( $source->id() ) . '"></div>';
	};
	$pdsw_h_after = static function ( $sources ) use ( &$pdsw_hooks ) {
		$pdsw_hooks[] = array( 'after', is_array( $sources ) );
		echo '<div id="pdsw-hook-after"></div>';
	};
	add_action( 'perdita_switch_screen_before', $pdsw_h_before );
	add_action( 'perdita_switch_card_after', $pdsw_h_card, 10, 2 );
	add_action( 'perdita_switch_screen_after', $pdsw_h_after );
	ob_start();
	$pdsw_admin_ui->page();
	$pdsw_html = (string) ob_get_clean();
	remove_action( 'perdita_switch_screen_before', $pdsw_h_before );
	remove_action( 'perdita_switch_card_after', $pdsw_h_card, 10 );
	remove_action( 'perdita_switch_screen_after', $pdsw_h_after );
	$pdsw_card_at = strpos( $pdsw_html, 'id="pds-wp-super-cache"' );
	$pdsw_hook_at = strpos( $pdsw_html, '<div class="pdsw-hook-card" data-id="wp-super-cache">' );
	$pdsw_next_at = false !== $pdsw_card_at ? strpos( $pdsw_html, '<div class="pds-card" id="pds-', $pdsw_card_at + 1 ) : false;
	$pdsw_card_ok = false !== $pdsw_card_at && false !== $pdsw_hook_at && $pdsw_hook_at > $pdsw_card_at && ( false === $pdsw_next_at || $pdsw_hook_at < $pdsw_next_at );
	$ok( $pdsw_card_ok && $pdsw_hook_at > strpos( $pdsw_html, 'Reactivate WP Super Cache', (int) $pdsw_card_at ) && '</div>' === substr( $pdsw_html, $pdsw_hook_at + strlen( '<div class="pdsw-hook-card" data-id="wp-super-cache"></div>' ), 6 ), 'hooks: perdita_switch_card_after fires after the card\'s own controls and inside its wrapper' );
	$pdsw_cards = array_values( array_filter( $pdsw_hooks, static function ( $h ) { return 'card' === $h[0]; } ) );
	$ok( $pdsw_cards && ! array_filter( $pdsw_cards, static function ( $h ) { return '' === $h[1] || ! $h[2]; } ) && substr_count( $pdsw_html, '<div class="pds-card" id="pds-' ) - substr_count( $pdsw_html, 'id="pds-job"' ) === count( $pdsw_cards ), 'hooks: perdita_switch_card_after passes ( Perdita_Switch_Source, state array ) once per card' );
	$pdsw_b_at = strpos( $pdsw_html, '<div id="pdsw-hook-before">' );
	$pdsw_a_at = strpos( $pdsw_html, '<div id="pdsw-hook-after">' );
	$ok( false !== $pdsw_b_at && $pdsw_b_at > strpos( $pdsw_html, 'class="pds-intro"' ) && $pdsw_b_at < strpos( $pdsw_html, '<div class="pds-card"' ) && array( 'before', true ) === $pdsw_hooks[0], 'hooks: perdita_switch_screen_before fires after the introduction and before the first card, with the sources' );
	$ok( false !== $pdsw_a_at && $pdsw_a_at > $pdsw_hook_at && '</div>' === substr( rtrim( $pdsw_html ), -6 ) && array( 'after', true ) === end( $pdsw_hooks ), 'hooks: perdita_switch_screen_after fires after the cards, inside the screen' );

	// Reactivate.
	$pdsw_put( Perdita_Switch_Leftovers::dropin_path(), "<?php\n# WP SUPER CACHE 1.2\nreturn;\n" );
	$pdsw_md5 = md5_file( Perdita_Switch_Leftovers::dropin_path() );
	$pdsw_out = $pdsw_call( array( 'do' => 'reactivate', 'source' => 'wp-super-cache', '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( 'reactivate', 'wp-super-cache' ) ) ) );
	$ok( is_plugin_active( 'wp-super-cache/wp-cache.php' ) && Perdita_Switch::state( 'wp-super-cache' )['reactivated'], 'handler: Reactivate turns it back on' );
	$ok( is_plugin_active( 'pdsw-addon-stub/pdsw-addon-stub.php' ) && false !== strpos( rawurldecode( str_replace( '+', ' ', $pdsw_out ) ), 'Reactivated WP Super Cache and Pdsw Addon Stub.' ), 'reactivate: the add-on comes back on with the plugin, and the message names both' );
	$ok( md5_file( Perdita_Switch_Leftovers::dropin_path() ) === $pdsw_md5, 'reactivate: advanced-cache.php stays as it was' );
	$ok( false !== strpos( rawurldecode( str_replace( '+', ' ', $pdsw_out ) ), 'turned off its own cache when you deactivated' ), 'reactivate: the message says to switch WP Super Cache\'s cache back on' );
	$ok( array() === Perdita_Switch::get( 'wp-super-cache' )->leftovers(), 'leftovers: nothing is listed while the plugin is active again' );

	remove_filter( 'wp_die_handler', $pdsw_die );
	remove_filter( 'wp_redirect', $pdsw_redirect, 1 );
	$_POST    = array();
	$_REQUEST = array();
	$ok( array() === Perdita_Switch::state( 'wp-super-cache' )['addons'], 'reactivate: the screen forgets the add-on list' );
	deactivate_plugins( array( 'pdsw-addon-stub/pdsw-addon-stub.php', 'wp-super-cache/wp-cache.php' ), true );
	remove_filter( 'perdita_switch_addons', $pdsw_addon_map, 10 );
}

/* ---------- restore ---------- */

$pdsw_cleanup();
$pdsw_same = true;
foreach ( $pdsw_saved as $pdsw_n => $pdsw_was ) {
	if ( get_option( $pdsw_n, $pdsw_missing ) !== $pdsw_was ) {
		$pdsw_same = false;
		echo "      changed: $pdsw_n\n";
	}
}
foreach ( $pdsw_file_was as $pdsw_path => $pdsw_body ) {
	if ( ( is_file( $pdsw_path ) ? (string) file_get_contents( $pdsw_path ) : null ) !== $pdsw_body ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$pdsw_same = false;
		echo "      changed: $pdsw_path\n";
	}
}
$ok( $pdsw_same && ( $pdsw_stub_exists || ! is_dir( WP_PLUGIN_DIR . '/wp-super-cache' ) ), 'switch: every option, file and plugin is back the way it was' );
$pdsw_live_same = true;
foreach ( $pdsw_live_was as $pdsw_path => $pdsw_md5 ) {
	if ( ( is_file( $pdsw_path ) ? md5_file( $pdsw_path ) : null ) !== $pdsw_md5 ) {
		$pdsw_live_same = false;
	}
}
$ok( $pdsw_live_same, 'switch: the whole flow leaves wp-config.php, .htaccess, and advanced-cache.php as they were' );
remove_filter( 'perdita_switch_htaccess_path', $pdsw_ht_filter );

// The Switch code has no way to write a file or to touch wp-config.php.
$pdsw_writes = array();
$pdsw_scan   = array_merge( (array) glob( PERDITA_CORE_DIR . 'inc/switch/*.php' ), (array) glob( PERDITA_CORE_DIR . 'inc/switch/sources/*.php' ) );
foreach ( $pdsw_scan as $pdsw_src ) {
	$pdsw_code = '';
	foreach ( token_get_all( (string) file_get_contents( $pdsw_src ) ) as $pdsw_tok ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $pdsw_tok ) ) {
			$pdsw_code .= $pdsw_tok;
		} elseif ( ! in_array( $pdsw_tok[0], array( T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true ) ) {
			$pdsw_code .= $pdsw_tok[1];
		}
	}
	if ( preg_match( '/\b(file_put_contents|fwrite|fopen|copy|rename|unlink|rmdir|mkdir|wp_mkdir_p|chmod|touch|symlink|wp_delete_file|insert_with_markers|save_mod_rewrite_rules|WP_Filesystem)\s*\(/', $pdsw_code ) || preg_match( '/WP_CACHE\b|wp_config|sync_dropin|cache_dropin|DROPIN_MARKER/', $pdsw_code ) ) {
		$pdsw_writes[] = basename( $pdsw_src );
	}
}
$ok( $pdsw_scan && ! $pdsw_writes && ! is_file( PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-backups.php' ), 'switch: no file in inc/switch writes, renames, or deletes a file (' . implode( ', ', $pdsw_writes ) . ')' );

// Singular and plural forms use each placeholder the same number of times, so a translator never loses a name.
$pdsw_plural_ok = true;
foreach ( glob( PERDITA_CORE_DIR . 'inc/switch/*.php' ) as $pdsw_src ) {
	preg_match_all( "/_n\(\s*'((?:[^'\\\\]|\\\\.)*)',\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents( $pdsw_src ), $pdsw_pairs, PREG_SET_ORDER ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	foreach ( $pdsw_pairs as $pdsw_pair ) {
		preg_match_all( '/%\d+\$[sd]/', $pdsw_pair[1], $pdsw_one );
		preg_match_all( '/%\d+\$[sd]/', $pdsw_pair[2], $pdsw_many );
		$pdsw_one  = $pdsw_one[0];
		$pdsw_many = $pdsw_many[0];
		sort( $pdsw_one );
		sort( $pdsw_many );
		if ( $pdsw_one !== $pdsw_many ) {
			$pdsw_plural_ok = false;
			echo '      mismatched: ' . basename( $pdsw_src ) . ': ' . $pdsw_pair[2] . "\n";
		}
	}
}
$ok( $pdsw_plural_ok, 'i18n: every _n() pair in the switch code uses the same placeholders in both forms' );
