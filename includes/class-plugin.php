<?php
/**
 * Plugin class.
 *
 * @package    PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

use WP_Error;

/**
 * Plugin class.
 *
 * @package    PRC\Platform\ElasticPress
 */
class Plugin {
	/**
	 * The loader that's responsible for maintaining and registering all hooks that power
	 * the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      Loader    $loader    Maintains and registers all hooks for the plugin.
	 */
	protected $loader;

	/**
	 * The unique identifier of this plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $plugin_name    The string used to uniquely identify this plugin.
	 */
	protected $plugin_name;

	/**
	 * The current version of the plugin.
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $version    The current version of the plugin.
	 */
	protected $version;

	/**
	 * Max characters allowed in a search term (security + performance).
	 *
	 * @var int
	 */
	const SEARCH_TERM_MAX_LENGTH = 100;

	/**
	 * Max posts per page for search RSS feeds (crawler hardening).
	 *
	 * @var int
	 */
	const SEARCH_FEED_POSTS_PER_PAGE = 20;

	/**
	 * Post titles hidden from search results, lowercase because post_title.sortable has a lowercase normalizer.
	 *
	 * @var string[]
	 */
	const EXCLUDED_SEARCH_TITLES = array( 'methodology', 'acknowledgements', 'acknowledgments' );

	/**
	 * HTTP timeout in seconds for front-end search requests to ElasticPress.
	 *
	 * WordPress applies its 5 second default to ElasticPress queries.
	 *
	 * @var int
	 */
	const SEARCH_REQUEST_TIMEOUT = 2;

	/**
	 * Define the core functionality of the platform as initialized by hooks.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		$this->version     = '1.0.0';
		$this->plugin_name = 'prc-elasticpress';

		$this->load_dependencies();
		$this->init_dependencies();
	}


	/**
	 * Load the required dependencies for this plugin.
	 *
	 * Create an instance of the loader which will be used to register the hooks
	 * with WordPress.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function load_dependencies() {
		// Load plugin loading class.
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-loader.php';

		// Initialize the loader.
		$this->loader = new Loader();

		require_once plugin_dir_path( __DIR__ ) . '/includes/providers/class-facet-term-index.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/providers/class-date-facets.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/providers/class-elasticpress-middleware.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/providers/class-weighted-query-grouping.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/providers/class-search-circuit-breaker.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/providers/class-listing-cache-primer.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-search-edge-cache.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-admin-dataview-search.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-rest-api.php';
		require_once plugin_dir_path( __DIR__ ) . '/includes/class-block-migrations.php';

		require_once PRC_ELASTICPRESS_DIR . '/build/context-provider/class-context-provider.php';
		require_once PRC_ELASTICPRESS_DIR . '/build/results-info/class-results-info.php';
		require_once PRC_ELASTICPRESS_DIR . '/build/search-relevancy/class-search-relevancy.php';
		require_once PRC_ELASTICPRESS_DIR . '/build/template/class-template.php';
	}

	/**
	 * Initialize the dependencies.
	 *
	 * @since    1.0.0
	 * @access   private
	 */
	private function init_dependencies() {
		$this->loader->add_filter( 'robots_txt', $this, 'manage_robots_txt', 10, 2 );
		$this->loader->add_filter( 'wp_robots', $this, 'manage_robots', 10, 1 );
		$this->loader->add_action( 'pre_get_posts', $this, 'sanitize_search_term', 1, 1 );
		// After take_over_pub_listing_queries (5) and integrate_search_queries (6) so ep_integrate=false sticks.
		$this->loader->add_action( 'pre_get_posts', $this, 'reject_nonsense_search_term', 7, 1 );
		$this->loader->add_action( 'pre_get_posts', $this, 'integrate_search_queries', 6, 1 );
		$this->loader->add_filter( 'posts_pre_query', $this, 'short_circuit_nonsense_search', 10, 2 );
		$this->loader->add_action( 'template_redirect', $this, 'not_found_nonsense_search', 0 );
		$this->loader->add_filter( 'rest_post_query', $this, 'integrate_rest_post_search', 5, 2 );
		$this->loader->add_filter( 'ep_set_sort', $this, 'ep_sort_by_date', 10, 2 );
		$this->loader->add_filter( 'ep_highlight_should_add_clause', $this, 'ep_enable_highlighting', 10, 4 );
		$this->loader->add_filter( 'ep_post_formatted_args', $this, 'exclude_titles_from_search', 20, 3 );
		$this->loader->add_filter( 'ep_query_request_args', $this, 'set_search_request_timeout', 10, 7 );
		// After ElasticPress's get_es_posts (10) reports elasticsearch_success.
		$this->loader->add_filter( 'posts_pre_query', $this, 'skip_mysql_fallback_for_search', 11, 2 );
		$this->loader->add_filter( 'pre_handle_404', $this, 'keep_unavailable_search_out_of_404', 10, 2 );

		new Search_Edge_Cache( $this->get_loader() );
		new Admin_Dataview_Search( $this->get_loader() );
		new Rest_API( $this->get_loader() );
		new ElasticPress_Middleware( $this->get_loader() );
		new Search_Circuit_Breaker( $this->get_loader() );
		new Listing_Cache_Primer( $this->get_loader() );
		new Weighted_Query_Grouping( $this->get_loader() );
		new Facet_Term_Index( $this->get_loader() );
		new Block_Migrations( $this->get_loader() );

		\wp_register_block_metadata_collection(
			PRC_ELASTICPRESS_DIR . '/build',
			PRC_ELASTICPRESS_DIR . '/build/blocks-manifest.php'
		);

		new Context_Provider( $this->get_loader() );
		new Results_Info( $this->get_loader() );
		new Search_Relevancy( $this->get_loader() );
		new Template( $this->get_loader() );

		// Disable WordPress date archives - faceted search handles date filtering instead.
		$this->loader->add_action( 'template_redirect', $this, 'disable_date_archives' );
	}

	/**
	 * Disable WordPress date archives (month, day only).
	 *
	 * PRC uses faceted search for date-based filtering instead of WordPress's
	 * built-in date archives. This prevents thin content pages and ensures
	 * all date-based navigation goes through the faceted search system.
	 *
	 * Note: Year archives are excluded here because they are redirected to
	 * /publications/?ep_date_years=YYYY by publication-listing archive redirects.
	 *
	 * @hook template_redirect
	 * @return void
	 */
	public function disable_date_archives() {
		// Only 404 month and day archives; year archives are redirected elsewhere.
		if ( is_month() || is_day() ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	/**
	 * Hide /search pages and facet filter URLs from all crawlers in robots.txt.
	 *
	 * The rules go in the `User-agent: *` group. A crawler with its own
	 * group ignores the `*` group, so do not add a per-crawler group here.
	 *
	 * @hook robots_txt
	 *
	 * @param string $output The output.
	 * @param bool   $public Whether the site is public.
	 * @return string
	 */
	public function manage_robots_txt( $output, $public ) {
		$rules = array(
			'Disallow: /search/',
			'Disallow: /search',
			'Disallow: /?s=',
			'Disallow: /*?*ep_filter_',
			'Disallow: /*?*ep_date_',
		);
		$lines = preg_split( '/\R/', (string) $output );
		foreach ( $lines as $i => $line ) {
			if ( preg_match( '/^\s*User-agent:\s*\*\s*$/i', $line ) ) {
				array_splice( $lines, $i + 1, 0, $rules );
				return implode( "\n", $lines );
			}
		}
		return "User-agent: *\n" . implode( "\n", $rules ) . "\n" . $output;
	}

	/**
	 * Manage the robots meta for search.
	 *
	 * @hook wp_robots
	 * @param array $robots_directives The robots directives.
	 * @return array
	 */
	public function manage_robots( $robots_directives ) {
		if ( is_search() ) {
			unset( $robots_directives['follow'] );
			$robots_directives['noindex']  = true;
			$robots_directives['nofollow'] = true;
		}
		return $robots_directives;
	}

	/**
	 * Sanitizes search term early if present and limit to 100 characters both as a security and performance measure.
	 *
	 * Covers frontend main queries (including search feeds) and REST search queries.
	 *
	 * @hook pre_get_posts
	 *
	 * @param \WP_Query $query The query.
	 */
	public function sanitize_search_term( $query ) {
		$is_frontend_search = ! is_admin() && $query->is_main_query() && $query->is_search();
		$is_rest_search     = defined( 'REST_REQUEST' ) && REST_REQUEST && $query->is_search();
		$is_dataview_search = (bool) $query->get( 'prc_wp_admin_dataview' ) && $query->is_search();

		if ( ! $is_frontend_search && ! $is_rest_search && ! $is_dataview_search ) {
			return;
		}

		$raw = $query->get( 's' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			$raw = isset( $query->query['s'] ) && is_string( $query->query['s'] ) ? $query->query['s'] : '';
		}

		// sanitize_text_field() collapses runs of whitespace, which hides the doubled separators in
		// /search/is++mary++trump/. Judge the term as WordPress parsed it, before it is sanitized.
		if ( $is_frontend_search && '' !== $raw ) {
			$query->set( 'prc_raw_term_nonsense', is_nonsense_search_term( $raw ) );
		}

		$query->set( 's', $this->sanitize_search_string( $raw ) );
	}

	/**
	 * Flag nonsense frontend search terms so we skip EP + MySQL work.
	 *
	 * Mirrors the facet-search-guard edge worker (non-Latin search URIs and nonsense terms), which
	 * redirects these requests before WordPress, and vip-config/server-redirects.php 404s them before WordPress boots.
	 * This is the backstop if one still reaches WordPress.
	 * Runs after pub-listing / feed EP force-enable hooks so ep_integrate stays false.
	 *
	 * @hook pre_get_posts
	 *
	 * @param \WP_Query $query The query.
	 */
	public function reject_nonsense_search_term( $query ) {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
			return;
		}

		$raw = $query->get( 's' );
		if ( ! is_string( $raw ) ) {
			$raw = '';
		}

		if ( ! $query->get( 'prc_raw_term_nonsense', false ) && ! is_nonsense_search_term( $raw ) && ! search_uri_has_non_latin( $this->get_request_uri() ) ) {
			return;
		}

		$query->set( 'prc_nonsense_search', true );
		$query->set( 'ep_integrate', false );
	}

	/**
	 * The raw request URI, still percent-encoded.
	 *
	 * Not run through sanitize_text_field(): that strips %XX octets, which hides the characters that
	 * search_uri_has_non_latin() looks for. The value is only compared, never output or stored.
	 *
	 * @return string
	 */
	private function get_request_uri(): string {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		return wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Short-circuit nonsense search queries before MySQL / ES runs.
	 *
	 * @hook posts_pre_query
	 *
	 * @param array|null $posts Posts (null to continue).
	 * @param \WP_Query  $query Query.
	 * @return array|null
	 */
	public function short_circuit_nonsense_search( $posts, $query ) {
		if ( ! $query->get( 'prc_nonsense_search' ) ) {
			return $posts;
		}
		$query->found_posts   = 0;
		$query->max_num_pages = 0;
		return array();
	}

	/**
	 * Return HTTP 404 for nonsense search requests that reached WordPress.
	 *
	 * @hook template_redirect
	 */
	public function not_found_nonsense_search() {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query ) {
			return;
		}
		if ( ! $wp_query->get( 'prc_nonsense_search' ) ) {
			return;
		}
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Truncate and sanitize a search string.
	 *
	 * @param string $term Raw search term.
	 * @return string
	 */
	private function sanitize_search_string( string $term ): string {
		return substr( sanitize_text_field( $term ), 0, self::SEARCH_TERM_MAX_LENGTH );
	}

	/**
	 * Route REST and search-feed queries through ElasticPress.
	 *
	 * Frontend HTML /search* already gets ep_integrate via facets middleware.
	 * REST CPT controllers and search RSS feeds do not, so they fall through to
	 * expensive MySQL LIKE scans — force EP here.
	 *
	 * @hook pre_get_posts
	 *
	 * @param \WP_Query $query The query.
	 */
	public function integrate_search_queries( $query ) {
		if ( ! $query->is_search() ) {
			return;
		}

		$s = $query->get( 's' );
		if ( ! is_string( $s ) || '' === $s ) {
			return;
		}

		// Honor explicit opt-out (DataViews trash / watcher LIKE searches).
		if ( false === $query->get( 'ep_integrate' ) ) {
			return;
		}

		$is_rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		$is_feed = $query->is_feed();

		if ( ! $is_rest && ! $is_feed ) {
			return;
		}

		$query->set( 'ep_integrate', true );

		if ( $is_feed ) {
			$per_page = (int) $query->get( 'posts_per_page' );
			if ( $per_page <= 0 || $per_page > self::SEARCH_FEED_POSTS_PER_PAGE ) {
				$query->set( 'posts_per_page', self::SEARCH_FEED_POSTS_PER_PAGE );
			}
		}
	}

	/**
	 * Force ElasticPress on REST /wp/v2/posts?search=… and harden the term.
	 *
	 * Does not hook rest_chart_query — chart DataViews search keeps `s` and indexes design_slug.
	 *
	 * @hook rest_post_query
	 *
	 * @param array            $args    WP_Query arguments.
	 * @param \WP_REST_Request $request REST request.
	 * @return array
	 */
	public function integrate_rest_post_search( $args, $request ) {
		$search = $request->get_param( 'search' );
		if ( ! is_string( $search ) || '' === $search ) {
			return $args;
		}

		$sanitized = $this->sanitize_search_string( $search );
		if ( '' === $sanitized ) {
			$args['s'] = '';
			return $args;
		}

		$args['s']            = $sanitized;
		$args['ep_integrate'] = true;

		return $args;
	}

	/**
	 * Whether a query is the main query of a front-end search page or feed.
	 *
	 * @param mixed $query Query.
	 * @return bool
	 */
	public static function is_frontend_search( $query ) {
		return $query instanceof \WP_Query
			&& ! is_admin()
			&& ! wp_is_serving_rest_request()
			&& $query->is_main_query()
			&& $query->is_search();
	}

	/**
	 * Cap the HTTP timeout of front-end search requests to ElasticPress.
	 *
	 * @hook ep_query_request_args
	 *
	 * @param array      $request_args Request args.
	 * @param string     $path         Request path.
	 * @param string     $index        Index name.
	 * @param string     $type         Index type.
	 * @param array      $query        ES query.
	 * @param array      $query_args   WP_Query args.
	 * @param mixed|null $query_object WP_Query.
	 * @return array
	 */
	public function set_search_request_timeout( $request_args, $path, $index, $type, $query, $query_args, $query_object = null ) {
		unset( $path, $index, $type, $query, $query_args );

		if ( self::is_frontend_search( $query_object ) ) {
			$request_args['timeout'] = min( self::SEARCH_REQUEST_TIMEOUT, $request_args['timeout'] ?? self::SEARCH_REQUEST_TIMEOUT );
		}

		return $request_args;
	}

	/**
	 * Return no posts when ElasticPress fails on a front-end search.
	 *
	 * ElasticPress hands a failed query to MySQL, a SQL_CALC_FOUND_ROWS ... LIKE
	 * scan of the posts table that takes seconds. An empty page with a
	 * "temporarily unavailable" message costs less. The no-cache headers here keep
	 * logged-in users and any request that skips Search_Edge_Cache uncached;
	 * Search_Edge_Cache lets the edge keep the page for a minute for anonymous visitors.
	 *
	 * @hook posts_pre_query
	 *
	 * @param array|null $posts Posts (null to continue).
	 * @param \WP_Query  $query Query.
	 * @return array|null
	 */
	public function skip_mysql_fallback_for_search( $posts, $query ) {
		if ( null !== $posts || ! self::is_frontend_search( $query ) || false !== ( $query->elasticsearch_success ?? null ) ) {
			return $posts;
		}

		$query->set( 'prc_ep_search_unavailable', true );
		$query->found_posts   = 0;
		$query->max_num_pages = 0;
		nocache_headers();

		return array();
	}

	/**
	 * Show the "temporarily unavailable" page on deep search pages instead of a 404.
	 *
	 * WordPress 404s a paged request with no posts.
	 *
	 * @hook pre_handle_404
	 *
	 * @param bool      $preempt  Whether to short-circuit the 404 handling.
	 * @param \WP_Query $wp_query Query.
	 * @return bool
	 */
	public function keep_unavailable_search_out_of_404( $preempt, $wp_query ) {
		return $wp_query instanceof \WP_Query && $wp_query->get( 'prc_ep_search_unavailable' ) ? true : $preempt;
	}

	/**
	 * Hide report child pages such as "Methodology" from frontend search results.
	 *
	 * Main query only: the search page and its feed. Editor link search and admin searches still find them.
	 *
	 * @hook ep_post_formatted_args
	 *
	 * @param array     $formatted_args Formatted ES args.
	 * @param array     $args           WP_Query args.
	 * @param \WP_Query $wp_query       Query object.
	 * @return array
	 */
	public function exclude_titles_from_search( $formatted_args, $args, $wp_query ) {
		unset( $args );

		if ( is_admin() || ! $wp_query instanceof \WP_Query || ! $wp_query->is_main_query() || ! $wp_query->is_search() ) {
			return $formatted_args;
		}

		$formatted_args['post_filter']['bool']['must_not'][] = array(
			'terms' => array(
				'post_title.sortable' => self::EXCLUDED_SEARCH_TITLES,
			),
		);

		return $formatted_args;
	}

	/**
	 * Enable ElasticPress highlighting
	 *
	 * @hook ep_highlight_should_add_clause
	 * 
	 * @param mixed $add_highlight_clause The add highlight clause.
	 * @param mixed $formatted_args The formatted args.
	 * @param mixed $args The args.
	 * @return true
	 */
	public function ep_enable_highlighting( $add_highlight_clause, $formatted_args, $args ) {
		return true;
	}

	/**
	 * Force ElasticPress results to sort by date
	 *
	 * @hook ep_set_sort
	 * 
	 * @param mixed $sort The sort.
	 * @param mixed $order The order.
	 * @return mixed
	 */
	public function ep_sort_by_date( $sort, $order ) {
		// Only enable this when __search_sort_by is set to 'date', otherwise default to relevancy.
		if ( isset( $_GET['_ep_sort_by'] ) && 'date' === $_GET['_ep_sort_by'] ) {
			$sort = array(
				array(
					'post_date' => array(
						'order' => $order,
					),
				),
			);
		}
		return $sort;
	}

	/**
	 * Run the loader to execute all of the hooks with WordPress.
	 *
	 * @since    1.0.0
	 */
	public function run() {
		$this->loader->run();
	}

	/**
	 * The name of the plugin used to uniquely identify it within the context of
	 * WordPress and to define internationalization functionality.
	 *
	 * @since     1.0.0
	 * @return    string    The name of the plugin.
	 */
	public function get_plugin_name() {
		return $this->plugin_name;
	}

	/**
	 * The reference to the class that orchestrates the hooks with the plugin.
	 *
	 * @since     1.0.0
	 * @return    PRC\Platform\ElasticPress\Loader
	 */
	public function get_loader() {
		return $this->loader;
	}

	/**
	 * Retrieve the version number of the plugin.
	 *
	 * @since     1.0.0
	 * @return    string    The version number of the plugin.
	 */
	public function get_version() {
		return $this->version;
	}
}
