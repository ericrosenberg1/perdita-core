<?php
/**
 * Plugin bootstrap. Loads modules and wires the framework together.
 *
 * This is the plugin-side twin of the theme's Perdita class, and it keeps the
 * same boot order on purpose: modules register and boot on `init` priority 0,
 * again on `rest_api_init` priority 0 for REST-only modules, and the
 * REST-bound subsystems build from rest_api_init (or straight away on an
 * admin request). Anything that reads differently from the theme's version is
 * commented with why.
 *
 * What still lives in the theme and is read through perdita():
 *   perdita()->settings  the design token document (option perdita_settings)
 *   perdita()->ai        the AI provider router, used by Perdita_Section
 *   perdita()->fonts     Google Fonts helper
 *   perdita()->css       the CSS generator
 *   Perdita_Crypto       static, encrypts every module secret at rest
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

final class Perdita_Core {

	/**
	 * This plugin's own option. A single autoloaded array:
	 *   modules    array  id => bool, the enable state for every module
	 *   migrated   int    unix time the theme's state was copied in
	 *   db_version string schema version, drives maybe_upgrade()
	 *
	 * Module state used to live in the theme's perdita_settings document
	 * (modules.<id>, with the older features.seo / features.forms flags
	 * before that). It moved here because the modules themselves moved: a
	 * site that switches away from Perdita keeps this plugin, its tables and
	 * its toggles, and none of that should be stored in a theme option that
	 * a theme reset would clear.
	 */
	const OPTION = 'perdita_core';

	/**
	 * Schema version for this plugin's own installed state (module tables and
	 * directories). Bumping it re-runs every enabled module's activate
	 * callback on the next admin request.
	 */
	const DB_VERSION = '1';

	/**
	 * Cron events this plugin's modules can schedule. Cleared on deactivation
	 * and again on uninstall, so a site that removes the plugin is not left
	 * firing events with no handler.
	 *
	 * @var string[]
	 */
	const CRON_HOOKS = array(
		'perdita_backups_run',            // Perdita_Backups::CRON_HOOK.
		'perdita_subscriptions_send_batch', // Perdita_Subscriptions::CRON_HOOK.
		'perdita_indexnow_submit',        // Perdita_IndexNow::CRON_HOOK, booked with arguments.
		'perdita_switch_batch',           // Perdita_Switch::CRON.
	);

	/**
	 * Singleton instance.
	 *
	 * @var Perdita_Core|null
	 */
	private static $instance = null;

	/**
	 * Module registry and loader.
	 *
	 * @var Perdita_Modules
	 */
	public $modules;

	/**
	 * SEO settings store (option perdita_seo).
	 *
	 * This is the STORE, not the front-end renderer, matching what the
	 * theme's perdita()->seo was: the seo module's boot closure builds
	 * Perdita_SEO from it, and both this plugin's modules and its add-on
	 * call $core->seo->get() / ->image_url(), which are store methods.
	 *
	 * @var Perdita_SEO_Store
	 */
	public $seo;

	/**
	 * Forms engine. Built by the forms module's boot closure, so it is null
	 * until `init` and stays null when the module is off.
	 *
	 * @var Perdita_Forms|null
	 */
	public $forms;

	/**
	 * Footer and copyright shortcodes. Always on.
	 *
	 * @var Perdita_Shortcodes
	 */
	public $shortcodes;

	/**
	 * The block-editor "describe a section" sidebar. Built from rest_api_init
	 * or an admin request, so it is null on an ordinary front-end page view.
	 *
	 * @var Perdita_Section|null
	 */
	public $section;

	/**
	 * The theme's token document. A reference to perdita()->settings, kept
	 * here so a module that receives this object as $core can reach settings
	 * exactly the way it did when the theme owned it.
	 *
	 * @var Perdita_Settings
	 */
	public $settings;

	/**
	 * The theme's AI provider router (perdita()->ai). Read by the MCP module
	 * for its status tool and by Perdita_Section. Null when the theme has
	 * no AI router.
	 *
	 * @var Perdita_AI|null
	 */
	public $ai;

	/**
	 * The theme's CSS generator (perdita()->css).
	 *
	 * @var Perdita_CSS
	 */
	public $css;

	/**
	 * The theme's Google Fonts helper (perdita()->fonts).
	 *
	 * @var Perdita_Fonts
	 */
	public $fonts;

	/**
	 * Whether register_builtin_modules()/discover() have already run this
	 * request. boot_modules() fires on both `init` and `rest_api_init`, but
	 * only Perdita_Modules::boot() needs the second pass; re-registering and
	 * re-globbing descriptors on every REST request (every MCP JSON-RPC call
	 * included) is wasted work.
	 *
	 * @var bool
	 */
	private $modules_registered = false;

	/**
	 * Whether Perdita_Section has already been built this request. It is
	 * constructed from rest_api_init AND from an admin request (it carries
	 * the block-editor enqueue as well as a REST route), and an admin request
	 * can dispatch an internal REST call, so this keeps a single instance
	 * either way.
	 *
	 * @var bool
	 */
	private $rest_subsystems_booted = false;

	/**
	 * Get the singleton.
	 *
	 * @return Perdita_Core
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Whether the Perdita theme is active and its engine is loaded.
	 *
	 * Three separate checks because each fails differently. get_template()
	 * catches a site running a child theme of Perdita (the common real
	 * deployment) as well as Perdita itself. function_exists('perdita') and
	 * class_exists('Perdita_Settings') catch a theme directory named 'perdita'
	 * that is not this theme, and a Perdita install whose functions.php
	 * bailed before wiring the engine up.
	 *
	 * @return bool
	 */
	public static function theme_is_ready() {
		return 'ok' === self::theme_status();
	}

	/**
	 * Whether the plugin actually booted on this request (theme present and
	 * new enough). False while it is installed but inert.
	 *
	 * @return bool
	 */
	public static function is_booted() {
		return (bool) did_action( 'perdita_core_booted' );
	}

	// wporg-strip:start
	/**
	 * A test's override for is_directory_build(), or null for none.
	 *
	 * @var bool|null
	 */
	private static $directory_build_override = null;

	/**
	 * Whether to behave as the wordpress.org directory build: always false
	 * here, unless a test forces the answer. bin/build-release.sh --wporg
	 * deletes this method and every call to it, so the directory zip holds
	 * one behavior and no build check. Write a self-hosted branch as an
	 * early return (or an override) between strip markers, with the
	 * directory code after the markers, so the source suite can run both.
	 *
	 * @return bool
	 */
	public static function is_directory_build() {
		return null !== self::$directory_build_override && self::$directory_build_override;
	}

	/**
	 * Tests only: make is_directory_build() answer $flag, or pass null to
	 * read the build again.
	 *
	 * @param bool|null $flag Forced answer, or null.
	 */
	public static function force_directory_build( $flag ) {
		self::$directory_build_override = null === $flag ? null : (bool) $flag;
	}
	// wporg-strip:end

	/**
	 * Option with this site's own random secret. The _token suffix keeps
	 * the page cache from purging when it's written.
	 */
	const SECRET_OPTION = 'perdita_core_secret_token';

	/**
	 * A random secret of this site's own, made on first use. For file names
	 * nobody should guess and for short-lived links, so none of them needs
	 * one of WordPress's own secrets.
	 *
	 * @return string 64 hex characters.
	 */
	public static function secret() {
		$secret = get_option( self::SECRET_OPTION, '' );
		if ( is_string( $secret ) && preg_match( '/^[0-9a-f]{64}\z/', $secret ) ) {
			return $secret;
		}
		$secret = bin2hex( random_bytes( 32 ) );
		if ( ! add_option( self::SECRET_OPTION, $secret, '', true ) ) {
			// Another request made one first, or a damaged value is in the way.
			wp_cache_delete( self::SECRET_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$stored = get_option( self::SECRET_OPTION, '' );
			if ( is_string( $stored ) && preg_match( '/^[0-9a-f]{64}\z/', $stored ) ) {
				return $stored;
			}
			update_option( self::SECRET_OPTION, $secret, true );
		}
		return $secret;
	}

	/**
	 * The folder that holds the site's public root files (.htaccess,
	 * llms.txt), with a trailing slash. On a WordPress-in-a-subfolder
	 * install that's the home folder, not ABSPATH.
	 *
	 * @return string
	 */
	public static function site_root() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return trailingslashit( wp_normalize_path( get_home_path() ) );
	}

	/**
	 * This request's URI, sanitized with esc_url_raw(), or '' when the
	 * server sent none. For code that only parses the URI.
	 *
	 * @return string
	 */
	public static function request_uri() {
		return isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	}

	/**
	 * This request's URI when esc_url_raw() leaves it unchanged, or '' when
	 * the server sent none or sanitizing would change it. The page cache
	 * keys on this one: a URI trimmed by the sanitizer could name another
	 * page, so the cache stores nothing for it.
	 *
	 * @return string
	 */
	public static function request_uri_exact() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		return (string) filter_var(
			wp_unslash( $_SERVER['REQUEST_URI'] ),
			FILTER_CALLBACK,
			array(
				'options' => static function ( $uri ) {
					$clean = esc_url_raw( $uri );
					return $clean === $uri ? $clean : '';
				},
			)
		);
	}

	/**
	 * Whether a notice limited to a few screens may print on this one: the
	 * Dashboard, the Plugins screen, and the screens whose id holds one of
	 * $ours.
	 *
	 * @param string[] $ours Screen id fragments where the notice matters.
	 * @return bool
	 */
	public static function notice_screen_ok( array $ours = array() ) {
		// wporg-strip:start
		if ( ! self::is_directory_build() ) {
			return true;
		}
		// wporg-strip:end
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return false;
		}
		$id = (string) $screen->id;
		if ( in_array( $id, array( 'dashboard', 'plugins', 'dashboard-network', 'plugins-network' ), true ) ) {
			return true;
		}
		foreach ( $ours as $fragment ) {
			if ( '' !== $fragment && false !== strpos( $id, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The theme has to be 0.17.0 or newer, the first version that no
	 * longer declares Perdita_Modules, Perdita_SEO_Store, Perdita_Shortcodes
	 * and Perdita_Section itself. Booting this plugin against an older theme
	 * would redeclare those classes and fatal on every request, so a site
	 * that activates the plugin first (the safe upgrade order) stays inert
	 * until the theme is updated, and then boots on the next request.
	 */
	const MIN_THEME = '0.17.0';

	/**
	 * Why the plugin cannot boot right now, or 'ok'.
	 *
	 * @return string ok|missing|old
	 */
	public static function theme_status() {
		if ( ! function_exists( 'perdita' ) || ! class_exists( 'Perdita_Settings' ) || 'perdita' !== wp_get_theme()->get_template() ) {
			return 'missing';
		}
		if ( ! defined( 'PERDITA_VERSION' ) || version_compare( self::release_number( PERDITA_VERSION ), self::MIN_THEME, '<' ) ) {
			return 'old';
		}
		return 'ok';
	}

	/**
	 * Every installed Perdita piece and its version: theme, core, and one per
	 * companion plugin.
	 * A piece that is not installed is simply absent.
	 *
	 * @return array slug => version
	 */
	public static function versions() {
		$v = array();
		if ( defined( 'PERDITA_VERSION' ) ) {
			$v['theme'] = (string) PERDITA_VERSION;
		}
		$v['core'] = (string) PERDITA_CORE_VERSION;
		return $v + wp_list_pluck( self::companions(), 'version' );
	}

	/**
	 * Plugins that work beside this one and share its version number. Each
	 * one names itself through the filter.
	 *
	 * @return array[] slug => array( 'version', 'name', 'file' ), all text.
	 */
	public static function companions() {
		/**
		 * Add a plugin that shares Perdita Core's version number.
		 *
		 * @param array[] $companions slug => array( 'version' => '1.2.3',
		 *                            'name' => plugin name, 'file' => plugin
		 *                            basename ).
		 */
		$all = apply_filters( 'perdita_companion_plugins', array() );
		// wporg-strip:start
		// A Perdita Pro from before the filter names itself with constants.
		if ( defined( 'PERDITA_PRO_VERSION' ) && defined( 'PERDITA_PRO_FILE' ) && is_array( $all ) && ! isset( $all['pro'] ) ) {
			$all['pro'] = array(
				'version' => (string) PERDITA_PRO_VERSION,
				'name'    => 'Perdita Pro',
				'file'    => plugin_basename( PERDITA_PRO_FILE ),
			);
		}
		// wporg-strip:end
		$out = array();
		foreach ( is_array( $all ) ? $all : array() as $slug => $one ) {
			if ( is_string( $slug ) && ! in_array( $slug, array( 'theme', 'core' ), true ) && isset( $one['version'], $one['name'], $one['file'] ) ) {
				$out[ $slug ] = array_map( 'strval', $one );
			}
		}
		return $out;
	}

	/**
	 * One value from the address, or from a posted form, as plain text. For
	 * links and callbacks where a signed token or a stored state is the check.
	 *
	 * @param string $name   Field name.
	 * @param int    $source INPUT_GET or INPUT_POST.
	 * @return string Sanitized, or '' when it's missing or an array.
	 */
	public static function query_text( $name, $source = INPUT_GET ) {
		return (string) filter_input(
			$source,
			$name,
			FILTER_CALLBACK,
			array(
				'options' => 'sanitize_text_field',
				'flags'   => FILTER_REQUIRE_SCALAR,
			)
		);
	}

	/**
	 * Load Cloudflare Turnstile's script, for the contact forms and the login
	 * screens. The script finds the .cf-turnstile element and adds the visitor's
	 * token to the form. Cloudflare asks sites to load the file from this
	 * address and keep no copy, so there is no version to name.
	 */
	public static function enqueue_turnstile() {
		wp_enqueue_script( 'perdita-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true ); // phpcs:ignore PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent, WordPress.WP.EnqueuedResourceParameters.MissingVersion -- a service the owner turns on with their own keys, named in readme.txt.
	}

	/**
	 * Ask Cloudflare about one visitor's Turnstile token.
	 *
	 * @param string $secret The site's secret key.
	 * @param string $token  Token from the form.
	 * @param string $ip     Visitor's address.
	 * @return array|null Cloudflare's answer, or null on an outage. A 429 or a
	 *                    5xx is an outage. A verdict always comes back as a
	 *                    200 with JSON.
	 */
	public static function ask_turnstile( $secret, $token, $ip ) {
		$resp = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a server-side token check. No file loads from here.
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => $secret,
					'response' => $token,
					'remoteip' => $ip,
				),
			)
		);
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( is_wp_error( $resp ) || 429 === $code || $code >= 500 ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $resp ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Take a lock, a row in the options table. One INSERT IGNORE against the
	 * table's unique name key picks the winner in the database, the way
	 * WP_Upgrader::create_lock() does. add_option() checks first and writes
	 * second, so two requests could both pass, and no cache may answer here.
	 *
	 * @param string $name  Option name of the lock.
	 * @param int    $stale Seconds after which a lock a dead request left
	 *                      behind is taken over.
	 * @return bool Whether this request has the lock.
	 */
	public static function take_lock( $name, $stale ) {
		global $wpdb;
		for ( $try = 0; $try < 2; $try++ ) {
			$now = time();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the insert is the lock.
			if ( $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, (string) $now, 'off' ) ) ) {
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a cached age could be another request's old lock.
			$since = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
			if ( $since <= 0 || $now - $since <= $stale ) {
				return false;
			}
			// Only that exact old row goes, so a lock another request took
			// between the two queries stays.
			self::drop_lock( $name, $since );
		}
		return false;
	}

	/**
	 * Delete a lock row. delete_option() would run the "option deleted"
	 * hooks other code watches, and a lock changes no setting.
	 *
	 * @param string $name  Option name of the lock.
	 * @param int    $since Delete the row only when it was taken at this
	 *                      time. 0 deletes the row whatever its age.
	 */
	public static function drop_lock( $name, $since = 0 ) {
		global $wpdb;
		$row = array( 'option_name' => $name );
		if ( $since > 0 ) {
			$row['option_value'] = (string) $since;
		}
		$wpdb->delete( $wpdb->options, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- see above.
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Whether a request to this site's own address checks the TLS certificate.
	 * WordPress asks the same filter for its own loopback requests. The
	 * default is false, since many hosts can't verify their own certificate
	 * from the server itself. A site that can sets the filter to true.
	 *
	 * @return bool
	 */
	public static function loopback_ssl_verify() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for loopback requests.
		return (bool) apply_filters( 'https_local_ssl_verify', false );
	}

	/**
	 * A version without its pre-release label, for comparisons between the
	 * theme, this plugin, and Perdita Pro. We drop the label because in
	 * version_compare() a labelled version is below the plain one, though
	 * both are the same release.
	 *
	 * @param string $version Such as "1.2.3" with or without a label.
	 * @return string X.Y.Z.
	 */
	public static function release_number( $version ) {
		return (string) preg_replace( '/-(?:alpha|beta|rc)(?:[.-]?\d+)*$/i', '', trim( (string) $version ) );
	}

	/**
	 * The theme, this plugin, and Perdita Pro ship together under one
	 * version number (bin/bump-version.sh in the theme repo moves all of
	 * them at once, and every build script refuses a version the others do
	 * not share). Returns every installed piece with its version when they
	 * do not all agree, and an empty array when they do, or when only one
	 * piece is installed, which cannot disagree with anything.
	 *
	 * Agreement is version_compare() equality of the release numbers, so a
	 * pre-release label alone is no drift: we ship the wordpress.org
	 * copy of one piece as X.Y.Z beside a labelled sibling.
	 *
	 * A piece named by the perdita_version_drift_exempt filter stays out of
	 * the comparison. A piece that stopped taking updates names itself here when it
	 * sits behind the others, so the warning could clear.
	 *
	 * @param array $versions Optional replacement for versions(), for tests.
	 * @return array slug => version when out of step, else empty.
	 */
	public static function version_drift( array $versions = array() ) {
		$v = $versions ? $versions : self::versions();
		/**
		 * Pieces to leave out of the lock-step comparison.
		 *
		 * @param string[] $exempt Slugs to skip: theme, core, or a companion's.
		 * @param array    $v      slug => version for every installed piece.
		 */
		foreach ( (array) apply_filters( 'perdita_version_drift_exempt', array(), $v ) as $slug ) {
			if ( is_string( $slug ) ) {
				unset( $v[ $slug ] );
			}
		}
		if ( count( $v ) < 2 ) {
			return array();
		}
		$first = self::release_number( reset( $v ) );
		foreach ( $v as $version ) {
			if ( 0 !== version_compare( self::release_number( $version ), $first ) ) {
				return $v;
			}
		}
		return array();
	}

	/**
	 * Constructor. Load everything.
	 */
	private function __construct() {
		$this->includes();
		$this->init();
	}

	/**
	 * A folder for this plugin's own files: uploads/perdita-core/<name>/.
	 * Every file the plugin writes goes under that one folder, wherever the
	 * site keeps its uploads. On multisite each site has its own.
	 *
	 * @param string $name Subfolder, such as 'backups'. '' for the folder itself.
	 * @return string Absolute path with a trailing slash. Nothing is created.
	 */
	public static function data_dir( $name = '' ) {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ) . 'perdita-core/';
		return '' === $name ? $dir : $dir . trim( (string) $name, '/' ) . '/';
	}

	/**
	 * The public address of data_dir(), to check whether a server hands out
	 * the files in it.
	 *
	 * @param string $name Subfolder.
	 * @return string URL with a trailing slash.
	 */
	public static function data_url( $name = '' ) {
		$uploads = wp_upload_dir( null, false );
		$url     = trailingslashit( (string) $uploads['baseurl'] ) . 'perdita-core/';
		return '' === $name ? $url : $url . trim( (string) $name, '/' ) . '/';
	}

	/* ---------------------------------------------------------------------
	 * Plugin option: module enable state
	 * ------------------------------------------------------------------- */

	/**
	 * This plugin's stored state, always an array.
	 *
	 * Named state(), not settings(), so it can never be confused with the
	 * $settings property above, which is the THEME's design token document.
	 *
	 * @return array
	 */
	public static function state() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Persist this plugin's state. Autoloaded: it is read on every request to
	 * decide which modules boot, so making WordPress fetch it separately would
	 * cost a query on every page view.
	 *
	 * @param array $state Full state array.
	 * @return bool
	 */
	public static function save_state( array $state ) {
		return update_option( self::OPTION, $state, true );
	}

	/**
	 * The stored enable state for one module, or null when the site has
	 * never expressed a preference (so the descriptor default wins).
	 *
	 * @param string $id Module id.
	 * @return bool|null
	 */
	public static function module_state( $id ) {
		$state = self::state();
		if ( ! isset( $state['modules'] ) || ! is_array( $state['modules'] ) ) {
			return null;
		}
		return array_key_exists( $id, $state['modules'] ) ? (bool) $state['modules'][ $id ] : null;
	}

	/**
	 * Write one module's enable state.
	 *
	 * @param string $id      Module id.
	 * @param bool   $enabled Whether it is on.
	 * @return bool
	 */
	public static function set_module_state( $id, $enabled ) {
		$id = sanitize_key( $id );
		if ( '' === $id ) {
			return false;
		}
		$state = self::state();
		if ( ! isset( $state['modules'] ) || ! is_array( $state['modules'] ) ) {
			$state['modules'] = array();
		}
		$state['modules'][ $id ] = (bool) $enabled;
		$saved                   = self::save_state( $state );
		$enabled ? self::restore_server_rules( $id ) : self::shut_down_module( $id );
		/**
		 * Fires after a module goes on or off.
		 *
		 * @param string $id      Module id.
		 * @param bool   $enabled Whether the module is on now.
		 */
		do_action( 'perdita_core_module_state', $id, (bool) $enabled );
		return $saved;
	}

	/**
	 * The two modules that write server rules, loaded on demand: this runs
	 * from a module toggle and from the plugin's own (de)activation, where
	 * the module may not be loaded.
	 *
	 * @param string $id Module id.
	 * @return bool Whether the module's class is there.
	 */
	private static function load_server_module( $id ) {
		if ( 'caching' === $id ) {
			require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
		} elseif ( 'security' === $id ) {
			require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
		} else {
			return false;
		}
		return true;
	}

	/**
	 * A module goes off, or the whole plugin does: take back its .htaccess
	 * rules and its scheduled events. When PHP can't change a file, the
	 * Plugins screen shows the lines to delete
	 * (Perdita_Core_Htaccess::plugins_notice()).
	 *
	 * @param string $id Module id.
	 */
	public static function shut_down_module( $id ) {
		if ( ! self::load_server_module( $id ) ) {
			return;
		}
		if ( 'caching' === $id ) {
			Perdita_Caching::shut_down();
		} else {
			Perdita_Security::teardown();
		}
	}

	/**
	 * A module comes back on, or the plugin does: put back the .htaccess
	 * rules its settings ask for.
	 *
	 * @param string $id Module id.
	 */
	public static function restore_server_rules( $id ) {
		if ( ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) || ! self::load_server_module( $id ) ) {
			return;
		}
		if ( 'caching' === $id ) {
			if ( ! empty( Perdita_Caching::settings()['browser_cache'] ) ) {
				Perdita_Caching::write_htaccess_rules();
			}
			return;
		}
		$settings = get_option( 'perdita_security_settings', array() );
		if ( is_array( $settings ) && ! empty( $settings['block_uploads_php'] ) && Perdita_Security::server_reads_htaccess() ) {
			Perdita_Security::sync_uploads_block( true );
		}
	}

	/**
	 * Copy the theme's module state into this plugin's option, once.
	 *
	 * Runs on the first boot after this plugin is installed on a site that
	 * had the modules inside the theme, and again on activation so a fresh
	 * activation never depends on a front-end page view happening first.
	 *
	 * Precedence matches what Perdita_Modules::is_enabled() used to do:
	 * perdita_settings['modules'][id] wins, and the older
	 * perdita_settings['features']['seo'|'forms'] flags fill in for the two
	 * built-ins on sites old enough to predate the module registry. The
	 * theme's option is only read, never written or removed: the
	 * theme still owns it, and a site that rolls this plugin back has to find
	 * its toggles where it left them.
	 *
	 * @return bool True when a migration was written this call.
	 */
	public static function migrate_module_state() {
		if ( false !== get_option( self::OPTION, false ) ) {
			return false;
		}

		$legacy  = get_option( 'perdita_settings', array() );
		$legacy  = is_array( $legacy ) ? $legacy : array();
		$modules = array();

		// Legacy features.* first, so a modules.* entry for the same id
		// overwrites it below, exactly as the old lookup order resolved.
		if ( isset( $legacy['features'] ) && is_array( $legacy['features'] ) ) {
			foreach ( array( 'seo', 'forms' ) as $builtin ) {
				if ( array_key_exists( $builtin, $legacy['features'] ) ) {
					$modules[ $builtin ] = (bool) $legacy['features'][ $builtin ];
				}
			}
		}
		if ( isset( $legacy['modules'] ) && is_array( $legacy['modules'] ) ) {
			foreach ( $legacy['modules'] as $id => $on ) {
				$id = sanitize_key( $id );
				if ( '' !== $id ) {
					$modules[ $id ] = (bool) $on;
				}
			}
		}

		return self::save_state(
			array(
				'modules'    => $modules,
				'migrated'   => time(),
				'db_version' => '',
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Activation, deactivation, upgrade
	 * ------------------------------------------------------------------- */

	/**
	 * Activation hook. Bring the module state across, then create the tables
	 * and directories every enabled module needs.
	 *
	 * The theme did this half on `after_switch_theme`
	 * (Perdita_Modules::activate_enabled). Plugin activation is the right
	 * moment for it now, and maybe_upgrade() below covers the case where the
	 * files were updated in place without a deactivate/reactivate cycle.
	 */
	public static function on_activate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id() ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::on_activate( false );
				restore_current_blog();
			}
			return;
		}
		self::migrate_module_state();
		self::install_modules();
		foreach ( array( 'caching', 'security' ) as $id ) {
			if ( self::module_state( $id ) ) {
				self::restore_server_rules( $id );
			}
		}
	}

	/**
	 * Deactivation hook. Clear scheduled events, saved pages, and every
	 * .htaccess rule.
	 *
	 * Nothing else: a deactivate/reactivate cycle has to be lossless, so no
	 * setting, table, or stored entry is touched here. Removal is
	 * uninstall.php.
	 *
	 * A large network gets this site's pass alone, since a pass over every
	 * site can't finish in one request.
	 *
	 * @param bool $network_wide Whether the plugin goes off for a whole network.
	 */
	public static function on_deactivate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			$sites = wp_is_large_network() ? array( get_current_blog_id() ) : get_sites( array( 'fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id() ) );
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::on_deactivate( false );
				restore_current_blog();
			}
			return;
		}
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		self::shut_down_module( 'caching' );
		self::shut_down_module( 'security' );
		// WordPress still knows this plugin's rewrite rules on this request.
		// With the option gone, it builds the list again on the next one.
		delete_option( 'rewrite_rules' );
		// wporg-strip:start
		delete_transient( 'perdita_core_update_manifest' );
		// wporg-strip:end
	}

	/**
	 * Run every enabled module's activate callback (tables, directories,
	 * generated secrets) and record the schema version.
	 *
	 * Safe to call more than once: every module's install routine is written
	 * to be idempotent (dbDelta, wp_mkdir_p, "generate a secret if absent").
	 */
	public static function install_modules() {
		if ( ! self::theme_is_ready() ) {
			// Activated before the theme. maybe_upgrade() picks this up on
			// the first admin request after the theme is switched on.
			return;
		}
		$core = self::instance();
		$core->register_modules();
		$core->modules->activate_enabled();

		$state               = self::state();
		$state['db_version'] = self::DB_VERSION;
		self::save_state( $state );
	}

	/**
	 * Catch up a site whose plugin files were replaced without a
	 * deactivate/reactivate cycle (an in-place update, a git pull, a
	 * filesystem deploy). Hooked to admin_init, so it costs one already
	 * autoloaded option read on an admin request and nothing at all on the
	 * front end.
	 */
	public function maybe_upgrade() {
		$state  = self::state();
		$stored = isset( $state['db_version'] ) ? (string) $state['db_version'] : '';
		if ( self::DB_VERSION === $stored ) {
			return;
		}
		self::install_modules();
	}

	/* ---------------------------------------------------------------------
	 * Boot
	 * ------------------------------------------------------------------- */

	/**
	 * Pull in the always-loaded files: the module registry, the SEO store,
	 * the shortcodes, and the section editor. Everything past this is a
	 * module that loads on demand.
	 */
	private function includes() {
		require_once PERDITA_CORE_DIR . 'inc/class-perdita-modules.php';
		require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-store.php';
		require_once PERDITA_CORE_DIR . 'inc/class-perdita-shortcodes.php';
		require_once PERDITA_CORE_DIR . 'inc/class-perdita-section.php';
	}

	/**
	 * Instantiate subsystems and register hooks.
	 */
	private function init() {
		$theme = perdita();

		// References to the theme's shared engine, so a module handed this
		// object as $core reaches settings/ai/css/fonts by the same property
		// names it used when the theme owned the modules.
		$this->settings = $theme->settings;
		$this->ai       = $theme->ai;
		$this->css      = $theme->css;
		$this->fonts    = $theme->fonts;

		$this->seo     = new Perdita_SEO_Store();
		$this->modules = new Perdita_Modules( $this );

		// Always-on: the footer and copyright shortcodes. They are ordinary
		// shortcodes, so they have to be registered whether or not any module
		// is enabled, and on every context (a REST-rendered excerpt runs
		// do_shortcode too).
		$this->shortcodes = new Perdita_Shortcodes( $this->settings );

		// wporg-strip:start
		// Self-hosted updates. Only built where an update can actually be
		// checked or installed, and only when the file is present: a
		// wordpress.org build omits it entirely (see bin/build-release.sh
		// --wporg), which is why this is file_exists-guarded rather than
		// unconditionally required.
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$updater_file = PERDITA_CORE_DIR . 'inc/class-perdita-core-updater.php';
			if ( file_exists( $updater_file ) ) {
				require_once $updater_file;
				new Perdita_Core_Updater();
			}
		}
		// wporg-strip:end

		// Perdita_Section registers a REST route AND the block editor's
		// script enqueue. REST_REQUEST is not defined until parse_request,
		// long after a plugin loads, so rest_api_init is the only sound test
		// for "this is a REST request" at this point. Priority 0 mirrors
		// boot_modules() below: a callback added at the default priority from
		// inside a priority-0 callback still runs in the same do_action pass,
		// so the route registers normally.
		add_action( 'rest_api_init', array( $this, 'boot_rest_subsystems' ), 0 );
		if ( is_admin() ) {
			$this->boot_rest_subsystems();
		}

		if ( is_admin() ) {
			require_once PERDITA_CORE_DIR . 'inc/class-perdita-core-admin.php';
			new Perdita_Core_Admin( $this );
			add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );
		}

		// Switch to Perdita: the screen, its WP-CLI command and its batch.
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			require_once PERDITA_CORE_DIR . 'inc/switch/switch.php';
		}

		// Copy the theme's module toggles across on the first request after
		// this plugin is installed. get_option() on an autoloaded option that
		// already exists is free, so this costs nothing from then on.
		self::migrate_module_state();

		// Register and boot modules on `init`. Their descriptors carry
		// translated labels (__), and WP 6.7+ warns when a translation
		// function runs before init. Priority 0 boots modules ahead of most
		// init work.
		add_action( 'init', array( $this, 'boot_modules' ), 0 );

		// Boot again on `rest_api_init`, at the earliest priority, for
		// modules whose contexts include 'rest' but not 'front' (a module
		// whose only job is answering REST calls, e.g. the MCP server).
		// WordPress does not define REST_REQUEST until parse_request, which
		// runs AFTER init, so on the very first (init) boot pass
		// Perdita_Modules::context() can never see 'rest' yet even on a
		// genuine REST request. rest_api_init fires from inside
		// rest_api_loaded(), after REST_REQUEST is defined and before the
		// request is dispatched, which is the correct, and only, moment such
		// a module can register its routes. Perdita_Modules::boot() is
		// idempotent, so this never double-instantiates a module that already
		// booted on init because it also declares 'front' or 'admin'.
		add_action( 'rest_api_init', array( $this, 'boot_modules' ), 0 );
	}

	/**
	 * Instantiate the REST-bound subsystems. Called from rest_api_init (the
	 * earliest point at which a REST request can be identified) and directly
	 * on an admin request, since Perdita_Section also registers the block
	 * editor's script enqueue.
	 */
	public function boot_rest_subsystems() {
		if ( $this->rest_subsystems_booted ) {
			return;
		}
		$this->rest_subsystems_booted = true;
		// The AI section builder needs the theme's AI router.
		if ( $this->ai ) {
			$this->section = new Perdita_Section( $this->ai );
		}
	}

	/**
	 * Register and boot modules. Deferred to `init` so their translated
	 * labels do not trigger WP 6.7's "translation loaded too early" notice.
	 */
	public function boot_modules() {
		$this->register_modules();
		$this->modules->boot();
	}

	/**
	 * Fill the registry: the two built-in code modules, the folder modules
	 * under inc/modules/, and whatever a companion plugin adds.
	 *
	 * Split out of boot_modules() so activation can build the same registry
	 * without booting anything (install_modules() needs descriptors and their
	 * activate callbacks, not running module instances).
	 */
	public function register_modules() {
		if ( $this->modules_registered ) {
			return;
		}
		$this->modules_registered = true;
		$this->register_builtin_modules();
		$this->modules->discover();

		/**
		 * Fires once per request, after this plugin's own modules are
		 * registered and discovered but before anything boots. A companion
		 * plugin hooks this to register its own additional
		 * modules into this SAME registry via
		 * $modules->register( $descriptor ), with a 'boot' closure (and an
		 * 'activate' one, when it has tables) that loads the companion's own
		 * files, since this plugin never includes a file outside its own
		 * folder. From here on such a module behaves like a folder module:
		 * listing, toggle, activate(), and lazy loading.
		 *
		 * @param Perdita_Modules $modules The module registry.
		 */
		do_action( 'perdita_register_modules', $this->modules );
	}

	/**
	 * Register the built-in SEO and Forms modules. Their wiring is bespoke,
	 * so they are code modules (boot closures) rather than folder modules,
	 * but they appear in the Modules screen and honor the same enable flag as
	 * the rest. Both default ON: they are what most sites install this plugin
	 * for, and neither writes anything until it is used.
	 */
	private function register_builtin_modules() {
		$this->modules->register(
			array(
				'id'          => 'seo',
				'label'       => __( 'Perdita SEO', 'perdita-core' ),
				'description' => __( 'Titles, meta, social cards, schema, and Yoast/AIOSEO import.', 'perdita-core' ),
				'group'       => 'content',
				'default'     => true,
				'contexts'    => array( 'front', 'admin', 'rest' ),
				'boot'        => function ( $core ) {
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-variables.php';
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-author.php';
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-terms.php';
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-feeds.php';
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-llms.php';
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo.php';
					new Perdita_SEO( $core->seo );
					// wporg-strip:start
					if ( ! Perdita_Core::is_directory_build() ) {
						// A static llms.txt left by AIOSEO or Yoast would shadow
						// Perdita's own. Clear it once the old plugin is off, and
						// on admin pages in case it went without a deactivation
						// (its folder deleted by hand).
						add_action(
							'deactivated_plugin',
							function ( $plugin ) {
								if ( 0 === strpos( (string) $plugin, 'all-in-one-seo-pack' ) || 0 === strpos( (string) $plugin, 'wordpress-seo' ) ) {
									add_action(
										'shutdown',
										function () {
											Perdita_SEO_Llms::remove_foreign_static_files( true );
										}
									);
								}
							}
						);
						if ( is_admin() && ! Perdita_SEO::other_seo_active() ) {
							add_action( 'admin_init', array( 'Perdita_SEO_Llms', 'remove_foreign_static_files' ) );
						}
					}
					// wporg-strip:end
					if ( is_admin() ) {
						require_once PERDITA_CORE_DIR . 'inc/class-perdita-seo-admin.php';
						new Perdita_SEO_Admin( $core->seo );
					}
				},
			)
		);

		$this->modules->register(
			array(
				'id'          => 'forms',
				'label'       => __( 'Perdita Forms', 'perdita-core' ),
				'description' => __( 'Build contact forms with stored entries and spam protection.', 'perdita-core' ),
				'group'       => 'content',
				'default'     => true,
				'contexts'    => array( 'front', 'admin', 'rest' ),
				'boot'        => function ( $core ) {
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-forms.php';
					$core->forms = new Perdita_Forms();
					if ( is_admin() ) {
						require_once PERDITA_CORE_DIR . 'inc/class-perdita-forms-admin.php';
						new Perdita_Forms_Admin( $core->forms );
					}
				},
				// Forms is a code module, so it has no descriptor 'file' for
				// Perdita_Modules::activate() to require first. The closure
				// loads the class itself, then creates the entries table the
				// same way the module's own init hook would.
				'activate'    => function ( $core ) {
					unset( $core );
					require_once PERDITA_CORE_DIR . 'inc/class-perdita-forms.php';
					Perdita_Forms::install();
				},
			)
		);
	}
}
