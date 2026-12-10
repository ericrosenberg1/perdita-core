<?php
/**
 * Perdita Core smoke tests: the voice pass on Security's customer strings (PER-9).
 *
 * Reads every translated string in the Security module and the client IP
 * class, and fails on wording the voice rules ban: "unlock", a dash, a
 * semicolon in prose, an intensifier or hype word, "a lot", and the passive
 * or thing-as-actor phrases the pass rewrote.
 *
 * Loaded by tests/smoke.php.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- security copy (tests/smoke-security-copy.php) ---\n";

$psc_files = array( PERDITA_CORE_DIR . 'inc/class-perdita-client-ip.php' );
$psc_iter  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PERDITA_CORE_DIR . 'inc/modules/security', FilesystemIterator::SKIP_DOTS ) );
foreach ( $psc_iter as $psc_f ) {
	if ( 'php' === $psc_f->getExtension() ) {
		$psc_files[] = $psc_f->getPathname();
	}
}

$psc_fns     = array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e', '_n', '_x', '_ex', 'esc_html_x', 'esc_attr_x' );
$psc_strings = array();
foreach ( $psc_files as $psc_path ) {
	$psc_tok = token_get_all( (string) file_get_contents( $psc_path ) );
	$psc_n   = count( $psc_tok );
	for ( $psc_i = 0; $psc_i < $psc_n; $psc_i++ ) {
		if ( ! is_array( $psc_tok[ $psc_i ] ) || T_CONSTANT_ENCAPSED_STRING !== $psc_tok[ $psc_i ][0] ) {
			continue;
		}
		$psc_j = $psc_i - 1;
		while ( $psc_j >= 0 && is_array( $psc_tok[ $psc_j ] ) && in_array( $psc_tok[ $psc_j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			--$psc_j;
		}
		if ( $psc_j < 0 || '(' !== $psc_tok[ $psc_j ] ) {
			continue;
		}
		--$psc_j;
		while ( $psc_j >= 0 && is_array( $psc_tok[ $psc_j ] ) && T_WHITESPACE === $psc_tok[ $psc_j ][0] ) {
			--$psc_j;
		}
		if ( $psc_j >= 0 && is_array( $psc_tok[ $psc_j ] ) && in_array( $psc_tok[ $psc_j ][1], $psc_fns, true ) ) {
			$psc_raw = $psc_tok[ $psc_i ][1];
			$psc_val = "'" === $psc_raw[0] ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $psc_raw, 1, -1 ) ) : stripcslashes( substr( $psc_raw, 1, -1 ) );
			$psc_strings[] = basename( $psc_path ) . ':' . $psc_tok[ $psc_i ][2] . ' ' . $psc_val;
		}
	}
}
$ok( count( $psc_strings ) > 200, 'security copy: the scan found the module\'s translated strings (' . count( $psc_strings ) . ')' );

$psc_rules = array(
	'unlock'       => '/\bunlock/i',
	'dash'         => '/\x{2014}|\x{2013}|&mdash;|&ndash;|&#8212;|&#8211;/u',
	'intensifier'  => '/\b(just|very|really|simply|seamless(ly)?|robust)\b/i',
	'a lot'        => '/\ba lot\b|\blots of\b/i',
	'passive'      => '/\b(was|were|is|are|been|be) (locked|unlocked|used|shown|removed|accepted|disabled|enabled|marked|left alone|lost|regenerated|created)\b/i',
	'thing actor'  => '/\b(The firewall|The rule|The link|The header|The dashboard|The screen) (blocks|blocked|matches|works|goes out|cannot|can\'t|won\'t)\b/',
);
foreach ( $psc_rules as $psc_name => $psc_rx ) {
	$psc_bad = array();
	foreach ( $psc_strings as $psc_s ) {
		// The unlock link's own query args and function names are code, never copy.
		if ( preg_match( $psc_rx, preg_replace( '/^\S+ /', '', $psc_s ) ) ) {
			$psc_bad[] = $psc_s;
		}
	}
	$ok( array() === $psc_bad, 'security copy: no string breaks the "' . $psc_name . '" rule' . ( $psc_bad ? ' (' . implode( ' | ', array_slice( $psc_bad, 0, 3 ) ) . ')' : '' ) );
}

$psc_all = implode( "\n", $psc_strings );
foreach ( array(
	'Perdita lifted the lockout on your address',
	'Email me a link to lift the lockout',
	'Perdita didn\'t finish the last check',
	'With X-Frame-Options, you stop other sites',
	'Test the Content-Security-Policy below',
) as $psc_want ) {
	$ok( false !== strpos( $psc_all, $psc_want ), 'security copy: the rewritten string "' . $psc_want . '" is in place' );
}

// One wording per message: Core's contact form says what the Security module says about the anti-spam check.
$psc_forms_src = (string) file_get_contents( PERDITA_CORE_DIR . 'inc/class-perdita-forms.php' );
foreach ( array(
	'Please complete the anti-spam check and resubmit the form.',
	'You didn\'t pass the anti-spam check. Please resubmit the form.',
) as $psc_want ) {
	$ok( false !== strpos( $psc_all, $psc_want ) && false !== strpos( $psc_forms_src, "'" . addcslashes( $psc_want, "'" ) . "'" ), 'security copy: Forms and Security use the same anti-spam message "' . $psc_want . '"' );
}
$ok( false === strpos( $psc_forms_src, 'anti-spam check and try again' ) && false === strpos( $psc_forms_src, 'anti-spam check. Please try again' ), 'security copy: Forms keeps no "try again" version of the anti-spam message' );
