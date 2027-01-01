<?php
/**
 * Breadcrumbs module checks.
 *
 * A fragment of the smoke suite: tests/smoke.php requires every
 * tests/smoke-*.php in its own scope right before printing the summary, so
 * $ok() and the $pass/$fail counters below are the ones defined there.
 *
 * The trail is asserted four ways: a post inside a nested category, a nested
 * page, a term archive, and a search. The last two need a query to look at, so
 * the global WP_Query is swapped for a built one and put straight back.
 *
 * Everything is restored: the settings option, the global query, and every
 * temporary post and term.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

require_once PERDITA_CORE_DIR . 'inc/modules/breadcrumbs/class-perdita-breadcrumbs.php';

$__bc_orig_option = get_option( Perdita_Breadcrumbs::OPTION );
delete_option( Perdita_Breadcrumbs::OPTION );

/* ------------------------------------------------------------------ */
/* 1. Descriptor and defaults                                          */
/* ------------------------------------------------------------------ */

$__bc_desc = include PERDITA_CORE_DIR . 'inc/modules/breadcrumbs/module.php';
$ok( is_array( $__bc_desc ) && 'breadcrumbs' === $__bc_desc['id'], 'breadcrumbs: module.php returns a descriptor with id breadcrumbs' );
$ok( 'seo' === $__bc_desc['group'] && true === $__bc_desc['default'], 'breadcrumbs: it lands in the seo group and is on out of the box' );
$ok(
	array() === array_diff( array( 'front', 'rest', 'admin' ), (array) $__bc_desc['contexts'] ),
	'breadcrumbs: rest is in the contexts, because the block editor renders the block through the server-side-render route'
);
$ok( file_exists( PERDITA_CORE_DIR . 'inc/modules/breadcrumbs/block.json' ), 'breadcrumbs: the block has a block.json beside the class' );

$__bc_block_json = json_decode( (string) file_get_contents( PERDITA_CORE_DIR . 'inc/modules/breadcrumbs/block.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading this plugin's own file from disk in a CLI harness.
$ok( is_array( $__bc_block_json ) && Perdita_Breadcrumbs::BLOCK === ( $__bc_block_json['name'] ?? '' ), 'breadcrumbs: block.json declares the perdita/breadcrumbs block' );
$ok( Perdita_Breadcrumbs::EDITOR_HANDLE === ( $__bc_block_json['editorScript'] ?? '' ), 'breadcrumbs: block.json names the inline editor script handle the class registers' );

$__bc_defaults = Perdita_Breadcrumbs::defaults();
$ok( '›' === $__bc_defaults['separator'], 'breadcrumbs: the default separator is a literal character, not an HTML entity that would be escaped on output' );
$ok( false === $__bc_defaults['show_on_front'] && 'none' === $__bc_defaults['auto_insert'], 'breadcrumbs: nothing is inserted anywhere until it is asked for' );

$__bc_clean = Perdita_Breadcrumbs::sanitize( array( 'auto_insert' => 'wherever', 'home_label' => '   ' ) );
$ok( 'none' === $__bc_clean['auto_insert'], 'breadcrumbs: sanitize() falls an unknown placement back to none' );
$ok( $__bc_defaults['home_label'] === $__bc_clean['home_label'], 'breadcrumbs: sanitize() refuses to store a blank home label' );

/* ------------------------------------------------------------------ */
/* 2. Fixtures                                                         */
/* ------------------------------------------------------------------ */

$__bc_parent_term = wp_insert_term( 'Perdita BC Parent', 'category' );
$__bc_parent_term = is_array( $__bc_parent_term ) ? (int) $__bc_parent_term['term_id'] : 0;
$__bc_child_term  = $__bc_parent_term ? wp_insert_term( 'Perdita BC Child', 'category', array( 'parent' => $__bc_parent_term ) ) : 0;
$__bc_child_term  = is_array( $__bc_child_term ) ? (int) $__bc_child_term['term_id'] : 0;

$__bc_post_id = wp_insert_post(
	array(
		'post_title'   => 'Perdita BC Smoke Post',
		'post_content' => 'x',
		'post_status'  => 'publish',
		'post_type'    => 'post',
	)
);
if ( $__bc_child_term ) {
	wp_set_post_terms( $__bc_post_id, array( $__bc_child_term ), 'category' );
}

$__bc_parent_page = wp_insert_post(
	array(
		'post_title'  => 'Perdita BC Parent Page',
		'post_status' => 'publish',
		'post_type'   => 'page',
	)
);
$__bc_child_page  = wp_insert_post(
	array(
		'post_title'  => 'Perdita BC Child Page',
		'post_status' => 'publish',
		'post_type'   => 'page',
		'post_parent' => $__bc_parent_page,
	)
);

/**
 * The titles of a trail, so an assertion reads like the trail does.
 *
 * @param array $trail Trail items.
 * @return string[]
 */
$__bc_titles = function ( array $trail ) {
	return array_map(
		function ( $item ) {
			return isset( $item['title'] ) ? (string) $item['title'] : '';
		},
		$trail
	);
};

/* ------------------------------------------------------------------ */
/* 3. A post inside a nested category                                  */
/* ------------------------------------------------------------------ */

$__bc_post_trail = Perdita_Breadcrumbs::trail( $__bc_post_id );
if ( $__bc_child_term ) {
	$ok(
		array( 'Home', 'Perdita BC Parent', 'Perdita BC Child', 'Perdita BC Smoke Post' ) === $__bc_titles( $__bc_post_trail ),
		'breadcrumbs: a post trail is Home, the whole category chain including parents, then the post'
	);
	$ok( (string) get_term_link( $__bc_parent_term, 'category' ) === $__bc_post_trail[1]['url'], 'breadcrumbs: each category in the chain links to its own archive' );
} else {
	$ok( true, 'breadcrumbs: nested category trail SKIPPED (fixture terms could not be created)' );
	$ok( true, 'breadcrumbs: category links SKIPPED (fixture terms could not be created)' );
}
$ok( home_url( '/' ) === $__bc_post_trail[0]['url'], 'breadcrumbs: the first item is the home page and it is a link' );
$ok( null === $__bc_post_trail[ count( $__bc_post_trail ) - 1 ]['url'], 'breadcrumbs: the last item never carries a url, because it is the thing being looked at' );
$ok( Perdita_Breadcrumbs::trail( $__bc_post_id ) === Perdita_Breadcrumbs::trail( get_post( $__bc_post_id ) ), 'breadcrumbs: trail() takes a post id or a post object and answers the same either way' );

/* ------------------------------------------------------------------ */
/* 4. A nested page                                                    */
/* ------------------------------------------------------------------ */

$__bc_page_trail = Perdita_Breadcrumbs::trail( $__bc_child_page );
$ok(
	array( 'Home', 'Perdita BC Parent Page', 'Perdita BC Child Page' ) === $__bc_titles( $__bc_page_trail ),
	'breadcrumbs: a page trail walks its ancestors, top down'
);
$ok( (string) get_permalink( $__bc_parent_page ) === $__bc_page_trail[1]['url'], 'breadcrumbs: the ancestor page is a link to itself' );

/* ------------------------------------------------------------------ */
/* 5. A term archive and a search, driven off a swapped global query   */
/* ------------------------------------------------------------------ */

$__bc_orig_query     = $GLOBALS['wp_query'];
$__bc_orig_the_query = $GLOBALS['wp_the_query'];

if ( $__bc_child_term ) {
	$GLOBALS['wp_query'] = new WP_Query( array( 'cat' => $__bc_child_term ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a test harness standing in a query for the duration of one assertion, restored immediately below.
	$__bc_term_trail     = Perdita_Breadcrumbs::trail();
	$GLOBALS['wp_query'] = $__bc_orig_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- putting the real query straight back.

	$ok(
		array( 'Home', 'Perdita BC Parent', 'Perdita BC Child' ) === $__bc_titles( $__bc_term_trail ),
		'breadcrumbs: a term archive trail includes the term parents above it'
	);
	$ok( null === $__bc_term_trail[2]['url'] && '' !== (string) $__bc_term_trail[1]['url'], 'breadcrumbs: on a term archive the term itself is the current item and its parent is a link' );
} else {
	$ok( true, 'breadcrumbs: term archive trail SKIPPED (fixture terms could not be created)' );
	$ok( true, 'breadcrumbs: term archive links SKIPPED (fixture terms could not be created)' );
}

// Regression (2027-01-01): a January archive read "December" on any site west of UTC.
foreach ( array( 'America/Los_Angeles', 'UTC', 'Pacific/Kiritimati' ) as $__bc_zone ) {
	$__bc_zone_filter = static function () use ( $__bc_zone ) {
		return $__bc_zone;
	};
	add_filter( 'pre_option_timezone_string', $__bc_zone_filter );
	$GLOBALS['wp_query'] = new WP_Query( array( 'year' => 2027, 'monthnum' => 1 ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- same pattern, restored immediately below.
	$__bc_month_trail    = Perdita_Breadcrumbs::trail();
	$GLOBALS['wp_query'] = $__bc_orig_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- putting the real query straight back.
	remove_filter( 'pre_option_timezone_string', $__bc_zone_filter );
	$ok( array( 'Home', '2027', $GLOBALS['wp_locale']->get_month( 1 ) ) === $__bc_titles( $__bc_month_trail ), 'breadcrumbs: the January 2027 archive reads January with the site in ' . $__bc_zone );
}

$GLOBALS['wp_query'] = new WP_Query( array( 's' => 'perdita breadcrumb probe' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- same pattern, restored immediately below.
$__bc_search_trail   = Perdita_Breadcrumbs::trail();
$GLOBALS['wp_query'] = $__bc_orig_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- putting the real query straight back.
$GLOBALS['wp_the_query'] = $__bc_orig_the_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- and the main-query reference with it.

$ok( 2 === count( $__bc_search_trail ), 'breadcrumbs: a search trail is Home and the search itself' );
$ok( false !== strpos( (string) $__bc_search_trail[1]['title'], 'perdita breadcrumb probe' ), 'breadcrumbs: the search item names what was searched for' );
$ok( null === $__bc_search_trail[1]['url'], 'breadcrumbs: the search item is the current item' );

/* ------------------------------------------------------------------ */
/* 6. Rendering                                                        */
/* ------------------------------------------------------------------ */

// Earlier fragments in the full suite may have run wp_head, so set that count by hand.
global $wp_actions;
$__bc_had_head = isset( $wp_actions['wp_head'] ) ? $wp_actions['wp_head'] : null;
unset( $wp_actions['wp_head'] );
wp_dequeue_style( Perdita_Breadcrumbs::STYLE_HANDLE );
wp_deregister_style( Perdita_Breadcrumbs::STYLE_HANDLE );

$__bc_html = Perdita_Breadcrumbs::render( array( 'post' => $__bc_post_id ) );
$ok( false !== strpos( $__bc_html, '<nav class="perdita-breadcrumbs" aria-label="Breadcrumb">' ), 'breadcrumbs: the markup is a nav labelled Breadcrumb' );
$ok( false !== strpos( $__bc_html, '<ol>' ) && substr_count( $__bc_html, '<li>' ) === count( $__bc_post_trail ), 'breadcrumbs: it is an ordered list with one item per step' );
$ok( 1 === substr_count( $__bc_html, 'aria-current="page"' ), 'breadcrumbs: exactly one item is marked as the current page' );
$ok( false !== strpos( $__bc_html, 'aria-current="page">Perdita BC Smoke Post</span>' ), 'breadcrumbs: the current item is the post, and it is not a link' );

$__bc_html2 = Perdita_Breadcrumbs::render( array( 'post' => $__bc_post_id ) );
$ok( false === strpos( $__bc_html . $__bc_html2, '<style' ), 'breadcrumbs: the markup holds no style tag before wp_head has run, the CSS goes through a style handle' );
$__bc_styles = wp_styles();
$__bc_css    = implode( '', (array) $__bc_styles->get_data( Perdita_Breadcrumbs::STYLE_HANDLE, 'after' ) );
$ok( wp_style_is( Perdita_Breadcrumbs::STYLE_HANDLE, 'enqueued' ), 'breadcrumbs: rendering a trail enqueues the perdita-breadcrumbs style' );
$ok( 1 === substr_count( $__bc_css, '.perdita-breadcrumbs ol{list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;align-items:center;gap:.35em}' ) && false !== strpos( $__bc_css, '.perdita-breadcrumbs__prefix{opacity:.7;margin-right:.35em}' ), 'breadcrumbs: the handle carries the module CSS once, with the flex list and the prefix rules' );

// After wp_head a plain enqueue would print the style in the footer, so the
// trail prints the handle in place, once.
$__bc_reset_style = function () {
	wp_dequeue_style( Perdita_Breadcrumbs::STYLE_HANDLE );
	wp_deregister_style( Perdita_Breadcrumbs::STYLE_HANDLE );
};
$__bc_reset_style();
$wp_actions['wp_head'] = 1;
$__bc_late1 = Perdita_Breadcrumbs::render( array( 'post' => $__bc_post_id ) );
$__bc_late2 = Perdita_Breadcrumbs::render( array( 'post' => $__bc_post_id ) );
if ( null === $__bc_had_head ) {
	unset( $wp_actions['wp_head'] );
} else {
	$wp_actions['wp_head'] = $__bc_had_head;
}
$ok( 1 === preg_match( '#^<style id=[\'"]perdita-breadcrumbs-inline-css[\'"]>\s*\.perdita-breadcrumbs ol\{list-style:none#', $__bc_late1 ), 'breadcrumbs: after wp_head the trail prints its style tag right in front of the nav, the first paint is styled' );
$ok( 0 === strpos( $__bc_late2, '<nav ' ), 'breadcrumbs: a second trail on the same page prints no second style tag' );
$ok( wp_style_is( Perdita_Breadcrumbs::STYLE_HANDLE, 'done' ), 'breadcrumbs: WordPress marks the style done, so the footer prints nothing more' );
$__bc_reset_style();

// A front-end page that will print a trail gets the style queued for the head.
$__bc_early      = ( new ReflectionClass( 'Perdita_Breadcrumbs' ) )->newInstanceWithoutConstructor();
$__bc_plain_id   = wp_insert_post( array( 'post_title' => 'Perdita BC Plain', 'post_content' => 'No trail here.', 'post_status' => 'publish' ) );
$__bc_code_id    = wp_insert_post( array( 'post_title' => 'Perdita BC Code', 'post_content' => 'Before [perdita_breadcrumbs] after.', 'post_status' => 'publish' ) );
$__bc_block_id   = wp_insert_post( array( 'post_title' => 'Perdita BC Block', 'post_content' => '<!-- wp:perdita/breadcrumbs /-->', 'post_status' => 'publish' ) );
$__bc_early_q    = $GLOBALS['wp_query'];
$__bc_early_run  = function ( $post_id ) use ( $__bc_early, $__bc_reset_style ) {
	$__bc_reset_style();
	$GLOBALS['wp_query'] = new WP_Query( array( 'p' => $post_id, 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put straight back below.
	$__bc_early->enqueue_early();
	return wp_style_is( Perdita_Breadcrumbs::STYLE_HANDLE, 'enqueued' );
};
delete_option( Perdita_Breadcrumbs::OPTION );
$ok( false === $__bc_early_run( $__bc_plain_id ), 'breadcrumbs: a post with no trail in it and no automatic insert queues no style' );
$ok( true === $__bc_early_run( $__bc_code_id ), 'breadcrumbs: a post whose content holds the shortcode queues the style for the head' );
$ok( true === $__bc_early_run( $__bc_block_id ), 'breadcrumbs: a post whose content holds the block queues the style for the head' );
update_option( Perdita_Breadcrumbs::OPTION, array( 'auto_insert' => 'before_content' ) );
$ok( true === $__bc_early_run( $__bc_plain_id ), 'breadcrumbs: with the automatic insert on, every single post queues the style for the head' );
delete_option( Perdita_Breadcrumbs::OPTION );
$GLOBALS['wp_query'] = $__bc_early_q; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- putting the real query straight back.
$__bc_reset_style();
wp_delete_post( $__bc_plain_id, true );
wp_delete_post( $__bc_code_id, true );
wp_delete_post( $__bc_block_id, true );

$__bc_no_current = Perdita_Breadcrumbs::render( array( 'post' => $__bc_post_id, 'show_current' => false ) );
$ok( false === strpos( $__bc_no_current, 'Perdita BC Smoke Post' ), 'breadcrumbs: show_current false drops the current item from the markup' );
$ok( $__bc_post_trail === Perdita_Breadcrumbs::trail( $__bc_post_id ), 'breadcrumbs: and trail() is untouched by it, so Perdita Pro schema still gets the whole chain' );

$__bc_prefixed = Perdita_Breadcrumbs::render( array( 'post' => $__bc_post_id, 'prefix' => 'You are here', 'separator' => '/' ) );
$ok( false !== strpos( $__bc_prefixed, 'You are here' ) && false !== strpos( $__bc_prefixed, '>/</span>' ), 'breadcrumbs: the prefix and separator overrides reach the markup' );

$__bc_escape_post = wp_insert_post(
	array(
		'post_title'  => 'Perdita BC <script>alert(1)</script>',
		'post_status' => 'publish',
		'post_type'   => 'page',
	)
);
$__bc_escaped     = Perdita_Breadcrumbs::render( array( 'post' => $__bc_escape_post ) );
$ok( false === strpos( $__bc_escaped, '<script>' ), 'breadcrumbs: a title with markup in it is escaped on output' );
wp_delete_post( $__bc_escape_post, true );

$ok( function_exists( 'perdita_breadcrumbs' ), 'breadcrumbs: the perdita_breadcrumbs() template tag is defined' );
$ok( Perdita_Breadcrumbs::render( array( 'post' => $__bc_post_id ) ) === perdita_breadcrumbs( array( 'post' => $__bc_post_id ), false ), 'breadcrumbs: the template tag returns the markup without printing it when asked not to' );
ob_start();
$__bc_returned = perdita_breadcrumbs( array( 'post' => $__bc_post_id ) );
$__bc_printed  = ob_get_clean();
$ok( '' !== $__bc_printed && $__bc_printed === $__bc_returned, 'breadcrumbs: the template tag prints by default and returns the same string' );

/* ------------------------------------------------------------------ */
/* 7. Shortcode and block, when the module is actually booted          */
/* ------------------------------------------------------------------ */

if ( perdita_core()->modules->is_enabled( 'breadcrumbs' ) ) {
	$ok( shortcode_exists( 'perdita_breadcrumbs' ), 'breadcrumbs: the [perdita_breadcrumbs] shortcode is registered from inside the module' );
	$ok(
		class_exists( 'WP_Block_Type_Registry' ) && WP_Block_Type_Registry::get_instance()->is_registered( Perdita_Breadcrumbs::BLOCK ),
		'breadcrumbs: the perdita/breadcrumbs block is registered'
	);
	$__bc_block = WP_Block_Type_Registry::get_instance()->get_registered( Perdita_Breadcrumbs::BLOCK );
	$ok( $__bc_block && is_callable( $__bc_block->render_callback ), 'breadcrumbs: the block renders server side, so the editor and the front end cannot drift apart' );
} else {
	$ok( true, 'breadcrumbs: shortcode registration SKIPPED (module switched off on this site)' );
	$ok( true, 'breadcrumbs: block registration SKIPPED (module switched off on this site)' );
	$ok( true, 'breadcrumbs: server-side render SKIPPED (module switched off on this site)' );
}

/* ------------------------------------------------------------------ */
/* Cleanup                                                             */
/* ------------------------------------------------------------------ */

wp_delete_post( $__bc_post_id, true );
wp_delete_post( $__bc_child_page, true );
wp_delete_post( $__bc_parent_page, true );
if ( $__bc_child_term ) {
	wp_delete_term( $__bc_child_term, 'category' );
}
if ( $__bc_parent_term ) {
	wp_delete_term( $__bc_parent_term, 'category' );
}
if ( false === $__bc_orig_option ) {
	delete_option( Perdita_Breadcrumbs::OPTION );
} else {
	update_option( Perdita_Breadcrumbs::OPTION, $__bc_orig_option );
}
