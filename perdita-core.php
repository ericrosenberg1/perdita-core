<?php
/**
 * Plugin Name:       Perdita Core
 * Plugin URI:        https://perdita.app
 * Description:       The free companion plugin for the Perdita theme. Adds SEO, forms, caching, security, analytics, email, and more as modules you turn on one at a time.
 * Version:           0.19.39-beta
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Eric Rosenberg
 * Author URI:        https://ericrosenberg.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://perdita.app/updates/perdita-core.json
 * Text Domain:       perdita-core
 * Domain Path:       /languages
 *
 * Why this is a plugin and not part of the theme: everything in here is
 * plugin territory by the wordpress.org theme review rules (SEO output,
 * forms, page caching, analytics, shortcodes, custom post types, custom
 * capabilities). The theme keeps design: the token document, the CSS
 * generator, the Customizer, fonts, patterns, and (in its self-hosted build)
 * the AI provider router and Perdita_Crypto. This plugin keeps behavior, and
 * reads the theme's shared pieces through perdita(). It brings its own copy
 * of Perdita_Crypto for the theme's wordpress.org build, which has none.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

define( 'PERDITA_CORE_VERSION', '0.19.39-beta' );
define( 'PERDITA_CORE_FILE', __FILE__ );
define( 'PERDITA_CORE_DIR', plugin_dir_path( __FILE__ ) );
define( 'PERDITA_CORE_URL', plugin_dir_url( __FILE__ ) );

// The URI the visitor asked for, before any plugin's init callback rewrites it
// (BetterDocs strips a .md suffix there). The page cache reads it to keep
// Markdown URLs out of the cache.
define( 'PERDITA_CORE_RAW_REQUEST_URI', isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only parsed, never echoed.

require_once PERDITA_CORE_DIR . 'inc/perdita-notices.php';
require_once PERDITA_CORE_DIR . 'inc/class-perdita-client-ip.php';
require_once PERDITA_CORE_DIR . 'inc/class-perdita-core.php';

// The firewall comes right after Core's own requires: in plugin mode the
// engine runs here, before the rest of Core and after plugins that sort
// earlier. register() also hooks the config compiler and the trust cookie.
// It costs two autoloaded option reads when the firewall is off.
require_once PERDITA_CORE_DIR . 'inc/modules/security/firewall/class-perdita-firewall-config.php';
Perdita_Firewall_Config::register();
if ( is_admin() ) {
	require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security-firewall-admin.php';
}
register_activation_hook( __FILE__, array( 'Perdita_Firewall_Config', 'on_activate' ) );
register_deactivation_hook( __FILE__, array( 'Perdita_Firewall_Config', 'on_deactivate' ) );

/**
 * Main accessor. The single source of truth for the plugin instance, and the
 * name every moved class now calls instead of the theme's perdita().
 *
 * Only ever call this from after_setup_theme priority 0 onward, and only when
 * Perdita_Core::theme_is_ready() is true: the instance reaches into
 * perdita()->settings and perdita()->ai while it builds.
 *
 * @return Perdita_Core
 */
function perdita_core() {
	return Perdita_Core::instance();
}

/**
 * Boot on after_setup_theme priority 0.
 *
 * Plugins load before the active theme's functions.php, so plugins_loaded is
 * too early: perdita(), Perdita_Crypto and the token document do not exist
 * yet. functions.php is included between setup_theme and after_setup_theme,
 * so priority 0 here is the first moment the theme's own engine is available
 * and still early enough to hook init, rest_api_init and admin_menu.
 */
function perdita_core_boot() {
	// Every module secret is encrypted with Perdita_Crypto. The self-hosted
	// theme defines it. The wordpress.org build of the theme does not (the
	// theme only needed it for AI keys, and base64 fails Theme Check), so
	// this plugin carries an identical copy and loads it only when the theme
	// did not. Both copies read and write the same format.
	if ( function_exists( 'perdita' ) && ! class_exists( 'Perdita_Crypto' ) ) {
		require_once PERDITA_CORE_DIR . 'inc/class-perdita-crypto.php';
	}
	if ( ! Perdita_Core::theme_is_ready() ) {
		add_action( 'admin_notices', 'perdita_core_theme_notice' );
		return;
	}
	perdita_core();
	if ( is_admin() ) {
		add_action( 'admin_notices', 'perdita_core_version_notice' );
	}
	/**
	 * Fires once the plugin has booted against a compatible theme. Perdita
	 * Pro keys its own dependency check on this (Perdita_Core::is_booted()),
	 * not on the plugin file merely being loaded.
	 *
	 * @param Perdita_Core $core The plugin instance.
	 */
	do_action( 'perdita_core_booted', perdita_core() );
}
add_action( 'after_setup_theme', 'perdita_core_boot', 0 );

/**
 * Warn when the theme, this plugin, and Perdita Pro are not on the same
 * version. They release together, so a difference means one piece has been
 * updated and the others have not yet: normal for the hours between a
 * wordpress.org auto-update and the next plugin update check, wrong for any
 * longer. Not dismissible, because it stops being true only when the
 * versions match again.
 *
 * This plugin owns the notice whenever it has booted. The theme shows its
 * own copy only when this plugin predates version_drift(), and Pro only
 * when both do, so a site never sees it twice.
 */
function perdita_core_version_notice() {
	if ( ! current_user_can( 'update_plugins' ) ) {
		return;
	}
	if ( ! Perdita_Core::notice_screen_ok( array( 'perdita', 'update-core', 'themes' ) ) ) {
		return;
	}
	$drift = Perdita_Core::version_drift();
	if ( $drift && ! perdita_core_version_notice_dismissed( $drift ) ) {
		perdita_core_render_version_notice( $drift );
	}
}

/**
 * User meta that holds the version set an owner dismissed the out-of-step
 * notice for, in the directory build. A new mix of versions shows the notice
 * again.
 */
const PERDITA_CORE_VERSION_NOTICE_META = 'perdita_core_version_notice_dismissed';

/**
 * A key for one mix of versions.
 *
 * @param array $drift slug => version.
 * @return string
 */
function perdita_core_version_notice_key( array $drift ) {
	ksort( $drift );
	return md5( (string) wp_json_encode( $drift ) );
}

/**
 * Whether the current user dismissed the notice for this mix of versions.
 * Only the directory build offers the Dismiss link.
 *
 * @param array $drift slug => version.
 * @return bool
 */
function perdita_core_version_notice_dismissed( array $drift ) {
	if ( ! Perdita_Core::is_directory_build() ) {
		return false;
	}
	return perdita_core_version_notice_key( $drift ) === (string) get_user_meta( get_current_user_id(), PERDITA_CORE_VERSION_NOTICE_META, true );
}

/**
 * Store a dismissal from the out-of-step notice's Dismiss link.
 */
function perdita_core_dismiss_version_notice() {
	if ( ! current_user_can( 'update_plugins' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'perdita-core' ), 403 );
	}
	check_admin_referer( 'perdita_core_dismiss_version_notice' );
	$key = isset( $_GET['key'] ) ? sanitize_key( wp_unslash( $_GET['key'] ) ) : '';
	if ( '' !== $key ) {
		update_user_meta( get_current_user_id(), PERDITA_CORE_VERSION_NOTICE_META, $key );
	}
	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self_admin_url() );
	exit;
}
add_action( 'admin_post_perdita_core_dismiss_version_notice', 'perdita_core_dismiss_version_notice' );

/**
 * The out-of-step notice for a version_drift() result: which versions differ,
 * then one button per piece that is behind ("Update Perdita Pro to match"),
 * which runs WordPress's own updater for it.
 *
 * @param array $drift slug => version, from Perdita_Core::version_drift().
 */
function perdita_core_render_version_notice( array $drift ) {
	$labels = array(
		'theme' => __( 'Perdita theme', 'perdita-core' ),
		'core'  => __( 'Perdita Core', 'perdita-core' ),
		'pro'   => __( 'Perdita Pro', 'perdita-core' ),
	);
	$parts = array();
	foreach ( $drift as $slug => $version ) {
		$parts[] = ( isset( $labels[ $slug ] ) ? $labels[ $slug ] : $slug ) . ' ' . $version;
	}
	echo '<div class="notice notice-warning"><p>';
	echo esc_html(
		sprintf(
			/* translators: %s: list like "Perdita theme 0.18.0-alpha, Perdita Core 0.17.1-alpha" */
			__( 'Perdita versions are out of step: %s.', 'perdita-core' ),
			implode( ', ', $parts )
		)
	);
	echo '</p><p>' . perdita_core_version_actions_html( $drift ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from esc_url() and esc_html() in perdita_core_version_actions_html().
	if ( class_exists( 'Perdita_Core' ) && Perdita_Core::is_directory_build() ) {
		$dismiss = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'perdita_core_dismiss_version_notice',
					'key'    => perdita_core_version_notice_key( $drift ),
				),
				admin_url( 'admin-post.php' )
			),
			'perdita_core_dismiss_version_notice'
		);
		printf( ' <a href="%1$s">%2$s</a>', esc_url( $dismiss ), esc_html__( 'Dismiss until the versions change', 'perdita-core' ) );
	}
	echo '</p></div>';
}

/**
 * One entry per piece below the newest version in $drift: the button text
 * and WordPress's own nonced update link for it, or an empty url when
 * WordPress has no update on offer for that piece yet or the current user
 * may not run it.
 *
 * @param array $drift slug => version.
 * @return array[] Each array( 'slug' => string, 'label' => string, 'url' => string ).
 */
function perdita_core_version_actions( array $drift ) {
	$top = '';
	foreach ( $drift as $version ) {
		if ( '' === $top || version_compare( (string) $version, $top, '>' ) ) {
			$top = (string) $version;
		}
	}
	$labels  = array(
		'theme' => __( 'Update the Perdita theme to match', 'perdita-core' ),
		'core'  => __( 'Update Perdita Core to match', 'perdita-core' ),
		'pro'   => __( 'Update Perdita Pro to match', 'perdita-core' ),
	);
	$actions = array();
	foreach ( $drift as $slug => $version ) {
		if ( ! isset( $labels[ $slug ] ) || version_compare( (string) $version, $top, '>=' ) ) {
			continue;
		}
		$actions[] = array(
			'slug'  => $slug,
			'label' => $labels[ $slug ],
			'url'   => perdita_core_version_update_url( $slug ),
		);
	}
	return $actions;
}

/**
 * WordPress's nonced one-click update link for one piece, or '' when the
 * update transient holds no offer for it or the user can't update it.
 *
 * @param string $slug theme|core|pro.
 * @return string
 */
function perdita_core_version_update_url( $slug ) {
	if ( 'theme' === $slug ) {
		$theme  = get_template();
		$offers = get_site_transient( 'update_themes' );
		if ( ! current_user_can( 'update_themes' ) || ! is_object( $offers ) || empty( $offers->response[ $theme ] ) ) {
			return '';
		}
		return wp_nonce_url( self_admin_url( 'update.php?action=upgrade-theme&theme=' . rawurlencode( $theme ) ), 'upgrade-theme_' . $theme );
	}
	if ( 'core' === $slug ) {
		$file = defined( 'PERDITA_CORE_FILE' ) ? plugin_basename( PERDITA_CORE_FILE ) : 'perdita-core/perdita-core.php';
	} elseif ( 'pro' === $slug ) {
		$file = defined( 'PERDITA_PRO_FILE' ) ? plugin_basename( PERDITA_PRO_FILE ) : 'perdita-pro/perdita-pro.php';
	} else {
		return '';
	}
	$offers = get_site_transient( 'update_plugins' );
	if ( ! current_user_can( 'update_plugins' ) || ! is_object( $offers ) || empty( $offers->response[ $file ] ) ) {
		return '';
	}
	return wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );
}

/**
 * The buttons for version_actions(): one per piece with an update on offer,
 * plus "Check for updates" when a piece behind has none yet.
 *
 * @param array $drift slug => version.
 * @return string HTML.
 */
function perdita_core_version_actions_html( array $drift ) {
	$actions = perdita_core_version_actions( $drift );
	$html    = '';
	$check   = ! $actions;
	foreach ( $actions as $action ) {
		if ( '' === $action['url'] ) {
			$check = true;
			continue;
		}
		$html .= sprintf( '<a class="button button-primary" href="%s">%s</a> ', esc_url( $action['url'] ), esc_html( $action['label'] ) );
	}
	if ( $check ) {
		$html .= sprintf( '<a class="button" href="%s">%s</a>', esc_url( self_admin_url( 'update-core.php?force-check=1' ) ), esc_html__( 'Check for updates', 'perdita-core' ) );
	}
	return $html;
}

/**
 * Tell an administrator why nothing this plugin does is happening.
 *
 * Registering nothing else is deliberate. Half of this code type-hints the
 * theme's classes (Perdita_Settings, Perdita_AI) or reads perdita()->settings
 * directly, so booting without the theme would not degrade, it would fatal.
 */
function perdita_core_theme_notice() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( class_exists( 'Perdita_Core' ) && ! Perdita_Core::notice_screen_ok( array( 'themes', 'theme-install' ) ) ) {
		return;
	}
	if ( class_exists( 'Perdita_Core' ) && 'old' === Perdita_Core::theme_status() ) {
		echo '<div class="notice notice-warning is-dismissible"><p>';
		printf(
			/* translators: %s: minimum Perdita theme version. */
			esc_html__( 'Perdita Core is waiting for a theme update: it needs Perdita %s or newer. Update the Perdita theme and the modules switch on by themselves.', 'perdita-core' ),
			esc_html( Perdita_Core::MIN_THEME )
		);
		echo '</p></div>';
		return;
	}
	if ( class_exists( 'Perdita_Core' ) && Perdita_Core::is_directory_build() ) {
		perdita_core_directory_theme_notice();
		return;
	}
	echo '<div class="notice notice-warning is-dismissible"><p>';
	echo esc_html__( 'Perdita Core needs the Perdita theme. Activate Perdita (or a child theme of it) and this plugin\'s modules will switch back on with their settings intact.', 'perdita-core' );
	echo '</p></div>';
}

/**
 * The directory build's missing-theme notice: plain text and a link to this
 * site's own theme screens, only on the screens where an owner sets up a
 * theme. The notice goes away by itself once Perdita or a child theme is
 * active.
 */
function perdita_core_directory_theme_notice() {
	$installed = false;
	foreach ( wp_get_themes() as $theme ) {
		if ( 'perdita' === $theme->get_template() ) {
			$installed = true;
			break;
		}
	}
	echo '<div class="notice notice-warning"><p>';
	echo esc_html__( 'Perdita Core works with the Perdita theme. Once you activate Perdita or a child theme of it, Perdita Core\'s modules switch on with their settings intact.', 'perdita-core' );
	echo '</p><p>';
	if ( $installed && current_user_can( 'switch_themes' ) ) {
		printf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'themes.php?search=perdita' ) ), esc_html__( 'Activate Perdita on the Themes screen', 'perdita-core' ) );
	} elseif ( ! $installed && current_user_can( 'install_themes' ) ) {
		printf( '<a href="%1$s">%2$s</a>', esc_url( admin_url( 'theme-install.php?search=perdita' ) ), esc_html__( 'Search for Perdita on the Add Themes screen', 'perdita-core' ) );
		echo ' ' . esc_html__( 'If you have the Perdita theme as a zip file, upload it with Upload Theme on the same screen.', 'perdita-core' );
	} else {
		echo esc_html__( 'Ask a site administrator to install and activate the Perdita theme.', 'perdita-core' );
	}
	echo '</p></div>';
}

/**
 * Load translations. On init, not earlier: WordPress 6.7+ warns when a
 * translation function runs before init, and every module descriptor label
 * goes through __().
 */
function perdita_core_i18n() {
	load_plugin_textdomain( 'perdita-core', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'init', 'perdita_core_i18n' );

register_activation_hook( __FILE__, array( 'Perdita_Core', 'on_activate' ) );
register_deactivation_hook( __FILE__, array( 'Perdita_Core', 'on_deactivate' ) );
