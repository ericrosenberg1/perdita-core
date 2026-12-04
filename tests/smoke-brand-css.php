<?php
/**
 * Brand pass CSS checks (2026-12). Static: runs tests/brand-colors.test.mjs
 * in node, the way smoke.php runs the analytics consent tests.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

$__brand_node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
if ( '' !== $__brand_node ) {
	$__brand_out  = array();
	$__brand_code = 1;
	exec( escapeshellarg( $__brand_node ) . ' --test ' . escapeshellarg( PERDITA_CORE_DIR . 'tests/brand-colors.test.mjs' ) . ' 2>&1', $__brand_out, $__brand_code );
	$ok( 0 === $__brand_code, 'brand: node CSS checks pass (tests/brand-colors.test.mjs)' . ( 0 === $__brand_code ? '' : "\n" . implode( "\n", array_slice( $__brand_out, -30 ) ) ) );
} else {
	echo "SKIP  brand node CSS checks (node not on PATH)\n";
}
