<?php
/**
 * One-time clean-up for sites that ran a self-hosted Perdita Core before
 * 0.19.44. bin/build-release.sh leaves this file, and the call that loads it,
 * out of the wordpress.org zip: no site ever installed an older version from
 * there.
 *
 * run() works once per site, on the first request, and records that in the
 * DONE option. What it does:
 *
 *   uploads/perdita-backups/  moves to uploads/perdita-core/backups/
 *   uploads/perdita-cache/    goes away. The new cache fills on its own. With
 *                             its early-serve.on file gone, an old drop-in
 *                             hands every request to WordPress.
 *   advanced-cache.php        goes away, when Perdita wrote it and Perdita Pro
 *                             isn't here to take it over
 *   the early firewall        the must-use plugin, the .user.ini or .htaccess
 *                             block, the config, and the log go away, unless
 *                             Perdita Pro is here to take them over. Core's
 *                             own firewall already checks every request.
 *
 * The old prepend bootstrap stays for an hour longer. PHP caches .user.ini,
 * and a prepend file that went missing stops every request. Without Core's old
 * engine file the bootstrap returns at once.
 *
 * We leave the WP_CACHE line in wp-config.php. WordPress ignores the constant
 * when no advanced-cache.php exists.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Core_Legacy {

	/**
	 * Option that says this site is done.
	 */
	const DONE = 'perdita_core_legacy_done';

	/**
	 * Cron event that deletes the old prepend bootstrap.
	 */
	const FINISH = 'perdita_core_legacy_finish';

	/**
	 * Hook run(). perdita-core.php calls this on every request.
	 */
	public static function init() {
		require_once __DIR__ . '/class-perdita-crypto-upgrade.php';
		Perdita_Crypto_Upgrade::init();
		add_action( self::FINISH, array( __CLASS__, 'finish' ) );
		if ( ! get_option( self::DONE ) ) {
			add_action( 'init', array( __CLASS__, 'run' ), 0 );
		}
	}

	/**
	 * Do the clean-up, once.
	 */
	public static function run() {
		if ( ! add_option( self::DONE, (string) time(), '', true ) ) {
			return; // Another request has it.
		}
		$up  = wp_upload_dir( null, false );
		$old = trailingslashit( wp_normalize_path( (string) $up['basedir'] ) );
		self::move_folder( $old . 'perdita-backups', Perdita_Core::data_dir( 'backups' ) );
		wp_delete_file( $old . 'perdita-cache/early-serve.on' );
		self::delete_folder( $old . 'perdita-cache' );
		if ( ! class_exists( 'Perdita_Pro_Cache_Dropin' ) ) {
			self::delete_ours( WP_CONTENT_DIR . '/advanced-cache.php', 'Perdita Cache early-serve drop-in' );
		}
		if ( ! class_exists( 'Perdita_Pro_Early_Firewall' ) && ( ! is_multisite() || is_main_site() ) ) {
			self::retire_firewall();
		}
	}

	/**
	 * Take out the early firewall's files and options.
	 */
	private static function retire_firewall() {
		self::delete_ours( WPMU_PLUGIN_DIR . '/0-perdita-firewall.php', 'Perdita Firewall' );
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$gone = true;
		foreach ( array_unique( array( get_home_path(), ABSPATH ) ) as $root ) {
			$gone = self::cut_block( trailingslashit( $root ) . '.user.ini', ';' ) && $gone;
			$gone = self::cut_block( trailingslashit( $root ) . '.htaccess', '#' ) && $gone;
		}
		self::delete_folder( WP_CONTENT_DIR . '/perdita-firewall' );
		foreach ( array( 'perdita_firewall_key', 'perdita_firewall_loader_state' ) as $name ) {
			delete_option( $name );
		}
		wp_unschedule_hook( 'perdita_firewall_recompile' );
		if ( $gone && is_file( self::bootstrap() ) ) {
			wp_schedule_single_event( time() + max( HOUR_IN_SECONDS, (int) ini_get( 'user_ini.cache_ttl' ) ) + 60, self::FINISH );
		}
	}

	/**
	 * Cron: delete the old bootstrap, unless this request's own PHP settings
	 * or a .user.ini still name it.
	 */
	public static function finish() {
		$text = is_file( ABSPATH . '.user.ini' ) ? (string) file_get_contents( ABSPATH . '.user.ini' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		if ( false === strpos( $text . ini_get( 'auto_prepend_file' ), basename( self::bootstrap() ) ) ) {
			self::delete_ours( self::bootstrap(), 'Perdita Firewall' );
		}
	}

	/**
	 * @return string The bootstrap Core wrote up to 0.19.43.
	 */
	private static function bootstrap() {
		return WP_CONTENT_DIR . '/perdita-firewall-bootstrap.php';
	}

	/**
	 * Delete a file, when Perdita's marker is in its first lines.
	 *
	 * @param string $path   File.
	 * @param string $marker Marker.
	 */
	private static function delete_ours( $path, $marker ) {
		if ( is_file( $path ) && false !== strpos( (string) file_get_contents( $path, false, null, 0, 4096 ), $marker ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			wp_delete_file( $path );
		}
	}

	/**
	 * Cut the old firewall block out of a file.
	 *
	 * @param string $path File.
	 * @param string $c    Comment sign.
	 * @return bool Whether the block is gone.
	 */
	private static function cut_block( $path, $c ) {
		$text = is_file( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$new  = (string) preg_replace( '/^' . $c . ' BEGIN Perdita Firewall$.*?^' . $c . ' END Perdita Firewall\r?$\n?/ms', '', $text );
		if ( '' === $new && '' !== $text && ';' === $c ) {
			wp_delete_file( $path );
			return ! is_file( $path );
		}
		return $new === $text || false !== file_put_contents( $path, $new, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- taking our own block out.
	}

	/**
	 * Delete a folder of ours under uploads or wp-content.
	 *
	 * @param string $dir Folder.
	 */
	private static function delete_folder( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		foreach ( array_diff( (array) scandir( $dir ), array( '.', '..' ) ) as $name ) {
			$path = $dir . '/' . $name;
			is_dir( $path ) && ! is_link( $path ) ? self::delete_folder( $path ) : wp_delete_file( $path );
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own empty folder.
	}

	/**
	 * Move one of the old upload folders to its new place. Skips a folder
	 * that isn't there, and never overwrites one that is.
	 *
	 * @param string $from Old folder.
	 * @param string $to   New folder.
	 * @return bool Whether the old folder is gone.
	 */
	public static function move_folder( $from, $to ) {
		$from = untrailingslashit( $from );
		$to   = untrailingslashit( $to );
		if ( ! is_dir( $from ) || is_link( $from ) ) {
			return true;
		}
		wp_mkdir_p( $to );
		foreach ( (array) scandir( $from ) as $name ) {
			if ( '.' === $name || '..' === $name || file_exists( $to . '/' . $name ) ) {
				continue;
			}
			rename( $from . '/' . $name, $to . '/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- one disk, whole files.
		}
		foreach ( array( '.htaccess', 'index.html', 'index.php', 'web.config' ) as $guard ) {
			if ( is_file( $to . '/' . $guard ) && is_file( $from . '/' . $guard ) ) {
				wp_delete_file( $from . '/' . $guard );
			}
		}
		return ! array_diff( (array) scandir( $from ), array( '.', '..' ) ) && rmdir( $from ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty folder of ours.
	}
}
