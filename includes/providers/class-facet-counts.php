<?php
/**
 * Facet counts loaded after the page renders.
 *
 * @package PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

use function PRC\Primitives\Feature_Flags\is_feature_enabled;
use function PRC\Primitives\Feature_Flags\register_feature_flag;

/**
 * Behind the `elasticpress/deferred-facet-counts` flag, the page runs only the
 * results query and the browser fetches facet counts from the REST endpoint.
 *
 * The page signs a context, `{ query, request }`: its WP_Query::$query and
 * $wp->request without pagination. The endpoint runs that query again as the
 * main query, so the same hooks build the same aggregations and the same
 * facets cache key. Clients cannot send their own query vars.
 */
class Facet_Counts {
	/**
	 * Feature flag slug.
	 */
	const FLAG = 'elasticpress/deferred-facet-counts';

	/**
	 * REST route under prc-api/v3.
	 */
	const ROUTE = '/facets/counts';

	/**
	 * Lock TTL in seconds. Bounds how long a crashed request blocks others.
	 */
	const LOCK_TTL = 15;

	/**
	 * Lock waits: tries and microseconds between tries.
	 */
	const LOCK_WAIT_TRIES = 5;
	const LOCK_WAIT_USEC  = 200000;

	/**
	 * Elasticsearch search timeout for the counts request.
	 *
	 * VIP aborts web search requests after 2 seconds and counts slower ones
	 * toward its site-wide search circuit breaker. Stopping ES first returns
	 * a timed-out response in time, which is not cached.
	 */
	const ES_TIMEOUT = '1500ms';

	/**
	 * Constructor.
	 *
	 * @param Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		$loader->add_action( 'init', $this, 'register_flag', 5 );
	}

	/**
	 * Register the feature flag.
	 *
	 * @hook init priority 5
	 */
	public function register_flag() {
		if ( ! function_exists( '\PRC\Primitives\Feature_Flags\register_feature_flag' ) ) {
			return;
		}
		register_feature_flag(
			self::FLAG,
			array(
				'label'       => __( 'Facets: load counts after the page renders', 'prc-elasticpress' ),
				'description' => __( 'Listing and search pages skip facet aggregations. The browser then loads the facet counts from a cached REST endpoint.', 'prc-elasticpress' ),
			)
		);
	}

	/**
	 * Whether this page render leaves facet counts to the endpoint.
	 *
	 * @return bool
	 */
	public static function defers_page_counts() {
		if ( wp_is_serving_rest_request() ) {
			return false;
		}
		return function_exists( '\PRC\Primitives\Feature_Flags\is_feature_enabled' ) && is_feature_enabled( self::FLAG );
	}

	/**
	 * Context for a page: its query and request path without pagination.
	 *
	 * @param array  $query   WP_Query::$query.
	 * @param string $request $wp->request.
	 * @return array{query: array, request: string}
	 */
	public static function page_context( array $query, $request ) {
		unset( $query['paged'], $query['page'] );
		ksort( $query );
		return array(
			'query'   => $query,
			'request' => (string) preg_replace( '/\/?page\/[0-9]+\/?$/', '', (string) $request ),
		);
	}

	/**
	 * Signature for an encoded context.
	 *
	 * @param string $encoded JSON-encoded context.
	 * @return string
	 */
	public static function sign( $encoded ) {
		return wp_hash( $encoded, 'nonce' );
	}

	/**
	 * Endpoint URL for a page context. The browser appends the page's own query string.
	 *
	 * @param array $context page_context() result.
	 * @return string
	 */
	public static function url( array $context ) {
		$encoded = wp_json_encode( $context );
		return add_query_arg(
			array(
				'query_context' => rawurlencode( $encoded ),
				'signature'     => self::sign( $encoded ),
			),
			rest_url( 'prc-api/v3' . self::ROUTE )
		);
	}

	/**
	 * Decode a signed context.
	 *
	 * @param mixed $encoded   JSON-encoded context.
	 * @param mixed $signature Signature.
	 * @return array{query: array, request: string}|null Null when the signature or shape is wrong.
	 */
	public static function verify( $encoded, $signature ) {
		if ( ! is_string( $encoded ) || ! is_string( $signature ) || ! hash_equals( self::sign( $encoded ), $signature ) ) {
			return null;
		}
		$context = json_decode( $encoded, true );
		if ( ! is_array( $context ) || ! isset( $context['query'], $context['request'] ) || ! is_array( $context['query'] ) || ! is_string( $context['request'] ) ) {
			return null;
		}
		return $context;
	}

	/**
	 * Facets for a verified context: cached, or built by one request at a time.
	 *
	 * @param array $context Verified context.
	 * @return array{facets: array, isDisabled: bool}|null Null while another request builds them.
	 */
	public static function get( array $context ) {
		global $wp;
		$saved_request = $wp->request;
		$wp->request   = $context['request'];
		try {
			$facets_api = new ElasticPress_Facets_API( $context['query'] );
			$key        = $facets_api->cache_key;
			$group      = $facets_api->cache_group;

			$facets = wp_cache_get( $key, $group );
			if ( false === $facets && ! wp_cache_add( $key . ':lock', 1, $group, self::LOCK_TTL ) ) {
				for ( $try = 0; false === $facets && $try < self::LOCK_WAIT_TRIES; $try++ ) {
					usleep( self::LOCK_WAIT_USEC );
					$facets = wp_cache_get( $key, $group, true );
				}
				if ( false === $facets ) {
					return null;
				}
			}

			if ( false === $facets ) {
				$facets = self::build( $facets_api, $context['query'] );
				wp_cache_delete( $key . ':lock', $group );
			}

			return array(
				'facets'     => $facets,
				'isDisabled' => $facets_api->is_degraded,
			);
		} finally {
			$wp->request = $saved_request;
		}
	}

	/**
	 * Run the page's query as the main query with an aggregations-only body.
	 *
	 * @param ElasticPress_Facets_API $facets_api Facets API for the context.
	 * @param array                   $query_args WP_Query::$query.
	 * @return array
	 */
	private static function build( ElasticPress_Facets_API $facets_api, array $query_args ) {
		global $wp_query, $wp_the_query;

		$timed_out   = false;
		$counts_only = static function ( $formatted_args ) {
			$formatted_args['size']             = 0;
			$formatted_args['track_total_hits'] = false;
			$formatted_args['timeout']          = self::ES_TIMEOUT;
			return $formatted_args;
		};
		$on_response = static function ( $response ) use ( &$timed_out ) {
			$timed_out = $timed_out || ! empty( $response['timed_out'] );
			return $response;
		};
		// After ElasticPress's get_es_posts (10): a failed ES request must not fall back to MySQL.
		$skip_mysql = static function ( $posts, $wp_query_object ) {
			return null === $posts && false === ( $wp_query_object->elasticsearch_success ?? null ) ? array() : $posts;
		};

		// is_main_query(), the facet hooks, and get_facets() read these globals.
		$saved = array( $wp_query, $wp_the_query );
		$query = new \WP_Query();

		list( $wp_query, $wp_the_query ) = array( $query, $query ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		add_filter( 'ep_post_formatted_args', $counts_only, 99 );
		add_filter( 'ep_valid_response', $on_response, 1 );
		add_filter( 'posts_pre_query', $skip_mysql, 11, 2 );
		try {
			$query->query( $query_args );

			// Partial counts are wrong counts: report ES as failed so nothing is cached.
			if ( $timed_out ) {
				$query->elasticsearch_success = false;
			}
			return $facets_api->get_facets();
		} finally {
			remove_filter( 'ep_post_formatted_args', $counts_only, 99 );
			remove_filter( 'ep_valid_response', $on_response, 1 );
			remove_filter( 'posts_pre_query', $skip_mysql, 11 );
			list( $wp_query, $wp_the_query ) = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}
}
