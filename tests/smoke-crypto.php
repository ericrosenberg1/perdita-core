<?php
/**
 * Encrypted settings: the random key, the old key from before 0.19.44, and
 * the one pass that saves old values again. Then the self-hosted clean-up.
 *
 * Loaded by tests/smoke.php's fragment loop. Skips the upgrade half when the
 * build has no upgrade class (the wordpress.org build).
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

global $wpdb;
if ( ! class_exists( 'Perdita_Crypto' ) ) {
	require_once PERDITA_CORE_DIR . 'inc/class-perdita-crypto.php'; // The theme's copy loads first.
}
$cry_net = get_main_network_id();
$cry_was = get_network_option( $cry_net, 'perdita_secret_token' );
$cry_old = has_filter( 'perdita_crypto_old_keys' ) ? $GLOBALS['wp_filter']['perdita_crypto_old_keys'] : null;
unset( $GLOBALS['wp_filter']['perdita_crypto_old_keys'] );
$cry_with = static function ( $plain, $key ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return 'psx1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) );
};

delete_network_option( $cry_net, 'perdita_secret_token' );
$cry_a   = Perdita_Crypto::encrypt( 'hunter2' );
$cry_key = (string) get_network_option( $cry_net, 'perdita_secret_token' );
$ok( 1 === preg_match( '/^[0-9a-f]{64}$/', $cry_key ), 'crypto: the first secret makes a random 32 byte key' );
$cry_b = Perdita_Crypto::encrypt( 'hunter2' );
$ok( get_network_option( $cry_net, 'perdita_secret_token' ) === $cry_key && $cry_a !== $cry_b, 'crypto: the second secret keeps that key' );
$ok( 'hunter2' === Perdita_Crypto::decrypt_strict( $cry_a ) && 'hunter2' === Perdita_Crypto::decrypt_strict( $cry_b ), 'crypto: both read back' );
$ok( false === Perdita_Crypto::decrypt_strict( substr_replace( $cry_a, 'A' === $cry_a[40] ? 'B' : 'A', 40, 1 ) ), 'crypto: a changed byte fails' );
$ok( false === Perdita_Crypto::decrypt_strict( 'psx1:%%%' ) && false === Perdita_Crypto::decrypt_strict( 'psx1:AAAA' ) && false === Perdita_Crypto::decrypt_strict( 'plain' ) && '' === Perdita_Crypto::decrypt_strict( '' ), 'crypto: junk fails without an error' );

$cry_k2  = random_bytes( 32 );
$cry_v2  = $cry_with( 'older', $cry_k2 );
$cry_add = static function ( $keys ) use ( $cry_k2 ) {
	return array_merge( $keys, array( 'short', $cry_k2 ) );
};
$ok( false === Perdita_Crypto::decrypt_strict( $cry_v2 ) && Perdita_Crypto::reencrypt( $cry_v2 ) === $cry_v2, 'crypto: a value under another key fails' );
add_filter( 'perdita_crypto_old_keys', $cry_add );
$ok( 'older' === Perdita_Crypto::decrypt_strict( $cry_v2 ), 'crypto: perdita_crypto_old_keys reads that value' );
$cry_v3 = Perdita_Crypto::reencrypt( $cry_v2 );
remove_filter( 'perdita_crypto_old_keys', $cry_add );
$ok( 'older' === Perdita_Crypto::decrypt_strict( $cry_v3 ), 'crypto: reencrypt() moves the value to the current key' );
$ok( Perdita_Crypto::reencrypt( $cry_a ) === $cry_a, 'crypto: reencrypt() leaves a current value alone' );

// PERDITA_SECRET_KEY needs a process of its own, since a constant stays.
foreach ( array( 'with' => '', 'without' => '=' ) as $cry_how => $cry_trim ) {
	$cry_const = rtrim( base64_encode( random_bytes( 32 ) ), $cry_trim );
	$cry_code  = 'define( "PERDITA_SECRET_KEY", ' . var_export( $cry_const, true ) . ' ); require ' . var_export( ABSPATH . 'wp-load.php', true ) . '; class_exists( "Perdita_Crypto" ) || require ' . var_export( PERDITA_CORE_DIR . 'inc/class-perdita-crypto.php', true ) . '; $v = Perdita_Crypto::encrypt( "c" ); $raw = base64_decode( substr( $v, 5 ) ); echo "c" === sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), base64_decode( PERDITA_SECRET_KEY ) ) && "hunter2" === Perdita_Crypto::decrypt_strict( ' . var_export( $cry_a, true ) . ' ) ? "ok" : "bad";';
	$cry_run   = proc_open( array( PHP_BINARY, '-r', $cry_code ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $cry_pipes );
	$cry_out   = stream_get_contents( $cry_pipes[1] );
	proc_close( $cry_run );
	$ok( 'ok' === substr( $cry_out, -2 ), "crypto: PERDITA_SECRET_KEY $cry_how its padding encrypts, and values from before it still read" );
}

if ( is_file( PERDITA_CORE_DIR . 'inc/class-perdita-crypto-upgrade.php' ) ) {
	require_once PERDITA_CORE_DIR . 'inc/class-perdita-crypto-upgrade.php';
	include PERDITA_CORE_DIR . 'inc/class-perdita-crypto-upgrade.php';
	$ok( true, 'crypto upgrade: a second copy of the file loads without an error' );
	$cry_salt = substr( hash( 'sha256', 'perdita-crypto|' . wp_salt( 'secure_auth' ), true ), 0, 32 );
	$cry_done = get_option( 'perdita_crypto_upgraded_token' );
	delete_option( 'perdita_crypto_upgraded_token' );
	delete_network_option( $cry_net, 'perdita_secret_token' );
	update_option( 'perdita_zz_flat', $cry_with( 'flat', $cry_salt ) );
	update_option( 'perdita_zz_deep', array( 'n' => 5, 'on' => true, 'a' => array( 'key' => $cry_with( 'dëep "quote"', $cry_salt ), 'text' => 'mentions psx1: only' ) ) );
	update_option( 'perdita_zz_lost', $cry_with( 'lost', random_bytes( 32 ) ) );
	update_option( 'perdita_zz_plain', array( 'x' => 1 ) );
	$cry_user = wp_insert_user( array( 'user_login' => 'cry' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password() ) );
	update_user_meta( $cry_user, '_perdita_2fa_secret', $cry_with( 'totp', $cry_salt ) );
	$cry_lost = get_option( 'perdita_zz_lost' );
	add_filter( 'perdita_crypto_old_keys', array( 'Perdita_Crypto_Upgrade', 'old_keys' ) );
	$ok( 'flat' === Perdita_Crypto::decrypt_strict( get_option( 'perdita_zz_flat' ) ), 'crypto upgrade: before the pass, an old value already reads' );
	Perdita_Crypto_Upgrade::run();
	remove_filter( 'perdita_crypto_old_keys', array( 'Perdita_Crypto_Upgrade', 'old_keys' ) );
	$cry_deep = get_option( 'perdita_zz_deep' );
	$ok( 'flat' === Perdita_Crypto::decrypt_strict( get_option( 'perdita_zz_flat' ) ), 'crypto upgrade: after the pass, a plain option reads with the new key alone' );
	$ok( 'dëep "quote"' === Perdita_Crypto::decrypt_strict( $cry_deep['a']['key'] ) && 5 === $cry_deep['n'] && true === $cry_deep['on'] && 'mentions psx1: only' === $cry_deep['a']['text'], 'crypto upgrade: so does a secret inside a settings array, and the rest of the array is unchanged' );
	$ok( 'totp' === Perdita_Crypto::decrypt_strict( get_user_meta( $cry_user, '_perdita_2fa_secret', true ) ), 'crypto upgrade: so does a two-factor secret' );
	$ok( get_option( 'perdita_zz_lost' ) === $cry_lost, 'crypto upgrade: a value no key opens stays as it was' );
	$ok( '1' === get_option( 'perdita_crypto_upgraded_token' ), 'crypto upgrade: the pass runs once' );
	foreach ( array( 'flat', 'deep', 'lost', 'plain' ) as $cry_n ) {
		delete_option( 'perdita_zz_' . $cry_n );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	is_multisite() ? wpmu_delete_user( $cry_user ) : wp_delete_user( $cry_user );
	false === $cry_done ? delete_option( 'perdita_crypto_upgraded_token' ) : update_option( 'perdita_crypto_upgraded_token', $cry_done );

	/* ---------- the self-hosted clean-up ---------- */

	$leg_up    = trailingslashit( wp_get_upload_dir()['basedir'] );
	$leg_done  = get_option( 'perdita_core_legacy_done' );
	$leg_pro   = class_exists( 'Perdita_Pro_Cache_Dropin' ) || class_exists( 'Perdita_Pro_Early_Firewall' );
	$leg_paths = array( WP_CONTENT_DIR . '/advanced-cache.php', WPMU_PLUGIN_DIR . '/0-perdita-firewall.php', WP_CONTENT_DIR . '/perdita-firewall-bootstrap.php', ABSPATH . '.user.ini' );
	if ( $leg_pro || array_filter( $leg_paths, 'file_exists' ) ) {
		echo "SKIP  legacy clean-up: Perdita Pro or its files are here\n";
	} else {
		delete_option( 'perdita_core_legacy_done' );
		$leg_mu = is_dir( WPMU_PLUGIN_DIR );
		wp_mkdir_p( WPMU_PLUGIN_DIR );
		wp_mkdir_p( $leg_up . 'perdita-backups' );
		wp_mkdir_p( $leg_up . 'perdita-cache/sub' );
		wp_mkdir_p( WP_CONTENT_DIR . '/perdita-firewall/log' );
		file_put_contents( $leg_up . 'perdita-backups/zz-legacy.sql.gz', 'dump' );
		file_put_contents( $leg_up . 'perdita-cache/early-serve.on', '{}' );
		file_put_contents( $leg_up . 'perdita-cache/sub/a.html', 'x' );
		file_put_contents( $leg_paths[0], "<?php\n// Perdita Cache early-serve drop-in v6.\nreturn;\n" );
		file_put_contents( $leg_paths[1], "<?php\n/* Plugin Name: Perdita Firewall */\n" );
		file_put_contents( $leg_paths[2], "<?php\n/* Perdita Firewall */\nreturn;\n" );
		file_put_contents( $leg_paths[3], "memory_limit = 256M\n; BEGIN Perdita Firewall\nauto_prepend_file = '" . $leg_paths[2] . "'\n; END Perdita Firewall\n" );
		file_put_contents( WP_CONTENT_DIR . '/perdita-firewall/config.php', "<?php\nreturn array();\n" );
		Perdita_Core_Legacy::run();
		$leg_new = Perdita_Core::data_dir( 'backups' ) . 'zz-legacy.sql.gz';
		$ok( is_file( $leg_new ) && ! file_exists( $leg_up . 'perdita-backups/zz-legacy.sql.gz' ), 'legacy: an old backup moves to the new folder' );
		$ok( ! file_exists( $leg_up . 'perdita-cache' ) && ! file_exists( $leg_paths[0] ), 'legacy: the old cache folder and the drop-in are gone' );
		$ok( ! file_exists( $leg_paths[1] ) && ! file_exists( WP_CONTENT_DIR . '/perdita-firewall' ), 'legacy: the must-use loader and the old config folder are gone' );
		$ok( "memory_limit = 256M\n" === file_get_contents( $leg_paths[3] ), 'legacy: .user.ini loses the block and keeps the owner\'s line' );
		$ok( is_file( $leg_paths[2] ) && (int) wp_next_scheduled( 'perdita_core_legacy_finish' ) >= time() + HOUR_IN_SECONDS, 'legacy: the bootstrap stays until PHP forgets the prepend line' );
		Perdita_Core_Legacy::finish();
		$ok( ! file_exists( $leg_paths[2] ), 'legacy: then cron deletes the bootstrap' );
		file_put_contents( $leg_paths[0], "<?php\n// Another cache.\n" );
		delete_option( 'perdita_core_legacy_done' );
		Perdita_Core_Legacy::run();
		$ok( is_file( $leg_paths[0] ), 'legacy: another plugin\'s drop-in stays' );
		foreach ( array_merge( $leg_paths, array( $leg_new ) ) as $leg_p ) {
			if ( file_exists( $leg_p ) ) {
				unlink( $leg_p );
			}
		}
		if ( ! $leg_mu ) {
			@rmdir( WPMU_PLUGIN_DIR );
		}
		wp_unschedule_hook( 'perdita_core_legacy_finish' );
	}
	false === $leg_done ? delete_option( 'perdita_core_legacy_done' ) : update_option( 'perdita_core_legacy_done', $leg_done );
}

false === $cry_was ? delete_network_option( $cry_net, 'perdita_secret_token' ) : update_network_option( $cry_net, 'perdita_secret_token', $cry_was );
if ( $cry_old ) {
	$GLOBALS['wp_filter']['perdita_crypto_old_keys'] = $cry_old;
}
