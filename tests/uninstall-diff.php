<?php
/**
 * Turns every module on, uses the site, deactivates Perdita Core, and runs
 * its uninstaller, then compares the database and the files with a copy of
 * both from before the plugin was ever active.
 *
 *   php tests/uninstall-diff.php /path/to/a/throwaway/wordpress [host]
 *
 * The site needs the Perdita theme active and this plugin installed. The run
 * deletes the plugin's settings, so never point it at a site you use.
 *
 * Exits non-zero when anything is left that uninstall.php doesn't list as
 * kept on purpose.
 *
 * @package Perdita_Core
 */

$wp = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : '';
if ( ! is_file( $wp . '/wp-load.php' ) ) {
	fwrite( STDERR, "usage: php tests/uninstall-diff.php /path/to/wordpress\n" );
	exit( 2 );
}
$host     = isset( $argv[2] ) ? $argv[2] : 'example.test'; // A network needs its own domain here.
$basename = 'perdita-core/perdita-core.php';
$pass     = 0;
$fail     = 0;
$ok       = function ( $yes, $text ) use ( &$pass, &$fail ) {
	$yes ? ++$pass : ++$fail;
	echo ( $yes ? 'PASS  ' : 'FAIL  ' ) . $text . "\n";
};

// Each step is its own request, the way WordPress runs them.
$step = function ( $code ) use ( $wp, $basename, $host ) {
	$boot = '$_SERVER["HTTP_HOST"] = ' . var_export( $host, true ) . '; $_SERVER["REQUEST_URI"] = "/"; $_SERVER["SERVER_SOFTWARE"] = "Apache"; define( "WP_ADMIN", true ); require ' . var_export( $wp . '/wp-load.php', true ) . '; require_once ABSPATH . "wp-admin/includes/admin.php"; $plugin = ' . var_export( $basename, true ) . '; wp_set_current_user( (int) get_users( array( "role" => "administrator", "fields" => "ids", "number" => 1 ) )[0] );';
	$run  = proc_open( array( PHP_BINARY, '-d', 'display_errors=stderr', '-r', $boot . $code ), array( 1 => array( 'pipe', 'w' ), 2 => STDERR ), $pipes );
	$out  = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	if ( 0 !== proc_close( $run ) ) {
		fwrite( STDERR, "a step stopped: $out\n" );
		exit( 1 );
	}
	return $out;
};
$snapshot = '
	global $wpdb;
	wp_cache_flush();
	$s = array( "options" => array(), "cron" => array(), "tables" => $wpdb->get_col( "SHOW TABLES" ), "files" => array(), "meta" => array() );
	foreach ( $wpdb->get_col( "SELECT option_name FROM $wpdb->options" ) as $n ) { $s["options"][] = $n; }
	foreach ( (array) _get_cron_array() as $events ) { foreach ( array_keys( (array) $events ) as $h ) { $s["cron"][] = $h; } }
	foreach ( array( "postmeta" => "meta_key", "usermeta" => "meta_key", "termmeta" => "meta_key" ) as $t => $c ) {
		foreach ( $wpdb->get_col( "SELECT DISTINCT $c FROM {$wpdb->$t}" ) as $k ) { $s["meta"][] = $t . ":" . $k; }
	}
	foreach ( (array) ( get_option( "rewrite_rules" ) ? get_option( "rewrite_rules" ) : array() ) as $k => $v ) { $s["rules"][] = $k; }
	$s["rules"] = isset( $s["rules"] ) ? $s["rules"] : array();
	foreach ( array( WP_CONTENT_DIR . "/uploads", WP_CONTENT_DIR . "/mu-plugins" ) as $d ) {
		if ( is_dir( $d ) ) { foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $d, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST ) as $f ) { $s["files"][] = $f->getPathname(); } }
	}
	foreach ( array( ABSPATH . ".user.ini", WP_CONTENT_DIR . "/advanced-cache.php", WP_CONTENT_DIR . "/debug.log", ABSPATH . "wp-config.php", ABSPATH . ".htaccess" ) as $f ) { if ( is_file( $f ) && "debug.log" !== basename( $f ) ) { $s["files"][] = $f . " " . md5_file( $f ); } }
	echo json_encode( $s );';

// Before: the plugin off, and nothing of its own anywhere.
$step( 'deactivate_plugins( $plugin ); foreach ( array( WP_CONTENT_DIR . "/uploads/perdita-core" ) as $d ) { if ( is_dir( $d ) ) { require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-base.php"; require_once ABSPATH . "wp-admin/includes/class-wp-filesystem-direct.php"; ( new WP_Filesystem_Direct( null ) )->delete( $d, true ); } } global $wpdb; $wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE \'%perdita%\' AND option_name NOT IN ( \'perdita_settings\' ) AND option_name NOT LIKE \'theme_mods%\'" ); foreach ( array( "firewall_log", "entries", "subscribers", "smtp_log" ) as $t ) { $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}perdita_$t" ); } $wpdb->query( "DELETE FROM $wpdb->postmeta WHERE meta_key LIKE \'_perdita_related_%\'" ); foreach ( array( "perdita" ) as $x ) { foreach ( (array) _get_cron_array() as $e ) { foreach ( array_keys( (array) $e ) as $h ) { if ( 0 === strpos( $h, $x ) ) { wp_unschedule_hook( $h ); } } } } wp_cache_flush(); flush_rewrite_rules( false );' );
if ( ! is_file( $wp . '/.htaccess' ) ) {
	file_put_contents( $wp . '/.htaccess', "# mine\n" );
}
// Real permalinks, or WordPress keeps no rewrite rules to compare.
$step( 'update_option( "permalink_structure", "/%postname%/" ); $GLOBALS["wp_rewrite"]->init(); flush_rewrite_rules( false );' );
$before = json_decode( $step( $snapshot ), true );

// On, with every module and the settings that write files, rules, and events.
$step( '$r = activate_plugin( $plugin ); if ( is_wp_error( $r ) ) { echo $r->get_error_message(); exit( 1 ); }' );
$step( '
	$c = perdita_core();
	foreach ( array_keys( $c->modules->all() ) as $id ) { Perdita_Core::set_module_state( $id, true ); $c->modules->activate( $id ); }' );
$step( '
	add_filter( "got_rewrite", "__return_true" );
	require_once PERDITA_CORE_DIR . "inc/modules/caching/class-perdita-caching.php";
	require_once PERDITA_CORE_DIR . "inc/modules/caching/class-perdita-caching-admin.php";
	update_option( "perdita_caching_settings", Perdita_Caching::sanitize( array( "enabled" => 1, "early_serve" => 1, "preload" => 1, "browser_cache" => 1, "gzip" => 1, "debug_log" => 1 ) ) );
	Perdita_Caching::write_htaccess_rules();
	Perdita_Caching::install();
	$s = get_option( "perdita_security_settings", array() );
	update_option( "perdita_security_settings", array_merge( is_array( $s ) ? $s : array(), array( "firewall" => true, "firewall_mode" => "monitor", "block_uploads_php" => true ) ) );
	Perdita_Security::sync_uploads_block( true );
	Perdita_Core_Firewall::log( array( "action" => "monitor", "rule" => "sqli-005", "category" => "sqli", "field" => "query:q", "match" => "x", "ip" => "203.0.113.1" ), array( "method" => "GET", "uri" => "/", "ua" => "x" ) );
	update_option( "perdita_smtp_settings", array( "password" => Perdita_Crypto::encrypt( "x" ) ) );
	Perdita_Core::secret();
	$p = get_posts( array( "numberposts" => 1, "fields" => "ids" ) );
	if ( $p ) { update_post_meta( $p[0], "_perdita_related_" . md5( "x" ), array( 1 ) ); }
	foreach ( array( "perdita_cache_gc", "perdita_cache_preload_batch", "perdita_backups_run", "perdita_security_core_check_run" ) as $h ) { wp_schedule_event( time() + 9999, "daily", $h ); }
	wp_schedule_single_event( time() + 9999, "perdita_cache_preload_start", array( "refresh" ) );
	file_put_contents( Perdita_Caching::cache_dir() . sha1( "x" ) . ".html", "x" );
	flush_rewrite_rules( false );' );
$used  = json_decode( $step( $snapshot ), true );
$extra = function ( $now, $kind ) use ( $before ) {
	return array_values( array_diff( array_unique( (array) $now[ $kind ] ), (array) $before[ $kind ] ) );
};
$ok( count( $extra( $used, 'options' ) ) > 10 && $extra( $used, 'cron' ) && $extra( $used, 'files' ) && $extra( $used, 'tables' ) && $extra( $used, 'rules' ), 'control: in use, the plugin has options, events, files, tables, and rewrite rules of its own' );
$ok( false !== strpos( (string) file_get_contents( $wp . '/.htaccess' ), 'Perdita Cache' ), 'control: in use, .htaccess has the browser cache block' );

// Deactivate, with every hook WordPress runs around that.
$step( 'deactivate_plugins( $plugin ); do_action( "shutdown" );' );
$off = json_decode( $step( $snapshot ), true );
$own = function ( $list ) {
	return array_values( preg_grep( '/perdita/i', $list ) );
};
$ok( array() === $own( $extra( $off, 'cron' ) ), 'deactivate: no Perdita event is left ' . implode( ', ', $own( $extra( $off, 'cron' ) ) ) );
$ok( false === strpos( (string) file_get_contents( $wp . '/.htaccess' ), 'Perdita' ), 'deactivate: no Perdita block is left in .htaccess' );
$ok( ! is_file( $wp . '/wp-content/uploads/.htaccess' ) || false === strpos( (string) file_get_contents( $wp . '/wp-content/uploads/.htaccess' ), 'Perdita Security' ), 'deactivate: no Perdita block is left in uploads/.htaccess' );
$ok( ! is_file( $wp . '/wp-content/advanced-cache.php' ) && ! glob( $wp . '/wp-content/uploads/perdita-core/cache/*.html.json' ) && ! is_file( $wp . '/wp-content/uploads/perdita-core/cache/early-serve.on' ), 'deactivate: no drop-in and no early serve file' );
$ok( ! preg_grep( '/llms|perdita/', $extra( $off, 'rules' ) ), 'deactivate: no Perdita rewrite rule is left' );

// Delete. uninstall_plugin() runs uninstall.php and leaves the files alone.
$step( 'uninstall_plugin( $plugin );' );
$after = json_decode( $step( $snapshot ), true );
// What uninstall.php's docblock says it keeps.
$kept = array(
	'options' => array( 'perdita_seo', 'perdita_forms_settings', 'perdita_forms_cf7_map' ),
	'tables'  => array( 'perdita_entries', 'perdita_subscribers', 'perdita_smtp_log' ),
);
foreach ( array( 'options', 'cron', 'tables', 'files', 'meta', 'rules' ) as $kind ) {
	$left = array_filter(
		$extra( $after, $kind ),
		function ( $name ) use ( $kept, $kind ) {
			foreach ( isset( $kept[ $kind ] ) ? $kept[ $kind ] : array() as $keep ) {
				if ( $keep === substr( $name, -strlen( $keep ) ) ) {
					return false;
				}
			}
			// WordPress writes its own rows while it runs.
			return 'options' !== $kind || false !== stripos( $name, 'perdita' );
		}
	);
	$ok( ! $left, "uninstall: no $kind left " . implode( ', ', $left ) );
}
echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
