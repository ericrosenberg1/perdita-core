<?php
/**
 * One-time clean-up for sites that ran a self-hosted Perdita Core before
 * 0.19.44. bin/build-release.sh leaves this file, and the call that loads it,
 * out of the wordpress.org zip: no site ever installed an older version from
 * there.
 *
 * run() works once per site and records that in the DONE option.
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
