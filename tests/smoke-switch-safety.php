<?php
/**
 * Perdita Core smoke tests: Switch to Perdita against hostile input. The
 * settings reader on hostile files, the wrong-nonce and wrong-role matrix,
 * the batch lock, and Undo after later changes.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- Switch to Perdita: hostile files, roles, and the batch (tests/smoke-switch-safety.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-source.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-target.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-php-config.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-leftovers.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-admin.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
Perdita_Switch_Target::load( 'caching' );
Perdita_Switch::sources( true );

$pdsf_tmp = trailingslashit( get_temp_dir() ) . 'pdsf-' . wp_generate_password( 10, false );
wp_mkdir_p( $pdsf_tmp );
$pdsf_rm = static function ( $dir ) use ( &$pdsf_rm ) {
	if ( is_link( $dir ) || is_file( $dir ) ) {
		unlink( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return;
	}
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( (array) scandir( $dir ) as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			$pdsf_rm( $dir . '/' . $entry );
		}
	}
	chmod( $dir, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
	rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
};
// The page cache's purge stamps (a finished batch purges the cache) go
// again when they weren't there before.
$pdsf_made = array();
foreach ( array( Perdita_Caching::cache_dir() . 'purged-all.stamp', Perdita_Caching::cache_dir() . 'usage.stamp' ) as $pdsf_p ) {
	$pdsf_made[ $pdsf_p ] = file_exists( $pdsf_p );
}
register_shutdown_function(
	static function () use ( $pdsf_rm, $pdsf_tmp, $pdsf_made ) {
		$pdsf_rm( $pdsf_tmp );
		foreach ( $pdsf_made as $path => $was ) {
			if ( ! $was && file_exists( $path ) ) {
				$pdsf_rm( $path );
			}
		}
	}
);
$pdsf_put = static function ( $path, $body ) {
	file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};

/* =============================================================
 * The settings reader on hostile files.
 * ============================================================= */

$pdsf_canary = $pdsf_tmp . '/ran';
$pdsf_evil   = implode(
	"\n",
	array(
		'<?php',
		'$a = 1;',
		'if ( 1 ) :',
		'$b = touch( ' . var_export( $pdsf_canary, true ) . ' );',
		'endif;',
	)
);
$ok( array() === Perdita_Switch_PHP_Config::parse( $pdsf_evil ) && ! file_exists( $pdsf_canary ), 'php config: alternative syntax makes the reader skip the whole file, and nothing runs' );
$ok( array( 'n' => 1000000, 'f' => 1.5 ) === Perdita_Switch_PHP_Config::parse( "<?php\n\$n = 1_000_000;\n\$f = 1_5e-1 * 10;\n\$f = 1.5;" ), 'php config: numbers with underscores read as written, and arithmetic is skipped' );
$pdsf_cfgx = Perdita_Switch_PHP_Config::parse( "<?php\n\$s = \"\xff\xfe bad utf8\";\n\$x = \"{\$o->m()}\";\n\$y = \$\$z;\n\$w = PHP_VERSION;\n" );
$ok( isset( $pdsf_cfgx['s'] ) && ! isset( $pdsf_cfgx['x'] ) && ! isset( $pdsf_cfgx['y'] ) && ! isset( $pdsf_cfgx['w'] ), 'php config: invalid UTF-8 stays text, and method calls in strings, variable variables, and constants are skipped' );
$pdsf_show = Perdita_Switch_Source::show( "abc\u{202E}gpj.exe\u{200B}<script>x</script>" );
$ok( false === strpos( $pdsf_show, "\u{202E}" ) && false === strpos( $pdsf_show, "\u{200B}" ) && false === strpos( $pdsf_show, '<script' ), 'preview: direction overrides, zero-width characters, and tags never reach the table' );

/* =============================================================
 * Roles and nonces: every action, every wrong key.
 * ============================================================= */

$pdsf_users = array();
foreach ( array( 'subscriber', 'editor', 'administrator' ) as $pdsf_role ) {
	$pdsf_users[ $pdsf_role ] = wp_insert_user(
		array(
			'user_login' => 'pdsf_' . $pdsf_role . '_' . wp_generate_password( 6, false ),
			'user_pass'  => wp_generate_password( 20 ),
			'role'       => $pdsf_role,
		)
	);
}
$pdsf_user_was = get_current_user_id();
$pdsf_state_was = get_option( Perdita_Switch::STATE, null );
$pdsf_ui        = new Perdita_Switch_Admin();
$pdsf_die       = static function () {
	return static function ( $message, $title = '', $args = array() ) {
		throw new RuntimeException( 'die:' . ( is_array( $args ) && isset( $args['response'] ) ? $args['response'] : '' ) );
	};
};
$pdsf_redirect  = static function ( $location ) {
	throw new RuntimeException( 'redirect:' . $location );
};
add_filter( 'wp_die_handler', $pdsf_die );
add_filter( 'wp_redirect', $pdsf_redirect, 1 );
$pdsf_call = static function ( array $req ) use ( $pdsf_ui ) {
	$_POST    = $req;
	$_REQUEST = $req;
	try {
		$pdsf_ui->handle();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return 'returned';
};
$pdsf_actions = array( 'import', 'skip', 'undo', 'deactivate', 'reactivate', 'leftover', 'batch', 'dismiss' );
$pdsf_bad     = array();
foreach ( $pdsf_actions as $pdsf_do ) {
	$pdsf_base = array(
		'do'      => $pdsf_do,
		'source'  => 'wp-super-cache',
		'confirm' => '1',
		'item'    => 'dropin',
	);
	foreach ( array( 'subscriber', 'editor' ) as $pdsf_role ) {
		wp_set_current_user( $pdsf_users[ $pdsf_role ] );
		$pdsf_out = $pdsf_call( $pdsf_base + array( '_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( $pdsf_do, 'wp-super-cache' ) ) ) );
		if ( 0 !== strpos( $pdsf_out, 'die:403' ) ) {
			$pdsf_bad[] = $pdsf_role . '/' . $pdsf_do . '=' . $pdsf_out;
		}
	}
	wp_set_current_user( $pdsf_users['administrator'] );
	$pdsf_other = 'import' === $pdsf_do ? 'skip' : 'import';
	foreach (
		array(
			'other-action' => wp_create_nonce( Perdita_Switch_Admin::nonce( $pdsf_other, 'wp-super-cache' ) ),
			'other-source' => wp_create_nonce( Perdita_Switch_Admin::nonce( $pdsf_do, 'w3-total-cache' ) ),
			'none'         => '',
		) as $pdsf_kind => $pdsf_nonce
	) {
		$pdsf_out = $pdsf_call( $pdsf_base + array( '_wpnonce' => $pdsf_nonce ) );
		if ( 0 !== strpos( $pdsf_out, 'die:' ) ) {
			$pdsf_bad[] = 'admin/' . $pdsf_do . '/' . $pdsf_kind . '=' . $pdsf_out;
		}
	}
}
$ok( ! $pdsf_bad && get_option( Perdita_Switch::STATE, null ) === $pdsf_state_was, 'handler: subscribers and editors get a 403 on every action, and an admin with a nonce for another action, another source, or none gets nothing done (' . implode( ', ', $pdsf_bad ) . ')' );
wp_set_current_user( $pdsf_users['administrator'] );
foreach ( array( 'dismiss' ) as $pdsf_do ) {
	$pdsf_out = $pdsf_call(
		array(
			'do'       => $pdsf_do,
			'source'   => 'all',
			'_wpnonce' => wp_create_nonce( Perdita_Switch_Admin::nonce( $pdsf_do, 'wp-super-cache' ) ),
		)
	);
	$ok( 0 === strpos( $pdsf_out, 'die:' ), 'handler: ' . $pdsf_do . ' for all needs the nonce minted for all' );
}
remove_filter( 'wp_die_handler', $pdsf_die );
remove_filter( 'wp_redirect', $pdsf_redirect, 1 );
$_POST    = array();
$_REQUEST = array();
wp_set_current_user( $pdsf_user_was );
foreach ( $pdsf_users as $pdsf_uid ) {
	if ( ! is_wp_error( $pdsf_uid ) ) {
		wp_delete_user( $pdsf_uid );
	}
}

/* =============================================================
 * The batch: one runner at a time, idempotent, and one job at a time.
 * ============================================================= */

$pdsf_snap_was = get_option( Perdita_Switch::SNAPSHOTS, null );
$pdsf_seo_was  = get_option( 'perdita_seo', null );
$pdsf_state_was = get_option( Perdita_Switch::STATE, null );
$pdsf_term     = wp_insert_term( 'pdsf term ' . wp_generate_password( 6, false ), 'category' );
$pdsf_tid      = is_wp_error( $pdsf_term ) ? 0 : (int) $pdsf_term['term_id'];
if ( $pdsf_tid ) {
	update_term_meta( $pdsf_tid, 'rank_math_title', 'Imported title' );
	delete_transient( Perdita_Switch::JOB );
	delete_option( Perdita_Switch::LOCK );
	Perdita_Switch::start_batch( 'rank-math', 'import' );
	add_option( Perdita_Switch::LOCK, time(), '', false );
	$pdsf_done = Perdita_Switch::run_batch( 0 );
	$pdsf_job  = Perdita_Switch::job();
	$ok( false === $pdsf_done && $pdsf_job && 0 === (int) $pdsf_job['done'] && '' === (string) get_term_meta( $pdsf_tid, '_perdita_seo_title', true ), 'batch: while another request holds the lock, a second runner does nothing' );
	$ok( '' !== Perdita_Switch::busy_with_other( 'seopress' ) && '' === Perdita_Switch::busy_with_other( 'rank-math' ), 'batch: another source can\'t start its import or undo while this batch runs' );
	$pdsf_imp = Perdita_Switch::import( 'seopress' );
	$ok( ! $pdsf_imp['ok'] && false !== strpos( $pdsf_imp['message'], 'Rank Math' ) && Perdita_Switch::job() && 'rank-math' === Perdita_Switch::job()['source'], 'batch: an import from another source waits, and the running batch keeps going' );
	update_option( Perdita_Switch::LOCK, time() - 600, false );
	$pdsf_done = Perdita_Switch::run_batch( 5 );
	$pdsf_meta = get_term_meta( $pdsf_tid );
	$ok( $pdsf_done && ! get_option( Perdita_Switch::LOCK ) && ! wp_next_scheduled( Perdita_Switch::CRON ), 'batch: a lock left by a request that died is taken over, and the finished batch leaves no lock and no cron event' );
	Perdita_Switch::start_batch( 'rank-math', 'import' );
	Perdita_Switch::run_batch( 5 );
	$pdsf_meta2 = get_term_meta( $pdsf_tid );
	$ok( $pdsf_meta === $pdsf_meta2 && 1 === count( get_term_meta( $pdsf_tid, '_perdita_switch_from', false ) ), 'batch: running the same batch twice leaves the term exactly as the first run did' );
	Perdita_Switch::start_batch( 'rank-math', 'undo' );
	Perdita_Switch::run_batch( 5 );
	wp_delete_term( $pdsf_tid, 'category' );
}
delete_transient( Perdita_Switch::JOB );
wp_clear_scheduled_hook( Perdita_Switch::CRON );

/* =============================================================
 * Undo after later changes.
 * ============================================================= */

$pdsf_gap_was = get_option( 'gap_options', null );
$pdsf_an_was  = get_option( 'perdita_analytics_settings', null );
update_option( 'gap_options', array( 'gap_id' => 'G-PDSF12345' ) );
$pdsf_res = Perdita_Switch::import( 'ga-google-analytics' );
$ok( $pdsf_res['ok'] && ! Perdita_Switch::changed_since_import( 'ga-google-analytics' ), 'undo: right after an import, Undo has nothing newer to lose' );
$pdsf_an = get_option( 'perdita_analytics_settings' );
$pdsf_an['measurement_id'] = 'G-LATER9999';
update_option( 'perdita_analytics_settings', $pdsf_an );
$ok( Perdita_Switch::changed_since_import( 'ga-google-analytics' ), 'undo: a change after the import is noticed, so the screen can warn before Undo throws it away' );
Perdita_Switch::undo( 'ga-google-analytics' );
foreach ( array( 'gap_options' => $pdsf_gap_was, 'perdita_analytics_settings' => $pdsf_an_was, Perdita_Switch::SNAPSHOTS => $pdsf_snap_was, Perdita_Switch::STATE => $pdsf_state_was, 'perdita_seo' => $pdsf_seo_was ) as $pdsf_n => $pdsf_v ) {
	if ( null === $pdsf_v ) {
		delete_option( $pdsf_n );
	} else {
		update_option( $pdsf_n, $pdsf_v );
	}
}
$ok( false !== strpos( Perdita_Switch_Target::after_import_note( 'smtp' ), 'test email' ), 'import: after an SMTP import, the message asks for a test email' );

// The shutdown cleanup holds $pdsf_rm by reference, so nothing above may reuse that name.
$ok( $pdsf_rm instanceof Closure, 'cleanup: the temp-folder cleanup is still a closure when the run ends' );
