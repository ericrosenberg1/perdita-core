<?php
/**
 * Perdita Firewall: the WordPress side.
 *
 * Runs on plugins_loaded, from this plugin's own folder. The settings live in
 * the Security module's option and the log in one database table, so the
 * firewall writes no file.
 *
 * One request, step by step:
 *   1. run() reads the settings, and stops while the module or the firewall is
 *      off.
 *   2. request() reads the parts of the request the rules need, each one
 *      through clean_text(). Cookies come by name: a WordPress cookie never
 *      gets read.
 *   3. Perdita_Firewall_Rules::run() matches the request and returns a verdict.
 *   4. A content match on a request with a cookie or an Authorization header
 *      waits for init, where WordPress says who the visitor is. A user with
 *      the capability from the settings gets through.
 *   5. A match goes in the log. In block mode the visitor gets a 403 page.
 *
 * On a network, the main site's settings run the firewall for every site, and
 * the main site has the log.
 *
 * For add-ons:
 *   - filter perdita_firewall_run( bool $run ): false when another plugin
 *     already checked this request.
 *   - filter perdita_firewall_verdict( array $verdict ): the verdict before
 *     anything acts on it.
 *   - filter perdita_firewall_recent_entries( array $entries, int $limit ):
 *     the list on the Security screen.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Core_Firewall {

	/**
	 * The Security module's option.
	 */
	const OPTION = 'perdita_security_settings';

	/**
	 * Option with the log table's version.
	 */
	const DB_OPTION  = 'perdita_firewall_db_version';
	const DB_VERSION = '1';

	/**
	 * How long a log entry stays, and how many stay at most.
	 */
	const LOG_DAYS = 14;
	const LOG_ROWS = 5000;

	/**
	 * Every rule category, all on once the firewall is on.
	 */
	const CATEGORIES = array( 'sqli', 'xss', 'traversal', 'rfi', 'php_upload', 'bad_bots', 'probes', 'xmlrpc' );

	/**
	 * Categories an editor may trip while working on a post, so a match waits
	 * for init when WordPress may know the visitor.
	 */
	const DEFERRABLE = array( 'sqli', 'xss', 'traversal', 'rfi', 'php_upload', 'anomaly' );

	/**
	 * What the log says in place of a secret.
	 */
	const WITHHELD = '(withheld)';

	/**
	 * Common names for a secret: passwords, nonces, keys, tokens, sessions,
	 * one-time codes, and card numbers, as a parameter or a cookie. Any name
	 * that ends in _key or -key counts, apart from a few WordPress uses for
	 * something else.
	 */
	const SECRET_NAMES = '/pass(?:word|wd|phrase|code)|^pass\d?(?:-text)?$|pwd|nonce|token|secret|jwt|(?:api|licen[cs]e|access|private|public|client|consumer|webhook|encryption|signing|account)[-_]?key|(?<!meta|sort|order|cache|field|option|group|primary|foreign)[-_]key$|auth(?!or)|(?:^|[-_])sess|sess(?:ion|id)|csrf|xsrf|(?:^|[-_])otp(?:$|[-_])|^(?:rp[-_])?key$|(?:^|[-_.])sid$|(?:card|cc)[-_]?num|cvc|cvv/i';

	/**
	 * A match waiting for init: array( verdict, request, buffer level ), or null.
	 *
	 * @var array|null
	 */
	private static $pending = null;

	/**
	 * This request's verdict, or null.
	 *
	 * @var array|null
	 */
	private static $last = null;

	/* ---------- wiring ---------- */

	/**
	 * Hook the firewall. Runs from perdita-core.php on every request.
	 */
	public static function register() {
		// One step after the earliest priority, so an add-on can answer
		// perdita_firewall_run first.
		add_action( 'plugins_loaded', array( __CLASS__, 'run' ), PHP_INT_MIN + 1 );
		add_action( 'admin_post_perdita_firewall_allow', array( __CLASS__, 'handle_allow' ) );
	}

	/**
	 * Whether the security module and the firewall are both on.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( self::on_sub_site() ) {
			$core     = get_blog_option( self::main_site_id(), 'perdita_core', array() );
			$settings = get_blog_option( self::main_site_id(), self::OPTION, array() );
		} else {
			$core     = get_option( 'perdita_core', array() );
			$settings = get_option( self::OPTION, array() );
		}
		return is_array( $core ) && ! empty( $core['modules']['security'] ) && is_array( $settings ) && ! empty( $settings['firewall'] );
	}

	/**
	 * The site whose settings run the firewall on multisite: the main site of
	 * the main network.
	 *
	 * @return int Site id, or 0 outside multisite.
	 */
	public static function main_site_id() {
		if ( ! is_multisite() ) {
			return 0;
		}
		$network = get_main_network_id();
		// The current network is already loaded, so asking for it by null
		// costs no query.
		return (int) get_main_site_id( get_current_network_id() === $network ? null : $network );
	}

	/**
	 * Whether this request runs on a sub-site of a network.
	 *
	 * @return bool
	 */
	public static function on_sub_site() {
		return is_multisite() && get_current_blog_id() !== self::main_site_id();
	}

	/**
	 * The main site's Security screen, for the link a sub-site shows to a
	 * super admin, or '' when the main site doesn't run Core or the module.
	 *
	 * @return string
	 */
	public static function main_site_screen_url() {
		$main = self::main_site_id();
		if ( ! $main ) {
			return '';
		}
		$network = get_network_option( get_main_network_id(), 'active_sitewide_plugins', array() );
		$site    = get_blog_option( $main, 'active_plugins', array() );
		$plugin  = plugin_basename( PERDITA_CORE_FILE );
		if ( ! isset( $network[ $plugin ] ) && ! in_array( $plugin, (array) $site, true ) ) {
			return '';
		}
		$state = get_blog_option( $main, 'perdita_core', array() );
		return is_array( $state ) && ! empty( $state['modules']['security'] ) ? get_admin_url( $main, 'admin.php?page=perdita-security' ) : '';
	}

	/**
	 * What a sub-site's screens say about the firewall.
	 *
	 * @return string
	 */
	public static function network_message() {
		return __( 'Perdita runs one firewall for every site in this network. Your network admin manages the firewall on the main site\'s Security screen.', 'perdita-core' );
	}

	/**
	 * The firewall's settings merged over the defaults: the main site's on a
	 * network.
	 *
	 * @return array
	 */
	public static function settings() {
		$settings = self::on_sub_site() ? get_blog_option( self::main_site_id(), self::OPTION, array() ) : get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $settings ) ? $settings : array() );
	}

	/**
	 * Defaults for the firewall keys. Perdita_Security::defaults() has the
	 * same values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'firewall'       => false,
			'firewall_mode'  => 'monitor',
			'fw_rules'       => array_fill_keys( self::CATEGORIES, true ),
			'fw_trust_roles' => 'edit_posts',
			'fw_exclusions'  => array(),
			'ip_allowlist'   => array(),
			'disable_xmlrpc' => false,
		);
	}

	/**
	 * The settings in the form Perdita_Firewall_Rules::run() takes.
	 *
	 * @param array $settings From settings().
	 * @return array
	 */
	public static function config( array $settings ) {
		$rules = is_array( $settings['fw_rules'] ) ? $settings['fw_rules'] : array();
		$cats  = array();
		foreach ( self::CATEGORIES as $cat ) {
			$cats[ $cat ] = ! array_key_exists( $cat, $rules ) || ! empty( $rules[ $cat ] );
		}
		return array(
			'enabled'        => ! empty( $settings['firewall'] ),
			'mode'           => 'block' === $settings['firewall_mode'] ? 'block' : 'monitor',
			'rules'          => $cats,
			'exclusions'     => is_array( $settings['fw_exclusions'] ) ? $settings['fw_exclusions'] : array(),
			'allowlist'      => $settings['ip_allowlist'] ? Perdita_Firewall_Rules::parse_ranges( (array) $settings['ip_allowlist'] ) : array(),
			'disable_xmlrpc' => ! empty( $settings['disable_xmlrpc'] ),
			'host'           => strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'is_local_host'  => is_multisite() ? array( __CLASS__, 'is_network_host' ) : null,
		);
	}

	/**
	 * Whether a domain belongs to a site in this install, for the remote
	 * include rule. Asked only once a parameter named like an include has a
	 * URL in it.
	 *
	 * @param string $host Lowercase domain.
	 * @return bool
	 */
	public static function is_network_host( $host ) {
		return (bool) get_sites(
			array(
				'domain' => $host,
				'number' => 1,
				'fields' => 'ids',
			)
		);
	}

	/* ---------- run ---------- */

	/**
	 * plugins_loaded callback: check this request.
	 */
	public static function run() {
		if ( 'cli' === PHP_SAPI || ( defined( 'PERDITA_FIREWALL_DISABLE' ) && PERDITA_FIREWALL_DISABLE ) || ! self::active() ) {
			return;
		}
		/**
		 * Whether Perdita checks this request. An add-on that already did
		 * answers false.
		 *
		 * @param bool $run Default true.
		 */
		if ( ! apply_filters( 'perdita_firewall_run', true ) ) {
			return;
		}
		require_once __DIR__ . '/class-perdita-firewall-rules.php';
		$request = self::request();
		$verdict = Perdita_Firewall_Rules::run( self::config( self::settings() ), $request );
		/**
		 * The verdict for this request, before the log and the 403 page.
		 * Set 'action' to 'allow' to let the request through.
		 *
		 * @param array $verdict See class-perdita-firewall-rules.php.
		 */
		$filtered   = apply_filters( 'perdita_firewall_verdict', $verdict );
		$verdict    = is_array( $filtered ) ? array_merge( $verdict, $filtered ) : $verdict;
		self::$last = $verdict;
		if ( self::should_wait( $verdict, $request['known'] ) ) {
			self::wait( $verdict, $request );
			return;
		}
		self::finish( $verdict, $request );
	}

	/**
	 * Log a match, and answer a block.
	 *
	 * @param array $verdict Verdict.
	 * @param array $request From request().
	 */
	private static function finish( array $verdict, array $request ) {
		if ( 'allow' === $verdict['action'] ) {
			return;
		}
		$ref = self::log( $verdict, $request );
		if ( 'block' === $verdict['action'] ) {
			self::respond( $ref );
		}
	}

	/**
	 * This request's verdict, or null when the firewall didn't run.
	 *
	 * @return array|null
	 */
	public static function last_verdict() {
		return self::$last;
	}

	/* ---------- request input ---------- */

	/**
	 * The parts of the request the rules look at. Every value goes through
	 * clean_text() here, before anything else sees it. This runs before
	 * WordPress adds slashes to the superglobals, so there are none to remove.
	 *
	 * 'known' says whether the request came with a cookie or an Authorization
	 * header at all, never which one.
	 *
	 * @return array
	 */
	public static function request() {
		$clean  = array( 'options' => array( __CLASS__, 'clean_text' ) );
		$get    = filter_var( $_GET, FILTER_CALLBACK, $clean ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the firewall checks every request, whoever sent it, and changes nothing.
		$post   = filter_var( $_POST, FILTER_CALLBACK, $clean ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the firewall checks every request, whoever sent it, and changes nothing.
		$server = array_fill_keys( array( 'REQUEST_URI', 'REQUEST_METHOD', 'CONTENT_TYPE', 'HTTP_USER_AGENT', 'SERVER_ADDR' ), '' );
		$known  = (bool) $_COOKIE;
		foreach ( $_SERVER as $key => $value ) {
			if ( isset( $server[ $key ] ) ) {
				$server[ $key ] = self::clean_text( $value );
			} elseif ( in_array( $key, array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER' ), true ) ) {
				$known = $known || ! empty( $value );
			}
		}
		// WordPress's own cookies (sign-in, test, and post password) stay unread.
		$names   = array_filter(
			array_keys( $_COOKIE ),
			static function ( $name ) {
				return 0 !== strpos( (string) $name, 'wordpress_' ) && 0 !== strpos( (string) $name, 'wp-postpass_' );
			}
		);
		$cookies = filter_var( array_intersect_key( $_COOKIE, array_flip( $names ) ), FILTER_CALLBACK, $clean );
		$files = array();
		foreach ( $_FILES as $name => $file ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the firewall checks every upload, whichever form sent it, and changes nothing.
			if ( is_array( $file ) && isset( $file['name'], $file['tmp_name'] ) ) {
				$files[ self::clean_text( $name ) ] = array(
					'name'     => self::clean_values( $file['name'] ),
					'tmp_name' => map_deep( $file['tmp_name'], 'wp_normalize_path' ),
				);
			}
		}
		return array(
			'uri'       => '' === $server['REQUEST_URI'] ? '/' : $server['REQUEST_URI'],
			'method'    => strtoupper( preg_replace( '/[^A-Za-z]/', '', $server['REQUEST_METHOD'] ) ),
			'type'      => $server['CONTENT_TYPE'],
			'ua'        => $server['HTTP_USER_AGENT'],
			'ip'        => (string) filter_var( Perdita_Client_IP::get(), FILTER_VALIDATE_IP ),
			'server_ip' => (string) filter_var( $server['SERVER_ADDR'], FILTER_VALIDATE_IP ),
			'get'       => is_array( $get ) ? self::clean_values( $get ) : array(),
			'post'      => is_array( $post ) ? self::clean_values( $post ) : array(),
			'cookie'    => is_array( $cookies ) ? self::clean_values( $cookies ) : array(),
			'files'     => $files,
			'body'      => array( __CLASS__, 'body' ),
			'known'     => $known,
		);
	}

	/**
	 * The request body. The rules ask for it on a JSON request alone, decode
	 * it, and sanitize each decoded value with clean_values().
	 *
	 * @return string
	 */
	public static function body() {
		return (string) file_get_contents( 'php://input' );
	}

	/**
	 * Sanitize one request value: valid UTF-8, and no control character but
	 * tab and line breaks. A null byte becomes the visible mark for one, which
	 * two rules look for, and any other control character a space.
	 *
	 * sanitize_text_field() would delete the tags, percent codes, and line
	 * breaks the rules exist to find, so an attack would pass. Nothing prints,
	 * saves, or runs what this returns: the rules match it, and a log entry
	 * takes a short excerpt through log_text(), which removes angle brackets
	 * and quotes. The Security screen escapes the entry again.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_text( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = wp_scrub_utf8( (string) $value );
		$text = str_replace( "\0", Perdita_Firewall_Rules::NULL_MARK, $text );
		return (string) preg_replace( '/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $text );
	}

	/**
	 * clean_text() over nested values and their names. Numbers and booleans
	 * from a JSON body stay as they are.
	 *
	 * @param mixed $values Value or array.
	 * @return mixed
	 */
	public static function clean_values( $values ) {
		if ( ! is_array( $values ) ) {
			return is_string( $values ) ? self::clean_text( $values ) : $values;
		}
		$out = array();
		foreach ( $values as $name => $value ) {
			$out[ is_int( $name ) ? $name : self::clean_text( $name ) ] = self::clean_values( $value );
		}
		return $out;
	}

	/* ---------- waiting for init ---------- */

	/**
	 * Whether a block waits for init: a content match, on a request WordPress
	 * may know the sender of. A made-up cookie gains nothing, since settle()
	 * blocks everyone without the capability.
	 *
	 * @param array $verdict Verdict.
	 * @param bool  $known   Whether the request has a cookie or an Authorization header.
	 * @return bool
	 */
	public static function should_wait( array $verdict, $known ) {
		return $known && 'block' === $verdict['action'] && in_array( $verdict['category'], self::DEFERRABLE, true );
	}

	/**
	 * Keep a match for init. Nothing the visitor sends picks a later point.
	 *
	 * @param array $verdict Verdict.
	 * @param array $request From request().
	 */
	public static function wait( array $verdict, array $request ) {
		$verdict['notes'][] = 'deferred';
		self::$pending      = array(
			'verdict' => $verdict,
			'request' => $request,
		);
		add_action( 'init', array( __CLASS__, 'settle' ), PHP_INT_MIN );
		// A request that ends before init still gets the 403, unless the code
		// that ended it already sent output. WordPress flushes PHP's output
		// buffer on its own shutdown callback, so this one goes first.
		add_action( 'shutdown', array( __CLASS__, 'settle_early_exit' ), PHP_INT_MIN );
	}

	/**
	 * init callback: allow a user with the capability, and block anyone else.
	 */
	public static function settle() {
		$pending = self::$pending;
		if ( null === $pending ) {
			return;
		}
		$verdict = self::resolve( self::can_trust( self::settings()['fw_trust_roles'] ) );
		self::finish( $verdict, $pending['request'] );
	}

	/**
	 * shutdown callback for a request that ended before init. Some of
	 * WordPress ran by then, so the log says 'monitor' (matched, not stopped).
	 */
	public static function settle_early_exit() {
		$pending = self::$pending;
		if ( null === $pending ) {
			return;
		}
		$verdict            = self::resolve( false );
		$verdict['action']  = 'monitor';
		$verdict['notes'][] = 'unsettled';
		self::$last         = $verdict;
		$ref                = self::log( $verdict, $pending['request'] );
		if ( ! headers_sent() ) {
			while ( ob_get_level() > 0 && ob_end_clean() ) {
				continue;
			}
			self::respond( $ref );
		}
	}

	/**
	 * Close the waiting match.
	 *
	 * @param bool $can Whether the visitor has the capability.
	 * @return array The verdict.
	 */
	public static function resolve( $can ) {
		$pending       = self::$pending;
		self::$pending = null;
		$verdict       = $pending['verdict'];
		if ( $can ) {
			$verdict['action'] = 'allow';
			$verdict['reason'] = 'trusted_user';
		}
		self::$last = $verdict;
		return $verdict;
	}

	/**
	 * Whether a match waits for init.
	 *
	 * @return bool
	 */
	public static function has_pending() {
		return null !== self::$pending;
	}

	/**
	 * Whether WordPress knows this visitor as a user with the capability:
	 * the signed-in user, or the owner of an application password. WordPress
	 * checks an application password only once the REST API starts, after
	 * init, so this asks its own function a little earlier.
	 *
	 * @param string $cap Capability.
	 * @return bool
	 */
	private static function can_trust( $cap ) {
		$cap = is_string( $cap ) && '' !== $cap ? $cap : 'edit_posts';
		if ( current_user_can( $cap ) ) {
			return true;
		}
		add_filter( 'application_password_is_api_request', '__return_true', 99 );
		$user_id = (int) wp_validate_application_password( false );
		remove_filter( 'application_password_is_api_request', '__return_true', 99 );
		return $user_id > 0 && user_can( $user_id, $cap );
	}

	/* ---------- answer ---------- */

	/**
	 * Send the 403 page and stop. The text is plain English: WordPress loads
	 * translations later than plugins_loaded.
	 *
	 * @param string $ref Log reference.
	 */
	private static function respond( $ref ) {
		status_header( 403 ); // wp_die() sets no status for XML-RPC.
		wp_die(
			'We blocked your request. If you think that\'s a mistake, send the site owner this reference: <code>' . esc_html( $ref ) . '</code>',
			'Request blocked',
			array( 'response' => 403 )
		);
	}

	/* ---------- log ---------- */

	/**
	 * The log table. A network has one, with the main site's prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return ( is_multisite() ? $wpdb->get_blog_prefix( self::main_site_id() ) : $wpdb->prefix ) . 'perdita_firewall_log';
	}

	/**
	 * Create the log table once, on the first save with the firewall on or the
	 * first match.
	 */
	public static function install() {
		global $wpdb;
		$done = is_multisite() ? get_network_option( get_main_network_id(), self::DB_OPTION ) : get_option( self::DB_OPTION );
		if ( self::DB_VERSION === $done ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created bigint(20) unsigned NOT NULL DEFAULT 0,
			ref varchar(16) NOT NULL DEFAULT '',
			entry text NOT NULL,
			PRIMARY KEY  (id),
			KEY created (created)
			) {$wpdb->get_charset_collate()};"
		);
		if ( is_multisite() ) {
			update_network_option( get_main_network_id(), self::DB_OPTION, self::DB_VERSION );
		} else {
			update_option( self::DB_OPTION, self::DB_VERSION, true );
		}
	}

	/**
	 * Add one entry. Every 50th drops entries past LOG_DAYS and LOG_ROWS.
	 *
	 * @param array $verdict Verdict.
	 * @param array $request From request().
	 * @return string The reference.
	 */
	public static function log( array $verdict, array $request ) {
		global $wpdb;
		$ref   = bin2hex( random_bytes( 6 ) );
		$entry = array(
			'time'     => time(),
			'ref'      => $ref,
			'action'   => 'block' === $verdict['action'] ? 'block' : 'monitor',
			'rule'     => self::log_text( $verdict['rule'], 64 ),
			'category' => self::log_text( $verdict['category'], 32 ),
			'field'    => substr( (string) preg_replace( '/[^A-Za-z0-9_.:\[\]-]/', '', (string) $verdict['field'] ), 0, 100 ),
			'match'    => self::log_match( $verdict ),
			'ip'       => self::log_text( $verdict['ip'], 45 ),
			'method'   => substr( (string) $request['method'], 0, 10 ),
			'uri'      => self::log_text( self::withhold_pairs( (string) $request['uri'] ), 500 ),
			'ua'       => self::log_text( $request['ua'], 300 ),
		);
		self::install();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the firewall's own log table.
			self::table(),
			array(
				'created' => $entry['time'],
				'ref'     => $ref,
				'entry'   => wp_json_encode( $entry ),
			),
			array( '%d', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		if ( $id > 0 && 0 === $id % 50 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %d OR id <= %d', self::table(), time() - self::LOG_DAYS * DAY_IN_SECONDS, max( 0, $id - self::LOG_ROWS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the firewall's own log table.
		}
		return $ref;
	}

	/**
	 * The newest log entries, newest first.
	 *
	 * @param int $limit How many.
	 * @return array[]
	 */
	public static function recent( $limit = 50 ) {
		global $wpdb;
		$done = is_multisite() ? get_network_option( get_main_network_id(), self::DB_OPTION ) : get_option( self::DB_OPTION );
		$out  = array();
		if ( self::DB_VERSION === $done ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT entry FROM %i WHERE created >= %d ORDER BY id DESC LIMIT %d', self::table(), time() - self::LOG_DAYS * DAY_IN_SECONDS, $limit ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the firewall's own log, read on its admin screen.
				$entry = json_decode( $row, true );
				if ( is_array( $entry ) && ! empty( $entry['ref'] ) ) {
					$out[] = $entry;
				}
			}
		}
		/**
		 * The firewall log the Security screen shows. An add-on with a log of
		 * its own adds entries of the same shape.
		 *
		 * @param array[] $out   Entries, newest first.
		 * @param int     $limit Most entries the screen shows.
		 */
		$all = apply_filters( 'perdita_firewall_recent_entries', $out, (int) $limit );
		return is_array( $all ) ? array_filter( $all, 'is_array' ) : $out;
	}

	/**
	 * Text for a log entry: no control character, angle bracket, or quote,
	 * cut to $max bytes.
	 *
	 * @param mixed $value Text.
	 * @param int   $max   Most bytes kept.
	 * @return string
	 */
	public static function log_text( $value, $max ) {
		$text = is_scalar( $value ) ? wp_scrub_utf8( (string) $value ) : '';
		$text = (string) preg_replace( '/[\x00-\x1F\x7F<>"\'`]/', '', $text );
		return wp_scrub_utf8( substr( $text, 0, (int) $max ) );
	}

	/**
	 * A log entry's excerpt: up to 120 bytes around the match, or a fixed
	 * marker when the field's name says its value is a secret. The same for a
	 * JSON body PHP can't decode, since no name says what's in the excerpt.
	 *
	 * @param array $verdict Verdict.
	 * @return string
	 */
	public static function log_match( array $verdict ) {
		if ( 'json:' === $verdict['field'] && 'anomaly' !== $verdict['category'] ) {
			return self::WITHHELD;
		}
		if ( self::secret_name( preg_replace( '/^[a-z]+:/', '', (string) $verdict['field'] ) ) ) {
			return self::WITHHELD;
		}
		return self::log_text( self::withhold_pairs( (string) $verdict['match'] ), 120 );
	}

	/**
	 * Whether a parameter or cookie name says its value is a secret. A
	 * bracketed or dotted name counts when any part of it does, such as
	 * user[pass].
	 *
	 * @param mixed $name Name.
	 * @return bool
	 */
	public static function secret_name( $name ) {
		$name = trim( rawurldecode( (string) $name ) );
		foreach ( array_merge( array( $name ), preg_split( '/[.\[\]]+/', $name, -1, PREG_SPLIT_NO_EMPTY ) ) as $part ) {
			if ( 1 === preg_match( self::SECRET_NAMES, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Text with the value of each secret name=value pair withheld: a URL, or
	 * a form a script sent as one string. The same for a "name":"value" pair
	 * of JSON inside a field.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function withhold_pairs( $text ) {
		if ( false !== strpos( $text, ':' ) ) {
			$text = (string) preg_replace_callback(
				'/(["\'])([^"\'\\\\]{1,200})(\\\\*["\']\s*:\s*)("(?:[^"\\\\]|\\\\.)*+|\\\\+"(?:[^"\\\\]|\\\\[^"])*+|\\\\*\'[^\']*+|[^,}\]\s]+)/s',
				static function ( $m ) {
					$quote = substr( $m[4], 0, strcspn( $m[4], '"\'' ) + 1 );
					return self::secret_name( $m[2] ) ? $m[1] . $m[2] . $m[3] . ( 1 === preg_match( '/^\\\\*["\']$/', $quote ) ? $quote : '' ) . self::WITHHELD : $m[0];
				},
				$text
			);
		}
		if ( false === strpos( $text, '=' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/(^|[?&;])([^=&?;#\s]{1,200})=([^&#\s]*)/',
			static function ( $m ) {
				return self::secret_name( $m[2] ) ? $m[1] . $m[2] . '=' . self::WITHHELD : $m[0];
			},
			$text
		);
	}

	/**
	 * The exclusion an Allow click writes for one log entry: the rule id, the
	 * request path as the rules compare it, and the parameter name.
	 *
	 * @param array $entry Log entry.
	 * @return array|null
	 */
	public static function exclusion_for_entry( array $entry ) {
		$rule = isset( $entry['rule'] ) ? (string) $entry['rule'] : '';
		if ( '' === Perdita_Firewall_Rules::category_of( $rule ) ) {
			return null; // An add-on's rule has no exclusion here.
		}
		$path  = (string) wp_parse_url( isset( $entry['uri'] ) ? (string) $entry['uri'] : '/', PHP_URL_PATH );
		$field = isset( $entry['field'] ) ? (string) $entry['field'] : '';
		return array(
			'rule'  => $rule,
			'path'  => Perdita_Firewall_Rules::exclusion_path( $path ),
			'param' => preg_match( '/^(?:query|post|json|cookie|file):(.+)$/', $field, $m ) ? $m[1] : '',
		);
	}

	/**
	 * admin-post handler for the Allow button on a log entry.
	 */
	public static function handle_allow() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'perdita-core' ), 403 );
		}
		$ref = isset( $_GET['ref'] ) ? preg_replace( '/[^a-f0-9]/', '', sanitize_text_field( wp_unslash( $_GET['ref'] ) ) ) : '';
		check_admin_referer( 'perdita_firewall_allow_' . $ref );
		$msg     = __( 'We couldn\'t find that log entry.', 'perdita-core' );
		$entries = array();
		if ( self::on_sub_site() ) {
			// The network's log and exclusions belong to the main site.
			$msg = self::network_message();
		} else {
			$entries = self::recent( 500 );
		}
		foreach ( $entries as $entry ) {
			if ( ! isset( $entry['ref'] ) || $entry['ref'] !== $ref ) {
				continue;
			}
			$ex = self::exclusion_for_entry( $entry );
			if ( ! $ex ) {
				$msg = __( 'You can\'t allow this entry on this screen.', 'perdita-core' );
				break;
			}
			$settings = get_option( self::OPTION, array() );
			$settings = is_array( $settings ) ? $settings : array();
			$list     = isset( $settings['fw_exclusions'] ) && is_array( $settings['fw_exclusions'] ) ? $settings['fw_exclusions'] : array();
			$list[]   = $ex;

			$settings['fw_exclusions'] = Perdita_Security_Firewall_Admin::sanitize_exclusions( $list );
			update_option( self::OPTION, $settings );
			/* translators: 1: rule id, 2: path. */
			$msg = sprintf( __( 'You allowed %1$s on %2$s.', 'perdita-core' ), $ex['rule'], $ex['path'] . ( '' !== $ex['param'] ? ' (' . $ex['param'] . ')' : '' ) );
			break;
		}
		wp_safe_redirect( add_query_arg( 'perdita_msg', rawurlencode( $msg ), wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=perdita-security' ) ) );
		exit;
	}

	/* ---------- uninstall ---------- */

	/**
	 * Drop the log table and its version. The settings go with the Security
	 * module's option.
	 */
	public static function uninstall() {
		global $wpdb;
		if ( self::on_sub_site() ) {
			return; // The main site's pass drops the network's log.
		}
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the firewall's own log table, at uninstall.
		if ( is_multisite() ) {
			delete_network_option( get_main_network_id(), self::DB_OPTION );
		} else {
			delete_option( self::DB_OPTION );
		}
	}
}
