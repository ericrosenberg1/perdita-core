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
	 * WordPress's authentication keys or salts.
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
		$uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		return wp_unslash( $_SERVER['REQUEST_URI'] ) === $uri ? $uri : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with the sanitized copy, never used.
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
	 * Every installed Perdita piece and its version, keyed theme|core|pro.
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
		if ( defined( 'PERDITA_PRO_VERSION' ) ) {
			$v['pro'] = (string) PERDITA_PRO_VERSION;
		}
		return $v;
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
		 * @param string[] $exempt Slugs to skip: theme, core, or pro.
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
		if ( 'caching' === $id && ! $enabled ) {
			self::remove_cache_dropin();
		}
		return $saved;
	}

	/**
	 * Take out the page cache's early-serve drop-in, if it's Perdita's. Runs
	 * when the caching module or this plugin goes off, because a drop-in
	 * left behind keeps serving pages that nothing purges any more.
	 */
	public static function remove_cache_dropin() {
		$file = PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
		if ( ! class_exists( 'Perdita_Caching' ) && is_readable( $file ) ) {
			require_once $file;
		}
		if ( class_exists( 'Perdita_Caching' ) ) {
			Perdita_Caching::remove_dropin();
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
			// wporg-strip:start
			if ( ! self::is_directory_build() ) {
				return;
			}
			// wporg-strip:end
			// The root .htaccess serves every site, so a network
			// activation puts the browser cache block back once, from the
			// main site's settings, and no per-site pass writes it.
			self::restore_network_browser_cache_block();
			return;
		}
		self::migrate_module_state();
		self::install_modules();
		// wporg-strip:start
		if ( ! self::is_directory_build() ) {
			return;
		}
		// wporg-strip:end
		if ( ! is_multisite() ) {
			self::restore_browser_cache_block();
		}
	}

	/**
	 * Deactivation hook. Clear scheduled events.
	 *
	 * Nothing else: a deactivate/reactivate cycle has to be lossless, so no
	 * option, table, or stored entry is touched here. Removal is uninstall.php.
	 *
	 * A network deactivation runs each site of this network, with the
	 * firewall's per-site teardown, then the firewall files every site
	 * shares, last. WordPress records the plugin as off only after this
	 * hook, so a stop partway through leaves the firewall whole. A large
	 * network gets this site's pass alone, since a pass over every site
	 * can't finish in one request.
	 */
	public static function on_deactivate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			$firewall = class_exists( 'Perdita_Firewall_Config' ) && method_exists( 'Perdita_Firewall_Config', 'deactivate_network' );
			$sites    = wp_is_large_network() ? array( get_current_blog_id() ) : get_sites( array( 'fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id() ) );
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::on_deactivate( false );
				if ( $firewall ) {
					Perdita_Firewall_Config::teardown_security();
				}
				restore_current_blog();
			}
			if ( $firewall ) {
				Perdita_Firewall_Config::deactivate_network();
			}
			// wporg-strip:start
			if ( ! self::is_directory_build() ) {
				return;
			}
			// wporg-strip:end
			self::undo_config_writes();
			return;
		}
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		self::remove_cache_dropin();
		if ( class_exists( 'Perdita_Caching' ) && is_callable( array( 'Perdita_Caching', 'remove_litespeed' ) ) ) {
			Perdita_Caching::remove_litespeed();
		}
		// wporg-strip:start
		delete_transient( 'perdita_core_update_manifest' );
		if ( ! self::is_directory_build() ) {
			return;
		}
		// wporg-strip:end
		// wp-config.php and the root .htaccess serve every site on a
		// network, so only a single site or a network deactivation (above)
		// takes back what Perdita wrote there.
		if ( ! is_multisite() ) {
			self::undo_config_writes();
		}
	}

	/**
	 * Take back the lines Perdita wrote into wp-config.php and the site's
	 * .htaccess, on deactivation. Each goes only when Perdita can prove it wrote it:
	 *
	 * - The WP_CACHE line goes when it is Perdita's exact line (it ends
	 *   "Added by Perdita, Switch to Perdita."), it sits in the file once,
	 *   and no advanced-cache.php is left (Perdita's own drop-in is already
	 *   gone by now, so a file there is another plugin's and still needs the
	 *   line).
	 * - The browser cache block goes when it sits between Perdita's own
	 *   "# BEGIN Perdita Cache" and "# END Perdita Cache" markers.
	 *
	 * Neither goes on a site with plugin file changes turned off, through a
	 * symlink, or into a file this PHP user doesn't own or can't write. A
	 * write happens through a temp file and a rename, and only while the
	 * file still holds what Perdita read.
	 *
	 * @return array{wp_cache: bool, htaccess: bool} What came out.
	 */
	public static function undo_config_writes() {
		$out = array(
			'wp_cache' => false,
			'htaccess' => false,
		);
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return $out;
		}
		foreach ( array( 'class-perdita-switch-backups.php', 'class-perdita-switch-leftovers.php' ) as $file ) {
			require_once PERDITA_CORE_DIR . 'inc/switch/' . $file;
		}
		$writable = static function ( $path ) {
			if ( '' === $path || is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) || ! wp_is_writable( $path ) || ! wp_is_writable( dirname( $path ) ) ) {
				return false;
			}
			if ( function_exists( 'posix_geteuid' ) && function_exists( 'fileowner' ) ) {
				$owner = fileowner( $path );
				if ( false !== $owner && (int) $owner !== (int) posix_geteuid() ) {
					return false;
				}
			}
			return true;
		};

		$config = Perdita_Switch_Leftovers::config_path();
		if ( ! is_file( trailingslashit( WP_CONTENT_DIR ) . 'advanced-cache.php' ) && $writable( $config ) ) {
			$body = (string) file_get_contents( $config ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local wp-config.php.
			$new  = Perdita_Switch_Leftovers::config_without_wp_cache( $body );
			if ( null !== $new && Perdita_Switch_Leftovers::write_atomic( $config, $new, $body ) ) {
				delete_option( Perdita_Switch_Leftovers::WP_CACHE_ADDED );
				$out['wp_cache'] = true;
			}
		}

		$caching = PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
		if ( ! class_exists( 'Perdita_Caching' ) && is_readable( $caching ) ) {
			require_once $caching;
		}
		if ( class_exists( 'Perdita_Caching' ) ) {
			if ( ! function_exists( 'get_home_path' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$htaccess = self::browser_cache_htaccess_path();
			if ( $writable( $htaccess ) ) {
				$body = (string) file_get_contents( $htaccess ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local .htaccess.
				if ( false !== strpos( $body, '# BEGIN ' . Perdita_Caching::HTACCESS_MARKER ) ) {
					$new = Perdita_Switch_Leftovers::strip_block( $body, Perdita_Caching::HTACCESS_MARKER );
					if ( null !== $new && Perdita_Switch_Leftovers::write_atomic( $htaccess, $new, $body ) ) {
						$out['htaccess'] = true;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * The .htaccess that holds the browser cache block.
	 *
	 * @return string
	 */
	private static function browser_cache_htaccess_path() {
		/**
		 * Filters the .htaccess Perdita takes its browser cache block out of
		 * on deactivation, and puts it back into on activation. The tests
		 * point it at a copy.
		 *
		 * @param string $path Path.
		 */
		return (string) apply_filters( 'perdita_core_browser_cache_htaccess_path', Perdita_Caching::htaccess_path() );
	}

	/**
	 * Put the browser cache block back on activation when the caching
	 * module and its browser cache setting are on, since deactivation took the block out. The WP_CACHE line stays out:
	 * the Caching screen offers its button again while early serving waits
	 * for the line.
	 *
	 * @return bool Whether Perdita wrote the block.
	 */
	public static function restore_browser_cache_block() {
		if ( ! self::module_state( 'caching' ) ) {
			return false;
		}
		$caching = PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
		if ( ! class_exists( 'Perdita_Caching' ) && is_readable( $caching ) ) {
			require_once $caching;
		}
		if ( ! class_exists( 'Perdita_Caching' ) ) {
			return false;
		}
		$settings = Perdita_Caching::settings();
		if ( empty( $settings['browser_cache'] ) || ! Perdita_Caching::server_is_apache() || ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) ) {
			return false;
		}
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return Perdita_Caching::put_htaccess_rules( self::browser_cache_htaccess_path() );
	}

	/**
	 * Put the browser cache block back after a network activation. The root .htaccess serves every site on the network,
	 * so the main site's caching settings decide, and the block goes in once
	 * through restore_browser_cache_block(), the same writer a settings
	 * save uses. A single site goes straight to restore_browser_cache_block().
	 *
	 * @return bool Whether Perdita wrote the block.
	 */
	public static function restore_network_browser_cache_block() {
		if ( ! is_multisite() ) {
			return self::restore_browser_cache_block();
		}
		$main   = (int) get_main_site_id();
		$switch = get_current_blog_id() !== $main;
		if ( $switch ) {
			switch_to_blog( $main );
		}
		$out = self::restore_browser_cache_block();
		if ( $switch ) {
			restore_current_blog();
		}
		return $out;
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
		$files = array(
			'inc/class-perdita-modules.php',
			'inc/class-perdita-seo-store.php',
			'inc/class-perdita-shortcodes.php',
			'inc/class-perdita-section.php',
		);
		foreach ( $files as $file ) {
			require_once PERDITA_CORE_DIR . $file;
		}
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
		 * $modules->register( $descriptor ), with 'path' pointing into the
		 * plugin's own directory rather than inc/modules/. From here on such a
		 * module behaves exactly like a folder module (Modules screen
		 * listing, enable/disable toggle, activate() lifecycle, lazy
		 * require/instantiate), with no changes needed to Perdita_Modules
		 * itself: register()/boot()/activate() only ever use $d['path'] to
		 * build a require path, they never assume it lives here.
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
