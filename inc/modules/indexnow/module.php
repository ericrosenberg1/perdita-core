<?php
/**
 * IndexNow module descriptor.
 *
 * Included on every request for discovery, so this stays tiny: it returns
 * metadata only. The classes named below load lazily, and only when the
 * module is enabled and the request matches one of its contexts.
 *
 * Every context but 'always' is listed on purpose. 'front' serves the
 * /<key>.txt verification file and catches WP-CLI publishes (WP-CLI is
 * neither admin nor REST nor cron, so it boots as 'front'). 'admin' and
 * 'rest' catch the classic editor and the block editor saving a post.
 * 'cron' runs the debounced submission itself.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

return array(
	'id'          => 'indexnow',
	'label'       => __( 'IndexNow', 'perdita-core' ),
	'description' => __( 'Tell Bing, Yandex, and every other IndexNow search engine the moment you publish, update, or remove a post. No sign-up needed.', 'perdita-core' ),
	'group'       => 'seo',
	// Off until the owner turns the module on, since it sends post addresses
	// to an outside service.
	'default'     => false,
	// wporg-strip:start
	'self_hosted_default' => true,
	// wporg-strip:end
	'disclosure'  => array(
		'text' => __( 'When this is on, Perdita sends the URL of each post you publish or update to the IndexNow service that Bing and other search engines run.', 'perdita-core' ),
		'link' => 'https://www.indexnow.org/',
		'label' => __( 'About IndexNow', 'perdita-core' ),
	),
	'contexts'    => array( 'front', 'admin', 'rest', 'cron' ),
	'class'       => 'Perdita_IndexNow',
	'file'        => 'class-perdita-indexnow.php',
	'admin_class' => 'Perdita_IndexNow_Admin',
	'admin_file'  => 'class-perdita-indexnow-admin.php',
);
