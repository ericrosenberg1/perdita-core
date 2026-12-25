<?php
/**
 * /llms.txt and /llms-full.txt. The index lists the site's public content
 * with a one-line summary per item so an AI crawler can find the right page.
 * The full variant inlines post bodies and is off unless switched on.
 *
 * @package Perdita_Core
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves /llms.txt and /llms-full.txt for AI crawlers.
 */
class Perdita_SEO_Llms {

	const QUERY_VAR      = 'perdita_llms';
	const TRANSIENT      = 'perdita_seo_llms_txt';
	const TRANSIENT_FULL = 'perdita_seo_llms_full_txt';
	const RULES_OPTION   = 'perdita_seo_llms_rules';
	const RULES_VERSION  = '1';
	const TTL            = 12 * HOUR_IN_SECONDS;
	const INDEX_PER_TYPE = 200;
	const FULL_POSTS     = 100;
	const SUMMARY_LENGTH = 160;

	/**
	 * SEO store.
	 *
	 * @var Perdita_SEO_Store
	 */
	private $store;

	/**
	 * Register the rewrite, the query var, the responder, and the cache
	 * invalidation.
	 *
	 * @param Perdita_SEO_Store $store SEO store.
	 */
	public function __construct( Perdita_SEO_Store $store ) {
		$this->store = $store;
		add_rewrite_rule( '^llms\.txt$', 'index.php?' . self::QUERY_VAR . '=index', 'top' );
		add_rewrite_rule( '^llms-full\.txt$', 'index.php?' . self::QUERY_VAR . '=full', 'top' );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'wp_loaded', array( $this, 'maybe_flush_rules' ) );
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
		add_action( 'save_post', array( $this, 'invalidate' ) );
		add_action( 'deleted_post', array( $this, 'invalidate' ) );
		add_action( 'update_option_blogname', array( $this, 'invalidate' ) );
		add_action( 'update_option_blogdescription', array( $this, 'invalidate' ) );
	}

	/**
	 * Register the query var the rewrite rule sets.
	 *
	 * @param string[] $vars Query vars.
	 * @return string[]
	 */
	public function query_vars( $vars ) {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	/**
	 * Flush the rewrite rules once, after every post type has registered
	 * (wp_loaded runs after init), so the new rule is in the stored set.
	 */
	public function maybe_flush_rules() {
		if ( self::RULES_VERSION === (string) get_option( self::RULES_OPTION ) ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( self::RULES_OPTION, self::RULES_VERSION );
	}

	/**
	 * Answer /llms.txt and /llms-full.txt. Works from the query var under
	 * pretty permalinks and from the request path otherwise.
	 */
	public function serve() {
		$which = $this->requested();
		if ( '' === $which ) {
			return;
		}
		$enabled = 'full' === $which ? (bool) $this->store->get( 'llms_full_txt' ) : (bool) $this->store->get( 'llms_txt', true );
		if ( ! $enabled ) {
			return;
		}
		$body = $this->content( 'full' === $which );
		if ( ! headers_sent() ) {
			status_header( 200 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'X-Robots-Tag: noindex' );
		}
		self::print_markdown( $body );
		exit;
	}

	/**
	 * Print a Markdown body with &, <, and > escaped, which Markdown reads
	 * back as the same characters. The "> " that opens a quote line stays.
	 *
	 * @param string $body Body.
	 */
	public static function print_markdown( $body ) {
		foreach ( explode( "\n", $body ) as $n => $line ) {
			echo $n > 0 ? "\n" : '';
			if ( 0 === strpos( $line, '> ' ) ) {
				echo '> ';
				$line = substr( $line, 2 );
			}
			echo wp_kses( str_replace( '<', '&lt;', $line ), array() );
		}
	}

	// wporg-strip:start
	/**
	 * Delete an llms.txt or llms-full.txt another SEO plugin wrote into the
	 * site root, once that plugin is gone.
	 *
	 * All in One SEO and Yoast write llms.txt as a static file. The web
	 * server hands a static file out before WordPress ever runs, so after a
	 * switch to Perdita the old plugin's copy kept being served, frozen on
	 * the day it was deactivated, and Perdita's own index never reached a
	 * crawler. Only a file that names its generator is touched, and never
	 * while that generator is still active.
	 *
	 * @param bool $deactivating True from the request that just deactivated
	 *                           the old plugin, whose constants are still
	 *                           defined until that request ends.
	 * @return string[] Files removed, relative to the site root.
	 */
	public static function remove_foreign_static_files( $deactivating = false ) {
		if ( ! Perdita_Core::is_directory_build() ) {
			return self::delete_foreign_static_files( $deactivating );
		}
		// The directory build deletes no file Perdita didn't write, and
		// Perdita never writes llms.txt. The SEO Tools tab names the file
		// and its generator so the owner can delete it.
		return array();
	}

	/**
	 * The self-hosted build's deletion of a marked file.
	 *
	 * @param bool $deactivating See remove_foreign_static_files().
	 * @return string[]
	 */
	private static function delete_foreign_static_files( $deactivating ) {
		if ( ! defined( 'ABSPATH' ) || ( true !== $deactivating && class_exists( 'Perdita_SEO' ) && Perdita_SEO::other_seo_active() ) ) {
			return array();
		}
		$removed = array();
		foreach ( self::static_files() as $name => $generator ) {
			$file = Perdita_Core::site_root() . $name;
			if ( '' === $generator || ! wp_is_writable( $file ) ) {
				continue;
			}
			wp_delete_file( $file );
			if ( ! is_file( $file ) ) {
				$removed[] = $name;
			}
		}
		return $removed;
	}
	// wporg-strip:end

	/**
	 * The llms.txt and llms-full.txt files in the site root, each with the
	 * SEO plugin that marked it as its own, or '' for a file with no mark.
	 *
	 * @return array<string,string> File name => generator name or ''.
	 */
	public static function static_files() {
		$markers = array(
			'Generated by All in One SEO' => 'All in One SEO',
			'Generated by Yoast SEO'      => 'Yoast SEO',
		);
		$found   = array();
		foreach ( array( 'llms.txt', 'llms-full.txt' ) as $name ) {
			$file = Perdita_Core::site_root() . $name;
			if ( ! is_file( $file ) || ! is_readable( $file ) ) {
				continue;
			}
			$head           = (string) file_get_contents( $file, false, null, 0, 2048 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the site root, not a URL.
			$found[ $name ] = '';
			foreach ( $markers as $marker => $generator ) {
				if ( false !== strpos( $head, $marker ) ) {
					$found[ $name ] = $generator;
					break;
				}
			}
		}
		return $found;
	}

	/**
	 * Which file the request is for: index, full, or empty.
	 *
	 * @return string
	 */
	public function requested() {
		$var = (string) get_query_var( self::QUERY_VAR );
		if ( in_array( $var, array( 'index', 'full' ), true ) ) {
			return $var;
		}
		$uri  = Perdita_Core::request_uri();
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$rel  = trim( $path, '/' );
		if ( '' !== $home && 0 === strpos( $rel, $home . '/' ) ) {
			$rel = substr( $rel, strlen( $home ) + 1 );
		}
		if ( 'llms.txt' === $rel ) {
			return 'index';
		}
		if ( 'llms-full.txt' === $rel ) {
			return 'full';
		}
		return '';
	}

	/**
	 * Cached body, building it when the transient is cold.
	 *
	 * @param bool $full Whether to inline post bodies.
	 * @return string
	 */
	public function content( $full = false ) {
		$key  = $full ? self::TRANSIENT_FULL : self::TRANSIENT;
		$body = get_transient( $key );
		if ( is_string( $body ) && '' !== $body ) {
			return $body;
		}
		$body = $full ? $this->build_full() : $this->build_index();
		set_transient( $key, $body, self::TTL );
		return $body;
	}

	/**
	 * Drop both caches. Hooked to save_post and deleted_post.
	 */
	public function invalidate() {
		delete_transient( self::TRANSIENT );
		delete_transient( self::TRANSIENT_FULL );
	}

	/**
	 * The index: site name, tagline, description, a section per public post
	 * type with up to INDEX_PER_TYPE recent items, and the sitemap.
	 *
	 * @return string
	 */
	public function build_index() {
		$lines   = array();
		$lines[] = '# ' . $this->plain( get_bloginfo( 'name' ) );
		$tagline = $this->plain( get_bloginfo( 'description' ) );
		if ( '' !== $tagline ) {
			$lines[] = '';
			$lines[] = '> ' . $tagline;
		}
		$about = $this->plain( (string) $this->store->get( 'home_description' ) );
		if ( '' !== $about ) {
			$lines[] = '';
			$lines[] = $about;
		}
		foreach ( $this->post_types() as $type ) {
			$posts = $this->recent( $type->name, self::INDEX_PER_TYPE );
			if ( ! $posts ) {
				continue;
			}
			$lines[] = '';
			$lines[] = '## ' . $this->plain( (string) $type->labels->name );
			$lines[] = '';
			foreach ( $posts as $post ) {
				$summary = Perdita_SEO_Variables::trim_chars( Perdita_SEO_Variables::plain( '' !== trim( (string) $post->post_excerpt ) ? $post->post_excerpt : $post->post_content ), self::SUMMARY_LENGTH );
				$line    = '- [' . $this->plain( get_the_title( $post ) ) . '](' . esc_url_raw( (string) get_permalink( $post ) ) . ')';
				if ( '' !== $summary ) {
					$line .= ': ' . $summary;
				}
				$lines[] = $line;
			}
		}
		$lines[] = '';
		$lines[] = '## Sitemaps';
		$lines[] = '';
		$lines[] = '- [Sitemap](' . esc_url_raw( $this->sitemap_url() ) . ')';
		$lines[] = '';

		/**
		 * Adjust the finished llms.txt body.
		 *
		 * @param string $body Body text.
		 */
		return (string) apply_filters( 'perdita_seo_llms_txt', implode( "\n", $lines ) );
	}

	/**
	 * The full variant: the index header, then up to FULL_POSTS posts with
	 * their plain-text body.
	 *
	 * @return string
	 */
	public function build_full() {
		$lines   = array();
		$lines[] = '# ' . $this->plain( get_bloginfo( 'name' ) );
		$tagline = $this->plain( get_bloginfo( 'description' ) );
		if ( '' !== $tagline ) {
			$lines[] = '';
			$lines[] = '> ' . $tagline;
		}
		foreach ( $this->recent( 'post', self::FULL_POSTS ) as $post ) {
			$lines[] = '';
			$lines[] = '## ' . $this->plain( get_the_title( $post ) );
			$lines[] = '';
			$lines[] = 'URL: ' . esc_url_raw( (string) get_permalink( $post ) );
			$lines[] = 'Published: ' . get_the_date( 'Y-m-d', $post );
			$lines[] = '';
			$lines[] = Perdita_SEO_Variables::plain( (string) $post->post_content );
		}
		$lines[] = '';

		/**
		 * Adjust the finished llms-full.txt body.
		 *
		 * @param string $body Body text.
		 */
		return (string) apply_filters( 'perdita_seo_llms_full_txt', implode( "\n", $lines ) );
	}

	/**
	 * Public post types that get a section, attachments excluded.
	 *
	 * @return WP_Post_Type[]
	 */
	private function post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		/**
		 * Post types listed in llms.txt.
		 *
		 * @param WP_Post_Type[] $types Post type objects keyed by slug.
		 */
		return (array) apply_filters( 'perdita_seo_llms_post_types', $types );
	}

	/**
	 * Recent published items of one type, newest first, without touching
	 * the post cache for the whole set of meta and terms.
	 *
	 * @param string $type  Post type.
	 * @param int    $limit Maximum.
	 * @return WP_Post[]
	 */
	private function recent( $type, $limit ) {
		$q = new WP_Query(
			array(
				'post_type'              => $type,
				'post_status'            => 'publish',
				'posts_per_page'         => (int) $limit,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'ignore_sticky_posts'    => true,
				'has_password'           => false,
			)
		);
		return $q->posts;
	}

	/**
	 * The sitemap index URL: core's unless the sitemap module or a plugin
	 * changed it through the filter.
	 *
	 * @return string
	 */
	private function sitemap_url() {
		$url = (string) get_sitemap_url( 'index' );
		if ( '' === $url && function_exists( 'wp_sitemaps_get_server' ) ) {
			// Core's sitemaps are off. Its index URL still follows the
			// permalink structure.
			$url = (string) wp_sitemaps_get_server()->index->get_index_url();
		}
		/**
		 * The sitemap URL named in llms.txt.
		 *
		 * @param string $url Sitemap URL.
		 */
		return (string) apply_filters( 'perdita_seo_sitemap_url', $url );
	}

	/**
	 * One-line plain text, safe inside a Markdown line.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function plain( $text ) {
		$text = Perdita_SEO_Variables::plain( (string) $text );
		return str_replace( array( '[', ']' ), array( '(', ')' ), $text );
	}
}
