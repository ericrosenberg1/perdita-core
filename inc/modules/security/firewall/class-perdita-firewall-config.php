<?php
/**
 * Perdita Firewall, the WordPress side: compiles the settings into one JSON
 * file, runs the engine in plugin mode, issues the trust cookie, and cleans
 * up on deactivate and uninstall.
 *
 * Everything it stores sits in uploads/perdita-core/ (base_dir()):
 *   firewall/config-<32 hex>.json   the compiled config
 *   firewall/log/                   the log, plain text under random names
 *   firewall/trust/                 one small file per trust token
 *   firewall-loader/bootstrap.php   only with the auto_prepend_file loader.
 *                                   PHP runs this file before WordPress, so
 *                                   it's the one file here that has to be
 *                                   PHP.
 * With uploads on object storage, that folder is on the local disk instead:
 * wp-content/uploads/perdita-core/. Each folder denies web requests. Versions before 0.19.44 kept these in
 * wp-content, and upgrade() moves them.
 *
 * perdita-core.php calls register() on every request. It costs two autoloaded
 * option reads and a handful of add_action() calls.
 *
 * Extension points:
 *   - filter perdita_firewall_config( array $config, array $settings ):
 *     change the compiled config. The compiler parses 'ip_allowlist' into
 *     ranges after the filter runs.
 *   - Perdita_Firewall::last_verdict() returns this request's verdict.
 *   - Perdita_Firewall_Config::compile() rebuilds the file.
 *   - Perdita_Firewall_Config::on_sub_site() says whether this request runs
 *     on a network's sub-site. The firewall folder, the bootstrap, and the
 *     loaders serve every site in a network, so on multisite the main site's
 *     settings alone build them: compile() on a sub-site writes, deletes,
 *     and changes nothing, and a sub-site's screens send the owner to the
 *     main site.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

class Perdita_Firewall_Config {

	/**
	 * The plugin's folder under uploads.
	 */
	const FOLDER = 'perdita-core';

	/**
	 * Option with the trust cookie key versions before 0.19.44 signed with.
	 * Only deleted now.
	 */
	const KEY_OPTION = 'perdita_firewall_key';

	/**
	 * Option (a network option on multisite) naming the folder the last
	 * compile wrote to: root (the content folder then, so a copied site
	 * never uses another site's folder), dir, and name (the random part of
	 * the config's file name).
	 */
	const STORE_OPTION = 'perdita_firewall_store';

	/**
	 * Option that keeps two requests from running upgrade() at once.
	 */
	const UPGRADE_LOCK = 'perdita_firewall_upgrade_lock';

	/**
	 * Most trust tokens kept at once.
	 */
	const TRUST_MAX = 5000;

	/**
	 * How long the browser keeps the trust cookie. The token in it verifies
	 * for Perdita_Firewall::TRUST_TTL at most, and init renews it.
	 */
	const COOKIE_LIFE = 1209600;

	/**
	 * Option holding the last loader result, for the settings screen.
	 */
	const STATE_OPTION = 'perdita_firewall_loader_state';

	/**
	 * First line marker of every file this class writes.
	 */
	const MARKER = 'Perdita Firewall';

	/**
	 * Every rule category, all on once the firewall is on.
	 */
	const CATEGORIES = array( 'sqli', 'xss', 'traversal', 'rfi', 'php_upload', 'bad_bots', 'probes', 'xmlrpc' );

	/**
	 * One-off event on the main site: recompile after a site joined, left,
	 * or changed its domain during a sub-site's request.
	 */
	const RECOMPILE_EVENT = 'perdita_firewall_recompile';

	/**
	 * Most site domains a network's config lists for rfi-002, so config.php
	 * stays small.
	 */
	const MAX_HOSTS = 1000;

	/**
	 * Whether the next compile may add a prepend block (an owner save).
	 *
	 * @var bool
	 */
	private static $allow_server_config = true;

	/* ---------- wiring ---------- */

	/**
	 * Hook everything. Runs from perdita-core.php on every request.
	 */
	public static function register() {
		add_action( 'add_option_perdita_security_settings', array( __CLASS__, 'on_add' ), 10, 2 );
		add_action( 'update_option_perdita_security_settings', array( __CLASS__, 'on_update' ), 10, 2 );
		// wporg-strip:start
		add_action( 'add_option_perdita_security_pro_settings', array( __CLASS__, 'on_add' ), 10, 2 );
		add_action( 'update_option_perdita_security_pro_settings', array( __CLASS__, 'on_update' ), 10, 2 );
		// wporg-strip:end
		add_action( 'update_option_perdita_core', array( __CLASS__, 'on_module_state' ), 10, 2 );
		add_action( 'add_option_perdita_core', array( __CLASS__, 'on_add' ), 10, 2 );
		add_action( 'admin_post_perdita_firewall_allow', array( __CLASS__, 'handle_allow' ) );
		if ( is_multisite() ) {
			// Every site's domain is a host rfi-002 accepts.
			add_action( 'wp_initialize_site', array( __CLASS__, 'on_site_change' ), 100 );
			add_action( 'wp_update_site', array( __CLASS__, 'on_site_change' ), 10, 2 );
			add_action( 'wp_delete_site', array( __CLASS__, 'on_site_change' ) );
			add_action( self::RECOMPILE_EVENT, array( __CLASS__, 'compile_quiet' ) );
		}

		if ( self::on_sub_site() ) {
			// The main site's settings built this network's config, so a
			// sub-site runs it whatever its own settings say. A trust token
			// from here verifies on this site alone.
			$config = self::active_config();
			if ( '' !== $config ) {
				add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
				add_action( 'init', array( __CLASS__, 'refresh_trust_cookie' ), 1 );
				add_action( 'wp_logout', array( __CLASS__, 'clear_trust_cookie' ) );
				if ( ! defined( 'PERDITA_FIREWALL_LOADED' ) ) {
					self::load_engine();
					Perdita_Firewall::boot( $config, 'plugin' );
				}
			}
			return;
		}
		if ( ! self::active() ) {
			if ( is_admin() && is_dir( self::old_dir() . 'log' ) ) {
				add_action( 'admin_init', array( __CLASS__, 'upgrade_log' ) );
			}
			return;
		}
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'wp_logout', array( __CLASS__, 'clear_trust_cookie' ) );
		add_action( 'init', array( __CLASS__, 'refresh_trust_cookie' ), 1 );
		if ( self::needs_upgrade() ) {
			// Late on init, once every add-on's config filter is in.
			add_action( 'init', array( __CLASS__, 'upgrade' ), PHP_INT_MAX );
		}

		// Plugin mode, and the fallback for mu and prepend when that loader
		// isn't running yet: the engine runs here unless an earlier loader ran.
		$config = defined( 'PERDITA_FIREWALL_LOADED' ) ? '' : self::active_config();
		if ( '' !== $config ) {
			self::load_engine();
			Perdita_Firewall::boot( $config, 'plugin' );
		}
	}

	/**
	 * Whether the security module and the firewall are both on, from the
	 * autoloaded options.
	 *
	 * @return bool
	 */
	public static function active() {
		$core = get_option( 'perdita_core', array() );
		if ( ! is_array( $core ) || empty( $core['modules']['security'] ) ) {
			return false;
		}
		$settings = get_option( 'perdita_security_settings', array() );
		return is_array( $settings ) && ! empty( $settings['firewall'] );
	}

	/**
	 * The site whose settings build the firewall on multisite: the main site
	 * of the main network, since every network in an install shares one
	 * wp-content folder.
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
	 * Whether this request runs on a sub-site of a network. A sub-site never
	 * builds, changes, or removes the firewall's files and loaders.
	 *
	 * @return bool
	 */
	public static function on_sub_site() {
		return is_multisite() && get_current_blog_id() !== self::main_site_id();
	}

	/**
	 * Whether the network's firewall is on: compile() keeps the config file
	 * only while the main site has the module and the firewall on.
	 *
	 * @return bool
	 */
	public static function network_on() {
		return '' !== self::active_config();
	}

	/**
	 * The main site's Security screen, for the link a sub-site shows to a
	 * super admin.
	 *
	 * @return string The URL, or '' when the main site has no such screen.
	 */
	public static function main_site_screen_url() {
		return self::main_screen_url( 'perdita-security', 'security', '' );
	}

	/**
	 * A Perdita screen on the main site, or '' when the main site doesn't run
	 * Core, the plugin that adds the screen, or the module behind it, so a
	 * link would open a dead screen.
	 *
	 * @param string $page   Admin page slug.
	 * @param string $module Module id in perdita_core's modules.
	 * @param string $file   Basename of the plugin that adds the screen, or '' for Core.
	 * @return string
	 */
	public static function main_screen_url( $page, $module, $file ) {
		$main = self::main_site_id();
		if ( ! $main ) {
			return '';
		}
		$network = get_network_option( get_main_network_id(), 'active_sitewide_plugins', array() );
		$network = is_array( $network ) ? $network : array();
		$site    = get_blog_option( $main, 'active_plugins', array() );
		$site    = is_array( $site ) ? $site : array();
		foreach ( array_unique( array_filter( array( plugin_basename( PERDITA_CORE_FILE ), (string) $file ) ) ) as $plugin ) {
			if ( ! isset( $network[ $plugin ] ) && ! in_array( $plugin, $site, true ) ) {
				return '';
			}
		}
		$state = get_blog_option( $main, 'perdita_core', array() );
		if ( ! is_array( $state ) || empty( $state['modules'][ $module ] ) ) {
			return '';
		}
		return get_admin_url( $main, 'admin.php?page=' . $page );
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
	 * The security settings merged over the firewall defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		if ( class_exists( 'Perdita_Security' ) && method_exists( 'Perdita_Security', 'get_settings' ) ) {
			$settings = Perdita_Security::get_settings();
		} else {
			$settings = get_option( 'perdita_security_settings', array() );
			$settings = is_array( $settings ) ? $settings : array();
		}
		return array_merge( self::defaults(), $settings );
	}

	/**
	 * Defaults for the firewall keys. Perdita_Security::defaults() carries
	 * the same values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'firewall'       => false,
			'firewall_mode'  => 'monitor',
			'firewall_load'  => 'plugin',
			'fw_rules'       => array_fill_keys( self::CATEGORIES, true ),
			'fw_trust_roles' => 'edit_posts',
			'fw_exclusions'  => array(),
			'ip_allowlist'   => array(),
			'disable_xmlrpc' => false,
		);
	}

	/**
	 * add_option_* callback.
	 */
	public static function on_add() {
		self::compile();
	}

	/**
	 * update_option_* callback.
	 */
	public static function on_update() {
		self::compile();
	}

	/**
	 * update_option_perdita_core callback: recompile, and tear the security
	 * module's server config down when the module went off.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public static function on_module_state( $old, $new ) {
		$was = is_array( $old ) && ! empty( $old['modules']['security'] );
		$now = is_array( $new ) && ! empty( $new['modules']['security'] );
		if ( $was && ! $now ) {
			self::teardown_security();
		}
		self::compile();
	}

	/**
	 * Call the security module's own teardown (uploads .htaccess block, core
	 * check cron) when that method exists.
	 */
	public static function teardown_security() {
		$file = dirname( __DIR__ ) . '/class-perdita-security.php';
		if ( ! class_exists( 'Perdita_Security' ) && is_readable( $file ) ) {
			require_once $file;
		}
		if ( class_exists( 'Perdita_Security' ) && method_exists( 'Perdita_Security', 'teardown' ) ) {
			Perdita_Security::teardown();
		}
	}

	/* ---------- paths ---------- */

	/**
	 * Where the last compile wrote, when that still describes this site.
	 *
	 * @return array root, dir, and name, or an empty array.
	 */
	public static function store() {
		$store = is_multisite() ? get_network_option( get_main_network_id(), self::STORE_OPTION, array() ) : get_option( self::STORE_OPTION, array() );
		if ( ! is_array( $store ) || ! isset( $store['root'], $store['dir'], $store['name'] ) || self::content_root() !== $store['root'] || ! preg_match( '/^[0-9a-f]{32}\z/', (string) $store['name'] ) ) {
			return array();
		}
		return $store;
	}

	/**
	 * Remember the folder and the config's random name. The stored folder
	 * wins over wp_upload_dir() on later requests, since the firewall runs
	 * before plugins that filter upload_dir have loaded.
	 */
	private static function save_store() {
		if ( self::store() ) {
			return;
		}
		$store = array(
			'root' => self::content_root(),
			'dir'  => self::base_dir(),
			'name' => bin2hex( random_bytes( 16 ) ),
		);
		if ( is_multisite() ) {
			update_network_option( get_main_network_id(), self::STORE_OPTION, $store );
		} else {
			update_option( self::STORE_OPTION, $store, true );
		}
	}

	/**
	 * Forget the folder and the config's name.
	 */
	private static function delete_store() {
		if ( is_multisite() ) {
			delete_network_option( get_main_network_id(), self::STORE_OPTION );
		} else {
			delete_option( self::STORE_OPTION );
		}
	}

	/**
	 * The content folder, to tell this site from a copy of it.
	 *
	 * @return string
	 */
	private static function content_root() {
		return wp_normalize_path( WP_CONTENT_DIR );
	}

	/**
	 * The plugin's own folder under uploads. A network has one firewall, in
	 * the main site's uploads.
	 *
	 * @return string Absolute path with a trailing slash.
	 */
	public static function base_dir() {
		$store = self::store();
		if ( $store ) {
			$dir = $store['dir'];
		} else {
			$away = self::on_sub_site();
			if ( $away ) {
				switch_to_blog( self::main_site_id() );
			}
			$uploads = wp_upload_dir( null, false );
			if ( $away ) {
				restore_current_blog();
			}
			$base = (string) $uploads['basedir'];
			if ( wp_is_stream( $base ) ) {
				// Uploads on object storage: PHP can't lock, rename, or
				// include files there, so use the local uploads folder.
				$base = self::content_root() . '/uploads';
			}
			$dir = trailingslashit( wp_normalize_path( $base ) ) . self::FOLDER . '/';
		}
		/**
		 * The plugin's own folder under uploads. Tests point it elsewhere.
		 *
		 * @param string $dir Absolute path with a trailing slash.
		 */
		return trailingslashit( (string) apply_filters( 'perdita_firewall_base_dir', $dir ) );
	}

	/**
	 * Whether this site's uploads folder is a stream wrapper (object
	 * storage), so the firewall keeps its files on the local disk.
	 *
	 * @return bool
	 */
	public static function uploads_are_remote() {
		$uploads = wp_upload_dir( null, false );
		return wp_is_stream( (string) $uploads['basedir'] );
	}

	/**
	 * @return string The firewall folder, with a trailing slash.
	 */
	public static function dir() {
		/**
		 * Folder for the compiled config, the trust tokens, and the log.
		 * Tests point it elsewhere.
		 *
		 * @param string $dir Absolute path with a trailing slash.
		 */
		return trailingslashit( (string) apply_filters( 'perdita_firewall_dir', self::base_dir() . 'firewall/' ) );
	}

	/**
	 * The nginx rule that keeps visitors out of the plugin's uploads folder.
	 * nginx reads neither the folder's .htaccess nor its web.config. No file
	 * in the folder needs a browser request: PHP reads them from disk.
	 *
	 * @return string One nginx location block.
	 */
	public static function nginx_rule() {
		$home    = is_multisite() ? get_home_url( self::main_site_id(), '/' ) : home_url( '/' );
		$uploads = wp_upload_dir( null, false );
		$path    = self::url_path( (string) wp_parse_url( $home, PHP_URL_PATH ), Perdita_Core::site_root(), self::base_dir(), trailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) ) . self::FOLDER . '/' );
		return 'location ^~ ' . $path . ' { deny all; }';
	}

	/**
	 * The URL path nginx serves a folder from: the home URL's path plus the
	 * folder's place under the site root. A folder outside the root falls
	 * back to its public URL's path. That URL alone misleads when it points
	 * at a CDN, since the origin still serves the folder at its own path.
	 *
	 * @param string $home_path home_url()'s path.
	 * @param string $root      The site root on disk.
	 * @param string $dir       The folder.
	 * @param string $url_path  The folder's public URL path.
	 * @return string A path with a slash at each end.
	 */
	public static function url_path( $home_path, $root, $dir, $url_path ) {
		$root = trailingslashit( wp_normalize_path( (string) $root ) );
		$dir  = trailingslashit( wp_normalize_path( (string) $dir ) );
		if ( '/' !== $root && 0 === strpos( $dir, $root ) ) {
			$path = trim( (string) $home_path, '/' ) . '/' . trim( substr( $dir, strlen( $root ) ), '/' );
		} else {
			$path = (string) $url_path;
		}
		$path = trim( $path, '/' );
		return '' === $path ? '/' : '/' . $path . '/';
	}

	/**
	 * @return string The compiled config: data, never code.
	 */
	public static function config_path() {
		$store = self::store();
		return self::dir() . ( $store ? 'config-' . $store['name'] . '.json' : 'config.json' );
	}

	/**
	 * The config the engine runs from now: the compiled one, or the file an
	 * earlier version left until upgrade() replaces it.
	 *
	 * @return string Path, or '' while the firewall is off.
	 */
	public static function active_config() {
		// The old file goes as soon as the new one is written, so one that's
		// there is the newer of the two.
		foreach ( array( self::old_dir() . 'config.php', self::store() ? self::config_path() : '' ) as $path ) {
			if ( '' !== $path && is_file( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * @return string The log folder.
	 */
	public static function log_dir() {
		return self::dir() . 'log/';
	}

	/**
	 * The log files for one day. For an add-on that reads the log.
	 *
	 * @param string $day Y-m-d (UTC), or '' for every day.
	 * @return string[] Paths, oldest day first.
	 */
	public static function log_files( $day = '' ) {
		self::load_engine();
		return Perdita_Firewall::log_files( self::log_dir(), $day );
	}

	/**
	 * @return string The trust token folder.
	 */
	public static function trust_dir() {
		return self::dir() . 'trust/';
	}

	/**
	 * The bootstrap auto_prepend_file includes. It has its own folder beside the firewall folder, not in it, because PHP stops
	 * every request with a fatal error when auto_prepend_file names a missing
	 * file, and the emergency off switch is deleting the firewall folder. The
	 * plugin's own folder can't hold it for the same reason: WordPress
	 * deletes that folder on every update.
	 *
	 * @return string
	 */
	public static function bootstrap_path() {
		/**
		 * Path of the firewall bootstrap. Tests point it elsewhere.
		 *
		 * @param string $path Absolute path.
		 */
		return (string) apply_filters( 'perdita_firewall_bootstrap_path', self::base_dir() . 'firewall-loader/bootstrap.php' );
	}

	/**
	 * The firewall folder of versions before 0.19.44. Only read and deleted.
	 *
	 * @return string Absolute path with a trailing slash.
	 */
	public static function old_dir() {
		/**
		 * The old firewall folder. Tests point it elsewhere.
		 *
		 * @param string $dir Absolute path.
		 */
		return trailingslashit( (string) apply_filters( 'perdita_firewall_old_dir', self::content_root() . '/perdita-firewall/' ) );
	}

	/**
	 * The bootstrap of versions before 0.19.44. Only read and deleted.
	 *
	 * @return string Absolute path.
	 */
	public static function old_bootstrap_path() {
		/**
		 * The old bootstrap. Tests point it elsewhere.
		 *
		 * @param string $path Absolute path.
		 */
		return (string) apply_filters( 'perdita_firewall_old_bootstrap_path', self::content_root() . '/perdita-firewall-bootstrap.php' );
	}

	/**
	 * @return string The engine file.
	 */
	public static function engine_path() {
		return __DIR__ . '/class-perdita-firewall.php';
	}

	/**
	 * Load the engine class unless a loader already did. The engine file
	 * carries no class_exists() check of its own (see its docblock), and a
	 * bootstrap that names another copy's path may have declared the class
	 * first, so plugin code loads the engine through here and nowhere else.
	 */
	public static function load_engine() {
		if ( ! class_exists( 'Perdita_Firewall', false ) ) {
			require_once self::engine_path();
		}
	}

	/* ---------- upgrade from wp-content ---------- */

	/**
	 * Whether the firewall's files have to move: an earlier version wrote
	 * them (a site that went back to one and forward again included), or the
	 * site came from another folder.
	 *
	 * @return bool
	 */
	private static function needs_upgrade() {
		return ! self::store() || is_file( self::old_dir() . 'config.php' );
	}

	/**
	 * Whether this is the command line: WP-CLI, or cron through the php
	 * binary.
	 *
	 * @return bool
	 */
	private static function is_cli() {
		/** This filter is documented in Perdita_Firewall_Loader::prepend_kind(). */
		return 'cli' === (string) apply_filters( 'perdita_firewall_sapi', php_sapi_name() );
	}

	/**
	 * init callback while needs_upgrade() says so: compile once, which writes the new files, points the loader at
	 * the new bootstrap, and retires the old files. The old config keeps the
	 * firewall running until then. A failed run waits an hour. compile()
	 * leaves the move to a web request.
	 */
	public static function upgrade() {
		if ( ! self::needs_upgrade() || self::is_cli() || self::on_sub_site() || ! self::active() ) {
			return;
		}
		$since = (int) get_option( self::UPGRADE_LOCK, 0 );
		if ( $since > 0 && $since > time() - HOUR_IN_SECONDS ) {
			return;
		}
		delete_option( self::UPGRADE_LOCK );
		// add_option() inserts one row for one request, so it works as a lock.
		if ( ! add_option( self::UPGRADE_LOCK, time(), '', true ) ) {
			return;
		}
		self::compile_quiet();
		if ( ! self::needs_upgrade() ) {
			delete_option( self::UPGRADE_LOCK );
		}
	}

	/**
	 * admin_init callback while the firewall is off and an old log is still
	 * in wp-content: move the log, and drop the old folder.
	 */
	public static function upgrade_log() {
		if ( current_user_can( 'manage_options' ) && ! self::on_sub_site() && ! self::active() && self::ensure_dir() ) {
			self::retire_old_files();
		}
	}

	/**
	 * Once the new config is in place: carry the old log over as plain text,
	 * move files an add-on kept in the old folder, and delete what this
	 * plugin wrote there. A subfolder an add-on made stays where it is.
	 */
	private static function retire_old_files() {
		delete_option( self::KEY_OPTION );
		self::load_engine();
		$old = self::old_dir();
		if ( ! is_dir( $old ) || $old === self::dir() ) {
			return;
		}
		// The second list: requests this version logged under the old config.
		foreach ( array_merge( (array) glob( $old . 'log/*.log.php' ), Perdita_Firewall::log_files( $old . 'log/' ) ) as $file ) {
			self::convert_log( (string) $file );
		}
		self::delete_file( $old . 'config.php' );
		foreach ( (array) glob( $old . '*.*' ) as $file ) {
			$name = basename( (string) $file );
			if ( is_file( $file ) && ! in_array( $name, self::GUARD_FILES, true ) && ! file_exists( self::dir() . $name ) ) {
				@rename( $file, self::dir() . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- a file that can't move stays.
			}
		}
		self::remove_folder( $old . 'log/' );
		self::remove_folder( $old );
	}

	/**
	 * Copy one old log file's entries into a plain text file under a random
	 * name, then delete the old file. A day past LOG_DAYS only goes.
	 *
	 * @param string $file Old file, named Y-m-d.log.php, or a file log()
	 *                     wrote beside it.
	 */
	private static function convert_log( $file ) {
		$day = substr( basename( $file ), 0, 10 );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}\z/', $day ) && strcmp( $day, gmdate( 'Y-m-d', time() - Perdita_Firewall::LOG_DAYS * DAY_IN_SECONDS ) ) >= 0 ) {
			$rows = array_filter(
				(array) file( $file ),
				static function ( $row ) {
					return '{' === substr( (string) $row, 0, 1 );
				}
			);
			$have = self::log_files( $day );
			$to   = $have ? $have[0] : self::log_dir() . $day . '-' . bin2hex( random_bytes( 16 ) ) . '.log';
			if ( $rows && false === file_put_contents( $to, implode( '', $rows ), FILE_APPEND | LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the plugin's own log in uploads.
				return;
			}
		}
		wp_delete_file( $file );
	}

	/**
	 * Delete the old bootstrap once PHP can't still prepend it. A .user.ini
	 * stays cached for user_ini.cache_ttl seconds, and a prepend file that
	 * went missing is a fatal error on every request, so until then it stays
	 * (it does nothing without the old config) and the state carries
	 * old_bootstrap_until.
	 *
	 * @param array $state Loader state.
	 * @return array The state.
	 */
	public static function retire_old_bootstrap( array $state ) {
		$path = self::old_bootstrap_path();
		$prev = get_option( self::STATE_OPTION, array() );
		$wait = is_array( $prev ) && ! empty( $prev['old_bootstrap_until'] ) ? (int) $prev['old_bootstrap_until'] : 0;
		unset( $state['old_bootstrap_until'] );
		if ( ! is_file( $path ) || $path === self::bootstrap_path() ) {
			return $state;
		}
		require_once __DIR__ . '/class-perdita-firewall-loader.php';
		if ( Perdita_Firewall_Loader::may_prepend( $path ) ) {
			$wait = max( $wait, time() + max( HOUR_IN_SECONDS, (int) ini_get( 'user_ini.cache_ttl' ) ) + 60 );
		}
		if ( $wait > time() ) {
			$state['old_bootstrap_until'] = $wait;
			return $state;
		}
		self::delete_file( $path );
		return $state;
	}

	/**
	 * The deny guards in every folder this class makes. An earlier version
	 * wrote index.php in place of index.html.
	 */
	const GUARD_FILES = array( 'index.html', 'index.php', '.htaccess', 'web.config' );

	/**
	 * Delete a folder's guards, and the folder when nothing else is in it.
	 *
	 * @param string $folder Path with a trailing slash.
	 */
	private static function remove_folder( $folder ) {
		if ( ! is_dir( $folder ) || array_diff( (array) scandir( $folder ), array( '.', '..' ), self::GUARD_FILES ) ) {
			return;
		}
		foreach ( self::GUARD_FILES as $name ) {
			self::delete_file( $folder . $name );
		}
		@rmdir( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty folder of ours.
	}

	/* ---------- compile ---------- */

	/**
	 * The engine config for these settings, before it's written.
	 *
	 * @param array $settings Security settings (merged over defaults).
	 * @param bool  $module   Whether the security module is on.
	 * @return array
	 */
	public static function build( array $settings, $module ) {
		self::load_engine();
		$rules = is_array( $settings['fw_rules'] ) ? $settings['fw_rules'] : array();
		$cats  = array();
		foreach ( self::CATEGORIES as $cat ) {
			$cats[ $cat ] = ! array_key_exists( $cat, $rules ) || ! empty( $rules[ $cat ] );
		}
		$exclusions = array();
		foreach ( (array) $settings['fw_exclusions'] as $ex ) {
			if ( is_array( $ex ) && ! empty( $ex['rule'] ) && is_string( $ex['rule'] ) ) {
				$exclusions[] = array(
					'rule'  => (string) $ex['rule'],
					'path'  => isset( $ex['path'] ) ? (string) $ex['path'] : '',
					'param' => isset( $ex['param'] ) ? (string) $ex['param'] : '',
				);
			}
		}
		$enabled = $module && ! empty( $settings['firewall'] );
		$config  = array(
			'version'        => 1,
			'engine'         => Perdita_Firewall::VERSION,
			'compiled'       => time(),
			'enabled'        => $enabled,
			'mode'           => 'block' === $settings['firewall_mode'] ? 'block' : 'monitor',
			'rules'          => $cats,
			'exclusions'     => $exclusions,
			'ip_allowlist'   => array_values( array_filter( (array) $settings['ip_allowlist'], 'is_string' ) ),
			// wporg-strip:start
			'ip_blocklist'   => array(),
			// wporg-strip:end
			'cf_ranges'      => class_exists( 'Perdita_Client_IP' ) ? Perdita_Client_IP::cloudflare_ranges() : array(),
			'trust_proxy'    => ! empty( $settings['trust_proxy'] ),
			'proxy_ranges'   => class_exists( 'Perdita_Client_IP' ) ? Perdita_Client_IP::proxy_ranges() : array(),
			'host'           => strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'abspath'        => ABSPATH,
			'content_dir'    => WP_CONTENT_DIR,
			'fw_dir'         => self::dir(),
			'trust_cap'      => sanitize_key( is_string( $settings['fw_trust_roles'] ) && '' !== $settings['fw_trust_roles'] ? $settings['fw_trust_roles'] : 'edit_posts' ),
			'log_dir'        => self::log_dir(),
			'trust_dir'      => self::trust_dir(),
			'disable_xmlrpc' => ! empty( $settings['disable_xmlrpc'] ),
		);
		if ( is_multisite() ) {
			$config['hosts'] = self::hosts();
		}
		/**
		 * Change the compiled firewall config, such as adding ip_allowlist
		 * entries.
		 *
		 * @param array $config   The config so far.
		 * @param array $settings Core's security settings.
		 */
		$config = apply_filters( 'perdita_firewall_config', $config, $settings );
		if ( ! is_array( $config ) ) {
			$config = array( 'enabled' => false );
		}
		$config['allowlist'] = Perdita_Firewall::parse_ranges( isset( $config['ip_allowlist'] ) ? (array) $config['ip_allowlist'] : array() );
		// wporg-strip:start
		$config['blocklist'] = Perdita_Firewall::parse_ranges( isset( $config['ip_blocklist'] ) ? (array) $config['ip_blocklist'] : array() );
		// wporg-strip:end
		$config['cf_ranges'] = Perdita_Firewall::parse_ranges( isset( $config['cf_ranges'] ) ? (array) $config['cf_ranges'] : array() );

		$config['proxy_ranges'] = Perdita_Firewall::parse_ranges( isset( $config['proxy_ranges'] ) ? (array) $config['proxy_ranges'] : array() );
		foreach ( array( 'allowlist', 'blocklist' ) as $list ) {
			if ( ! isset( $config[ $list ] ) ) {
				continue;
			}
			if ( ! $config[ $list ]['v4'] && ! $config[ $list ]['v6'] ) {
				$config[ $list ] = array();
			}
		}
		return $config;
	}

	/**
	 * Every site's domain in the install, for rfi-002: a URL to any site in
	 * the network is no remote include. Every network shares the one
	 * firewall folder, so the list spans them all. A large network gets an
	 * empty list, and the rest stop at MAX_HOSTS.
	 *
	 * @return array Lowercase domain => true.
	 */
	public static function hosts() {
		if ( ! is_multisite() || wp_is_large_network() ) {
			return array();
		}
		$hosts = array();
		foreach ( get_sites(
			array(
				'number'                 => self::MAX_HOSTS,
				'update_site_meta_cache' => false,
			)
		) as $site ) {
			$domain = strtolower( (string) $site->domain );
			if ( '' !== $domain ) {
				$hosts[ $domain ] = true;
			}
		}
		ksort( $hosts );
		return $hosts;
	}

	/**
	 * wp_initialize_site, wp_update_site, and wp_delete_site: a domain joined
	 * or left the network, so the main site recompiles while the network's
	 * firewall runs. A sub-site's request may not load the main site's
	 * sections another plugin adds, so from a sub-site the main site recompiles on
	 * its next cron run instead.
	 *
	 * @param WP_Site|null $site The site.
	 * @param mixed        $old  The site before an update, else unused.
	 */
	public static function on_site_change( $site = null, $old = null ) {
		if ( $site instanceof WP_Site && $old instanceof WP_Site && strtolower( (string) $site->domain ) === strtolower( (string) $old->domain ) ) {
			return;
		}
		if ( ! self::network_on() ) {
			return;
		}
		if ( ! self::on_sub_site() ) {
			self::compile_quiet();
			return;
		}
		switch_to_blog( self::main_site_id() );
		if ( ! wp_next_scheduled( self::RECOMPILE_EVENT ) ) {
			wp_schedule_single_event( time(), self::RECOMPILE_EVENT );
		}
		restore_current_blog();
	}

	/**
	 * Write the config, the bootstrap, and the folder guards, then bring the
	 * chosen loader in line. With the firewall or the module off, the config
	 * file goes away and so do the mu-plugin and the prepend block.
	 *
	 * The command line never makes the folder or moves an earlier version's
	 * files. It can't tell how the web server runs PHP, so it can't repoint an
	 * auto_prepend_file line, and folders root makes there would lock the web
	 * server out. The files in place keep running, and the next web request
	 * compiles (upgrade()).
	 *
	 * Every compile also forgets the trust tokens, so a new trust capability
	 * counts at once. On a network's sub-site this changes nothing: the
	 * main site's settings alone build the network's firewall.
	 *
	 * @return array Loader state, see Perdita_Firewall_Loader::sync(). On a
	 *               sub-site, result 'network' and nothing else.
	 */
	public static function compile() {
		if ( self::on_sub_site() ) {
			return array(
				'mode'   => 'network',
				'result' => 'network',
				'file'   => '',
				'detail' => '',
				'time'   => time(),
			);
		}
		if ( self::active() && self::needs_upgrade() && self::is_cli() ) {
			delete_option( self::UPGRADE_LOCK );
			return array(
				'mode'   => (string) self::settings()['firewall_load'],
				'result' => 'next_request',
				'file'   => '',
				'detail' => '',
				'time'   => time(),
			);
		}
		$settings = self::settings();
		$core     = get_option( 'perdita_core', array() );
		$module   = is_array( $core ) && ! empty( $core['modules']['security'] );
		$writable = $module && ! empty( $settings['firewall'] ) && self::ensure_dir( 'prepend' === $settings['firewall_load'] );
		$config   = self::build( $settings, $module );
		require_once __DIR__ . '/class-perdita-firewall-loader.php';

		if ( empty( $config['enabled'] ) ) {
			// Off writes nothing new: no state row and no files.
			self::delete_file( self::config_path() );
			self::forget_trust();
			self::delete_file( self::old_dir() . 'config.php' );
			$state = self::retire_old_bootstrap( self::retire_bootstrap( Perdita_Firewall_Loader::sync( 'off', false ) ) );
			if ( empty( $state['bootstrap_until'] ) && empty( $state['old_bootstrap_until'] ) ) {
				delete_option( self::STATE_OPTION );
			} else {
				update_option( self::STATE_OPTION, $state, false );
			}
			return $state;
		}
		$json       = wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$unwritable = array(
			'mode'   => (string) $settings['firewall_load'],
			'result' => 'unwritable',
			'file'   => self::dir(),
		);
		if ( ! is_string( $json ) || ! $writable ) {
			update_option( self::STATE_OPTION, $unwritable, false );
			return $unwritable;
		}
		self::save_store();
		self::forget_trust();
		$ok = self::write_atomic( self::config_path(), $json );
		if ( ! $ok && ! is_file( self::config_path() ) ) {
			// Nothing to run from the new folder, so an old one keeps running.
			self::delete_store();
			update_option( self::STATE_OPTION, $unwritable, false );
			return $unwritable;
		}
		foreach ( (array) glob( self::dir() . 'config-*.json' ) as $file ) {
			// A copied site brings the other site's config along.
			if ( basename( (string) $file ) !== basename( self::config_path() ) ) {
				wp_delete_file( (string) $file );
			}
		}
		$mode = in_array( $settings['firewall_load'], array( 'plugin', 'mu', 'prepend' ), true ) ? $settings['firewall_load'] : 'plugin';
		// Only the prepend line includes the bootstrap. The other two loaders
		// run the engine from the plugin's own folder.
		if ( 'prepend' === $mode ) {
			self::write_atomic( self::bootstrap_path(), self::bootstrap_source() );
			clearstatcache( true, self::bootstrap_path() );
		}
		if ( 'prepend' === $mode && ! is_file( self::bootstrap_path() ) ) {
			// Never name a missing file in auto_prepend_file: PHP would stop
			// every request. The loaders stay as they are, and Core runs the
			// firewall.
			$state         = $unwritable;
			$state['file'] = self::bootstrap_path();
		} else {
			$state = Perdita_Firewall_Loader::sync( $mode, self::$allow_server_config );
		}
		if ( 'prepend' !== $mode ) {
			$state = self::retire_bootstrap( $state );
		}
		if ( ! $ok ) {
			$state['config'] = 'unwritable';
		} else {
			self::retire_old_files();
		}
		$state = self::retire_old_bootstrap( $state );
		update_option( self::STATE_OPTION, $state, false );
		return $state;
	}

	/**
	 * Remove the bootstrap once no loader can include it. PHP may keep
	 * reading a cached .user.ini for user_ini.cache_ttl seconds after the
	 * prepend line comes out, and a missing prepend file is a fatal error,
	 * so while that can happen the file stays (it does nothing without its
	 * config) and the state carries bootstrap_until.
	 *
	 * @param array $state Loader state from sync().
	 * @return array The state, with bootstrap_until while the file stays.
	 */
	public static function retire_bootstrap( array $state ) {
		unset( $state['bootstrap_until'] );
		$path = self::bootstrap_path();
		if ( ! is_file( $path ) ) {
			return $state;
		}
		$prev  = get_option( self::STATE_OPTION, array() );
		$until = is_array( $prev ) && ! empty( $prev['bootstrap_until'] ) ? (int) $prev['bootstrap_until'] : 0;
		require_once __DIR__ . '/class-perdita-firewall-loader.php';
		if ( Perdita_Firewall_Loader::bootstrap_still_needed() ) {
			$until = max( $until, time() + max( 60, (int) ini_get( 'user_ini.cache_ttl' ) ) + 60 );
		}
		if ( $until > time() ) {
			$state['bootstrap_until'] = $until;
			return $state;
		}
		self::delete_file( $path );
		self::remove_folder( trailingslashit( dirname( $path ) ) );
		return $state;
	}

	/**
	 * Settings screen: remove a bootstrap kept past a prepend removal once
	 * its wait is over.
	 */
	public static function sweep_bootstrap() {
		$state = get_option( self::STATE_OPTION, array() );
		if ( is_array( $state ) && ! empty( $state['old_bootstrap_until'] ) && (int) $state['old_bootstrap_until'] <= time() ) {
			$state = self::retire_old_bootstrap( $state );
			update_option( self::STATE_OPTION, $state, false );
		}
		if ( ! is_array( $state ) || empty( $state['bootstrap_until'] ) || (int) $state['bootstrap_until'] > time() || 'prepend' === ( isset( $state['mode'] ) ? $state['mode'] : '' ) ) {
			return;
		}
		$state = self::retire_bootstrap( $state );
		if ( 'off' === ( isset( $state['mode'] ) ? $state['mode'] : '' ) && empty( $state['bootstrap_until'] ) ) {
			delete_option( self::STATE_OPTION );
		} else {
			update_option( self::STATE_OPTION, $state, false );
		}
	}

	/**
	 * Compile without adding server config. For activation, which isn't an
	 * owner's click on the prepend option.
	 *
	 * @return array
	 */
	public static function compile_quiet() {
		self::$allow_server_config = false;
		$state                     = self::compile();
		self::$allow_server_config = true;
		return $state;
	}

	/**
	 * The bootstrap PHP. Every path is a plain value, and it does nothing when
	 * the engine or the config is missing, so a deleted plugin or a deleted
	 * firewall folder never stops a site. It also does nothing beside an
	 * engine from before 0.19.44 (a site that went back a version), which
	 * would print this config instead of reading it.
	 *
	 * Before WordPress loads (auto_prepend_file), wp-config.php hasn't run,
	 * so the bootstrap looks for PERDITA_FIREWALL_DISABLE in that file itself,
	 * but only when the file changed since the compile.
	 *
	 * The engine file has no class_exists() check of its own, so the
	 * bootstrap checks before it requires the engine. Bootstraps from
	 * 0.19.39-beta and earlier skip that check and stay on disk until the
	 * next compile. They stay safe, since a bootstrap runs before any other
	 * Perdita code and returns once PERDITA_FIREWALL_LOADED is defined.
	 *
	 * @return string
	 */
	public static function bootstrap_source() {
		$wp_config = '';
		if ( is_file( ABSPATH . 'wp-config.php' ) ) {
			$wp_config = ABSPATH . 'wp-config.php';
		} elseif ( is_file( dirname( ABSPATH ) . '/wp-config.php' ) ) {
			$wp_config = dirname( ABSPATH ) . '/wp-config.php';
		}
		$mtime = '' !== $wp_config ? (int) @filemtime( $wp_config ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file reads as 0.
		if ( '' !== $wp_config && false !== stripos( (string) file_get_contents( $wp_config ), 'PERDITA_FIREWALL_DISABLE' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			$mtime = -1;
		}
		$lines = array(
			'<?php',
			'/**',
			' * ' . self::MARKER . ' bootstrap.',
			' *',
			' * Perdita Core wrote this file and rewrites or removes the file. Perdita runs',
			' * the firewall from auto_prepend_file, and does nothing when Perdita Core or',
			' * the compiled config is gone.',
			' */',
			'',
			'if ( defined( \'PERDITA_FIREWALL_LOADED\' ) ) {',
			'	return;',
			'}',
			'if ( ! defined( \'ABSPATH\' ) && ! defined( \'PERDITA_FIREWALL_EARLY\' ) ) {',
			'	define( \'PERDITA_FIREWALL_EARLY\', true );',
			'}',
			'if ( defined( \'PERDITA_FIREWALL_DISABLE\' ) && PERDITA_FIREWALL_DISABLE ) {',
			'	return;',
			'}',
			'( function ( $engine, $config, $wp_config, $mtime ) {',
			'	if ( ! is_file( $engine ) || ! is_file( $config ) ) {',
			'		return;',
			'	}',
			'	if ( ! defined( \'ABSPATH\' ) && \'\' !== $wp_config ) {',
			'		$now = @filemtime( $wp_config );',
			'		if ( false !== $now && $now !== $mtime ) {',
			'			$src = (string) @file_get_contents( $wp_config );',
			'			if ( false !== stripos( $src, \'PERDITA_FIREWALL_DISABLE\' ) && preg_match( \'/define\s*\(\s*[\\\'"]PERDITA_FIREWALL_DISABLE[\\\'"]\s*,\s*true\s*\)/i\', $src ) ) {',
			'				return;',
			'			}',
			'		}',
			'	}',
			'	if ( ! class_exists( \'Perdita_Firewall\', false ) ) {',
			'		require_once $engine;',
			'	}',
			'	if ( ! method_exists( \'Perdita_Firewall\', \'read_config\' ) ) {',
			'		return;',
			'	}',
			'	Perdita_Firewall::boot( $config, defined( \'ABSPATH\' ) ? \'mu\' : \'prepend\' );',
			'} )( ' . var_export( self::engine_path(), true ) . ', ' . var_export( self::config_path(), true ) . ', ' . var_export( $wp_config, true ) . ', ' . $mtime . ' );', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes PHP string literals.
			'',
		);
		return implode( "\n", $lines );
	}

	/**
	 * Create the firewall's folders with deny guards. A folder behind a
	 * stream wrapper counts as unwritable.
	 *
	 * @param bool $loader Whether to create the bootstrap's folder as well.
	 * @return bool
	 */
	private static function ensure_dir( $loader = false ) {
		$dirs = array( self::base_dir(), self::dir(), self::log_dir(), self::trust_dir() );
		if ( $loader ) {
			$dirs[] = trailingslashit( dirname( self::bootstrap_path() ) );
		}
		foreach ( $dirs as $dir ) {
			if ( wp_is_stream( $dir ) ) {
				return false;
			}
			if ( ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) || ! wp_is_writable( $dir ) ) {
				return false;
			}
			$guards = array(
				'index.html' => '',
				'.htaccess'  => "# " . self::MARKER . "\nRequire all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
				'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			);
			foreach ( $guards as $name => $body ) {
				if ( ! is_file( $dir . $name ) ) {
					self::write_atomic( $dir . $name, $body );
				}
			}
		}
		return true;
	}

	/**
	 * Write a file through a temp file and a rename, so no request ever
	 * includes half of one.
	 *
	 * @param string $path    Target.
	 * @param string $content Content.
	 * @return bool
	 */
	public static function write_atomic( $path, $content ) {
		if ( is_file( $path ) && (string) file_get_contents( $path ) === $content ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			return true;
		}
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			return false;
		}
		$tmp = $dir . '/.' . basename( $path ) . '.' . wp_generate_password( 8, false ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- a real file PHP includes before WordPress loads.
		if ( false === @file_put_contents( $tmp, $content, LOCK_EX ) ) {
			return false;
		}
		if ( is_file( $path ) ) {
			@chmod( $tmp, fileperms( $path ) & 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- keep the old permissions.
		}
		// A root command line run keeps the web server's ownership. chown()
		// does nothing for any other user.
		$like = is_file( $path ) ? $path : $dir;
		if ( fileowner( $tmp ) !== fileowner( $like ) ) {
			@chown( $tmp, fileowner( $like ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chown -- see above.
			@chgrp( $tmp, filegroup( $like ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chgrp -- see above.
		}
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- atomic swap.
			wp_delete_file( $tmp );
			return false;
		}
		if ( function_exists( 'opcache_invalidate' ) && '.php' === substr( $path, -4 ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache may be restricted.
		}
		return true;
	}

	/**
	 * Delete a file when it exists.
	 *
	 * @param string $path Path.
	 */
	public static function delete_file( $path ) {
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
			if ( function_exists( 'opcache_invalidate' ) && '.php' === substr( $path, -4 ) ) {
				@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache may be restricted.
			}
		}
	}

	/* ---------- trust cookie ---------- */

	/**
	 * The capability that earns the trust cookie.
	 *
	 * @return string
	 */
	public static function trust_cap() {
		$settings = self::on_sub_site() ? get_blog_option( self::main_site_id(), 'perdita_security_settings', array() ) : get_option( 'perdita_security_settings', array() );
		$cap      = is_array( $settings ) && ! empty( $settings['fw_trust_roles'] ) && is_string( $settings['fw_trust_roles'] ) ? $settings['fw_trust_roles'] : 'edit_posts';
		return sanitize_key( $cap );
	}

	/**
	 * wp_login callback: WordPress checked the password, so issue a token.
	 *
	 * @param string       $login User login (unused).
	 * @param WP_User|null $user  User.
	 */
	public static function on_login( $login, $user = null ) {
		unset( $login );
		if ( $user instanceof WP_User ) {
			self::revoke_trust( self::cookie_token() );
			self::issue_trust( (int) $user->ID );
		}
	}

	/**
	 * On init, once WordPress knows the user: drop the token of a visitor who
	 * isn't signed in or lost the capability, extend a token older than
	 * TRUST_RENEW, and issue one when the browser has none that belongs to
	 * this user. On a network, one token can name several sites, each with
	 * its own expiry, and a user without the capability here loses this site
	 * alone.
	 */
	public static function refresh_trust_cookie() {
		$have    = self::cookie_token();
		$user_id = get_current_user_id();
		self::load_engine();
		$now    = time();
		$site   = self::trust_site();
		$record = Perdita_Firewall::trust_record( self::trust_dir(), $have );
		$mine   = $user_id > 0 && $record['user'] === $user_id;
		if ( $user_id < 1 || ! user_can( $user_id, self::trust_cap() ) ) {
			if ( $mine && is_multisite() ) {
				$left = $record;
				if ( '' === $site ) {
					$left['expires'] = 0;
				} else {
					unset( $left['sites'][ $site ] );
				}
				if ( max( array_merge( array( $left['expires'] ), array_values( $left['sites'] ) ) ) > $now ) {
					if ( $left !== $record ) {
						self::store_record( $have, $left );
					}
					return;
				}
			}
			if ( isset( $_COOKIE[ self::cookie_name() ] ) ) {
				self::clear_trust_cookie();
			}
			return;
		}
		if ( $mine ) {
			$expires = '' === $site ? $record['expires'] : ( isset( $record['sites'][ $site ] ) ? $record['sites'][ $site ] : 0 );
			if ( $expires - $now <= Perdita_Firewall::TRUST_TTL - Perdita_Firewall::TRUST_RENEW ) {
				self::write_trust( $have, $user_id, $record );
				self::send_cookie( $have, $now + self::COOKIE_LIFE );
			}
			return;
		}
		// An API client signs each request on its own and keeps no cookie, so
		// a token per request would only pile up files.
		$api = false;
		foreach ( Perdita_Firewall::CREDENTIAL_KEYS as $key ) {
			$api = $api || ! empty( $_SERVER[ $key ] );
		}
		if ( ! $_COOKIE || $api || ( headers_sent() && 'cli' !== PHP_SAPI ) ) {
			return;
		}
		if ( '' !== $have && ! wp_is_writable( self::trust_dir() ) ) {
			return;
		}
		self::revoke_trust( $have );
		self::issue_trust( $user_id );
	}

	/**
	 * @return string The trust cookie name.
	 */
	public static function cookie_name() {
		return 'perdita_fw_trust';
	}

	/**
	 * This request's trust token, or '' when the cookie holds none.
	 *
	 * @return string
	 */
	private static function cookie_token() {
		$token = isset( $_COOKIE[ self::cookie_name() ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::cookie_name() ] ) ) : '';
		self::load_engine();
		return Perdita_Firewall::is_token( $token ) ? $token : '';
	}

	/**
	 * The network site a token from this request is good for.
	 *
	 * @return string Domain and path, or '' on the main site and outside
	 *                multisite: that token verifies on every site.
	 */
	private static function trust_site() {
		if ( ! self::on_sub_site() ) {
			return '';
		}
		$site = get_site();
		return $site ? strtolower( preg_replace( '/:(?:80|443)$/', '', $site->domain ) . $site->path ) : '-';
	}

	/**
	 * Store a token's user and expiry, TRUST_TTL seconds out, for this site.
	 *
	 * @param string $token   Token.
	 * @param int    $user_id User id.
	 * @param array  $record  What the server already has for the token.
	 * @return bool
	 */
	private static function write_trust( $token, $user_id, array $record = array() ) {
		$site    = self::trust_site();
		$expires = time() + Perdita_Firewall::TRUST_TTL;
		$sites   = array_filter(
			isset( $record['sites'] ) ? $record['sites'] : array(),
			static function ( $until ) {
				return $until > time();
			}
		);
		if ( '' !== $site ) {
			unset( $sites[ $site ] );
			$sites[ $site ] = $expires;
		}
		return self::store_record(
			$token,
			array(
				'user'    => (int) $user_id,
				'expires' => '' === $site ? $expires : ( isset( $record['expires'] ) ? (int) $record['expires'] : 0 ),
				'sites'   => array_slice( $sites, -20, null, true ),
			)
		);
	}

	/**
	 * Write a token's record.
	 *
	 * @param string $token  Token.
	 * @param array  $record user, expires, and sites.
	 * @return bool
	 */
	private static function store_record( $token, array $record ) {
		self::load_engine();
		if ( empty( $record['sites'] ) ) {
			unset( $record['sites'] );
		}
		return self::write_atomic(
			Perdita_Firewall::trust_file( self::trust_dir(), $token ),
			(string) wp_json_encode( $record, JSON_UNESCAPED_SLASHES )
		);
	}

	/**
	 * Issue a trust token to a user WordPress authenticated, when the user
	 * has the capability: random bytes in the browser's cookie, and a file
	 * named for their SHA-256 on the server, which has the expiry. When the
	 * server can't store the file, the browser still gets the cookie: it
	 * verifies nothing, and it keeps later requests from asking for another token.
	 *
	 * @param int $user_id User id.
	 * @return string The token, or '' when the server stored none.
	 */
	public static function issue_trust( $user_id ) {
		if ( $user_id < 1 || ! user_can( $user_id, self::trust_cap() ) ) {
			return '';
		}
		$token  = bin2hex( random_bytes( 32 ) );
		$stored = is_dir( self::trust_dir() ) && self::sweep_trust() < self::TRUST_MAX && self::write_trust( $token, $user_id );
		$_COOKIE[ self::cookie_name() ] = $token;
		self::send_cookie( $token, time() + self::COOKIE_LIFE );
		return $stored ? $token : '';
	}

	/**
	 * Delete one token's file.
	 *
	 * @param string $token Token, or ''.
	 */
	public static function revoke_trust( $token ) {
		self::load_engine();
		if ( Perdita_Firewall::is_token( $token ) ) {
			self::delete_file( Perdita_Firewall::trust_file( self::trust_dir(), $token ) );
		}
	}

	/**
	 * Delete the files of tokens that expired.
	 *
	 * @return int Files left.
	 */
	private static function sweep_trust() {
		$left = 0;
		foreach ( (array) glob( self::trust_dir() . '*.json' ) as $file ) {
			// WordPress rewrites the file each time it extends a token.
			if ( (int) @filemtime( $file ) < time() - Perdita_Firewall::TRUST_TTL - 60 ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- another request may delete it first.
				wp_delete_file( $file );
			} else {
				++$left;
			}
		}
		return $left;
	}

	/**
	 * Delete every token. Each user who still qualifies gets a new one from
	 * init.
	 */
	public static function forget_trust() {
		foreach ( (array) glob( self::trust_dir() . '*.json' ) as $file ) {
			wp_delete_file( (string) $file );
		}
	}

	/**
	 * Send the trust cookie.
	 *
	 * @param string $value   Value.
	 * @param int    $expires Unix time.
	 */
	private static function send_cookie( $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::cookie_name(),
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Remove the trust token and its cookie (logout, lost capability).
	 */
	public static function clear_trust_cookie() {
		self::revoke_trust( self::cookie_token() );
		unset( $_COOKIE[ self::cookie_name() ] );
		self::send_cookie( ' ', time() - YEAR_IN_SECONDS );
	}

	/* ---------- log ---------- */

	/**
	 * The newest log entries, newest first.
	 *
	 * @param int $limit How many.
	 * @return array[]
	 */
	public static function recent( $limit = 50 ) {
		self::load_engine();
		$files = array_reverse( Perdita_Firewall::log_files( self::log_dir() ) );
		$out   = array();
		foreach ( $files as $file ) {
			$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
			if ( ! $lines ) {
				continue;
			}
			for ( $i = count( $lines ) - 1; $i >= 0 && count( $out ) < $limit; $i-- ) {
				if ( '{' !== substr( $lines[ $i ], 0, 1 ) ) {
					continue;
				}
				$entry = json_decode( $lines[ $i ], true );
				if ( is_array( $entry ) && ! empty( $entry['ref'] ) ) {
					$out[] = $entry;
				}
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * The exclusion an Allow click writes for one log entry: the rule id,
	 * the request path in the engine's exclusion form (see
	 * Perdita_Firewall::exclusion_path()), and the parameter name.
	 *
	 * @param array $entry Log entry.
	 * @return array|null
	 */
	public static function exclusion_for_entry( array $entry ) {
		$rule = isset( $entry['rule'] ) ? (string) $entry['rule'] : '';
		if ( '' === $rule || ! preg_match( '/^[a-z]+-[a-z0-9_-]+$/', $rule ) || in_array( $rule, array( 'ip-001', 'ip-002', 'country-001' ), true ) || 0 === strpos( $rule, 'rate-' ) ) {
			return null;
		}
		$uri   = isset( $entry['uri'] ) ? (string) $entry['uri'] : '/';
		self::load_engine();
		$path  = Perdita_Firewall::exclusion_path( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$field = isset( $entry['field'] ) ? (string) $entry['field'] : '';
		$param = '';
		if ( preg_match( '/^(?:query|post|json|cookie|file):(.+)$/', $field, $m ) ) {
			$param = $m[1];
		}
		return array(
			'rule'  => $rule,
			'path'  => $path,
			'param' => $param,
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
			if ( $entry['ref'] !== $ref ) {
				continue;
			}
			$ex = self::exclusion_for_entry( $entry );
			if ( ! $ex ) {
				$msg = __( 'You can\'t allow this entry on this screen.', 'perdita-core' );
				break;
			}
			$settings = get_option( 'perdita_security_settings', array() );
			$settings = is_array( $settings ) ? $settings : array();
			$list     = isset( $settings['fw_exclusions'] ) && is_array( $settings['fw_exclusions'] ) ? $settings['fw_exclusions'] : array();
			$list[] = $ex;
			require_once dirname( __DIR__ ) . '/class-perdita-security-firewall-admin.php';
			$settings['fw_exclusions'] = Perdita_Security_Firewall_Admin::sanitize_exclusions( $list );
			update_option( 'perdita_security_settings', $settings );
			/* translators: 1: rule id, 2: path. */
			$msg = sprintf( __( 'You allowed %1$s on %2$s.', 'perdita-core' ), $ex['rule'], $ex['path'] . ( '' !== $ex['param'] ? ' (' . $ex['param'] . ')' : '' ) );
			break;
		}
		wp_safe_redirect( add_query_arg( 'perdita_msg', rawurlencode( $msg ), wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=perdita-security' ) ) );
		exit;
	}

	/* ---------- lifecycle ---------- */

	/**
	 * Activation: rebuild the config and the mu-plugin. A prepend block waits
	 * for the owner's next save.
	 */
	public static function on_activate() {
		self::compile_quiet();
	}

	/**
	 * Core deactivation: take out the mu-plugin, the prepend block, and the
	 * config, so nothing runs the engine while the plugin is off. Options and
	 * the log stay, so reactivating is lossless.
	 *
	 * On multisite, a sub-site's own deactivation runs only that site's
	 * teardown, since the firewall stays with the main site. A network
	 * deactivation does nothing here: Perdita_Core::on_deactivate() runs
	 * every site's teardown in its own pass, then deactivate_network().
	 *
	 * @param bool $network_wide Whether the plugin went off network-wide.
	 */
	public static function on_deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			return;
		}
		if ( self::on_sub_site() ) {
			self::teardown_security();
			return;
		}
		require_once __DIR__ . '/class-perdita-firewall-loader.php';
		$state = self::retire_bootstrap( Perdita_Firewall_Loader::sync( 'off', false ) );
		if ( ! empty( $state['bootstrap_until'] ) ) {
			update_option( self::STATE_OPTION, $state, false );
		}
		$state = self::retire_old_bootstrap( $state );
		if ( ! empty( $state['old_bootstrap_until'] ) ) {
			update_option( self::STATE_OPTION, $state, false );
		}
		self::delete_file( self::config_path() );
		self::delete_file( self::old_dir() . 'config.php' );
		self::forget_trust();
		self::teardown_security();
	}

	/**
	 * The last step of a network deactivation, after every site's own
	 * teardown: the loaders and the config every site shares. WordPress
	 * records the plugin as off only after the deactivation hooks finish, so
	 * these go last, and a stop partway through leaves a working firewall.
	 * Every network in an install runs the main network's firewall, so a
	 * deactivation on another network leaves the files alone.
	 */
	public static function deactivate_network() {
		if ( ! is_multisite() || get_current_network_id() !== get_main_network_id() ) {
			return;
		}
		$main = self::main_site_id();
		$away = get_current_blog_id() !== $main;
		if ( $away ) {
			switch_to_blog( $main );
		}
		wp_clear_scheduled_hook( self::RECOMPILE_EVENT );
		self::on_deactivate( false );
		if ( $away ) {
			restore_current_blog();
		}
	}

	/**
	 * Uninstall: everything on_deactivate() does, plus the firewall folder
	 * (only the files this class writes), the bootstrap, and the options.
	 */
	public static function uninstall() {
		self::on_deactivate();
		if ( self::on_sub_site() ) {
			// The main site's pass removes the network's folder and bootstrap.
			delete_option( self::KEY_OPTION );
			delete_option( self::STATE_OPTION );
			return;
		}
		self::load_engine();
		foreach ( array_merge( Perdita_Firewall::log_files( self::log_dir() ), (array) glob( self::dir() . 'config-*.json' ), (array) glob( self::old_dir() . 'log/*.log.php' ), Perdita_Firewall::log_files( self::old_dir() . 'log/' ) ) as $file ) {
			wp_delete_file( (string) $file );
		}
		foreach ( array( self::log_dir(), self::trust_dir(), self::dir(), self::old_dir() . 'log/', self::old_dir() ) as $folder ) {
			self::remove_folder( $folder );
		}
		require_once __DIR__ . '/class-perdita-firewall-loader.php';
		if ( Perdita_Firewall_Loader::bootstrap_still_needed() ) {
			// PHP may hold the old .user.ini for up to user_ini.cache_ttl, and
			// a missing prepend file is a fatal error. The bootstrap does
			// nothing without its config, so it stays until then.
			self::write_atomic( self::bootstrap_path(), self::bootstrap_source() );
		} else {
			self::delete_file( self::bootstrap_path() );
			self::remove_folder( trailingslashit( dirname( self::bootstrap_path() ) ) );
			self::remove_folder( self::base_dir() );
		}
		if ( ! Perdita_Firewall_Loader::may_prepend( self::old_bootstrap_path() ) ) {
			self::delete_file( self::old_bootstrap_path() );
		}
		delete_option( self::KEY_OPTION );
		delete_option( self::STATE_OPTION );
		delete_option( self::UPGRADE_LOCK );
		self::delete_store();
	}
}
