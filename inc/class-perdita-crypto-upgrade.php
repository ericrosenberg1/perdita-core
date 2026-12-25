<?php
/**
 * Moves secrets saved before 0.19.44 to the key Perdita_Crypto uses now.
 *
 * Up to 0.19.43, Perdita_Crypto took its key from the wp-config.php salts.
 * It now has a random key of its own. This file gives Perdita_Crypto the old
 * key to read with, through its perdita_crypto_old_keys filter, and on the
 * first admin, cron, or CLI request it saves every old value again with the
 * new key.
 *
 * The self-hosted theme, the self-hosted Perdita Core, and Perdita Pro each
 * carry this same file, so any one of them can update first. Each one reads
 * old values from its first request on. The pass over the database waits for
 * a Perdita_Crypto that has reencrypt(), since an older theme may load its own
 * copy of the class, and that copy knows the old key only.
 *
 * The old key stays available after the pass: a database restored from an
 * older backup has old values in it, and has no DONE option.
 *
 * GOING BACK to 0.19.43 or earlier after the pass: that version can't read the
 * new values, so the owner enters each secret again.
 *
 * bin/build-release.sh leaves this file out of the wordpress.org zips.
 *
 * @package Perdita
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'Perdita_Crypto_Upgrade' ) ) {
	return;
}

class Perdita_Crypto_Upgrade {

	/**
	 * Option that says this site's values are done.
	 */
	const DONE = 'perdita_crypto_upgraded_token';

	/**
	 * User meta with an encrypted value (Pro's two-factor secrets).
	 */
	const USER_META = array( '_perdita_2fa_secret', '_perdita_2fa_pending_secret' );

	/**
	 * Hook both halves.
	 */
	public static function init() {
		add_filter( 'perdita_crypto_old_keys', array( __CLASS__, 'old_keys' ) );
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', array( __CLASS__, 'run' ), 1 );
		}
	}

	/**
	 * perdita_crypto_old_keys callback.
	 *
	 * @param string[] $keys Keys, 32 raw bytes each.
	 * @return string[]
	 */
	public static function old_keys( $keys ) {
		$keys   = is_array( $keys ) ? $keys : array();
		$keys[] = substr( hash( 'sha256', 'perdita-crypto|' . wp_salt( 'secure_auth' ), true ), 0, 32 );
		return $keys;
	}

	/**
	 * Save every old value on this site again with the current key, once.
	 */
	public static function run() {
		if ( get_option( self::DONE ) || ! class_exists( 'Perdita_Crypto' ) || ! method_exists( 'Perdita_Crypto', 'reencrypt' ) ) {
			return;
		}
		global $wpdb;
		$like = '%' . $wpdb->esc_like( Perdita_Crypto::PREFIX ) . '%';
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT option_id AS id, option_name AS name, option_value AS value FROM %i WHERE option_name LIKE %s AND option_value LIKE %s', $wpdb->options, $wpdb->esc_like( 'perdita' ) . '%', $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one pass over raw values.
		foreach ( (array) $rows as $row ) {
			if ( self::save( $wpdb->options, 'option_value', 'option_id', $row ) ) {
				wp_cache_delete( $row->name, 'options' );
			}
		}
		wp_cache_delete( 'alloptions', 'options' );
		foreach ( self::USER_META as $meta_key ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT umeta_id AS id, user_id AS name, meta_value AS value FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->usermeta, $meta_key, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one pass over raw values.
			foreach ( (array) $rows as $row ) {
				if ( self::save( $wpdb->usermeta, 'meta_value', 'umeta_id', $row ) ) {
					wp_cache_delete( $row->name, 'user_meta' );
				}
			}
		}
		update_option( self::DONE, '1', true );
	}

	/**
	 * Save one row again. The WHERE clause names the value this read, so a
	 * settings save in the same moment wins, and that save used the new key.
	 *
	 * @param string $table  Table.
	 * @param string $column Value column.
	 * @param string $id     Id column.
	 * @param object $row    id and value.
	 * @return bool Whether the row changed.
	 */
	private static function save( $table, $column, $id, $row ) {
		global $wpdb;
		$old = $row->value;
		if ( is_serialized( $old ) ) {
			$data = unserialize( trim( $old ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress's own option format, no classes.
			if ( ! is_array( $data ) || false !== strpos( print_r( $data, true ), '__PHP_Incomplete_Class' ) ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- a check, not output.
				return false;
			}
			$new = serialize( self::walk( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress's own option format.
		} else {
			$new = self::walk( $old );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- compare and save in one statement.
		return $new !== $old && 0 < (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE %i = %d AND %i = %s', $table, $column, $new, $id, $row->id, $column, $old ) );
	}

	/**
	 * Re-encrypt every encrypted string in a value.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function walk( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'walk' ), $value );
		}
		return is_string( $value ) && Perdita_Crypto::is_encrypted( $value ) ? Perdita_Crypto::reencrypt( $value ) : $value;
	}
}
