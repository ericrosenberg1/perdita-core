<?php
/**
 * What a page cache plugin can leave behind once it's deactivated, and what
 * the owner deletes by hand. This class only reads.
 *
 * Two things, each only when it provably belongs to that plugin:
 *   - advanced-cache.php in the content folder carrying that plugin's own
 *     signature.
 *   - a block in .htaccess between that plugin's own BEGIN and END markers.
 *
 * Each item is array( id, label, detail, line ): label is the file, relative
 * to the site, detail says what the owner does, and line holds the exact
 * marker lines to look for, or ''.
 *
 * Nothing here runs while the plugin is active.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Switch_Leftovers {

	/**
	 * Leftovers for a caching source.
	 *
	 * @param Perdita_Switch_Source $source     Source.
	 * @param string[]              $signatures Text that marks its advanced-cache.php.
	 * @param string[]              $markers    Its .htaccess marker names.
	 * @return array[] id, label, detail, line.
	 */
	public static function find( Perdita_Switch_Source $source, array $signatures, array $markers ) {
		$det = $source->detect();
		if ( $det['active'] ) {
			return array();
		}
		$out = array();
		if ( self::dropin_is( $signatures ) ) {
			$out[] = array(
				'id'     => 'dropin',
				'label'  => self::relative_path( self::dropin_path() ),
				/* translators: %s: plugin name. */
				'detail' => sprintf( __( 'You have this file from %s. If you no longer use that plugin, delete the file yourself with your host\'s file manager or over SFTP.', 'perdita-core' ), $source->label() ),
				'line'   => '',
			);
		}
		$htaccess = self::htaccess_path();
		$lines    = '' !== $htaccess && is_readable( $htaccess ) ? array_map( 'trim', (array) file( $htaccess, FILE_IGNORE_NEW_LINES ) ) : array();
		foreach ( $markers as $marker ) {
			$begin = '# BEGIN ' . $marker;
			if ( ! in_array( $begin, $lines, true ) ) {
				continue;
			}
			// A plugin that cleans up on deactivation leaves its markers
			// and comment lines behind with no rule between them.
			$out[] = array(
				'id'     => 'htaccess:' . $marker,
				'label'  => self::relative_path( $htaccess ),
				'detail' => self::block_is_empty( $lines, $marker )
					/* translators: %s: plugin name. */
					? sprintf( __( 'You have an empty block from %s in this file. To tidy up, delete the two lines below and everything between them.', 'perdita-core' ), $source->label() )
					/* translators: %s: plugin name. */
					: sprintf( __( 'You have rules from %s in this file, and visitors can keep getting that plugin\'s old cached files. Delete the two lines below and everything between them.', 'perdita-core' ), $source->label() ),
				'line'   => $begin . "\n# END " . $marker,
			);
		}
		return $out;
	}

	/**
	 * Whether every block of this marker is closed and holds only comments
	 * and blank lines.
	 *
	 * @param string[] $lines  Trimmed lines of the file.
	 * @param string   $marker Marker name.
	 * @return bool
	 */
	private static function block_is_empty( array $lines, $marker ) {
		$inside = false;
		foreach ( $lines as $line ) {
			if ( '# BEGIN ' . $marker === $line ) {
				$inside = true;
			} elseif ( '# END ' . $marker === $line ) {
				$inside = false;
			} elseif ( $inside && '' !== $line && '#' !== $line[0] ) {
				return false;
			}
		}
		return ! $inside;
	}

	/**
	 * A path as the owner would find it, relative to the site's folder when
	 * it sits under that folder.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function relative_path( $path ) {
		$path = wp_normalize_path( (string) $path );
		$root = Perdita_Core::site_root();
		return 0 === strpos( $path, $root ) ? substr( $path, strlen( $root ) ) : $path;
	}

	/**
	 * Whether advanced-cache.php carries one of these signatures.
	 *
	 * @param string[] $signatures Signatures.
	 * @return bool
	 */
	public static function dropin_is( array $signatures ) {
		$path = self::dropin_path();
		if ( ! $signatures || ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, only read.
		foreach ( $signatures as $sig ) {
			if ( '' !== $sig && false !== stripos( $head, $sig ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return string advanced-cache.php in the content folder, only read here.
	 */
	public static function dropin_path() {
		return trailingslashit( WP_CONTENT_DIR ) . 'advanced-cache.php';
	}

	/**
	 * The site's .htaccess path, or ''.
	 *
	 * @return string
	 */
	public static function htaccess_path() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		/**
		 * Filters the .htaccess file Switch to Perdita reads.
		 *
		 * @param string $path Path.
		 */
		$path = (string) apply_filters( 'perdita_switch_htaccess_path', trailingslashit( get_home_path() ) . '.htaccess' );
		return '' !== $path && is_file( $path ) ? $path : '';
	}
}
