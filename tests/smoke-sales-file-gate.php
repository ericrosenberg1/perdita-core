<?php
/**
 * Perdita Core smoke tests: a product's file can't point at private files.
 *
 * Loaded by tests/smoke.php. Products use capability_type post, so an Author
 * can create and publish one. Until 2026-12-10 any product editor could type
 * any path under uploads, and delivery only checked that the file sat inside
 * uploads. Perdita keeps database dumps and copies of edited config files
 * there (perdita-backups, perdita-switch-backups), so an Author who learned a
 * backup's name could attach it to a product, buy it, and download the
 * site's database. Now:
 *  - only manage_options may set or change the free-text path, and the
 *    attachment id must name an attachment the editor may use,
 *  - product_file_path() refuses Perdita's private folders and server-side
 *    file types whatever the stored meta says, and the download handler
 *    refuses the same files.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

echo "\n--- sales product file gate (tests/smoke-sales-file-gate.php) ---\n";

require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales.php';
require_once PERDITA_CORE_DIR . 'inc/modules/sales/class-perdita-sales-admin.php';
require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';
require_once PERDITA_CORE_DIR . 'inc/switch/class-perdita-switch-backups.php';
require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

$sfg_orig_user = get_current_user_id();
$sfg_up        = wp_get_upload_dir();
$sfg_base      = trailingslashit( $sfg_up['basedir'] );
$sfg_made      = array(); // Files this test wrote.
$sfg_dirs      = array(); // Folders this test created.
$sfg_mkdir     = function ( $dir ) use ( &$sfg_dirs ) {
	$missing = array();
	for ( $d = $dir; ! is_dir( $d ) && dirname( $d ) !== $d; $d = dirname( $d ) ) {
		$missing[] = $d;
	}
	if ( $missing ) {
		wp_mkdir_p( $dir );
		$sfg_dirs = array_merge( $sfg_dirs, array_reverse( $missing ) );
	}
};
$sfg_write = function ( $rel, $body = 'smoke' ) use ( $sfg_base, $sfg_mkdir, &$sfg_made ) {
	$sfg_mkdir( dirname( $sfg_base . $rel ) );
	file_put_contents( $sfg_base . $rel, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$sfg_made[] = $sfg_base . $rel;
	return $rel;
};
$sfg_path = function ( $rel ) {
	return Perdita_Sales::product_file_path( array( 'file_id' => 0, 'file_path' => $rel ) );
};

// The products the owner sells: one in a folder the owner made, one in the
// normal dated uploads folder.
$sfg_pdf    = $sfg_write( 'perdita-smoke-dl/book.pdf', '%PDF-1.4 smoke' );
$sfg_zip    = $sfg_write( 'perdita-smoke-dl/pack.zip' );
$sfg_epub   = $sfg_write( 'perdita-smoke-dl/novel.epub' );
$sfg_dated  = ltrim( (string) $sfg_up['subdir'], '/' ) . '/perdita-smoke-dated.mp3';
$sfg_write( $sfg_dated );
$ok( realpath( $sfg_base . $sfg_pdf ) === $sfg_path( $sfg_pdf ), 'sales file gate: a PDF in a folder the owner made still resolves' );
$ok( realpath( $sfg_base . $sfg_zip ) === $sfg_path( $sfg_zip ), 'sales file gate: a zip still resolves' );
$ok( realpath( $sfg_base . $sfg_epub ) === $sfg_path( $sfg_epub ), 'sales file gate: an epub still resolves' );
$ok( realpath( $sfg_base . $sfg_dated ) === $sfg_path( $sfg_dated ), 'sales file gate: an mp3 in the dated uploads folder still resolves' );

// The private folders come from the modules' own names, so a rename can't
// drift out of the list.
$sfg_private = array(
	Perdita_Backups::DIR_NAME,
	Perdita_Switch_Backups::DIR,
	basename( untrailingslashit( Perdita_Caching::cache_dir() ) ),
	'perdita-forms-pro-uploads', // Perdita Pro's form uploads (Perdita_Forms_Pro_Uploads::DIR_NAME).
);
$sfg_listed = method_exists( 'Perdita_Sales', 'private_upload_dirs' ) ? array_map( 'wp_normalize_path', Perdita_Sales::private_upload_dirs() ) : array();
$sfg_consts = defined( 'Perdita_Sales::PRIVATE_UPLOAD_DIRS' ) ? Perdita_Sales::PRIVATE_UPLOAD_DIRS : array();
foreach ( $sfg_private as $sfg_dir ) {
	$ok( in_array( wp_normalize_path( $sfg_base . $sfg_dir . '/' ), $sfg_listed, true ), 'sales file gate: private_upload_dirs() lists uploads/' . $sfg_dir );
	$sfg_rel = $sfg_write( $sfg_dir . '/perdita-smoke-secret.zip' );
	$ok( '' === $sfg_path( $sfg_rel ), 'sales file gate: a zip inside uploads/' . $sfg_dir . ' is refused' );
}
// Perdita_Sales keeps a fallback name beside each constant, for a request
// where that module's class isn't loaded. A rename has to change both.
foreach ( $sfg_consts as $sfg_const => $sfg_fallback ) {
	if ( '' === $sfg_const || ( 0 === strpos( $sfg_const, 'Perdita_Forms_Pro_' ) && ! defined( $sfg_const ) ) ) {
		continue; // Perdita Pro isn't loaded in this suite.
	}
	$ok( defined( $sfg_const ) && constant( $sfg_const ) === $sfg_fallback, 'sales file gate: the fallback name for ' . $sfg_const . ' matches the constant' );
}
$ok( 'perdita-cache' === basename( untrailingslashit( Perdita_Caching::cache_dir() ) ) && in_array( 'perdita-cache', $sfg_consts, true ), 'sales file gate: the page cache folder name matches Perdita_Caching::cache_dir()' );

$ok( '' === $sfg_path( strtoupper( Perdita_Backups::DIR_NAME ) . '/perdita-smoke-secret.zip' ), 'sales file gate: a backup named in other letter case is refused' );
$ok( '' === $sfg_path( $sfg_base . Perdita_Backups::DIR_NAME . '/perdita-smoke-secret.zip' ), 'sales file gate: an absolute path into the backups folder is refused' );
$ok( '' === $sfg_path( 'perdita-smoke-dl/../' . Perdita_Backups::DIR_NAME . '/perdita-smoke-secret.zip' ), 'sales file gate: a path that climbs into the backups folder is refused' );

// A symlink with an innocent name that resolves into a private folder.
$sfg_link = $sfg_base . 'perdita-smoke-dl/innocent.pdf';
if ( @symlink( $sfg_base . Perdita_Backups::DIR_NAME . '/perdita-smoke-secret.zip', $sfg_link ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$sfg_made[] = $sfg_link;
	$ok( '' === $sfg_path( 'perdita-smoke-dl/innocent.pdf' ), 'sales file gate: a symlink into the backups folder is refused' );
}

// A site owner can add a folder through the filter.
$sfg_write( 'perdita-smoke-owner-private/payroll.pdf' );
$sfg_extra = function ( $dirs ) {
	$dirs[] = 'perdita-smoke-owner-private';
	return $dirs;
};
add_filter( 'perdita_sales_private_upload_dirs', $sfg_extra );
$ok( '' === $sfg_path( 'perdita-smoke-owner-private/payroll.pdf' ), 'sales file gate: perdita_sales_private_upload_dirs adds a folder the owner keeps private' );
remove_filter( 'perdita_sales_private_upload_dirs', $sfg_extra );
$ok( '' !== $sfg_path( 'perdita-smoke-owner-private/payroll.pdf' ), 'sales file gate: (control) without the filter that folder is an ordinary one' );

// A private folder at any depth below uploads. On a network's main site,
// uploads/sites/<id>/ holds each sub-site's uploads, backups included.
foreach ( array( 'perdita-smoke-nest/sites/2/' . Perdita_Backups::DIR_NAME . '/x.zip', 'perdita-smoke-nest/some/deep/perdita-cache/page.html', 'perdita-smoke-nest/sites/3/' . Perdita_Switch_Backups::DIR . '/htaccess.bak', 'perdita-smoke-nest/sites/4/perdita-forms-pro-uploads/cv.pdf', 'perdita-smoke-nest/sites/2/' . strtoupper( Perdita_Backups::DIR_NAME ) . '/y.zip' ) as $sfg_rel ) {
	$sfg_write( $sfg_rel );
	$ok( '' === $sfg_path( $sfg_rel ), 'sales file gate: refuses ' . $sfg_rel . ', a private folder below the top of uploads' );
}
$sfg_rel = 'sites/2/' . Perdita_Backups::DIR_NAME . '/perdita-smoke-set.zip';
$sfg_write( $sfg_rel );
$ok( '' === $sfg_path( $sfg_rel ), 'sales file gate: refuses ' . $sfg_rel . ', a sub-site\'s backup typed from the main site' );
foreach ( array( 'perdita-smoke-nest/some/' . Perdita_Backups::DIR_NAME . '-public/x.zip', 'perdita-smoke-nest/some/' . Perdita_Backups::DIR_NAME . '.zip' ) as $sfg_rel ) {
	$sfg_write( $sfg_rel );
	$ok( realpath( $sfg_base . $sfg_rel ) === $sfg_path( $sfg_rel ), 'sales file gate: (control) delivers ' . $sfg_rel . ', since only a whole folder name counts' );
}
$sfg_write( 'perdita-smoke-nest/a/perdita-smoke-owner-private/payroll.pdf' );
$sfg_write( 'perdita-smoke-nest/x/owner/vault/a.pdf' );
$sfg_write( 'perdita-smoke-nest/x/owner/a.pdf' );
$sfg_extra2 = function ( $dirs ) {
	$dirs[] = 'perdita-smoke-owner-private';
	$dirs[] = 'owner/vault';
	return $dirs;
};
add_filter( 'perdita_sales_private_upload_dirs', $sfg_extra2 );
$ok( '' === $sfg_path( 'perdita-smoke-nest/a/perdita-smoke-owner-private/payroll.pdf' ), 'sales file gate: a folder the filter adds counts at any depth' );
$ok( '' === $sfg_path( 'perdita-smoke-nest/x/owner/vault/a.pdf' ), 'sales file gate: a two-level folder the filter adds counts at any depth' );
$ok( '' !== $sfg_path( 'perdita-smoke-nest/x/owner/a.pdf' ), 'sales file gate: (control) half of a two-level folder name is an ordinary folder' );
remove_filter( 'perdita_sales_private_upload_dirs', $sfg_extra2 );

// File types that are never a product and are dangerous to hand out: PHP
// or SQL anywhere after the first dot, a log or server config as the last
// extension, and any dotfile.
foreach ( array( 'shell.php', 'shell.PHP', 'old.php5', 'page.phtml', 'lib.phar', 'shell.php.pdf', 'wp-config.php.bak', 'dump.sql', 'dump.sql.gz', 'dump.sql.zip', 'debug.log', 'error.log', 'debug.log.php', 'php.ini', 'site.htaccess', 'users.htpasswd', '.htaccess', '.user.ini', '.env', '.secret.pdf', 'wp-config.php~', 'dump.sql~', 'debug.log~', 'debug.log.1', 'debug.log.2.gz', 'debug.log.gz', 'debug.log.old', 'debug.log-20261229', 'debug.log-20261229.gz', 'site.sqlite', 'site.sqlite3', 'site.sqlite.zip', 'server.pem', 'server.PEM', 'server.key', 'server.key~' ) as $sfg_name ) {
	$sfg_rel = $sfg_write( 'perdita-smoke-dl/' . $sfg_name );
	$ok( '' === $sfg_path( $sfg_rel ), 'sales file gate: refuses a ' . $sfg_name . ' file' );
}

// Real products whose names share a part with a script type, a log, or
// server config still deliver.
foreach ( array( 'manual.pl.pdf', 'tool.py', 'setup.sh', 'run.cgi', 'page.shtml', 'app.jsp', 'site.asp', 'site.aspx', 'error.log.pdf', 'config.ini.txt', 'captains.log.1.pdf', 'photo.1.zip', 'dialog.1.zip', 'keyboard.zip' ) as $sfg_name ) {
	$sfg_rel = $sfg_write( 'perdita-smoke-dl/' . $sfg_name );
	$ok( realpath( $sfg_base . $sfg_rel ) === $sfg_path( $sfg_rel ), 'sales file gate: delivers a ' . $sfg_name . ' file' );
}

// Apple Keynote decks share .key with private keys. A deck is a zip file.
$sfg_rel = $sfg_write( 'perdita-smoke-dl/deck.key', "PK\x03\x04smoke" );
$ok( realpath( $sfg_base . $sfg_rel ) === $sfg_path( $sfg_rel ), 'sales file gate: delivers a Keynote deck named deck.key' );
$sfg_rel = $sfg_write( 'perdita-smoke-dl/empty.key', '' );
$ok( '' === $sfg_path( $sfg_rel ), 'sales file gate: refuses an empty .key file' );

// perdita_sales_refuse_file overturns the name check, and nothing else.
$sfg_sqlzip = $sfg_write( 'perdita-smoke-dl/catalog.sql.zip' );
$sfg_seen   = array();
$sfg_allow  = function ( $refused, $real_path ) use ( &$sfg_seen ) {
	$sfg_seen[] = array( $refused, $real_path );
	return 'catalog.sql.zip' === basename( $real_path ) ? false : $refused;
};
add_filter( 'perdita_sales_refuse_file', $sfg_allow, 10, 2 );
$ok( realpath( $sfg_base . $sfg_sqlzip ) === $sfg_path( $sfg_sqlzip ), 'sales file gate: perdita_sales_refuse_file lets an owner deliver a real .sql.zip product' );
$ok( array( array( true, realpath( $sfg_base . $sfg_sqlzip ) ) ) === $sfg_seen, 'sales file gate: perdita_sales_refuse_file gets the verdict and the real path, once' );
$sfg_bk_sqlzip = $sfg_write( Perdita_Backups::DIR_NAME . '/catalog.sql.zip' );
$ok( '' === $sfg_path( $sfg_bk_sqlzip ), 'sales file gate: perdita_sales_refuse_file never lets a file out of a private folder' );
remove_filter( 'perdita_sales_refuse_file', $sfg_allow, 10 );
$ok( '' === $sfg_path( $sfg_sqlzip ), 'sales file gate: (control) without the filter a .sql.zip is refused' );

// The stored meta itself, written straight to the database the way a bad
// save, an import, or an old version could have left it.
$sfg_prod = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_PRODUCT, 'post_title' => 'Smoke File Gate Product', 'post_status' => 'publish' ) );
update_post_meta( $sfg_prod, '_perdita_sales_type', 'digital' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', Perdita_Backups::DIR_NAME . '/perdita-smoke-secret.zip' );
$ok( '' === Perdita_Sales::product_file_path( Perdita_Sales::product( $sfg_prod ) ), 'sales file gate: stored meta naming a backup resolves to nothing' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', 'perdita-smoke-dl/dump.sql' );
$ok( '' === Perdita_Sales::product_file_path( Perdita_Sales::product( $sfg_prod ) ), 'sales file gate: stored meta naming a .sql file resolves to nothing' );

// The attachment id must name an attachment.
$sfg_not_att = wp_insert_post( array( 'post_title' => 'Smoke Not An Attachment', 'post_status' => 'draft' ) );
update_post_meta( $sfg_not_att, '_wp_attached_file', $sfg_pdf );
$ok( '' === Perdita_Sales::product_file_path( array( 'file_id' => $sfg_not_att, 'file_path' => '' ) ), 'sales file gate: a file id that names a post, not an attachment, resolves to nothing' );
$sfg_att = wp_insert_attachment( array( 'post_title' => 'Smoke Book', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit', 'post_author' => 1 ), $sfg_base . $sfg_pdf );
$ok( realpath( $sfg_base . $sfg_pdf ) === Perdita_Sales::product_file_path( array( 'file_id' => $sfg_att, 'file_path' => '' ) ), 'sales file gate: a media library attachment still resolves' );
$sfg_bad_att = wp_insert_attachment( array( 'post_title' => 'Smoke Backup Attachment', 'post_mime_type' => 'application/zip', 'post_status' => 'inherit', 'post_author' => 1 ), $sfg_base . Perdita_Backups::DIR_NAME . '/perdita-smoke-secret.zip' );
$ok( '' === Perdita_Sales::product_file_path( array( 'file_id' => $sfg_bad_att, 'file_path' => '' ) ), 'sales file gate: an attachment whose file sits in the backups folder is refused' );

// --- The download handler, end to end: a paid order holding the product.
// A refused file returns the "invalid link" error. A good file reaches the
// download counter, where the test stops it before any bytes stream. ---
$sfg_sales  = new Perdita_Sales( perdita_core() );
$sfg_stream = new ReflectionMethod( 'Perdita_Sales', 'stream_download' );
if ( PHP_VERSION_ID < 80100 ) { $sfg_stream->setAccessible( true ); }
$sfg_settings = function ( $value ) {
	$value                  = is_array( $value ) ? $value : array();
	$value['max_downloads'] = 5;
	return $value;
};
add_filter( 'option_' . Perdita_Sales::OPTION, $sfg_settings );
add_filter( 'default_option_' . Perdita_Sales::OPTION, $sfg_settings );
$sfg_stop = function ( $check, $object_id, $meta_key ) {
	if ( 0 === strpos( (string) $meta_key, '_perdita_sales_dl_count_' ) ) {
		throw new RuntimeException( 'perdita-smoke-would-stream' );
	}
	return $check;
};
add_filter( 'update_post_metadata', $sfg_stop, 10, 3 );
$sfg_order = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_ORDER, 'post_title' => 'Smoke File Gate Order', 'post_status' => 'publish' ) );
update_post_meta( $sfg_order, '_perdita_sales_status', 'paid' );
update_post_meta( $sfg_order, '_perdita_sales_items', array( array( 'id' => $sfg_prod, 'type' => 'digital', 'title' => 'Smoke File Gate Product', 'qty' => 1 ) ) );
$sfg_download = function () use ( $sfg_stream, $sfg_sales, $sfg_order, $sfg_prod ) {
	$exp = time() + 600;
	try {
		$res = $sfg_stream->invoke( $sfg_sales, $sfg_order, $sfg_prod, 0, $exp, Perdita_Sales::download_token( $sfg_order, $sfg_prod, 0, $exp ) );
	} catch ( RuntimeException $e ) {
		return 'perdita-smoke-would-stream' === $e->getMessage() ? 'stream' : 'error';
	}
	return is_wp_error( $res ) ? $res->get_error_code() : 'other';
};
$sfg_links = function () use ( $sfg_sales, $sfg_order ) {
	return count( $sfg_sales->digital_links_for_order( $sfg_order ) );
};

update_post_meta( $sfg_prod, '_perdita_sales_file_path', $sfg_pdf );
$ok( 'stream' === $sfg_download() && 1 === $sfg_links(), 'sales file gate: the download handler streams a paid PDF product and the receipt lists its link' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', Perdita_Backups::DIR_NAME . '/perdita-smoke-secret.zip' );
$ok( 'denied' === $sfg_download() && 0 === $sfg_links(), 'sales file gate: the download handler refuses a product pointed at a database backup, and the receipt lists no link' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', Perdita_Switch_Backups::DIR . '/perdita-smoke-secret.zip' );
$ok( 'denied' === $sfg_download(), 'sales file gate: the download handler refuses a product pointed at the Switch backups folder' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', 'perdita-smoke-dl/dump.sql' );
$ok( 'denied' === $sfg_download(), 'sales file gate: the download handler refuses a product pointed at a .sql file' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', 'perdita-smoke-dl/.htaccess' );
$ok( 'denied' === $sfg_download(), 'sales file gate: the download handler refuses a product pointed at an .htaccess file' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', 'perdita-smoke-dl/manual.pl.pdf' );
$ok( 'stream' === $sfg_download() && 1 === $sfg_links(), 'sales file gate: the download handler streams a manual.pl.pdf product and the receipt lists its link' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', 'perdita-smoke-dl/tool.py' );
$ok( 'stream' === $sfg_download() && 1 === $sfg_links(), 'sales file gate: the download handler streams a tool.py product and the receipt lists its link' );
update_post_meta( $sfg_prod, '_perdita_sales_file_path', 'perdita-smoke-dl/dump.sql.gz' );
$ok( 'denied' === $sfg_download() && 0 === $sfg_links(), 'sales file gate: the download handler refuses a dump.sql.gz product, and the receipt lists no link' );
remove_filter( 'update_post_metadata', $sfg_stop, 10 );
remove_filter( 'option_' . Perdita_Sales::OPTION, $sfg_settings );
remove_filter( 'default_option_' . Perdita_Sales::OPTION, $sfg_settings );

// --- The save gate: who may set the path and the attachment. ---
$sfg_registered = post_type_exists( Perdita_Sales::CPT_PRODUCT );
if ( ! $sfg_registered ) {
	$sfg_sales->register_cpts();
}
$sfg_stale = get_user_by( 'login', 'perdita_smoke_sfg_author' );
if ( $sfg_stale ) {
	wp_delete_user( $sfg_stale->ID ); // Left behind by an interrupted run.
}
$sfg_author = wp_insert_user( array( 'user_login' => 'perdita_smoke_sfg_author', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
$sfg_aprod  = wp_insert_post( array( 'post_type' => Perdita_Sales::CPT_PRODUCT, 'post_title' => 'Smoke Author Product', 'post_status' => 'publish', 'post_author' => $sfg_author ) );
update_post_meta( $sfg_aprod, '_perdita_sales_file_path', $sfg_pdf );
$sfg_own_att = wp_insert_attachment( array( 'post_title' => 'Smoke Author Zip', 'post_mime_type' => 'application/zip', 'post_status' => 'inherit', 'post_author' => $sfg_author ), $sfg_base . $sfg_zip );

wp_set_current_user( $sfg_author );
$ok( current_user_can( get_post_type_object( Perdita_Sales::CPT_PRODUCT )->cap->publish_posts ) && current_user_can( 'edit_post', $sfg_aprod ), 'sales file gate: (setup) an Author can publish and edit a product, so the save gate matters' );

$sfg_admin_ui = ( new ReflectionClass( 'Perdita_Sales_Admin' ) )->newInstanceWithoutConstructor();
$sfg_save     = function ( $post_id, array $fields ) use ( $sfg_admin_ui ) {
	$nonce    = wp_create_nonce( 'perdita_sales_product_meta' );
	$_POST    = array_merge( array( 'perdita_sales_product_nonce' => $nonce, 'perdita_sales_price' => '9', 'perdita_sales_type' => 'digital' ), $fields );
	$_REQUEST = $_POST;
	$sfg_admin_ui->save_product_meta( $post_id, get_post( $post_id ) );
	$_POST    = array();
	$_REQUEST = array();
};

$sfg_save( $sfg_aprod, array( 'perdita_sales_file_path' => Perdita_Backups::DIR_NAME . '/perdita-smoke-secret.zip' ) );
$ok( $sfg_pdf === get_post_meta( $sfg_aprod, '_perdita_sales_file_path', true ), 'sales file gate: an Author cannot change the server path (the stored value stays)' );
$sfg_save( $sfg_aprod, array( 'perdita_sales_file_path' => '' ) );
$ok( $sfg_pdf === get_post_meta( $sfg_aprod, '_perdita_sales_file_path', true ), 'sales file gate: an Author cannot clear the server path either' );
$ok( 9.0 === (float) get_post_meta( $sfg_aprod, '_perdita_sales_price', true ), 'sales file gate: (control) the Author\'s other fields still save' );

$sfg_save( $sfg_aprod, array( 'perdita_sales_file_id' => (string) $sfg_not_att ) );
$ok( 0 === (int) get_post_meta( $sfg_aprod, '_perdita_sales_file_id', true ), 'sales file gate: a file id that is not an attachment is not stored' );
$sfg_save( $sfg_aprod, array( 'perdita_sales_file_id' => (string) $sfg_att ) );
$ok( 0 === (int) get_post_meta( $sfg_aprod, '_perdita_sales_file_id', true ), 'sales file gate: an Author cannot attach an administrator\'s media file' );
$sfg_save( $sfg_aprod, array( 'perdita_sales_file_id' => (string) $sfg_own_att ) );
$ok( $sfg_own_att === (int) get_post_meta( $sfg_aprod, '_perdita_sales_file_id', true ), 'sales file gate: an Author can attach their own media file' );

wp_set_current_user( 1 );
$sfg_save( $sfg_aprod, array( 'perdita_sales_file_path' => $sfg_zip, 'perdita_sales_file_id' => (string) $sfg_att ) );
$ok( $sfg_zip === get_post_meta( $sfg_aprod, '_perdita_sales_file_path', true ), 'sales file gate: an administrator can change the server path' );
$ok( $sfg_att === (int) get_post_meta( $sfg_aprod, '_perdita_sales_file_id', true ), 'sales file gate: an administrator can attach any media file' );

// The meta box shows an Author the path without a field to change it.
wp_set_current_user( $sfg_author );
ob_start();
$sfg_admin_ui->render_product_meta_box( get_post( $sfg_aprod ) );
$sfg_box = (string) ob_get_clean();
$ok( false === strpos( $sfg_box, 'name="perdita_sales_file_path"' ) && false !== strpos( $sfg_box, esc_html( $sfg_zip ) ), 'sales file gate: an Author sees the server path but no field to change it' );
wp_set_current_user( 1 );
ob_start();
$sfg_admin_ui->render_product_meta_box( get_post( $sfg_aprod ) );
$sfg_box = (string) ob_get_clean();
$ok( false !== strpos( $sfg_box, 'name="perdita_sales_file_path"' ), 'sales file gate: an administrator gets the server path field' );
$sfg_script = wp_scripts()->get_data( 'perdita-sales-product', 'after' );
$ok( false === stripos( $sfg_box, '<script' ) && is_array( $sfg_script ) && false !== strpos( implode( '', $sfg_script ), 'perdita_sales_type' ) && wp_script_is( 'perdita-sales-product', 'enqueued' ), 'sales admin: the product box prints no script tag, and its type toggle goes through the script API' );
$ok( false !== strpos( $sfg_box, '<tr class="perdita-sales-physical" style="display:none">' ) && false !== strpos( $sfg_box, '<tr class="perdita-sales-digital" style="">' ), 'sales admin: a digital product starts with the physical rows hidden' );
update_post_meta( $sfg_aprod, '_perdita_sales_type', 'physical' );
ob_start();
$sfg_admin_ui->render_product_meta_box( get_post( $sfg_aprod ) );
$sfg_box = (string) ob_get_clean();
$ok( false !== strpos( $sfg_box, '<tr class="perdita-sales-digital" style="display:none">' ) && false !== strpos( $sfg_box, '<tr class="perdita-sales-physical" style="">' ), 'sales admin: a physical product starts with the digital row hidden' );

// Cleanup.
wp_set_current_user( $sfg_orig_user );
foreach ( array( $sfg_prod, $sfg_aprod, $sfg_order, $sfg_not_att ) as $sfg_id ) {
	wp_delete_post( $sfg_id, true );
}
foreach ( array( $sfg_att, $sfg_bad_att, $sfg_own_att ) as $sfg_id ) {
	// wp_delete_attachment() would delete the file, and this test removes its
	// own files below.
	delete_post_meta( $sfg_id, '_wp_attached_file' );
	wp_delete_post( $sfg_id, true );
}
wp_delete_user( $sfg_author );
if ( ! $sfg_registered ) {
	unregister_post_type( Perdita_Sales::CPT_PRODUCT );
	unregister_post_type( Perdita_Sales::CPT_ORDER );
}
foreach ( array_reverse( $sfg_made ) as $sfg_file ) {
	if ( is_link( $sfg_file ) || is_file( $sfg_file ) ) {
		unlink( $sfg_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes the test's own file or symlink.
	}
}
foreach ( array_reverse( $sfg_dirs ) as $sfg_dir ) {
	@rmdir( $sfg_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only a folder this test created, and only once empty.
}
unset( $sfg_box, $sfg_save, $sfg_admin_ui, $sfg_download, $sfg_links, $sfg_path, $sfg_write, $sfg_mkdir );
