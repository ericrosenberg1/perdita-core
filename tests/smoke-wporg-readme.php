<?php
/**
 * Perdita Core smoke tests: the readme and header rules of the WordPress.org
 * Plugin Directory.
 *
 * - Every outside host the plugin contacts has a bullet in the readme's
 *   External services section, and each bullet links to the service and to
 *   its terms or privacy policy (Detailed Plugin Guideline 6, and the review
 *   team's "Undocumented use of a 3rd Party or external service" reply).
 * - A host literal that shows up in inc/ and is neither named in the readme
 *   nor on the links-only list below fails here, so a new service can't ship
 *   without its disclosure.
 * - The directory variant of the readme stays under 10,000 bytes with a
 *   changelog entry of ordinary size, names no competitor plugin, says where
 *   to get the theme, and says how to get support.
 * - The Plugin URI is Core's own address, not the one Perdita Pro uses.
 * - No screen says the plugin makes a site comply with a law.
 *
 * Loaded by tests/smoke.php.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- wordpress.org readme and header rules (tests/smoke-wporg-readme.php) ---\n";

$wr_readme = (string) file_get_contents( PERDITA_CORE_DIR . 'readme.txt' );

// The directory variant: self-hosted passages out, directory passages in.
// bin/build-release.sh --wporg makes the same two swaps.
$wr_dir = (string) preg_replace( '/^<!-- wporg-strip:start -->\n.*?^<!-- wporg-strip:end -->\n/ms', '', $wr_readme );
$wr_dir = (string) preg_replace( '/^<!-- wporg-only:start\n|^wporg-only:end -->\n/m', '', $wr_dir );
$ok( false === strpos( $wr_dir, 'wporg-' ), 'wporg readme: every marker pair is balanced, so none is left in the directory variant' );

// The self-hosted variant: directory passages out.
$wr_self = (string) preg_replace( '/^<!-- wporg-only:start\n.*?^wporg-only:end -->\n/ms', '', $wr_readme );
$wr_self = (string) preg_replace( '/^<!-- wporg-strip:(start|end) -->\n/m', '', $wr_self );

$wr_section = function ( $text ) {
	return preg_match( '/^== External services ==\n(.*?)(?=^== )/ms', $text, $m ) ? $m[1] : '';
};
$wr_services = $wr_section( $wr_dir );
$ok( '' !== $wr_services, 'wporg readme: the directory variant has an External services section' );

// Host the plugin contacts => a word the bullet must carry so a reader knows the service.
$wr_hosts = array(
	'api.indexnow.org'          => 'IndexNow',
	'challenges.cloudflare.com' => 'Turnstile',
	'www.googletagmanager.com'  => 'Google Analytics',
	'www.googleapis.com'        => 'PageSpeed',
	'oauth2.googleapis.com'     => 'Search Console',
	'accounts.google.com'       => 'Search Console',
	'api.stripe.com'            => 'Stripe',
	'api.wordpress.org'         => 'WordPress.org',
);
foreach ( $wr_hosts as $wr_host => $wr_name ) {
	$wr_bullet = '';
	foreach ( explode( "\n", $wr_services ) as $wr_line ) {
		if ( 0 === strpos( $wr_line, '* ' ) && false !== strpos( $wr_line, $wr_host ) ) {
			$wr_bullet = $wr_line;
			break;
		}
	}
	$ok( '' !== $wr_bullet && false !== strpos( $wr_bullet, $wr_name ), "wporg readme: External services names $wr_host under $wr_name" );
	$ok( (bool) preg_match( '/\b(Terms|Privacy): https:\/\/\S+/', $wr_bullet ), "wporg readme: the $wr_host bullet links to the service's terms or privacy policy" );
}

// Any other host literal in shipped PHP must be on this links-only list
// (a link the owner may follow, an XML namespace, or a placeholder), or the
// readme has to name it.
$wr_links_only = array(
	'perdita.app',
	'example.com',
	'x.com',
	'modelcontextprotocol.io',
	'ericrosenberg.com',
	'console.cloud.google.com',
	'www.sitemaps.org',
	'www.google.com',
	'www.gnu.org',
	'www.cloudflare.com',
	'schemas.wp.org',
	'schema.org',
	'www.indexnow.org',
	'wordpress.org',
	'developer.wordpress.org',
	'developers.google.com',
	'support.google.com',
	'dashboard.stripe.com',
	'dash.cloudflare.com',
	'www.w3.org',
	'gmpg.org',
);
$wr_found = array();
$wr_iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PERDITA_CORE_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) );
foreach ( $wr_iter as $wr_file ) {
	if ( 'php' !== $wr_file->getExtension() ) {
		continue;
	}
	if ( preg_match_all( '#https?://([A-Za-z0-9.-]+\.[a-z]{2,})#', (string) file_get_contents( $wr_file->getPathname() ), $wr_m ) ) {
		foreach ( $wr_m[1] as $wr_h ) {
			$wr_found[ strtolower( $wr_h ) ] = str_replace( PERDITA_CORE_DIR, '', $wr_file->getPathname() );
		}
	}
}
$wr_unnamed = array();
foreach ( $wr_found as $wr_h => $wr_where ) {
	if ( in_array( $wr_h, $wr_links_only, true ) || false !== strpos( $wr_services, $wr_h ) ) {
		continue;
	}
	$wr_unnamed[] = "$wr_h ($wr_where)";
}
$ok( array() === $wr_unnamed, 'wporg readme: every host in inc/ is named under External services or is a known link' . ( $wr_unnamed ? ' (unnamed: ' . implode( ', ', $wr_unnamed ) . ')' : '' ) );
// Two hosts come from a settings box, so no literal names them in inc/.
$ok( false !== strpos( $wr_services, 'each hostname you enter in the Engines box' ), 'wporg readme: the IndexNow bullet covers a hostname the owner adds in the Engines box' );
$ok( false !== strpos( $wr_services, '**Your CDN**' ) && false !== strpos( $wr_services, 'from the hostname you enter' ), 'wporg readme: External services names the CDN hostname the owner enters' );

// Length. The directory build keeps one changelog entry: this version's
// bin/wporg-changelog/<version>.txt when that file exists, or else this
// version's own readme entry. Build the readme the same way and measure it.
$wr_body    = (string) preg_replace( '/^== Changelog ==\n.*\z/ms', '', $wr_dir );
$wr_version = PERDITA_CORE_VERSION;
$wr_lines   = PERDITA_CORE_DIR . 'bin/wporg-changelog/' . $wr_version . '.txt';
if ( is_readable( $wr_lines ) ) {
	$wr_entry = trim( (string) file_get_contents( $wr_lines ), "\n" );
	$wr_from  = 'bin/wporg-changelog/' . $wr_version . '.txt';
} else {
	$wr_entry = preg_match( '/^= ' . preg_quote( $wr_version, '/' ) . ' =\n(.*?)(?=\n= |\n== |\z)/ms', $wr_dir, $wr_m ) ? trim( $wr_m[1], "\n" ) : str_repeat( 'x', 1200 );
	$wr_from  = 'the readme\'s own ' . $wr_version . ' entry';
}
$wr_built = $wr_body . "== Changelog ==\n\n= " . preg_replace( '/-.*$/', '', $wr_version ) . " =\n" . $wr_entry . "\n\n";
$ok( strlen( $wr_built ) <= 10000, 'wporg readme: the directory variant stays at 10,000 bytes or fewer with its changelog from ' . $wr_from . ' (' . strlen( $wr_built ) . ' bytes, body ' . strlen( $wr_body ) . ')' );

// No competitor plugin names in the directory variant's prose (Detailed
// Plugin Guideline 12). The changelog is out of scope: an entry may name the
// plugin a fix concerns.
$wr_names = array( 'Yoast', 'All in One SEO', 'Rank Math', 'SEOPress', 'WP Super Cache', 'W3 Total Cache', 'WP Fastest Cache', 'LiteSpeed Cache', 'Cache Enabler', 'WP Rocket', 'WP Mail SMTP', 'FluentSMTP', 'Post SMTP', 'Site Kit', 'MonsterInsights', 'Wordfence', 'Sucuri', 'Solid Security', 'Loginizer', 'Limit Login Attempts', 'Contact Form 7', 'WPForms', 'Jetpack', 'Akismet' );
$wr_hit   = array();
foreach ( $wr_names as $wr_n ) {
	if ( false !== stripos( $wr_body, $wr_n ) ) {
		$wr_hit[] = $wr_n;
	}
}
$ok( array() === $wr_hit, 'wporg readme: the directory variant names no other plugin outside the changelog' . ( $wr_hit ? ' (found: ' . implode( ', ', $wr_hit ) . ')' : '' ) );

$wr_tags = preg_match( '/^Tags:\s*(.+)$/m', $wr_readme, $wr_m ) ? array_filter( array_map( 'trim', explode( ',', $wr_m[1] ) ) ) : array();
$ok( count( $wr_tags ) >= 1 && count( $wr_tags ) <= 5, 'wporg readme: 1 to 5 tags (' . count( $wr_tags ) . ')' );

$wr_short = preg_match( '/^License URI:.*\n\n(.+)\n/m', $wr_readme, $wr_m ) ? $wr_m[1] : '';
$ok( '' !== $wr_short && strlen( $wr_short ) <= 150 && false === strpos( $wr_short, '*' ) && false === strpos( $wr_short, '`' ), 'wporg readme: the short description is 150 characters or fewer with no markup (' . strlen( $wr_short ) . ')' );

$ok( false !== strpos( $wr_dir, 'https://perdita.app/download' ), 'wporg readme: the directory variant says where to get the Perdita theme' );
$ok( false === stripos( $wr_dir, 'public beta' ), 'wporg readme: the directory variant has a plain version, and no beta wording' );
$ok( (bool) preg_match( '/^= Where do I get help\? =\n\n.*support forum/m', $wr_dir ), 'wporg readme: the directory variant says how to get support' );

// Each variant tells the truth about its own defaults.
$ok( false === strpos( $wr_dir, 'update check' ) && false === strpos( $wr_dir, 'perdita.app/updates' ), 'wporg readme: the directory variant never mentions the self-hosted update check' );
$ok( false !== strpos( $wr_self, 'update check' ) && false !== strpos( $wr_section( $wr_self ), 'perdita.app' ), 'wporg readme: the self-hosted variant names the update check and its host' );
$ok( false !== strpos( $wr_dir, 'A fresh install contacts no outside service.' ) && false !== strpos( $wr_dir, 'Forms contacts Cloudflare only after you enter your own Turnstile keys.' ), 'wporg readme: the directory variant says a fresh install contacts no outside service, and Forms only after you enter Turnstile keys' );

// Plugin URI: Core's own address (readme rule: never share one URI between a
// free plugin and its paid add-on).
$wr_main = (string) file_get_contents( PERDITA_CORE_DIR . 'perdita-core.php' );
$wr_uri  = preg_match( '/^\s*\*\s*Plugin URI:\s*(\S+)/m', $wr_main, $wr_m ) ? $wr_m[1] : '';
$ok( '' !== $wr_uri && 'https://perdita.app' !== rtrim( $wr_uri, '/' ), 'wporg header: the Plugin URI is Core\'s own page, not the product root (' . $wr_uri . ')' );
$wr_pro = dirname( PERDITA_CORE_DIR ) . '/perdita-pro/perdita-pro.php';
if ( is_readable( $wr_pro ) ) {
	$wr_pro_uri = preg_match( '/^\s*\*\s*Plugin URI:\s*(\S+)/m', (string) file_get_contents( $wr_pro ), $wr_m ) ? $wr_m[1] : '';
	$ok( rtrim( $wr_uri, '/' ) !== rtrim( $wr_pro_uri, '/' ), 'wporg header: Core and Perdita Pro have different Plugin URIs' );
}

// One release, one number: the directory zip says X.Y.Z everywhere, so a
// labelled theme or Perdita Pro beside it is in step, with no button to
// update anything.
$wr_plain  = Perdita_Core::release_number( PERDITA_CORE_VERSION );
$wr_marked = $wr_plain . '-beta';
$ok( (bool) preg_match( '/^\d+\.\d+\.\d+$/', $wr_plain ) && '1.2.3' === Perdita_Core::release_number( '1.2.3-rc.2' ), 'wporg version: release_number() drops the pre-release label (' . $wr_plain . ')' );
$ok( array() === Perdita_Core::version_drift( array( 'theme' => $wr_marked, 'core' => $wr_plain, 'pro' => $wr_marked ) ), 'wporg version: a label alone is no drift' );
$ok( array() !== Perdita_Core::version_drift( array( 'theme' => '9.9.1-beta', 'core' => '9.9.0' ) ), 'wporg version: a different number is still drift' );
$wr_comp = static function () {
	return array( 'pro' => array( 'version' => '9.9.0-beta', 'name' => 'Perdita Pro', 'file' => 'perdita-pro/perdita-pro.php' ) );
};
add_filter( 'perdita_companion_plugins', $wr_comp, 99 );
$wr_actions = perdita_core_version_actions( array( 'theme' => '9.9.1-beta', 'core' => '9.9.1', 'pro' => '9.9.0-beta' ) );
$ok( array( 'pro' ) === array_column( $wr_actions, 'slug' ), 'wporg version: only the piece behind by number gets an update button' );
remove_filter( 'perdita_companion_plugins', $wr_comp, 99 );
unset( $wr_plain, $wr_marked, $wr_actions, $wr_comp );

// Detailed Plugin Guideline 9: no screen says the plugin makes a site comply
// with a law, or says what a law requires of the site.
$wr_legal = array();
$wr_iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PERDITA_CORE_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) );
foreach ( $wr_iter as $wr_file ) {
	if ( 'php' === $wr_file->getExtension() && preg_match( '/one step toward complying|GDPR expects|matches US state laws|(GDPR|CCPA)[- ]compliant|(ensures?|guarantees?) compliance|makes your site compl/i', (string) file_get_contents( $wr_file->getPathname() ), $wr_m ) ) {
		$wr_legal[] = str_replace( PERDITA_CORE_DIR, '', $wr_file->getPathname() ) . ' ("' . $wr_m[0] . '")';
	}
}
$ok( array() === $wr_legal, 'wporg wording: no screen says Perdita makes a site comply with a law' . ( $wr_legal ? ' (' . implode( ', ', $wr_legal ) . ')' : '' ) );
$wr_analytics = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/analytics/class-perdita-analytics-admin.php' );
$ok( false !== strpos( $wr_analytics, 'check your own legal obligations' ), 'wporg wording: the Analytics screen sends the owner to their own legal obligations' );

unset( $wr_readme, $wr_dir, $wr_self, $wr_section, $wr_services, $wr_hosts, $wr_host, $wr_name, $wr_bullet, $wr_line, $wr_links_only, $wr_found, $wr_iter, $wr_file, $wr_m, $wr_h, $wr_unnamed, $wr_where, $wr_body, $wr_names, $wr_hit, $wr_n, $wr_tags, $wr_short, $wr_main, $wr_uri, $wr_pro, $wr_pro_uri, $wr_legal, $wr_analytics );
