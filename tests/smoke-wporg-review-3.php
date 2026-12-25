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
$__r3_opts = array( 'perdita_security_settings', 'perdita_analytics_settings' );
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
	unlink( $__r3_tree . 'inc/class-perdita-core-legacy.php' );
	unlink( $__r3_tree . 'inc/class-perdita-crypto-upgrade.php' );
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

/* The CDN rewrite: the directory list is the whole feature. A filter can narrow it and add nothing. */
Perdita_Caching::load( 'cdn' );
Perdita_Core::force_directory_build( true );
$__r3_exts = Perdita_Caching_CDN::extensions();
$__r3_add  = static function ( $list ) {
	return array_merge( $list, array( 'css', 'js', 'svg', 'php' ) );
};
add_filter( 'perdita_cache_cdn_extensions', $__r3_add );
$__r3_more = Perdita_Caching_CDN::extensions();
remove_filter( 'perdita_cache_cdn_extensions', $__r3_add );
Perdita_Core::force_directory_build( null );
$ok( ! array_intersect( $__r3_exts, array( 'css', 'js', 'mjs', 'svg' ) ) && in_array( 'woff2', $__r3_exts, true ) && $__r3_exts === $__r3_more, 'review 3: the directory build\'s CDN rewrite covers media, and a filter can\'t add to the list' );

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
/* 3 and 7. Request input: what the rules and the log get              */
/* ------------------------------------------------------------------ */

require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-firewall-rules.php';
$__r3_cfg = Perdita_Core_Firewall::config( array_merge( Perdita_Core_Firewall::defaults(), Perdita_Security::defaults(), array( 'firewall' => true, 'firewall_mode' => 'block' ) ) );
$__r3_req = array(
	'uri'       => '/wp-json/x',
	'method'    => 'POST',
	'type'      => '',
	'ua'        => 'Mozilla/5.0',
	'ip'        => '203.0.113.9',
	'server_ip' => '',
	'get'       => array(),
	'post'      => array(),
	'cookie'    => array(),
	'files'     => array(),
	'body'      => null,
	'known'     => false,
);
foreach ( array( "../../etc/passwd\x00.jpg", "a\x00b" ) as $__r3_p ) {
	$__r3_v = Perdita_Firewall_Rules::run( $__r3_cfg, array_merge( $__r3_req, array( 'get' => Perdita_Core_Firewall::clean_values( array( 'f' => $__r3_p ) ) ) ) );
	$ok( 'traversal' === $__r3_v['category'], 'review 3: a null byte still counts as an attack for the built-in rules (' . addcslashes( $__r3_p, "\0..\37" ) . ')' );
}

$ok( '(withheld)' === Perdita_Core_Firewall::log_match( array( 'field' => 'post:pwd', 'category' => 'sqli', 'match' => 'S3CRET' ) ) && '(withheld)' === Perdita_Core_Firewall::log_match( array( 'field' => 'post:user.password', 'category' => 'sqli', 'match' => 'S3CRET' ) ) && 'union select' === Perdita_Core_Firewall::log_match( array( 'field' => 'query:id', 'category' => 'sqli', 'match' => 'union select' ) ), 're-review 4: the log leaves out a match inside a secret field' );
$ok( false === strpos( Perdita_Core_Firewall::log_match( array( 'field' => 'uri', 'category' => 'sqli', 'match' => 'key=S3CRET' ) ), 'S3CRET' ) && false === strpos( Perdita_Core_Firewall::withhold_pairs( '/?action=rp&key=S3CRET' ), 'S3CRET' ), 're-review 4: nor a reset key in the URL' );

$__r3_miss = array();
foreach ( array( 'license_key', 'licenseKey', 'access_key', 'private_key', 'HTTP_X_WEBHOOK_KEY', 'x-webhook-key', 'jwt', 'connect.sid', 'connect_sid', 'user[pass]', 'user%5Bpass%5D' ) as $__r3_n ) {
	if ( ! Perdita_Core_Firewall::secret_name( $__r3_n ) ) {
		$__r3_miss[] = $__r3_n;
	}
}
foreach ( array( 'keyword', 'meta_key', 'sort_key', 'orderby', 'author', 'page', 'shop', 'inside', 'passenger', 'monkey' ) as $__r3_n ) {
	if ( Perdita_Core_Firewall::secret_name( $__r3_n ) ) {
		$__r3_miss[] = 'not ' . $__r3_n;
	}
}
$ok( array() === $__r3_miss, 'third pass 2: common names for a key, a token, or a session count as secret, and ordinary names don\'t (' . implode( ', ', $__r3_miss ) . ')' );
$ok( '/?user[pass]=(withheld)&a=1' === Perdita_Core_Firewall::withhold_pairs( '/?user[pass]=S3CRET&a=1' ) && '/?user%5Bpass%5D=(withheld)&a=1' === Perdita_Core_Firewall::withhold_pairs( '/?user%5Bpass%5D=S3CRET&a=1' ), 'third pass 2: a bracketed name in a URL counts part by part' );
$ok( '{"password":"(withheld)","b":1}' === Perdita_Core_Firewall::withhold_pairs( '{"password":"a\\"S3CRET","b":1}' ) && '{\\"jwt\\":\\"(withheld)\\"}' === Perdita_Core_Firewall::withhold_pairs( '{\\"jwt\\":\\"S3CRET\\"}' ), 'third pass 2: so does a name in JSON inside a field' );
$__r3_v = Perdita_Firewall_Rules::run(
	$__r3_cfg,
	array_merge(
		$__r3_req,
		array(
			'type' => 'application/json',
			'body' => static function () {
				return "{password:\"x' or 'hunter2'='hunter2'\"";
			},
		)
	)
);
$ok( 'block' === $__r3_v['action'] && 'json:' === $__r3_v['field'] && false === strpos( Perdita_Core_Firewall::log_match( $__r3_v ), 'hunter2' ), 'third pass 2: the log leaves out a JSON body PHP can\'t decode' );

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

$__r3_up = wp_upload_dir( null, false );
$ok( in_array( trailingslashit( $__r3_up['basedir'] ) . 'perdita-core/', Perdita_Sales::private_upload_dirs(), true ), 'review 3: no product can deliver a file from uploads/perdita-core/' );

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
parse_str( (string) wp_parse_url( perdita_core_sign_notice_redirect( admin_url( 'admin.php?page=x&perdita_saved=1&perdita_msg=Done' ) ), PHP_URL_QUERY ), $__r3_q );
$_GET = $__r3_q;
$ok( '1' === perdita_core_notice_text( 'perdita_saved' ) && 'Done' === perdita_core_notice_text( 'perdita_msg' ), 'review 3: a redirect\'s result reads back with its nonce' );
$_GET['perdita_msg'] = 'Call this number';
$ok( '' === perdita_core_notice_text( 'perdita_msg' ), 'review 3: a changed notice fails its nonce' );
unset( $_GET['perdita_saved_nonce'] );
$ok( '' === perdita_core_notice_text( 'perdita_saved' ), 'review 3: a result code with no nonce shows nothing' );
$_GET = $__r3_get_was;

// Every shipped function that reads $_GET, $_POST, or $_REQUEST checks a
// nonce in that function, or is on this list with the reason it can't.
$__r3_known = array(
	'inc/class-perdita-core-updater.php:flush_on_force_check'                         => 'WordPress\'s own Check again link, not in the directory build',
	'inc/class-perdita-seo-admin.php'                                                 => 'guard() runs first in every save handler',
	'inc/modules/security/class-perdita-security-admin.php'                           => 'save() checks before the readers it calls',
	'inc/modules/security/class-perdita-core-firewall.php:request'                     => 'the firewall checks every request, whoever sent it, and changes nothing',
	'inc/modules/sales/class-perdita-sales.php:maybe_stream_download'                 => 'a buyer\'s signed download link',
	'inc/modules/sales/class-perdita-sales.php'                                       => 'public store pages: handlers check, and the rest read a status or a Stripe session id',
	'inc/modules/security/class-perdita-security.php'                                 => 'public login screen, before anyone signs in',
	'inc/modules/search-console/class-perdita-search-console-oauth.php:callback'      => 'Google\'s redirect, checked against a stored state',
	'inc/modules/mcp/class-perdita-mcp-oauth.php'                                     => 'the OAuth request from an AI client, and a consent form with its own nonce',
	'inc/modules/subscriptions/class-perdita-subscriptions.php'                       => 'confirm and unsubscribe links from an email, checked against a token',
	'inc/modules/caching/class-perdita-caching.php'                                   => 'the page cache reads query names to build a key',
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
// wordpress.org asks for a filter that sanitizes in every filter call.
$__r3_raw = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PERDITA_CORE_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) ) as $__r3_f ) {
	if ( 'php' === $__r3_f->getExtension() && preg_match( '/FILTER_UNSAFE_RAW|FILTER_DEFAULT|filter_input(?:_array)?\(\s*\$?\w+(?:,\s*[\'"$\w]+)?\s*\)/', (string) file_get_contents( $__r3_f->getPathname() ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$__r3_raw[] = $__r3_f->getFilename();
	}
}
$ok( array() === $__r3_raw, 'review 3: every filter call names a filter that sanitizes (' . implode( ', ', $__r3_raw ) . ')' );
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
