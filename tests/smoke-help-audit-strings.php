<?php
/**
 * Perdita Core smoke tests: wording the 2026-12-03 help audit found untrue.
 *
 * - Backups and Forms called S3 storage and reCAPTCHA "a planned Pro
 *   feature", and Perdita Pro already ships both (Backups Pro, Spam
 *   Protection).
 * - readme.txt's Defaults paragraph named only SEO and Forms, while
 *   Breadcrumbs and IndexNow start on too. This reads the defaults from the
 *   module registry, so a new default-on module fails here until the readme
 *   names it.
 *
 * Loaded by tests/smoke.php.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- help audit wording (tests/smoke-help-audit-strings.php) ---\n";

$has_planned = array();
$has_iter    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PERDITA_CORE_DIR . 'inc', FilesystemIterator::SKIP_DOTS ) );
foreach ( $has_iter as $has_file ) {
	if ( 'php' === $has_file->getExtension() && false !== stripos( (string) file_get_contents( $has_file->getPathname() ), 'planned Pro feature' ) ) {
		$has_planned[] = str_replace( PERDITA_CORE_DIR, '', $has_file->getPathname() );
	}
}
$ok( array() === $has_planned, 'help audit: no screen calls a feature Perdita Pro already ships "a planned Pro feature"' . ( $has_planned ? ' (' . implode( ', ', $has_planned ) . ')' : '' ) );

$has_readme   = (string) file_get_contents( PERDITA_CORE_DIR . 'readme.txt' );
$has_defaults = preg_match( '/\*\*Defaults\*\*\s*\n\s*\n(.+?)\n/s', $has_readme, $has_m ) ? $has_m[1] : '';
$has_missing  = array();
foreach ( perdita_core()->modules->all() as $has_id => $has_def ) {
	if ( empty( $has_def['default'] ) ) {
		continue;
	}
	$has_label = trim( preg_replace( '/^Perdita\s+/', '', (string) $has_def['label'] ) );
	if ( false === strpos( $has_defaults, $has_label ) ) {
		$has_missing[] = $has_label;
	}
}
$ok( '' !== $has_defaults && array() === $has_missing, 'help audit: readme.txt\'s Defaults paragraph names every module that starts on' . ( $has_missing ? ' (missing: ' . implode( ', ', $has_missing ) . ')' : '' ) );
$ok( false !== strpos( $has_defaults, 'api.indexnow.org' ), 'help audit: readme.txt\'s Defaults paragraph says IndexNow sends addresses to api.indexnow.org' );

unset( $has_planned, $has_iter, $has_file, $has_readme, $has_defaults, $has_m, $has_missing, $has_id, $has_def, $has_label );
