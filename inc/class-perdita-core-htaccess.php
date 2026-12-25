<?php
/**
 * Marked blocks in .htaccess files.
 *
 * Every rule this plugin adds sits between its own "# BEGIN" and "# END"
 * lines. put() writes a block with insert_with_markers(), and remove() takes
 * out that block and nothing else. When PHP can't change the file, the
 * Plugins screen shows the lines to delete by hand (see plugins_notice()).
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Core_Htaccess {

	/**
	 * Every marker this plugin writes.
	 */
	const ROOT_MARKERS    = array( 'Perdita Cache', 'Perdita LiteSpeed' );
	const UPLOADS_MARKERS = array( 'Perdita Security' );

	/**
	 * The site's .htaccess, next to the front page's index.php.
	 *
	 * @return string
	 */
	public static function root_file() {
		/**
		 * Filters the .htaccess with Perdita's browser cache and LiteSpeed
		 * rules.
		 *
		 * @param string $path Path.
		 */
		return (string) apply_filters( 'perdita_core_htaccess_path', Perdita_Core::site_root() . '.htaccess' );
	}

	/**
	 * Whether PHP can change the file, or create it.
	 *
	 * @param string $file Path.
	 * @return bool
	 */
	public static function writable( $file ) {
		return '' !== $file && wp_is_writable( is_file( $file ) ? $file : dirname( $file ) );
	}

	/**
	 * Write one block. Everything outside the markers stays as it is.
	 *
	 * @param string   $file   Path.
	 * @param string   $marker Marker.
	 * @param string[] $lines  Rules.
	 * @return bool
	 */
	public static function put( $file, $marker, array $lines ) {
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		return self::writable( $file ) && insert_with_markers( $file, $marker, $lines );
	}

	/**
	 * One block as it stands in the file now, or ''.
	 *
	 * @param string $file   Path.
	 * @param string $marker Marker.
	 * @return string
	 */
	public static function block( $file, $marker ) {
		$text = is_file( $file ) && is_readable( $file ) ? implode( '', (array) file( $file ) ) : '';
		return preg_match( self::pattern( $marker ), $text, $found ) ? rtrim( $found[0] ) : '';
	}

	/**
	 * Take one block out.
	 *
	 * @param string $file   Path.
	 * @param string $marker Marker.
	 * @return bool Whether the block is gone.
	 */
	public static function remove( $file, $marker ) {
		if ( '' === self::block( $file, $marker ) ) {
			return true;
		}
		if ( ! wp_is_writable( $file ) ) {
			return false;
		}
		$had  = implode( '', (array) file( $file ) );
		$text = preg_replace( self::pattern( $marker ), '', $had );
		if ( ! is_string( $text ) ) {
			return false;
		}
		// insert_with_markers() puts an empty line above a block it adds at
		// the end of a file, so that line goes with the block.
		if ( 0 === strpos( $had, $text ) && "\n\n" === substr( $text, -2 ) ) {
			$text = substr( $text, 0, -1 );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$direct = new WP_Filesystem_Direct( null );
		return $direct->put_contents( $file, $text, fileperms( $file ) & 0777 );
	}

	/**
	 * Matches one whole block and the line break after it. A BEGIN line with
	 * no END line never matches, so the lines under it stay.
	 *
	 * @param string $marker Marker.
	 * @return string
	 */
	private static function pattern( $marker ) {
		$name = preg_quote( $marker, '/' );
		return '/^[ \t]*# BEGIN ' . $name . '[ \t]*\r?\n(?:(?!# BEGIN ' . $name . ').)*?^[ \t]*# END ' . $name . '[ \t]*(?:\r?\n|\z)/ms';
	}

	/**
	 * Perdita's blocks in files PHP can't change.
	 *
	 * @return array<string,string> File path => the lines to delete.
	 */
	public static function stuck() {
		$out     = array();
		$uploads = wp_get_upload_dir();
		$files   = array(
			self::root_file()                                    => self::ROOT_MARKERS,
			trailingslashit( $uploads['basedir'] ) . '.htaccess' => self::UPLOADS_MARKERS,
		);
		foreach ( $files as $file => $markers ) {
			$blocks = array_filter( array_map( static fn( $marker ) => self::block( $file, $marker ), $markers ) );
			if ( $blocks && ! wp_is_writable( $file ) ) {
				$out[ $file ] = implode( "\n\n", $blocks );
			}
		}
		return $out;
	}

	/**
	 * On the Plugins screen, where people deactivate: the lines Perdita can't
	 * take out by itself.
	 */
	public static function plugins_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->base || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		foreach ( self::stuck() as $file => $lines ) {
			echo '<div class="notice notice-warning"><p>';
			/* translators: %s: file path. */
			echo esc_html( sprintf( __( 'Perdita Core can\'t change %s on this server. If you deactivate Perdita Core, delete these lines from that file:', 'perdita-core' ), $file ) );
			echo '</p><pre>' . esc_html( $lines ) . '</pre></div>';
		}
	}
}
