<?php
/**
 * Edge cache headers for front-end search pages.
 *
 * @package    PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

/**
 * Lets the VIP page cache keep successful search pages for hours.
 *
 * WordPress sends no Cache-Control header on a search page for a visitor who is not logged in.
 * The VIP edge then applies its short default TTL to a page that costs one Elasticsearch query,
 * and a crawler that walks a long tail of terms and page numbers misses every time.
 * The newsroom publishes two or three items a day, so one result page stays right for hours.
 *
 * There is no purge on publish. VIP purges by URL, and a search URL is a term, a page number,
 * and any mix of filters. Nothing lists them. A site-wide purge on every publish would empty the
 * cache for every page type. The TTL alone bounds how late a new item appears in search.
 *
 * Search pages that failed (`prc_ep_search_unavailable`) never get the long TTL.
 */
class Search_Edge_Cache {
	/**
	 * Seconds the VIP page cache keeps a successful search page.
	 *
	 * Half a day: a new item shows in search the same working day, and the nightly 9pm ET deploy
	 * cannot leave a page from an old build in the cache for longer than the next morning.
	 *
	 * @var int
	 */
	const EDGE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Seconds a browser keeps a successful search page. A purge cannot reach browsers, so this stays short.
	 *
	 * @var int
	 */
	const BROWSER_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Seconds the VIP page cache keeps a page that shows "Search is temporarily unavailable".
	 *
	 * Long enough that a crawler cannot send the same URL to a struggling Elasticsearch on every
	 * hit, short enough that readers see results soon after Elasticsearch recovers.
	 *
	 * @var int
	 */
	const DEGRADED_EDGE_TTL = MINUTE_IN_SECONDS;

	/**
	 * The page is a complete, successful result page.
	 *
	 * @var string
	 */
	const OUTCOME_SUCCESS = 'success';

	/**
	 * Elasticsearch failed and the page shows the unavailable message.
	 *
	 * @var string
	 */
	const OUTCOME_DEGRADED = 'degraded';

	/**
	 * Anything else: no search, a 404, a feed, or a query Elasticsearch did not answer.
	 *
	 * @var string
	 */
	const OUTCOME_OTHER = 'other';

	/**
	 * Register the hooks.
	 *
	 * @param Loader|null $loader The loader object.
	 */
	public function __construct( $loader ) {
		if ( null === $loader ) {
			return;
		}
		// After every other template_redirect handler has had its chance to redirect or 404.
		$loader->add_action( 'template_redirect', $this, 'send_cache_headers', 99 );
	}

	/**
	 * Seconds the VIP page cache keeps a successful search page.
	 *
	 * @return int
	 */
	public static function edge_ttl(): int {
		return max( 0, (int) apply_filters( 'prc_elasticpress_search_edge_ttl', self::EDGE_TTL ) );
	}

	/**
	 * The Cache-Control value for a search response.
	 *
	 * Only an anonymous visitor on a plain GET or HEAD gets a value. Logged-in users keep the
	 * no-cache headers WordPress sends, and a response that already says no-cache, no-store or
	 * private keeps them too.
	 *
	 * @param bool     $is_public    True when every visitor gets the same response: not logged in, not a preview, GET or HEAD.
	 * @param string   $outcome      One of the OUTCOME_ constants.
	 * @param string[] $sent_headers Headers already queued, from headers_list().
	 * @return string|null The value, or null to keep the headers WordPress and other plugins set.
	 */
	public static function cache_control( bool $is_public, string $outcome, array $sent_headers ): ?string {
		if ( ! $is_public ) {
			return null;
		}

		switch ( $outcome ) {
			case self::OUTCOME_DEGRADED:
				// Replaces the no-cache headers Plugin::skip_mysql_fallback_for_search sends.
				return sprintf( 'max-age=0, s-maxage=%d', self::DEGRADED_EDGE_TTL );
			case self::OUTCOME_SUCCESS:
				foreach ( $sent_headers as $header ) {
					if ( 0 === stripos( $header, 'cache-control:' ) && preg_match( '/no-cache|no-store|private/i', $header ) ) {
						return null;
					}
				}
				$edge_ttl = self::edge_ttl();
				if ( 0 === $edge_ttl ) {
					return null;
				}
				return sprintf( 'max-age=%d, s-maxage=%d', self::BROWSER_TTL, $edge_ttl );
			default:
				return null;
		}
	}

	/**
	 * How the main search query ended.
	 *
	 * @param \WP_Query $query The main query.
	 * @return string One of the OUTCOME_ constants.
	 */
	public static function outcome( $query ): string {
		if ( ! $query instanceof \WP_Query || ! $query->is_search() || $query->is_feed() ) {
			return self::OUTCOME_OTHER;
		}
		if ( $query->get( 'prc_nonsense_search' ) || $query->is_404() ) {
			return self::OUTCOME_OTHER;
		}
		if ( $query->get( 'prc_ep_search_unavailable' ) ) {
			return self::OUTCOME_DEGRADED;
		}
		// Only a query ElasticPress answered. MySQL results and unintegrated queries keep the default.
		return true === ( $query->elasticsearch_success ?? null ) ? self::OUTCOME_SUCCESS : self::OUTCOME_OTHER;
	}

	/**
	 * Whether every visitor gets the same response to this request.
	 *
	 * @return bool
	 */
	private static function is_public_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared to a fixed list.

		return in_array( $method, array( 'GET', 'HEAD' ), true )
			&& ! is_user_logged_in()
			&& ! is_preview()
			&& ! is_admin()
			&& ! wp_is_serving_rest_request();
	}

	/**
	 * Send the cache headers for a front-end search page.
	 *
	 * @hook template_redirect
	 */
	public function send_cache_headers() {
		global $wp_query;

		if ( headers_sent() ) {
			return;
		}

		$outcome = self::outcome( $wp_query );
		$value   = self::cache_control( self::is_public_request(), $outcome, headers_list() );
		if ( null === $value ) {
			return;
		}

		// nocache_headers() set these, and Expires in the past would defeat s-maxage.
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		header( 'Cache-Control: ' . $value );
	}
}
