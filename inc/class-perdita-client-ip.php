<?php
/**
 * The visitor's IP address for rate limits, lockouts and logs.
 *
 * REMOTE_ADDR is the address that connected to the web server. Behind
 * Cloudflare that's a Cloudflare edge, shared by thousands of visitors, so a
 * login lockout keyed on it locked out everyone on that edge and let an
 * attacker spread across edges never trip it. Cloudflare sends the real
 * address in CF-Connecting-IP. That header is only believed when the
 * connection itself came from one of Cloudflare's published ranges, because
 * anyone can send the header straight to the origin.
 *
 * Behind a proxy on the same server or network (Varnish, nginx, a load
 * balancer), REMOTE_ADDR is that proxy's loopback or private address for
 * every visitor. With the owner's "Trust my proxy" setting on (the
 * trust_proxy key of perdita_security_settings, off by default), a request
 * from a trusted proxy address takes the right-most X-Forwarded-For entry
 * that isn't a trusted proxy too, never the left-most one, which a visitor
 * can write. Perdita_Firewall::client_ip() keeps the same rule before
 * WordPress loads, from the compiled config, and a test compares the two.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Client_IP {

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/),
	 * checked 2026-10-21. Filter perdita_cloudflare_ip_ranges to update them
	 * without a release.
	 *
	 * @return string[] CIDR blocks.
	 */
	public static function cloudflare_ranges() {
		$ranges = array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		);
		/**
		 * Cloudflare edge ranges whose CF-Connecting-IP header is trusted.
		 *
		 * @param string[] $ranges CIDR blocks.
		 */
		return array_values( array_filter( (array) apply_filters( 'perdita_cloudflare_ip_ranges', $ranges ), 'is_string' ) );
	}

	/**
	 * Whether an address falls inside a CIDR block. IPv4 and IPv6.
	 *
	 * @param string $ip   Address.
	 * @param string $cidr Block such as 162.158.0.0/15.
	 * @return bool
	 */
	public static function in_range( $ip, $cidr ) {
		$parts = explode( '/', (string) $cidr, 2 );
		$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a malformed range just doesn't match.
		$addr  = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a malformed address just doesn't match.
		if ( false === $net || false === $addr || strlen( $net ) !== strlen( $addr ) ) {
			return false;
		}
		$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
		$full = intdiv( $bits, 8 );
		if ( substr( $net, 0, $full ) !== substr( $addr, 0, $full ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rest ) ) & 0xff );
		return ( $net[ $full ] & $mask ) === ( $addr[ $full ] & $mask );
	}

	/**
	 * The visitor address Cloudflare reported, when this connection really
	 * came from Cloudflare. Empty otherwise.
	 *
	 * @return string
	 */
	public static function from_cloudflare() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
		// header_text() keeps the firewall's verdict on a bad byte, and
		// filter_var() below rejects anything but an address.
		$header = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && is_string( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( sanitize_text_field( filter_var( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ), FILTER_CALLBACK, self::HEADER_FILTER ) ) ) : '';
		if ( '' === $remote || '' === $header || false === filter_var( $header, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		foreach ( self::cloudflare_ranges() as $cidr ) {
			if ( self::in_range( $remote, $cidr ) ) {
				return $header;
			}
		}
		return '';
	}

	/**
	 * The best address for this visitor: Cloudflare's report when it's
	 * verified, then the address a trusted proxy reported (with Trust my
	 * proxy on), else REMOTE_ADDR.
	 *
	 * @return string
	 */
	public static function get() {
		$cf = self::from_cloudflare();
		if ( '' !== $cf ) {
			return $cf;
		}
		$proxied = self::from_proxy();
		if ( '' !== $proxied ) {
			return $proxied;
		}
		return isset( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
	}

	/**
	 * One visitor's address for a counter. An IPv6 visitor usually has a
	 * whole /64, so every address in it shares one counter. An IPv4-mapped
	 * address counts as its IPv4 address.
	 *
	 * @param string $ip Address.
	 * @return string The IPv4 address, the /64, or the input when it isn't an address.
	 */
	public static function bucket( $ip ) {
		$ip     = trim( (string) $ip );
		$packed = false !== strpos( $ip, ':' ) ? @inet_pton( $ip ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- anything that isn't an address keeps its raw text.
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}
		return bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
	}

	/**
	 * Whether this request came through a proxy Perdita can't identify, so
	 * get() may be the same address for every visitor. A counter keyed on
	 * the address needs a much higher limit then. Reads only whether a
	 * header is there, never its value.
	 *
	 * @return bool
	 */
	public static function behind_unknown_proxy() {
		if ( '' !== self::from_cloudflare() || '' !== self::from_proxy() ) {
			return false;
		}
		return ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) || ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- presence check only.
	}

	/**
	 * Most X-Forwarded-For entries Perdita reads, from the right.
	 */
	const MAX_HOPS = 32;

	/**
	 * filter_var() options that run header_text() on an address header
	 * before sanitize_text_field() sees it.
	 */
	const HEADER_FILTER = array( 'options' => array( __CLASS__, 'header_text' ) );

	/**
	 * Loopback and private ranges, where a proxy on this server or its
	 * network connects from. Filter perdita_trusted_proxy_ranges to add a
	 * host's own proxy or load balancer ranges. The firewall config compiles
	 * the filtered list.
	 *
	 * @return string[] CIDR blocks.
	 */
	public static function proxy_ranges() {
		$ranges = array(
			'127.0.0.0/8',
			'10.0.0.0/8',
			'172.16.0.0/12',
			'192.168.0.0/16',
			'::1/128',
			'fc00::/7',
			'::ffff:127.0.0.0/104',
			'::ffff:10.0.0.0/104',
			'::ffff:172.16.0.0/108',
			'::ffff:192.168.0.0/112',
		);
		/**
		 * Proxy addresses whose X-Forwarded-For Perdita reads while Trust my
		 * proxy is on.
		 *
		 * @param string[] $ranges CIDR blocks.
		 */
		return array_values( array_filter( (array) apply_filters( 'perdita_trusted_proxy_ranges', $ranges ), 'is_string' ) );
	}

	/**
	 * Whether the owner turned on Trust my proxy.
	 *
	 * @return bool
	 */
	public static function trust_proxy() {
		$settings = get_option( 'perdita_security_settings', array() );
		return is_array( $settings ) && ! empty( $settings['trust_proxy'] );
	}

	/**
	 * Whether an address falls inside any of the blocks.
	 *
	 * @param string   $ip    Address.
	 * @param string[] $cidrs CIDR blocks.
	 * @return bool
	 */
	public static function in_any( $ip, array $cidrs ) {
		foreach ( $cidrs as $cidr ) {
			if ( self::in_range( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One X-Forwarded-For entry as a bare address: "203.0.113.7",
	 * "203.0.113.7:4431", "[2001:db8::7]" and "[2001:db8::7]:443" all give
	 * the address. Anything else gives ''.
	 *
	 * @param string $hop Entry.
	 * @return string
	 */
	public static function hop( $hop ) {
		$hop = trim( (string) $hop );
		if ( preg_match( '/^\[([0-9A-Fa-f:.]+)\](?::\d{1,5})?$/', $hop, $m ) || preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/', $hop, $m ) ) {
			$hop = $m[1];
		}
		return false !== filter_var( $hop, FILTER_VALIDATE_IP ) ? $hop : '';
	}

	/**
	 * The visitor address a trusted proxy reported. Pure PHP with no
	 * WordPress call, the rule Perdita_Firewall::client_ip() repeats.
	 *
	 * REMOTE_ADDR has to be a trusted proxy. Perdita reads X-Forwarded-For
	 * from the right, skips each trusted proxy address, and takes the first
	 * address left: the one that connected to your proxies. When that hop
	 * is a Cloudflare edge, CF-Connecting-IP names the visitor. An entry
	 * Perdita can't read stops the walk, and so does a list of nothing but
	 * proxy addresses, so the caller keeps REMOTE_ADDR.
	 *
	 * @param array    $server  $_SERVER or a copy with the same keys.
	 * @param string[] $proxies Trusted proxy CIDR blocks.
	 * @param string[] $cf      Cloudflare CIDR blocks.
	 * @return string The address, or ''.
	 */
	public static function forwarded_for( array $server, array $proxies, array $cf ) {
		$remote = isset( $server['REMOTE_ADDR'] ) ? trim( (string) $server['REMOTE_ADDR'] ) : '';
		$header = isset( $server['HTTP_X_FORWARDED_FOR'] ) ? (string) $server['HTTP_X_FORWARDED_FOR'] : '';
		if ( '' === $remote || '' === trim( $header ) || ! self::in_any( $remote, $proxies ) ) {
			return '';
		}
		$hops = array_slice( explode( ',', $header ), -self::MAX_HOPS );
		for ( $i = count( $hops ) - 1; $i >= 0; $i-- ) {
			$hop = self::hop( $hops[ $i ] );
			if ( '' === $hop ) {
				return '';
			}
			if ( self::in_any( $hop, $proxies ) ) {
				continue;
			}
			$visitor = isset( $server['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) $server['HTTP_CF_CONNECTING_IP'] ) : '';
			if ( '' !== $visitor && false !== filter_var( $visitor, FILTER_VALIDATE_IP ) && self::in_any( $hop, $cf ) ) {
				return $visitor;
			}
			return $hop;
		}
		return '';
	}

	/**
	 * The address a trusted proxy reported for this request, or '' when
	 * Trust my proxy is off or no entry qualifies.
	 *
	 * @return string
	 */
	public static function from_proxy() {
		if ( ! self::trust_proxy() ) {
			return '';
		}
		return self::forwarded_for( self::server_vars(), self::proxy_ranges(), self::cloudflare_ranges() );
	}

	/**
	 * The one address Perdita sees for every visitor, or ''. That's when
	 * REMOTE_ADDR is a loopback, private, or trusted proxy address, the
	 * request carries X-Forwarded-For, X-Real-IP, or Forwarded, and the
	 * address in use is still REMOTE_ADDR.
	 *
	 * @param string|null $chosen The address the caller uses, such as
	 *                            Perdita_Security::client_ip() after its
	 *                            filter. Defaults to get().
	 * @return string
	 */
	public static function shared_address( $chosen = null ) {
		$server = self::server_vars();
		$remote = isset( $server['REMOTE_ADDR'] ) ? trim( $server['REMOTE_ADDR'] ) : '';
		if ( '' === $remote || ! self::in_any( $remote, self::proxy_ranges() ) ) {
			return '';
		}
		if ( empty( $server['HTTP_X_FORWARDED_FOR'] ) && empty( $server['HTTP_X_REAL_IP'] ) && empty( $server['HTTP_FORWARDED'] ) ) {
			return '';
		}
		$chosen = null === $chosen ? self::get() : trim( (string) $chosen );
		return $chosen === $remote ? $remote : '';
	}

	/**
	 * Whether this request carries X-Forwarded-For, the one header Trust my
	 * proxy reads.
	 *
	 * @return bool
	 */
	public static function has_forwarded_for() {
		$server = self::server_vars();
		return ! empty( $server['HTTP_X_FORWARDED_FOR'] );
	}

	/**
	 * Whether an allowlist entry for this address would let every visitor
	 * through: a loopback address, or this request's REMOTE_ADDR when it
	 * sits in a proxy range, with or without a proxy header. A TCP balancer
	 * on a private address (an AWS NLB with IP targets, HAProxy in TCP mode)
	 * sends no header, and Perdita can't tell it from an owner on the same
	 * network. That owner can still type the address into the allowlist.
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	public static function unsafe_to_allow( $ip ) {
		$ip = trim( (string) $ip );
		if ( '' === $ip || self::in_any( $ip, array( '127.0.0.0/8', '::1/128', '::ffff:127.0.0.0/104' ) ) ) {
			return true;
		}
		$server = self::server_vars();
		$remote = isset( $server['REMOTE_ADDR'] ) ? trim( $server['REMOTE_ADDR'] ) : '';
		return $ip === $remote && self::in_any( $remote, self::proxy_ranges() );
	}

	/**
	 * The request values the proxy rules read, unslashed and run through
	 * sanitize_text_field(). header_text() goes first so one invalid UTF-8
	 * byte spoils only its own entry, the way the firewall reads it, rather
	 * than emptying the whole header. Perdita checks a header for presence
	 * only, or reads each entry through hop() or filter_var().
	 *
	 * @return array
	 */
	private static function server_vars() {
		$out = array();
		foreach ( array( 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_CF_CONNECTING_IP' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$out[ $key ] = trim( sanitize_text_field( filter_var( wp_unslash( $_SERVER[ $key ] ), FILTER_CALLBACK, self::HEADER_FILTER ) ) );
			}
		}
		return $out;
	}

	/**
	 * An address header with every byte an address never holds (non-ASCII,
	 * "<", ">", and "%") swapped for "?". sanitize_text_field() would empty
	 * the whole header over one invalid UTF-8 byte and strip tags and %XX
	 * octets, so "203.0.113.9<x>" could pass as an address the firewall
	 * refuses. A "?" keeps that entry invalid and leaves the rest as sent.
	 * The reads call it through filter_var() and HEADER_FILTER.
	 *
	 * @param string $value Unslashed header value.
	 * @return string
	 */
	public static function header_text( $value ) {
		return (string) preg_replace( '/[\x80-\xFF<>%]/', '?', (string) $value );
	}
}
