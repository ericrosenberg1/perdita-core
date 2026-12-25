<?php
/**
 * Perdita Core uninstaller.
 *
 * Runs ONLY when an admin deletes the plugin from the Plugins screen, not on
 * deactivation. That path is register_deactivation_hook() in perdita-core.php,
 * which clears scheduled events and the server config, and keeps every
 * setting, so you can turn the plugin back on with nothing lost.
 *
 * WHAT THIS REMOVES: settings, caches, the firewall log, schema markers, and
 * derived state: every row, file, scheduled event, rewrite rule, and
 * .htaccess block that exists only to make the plugin work.
 *
 * WHAT THIS KEEPS, ON PURPOSE:
 *   - Form entries ({prefix}perdita_entries) and the perdita_form posts that
 *     define the forms. Visitors typed those in, and the form definitions are
 *     authored content.
 *   - Newsletter subscribers ({prefix}perdita_subscribers). Deleting a mailing
 *     list on plugin removal is unrecoverable and, in several jurisdictions,
 *     means re-collecting consent from everyone on it.
 *   - The SMTP log ({prefix}perdita_smtp_log). Deliverability evidence, which
 *     is exactly what an admin needs to read when a provider asks why a
 *     domain's complaint rate moved, and often needed AFTER removing whatever
 *     was sending the mail.
 *   - Orders and products (perdita_order, perdita_product posts and their
 *     meta). Commercial records. A shop owner who removes this plugin still
 *     needs last year's orders, and no plugin should destroy a financial
 *     trail without being asked.
 *   - SEO settings (option perdita_seo). This is not plugin bookkeeping, it is
 *     live site configuration: titles, meta templates, social defaults, and
 *     the noindex list. It also survives a reinstall intact, which is the
 *     behavior a site owner reinstalling after a support session expects.
 *   - The theme's own token document (option perdita_settings). It belongs to
 *     the Perdita theme, which this plugin only reads.
 *   - The key those secrets were encrypted with, while a setting this file
 *     keeps, or the theme, still has an encrypted value.
 *   - Backup archives in uploads/perdita-core/backups/. They are the last copy
 *     of something, by definition.
 * Anything in that list has to be removed by the person who owns it,
 * deliberately, not as a side effect of clicking Delete on a plugin.
 *
 * @package Perdita_Core
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Options this plugin owns. Every one is a setting, a cache, a schema marker,
 * or a dismissed-notice flag that a reinstall rebuilds.
 *
 * The encrypted credentials some of these hold (SMTP password, Stripe keys,
 * the Search Console client secret, the PageSpeed API key) go with them: they
 * are unreadable without this plugin's code, and leaving a site's live
 * secrets in the options table after the owner deleted the thing that used
 * them is worse than making them paste the values again.
 *
 * @return string[]
 */
function perdita_core_uninstall_options() {
	return array(
		// This plugin's own state: module toggles, migration stamp, schema version.
		'perdita_core',
		'perdita_core_secret_token', // The random secret behind variant file names and unlock links.

		// Module settings.
		'perdita_analytics_settings', // Every consent setting, model included. Visitors' perdita_consent cookies live in their browsers.
		'perdita_backups_settings',
		'perdita_backups_folder_check', // Backup folder exposure check.
		'perdita_caching_settings',
		'perdita_cache_preload',     // Preload progress.
		'perdita_cache_log_name',    // The debug log's random file name.
		'perdita_cache_litespeed',   // LiteSpeed live check result.
		'perdita_cache_folder_probe', // Cache folder exposure check.
		// perdita_forms_settings is kept, like perdita_seo: notification recipients and
		// spam-provider configuration are site configuration, not plugin bookkeeping.
		// perdita_forms_cf7_map is kept with the forms: old [contact-form-7] shortcodes
		// in posts find their imported form through it after a reinstall.
		'perdita_mcp_settings',
		'perdita_pagespeed_settings',
		'perdita_related_posts_settings',
		'perdita_related_posts_generation', // Cache generation number for the related lists.
		'perdita_sales_settings',
		'perdita_search_console_settings',
		'perdita_security_settings',
		'perdita_smtp_settings',
		'perdita_subscriptions_settings',
		'perdita_indexnow',       // Key, engines, submission log.
		'perdita_breadcrumbs',
		'perdita_image_seo',
		'perdita_seo_llms_rules', // Rewrite-flush stamp for llms.txt.

		// MCP OAuth authorization-server state: registered clients, issued
		// grants, and live connections. Every one is a credential for reaching
		// this site, so removing the endpoint has to remove them too, or a
		// reinstall would silently restore access nobody re-approved.
		'perdita_mcp_oauth_clients',
		'perdita_mcp_oauth_grants',
		'perdita_mcp_oauth_connections',
		'perdita_mcp_oauth_registration',

		// The pending new-post notification queue. A work list, not a record:
		// with the module gone there is nothing to send it.
		'perdita_subscriptions_queue',

		// Schema markers. Kept in step with the tables they describe, and the
		// tables that survive are recreated by dbDelta on a reinstall anyway.
		'perdita_forms_db_version',
		'perdita_subscriptions_db_version',

		// Notice flags (dismissed notices and the Turnstile key error).
		'perdita_forms_proxy_ip_notice',
		'perdita_subscriptions_proxy_ip_notice',
		'perdita_forms_turnstile_key_error',

		// Switch to Perdita: what was imported, skipped or deactivated, and
		// the pre-import copies Undo restores. Bookkeeping for this screen.
		'perdita_switch_state',
		'perdita_switch_snapshots',
		'perdita_switch_batch_lock',

		'perdita_security_core_check', // The last core file check.
		// wporg-strip:start
		// An older self-hosted version's options, and this one's record of its clean-up.
		'perdita_core_legacy_done',
		'perdita_crypto_upgraded_token',
		'perdita_firewall_key',
		'perdita_firewall_loader_state',
		'perdita_switch_wp_cache_added',
		// wporg-strip:end
	);
}

/**
 * Transient name prefixes this plugin owns.
 *
 * Several transients are keyed per user, per cart, per IP hash, or per OAuth
 * exchange, so they cannot be enumerated by name. Each prefix below is
 * unambiguously this plugin's, and each row is a cache or a short-lived token
 * with nothing behind it worth keeping.
 *
 * @return string[]
 */
function perdita_core_uninstall_transient_prefixes() {
	return array(
		'perdita_core_',   // Core's own transients.
		'perdita_mcp_',    // API keys, OAuth pending/consent/claim records, rate limiters.
		'perdita_mcpat_',  // MCP OAuth access tokens.
		'perdita_mcprt_',  // MCP OAuth refresh tokens.
		'perdita_mcpc_',   // MCP OAuth client registrations.
		'perdita_sc_',     // Search Console cached report data and OAuth state.
		'perdita_psi_',    // PageSpeed Insights results.
		'perdita_sec_',    // Security module's login rate limiter.
		'perdita_sales_',  // Carts.
		'perdita_subs_rl_', // Subscription signup rate limiter.
		'perdita_fl_',     // Forms submission rate limiter.
		'perdita_backups_notice_',
		'perdita_indexnow_', // Sitemap ping throttle.
		'perdita_image_sitemap', // Cached image sitemap XML.
		'perdita_seo_llms_', // Cached llms.txt and llms-full.txt.
		'perdita_cache_preload_', // The page cache preload's batch lock.
		'perdita_switch_', // The Switch to Perdita screen's running meta batch.
	);
}

/**
 * Remove this plugin's options, transients and scheduled events from the
 * CURRENT site.
 */
function perdita_core_uninstall_site() {
	global $wpdb;

	// The .htaccess blocks, the page cache folder, and the firewall's log.
	Perdita_Caching::shut_down();
	Perdita_Caching::delete_files();
	Perdita_Security::teardown();
	Perdita_Core_Firewall::uninstall();

	// The backups folder, when the only files in it are the guards. An
	// archive in it is a backup, and it stays with its guards.
	$backups = Perdita_Backups::dir();
	if ( is_dir( $backups ) && ! array_diff( (array) scandir( $backups ), array( '.', '..', 'index.html', 'web.config', '.htaccess' ) ) ) {
		( new WP_Filesystem_Direct( null ) )->delete( $backups, true );
	}
	$folder = Perdita_Core::data_dir();
	if ( is_dir( $folder ) && ! array_diff( (array) scandir( $folder ), array( '.', '..' ) ) ) {
		( new WP_Filesystem_Direct( null ) )->rmdir( $folder );
	}

	foreach ( perdita_core_uninstall_options() as $option ) {
		delete_option( $option );
	}

	// Scheduled events. The deactivation hook normally clears these first, but
	// deleting a plugin that was already inactive (or whose deactivation hook
	// never ran, e.g. removed by hand from the filesystem and then deleted)
	// skips that, so repeat it here.
	foreach (
		array(
			'perdita_backups_run',
			'perdita_subscriptions_send_batch',
			'perdita_indexnow_submit',
			'perdita_cache_gc',
			'perdita_cache_gc_soon',
			'perdita_cache_preload_batch',
			'perdita_cache_preload_start',
			'perdita_switch_batch',
			'perdita_security_core_check_run',
			// wporg-strip:start
			'perdita_core_legacy_finish',
			// wporg-strip:end
		) as $hook
	) {
		// Every event on the hook, whatever its arguments: the preload's
		// scheduled refresh is booked with array( 'refresh' ), which
		// wp_clear_scheduled_hook( $hook ) alone never matches.
		wp_unschedule_hook( $hook );
	}

	// Transients, including the per-user and per-hash ones that cannot be
	// named individually. Deleting the rows directly (rather than calling
	// delete_transient() on names we would have to guess) is the only way to
	// reach them, and the timeout companion rows go with them.
	foreach ( perdita_core_uninstall_transient_prefixes() as $prefix ) {
		$like = $wpdb->esc_like( $prefix ) . '%';
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no core function deletes transients by prefix, and this runs once at uninstall.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				'_transient_' . $like,
				'_transient_timeout_' . $like
			)
		);
	}

	// Related posts lists, saved on each post under a per-setting name.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $wpdb->esc_like( '_perdita_related_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no core function deletes meta by prefix.

	// WordPress builds its rules again on the next request, without this
	// plugin's llms.txt, sign-in, and form addresses.
	delete_option( 'rewrite_rules' );

	// Switch to Perdita's undo marks on terms. The SEO titles and
	// descriptions an import wrote stay, like perdita_seo.
	delete_metadata( 'term', 0, '_perdita_switch_from', '', true );
	delete_metadata( 'term', 0, '_perdita_switch_wrote', '', true );

	wp_cache_flush();
}

/**
 * Delete the key Perdita_Crypto uses, unless a setting this file keeps, the
 * theme, or an add-on still has a value encrypted with it on any site.
 *
 * @param int[] $site_ids Site ids, or array( 0 ) outside multisite.
 */
function perdita_core_uninstall_key( array $site_ids ) {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( 'psx1:' ) . '%';
	if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key LIKE %s AND meta_value LIKE %s LIMIT 1', $wpdb->usermeta, $wpdb->esc_like( '_perdita_' ) . '%', $like ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one look at uninstall.
		return;
	}
	foreach ( $site_ids as $id ) {
		$table = $id ? $wpdb->get_blog_prefix( $id ) . 'options' : $wpdb->options;
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name LIKE %s AND option_value LIKE %s LIMIT 1', $table, $wpdb->esc_like( 'perdita' ) . '%', $like ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one look at uninstall.
			return;
		}
	}
	delete_network_option( get_main_network_id(), 'perdita_secret_token' );
}

// WordPress runs this file with the plugin off, so none of its classes are
// loaded yet.
if ( ! defined( 'PERDITA_CORE_DIR' ) ) {
	define( 'PERDITA_CORE_DIR', trailingslashit( __DIR__ ) );
	define( 'PERDITA_CORE_FILE', __DIR__ . '/perdita-core.php' );
}
require_once PERDITA_CORE_DIR . 'inc/class-perdita-core.php';
require_once PERDITA_CORE_DIR . 'inc/class-perdita-core-htaccess.php';
require_once PERDITA_CORE_DIR . 'inc/modules/backups/class-perdita-backups.php';
require_once PERDITA_CORE_DIR . 'inc/modules/caching/class-perdita-caching.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-security.php';
require_once PERDITA_CORE_DIR . 'inc/modules/security/class-perdita-core-firewall.php';

$perdita_core_site_ids = array( 0 );
if ( is_multisite() ) {
	$perdita_core_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $perdita_core_site_ids as $perdita_core_site_id ) {
		switch_to_blog( $perdita_core_site_id );
		perdita_core_uninstall_site();
		restore_current_blog();
	}
} else {
	perdita_core_uninstall_site();
}
perdita_core_uninstall_key( $perdita_core_site_ids );

// An option some earlier versions wrote.
delete_site_option( 'perdita_core_auto_updates_defaulted' );

// Plugin notices each person dismissed on the Switch to Perdita screen.
// User meta is network-wide, so this runs once.
delete_metadata( 'user', 0, 'perdita_switch_dismissed', '', true );

// The out-of-step versions notice and the Simple Consent Manager note, each
// person's dismissal.
delete_metadata( 'user', 0, 'perdita_core_version_notice_dismissed', '', true );
delete_metadata( 'user', 0, 'perdita_analytics_scm_dismissed', '', true );
delete_metadata( 'user', 0, 'perdita_core_theme_notice_dismissed', '', true );
