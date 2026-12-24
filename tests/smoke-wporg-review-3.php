<?php
/**
 * Checks for the third wordpress.org review round (2026-12-20).
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope, so $ok() and the counters are the ones
 * defined there. Everything it writes goes into a temp folder, and every
 * option goes back at the end.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- test fixtures.

$__r3_tmp = trailingslashit( wp_normalize_path( realpath( get_temp_dir() ) ) ) . 'pr3-' . wp_generate_password( 8, false ) . '/';
wp_mkdir_p( $__r3_tmp );
$__r3_rm = static function ( $dir ) use ( &$__r3_rm ) {
	foreach ( array_diff( (array) scandir( $dir ), array( '.', '..' ) ) as $f ) {
		is_dir( "$dir/$f" ) && ! is_link( "$dir/$f" ) ? $__r3_rm( "$dir/$f" ) : unlink( "$dir/$f" );
	}
	rmdir( $dir );
};
$__r3_opts = array( 'perdita_security_settings', 'perdita_analytics_settings', Perdita_Firewall_Config::KEY_OPTION, Perdita_Firewall_Config::STATE_OPTION, Perdita_Firewall_Config::STORE_OPTION, Perdita_Firewall_Config::UPGRADE_LOCK );
$__r3_was  = array();
foreach ( $__r3_opts as $__r3_o ) {
	$__r3_was[ $__r3_o ] = get_option( $__r3_o, '__absent__' );
}
$__r3_get_was  = $_GET;
$__r3_user_was = get_current_user_id();
$__r3_admins   = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$__r3_php      = 'cli' === PHP_SAPI && is_executable( PHP_BINARY ) ? PHP_BINARY : '';
$__r3_python   = trim( (string) shell_exec( 'command -v python3' ) );
$__r3_node     = trim( (string) shell_exec( 'command -v node' ) );

/* ------------------------------------------------------------------ */
/* 1. The directory build: one behavior, no build check, no leftovers   */
/* ------------------------------------------------------------------ */

if ( '' !== $__r3_php && '' !== $__r3_python ) {
	$__r3_tree = $__r3_tmp . 'tree/';
	wp_mkdir_p( $__r3_tree );
	exec( 'cp -R ' . escapeshellarg( PERDITA_CORE_DIR . 'inc' ) . ' ' . escapeshellarg( PERDITA_CORE_DIR . 'assets' ) . ' ' . escapeshellarg( PERDITA_CORE_DIR . 'perdita-core.php' ) . ' ' . escapeshellarg( PERDITA_CORE_DIR . 'uninstall.php' ) . ' ' . escapeshellarg( $__r3_tree ) );
	unlink( $__r3_tree . 'inc/class-perdita-core-updater.php' );
	exec( escapeshellarg( $__r3_python ) . ' ' . escapeshellarg( PERDITA_CORE_DIR . 'bin/wporg-strip.py' ) . ' strip ' . escapeshellarg( $__r3_tree ) . ' 2>&1', $__r3_out, $__r3_code );
	$ok( 0 === $__r3_code, 'review 3: the strip step runs on a copy of the source' );
	$__r3_hits  = array();
	$__r3_rules = array(
		'a build check'                                 => '/directory_build|self_hosted/',
		'a mention of another build'                    => '/self-hosted (?:build|copy|source)|directory build/i',
		'an opt-out model'                              => '/opt_out|opt-out|MODEL_OPT_OUT/i',
		'a license check'                               => '/Perdita_Pro_License|license key|is_licensed/i',
		'an authentication constant or salt'            => '/\bwp_salt\s*\(|\bwp_hash\s*\(|\b(?:SECURE_AUTH|LOGGED_IN|NONCE|AUTH)_(?:KEY|SALT)\b|\b(?:LOGGED_IN|AUTH|SECURE_AUTH)_COOKIE\b|\bCOOKIEHASH\b/',
		'a session token'                               => '/wp_get_session_token|WP_Session_Tokens|session_tokens|wp_parse_auth_cookie|set_logged_in_cookie/',
		'a PHP guard line in a data file'               => '/<\?php exit/',
	);
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $__r3_tree, FilesystemIterator::SKIP_DOTS ) ) as $__r3_f ) {
		if ( ! preg_match( '/\.(?:php|js)$/', $__r3_f->getFilename() ) ) {
			continue;
		}
		$__r3_rel = substr( $__r3_f->getPathname(), strlen( $__r3_tree ) );
		$__r3_src = (string) file_get_contents( $__r3_f->getPathname() );
		foreach ( $__r3_rules as $__r3_what => $__r3_re ) {
			// Secret encryption at rest derives its key through wp_salt(),
			// WordPress's own function. The one use left.
			if ( 'inc/class-perdita-crypto.php' === $__r3_rel && 'an authentication constant or salt' === $__r3_what ) {
				$__r3_src_c = str_replace( "hash( 'sha256', 'perdita-crypto|' . wp_salt( 'secure_auth' ), true )", '', $__r3_src );
				$__r3_src_c = (string) preg_replace( '#^\s*(?:\*|//).*$#m', '', $__r3_src_c );
				if ( preg_match( $__r3_re, $__r3_src_c ) ) {
					$__r3_hits[ $__r3_what ][] = $__r3_rel;
				}
				continue;
			}
			if ( preg_match( $__r3_re, $__r3_src, $__r3_m ) ) {
				$__r3_hits[ $__r3_what ][] = $__r3_rel . ' (' . $__r3_m[0] . ')';
			}
		}
	}
	foreach ( array_keys( $__r3_rules ) as $__r3_what ) {
		$ok( empty( $__r3_hits[ $__r3_what ] ), 'review 3: the directory build has no trace of ' . $__r3_what . ( empty( $__r3_hits[ $__r3_what ] ) ? '' : ': ' . implode( ', ', $__r3_hits[ $__r3_what ] ) ) );
	}

	// The consent script a directory site prints, run for a visitor who
	// never chose, on a site that stored the old model.
	if ( '' !== $__r3_node ) {
		$__r3_js = "const fs=require('fs');const added=[];const w={perditaAnalytics:{id:'G-X1',model:'opt_out',adSignals:true,respectDnt:true},location:{protocol:'https:'},navigator:{}};"
			. "const d={cookie:process.argv[3]||'',documentElement:{setAttribute(){}} ,head:{appendChild(t){added.push(t.src);}},createElement(){return {};}};"
			. "new Function('window','document',fs.readFileSync(process.argv[2],'utf8'))(w,d);"
			. "console.log(JSON.stringify({added,state:Array.from(w.dataLayer[0])[2].analytics_storage,cmds:w.dataLayer.map(a=>a[0])}));";
		file_put_contents( $__r3_tmp . 'run.js', $__r3_js );
		$__r3_page = static function ( $file, $cookie ) use ( $__r3_node, $__r3_tmp ) {
			return json_decode( (string) shell_exec( escapeshellarg( $__r3_node ) . ' ' . escapeshellarg( $__r3_tmp . 'run.js' ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $cookie ) . ' 2>&1' ), true );
		};
		$__r3_file = $__r3_tree . 'inc/modules/analytics/assets/consent-bootstrap.js';
		$__r3_v    = $__r3_page( $__r3_file, '' );
		$ok( is_array( $__r3_v ) && array() === $__r3_v['added'] && 'denied' === $__r3_v['state'] && ! in_array( 'config', $__r3_v['cmds'], true ), 'review 3: in the directory build, a visitor who hasn\'t chosen loads nothing from Google, whatever model the page names' );
		$__r3_v = $__r3_page( $__r3_file, 'perdita_consent=granted' );
		$ok( is_array( $__r3_v ) && 1 === count( $__r3_v['added'] ) && 'granted' === $__r3_v['state'], 'review 3: in the directory build, a stored Accept loads the tag' );
	}
} else {
	echo "SKIP  review 3: directory tree checks (no CLI PHP or python3)\n";
}

/* The CDN rewrite: the directory list is the whole feature, and a filter can add to it. */
Perdita_Caching::load( 'cdn' );
Perdita_Core::force_directory_build( true );
$__r3_exts = Perdita_Caching_CDN::extensions();
$__r3_add  = static function ( $list ) {
	$list[] = 'svg';
	return $list;
};
add_filter( 'perdita_cache_cdn_extensions', $__r3_add );
$__r3_more = Perdita_Caching_CDN::extensions();
remove_filter( 'perdita_cache_cdn_extensions', $__r3_add );
Perdita_Core::force_directory_build( null );
$ok( ! array_intersect( $__r3_exts, array( 'css', 'js', 'mjs', 'svg' ) ) && in_array( 'woff2', $__r3_exts, true ) && in_array( 'svg', $__r3_more, true ), 'review 3: the directory build\'s CDN rewrite covers media, and nothing takes an extension back out' );

/* ------------------------------------------------------------------ */
/* 2. Consent: a site that stored opt-out moves to opt-in               */
/* ------------------------------------------------------------------ */

require_once PERDITA_CORE_DIR . 'inc/modules/analytics/class-perdita-analytics.php';
require_once PERDITA_CORE_DIR . 'inc/modules/analytics/class-perdita-analytics-admin.php';
update_option(
	'perdita_analytics_settings',
	array(
		'measurement_id' => 'G-R3TEST',
		'consent_model'  => 'opt_out',
		'show_banner'    => true,
		'banner_message' => Perdita_Analytics::default_message( 'opt_out' ),
		'decline_label'  => Perdita_Analytics::default_decline_label( 'opt_out' ),
	)
);
$__r3_an   = ( new ReflectionClass( 'Perdita_Analytics' ) )->newInstanceWithoutConstructor();
$__r3_self = $__r3_an->client_config();
Perdita_Core::force_directory_build( true );
$__r3_dir = $__r3_an->client_config();
$__r3_set = $__r3_an->get_settings();
$ok( 'opt_out' === $__r3_self['model'] && 'opt_in' === $__r3_dir['model'] && 'opt_in' === $__r3_set['consent_model'], 'review 3: a site that stored opt-out reads as opt-in in the directory build, with no save needed' );
$ok( Perdita_Analytics::default_message( 'opt_in' ) === $__r3_set['banner_message'] && 'Decline' === $__r3_set['decline_label'], 'review 3: its unedited opt-out wording becomes the opt-in wording' );
$ok( 'opt_in' === Perdita_Analytics::sanitize( array( 'consent_model' => 'opt_out' ) )['consent_model'], 'review 3: a posted opt_out saves as opt_in in the directory build' );
$ok( 'opt_in' === Perdita_Analytics::scm_adoption( array() )['consent_model'] && empty( Perdita_Analytics::scm_adoption( array() )['ad_signals'] ), 'review 3: taking over from Simple Consent Manager starts at opt-in with ad signals off' );
wp_set_current_user( (int) reset( $__r3_admins ) );
$__r3_screen = ( new ReflectionClass( 'Perdita_Analytics_Admin' ) )->newInstanceWithoutConstructor();
$__r3_prop   = new ReflectionProperty( 'Perdita_Analytics_Admin', 'main' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r3_prop->setAccessible( true );
}
$__r3_prop->setValue( $__r3_screen, $__r3_an );
ob_start();
$__r3_screen->render();
$__r3_html = (string) ob_get_clean();
$ok( false === strpos( $__r3_html, 'opt_out' ) && false === strpos( $__r3_html, 'consent_model' ) && false !== strpos( $__r3_html, 'Perdita now asks first' ), 'review 3: the directory build\'s Analytics screen offers no opt-out, and tells a moved site what changed' );
Perdita_Core::force_directory_build( null );

/* ------------------------------------------------------------------ */
/* 3 and 7. Request input: what the rules, extensions, and log get      */
/* ------------------------------------------------------------------ */

Perdita_Firewall_Config::load_engine();
$__r3_server = Perdita_Firewall::server_values(
	array(
		'REQUEST_URI'        => "/a%00b\x00",
		'HTTP_COOKIE'        => 'wordpress_logged_in_x=secret',
		'HTTP_AUTHORIZATION' => 'Basic c2VjcmV0',
		'PHP_AUTH_USER'      => 'secret',
		'PHP_AUTH_PW'        => 'secret',
		'DB_PASSWORD'        => 'secret',
		'HTTP_X_TEST'        => 'yes',
		'argv'               => array( 'secret' ),
	)
);
$ok( false === strpos( (string) wp_json_encode( $__r3_server, JSON_PARTIAL_OUTPUT_ON_ERROR ), 'secret' ) && "/a%00b\x00" === $__r3_server['REQUEST_URI'] && 'yes' === $__r3_server['HTTP_X_TEST'] && Perdita_Firewall::has_auth_header( $__r3_server ), 'review 3: the engine sees no credential, no Cookie header, and no stray server value, and the rules still get the URI byte for byte' );
$ok( array( 'shop' => '1' ) === Perdita_Firewall::cookie_values( array( 'wordpress_logged_in_x' => 'a', 'wordpress_sec_x' => 'b', 'wordpress_x' => 'c', 'wp-postpass_x' => 'd', 'shop' => '1' ) ), 'review 3: WordPress\'s sign-in and post password cookies never enter the engine' );
$ok( array( 'a' => '1', 'b' => array( 'c' => "x\x00" ) ) === Perdita_Firewall::text_values( array( 'a' => 1, 'b' => array( 'c' => "x\x00" ) ) ), 'review 3: request values reach the rules as text with the bytes unchanged' );

file_put_contents( $__r3_tmp . 'ext.php', '<?php class Pr3_Ext { public static $seen; public static function evaluate( array $config, array $request, array &$verdict ) { self::$seen = $request; return null; } }' );
$__r3_cfg = Perdita_Firewall_Config::build( array_merge( Perdita_Firewall_Config::defaults(), array( 'firewall' => true, 'firewall_mode' => 'block' ) ), true );
$__r3_cfg['fw_dir']     = $__r3_tmp;
$__r3_cfg['extensions'] = array( array( 'file' => $__r3_tmp . 'ext.php', 'class' => 'Pr3_Ext' ) );
$__r3_v = Perdita_Firewall::run(
	$__r3_cfg,
	array( 'REQUEST_URI' => "/x\x01y/?q=1", 'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => "Moz\x07illa", 'HTTP_COOKIE' => 'wordpress_logged_in_x=s3cret', 'HTTP_AUTHORIZATION' => 'Basic s3cret' ),
	array( "na\x00me" => "va\x00lue" ),
	array( 'html' => "<script>alert(1)</script>\xff", 'deep' => array( 'x' => array( "k\x02" => "v\x02\n" ) ) ),
	array( 'wordpress_logged_in_x' => 's3cret', 'wp-postpass_x' => 's3cret', Perdita_Firewall::TRUST_COOKIE => str_repeat( 'a', 64 ), 'cart' => "1\x00" ),
	array()
);
$__r3_seen = Pr3_Ext::$seen;
$__r3_json = wp_json_encode( $__r3_seen );
$ok( is_string( $__r3_json ) && ! preg_match( '/\\\\u00(?:0[0-8bcef]|1[0-9a-f]|7f)/i', $__r3_json ), 'review 3: an extension gets valid UTF-8 text with no control character, names included' );
$ok( array( 'name' => 'value' ) === $__r3_seen['get'] && '/xy/' === $__r3_seen['path'] && 'Mozilla' === $__r3_seen['server']['HTTP_USER_AGENT'] && array( 'k' => "v\n" ) === $__r3_seen['post']['deep']['x'], 'review 3: the sanitized copy keeps every value an evaluator matches on' );
$ok( 0 === strpos( $__r3_seen['post']['html'], '<script>alert(1)</script>' ), 'review 3: attack text still reaches an extension, so its rules still match' );
$ok( array( 'cart' => '1' ) === $__r3_seen['cookie'] && false === strpos( (string) $__r3_json, 's3cret' ) && '(withheld)' === $__r3_seen['server']['HTTP_AUTHORIZATION'], 'review 3: an extension gets no sign-in cookie, trust cookie, or credential' );
$ok( 'block' === $__r3_v['action'], 'review 3: the built-in rules still block the request after the extension passes' );
foreach ( array( "../../etc/passwd\x00.jpg", "a\x00b" ) as $__r3_p ) {
	$ok( 'traversal' === Perdita_Firewall::run( $__r3_cfg, array( 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '203.0.113.9' ), array( 'f' => $__r3_p ), array(), array(), array() )['category'], 'review 3: a null byte still counts as an attack for the built-in rules (' . addcslashes( $__r3_p, "\0..\37" ) . ')' );
}

/* End to end through boot() in a child process, where the superglobals are the input. */
if ( '' !== $__r3_php ) {
	$__r3_boot = static function ( array $setup, array $config ) use ( $__r3_php, $__r3_tmp ) {
		$config['log_dir'] = $__r3_tmp . 'bootlog/';
		file_put_contents( $__r3_tmp . 'boot.json', wp_json_encode( $config ) );
		$src = "<?php\n";
		foreach ( $setup as $name => $value ) {
			$src .= '$' . $name . ' = ' . var_export( $value, true ) . ";\n";
		}
		// boot() answers nothing under the CLI SAPI, so drive the same two steps.
		$src .= 'require ' . var_export( Perdita_Firewall_Config::engine_path(), true ) . ";\n"
			. '$c = Perdita_Firewall::read_config( ' . var_export( $__r3_tmp . 'boot.json', true ) . " );\n"
			. "\$m = new ReflectionMethod( 'Perdita_Firewall', 'read_request' );\nif ( PHP_VERSION_ID < 80100 ) { \$m->setAccessible( true ); }\n\$r = \$m->invoke( null );\n"
			. "\$m = new ReflectionMethod( 'Perdita_Firewall', 'has_cookies' );\nif ( PHP_VERSION_ID < 80100 ) { \$m->setAccessible( true ); }\n\$k = \$m->invoke( null );\n"
			. "\$v = Perdita_Firewall::run( \$c, \$r['server'], \$r['get'], \$r['post'], \$r['cookie'], \$r['files'] );\nPerdita_Firewall::log( \$c, \$v, \$r['server'] );\n"
			. "echo json_encode( array( 'v' => \$v, 'cookie' => array_keys( \$r['cookie'] ), 'defer' => Perdita_Firewall::should_defer( \$v, \$c, \$k, \$r['server'], 'plugin' ) ) );\n";
		file_put_contents( $__r3_tmp . 'boot.php', $src );
		return json_decode( (string) shell_exec( escapeshellarg( $__r3_php ) . ' -n ' . escapeshellarg( $__r3_tmp . 'boot.php' ) . ' 2>&1' ), true );
	};
	$__r3_c2 = $__r3_cfg;
	unset( $__r3_c2['extensions'] );
	$__r3_req = array(
		'_SERVER' => array( 'REQUEST_URI' => '/?id=1', 'REMOTE_ADDR' => '203.0.113.9', 'REQUEST_METHOD' => 'GET' ),
		'_GET'    => array( 'id' => "1' OR '1'='1" ),
		'_COOKIE' => array( 'wordpress_logged_in_abc' => 'admin|1|tok|mac' ),
	);
	$__r3_r = $__r3_boot( $__r3_req, $__r3_c2 );
	$ok( 'block' === ( $__r3_r['v']['action'] ?? '' ) && array() === $__r3_r['cookie'] && false === $__r3_r['v']['trusted'] && true === $__r3_r['defer'], 'third pass 1: an editor with no trust cookie waits for WordPress, and the sign-in cookie never enters the engine' );
	$__r3_r = $__r3_boot( array_merge( $__r3_req, array( '_COOKIE' => array() ) ), $__r3_c2 );
	$ok( 'block' === ( $__r3_r['v']['action'] ?? '' ) && false === $__r3_r['defer'], 'third pass 1: with no cookie at all, the block is immediate' );
	$__r3_req['_COOKIE'][ Perdita_Firewall::TRUST_COOKIE ] = str_repeat( 'b', 64 );
	$__r3_r = $__r3_boot( $__r3_req, $__r3_c2 );
	$ok( 'block' === ( $__r3_r['v']['action'] ?? '' ) && true === $__r3_r['defer'], 'review 3: a trust cookie the server no longer knows waits for WordPress to identify the visitor' );
	$__r3_c2['trust_dir'] = $__r3_tmp . 'trust/';
	wp_mkdir_p( $__r3_c2['trust_dir'] );
	file_put_contents( Perdita_Firewall::trust_file( $__r3_c2['trust_dir'], str_repeat( 'b', 64 ) ), wp_json_encode( array( 'user' => 1, 'expires' => time() + 100 ) ) );
	$__r3_r = $__r3_boot( $__r3_req, $__r3_c2 );
	$ok( 'allow' === ( $__r3_r['v']['action'] ?? '' ) && true === $__r3_r['v']['trusted'], 'review 3: before WordPress loads, the engine reads the token the server stored' );
	$__r3_log = Perdita_Firewall::log_files( $__r3_tmp . 'bootlog/' );
	$ok( 1 === count( $__r3_log ) && false === strpos( (string) file_get_contents( $__r3_log[0] ), 'admin|1|tok' ), 'review 3: one plain log file per day, with no cookie value in it' );
}

/* ------------------------------------------------------------------ */
/* 4 and 5. Moving a live site's firewall files                         */
/* ------------------------------------------------------------------ */

$__r3_base = $__r3_tmp . 'uploads/perdita-core/';
$__r3_old  = $__r3_tmp . 'content/perdita-firewall/';
$__r3_oldb = $__r3_tmp . 'content/perdita-firewall-bootstrap.php';
$__r3_ini  = $__r3_tmp . 'root/.user.ini';
$__r3_sapi = 'fpm-fcgi';
wp_mkdir_p( $__r3_old . 'log' );
wp_mkdir_p( $__r3_old . 'geo' );
wp_mkdir_p( $__r3_tmp . 'root' );
wp_mkdir_p( $__r3_tmp . 'mu' );
$__r3_filters = array(
	'perdita_firewall_base_dir'           => static function () use ( $__r3_base ) {
		return $__r3_base;
	},
	'perdita_firewall_old_dir'            => static function () use ( $__r3_old ) {
		return $__r3_old;
	},
	'perdita_firewall_old_bootstrap_path' => static function () use ( $__r3_oldb ) {
		return $__r3_oldb;
	},
	'perdita_firewall_mu_dir'             => static function () use ( $__r3_tmp ) {
		return $__r3_tmp . 'mu';
	},
	'perdita_firewall_user_ini_path'      => static function () use ( $__r3_ini ) {
		return $__r3_ini;
	},
	'perdita_firewall_htaccess_path'      => static function () use ( $__r3_tmp ) {
		return $__r3_tmp . 'root/.htaccess';
	},
	'perdita_firewall_sapi'               => static function () use ( &$__r3_sapi ) {
		return $__r3_sapi;
	},
	'option_perdita_core'                 => static function ( $value ) {
		$value                        = is_array( $value ) ? $value : array();
		$value['modules']['security'] = true;
		return $value;
	},
);
$__r3_store = static function () {
	delete_option( Perdita_Firewall_Config::STORE_OPTION );
	delete_option( Perdita_Firewall_Config::UPGRADE_LOCK );
	if ( is_multisite() ) {
		delete_network_option( get_main_network_id(), Perdita_Firewall_Config::STORE_OPTION );
	}
};
$__r3_nwas = is_multisite() ? get_network_option( get_main_network_id(), Perdita_Firewall_Config::STORE_OPTION, '__absent__' ) : '__absent__';
// The stored settings go in with no compile, the way an update finds them.
remove_action( 'update_option_perdita_security_settings', array( 'Perdita_Firewall_Config', 'on_update' ), 10 );
remove_action( 'add_option_perdita_security_settings', array( 'Perdita_Firewall_Config', 'on_add' ), 10 );
update_option( 'perdita_security_settings', array_merge( Perdita_Firewall_Config::defaults(), array( 'firewall' => true, 'firewall_mode' => 'block', 'firewall_load' => 'prepend' ) ) );
add_action( 'update_option_perdita_security_settings', array( 'Perdita_Firewall_Config', 'on_update' ), 10, 2 );
add_action( 'add_option_perdita_security_settings', array( 'Perdita_Firewall_Config', 'on_add' ), 10, 2 );
foreach ( $__r3_filters as $__r3_h => $__r3_cb ) {
	add_filter( $__r3_h, $__r3_cb );
}
$__r3_store();

// What 0.19.43 left on a site in prepend mode.
$__r3_oldcfg            = $__r3_cfg;
$__r3_oldcfg['key']     = str_repeat( 'd', 64 );
$__r3_oldcfg['log_dir'] = $__r3_old . 'log/';
unset( $__r3_oldcfg['extensions'], $__r3_oldcfg['trust_dir'] );
$__r3_today = gmdate( 'Y-m-d' );
$__r3_plant = static function () use ( $__r3_old, $__r3_oldb, $__r3_ini, $__r3_oldcfg, $__r3_today ) {
	file_put_contents( $__r3_old . 'config.php', "<?php\ndefined( 'ABSPATH' ) || defined( 'PERDITA_FIREWALL_EARLY' ) || exit;\nreturn " . var_export( $__r3_oldcfg, true ) . ";\n" );
	foreach ( array( '', 'log/' ) as $d ) {
		wp_mkdir_p( $__r3_old . $d );
		file_put_contents( $__r3_old . $d . 'index.php', "<?php\n" );
		file_put_contents( $__r3_old . $d . '.htaccess', "Require all denied\n" );
	}
	file_put_contents( $__r3_old . 'log/' . $__r3_today . '.log.php', "<?php exit; ?>\n" . '{"ref":"aaaaaaaaaaaa","rule":"sqli-001","time":1}' . "\n" . '{"ref":"bbbbbbbbbbbb","rule":"xss-001","time":2}' . "\n" );
	file_put_contents( $__r3_old . 'log/' . gmdate( 'Y-m-d', time() - 40 * DAY_IN_SECONDS ) . '.log.php', "<?php exit; ?>\n{\"ref\":\"cccccccccccc\"}\n" );
	file_put_contents( $__r3_old . 'blocked.php', "<?php\nreturn array();\n" );
	file_put_contents( $__r3_old . 'geo/db.mmdb', 'x' );
	file_put_contents( $__r3_oldb, "<?php\n// Perdita Firewall bootstrap.\n" );
	file_put_contents( $__r3_ini, "memory_limit = 256M\n; BEGIN Perdita Firewall\nauto_prepend_file = '" . $__r3_oldb . "'\n; END Perdita Firewall\n" );
};
$__r3_plant();
// One request between the update and the move: the new engine logs under the old config.
file_put_contents( $__r3_old . 'log/' . $__r3_today . '-' . str_repeat( 'e', 32 ) . '.log', '{"ref":"dddddddddddd","rule":"sqli-001","time":3}' . "\n" );
update_option( Perdita_Firewall_Config::KEY_OPTION, str_repeat( 'd', 64 ) );
$ok( $__r3_old . 'config.php' === Perdita_Firewall_Config::active_config() && ! empty( Perdita_Firewall::read_config( $__r3_old . 'config.php' )['enabled'] ), 'review 3 upgrade: until the move, the engine runs the config the old version wrote' );
Perdita_Firewall_Config::upgrade();
$__r3_state = get_option( Perdita_Firewall_Config::STATE_OPTION );
$__r3_text  = (string) file_get_contents( $__r3_ini );
$ok( 0 === strpos( Perdita_Firewall_Config::active_config(), $__r3_base . 'firewall/config-' ) && 'block' === Perdita_Firewall::read_config( Perdita_Firewall_Config::active_config() )['mode'], 'review 3 upgrade: one request later the config sits in uploads/perdita-core/firewall/ with the same settings' );
$ok( "memory_limit = 256M\n; BEGIN Perdita Firewall\nauto_prepend_file = '" . $__r3_base . "firewall-loader/bootstrap.php'\n; END Perdita Firewall\n" === $__r3_text && is_file( $__r3_base . 'firewall-loader/bootstrap.php' ), 'review 3 upgrade: the .user.ini block names the new bootstrap, which exists, and the host\'s own line stays' );
$ok( is_file( $__r3_oldb ) && $__r3_state['old_bootstrap_until'] >= time() + HOUR_IN_SECONDS, 'review 3 upgrade: the old bootstrap stays for an hour or more, since PHP may still prepend it from a cached .user.ini' );
$ok( ! is_file( $__r3_old . 'config.php' ) && ! is_dir( $__r3_old . 'log' ) && false === get_option( Perdita_Firewall_Config::KEY_OPTION, false ), 'review 3 upgrade: the old config, the old log folder, and the old cookie key are gone' );
$__r3_logs = Perdita_Firewall_Config::log_files();
$ok( 1 === count( $__r3_logs ) && 0 === strpos( basename( $__r3_logs[0] ), $__r3_today . '-' ) && 0 === strpos( (string) file_get_contents( $__r3_logs[0] ), '{"ref":"aaaaaaaaaaaa"' ), 'review 3 upgrade: the log moved over as plain text, without its PHP line, and a day past 14 days did not' );
$ok( array( 'dddddddddddd', 'bbbbbbbbbbbb', 'aaaaaaaaaaaa' ) === wp_list_pluck( Perdita_Firewall_Config::recent( 10 ), 'ref' ), 'review 3 upgrade: the Security screen still lists the old entries, newest first' );
$ok( is_file( $__r3_base . 'firewall/blocked.php' ) && is_file( $__r3_old . 'geo/db.mmdb' ), 'review 3 upgrade: a file an add-on kept there moves along, and an add-on\'s own subfolder stays where its settings point' );
$__r3_name = basename( Perdita_Firewall_Config::config_path() );
Perdita_Firewall_Config::compile();
$ok( basename( Perdita_Firewall_Config::config_path() ) === $__r3_name && 1 === count( glob( $__r3_base . 'firewall/config-*.json' ) ), 'review 3 upgrade: a later save keeps the config\'s name' );

// Back to 0.19.43 and forward again: the config that version wrote is the
// newer one, and it moves the same way.
$__r3_plant();
$ok( $__r3_old . 'config.php' === Perdita_Firewall_Config::active_config(), 'review 3 upgrade: after a rollback and an update, the engine runs the config the rollback wrote' );
Perdita_Firewall_Config::upgrade();
$ok( ! is_file( $__r3_old . 'config.php' ) && $__r3_name === basename( Perdita_Firewall_Config::active_config() ) && $__r3_text === file_get_contents( $__r3_ini ), 'review 3 upgrade: and that config moves over, with .user.ini back on the new bootstrap' );

// The old bootstrap goes only once nothing can still name it.
$__r3_removed = new ReflectionProperty( 'Perdita_Firewall_Loader', 'user_ini_removed' );
if ( PHP_VERSION_ID < 80100 ) {
	$__r3_removed->setAccessible( true );
}
$__r3_rwas = $__r3_removed->getValue();
$__r3_removed->setValue( null, 0 );
$__r3_wait = static function () {
	$s                        = get_option( Perdita_Firewall_Config::STATE_OPTION );
	$s['old_bootstrap_until'] = time() - 1;
	update_option( Perdita_Firewall_Config::STATE_OPTION, $s, false );
};
file_put_contents( $__r3_ini, str_replace( $__r3_base . 'firewall-loader/bootstrap.php', $__r3_oldb, $__r3_text ) );
$__r3_wait();
Perdita_Firewall_Loader::status();
$ok( is_file( $__r3_oldb ), 'review 3 upgrade: the old bootstrap stays while .user.ini still names it (a file WordPress couldn\'t write)' );
file_put_contents( $__r3_ini, $__r3_text );
$__r3_sapi = 'cli';
$__r3_wait();
Perdita_Firewall_Loader::status();
$ok( is_file( $__r3_oldb ), 'review 3 upgrade: WP-CLI never deletes it, since the command line can\'t see the web server\'s PHP settings' );
$__r3_sapi = 'fpm-fcgi';
$__r3_wait();
Perdita_Firewall_Loader::status();
$ok( ! is_file( $__r3_oldb ) && empty( get_option( Perdita_Firewall_Config::STATE_OPTION )['old_bootstrap_until'] ), 'review 3 upgrade: after the wait, with nothing naming it, the Security screen deletes the old bootstrap' );

// A folder WordPress can't use leaves the old firewall running.
$__r3_store();
$__r3_plant();
$__r3_stream = static function () {
	return 's3://bucket/uploads/perdita-core/';
};
remove_filter( 'perdita_firewall_base_dir', $__r3_filters['perdita_firewall_base_dir'] );
add_filter( 'perdita_firewall_base_dir', $__r3_stream );
$__r3_wrap = in_array( 's3', stream_get_wrappers(), true );
if ( ! $__r3_wrap ) {
	stream_wrapper_register( 's3', 'Pr3_Ext' );
}
Perdita_Firewall_Config::upgrade();
$ok( $__r3_old . 'config.php' === Perdita_Firewall_Config::active_config() && is_file( $__r3_oldb ) && false !== strpos( (string) file_get_contents( $__r3_ini ), $__r3_oldb ), 'review 3 upgrade: with uploads on object storage, the old files keep the firewall running' );
$__r3_lock = get_option( Perdita_Firewall_Config::UPGRADE_LOCK );
Perdita_Firewall_Config::upgrade();
$ok( (int) $__r3_lock > 0 && get_option( Perdita_Firewall_Config::UPGRADE_LOCK ) === $__r3_lock, 'review 3 upgrade: a move that failed waits an hour instead of running on every request' );
if ( ! $__r3_wrap ) {
	stream_wrapper_unregister( 's3' );
}
remove_filter( 'perdita_firewall_base_dir', $__r3_stream );
add_filter( 'perdita_firewall_base_dir', $__r3_filters['perdita_firewall_base_dir'] );

// A bootstrap WordPress can't write never ends up in auto_prepend_file.
$__r3_store();
$__r3_plant();
$__r3_noboot = static function () use ( $__r3_tmp ) {
	return $__r3_tmp . 'root/.user.ini/bootstrap.php';
};
add_filter( 'perdita_firewall_bootstrap_path', $__r3_noboot );
$__r3_before = (string) file_get_contents( $__r3_ini );
Perdita_Firewall_Config::compile();
$ok( $__r3_before === file_get_contents( $__r3_ini ) && is_file( $__r3_oldb ), 'review 3 upgrade: with no new bootstrap on disk, .user.ini keeps naming the old one, and the old one stays' );
remove_filter( 'perdita_firewall_bootstrap_path', $__r3_noboot );

// A trust folder WordPress can't write: the browser still gets the marker.
$__r3_store();
Perdita_Firewall_Config::compile();
$__r3_ck = $_COOKIE;
$__r3_tr = rtrim( Perdita_Firewall_Config::trust_dir(), '/' );
rename( $__r3_tr, $__r3_tr . '-away' );
$ok( '' === Perdita_Firewall_Config::issue_trust( (int) reset( $__r3_admins ) ) && Perdita_Firewall::is_token( $_COOKIE[ Perdita_Firewall::TRUST_COOKIE ] ), 'review 3: when the server can\'t store a token, the cookie only marks the visitor for WordPress to identify' );
rename( $__r3_tr . '-away', $__r3_tr );
$_COOKIE = $__r3_ck;

// A copy of the site never uses the original's folder.
$__r3_store();
Perdita_Firewall_Config::compile();
$__r3_st = Perdita_Firewall_Config::store();
$__r3_put = static function ( $value ) {
	is_multisite() ? update_network_option( get_main_network_id(), Perdita_Firewall_Config::STORE_OPTION, $value ) : update_option( Perdita_Firewall_Config::STORE_OPTION, $value );
};
$__r3_put( array_merge( $__r3_st, array( 'root' => '/some/other/site/wp-content' ) ) );
$ok( $__r3_st && array() === Perdita_Firewall_Config::store() && '' === Perdita_Firewall_Config::active_config(), 'review 3 upgrade: a site copied to another folder ignores the stored folder and compiles its own' );

/* ---------- the re-review of 0.19.44 ---------- */

// The command line leaves the move to a web request.
$__r3_store();
$__r3_plant();
$__r3_ini_old = (string) file_get_contents( $__r3_ini );
$__r3_sapi    = 'cli';
Perdita_Firewall_Config::upgrade();
$__r3_st = Perdita_Firewall_Config::compile();
$ok( 'next_request' === $__r3_st['result'] && $__r3_old . 'config.php' === Perdita_Firewall_Config::active_config() && array() === Perdita_Firewall_Config::store() && $__r3_ini_old === file_get_contents( $__r3_ini ) && is_file( $__r3_oldb ), 're-review 3: WP-CLI moves nothing, so a prepend site keeps the config, the bootstrap, and the .user.ini line that work' );
$__r3_sapi = 'fpm-fcgi';
Perdita_Firewall_Config::upgrade();
$ok( ! is_file( $__r3_old . 'config.php' ) && 'prepend_installed' === get_option( Perdita_Firewall_Config::STATE_OPTION )['result'] && $__r3_text === file_get_contents( $__r3_ini ), 're-review 3: the next web request moves it all' );
$__r3_sapi = 'cli';
Perdita_Firewall_Config::compile();
$ok( 'prepend_current' === get_option( Perdita_Firewall_Config::STATE_OPTION )['result'] && $__r3_text === file_get_contents( $__r3_ini ) && is_file( Perdita_Firewall_Config::config_path() ), 're-review 3: a later WP-CLI save keeps the prepend loader and says it\'s in place' );
$__r3_sapi = 'fpm-fcgi';

// Uploads on object storage: a local folder, never a frozen config.
remove_filter( 'perdita_firewall_base_dir', $__r3_filters['perdita_firewall_base_dir'] );
$__r3_wrap = in_array( 's3', stream_get_wrappers(), true );
if ( ! $__r3_wrap ) {
	stream_wrapper_register( 's3', 'Pr3_Ext' );
}
$__r3_store();
$__r3_s3 = static function ( $u ) {
	$u['basedir'] = 's3://bucket/uploads';
	return $u;
};
$ok( ! Perdita_Firewall_Config::uploads_are_remote(), 're-review 7: ordinary uploads count as local' );
add_filter( 'upload_dir', $__r3_s3 );
$ok( Perdita_Firewall_Config::uploads_are_remote() && wp_normalize_path( WP_CONTENT_DIR ) . '/uploads/perdita-core/' === wp_normalize_path( Perdita_Firewall_Config::base_dir() ), 're-review 7: with uploads on object storage, the firewall uses the local uploads folder' );
ob_start();
Perdita_Security_Firewall_Admin::render_section( Perdita_Firewall_Config::settings() );
$ok( false !== strpos( (string) ob_get_clean(), 'You keep your uploads on remote storage' ), 're-review 7: and the Security screen tells the owner where' );
remove_filter( 'upload_dir', $__r3_s3 );
if ( ! $__r3_wrap ) {
	stream_wrapper_unregister( 's3' );
}
add_filter( 'perdita_firewall_base_dir', $__r3_filters['perdita_firewall_base_dir'] );

// Must-use mode needs no PHP in uploads.
$__r3_store();
$__r3_rm( rtrim( $__r3_base, '/' ) );
$__r3_rm( rtrim( $__r3_old, '/' ) );
file_put_contents( $__r3_ini, "memory_limit = 256M\n" );
$__r3_mode = static function ( $value ) {
	$value['firewall_load'] = 'mu';
	return $value;
};
add_filter( 'option_perdita_security_settings', $__r3_mode );
Perdita_Firewall_Config::compile();
$__r3_mu     = (string) file_get_contents( $__r3_tmp . 'mu/0-perdita-firewall.php' );
$__r3_phps   = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $__r3_base, FilesystemIterator::SKIP_DOTS ) ) as $__r3_f ) {
	if ( '.php' === substr( $__r3_f->getFilename(), -4 ) && 'index.php' !== $__r3_f->getFilename() ) {
		$__r3_phps[] = $__r3_f->getFilename();
	}
}
$ok( array() === $__r3_phps && ! is_dir( $__r3_base . 'firewall-loader' ) && false !== strpos( $__r3_mu, Perdita_Firewall_Config::engine_path() ) && false === strpos( $__r3_mu, 'bootstrap' ), 're-review 8: with the must-use loader, uploads holds no PHP, and the must-use plugin loads the engine from the plugin' );
if ( '' !== $__r3_php ) {
	$__r3_run = static function ( $code ) use ( $__r3_php, $__r3_tmp ) {
		file_put_contents( $__r3_tmp . 'child.php', "<?php\n" . $code );
		return trim( (string) shell_exec( escapeshellarg( $__r3_php ) . ' ' . escapeshellarg( $__r3_tmp . 'child.php' ) . ' 2>&1' ) );
	};
	// An engine from before 0.19.44, which includes whatever config it gets.
	file_put_contents( $__r3_tmp . 'old-engine.php', "<?php\nclass Perdita_Firewall { public static function boot( \$c, \$l = '' ) { define( 'PERDITA_FIREWALL_LOADED', \$l ); \$x = include \$c; } }\n" );
	file_put_contents( $__r3_tmp . 'new-engine.php', "<?php\nclass Perdita_Firewall { public static function boot( \$c, \$l = '' ) { echo 'boot:' . \$l; } public static function read_config() {} }\n" );
	foreach ( array( 'must-use plugin' => $__r3_mu, 'bootstrap' => Perdita_Firewall_Config::bootstrap_source() ) as $__r3_n => $__r3_src ) {
		$__r3_got = array();
		foreach ( array( 'old', 'new' ) as $__r3_e ) {
			file_put_contents( $__r3_tmp . 'loader.php', str_replace( var_export( Perdita_Firewall_Config::engine_path(), true ), var_export( $__r3_tmp . $__r3_e . '-engine.php', true ), $__r3_src ) );
			$__r3_got[] = $__r3_run( "define( 'ABSPATH', '/x/' ); include " . var_export( $__r3_tmp . 'loader.php', true ) . "; echo '|page';" );
		}
		$ok( array( '|page', 'boot:mu|page' ) === $__r3_got, 're-review 6: after a rollback to 0.19.43, the ' . $__r3_n . ' prints nothing and starts nothing (' . substr( implode( ' / ', $__r3_got ), 0, 80 ) . ')' );
	}

	// A deferred request that ends before init: the 403 replaces its output.
	$__r3_got = $__r3_run(
		'require ' . var_export( Perdita_Firewall_Config::engine_path(), true ) . ";\n"
		. '$v = array( "action" => "block", "reason" => "", "rule" => "sqli-001", "category" => "sqli", "field" => "query:id", "match" => "x", "ip" => "203.0.113.5", "trusted" => false, "status" => 403, "logged" => array(), "notes" => array() );' . "\n"
		. 'Perdita_Firewall::defer( array( "log_dir" => ' . var_export( $__r3_tmp . 'shutlog/', true ) . ' ), $v, array( "REQUEST_METHOD" => "GET", "REQUEST_URI" => "/" ) ); echo "HANDLER OUTPUT"; exit;'
	);
	$__r3_line = Perdita_Firewall::log_files( $__r3_tmp . 'shutlog/' );
	$__r3_line = $__r3_line ? json_decode( (string) file_get_contents( $__r3_line[0] ), true ) : array();
	$ok( false !== strpos( $__r3_got, 'Request blocked' ) && false === strpos( $__r3_got, 'HANDLER OUTPUT' ), 're-review 2: a deferred request that nobody settles still ends in the 403 page' );
	$ok( isset( $__r3_line['action'] ) && 'monitor' === $__r3_line['action'], 're-review 2: and the log never says "block" for one that ran' );

	// Deleting the plugin: WordPress loads uninstall.php with the plugin off,
	// so no other Perdita class is there.
	$__r3_store();
	$__r3_plant();
	Perdita_Firewall_Config::compile();
	file_put_contents( $__r3_ini, "memory_limit = 256M\n" . Perdita_Firewall_Loader::block( 'user_ini' ) );
	$__r3_child = '$_SERVER["HTTP_HOST"] = ' . var_export( (string) wp_parse_url( home_url(), PHP_URL_HOST ), true ) . "; \$GLOBALS['wp_filter'] = array();\n";
	foreach ( array(
		'pre_option_active_plugins'               => 'array()',
		'pre_site_option_active_sitewide_plugins' => 'array()',
		'pre_clear_scheduled_hook'                => '0',
		'perdita_firewall_base_dir'               => var_export( $__r3_base, true ),
		'perdita_firewall_old_dir'                => var_export( $__r3_old, true ),
		'perdita_firewall_old_bootstrap_path'     => var_export( $__r3_oldb, true ),
		'perdita_firewall_mu_dir'                 => var_export( $__r3_tmp . 'mu', true ),
		'upload_dir'                              => 'array( "path" => ' . var_export( $__r3_tmp . 'uploads', true ) . ', "url" => "", "subdir" => "", "basedir" => ' . var_export( $__r3_tmp . 'uploads', true ) . ', "baseurl" => "", "error" => false )',
	) as $__r3_h => $__r3_v ) {
		$__r3_child .= '$GLOBALS["wp_filter"]["' . $__r3_h . '"][10][] = array( "function" => static function () { return ' . $__r3_v . '; }, "accepted_args" => 0 );' . "\n";
	}
	// The paths of .user.ini and .htaccess come from the plugin's own code,
	// pointed at the temp folder through the home path.
	$__r3_child .= 'require ' . var_export( ABSPATH . 'wp-load.php', true ) . ";\nfunction get_home_path() { return " . var_export( $__r3_tmp . 'root/', true ) . "; }\n"
		. 'require ' . var_export( PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-config.php', true ) . ";\nPerdita_Firewall_Config::uninstall();\necho class_exists( 'Perdita_Core', false ) ? 'core loaded' : 'done';";
	$__r3_got = $__r3_run( $__r3_child );
	wp_cache_flush();
	$ok( 'done' === substr( $__r3_got, -4 ), 're-review 1: uninstall runs in a fresh process with the plugin off (' . substr( $__r3_got, 0, 160 ) . ')' );
	$ok( ! is_file( $__r3_tmp . 'mu/0-perdita-firewall.php' ) && ! glob( $__r3_base . 'firewall/config-*' ) && "memory_limit = 256M\n" === file_get_contents( $__r3_ini ), 're-review 1: and takes out the must-use plugin, the config, and the .user.ini block' );
}
remove_filter( 'option_perdita_security_settings', $__r3_mode );

// Nothing in a request picks a later settle point than init.
$__r3_attack = array( 'id' => '1 UNION SELECT user_login,user_pass FROM wp_users' );
$__r3_scfg   = array_merge( $__r3_cfg, array( 'mode' => 'block', 'abspath' => ABSPATH ) );
foreach ( array(
	'admin-ajax.php with no cookie'           => array( 'wp-admin/admin-ajax.php', '/wp-admin/admin-ajax.php?action=x&rest_route=/', array(), array(), false ),
	'admin-ajax.php with a junk trust cookie' => array( 'wp-admin/admin-ajax.php', '/wp-admin/admin-ajax.php?action=x&rest_route=/', array( Perdita_Firewall::TRUST_COOKIE => '1' ), array(), true ),
	'admin-ajax.php with an old-format trust cookie' => array( 'wp-admin/admin-ajax.php', '/wp-admin/admin-ajax.php?action=x', array( Perdita_Firewall::TRUST_COOKIE => '1|1798119761|' . str_repeat( 'c', 64 ) ), array(), true ),
	'admin-ajax.php with a well-formed one'   => array( 'wp-admin/admin-ajax.php', '/wp-admin/admin-ajax.php?action=x&rest_route=/', array( Perdita_Firewall::TRUST_COOKIE => str_repeat( 'a', 64 ) ), array(), true ),
	'admin-ajax.php with a REST path after it' => array( 'wp-admin/admin-ajax.php', '/wp-admin/admin-ajax.php/wp-json/?action=x', array(), array( 'HTTP_AUTHORIZATION' => 'Basic eDp5' ), true ),
	'admin-post.php with a Basic header'      => array( 'wp-admin/admin-post.php', '/wp-admin/admin-post.php?rest_route=/', array(), array( 'PHP_AUTH_USER' => 'x', 'PHP_AUTH_PW' => 'y' ), true ),
	'the REST API with a Basic header'        => array( 'index.php', '/wp-json/wp/v2/posts', array(), array( 'HTTP_AUTHORIZATION' => 'Basic eDp5' ), true ),
	'xmlrpc.php with a Basic header'          => array( 'xmlrpc.php', '/xmlrpc.php?rest_route=/', array(), array( 'HTTP_AUTHORIZATION' => 'Basic eDp5' ), true ),
) as $__r3_n => $__r3_c ) {
	$__r3_srv = array_merge( array( 'REMOTE_ADDR' => '203.0.113.9', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $__r3_c[1], 'QUERY_STRING' => (string) wp_parse_url( $__r3_c[1], PHP_URL_QUERY ), 'SCRIPT_FILENAME' => ABSPATH . $__r3_c[0], 'HTTP_USER_AGENT' => 'Mozilla/5.0' ), $__r3_c[3] );
	$__r3_v   = Perdita_Firewall::run( $__r3_scfg, $__r3_srv, $__r3_attack, array(), $__r3_c[2], array() );
	$__r3_d   = Perdita_Firewall::should_defer( $__r3_v, $__r3_scfg, ! empty( $__r3_c[2] ), $__r3_srv, 'plugin' );
	$__r3_at  = true;
	if ( $__r3_d ) {
		Perdita_Firewall::defer( $__r3_scfg, $__r3_v, $__r3_srv );
		$__r3_at = PHP_INT_MIN === has_action( 'init', array( 'Perdita_Firewall', 'settle' ) ) && PHP_INT_MIN === has_action( 'shutdown', array( 'Perdita_Firewall', 'settle_at_shutdown' ) ) && false === has_action( 'wp', array( 'Perdita_Firewall', 'settle' ) ) && ! has_filter( 'rest_authentication_errors', array( 'Perdita_Firewall', 'settle_rest' ) );
		wp_set_current_user( 0 );
		$__r3_at = $__r3_at && 'block' === Perdita_Firewall::resolve_pending()['action'];
		foreach ( array( 'init', 'wp', 'xmlrpc_call' ) as $__r3_h ) {
			remove_action( $__r3_h, array( 'Perdita_Firewall', 'settle' ), PHP_INT_MIN );
			remove_action( $__r3_h, array( 'Perdita_Firewall', 'settle' ), -100000 );
		}
	}
	$ok( 'block' === $__r3_v['action'] && $__r3_c[4] === $__r3_d && $__r3_at, 're-review 2: ' . $__r3_n . ( $__r3_c[4] ? ' settles on init, as a block' : ' blocks at once' ) );
}
wp_set_current_user( $__r3_user_was );

// No secret reaches an add-on or the log.
$__r3_cr = Perdita_Firewall::clean_request(
	array(
		'server'       => array( 'HTTP_X_WP_NONCE' => 'S3CRET', 'HTTP_X_API_KEY' => 'S3CRET', 'HTTP_X_SHOP' => 'blue', 'HTTP_REFERER' => 'https://x.test/wp-login.php?action=rp&key=S3CRET&login=ed', 'REQUEST_URI' => '/?key=S3CRET&page=2&_wpnonce=S3CRET' ),
		'get'          => array( 'key' => 'S3CRET', 'page' => '2', 'keyword' => 'shoes', 'author' => '3' ),
		'post'         => array( 'log' => 'ed', 'pwd' => 'S3CRET', 'pass1-text' => 'S3CRET', 'user' => array( 'password' => 'S3CRET', 'name' => 'Ed' ), 'data' => 'a=1&password=S3CRET&b=2' ),
		'cookie'       => array( 'PHPSESSID' => 'S3CRET', 'shop' => 'cart' ),
		'ip'           => '203.0.113.9',
		'uri'          => '/?key=S3CRET&page=2',
		'path'         => '/',
		'npath'        => '/',
		'trusted'      => false,
		'block_action' => 'block',
	)
);
$ok( false === strpos( (string) wp_json_encode( $__r3_cr ), 'S3CRET' ), 're-review 4: no password, nonce, API key, session, or reset key reaches an add-on' );
$ok( 'blue' === $__r3_cr['server']['HTTP_X_SHOP'] && 'shoes' === $__r3_cr['get']['keyword'] && '3' === $__r3_cr['get']['author'] && 'Ed' === $__r3_cr['post']['user']['name'] && 'ed' === $__r3_cr['post']['log'] && 'cart' === $__r3_cr['cookie']['shop'] && '/?key=(withheld)&page=2' === $__r3_cr['uri'] && 'a=1&password=(withheld)&b=2' === $__r3_cr['post']['data'], 're-review 4: every other value does' );
$ok( '(withheld)' === Perdita_Firewall::log_match( array( 'field' => 'post:pwd', 'match' => 'S3CRET' ) ) && '(withheld)' === Perdita_Firewall::log_match( array( 'field' => 'post:user.password', 'match' => 'S3CRET' ) ) && 'union select' === Perdita_Firewall::log_match( array( 'field' => 'query:id', 'match' => 'union select' ) ), 're-review 4: the log leaves out a match inside a secret field' );
$__r3_ldir = $__r3_tmp . 'seclog/';
$__r3_v    = array( 'action' => 'block', 'reason' => '', 'rule' => 'sqli-001', 'category' => 'sqli', 'field' => 'uri', 'match' => 'key=S3CRET', 'ip' => '203.0.113.9', 'trusted' => false, 'status' => 403, 'logged' => array(), 'notes' => array() );
Perdita_Firewall::log( array( 'log_dir' => $__r3_ldir ), $__r3_v, array( 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/?action=rp&key=S3CRET', 'HTTP_USER_AGENT' => 'ua' ) );
$__r3_line = (string) file_get_contents( Perdita_Firewall::log_files( $__r3_ldir )[0] );
$ok( '' !== $__r3_line && false === strpos( $__r3_line, 'S3CRET' ), 're-review 4: nor a reset key in the URL' );

$__r3_miss = array();
foreach ( array( 'license_key', 'licenseKey', 'access_key', 'private_key', 'HTTP_X_WEBHOOK_KEY', 'x-webhook-key', 'jwt', 'connect.sid', 'connect_sid', 'user[pass]', 'user%5Bpass%5D' ) as $__r3_n ) {
	if ( ! Perdita_Firewall::secret_name( $__r3_n ) ) {
		$__r3_miss[] = $__r3_n;
	}
}
foreach ( array( 'keyword', 'meta_key', 'sort_key', 'orderby', 'author', 'page', 'shop', 'inside', 'passenger', 'monkey' ) as $__r3_n ) {
	if ( Perdita_Firewall::secret_name( $__r3_n ) ) {
		$__r3_miss[] = 'not ' . $__r3_n;
	}
}
$ok( array() === $__r3_miss, 'third pass 2: common names for a key, a token, or a session count as secret, and ordinary names don\'t (' . implode( ', ', $__r3_miss ) . ')' );
$ok( '/?user[pass]=(withheld)&a=1' === Perdita_Firewall::withhold_pairs( '/?user[pass]=S3CRET&a=1' ) && '/?user%5Bpass%5D=(withheld)&a=1' === Perdita_Firewall::withhold_pairs( '/?user%5Bpass%5D=S3CRET&a=1' ), 'third pass 2: a bracketed name in a URL counts part by part' );
$ok( '{"password":"(withheld)","b":1}' === Perdita_Firewall::withhold_pairs( '{"password":"a\\"S3CRET","b":1}' ) && '{\\"jwt\\":\\"(withheld)\\"}' === Perdita_Firewall::withhold_pairs( '{\\"jwt\\":\\"S3CRET\\"}' ), 'third pass 2: so does a name in JSON inside a field' );
$__r3_v = Perdita_Firewall::run( $__r3_scfg, array( 'REMOTE_ADDR' => '203.0.113.9', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/x', 'CONTENT_TYPE' => 'application/json', 'HTTP_USER_AGENT' => 'Mozilla/5.0' ), array(), array(), array(), array(), "{password:\"x' or 'hunter2'='hunter2'\"" );
Perdita_Firewall::log( array( 'log_dir' => $__r3_ldir ), $__r3_v, array( 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/wp-json/x' ) );
$__r3_line = (string) file_get_contents( Perdita_Firewall::log_files( $__r3_ldir )[0] );
$ok( 'block' === $__r3_v['action'] && 'json:' === $__r3_v['field'] && false !== strpos( $__r3_line, '/wp-json/x' ) && false === strpos( $__r3_line, 'hunter2' ), 'third pass 2: the log leaves out a JSON body PHP can\'t decode' );

// The build refuses a hint of another build that sits across a line break.
if ( '' !== $__r3_python ) {
	preg_match( "/<<'PY'\n(import os, re, sys\n.*?)\nPY\n/s", (string) file_get_contents( PERDITA_CORE_DIR . 'bin/build-release.sh' ), $__r3_m );
	wp_mkdir_p( $__r3_tmp . 'fold' );
	file_put_contents( $__r3_tmp . 'fold.py', $__r3_m[1] );
	file_put_contents( $__r3_tmp . 'fold/a.php', "<?php\n/**\n * Off in the directory\n * build. Those are\n * Pro.\n */\n" );
	$__r3_bad = (string) shell_exec( escapeshellarg( $__r3_python ) . ' ' . escapeshellarg( $__r3_tmp . 'fold.py' ) . ' ' . escapeshellarg( $__r3_tmp . 'fold' ) );
	$ok( 2 === substr_count( $__r3_bad, 'a.php: ' ), 're-review 5: the build check folds line breaks, so it finds a phrase split across two lines' );
	if ( isset( $__r3_tree ) ) {
		$__r3_good = (string) shell_exec( escapeshellarg( $__r3_python ) . ' ' . escapeshellarg( $__r3_tmp . 'fold.py' ) . ' ' . escapeshellarg( $__r3_tree ) );
		$ok( '' === trim( $__r3_good ), 're-review 5: the stripped source has none (' . substr( trim( $__r3_good ), 0, 160 ) . ')' );
	}
}

$__r3_store();
// The firewall off, with an old log still in wp-content.
$__r3_store();
$__r3_plant();
unlink( $__r3_old . 'config.php' );
$__r3_off = static function ( $value ) {
	$value['modules']['security'] = false;
	return $value;
};
add_filter( 'option_perdita_core', $__r3_off, 20 );
Perdita_Firewall_Config::upgrade_log();
$ok( ! is_dir( $__r3_old . 'log' ), 'review 3 upgrade: with the firewall off, an admin visit moves the old log out of wp-content' );
remove_filter( 'option_perdita_core', $__r3_off, 20 );

Perdita_Firewall_Config::uninstall();
$ok( ! glob( $__r3_base . 'firewall/{config-*,log/*,trust/*}', GLOB_BRACE ) && ! Perdita_Firewall_Config::store(), 'review 3: uninstall leaves no config, log, or token' );
$__r3_removed->setValue( null, $__r3_rwas );
foreach ( $__r3_filters as $__r3_h => $__r3_cb ) {
	remove_filter( $__r3_h, $__r3_cb );
}
if ( is_multisite() && '__absent__' !== $__r3_nwas ) {
	update_network_option( get_main_network_id(), Perdita_Firewall_Config::STORE_OPTION, $__r3_nwas );
}

// The real paths, with no filter.
$__r3_up = wp_upload_dir( null, false );
if ( ! Perdita_Firewall_Config::on_sub_site() && ! Perdita_Firewall_Config::store() ) {
	$ok( wp_normalize_path( $__r3_up['basedir'] ) . '/perdita-core/' === Perdita_Firewall_Config::base_dir(), 'review 3: the firewall\'s files go in uploads/perdita-core/, from wp_upload_dir()' );
}
$ok( in_array( trailingslashit( $__r3_up['basedir'] ) . 'perdita-core/', Perdita_Sales::private_upload_dirs(), true ), 'review 3: no product can deliver a file from uploads/perdita-core/' );

/* The caching debug log. */
$__r3_lname = get_option( Perdita_Caching::LOG_NAME_OPTION, '__absent__' );
delete_option( Perdita_Caching::LOG_NAME_OPTION );
Perdita_Caching::install();
$__r3_plog = Perdita_Caching::cache_dir() . 'debug-0123456789abcdef.log.php';
file_put_contents( $__r3_plog, "<?php exit; ?>\n" );
$__r3_path = Perdita_Caching::log_path();
$ok( ! is_file( $__r3_plog ) && 1 === preg_match( '/^debug-[0-9a-f]{32}\.log$/', basename( $__r3_path ) ), 'review 3: naming the caching debug log deletes the .php logs an earlier version wrote' );
if ( '__absent__' === $__r3_lname ) {
	delete_option( Perdita_Caching::LOG_NAME_OPTION );
} else {
	update_option( Perdita_Caching::LOG_NAME_OPTION, $__r3_lname );
}

/* Backups: files restore into the content folder, whatever its name. */
if ( class_exists( 'ZipArchive' ) ) {
	require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';
	$__r3_zip = new ZipArchive();
	$__r3_zip->open( $__r3_tmp . 'b.zip', ZipArchive::CREATE );
	$__r3_zip->addEmptyDir( 'wp-content/empty' );
	$__r3_zip->addFromString( 'wp-content/uploads/a.txt', 'hello' );
	$__r3_zip->addFromString( 'wp-content/../../evil.txt', 'no' );
	$__r3_zip->addFromString( 'wp-config.php', 'no' );
	$__r3_zip->close();
	$__r3_zip = new ZipArchive();
	$__r3_zip->open( $__r3_tmp . 'b.zip' );
	$__r3_done = Perdita_Backups::extract_content( $__r3_zip, $__r3_tmp . 'site/app' );
	$__r3_zip->close();
	$ok( $__r3_done && 'hello' === file_get_contents( $__r3_tmp . 'site/app/uploads/a.txt' ) && is_dir( $__r3_tmp . 'site/app/empty' ), 'review 3: a restore writes into the site\'s content folder, even one with another name' );
	$ok( ! is_file( $__r3_tmp . 'site/evil.txt' ) && ! is_file( $__r3_tmp . 'evil.txt' ) && ! is_file( $__r3_tmp . 'site/app/wp-config.php' ) && ! is_file( $__r3_tmp . 'site/wp-config.php' ), 'review 3: a restore skips an entry outside wp-content or with .. in its path' );
}

/* ------------------------------------------------------------------ */
/* 6. Nonces on every admin screen that reads the request               */
/* ------------------------------------------------------------------ */

require_once PERDITA_CORE_DIR . 'inc/class-perdita-forms-admin.php';
require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales-admin.php';
wp_set_current_user( (int) reset( $__r3_admins ) );
global $wpdb;
Perdita_Forms::install();
$__r3_form = wp_insert_post( array( 'post_type' => Perdita_Forms::CPT, 'post_status' => 'publish', 'post_title' => 'Review three form' ) );
$__r3_tbl  = $wpdb->prefix . 'perdita_entries';
$wpdb->insert( $__r3_tbl, array( 'form_id' => $__r3_form, 'data' => wp_json_encode( array( 'name' => 'R3-PRIVATE-VALUE' ) ), 'created' => current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$__r3_fa      = ( new ReflectionClass( 'Perdita_Forms_Admin' ) )->newInstanceWithoutConstructor();
$__r3_entries = static function ( array $get ) use ( $__r3_fa ) {
	$_GET = $get;
	ob_start();
	$__r3_fa->entries_page();
	return (string) ob_get_clean();
};
$__r3_html = $__r3_entries( array() );
$ok( false === strpos( $__r3_html, 'R3-PRIVATE-VALUE' ) && false !== strpos( $__r3_html, 'name="_wpnonce"' ), 'review 3: Form entries opens on the picker and prints its nonce' );
$ok( false === strpos( $__r3_entries( array( 'form' => (string) $__r3_form ) ), 'R3-PRIVATE-VALUE' ), 'review 3: Form entries shows no submission without a nonce' );
$ok( false === strpos( $__r3_entries( array( 'form' => (string) $__r3_form, '_wpnonce' => wp_create_nonce( 'something_else' ) ) ), 'R3-PRIVATE-VALUE' ), 'review 3: Form entries refuses a nonce for another action' );
$ok( false !== strpos( $__r3_entries( array( 'form' => (string) $__r3_form, '_wpnonce' => wp_create_nonce( 'perdita_view_entries' ) ) ), 'R3-PRIVATE-VALUE' ), 'review 3: with the picker\'s nonce, the submissions show' );
$wpdb->delete( $__r3_tbl, array( 'form_id' => $__r3_form ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
wp_delete_post( $__r3_form, true );
parse_str( (string) wp_parse_url( Perdita_Sales_Admin::order_url( 12 ), PHP_URL_QUERY ), $__r3_q );
$ok( '12' === $__r3_q['order'] && (bool) wp_verify_nonce( $__r3_q['_wpnonce'], 'perdita_view_order_12' ), 'review 3: an order link carries a nonce for that order' );

// Result notices: signed with a nonce for the exact value.
parse_str( (string) wp_parse_url( perdita_sign_notice_redirect( admin_url( 'admin.php?page=x&perdita_saved=1&perdita_msg=Done' ) ), PHP_URL_QUERY ), $__r3_q );
$_GET = $__r3_q;
$ok( '1' === perdita_notice_text( 'perdita_saved' ) && 'Done' === perdita_notice_text( 'perdita_msg' ), 'review 3: a redirect\'s result reads back with its nonce' );
$_GET['perdita_msg'] = 'Call this number';
$ok( '' === perdita_notice_text( 'perdita_msg' ), 'review 3: a changed notice fails its nonce' );
unset( $_GET['perdita_saved_sig'] );
$ok( '' === perdita_notice_text( 'perdita_saved' ), 'review 3: a result code with no nonce shows nothing' );
$_GET = $__r3_get_was;

// Every shipped function that reads $_GET, $_POST, or $_REQUEST checks a
// nonce in that function, or is on this list with the reason it can't.
$__r3_known = array(
	'inc/class-perdita-core-updater.php:flush_on_force_check'                         => 'WordPress\'s own Check again link, not in the directory build',
	'inc/class-perdita-seo-admin.php'                                                 => 'guard() runs first in every save handler',
	'inc/modules/security/class-perdita-security-admin.php'                           => 'save() checks before the readers it calls',
	'inc/modules/sales/class-perdita-sales.php:maybe_stream_download'                 => 'a buyer\'s signed download link',
	'inc/modules/sales/class-perdita-sales.php'                                       => 'public store pages: handlers check, and the rest read a status or a Stripe session id',
	'inc/modules/security/class-perdita-security.php'                                 => 'public login screen, before anyone signs in',
	'inc/modules/search-console/class-perdita-search-console-oauth.php:callback'      => 'Google\'s redirect, checked against a stored state',
	'inc/modules/mcp/class-perdita-mcp-oauth.php'                                     => 'the OAuth request from an AI client, and a consent form with its own nonce',
	'inc/modules/subscriptions/class-perdita-subscriptions.php'                       => 'confirm and unsubscribe links from an email, checked against a token',
	'inc/modules/caching/class-perdita-caching.php'                                   => 'the page cache reads query names to build a key',
	'inc/modules/security/firewall/class-perdita-firewall.php:read_request'           => 'the firewall, before WordPress loads',
	'inc/switch/class-perdita-switch-admin.php'                                       => 'handle() checks a nonce bound to the action and the source',
);
$__r3_loose = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PERDITA_CORE_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) ) as $__r3_f ) {
	if ( 'php' !== $__r3_f->getExtension() ) {
		continue;
	}
	$__r3_rel = substr( $__r3_f->getPathname(), strlen( PERDITA_CORE_DIR ) );
	$__r3_fn  = '';
	$__r3_fns = array();
	foreach ( token_get_all( (string) file_get_contents( $__r3_f->getPathname() ) ) as $__r3_t ) {
		if ( ! is_array( $__r3_t ) || in_array( $__r3_t[0], array( T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_CONSTANT_ENCAPSED_STRING ), true ) ) {
			$__r3_prev = ! is_array( $__r3_t ) ? $__r3_t : ( $__r3_prev ?? '' );
			continue;
		}
		if ( T_STRING === $__r3_t[0] && 'function' === ( $__r3_prev ?? '' ) ) {
			$__r3_fn = $__r3_t[1];
		}
		if ( T_VARIABLE === $__r3_t[0] && in_array( $__r3_t[1], array( '$_GET', '$_POST', '$_REQUEST' ), true ) ) {
			$__r3_fns[ $__r3_fn ]['read'] = true;
		}
		if ( T_STRING === $__r3_t[0] && in_array( $__r3_t[1], array( 'wp_verify_nonce', 'check_admin_referer', 'check_ajax_referer' ), true ) ) {
			$__r3_fns[ $__r3_fn ]['nonce'] = true;
		}
		$__r3_prev = $__r3_t[1];
	}
	foreach ( $__r3_fns as $__r3_n => $__r3_i ) {
		if ( ! empty( $__r3_i['read'] ) && empty( $__r3_i['nonce'] ) && ! isset( $__r3_known[ $__r3_rel ] ) && ! isset( $__r3_known[ $__r3_rel . ':' . $__r3_n ] ) ) {
			$__r3_loose[] = $__r3_rel . ':' . $__r3_n;
		}
	}
}
$ok( array() === $__r3_loose, 'review 3: every function that reads the request checks a nonce, or is on the list with its reason' . ( $__r3_loose ? ' (' . implode( ', ', $__r3_loose ) . ')' : '' ) );

/* ------------------------------------------------------------------ */
/* Restore                                                              */
/* ------------------------------------------------------------------ */

wp_set_current_user( $__r3_user_was );
foreach ( $__r3_was as $__r3_o => $__r3_val ) {
	if ( '__absent__' === $__r3_val ) {
		delete_option( $__r3_o );
	} else {
		update_option( $__r3_o, $__r3_val );
	}
}
$__r3_rm( rtrim( $__r3_tmp, '/' ) );
$ok( ! is_dir( $__r3_tmp ), 'review 3: the temp folder is gone' );
// phpcs:enable
