<?php
/**
 * Perdita Core smoke tests: visitor addresses behind a local proxy.
 *
 * Behind Varnish, nginx, or a load balancer on a loopback or private
 * address, REMOTE_ADDR is the proxy for every visitor, so five failed logins
 * from anyone locked everyone out. These cover the shared address warning,
 * the Trust my proxy setting (right-most untrusted X-Forwarded-For entry,
 * never the left-most), the firewall's early path reading the same choice
 * from its compiled config, and the Add my address handler.
 *
 * Loaded by tests/smoke.php's fragment loop. The firewall compiles into a
 * temp folder through the perdita_firewall_* path filters, and every option
 * and $_SERVER key goes back at the end.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- visitor addresses behind a proxy (tests/smoke-client-ip-proxy.php) ---\n";

require_once ABSPATH . 'wp-admin/includes/template.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-admin.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-config.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-loader.php';
if ( is_file( PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-firewall-admin.php' ) ) {
	require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-firewall-admin.php';
}

$cip_has_new = method_exists( 'Perdita_Client_IP', 'forwarded_for' ) && method_exists( 'Perdita_Client_IP', 'shared_address' );

/* ---------- save state ---------- */

$cip_opts = array( 'perdita_security_settings', Perdita_Firewall_Config::KEY_OPTION, Perdita_Firewall_Config::STATE_OPTION, Perdita_Firewall_Config::STORE_OPTION );
$cip_orig = array();
foreach ( $cip_opts as $cip_name ) {
	$cip_orig[ $cip_name ] = get_option( $cip_name, '__cip_absent__' );
}
$cip_server_keys = array( 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_CF_CONNECTING_IP' );
$cip_server_orig = array();
foreach ( $cip_server_keys as $cip_k ) {
	$cip_server_orig[ $cip_k ] = array_key_exists( $cip_k, $_SERVER ) ? $_SERVER[ $cip_k ] : '__cip_absent__';
}
$cip_user_orig  = get_current_user_id();
$cip_live_cfg   = is_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' ) ? md5_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' ) : '';
$cip_live_mu    = is_file( WP_CONTENT_DIR . '/mu-plugins/0-perdita-firewall.php' );
$cip_uploads    = wp_get_upload_dir();
$cip_uploads_ht = trailingslashit( $cip_uploads['basedir'] ) . '.htaccess';
$cip_ht_orig    = is_file( $cip_uploads_ht ) ? (string) file_get_contents( $cip_uploads_ht ) : null;

$cip_tmp = trailingslashit( get_temp_dir() ) . 'cip-smoke-' . wp_generate_password( 8, false ) . '/';
wp_mkdir_p( $cip_tmp . 'root' );
wp_mkdir_p( $cip_tmp . 'mu' );
wp_mkdir_p( $cip_tmp . 'docroot' );
$cip_filters = array(
	'perdita_firewall_base_dir'       => function () use ( $cip_tmp ) {
		return $cip_tmp . 'uploads/perdita-core/';
	},
	'perdita_firewall_sapi'           => function () {
		// A web request. The command line leaves a site's first compile to one.
		return 'cli-server';
	},
	'perdita_firewall_old_dir'        => function () use ( $cip_tmp ) {
		return $cip_tmp . 'content/perdita-firewall/';
	},
	'perdita_firewall_old_bootstrap_path' => function () use ( $cip_tmp ) {
		return $cip_tmp . 'content/perdita-firewall-bootstrap.php';
	},
	'perdita_firewall_mu_dir'         => function () use ( $cip_tmp ) {
		return $cip_tmp . 'mu';
	},
	'perdita_firewall_user_ini_path'  => function () use ( $cip_tmp ) {
		return $cip_tmp . 'root/.user.ini';
	},
	'perdita_firewall_htaccess_path'  => function () use ( $cip_tmp ) {
		return $cip_tmp . 'root/.htaccess';
	},
);
foreach ( $cip_filters as $cip_hook => $cip_cb ) {
	add_filter( $cip_hook, $cip_cb );
}

// Set the request: REMOTE_ADDR plus the headers named, every other proxy
// header gone.
$cip_req = function ( $remote, array $headers = array() ) use ( $cip_server_keys ) {
	foreach ( $cip_server_keys as $k ) {
		unset( $_SERVER[ $k ] );
	}
	$_SERVER['REMOTE_ADDR'] = $remote;
	foreach ( $headers as $k => $v ) {
		$_SERVER[ $k ] = $v;
	}
};
// Store the security settings with trust_proxy on or off.
$cip_trust = function ( $on, array $more = array() ) {
	update_option( 'perdita_security_settings', array_merge( Perdita_Security::defaults(), array( 'trust_proxy' => (bool) $on ), $more ) );
};
$cip_unhook = function ( $obj ) {
	global $wp_filter;
	foreach ( $wp_filter as $hook => $wp_hook ) {
		foreach ( $wp_hook->callbacks as $prio => $cbs ) {
			foreach ( $cbs as $cb ) {
				if ( is_array( $cb['function'] ) && $cb['function'][0] === $obj ) {
					remove_filter( $hook, $cb['function'], $prio );
				}
			}
		}
	}
};

$ok( $cip_has_new, 'proxy: Perdita_Client_IP has forwarded_for() and shared_address()' );
$ok( array_key_exists( 'trust_proxy', Perdita_Security::defaults() ) && false === Perdita_Security::defaults()['trust_proxy'], 'proxy: Trust my proxy defaults off, so no site changes behavior on update' );

if ( $cip_has_new ) {
	$cip_px = Perdita_Client_IP::proxy_ranges();
	$cip_cf = Perdita_Client_IP::cloudflare_ranges();
	$cip_ff = function ( $remote, $xff, array $more = array() ) use ( $cip_px, $cip_cf ) {
		return Perdita_Client_IP::forwarded_for( array_merge( array( 'REMOTE_ADDR' => $remote, 'HTTP_X_FORWARDED_FOR' => $xff ), $more ), $cip_px, $cip_cf );
	};

	/* ---------- the X-Forwarded-For walk ---------- */

	$ok( '203.0.113.9' === $cip_ff( '127.0.0.1', '203.0.113.9' ), 'proxy walk: one entry from a loopback proxy is the visitor' );
	$ok( '203.0.113.9' === $cip_ff( '127.0.0.1', '6.6.6.6, 203.0.113.9' ), 'proxy walk: a forged left-most entry loses to the right-most untrusted one' );
	$ok( '203.0.113.9' === $cip_ff( '127.0.0.1', '6.6.6.6, 203.0.113.9, 10.0.0.2, 127.0.0.1' ), 'proxy walk: every trusted proxy on the right is skipped, the forged left end never reached' );
	$ok( '' === $cip_ff( '127.0.0.1', '10.0.0.1, 192.168.1.1, 127.0.0.1' ), 'proxy walk: only private and loopback entries give nothing, so the caller keeps REMOTE_ADDR' );
	$ok( '' === $cip_ff( '198.51.100.20', '203.0.113.9' ), 'proxy walk: X-Forwarded-For from a public REMOTE_ADDR is never read' );
	$ok( '' === $cip_ff( '127.0.0.1', '203.0.113.9, not-an-ip' ), 'proxy walk: an unreadable entry on the right stops the walk' );
	$ok( '203.0.113.9' === $cip_ff( '127.0.0.1', 'not-an-ip, 203.0.113.9' ), 'proxy walk: junk on the left end never matters' );
	$ok( '203.0.113.9' === $cip_ff( '127.0.0.1', '203.0.113.9:4431' ) && '2001:db8::7' === $cip_ff( '::1', '[2001:db8::7]:443' ) && '2001:db8::7' === $cip_ff( '10.1.2.3', '2001:db8::7' ), 'proxy walk: ports and IPv6 brackets come off, and IPv6 proxies count' );
	$ok( '' === $cip_ff( '127.0.0.1', '' ), 'proxy walk: no header gives nothing' );
	$ok( '198.51.100.77' === $cip_ff( '127.0.0.1', '1.2.3.4, 173.245.48.5', array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77' ) ) && '173.245.48.5' === $cip_ff( '127.0.0.1', '1.2.3.4, 173.245.48.5' ), 'proxy walk: behind Cloudflare and a local proxy, a Cloudflare hop hands over to CF-Connecting-IP' );
	$ok( '6.6.6.6' === $cip_ff( '127.0.0.1', '6.6.6.6', array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77' ) ), 'proxy walk: CF-Connecting-IP counts only after a Cloudflare hop' );
	$ok( '' === $cip_ff( '100.64.1.1', '203.0.113.9' ), 'proxy walk: a shared-address-space proxy is untrusted by default' );
	$cip_lb = function ( $r ) {
		$r[] = '100.64.0.0/10';
		return $r;
	};
	add_filter( 'perdita_trusted_proxy_ranges', $cip_lb );
	$ok( '203.0.113.9' === Perdita_Client_IP::forwarded_for( array( 'REMOTE_ADDR' => '100.64.1.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ), Perdita_Client_IP::proxy_ranges(), $cip_cf ), 'proxy walk: perdita_trusted_proxy_ranges adds a host\'s own proxy range' );
	remove_filter( 'perdita_trusted_proxy_ranges', $cip_lb );
}

/* ---------- get(): the setting off and on ---------- */

$cip_trust( false );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.9' ) );
$ok( '127.0.0.1' === Perdita_Client_IP::get(), 'trust off: get() keeps REMOTE_ADDR, the address Perdita used before' );
$cip_trust( true );
$ok( '203.0.113.9' === Perdita_Client_IP::get(), 'trust on: get() takes the right-most untrusted entry, not the forged 6.6.6.6' );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '10.0.0.1, 192.168.1.1' ) );
$ok( '127.0.0.1' === Perdita_Client_IP::get(), 'trust on: only private entries fall back to REMOTE_ADDR' );
$cip_req( '173.245.48.5', array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6' ) );
$ok( '198.51.100.77' === Perdita_Client_IP::get(), 'trust on: the Cloudflare rule still runs first' );
$cip_req( '198.51.100.20', array( 'HTTP_X_FORWARDED_FOR' => '6.6.6.6' ) );
$ok( '198.51.100.20' === Perdita_Client_IP::get(), 'trust on: a public REMOTE_ADDR keeps its own address' );
$cip_main = new Perdita_Security( perdita_core() );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
$ok( '203.0.113.9' === $cip_main->client_ip(), 'trust on: login limits count the address the proxy reported' );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
$ok( false === Perdita_Forms::behind_forwarding_proxy(), 'trust on: Forms keeps its per-visitor throttle for a trusted proxy\'s report' );
$cip_trust( false );
$ok( true === Perdita_Forms::behind_forwarding_proxy(), 'trust off: Forms still treats the request as proxied' );

/* ---------- detection ---------- */

if ( $cip_has_new ) {
	$cip_trust( false );
	$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
	$ok( '127.0.0.1' === Perdita_Client_IP::shared_address(), 'detection: loopback REMOTE_ADDR with X-Forwarded-For is the shared address' );
	$cip_req( '10.0.0.5', array( 'HTTP_X_REAL_IP' => '203.0.113.9' ) );
	$ok( '10.0.0.5' === Perdita_Client_IP::shared_address(), 'detection: a private REMOTE_ADDR with X-Real-IP is the shared address' );
	$cip_req( '::1', array( 'HTTP_FORWARDED' => 'for=203.0.113.9' ) );
	$ok( '::1' === Perdita_Client_IP::shared_address(), 'detection: IPv6 loopback with Forwarded is the shared address' );
	$cip_req( '127.0.0.1' );
	$ok( '' === Perdita_Client_IP::shared_address(), 'detection off: loopback with no proxy header shows no warning' );
	$cip_req( '198.51.100.20', array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
	$ok( '' === Perdita_Client_IP::shared_address(), 'detection off: a public REMOTE_ADDR is never the shared address' );
	$cip_trust( true );
	$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
	$ok( '' === Perdita_Client_IP::shared_address(), 'detection off: with Trust my proxy on and a visitor in the header, the warning goes' );
	$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '10.0.0.1' ) );
	$ok( '127.0.0.1' === Perdita_Client_IP::shared_address(), 'detection: Trust my proxy on with only private entries still warns' );
	$ok( '' === Perdita_Client_IP::shared_address( '203.0.113.200' ), 'detection off: a site that sets the address through perdita_security_client_ip sees no warning' );
	$ok( Perdita_Client_IP::unsafe_to_allow( '127.0.0.1' ) && Perdita_Client_IP::unsafe_to_allow( '::1' ) && ! Perdita_Client_IP::unsafe_to_allow( '203.0.113.9' ), 'detection: loopback is never safe to allowlist, a public address is' );
	$cip_trust( false );
	$cip_req( '10.0.0.5', array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
	$ok( Perdita_Client_IP::unsafe_to_allow( '10.0.0.5' ), 'detection: the shared private proxy address is not safe to allowlist' );
	// A TCP balancer on a private address (an AWS NLB with IP targets,
	// HAProxy in TCP mode) sends no proxy header at all.
	$cip_req( '10.0.0.5' );
	$ok( Perdita_Client_IP::unsafe_to_allow( '10.0.0.5' ), 'detection: a REMOTE_ADDR in a proxy range is never safe to allowlist, even with no proxy header' );
	$ok( ! Perdita_Client_IP::unsafe_to_allow( '203.0.113.9' ), 'detection: a public address stays safe to allowlist behind a private REMOTE_ADDR' );
	$cip_req( '10.0.0.5', array( 'HTTP_X_REAL_IP' => "\xff" ) );
	$ok( '10.0.0.5' === Perdita_Client_IP::shared_address(), 'detection: a proxy header holding one invalid UTF-8 byte still counts as a proxy header' );
	$cip_trust( true );
	$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => "\xff, 203.0.113.9" ) );
	$ok( '203.0.113.9' === Perdita_Client_IP::get() && '' === Perdita_Client_IP::shared_address(), 'trust on: an invalid UTF-8 entry on the left keeps the right-most visitor address' );
	$cip_trust( false );
}

/* ---------- the Security screen ---------- */

$cip_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$cip_admin  = $cip_admins ? (int) $cip_admins[0] : 1;
wp_set_current_user( $cip_admin );
$cip_screen = new Perdita_Security_Admin( $cip_main, perdita_core() );
$cip_render = function () use ( $cip_screen ) {
	ob_start();
	$cip_screen->render();
	return (string) ob_get_clean();
};
$cip_trust( false, array( 'login_limit' => true ) );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '203.0.113.9' ) );
$cip_html      = $cip_render();
$cip_warn_html = $cip_html;
$ok( false !== strpos( $cip_html, 'perdita-proxy-warning' ) && false !== strpos( $cip_html, 'Perdita sees every visitor as 127.0.0.1.' ) && false !== strpos( $cip_html, 'login limits and rate limits' ), 'screen: the warning names the shared address and says login and rate limits would count everyone as one' );
$ok( false !== strpos( $cip_html, 'you can turn on Trust my proxy' ) && false !== strpos( $cip_html, 'name="trust_proxy"' ), 'screen: with X-Forwarded-For on the request, the warning points at the Trust my proxy box' );
$ok( false === strpos( $cip_html, 'perdita-allow-offer' ) && false === strpos( $cip_html, 'id="perdita-add-my-ip"' ), 'screen: no Add my address offer and no allowlist button for the shared address' );
$cip_req( '127.0.0.1', array( 'HTTP_X_REAL_IP' => '203.0.113.9' ) );
$ok( false !== strpos( $cip_render(), 'Perdita reads only X-Forwarded-For' ), 'screen: with only X-Real-IP, the warning says to ask the host for X-Forwarded-For' );
$cip_trust( true, array( 'login_limit' => true ) );
$cip_req( '127.0.0.1', array( 'HTTP_X_REAL_IP' => '203.0.113.9' ) );
$cip_html = $cip_render();
$ok( false !== strpos( $cip_html, 'perdita-proxy-warning' ) && false !== strpos( $cip_html, 'You turned on Trust my proxy, but Perdita found no X-Forwarded-For' ) && false === strpos( $cip_html, 'then turn on Trust my proxy' ), 'screen: with Trust my proxy already on and no X-Forwarded-For, the warning says what to ask the host, not to turn the box on' );
$cip_trust( false, array( 'login_limit' => true ) );
$cip_req( '127.0.0.1' );
$cip_html = $cip_render();
$ok( false === strpos( $cip_html, 'perdita-proxy-warning' ), 'screen: no warning with no proxy header' );
$cip_trust( true, array( 'login_limit' => true ) );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.9' ) );
$cip_html = $cip_render();
$ok( false === strpos( $cip_html, 'perdita-proxy-warning' ) && false !== strpos( $cip_html, 'Perdita sees your address as 203.0.113.9.' ), 'screen: with Trust my proxy on, the screen shows the visitor address and no warning' );
$ok( false !== strpos( $cip_html, 'perdita-allow-offer' ) && false !== strpos( $cip_html, 'Add your address, 203.0.113.9, to the allowlist' ) && false !== strpos( $cip_html, 'id="perdita-allow-me-form"' ) && false !== strpos( $cip_html, 'form="perdita-allow-me-form"' ), 'screen: with the login limit on, the screen offers Add my address through its own form' );
$cip_script = wp_scripts()->get_data( 'perdita-security-allowlist', 'after' );
$ok( false !== strpos( $cip_html, 'id="perdita-add-my-ip"' ) && false === stripos( $cip_html, '<script' ) && is_array( $cip_script ) && false !== strpos( implode( '', $cip_script ), 'perdita-add-my-ip' ) && wp_script_is( 'perdita-security-allowlist', 'enqueued' ), 'screen: the allowlist button gets its click handler through the script API, and the screen prints no script tag' );
$cip_trust( true );
$ok( false === strpos( $cip_render(), 'perdita-allow-offer' ), 'screen: with nothing on that locks people out, no offer' );
$cip_trust( true, array( 'login_limit' => true, 'ip_allowlist' => array( '203.0.113.0/24' ) ) );
$ok( false === strpos( $cip_render(), 'perdita-allow-offer' ), 'screen: an address already on the allowlist gets no offer' );
$cip_trust( true, array( 'firewall' => true, 'firewall_mode' => 'block' ) );
$ok( false !== strpos( $cip_render(), 'perdita-allow-offer' ), 'screen: the firewall in block mode brings the offer too' );
$cip_trust( false, array( 'login_limit' => true ) );
$cip_req( '10.0.0.5' );
$cip_html2 = $cip_render();
$ok( false === strpos( $cip_html2, 'perdita-allow-offer' ) && false === strpos( $cip_html2, 'id="perdita-add-my-ip"' ), 'screen: behind a balancer on 10.0.0.5 that sends no header, no Add my address offer and no allowlist button for 10.0.0.5' );
$cip_text2 = html_entity_decode( $cip_html2, ENT_QUOTES );
$ok( false !== strpos( $cip_text2, 'anyone who reaches your web server from a private address without your proxy can fake their address' ), 'screen: the Trust my proxy description says a private address can fake an address' );
$ok( false !== strpos( $cip_text2, 'turn on Trust my proxy under Visitor addresses' ) && false === strpos( $cip_text2, 'perdita_security_client_ip filter' ), 'screen: the login safety note sends proxy owners to Trust my proxy, not the filter' );
$cip_sec_src = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php' );
$cip_doc     = preg_match( '#/\*\*((?:(?!\*/).)*)\*/\s*public function client_ip\(#s', $cip_sec_src, $cip_m ) ? $cip_m[1] : '';
$ok( false !== strpos( $cip_doc, 'Trust my proxy' ) && false === strpos( $cip_doc, 'wire in the real client IP' ), 'docs: the client_ip() docblock sends proxy owners to Trust my proxy' );
preg_match_all( '#<div class="notice[^"]*perdita-(?:proxy-warning|allow-offer)".*?</div>|id="perdita-visitor-addresses".*?</table>#s', $cip_warn_html . $cip_html, $cip_parts );
$cip_visible = html_entity_decode( wp_strip_all_tags( implode( ' ', $cip_parts[0] ) ), ENT_QUOTES );
$ok( count( $cip_parts[0] ) >= 3 && false === strpos( $cip_visible, "\u{2014}" ) && false === strpos( $cip_visible, ';' ), 'screen: the new copy has no em dash and no semicolon' );

/* ---------- save ---------- */

$cip_redirect = '';
$cip_catch    = function ( $location ) use ( &$cip_redirect ) {
	$cip_redirect = $location;
	throw new Exception( 'cip-redirect' );
};
add_filter( 'wp_redirect', $cip_catch, 1 );
$cip_die = function () {
	return function () {
		throw new Exception( 'cip-die' );
	};
};
add_filter( 'wp_die_handler', $cip_die, 99999 );
// Saving the screen would also write the uploads .htaccess block, so the
// box stays unticked.
$cip_save = function ( array $post ) use ( $cip_screen ) {
	$_POST             = array_merge( array( 'action' => Perdita_Security_Admin::SAVE_ACTION ), $post );
	$_REQUEST          = array( '_wpnonce' => wp_create_nonce( Perdita_Security_Admin::SAVE_ACTION ) );
	$_POST['_wpnonce'] = $_REQUEST['_wpnonce'];
	try {
		$cip_screen->save();
	} catch ( Exception $e ) {
		unset( $e );
	}
	return Perdita_Security::get_settings();
};
$cip_trust( false );
$ok( true === $cip_save( array( 'trust_proxy' => '1' ) )['trust_proxy'], 'save: ticking Trust my proxy saves it on' );
$ok( false === $cip_save( array() )['trust_proxy'], 'save: unticking Trust my proxy saves it off' );

/* ---------- Add my address ---------- */

$cip_allow_action = defined( 'Perdita_Security_Admin::ALLOW_ACTION' ) ? constant( 'Perdita_Security_Admin::ALLOW_ACTION' ) : 'perdita_security_allow_me';
$cip_allow        = function ( $nonce = null ) use ( $cip_screen, &$cip_redirect, $cip_allow_action ) {
	$cip_redirect      = '';
	$_POST             = array( 'action' => $cip_allow_action );
	$_REQUEST          = array( '_wpnonce' => null === $nonce ? wp_create_nonce( $cip_allow_action ) : $nonce );
	$_POST['_wpnonce'] = $_REQUEST['_wpnonce'];
	$died              = false;
	try {
		if ( method_exists( $cip_screen, 'allow_me' ) ) {
		$cip_screen->allow_me();
	}
	} catch ( Exception $e ) {
		$died = 'cip-die' === $e->getMessage();
	}
	$q = array();
	parse_str( (string) wp_parse_url( $cip_redirect, PHP_URL_QUERY ), $q );
	return array(
		'died' => $died,
		'msg'  => isset( $q['perdita_msg'] ) ? (string) $q['perdita_msg'] : '',
		'err'  => isset( $q['perdita_err'] ) ? (string) $q['perdita_err'] : '',
		'list' => Perdita_Security::get_settings()['ip_allowlist'],
	);
};
$ok( has_action( 'admin_post_' . $cip_allow_action, array( $cip_screen, 'allow_me' ) ), 'add my address: the handler hooks admin_post_perdita_security_allow_me' );
$cip_trust( true, array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.9' ) );
$cip_r = $cip_allow();
$ok( array( '198.51.100.0/24', '203.0.113.9' ) === $cip_r['list'] && false !== strpos( $cip_r['msg'], 'You added 203.0.113.9' ), 'add my address: a normal address joins the allowlist, next to the entries already there' );
$cip_r = $cip_allow();
$ok( array( '198.51.100.0/24', '203.0.113.9' ) === $cip_r['list'] && false !== strpos( $cip_r['msg'], 'already have 203.0.113.9' ), 'add my address: a second click adds nothing and says so' );
$cip_trust( false, array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) );
$cip_r = $cip_allow();
$ok( array( '198.51.100.0/24' ) === $cip_r['list'] && false !== strpos( $cip_r['err'], 'didn\'t add 127.0.0.1' ) && false !== strpos( $cip_r['err'], 'Trust my proxy' ), 'add my address: the shared proxy address is refused, with a pointer to Trust my proxy' );
$cip_req( '10.0.0.5', array( 'HTTP_X_REAL_IP' => '203.0.113.9' ) );
$cip_r = $cip_allow();
$ok( array( '198.51.100.0/24' ) === $cip_r['list'] && '' !== $cip_r['err'], 'add my address: a shared private proxy address is refused' );
$cip_req( '127.0.0.1' );
$cip_r = $cip_allow();
$ok( array( '198.51.100.0/24' ) === $cip_r['list'] && '' !== $cip_r['err'], 'add my address: a loopback address is refused even with no proxy header' );
$ok( false === strpos( $cip_r['err'], 'behind your proxy' ) && false !== strpos( $cip_r['err'], 'by hand' ), 'add my address: a loopback admin with no proxy hears nothing about a proxy' );
$cip_req( '10.0.0.5' );
$cip_r = $cip_allow();
$ok( array( '198.51.100.0/24' ) === $cip_r['list'] && false !== strpos( $cip_r['err'], 'didn\'t add 10.0.0.5' ) && false !== strpos( $cip_r['err'], 'by hand' ), 'add my address: a private REMOTE_ADDR with no proxy header is refused, with the by-hand way out' );
$ok( false !== strpos( $cip_r['err'], 'where every visitor arrives from that one address' ) && false === strpos( $cip_r['err'], 'that sends every visitor' ), 'add my address: the by-hand refusal gives the balancer no action verb' );
$cip_req( '127.0.0.1', array( 'HTTP_X_REAL_IP' => '203.0.113.9' ) );
$cip_r = $cip_allow();
$ok( false !== strpos( $cip_r['err'], 'Perdita reads only X-Forwarded-For' ), 'add my address: with only X-Real-IP, the refusal says to ask the host for X-Forwarded-For' );
$cip_trust( true, array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) );
$cip_req( '127.0.0.1', array( 'HTTP_X_FORWARDED_FOR' => '10.0.0.1' ) );
$cip_r = $cip_allow();
$ok( array( '198.51.100.0/24' ) === $cip_r['list'] && false !== strpos( $cip_r['err'], 'You turned on Trust my proxy' ) && false === strpos( $cip_r['err'], 'Turn on Trust my proxy' ), 'add my address: with Trust my proxy already on, the refusal says what to ask the host, not to turn the box on' );
$cip_trust( false, array( 'ip_allowlist' => array( '198.51.100.0/24' ) ) );
$cip_req( '203.0.113.44' );
$cip_r = $cip_allow( 'not-a-nonce' );
$ok( $cip_r['died'] && array( '198.51.100.0/24' ) === $cip_r['list'], 'add my address: a bad nonce is refused and adds nothing' );
$cip_subs = get_users( array( 'role' => 'subscriber', 'number' => 1, 'fields' => 'ID' ) );
$cip_sub  = $cip_subs ? (int) $cip_subs[0] : (int) wp_insert_user( array( 'user_login' => 'cip_smoke_sub_' . wp_generate_password( 6, false, false ), 'user_pass' => wp_generate_password( 24 ), 'role' => 'subscriber' ) );
$cip_made_sub = ! $cip_subs;
wp_set_current_user( $cip_sub );
$cip_r = $cip_allow();
$ok( $cip_r['died'] && array( '198.51.100.0/24' ) === $cip_r['list'], 'add my address: a user without manage_options is refused with a valid nonce, and adds nothing' );
wp_set_current_user( $cip_admin );
$cip_r = $cip_allow();
$ok( ! $cip_r['died'] && array( '198.51.100.0/24', '203.0.113.44' ) === $cip_r['list'], 'add my address: the admin\'s own public address with no proxy is added' );
if ( $cip_made_sub ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $cip_sub );
}
remove_filter( 'wp_redirect', $cip_catch, 1 );
remove_filter( 'wp_die_handler', $cip_die, 99999 );
$_POST    = array();
$_REQUEST = array();
$cip_unhook( $cip_screen );
$cip_unhook( $cip_main );

/* ---------- the firewall reads the same choice ---------- */

$cip_fw_settings = array_merge(
	Perdita_Firewall_Config::defaults(),
	Perdita_Security::defaults(),
	array(
		'firewall'      => true,
		'firewall_mode' => 'monitor',
		'trust_proxy'   => true,
		'ip_allowlist'  => array( '192.0.2.7' ),
	)
);
$cip_cfg_on  = Perdita_Firewall_Config::build( $cip_fw_settings, true );
$cip_cfg_off = Perdita_Firewall_Config::build( array_merge( $cip_fw_settings, array( 'trust_proxy' => false ) ), true );
$ok( isset( $cip_cfg_on['trust_proxy'], $cip_cfg_off['trust_proxy'] ) && true === $cip_cfg_on['trust_proxy'] && ! empty( $cip_cfg_on['proxy_ranges']['v4'] ) && ! empty( $cip_cfg_on['proxy_ranges']['v6'] ) && false === $cip_cfg_off['trust_proxy'], 'firewall: the compiled config carries trust_proxy and the parsed proxy ranges' );
$cip_matrix = array(
	array( '127.0.0.1', '203.0.113.9', array() ),
	array( '127.0.0.1', '6.6.6.6, 203.0.113.9', array() ),
	array( '127.0.0.1', '6.6.6.6, 203.0.113.9, 10.0.0.2, 127.0.0.1', array() ),
	array( '127.0.0.1', '10.0.0.1, 192.168.1.1', array() ),
	array( '198.51.100.20', '6.6.6.6', array() ),
	array( '127.0.0.1', '203.0.113.9, junk', array() ),
	array( '127.0.0.1', '203.0.113.9:4431', array() ),
	array( '::1', '[2001:db8::7]:443', array() ),
	array( '127.0.0.1', '1.2.3.4, 173.245.48.5', array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77' ) ),
	array( '173.245.48.5', '6.6.6.6', array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77' ) ),
	array( '127.0.0.1', '', array() ),
	array( '127.0.0.1', "\xff, 203.0.113.9", array() ),
	array( '10.0.0.5', "\xff, 203.0.113.9", array() ),
	array( '127.0.0.1', "6.6.6.6, \xc3\x28, 203.0.113.9", array() ),
	array( '127.0.0.1', "203.0.113.9, \xff", array() ),
	array( '127.0.0.1', "203.0.113.9\xff", array() ),
	array( '127.0.0.1', "\xff, 173.245.48.5", array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77' ) ),
	array( '127.0.0.1', '1.2.3.4, 173.245.48.5', array( 'HTTP_CF_CONNECTING_IP' => "198.51.100.77\xff" ) ),
	array( '173.245.48.5', '6.6.6.6', array( 'HTTP_CF_CONNECTING_IP' => "\xff198.51.100.77" ) ),
	array( '173.245.48.5', '6.6.6.6', array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77%20' ) ),
	array( '173.245.48.5', '6.6.6.6', array( 'HTTP_CF_CONNECTING_IP' => '<b>198.51.100.77</b>' ) ),
	array( '127.0.0.1', '1.2.3.4, 173.245.48.5', array( 'HTTP_CF_CONNECTING_IP' => '198.51.100.77%20' ) ),
);
$cip_drift = array();
foreach ( $cip_matrix as $cip_case ) {
	list( $cip_remote, $cip_xff, $cip_more ) = $cip_case;
	$cip_srv = array_merge( array( 'REMOTE_ADDR' => $cip_remote ), '' === $cip_xff ? array() : array( 'HTTP_X_FORWARDED_FOR' => $cip_xff ), $cip_more );
	foreach ( array( true, false ) as $cip_on ) {
		$cip_trust( $cip_on );
		$cip_req( $cip_remote, array_diff_key( $cip_srv, array( 'REMOTE_ADDR' => 1 ) ) );
		$cip_want = Perdita_Client_IP::get();
		$cip_got  = Perdita_Firewall::client_ip( $cip_on ? $cip_cfg_on : $cip_cfg_off, $cip_srv );
		if ( $cip_want !== $cip_got ) {
			$cip_drift[] = $cip_remote . ' [' . $cip_xff . '] trust ' . ( $cip_on ? 'on' : 'off' ) . ': WordPress ' . $cip_want . ', firewall ' . $cip_got;
		}
	}
}
$ok( array() === $cip_drift, 'firewall: Perdita_Firewall::client_ip() picks the same address as Perdita_Client_IP::get() on every case, trust on and off' . ( $cip_drift ? ' (' . implode( '; ', $cip_drift ) . ')' : '' ) );
$cip_srv = array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.9' );
$ok( '203.0.113.9' === Perdita_Firewall::client_ip( $cip_cfg_on, $cip_srv ) && '127.0.0.1' === Perdita_Firewall::client_ip( $cip_cfg_off, $cip_srv ), 'firewall: trust on reads the right-most untrusted entry, trust off keeps REMOTE_ADDR' );
$cip_v = Perdita_Firewall::run( $cip_cfg_on, array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.0.2.7, 203.0.113.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET' ), array(), array(), array(), array(), null );
$ok( '203.0.113.9' === $cip_v['ip'] && 'allowlist' !== $cip_v['reason'], 'firewall: an allowlisted address forged on the left end gets no allowlist pass' );

// The config file on disk, then the engine before WordPress in a child
// PHP web server.
$cip_module_on = function ( $value ) {
	$value                        = is_array( $value ) ? $value : array();
	$value['modules']['security'] = true;
	return $value;
};
add_filter( 'option_perdita_core', $cip_module_on );
update_option( 'perdita_security_settings', array_merge( Perdita_Security::defaults(), $cip_fw_settings, array( 'firewall_load' => 'plugin' ) ) );
Perdita_Firewall_Config::compile();
$cip_cfg_path = Perdita_Firewall_Config::config_path();
$cip_disk     = Perdita_Firewall::read_config( $cip_cfg_path );
$ok( is_array( $cip_disk ) && isset( $cip_disk['trust_proxy'] ) && true === $cip_disk['trust_proxy'] && '203.0.113.9' === Perdita_Firewall::client_ip( $cip_disk, $cip_srv ), 'firewall: config.php on disk carries Trust my proxy, and the engine reads the same address from it' );
$cip_php = defined( 'PHP_BINARY' ) && is_executable( PHP_BINARY ) && 'cli' === PHP_SAPI ? PHP_BINARY : '';
if ( '' !== $cip_php && function_exists( 'proc_open' ) && is_file( $cip_cfg_path ) ) {
	$cip_wpc = $cip_tmp . 'wp-config.php';
	file_put_contents( $cip_wpc, "<?php\ndefine( 'DB_NAME', 'x' );\n" );
	// The plugin loader keeps no bootstrap, so the test writes its own
	// after every compile, pointed at a stand-in wp-config.php.
	$cip_write_boot = function () use ( $cip_wpc ) {
		$boot = str_replace( var_export( ABSPATH . 'wp-config.php', true ), var_export( $cip_wpc, true ), Perdita_Firewall_Config::bootstrap_source() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- matches the literal.
		$boot = preg_replace( '/, -?\d+ \);\s*$/', ', 1 );' . "\n", $boot );
		wp_mkdir_p( dirname( Perdita_Firewall_Config::bootstrap_path() ) );
		file_put_contents( Perdita_Firewall_Config::bootstrap_path(), $boot );
	};
	$cip_write_boot();
	file_put_contents( $cip_tmp . 'docroot/page.php', "<?php \$v = class_exists( 'Perdita_Firewall' ) ? Perdita_Firewall::last_verdict() : null; echo 'remote=', \$_SERVER['REMOTE_ADDR'], ' ip=', is_array( \$v ) ? \$v['ip'] : 'none', ' reason=', is_array( \$v ) ? \$v['reason'] : 'none';\n" );
	$cip_sock = stream_socket_server( 'tcp://127.0.0.1:0' );
	$cip_port = $cip_sock ? (int) substr( strrchr( stream_socket_get_name( $cip_sock, false ), ':' ), 1 ) : 0;
	if ( $cip_sock ) {
		fclose( $cip_sock );
	}
	$cip_proc = $cip_port ? proc_open( array( $cip_php, '-n', '-d', 'auto_prepend_file=' . Perdita_Firewall_Config::bootstrap_path(), '-S', '127.0.0.1:' . $cip_port, '-t', $cip_tmp . 'docroot' ), array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', $cip_tmp . 'server.log', 'a' ), 2 => array( 'file', $cip_tmp . 'server.log', 'a' ) ), $cip_pipes ) : false;
	$cip_up   = false;
	for ( $cip_i = 0; $cip_proc && $cip_i < 50 && ! $cip_up; $cip_i++ ) {
		$cip_fp = @fsockopen( '127.0.0.1', $cip_port, $cip_errno, $cip_errstr, 0.2 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- polling a local test server.
		if ( $cip_fp ) {
			fclose( $cip_fp );
			$cip_up = true;
		} else {
			usleep( 100000 );
		}
	}
	$cip_get = function ( $xff ) use ( $cip_port ) {
		$ctx = stream_context_create(
			array(
				'http' => array(
					'header'        => '' === $xff ? '' : 'X-Forwarded-For: ' . $xff . "\r\n",
					'timeout'       => 5,
					'ignore_errors' => true,
				),
			)
		);
		return trim( (string) @file_get_contents( 'http://127.0.0.1:' . $cip_port . '/page.php', false, $ctx ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local test server.
	};
	if ( $cip_up ) {
		$cip_out = $cip_get( '6.6.6.6, 203.0.113.9' );
		$ok( 'remote=127.0.0.1 ip=203.0.113.9 reason=' === substr( $cip_out, 0, 39 ), 'firewall early path: before WordPress, the engine takes the right-most untrusted entry, not the forged left one (got ' . $cip_out . ')' );
		$cip_out = $cip_get( '10.0.0.1, 192.168.1.1' );
		$ok( 0 === strpos( $cip_out, 'remote=127.0.0.1 ip=127.0.0.1 ' ), 'firewall early path: only private entries keep REMOTE_ADDR (got ' . $cip_out . ')' );
		$cip_out = $cip_get( '203.0.113.9, 192.0.2.7' );
		$ok( false !== strpos( $cip_out, 'ip=192.0.2.7 reason=allowlist' ), 'firewall early path: the allowlist matches the address the proxy reported (got ' . $cip_out . ')' );
		$cip_out = $cip_get( '192.0.2.7, 203.0.113.9' );
		$ok( false !== strpos( $cip_out, 'ip=203.0.113.9 ' ) && false === strpos( $cip_out, 'reason=allowlist' ), 'firewall early path: an allowlisted address forged on the left gets no pass (got ' . $cip_out . ')' );
		update_option( 'perdita_security_settings', array_merge( Perdita_Security::defaults(), $cip_fw_settings, array( 'firewall_load' => 'plugin', 'trust_proxy' => false ) ) );
		Perdita_Firewall_Config::compile();
		$cip_write_boot();
		$cip_out = $cip_get( '6.6.6.6, 203.0.113.9' );
		$ok( 0 === strpos( $cip_out, 'remote=127.0.0.1 ip=127.0.0.1 ' ), 'firewall early path: with Trust my proxy off, the engine keeps REMOTE_ADDR (got ' . $cip_out . ')' );
	} else {
		echo 'SKIP  firewall early path child server (php -S did not start: ' . esc_html( substr( (string) @file_get_contents( $cip_tmp . 'server.log' ), 0, 200 ) ) . ")\n"; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test log.
	}
	if ( $cip_proc ) {
		proc_terminate( $cip_proc );
		proc_close( $cip_proc );
	}
} else {
	echo "SKIP  firewall early path child server (no CLI PHP binary or proc_open)\n";
}
remove_filter( 'option_perdita_core', $cip_module_on );

/* ---------- restore ---------- */

foreach ( $cip_opts as $cip_name ) {
	if ( '__cip_absent__' === $cip_orig[ $cip_name ] ) {
		delete_option( $cip_name );
	} else {
		update_option( $cip_name, $cip_orig[ $cip_name ] );
	}
}
// The settings restore recompiles, which may write the key and the state
// again, so those two go back once more.
foreach ( array( Perdita_Firewall_Config::KEY_OPTION, Perdita_Firewall_Config::STATE_OPTION, Perdita_Firewall_Config::STORE_OPTION ) as $cip_name ) {
	if ( '__cip_absent__' === $cip_orig[ $cip_name ] ) {
		delete_option( $cip_name );
	} else {
		update_option( $cip_name, $cip_orig[ $cip_name ] );
	}
}
foreach ( $cip_filters as $cip_hook => $cip_cb ) {
	remove_filter( $cip_hook, $cip_cb );
}
foreach ( $cip_server_orig as $cip_k => $cip_v ) {
	if ( '__cip_absent__' === $cip_v ) {
		unset( $_SERVER[ $cip_k ] );
	} else {
		$_SERVER[ $cip_k ] = $cip_v;
	}
}
wp_set_current_user( $cip_user_orig );
$cip_rm = function ( $dir ) use ( &$cip_rm ) {
	foreach ( (array) glob( rtrim( $dir, '/' ) . '/{,.}[!.,!..]*', GLOB_BRACE ) as $cip_f ) {
		is_dir( $cip_f ) ? $cip_rm( $cip_f ) : unlink( $cip_f );
	}
	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- test cleanup.
};
$cip_rm( $cip_tmp );
$ok( ! is_dir( $cip_tmp ), 'proxy: the test removes its temp folder' );
foreach ( $cip_opts as $cip_name ) {
	$ok( get_option( $cip_name, '__cip_absent__' ) === $cip_orig[ $cip_name ], 'proxy: option ' . $cip_name . ' is back to its stored value' );
}
$ok( ( is_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' ) ? md5_file( WP_CONTENT_DIR . '/perdita-firewall/config.php' ) : '' ) === $cip_live_cfg && is_file( WP_CONTENT_DIR . '/mu-plugins/0-perdita-firewall.php' ) === $cip_live_mu, 'proxy: the live firewall config and mu-plugin are as they were' );
$ok( ( is_file( $cip_uploads_ht ) ? (string) file_get_contents( $cip_uploads_ht ) : null ) === $cip_ht_orig, 'proxy: the uploads .htaccess is back byte for byte' );
