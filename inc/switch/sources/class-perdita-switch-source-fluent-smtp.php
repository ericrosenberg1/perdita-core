<?php
/**
 * FluentSMTP. Its connections are in the fluentmail-settings option, and
 * the default connection is the one Perdita imports. Perdita never decrypts
 * another plugin's secret, so when FluentSMTP encrypts the password, the
 * owner types it in.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Switch_Source_FluentSMTP extends Perdita_Switch_SMTP_Source {

	public function id() {
		return 'fluent-smtp';
	}

	public function label() {
		return 'FluentSMTP';
	}

	public function plugin_files() {
		return array( 'fluent-smtp/fluent-smtp.php' );
	}

	public function has_settings() {
		$o = get_option( 'fluentmail-settings' );
		return is_array( $o ) && ! empty( $o['connections'] );
	}

	/**
	 * Whether FluentSMTP stored this connection's secrets encrypted. It keeps
	 * use_encrypt at the top of fluentmail-settings (not under misc), and a
	 * connection can opt out with disable_encryption.
	 *
	 * @param array $o Option value.
	 * @param array $p One connection's provider_settings.
	 * @return bool
	 */
	public static function encrypts( array $o, array $p ) {
		$on = ! empty( $o['use_encrypt'] ) || ( isset( $o['misc']['use_encrypt'] ) && 'yes' === $o['misc']['use_encrypt'] );
		return $on && 'yes' !== self::val( $p, 'disable_encryption' );
	}

	public function plan() {
		$this->begin();
		$o     = self::array_option( 'fluentmail-settings' );
		$conns = isset( $o['connections'] ) && is_array( $o['connections'] ) ? $o['connections'] : array();
		if ( ! $conns ) {
			return $this->finish();
		}
		$default = isset( $o['misc']['default_connection'] ) && is_scalar( $o['misc']['default_connection'] ) ? (string) $o['misc']['default_connection'] : '';
		$conn    = isset( $conns[ $default ] ) && is_array( $conns[ $default ] ) ? $conns[ $default ] : reset( $conns );
		$p       = is_array( $conn ) && isset( $conn['provider_settings'] ) && is_array( $conn['provider_settings'] ) ? $conn['provider_settings'] : array();
		$encrypt = self::encrypts( $o, $p );

		$provider = (string) self::val( $p, 'provider' );
		$m        = array(
			'mailer'     => 'default' === $provider ? 'smtp' : $provider,
			'from_email' => self::val( $p, 'sender_email' ),
			'from_name'  => self::val( $p, 'sender_name' ),
		);
		$field = '';
		if ( 'smtp' === $provider ) {
			$m['host']       = self::val( $p, 'host' );
			$m['port']       = (int) self::val( $p, 'port', 0 );
			$m['encryption'] = self::encryption( self::val( $p, 'encryption' ) );
			$m['auth']       = 'yes' === self::val( $p, 'auth' );
			$m['username']   = self::val( $p, 'username' );
			$field           = 'password';
		} elseif ( 'sendgrid' === $provider || 'postmark' === $provider ) {
			$field = 'api_key';
		}
		if ( '' !== $field ) {
			$stored = (string) self::val( $p, $field );
			if ( 'wp_config' === self::val( $p, 'key_store' ) ) {
				$m['secret_error'] = __( 'You set this in wp-config.php for FluentSMTP. Enter the value on Perdita, Email.', 'perdita-core' );
			} elseif ( '' !== $stored ) {
				if ( $encrypt ) {
					$m['secret_error'] = __( 'FluentSMTP encrypts this password, and Perdita doesn\'t read it. Enter the password on Perdita, Email.', 'perdita-core' );
				} else {
					$m['secret'] = $stored;
				}
			}
		}
		$this->offer_mailer( $m );
		if ( count( $conns ) > 1 ) {
			/* translators: %d: number of connections. */
			$this->note( sprintf( _n( 'FluentSMTP has %d more connection. In Perdita, you send through one server, so you get the default connection only.', 'FluentSMTP has %d more connections. In Perdita, you send through one server, so you get the default connection only.', count( $conns ) - 1, 'perdita-core' ), count( $conns ) - 1 ) );
		}
		return $this->finish();
	}
}
