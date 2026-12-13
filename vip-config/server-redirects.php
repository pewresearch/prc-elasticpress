<?php
/**
 * Server redirects owned by @prc/elasticpress.
 *
 * Pure PHP only — loaded from vip-config before WordPress boots.
 * No WordPress APIs, Composer autoload, or plugin bootstrap.
 *
 * Handles:
 * - Search spam (nonsense /search/{term}/ terms, non-Latin /search URIs) → 404 before WordPress loads
 * - Search result pages past PRC_ELASTICPRESS_MAX_SEARCH_PAGE → cacheable 404
 * - Legacy ?s= search → /search/{term}
 * - Legacy FacetWP underscore query params → ep_filter_* (taxonomies) and ep_date_* (years, time since)
 *
 * @package PRC\Platform\ElasticPress
 */

// Keep in sync with PRC\Platform\ElasticPress\ElasticPress_Middleware::MAX_SEARCH_PAGE.
if ( ! defined( 'PRC_ELASTICPRESS_MAX_SEARCH_PAGE' ) ) {
	define( 'PRC_ELASTICPRESS_MAX_SEARCH_PAGE', 20 );
}

if ( ! function_exists( 'prc_elasticpress_search_page_past_cap' ) ) {
	/**
	 * Whether a request is a search results page past PRC_ELASTICPRESS_MAX_SEARCH_PAGE.
	 *
	 * Matches /search/{term}/page/N/ and the legacy /page/N/?s={term}, under any site prefix.
	 *
	 * @param string              $request_path Request path without query string.
	 * @param array<string,mixed> $query_args   Parsed query args ($_GET).
	 * @return bool
	 */
	function prc_elasticpress_search_page_past_cap( $request_path, $query_args ) {
		$matches = array();
		if ( preg_match( '#/search/[^/]+/page/(\d+)/?$#', (string) $request_path, $matches ) ) {
			return (int) $matches[1] > PRC_ELASTICPRESS_MAX_SEARCH_PAGE;
		}
		if ( empty( $query_args['s'] ) || ! preg_match( '#/page/(\d+)/?$#', (string) $request_path, $matches ) ) {
			return false;
		}
		return (int) $matches[1] > PRC_ELASTICPRESS_MAX_SEARCH_PAGE;
	}
}

if ( ! function_exists( 'prc_elasticpress_not_found_deep_search_pages' ) ) {
	/**
	 * Send a cacheable 404 for search pages past the cap, before WordPress, ES, or MySQL run.
	 *
	 * The pager never links past the cap, so only crawlers request these pages.
	 *
	 * @param string $request_path Request path without query string.
	 * @return void
	 */
	function prc_elasticpress_not_found_deep_search_pages( $request_path ) {
		if ( ! prc_elasticpress_search_page_past_cap( $request_path, $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		http_response_code( 404 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: public, max-age=3600' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo 'Not Found';
		exit;
	}
}

if ( ! function_exists( 'prc_elasticpress_server_redirects' ) ) {
	/**
	 * Run ElasticPress-owned pre-WordPress redirects.
	 *
	 * @param string $http_host    Request host.
	 * @param string $request_uri  Full request URI (path + query).
	 * @param string $full_url     Absolute URL built from host + URI.
	 * @param string $request_path Request path without query string.
	 * @return void
	 */
	function prc_elasticpress_server_redirects( $http_host, $request_uri, $full_url, $request_path ) {
		prc_elasticpress_block_search_spam( $http_host, $request_uri, $full_url, $request_path );
		// Before the ?s= redirect, which would send /page/N/?s= requests to page 1.
		prc_elasticpress_not_found_deep_search_pages( $request_path );
		prc_elasticpress_redirect_legacy_search( $http_host, $request_uri, $full_url, $request_path );
		prc_elasticpress_redirect_legacy_facet_params( $http_host, $request_uri, $full_url, $request_path );
	}
}

if ( ! function_exists( 'prc_elasticpress_is_search_spam_request' ) ) {
	/**
	 * Whether a request URI is search spam: a nonsense /search/{term}/ term or a non-Latin /search URI.
	 *
	 * The term is form-decoded from the raw URI, so `+` is a space and doubled separators such as
	 * /search/is++mary++trump/ stay visible. The rules live in includes/utils.php and are shared with the
	 * plugin hook; the facet-search-guard edge worker mirrors them in assembly/spam.ts.
	 *
	 * @param string $request_uri Raw request URI (path + query).
	 * @return bool
	 */
	function prc_elasticpress_is_search_spam_request( $request_uri ) {
		$request_uri = (string) $request_uri;
		if ( false === strpos( $request_uri, '/search' ) ) {
			return false;
		}

		$utils = dirname( __DIR__ ) . '/includes/utils.php';
		if ( ! is_readable( $utils ) ) {
			return false;
		}
		require_once $utils;

		$matches = array();
		if ( preg_match( '#/search/([^/?]+)#', $request_uri, $matches ) && \PRC\Platform\ElasticPress\is_nonsense_search_term( urldecode( $matches[1] ) ) ) {
			return true;
		}

		return \PRC\Platform\ElasticPress\search_uri_has_non_latin( $request_uri );
	}
}

if ( ! function_exists( 'prc_elasticpress_block_search_spam' ) ) {
	/**
	 * Answer search spam with a bare 404 before WordPress, ElasticPress, or MySQL run.
	 *
	 * Runs for every request method. The edge worker only judges GET and HEAD, and it fails open.
	 * Plugin::reject_nonsense_search_term() stays as the backstop for anything that gets past this.
	 *
	 * @param string $http_host    Request host.
	 * @param string $request_uri  Full request URI (path + query).
	 * @param string $full_url     Absolute URL built from host + URI.
	 * @param string $request_path Request path without query string.
	 * @return void
	 */
	function prc_elasticpress_block_search_spam( $http_host, $request_uri, $full_url, $request_path ) {
		unset( $http_host, $full_url, $request_path );

		if ( ! prc_elasticpress_is_search_spam_request( $request_uri ) ) {
			return;
		}

		http_response_code( 404 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: public, max-age=300' );
		header( 'X-Robots-Tag: noindex' );
		header( 'X-PRC-Search-Spam: origin' );
		echo 'Not Found';
		exit;
	}
}

if ( ! function_exists( 'prc_elasticpress_redirect_legacy_search' ) ) {
	/**
	 * Canonicalize legacy ?s= search queries to /search/{term} permalinks.
	 *
	 * Preserves ElasticPress facet query args (ep_filter_*, ep_date_*).
	 *
	 * @param string $http_host    Request host.
	 * @param string $request_uri  Full request URI (path + query).
	 * @param string $full_url     Absolute URL built from host + URI.
	 * @param string $request_path Request path without query string.
	 * @return void
	 */
	function prc_elasticpress_redirect_legacy_search( $http_host, $request_uri, $full_url, $request_path ) {
		unset( $http_host, $request_uri );

		$target = prc_elasticpress_legacy_search_target( $full_url, $request_path, $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( null === $target ) {
			return;
		}

		header( 'Location: ' . $target, true, 301 );
		exit;
	}
}

if ( ! function_exists( 'prc_elasticpress_legacy_search_target' ) ) {
	/**
	 * Build the /search/{term} permalink for a legacy ?s= request.
	 *
	 * Canonicalizes to the search root of the primary site, not nested under the current path.
	 * Off production the primary site lives under /pewresearch-org (staging, preprod, local),
	 * so that prefix is kept. Preserves ep_filter_* / ep_date_* query params.
	 *
	 * @param string              $full_url     Absolute URL built from host + URI.
	 * @param string              $request_path Request path without query string.
	 * @param array<string,mixed> $query_args   Parsed query args ($_GET).
	 * @return string|null Redirect target, or null when the request is not a legacy search.
	 */
	function prc_elasticpress_legacy_search_target( $full_url, $request_path, $query_args ) {
		// Skip wp-admin requests only (path check; avoid matching search terms/query args).
		if ( strpos( $full_url, '?s=' ) === false || strpos( $request_path, '/wp-admin' ) !== false ) {
			return null;
		}

		$matches = array();
		if ( ! preg_match( '/\?s=([^&]+)/', $full_url, $matches ) ) {
			return null;
		}

		$site_prefix = preg_match( '#^/pewresearch-org(?:/|$)#', $request_path ) ? '/pewresearch-org' : '';
		$target      = $site_prefix . '/search/' . $matches[1];
		$ep_params   = array();
		foreach ( $query_args as $param_key => $param_value ) {
			$is_facet_param = 0 === strpos( (string) $param_key, 'ep_filter_' ) || 0 === strpos( (string) $param_key, 'ep_date_' );
			if ( $is_facet_param && '' !== $param_value ) {
				$ep_params[ $param_key ] = $param_value;
			}
		}
		if ( ! empty( $ep_params ) ) {
			$target .= '/?' . http_build_query( $ep_params, '', '&', PHP_QUERY_RFC3986 );
		}

		return $target;
	}
}

if ( ! function_exists( 'prc_elasticpress_redirect_legacy_facet_params' ) ) {
	/**
	 * 301 legacy FacetWP facet query params, and the ep_filter_ date params shipped in 1.12, to their current names.
	 *
	 * @param string $http_host    Request host.
	 * @param string $request_uri  Full request URI (path + query).
	 * @param string $full_url     Absolute URL built from host + URI.
	 * @param string $request_path Request path without query string.
	 * @return void
	 */
	function prc_elasticpress_redirect_legacy_facet_params( $http_host, $request_uri, $full_url, $request_path ) {
		unset( $http_host, $full_url, $request_uri );

		if ( empty( $_GET ) || ! is_array( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$map = array(
			'_categories'          => 'ep_filter_category',
			'_authors'             => 'ep_filter_bylines',
			'_research_teams'      => 'ep_filter_research-teams',
			'_regions_countries'   => 'ep_filter_regions-countries',
			'_formats'             => 'ep_filter_formats',
			'_years'               => 'ep_date_years',
			'_time_since'          => 'ep_date_time_since',
			'ep_filter_years'      => 'ep_date_years',
			'ep_filter_time_since' => 'ep_date_time_since',
		);

		$strip_keys = array(
			'_date_range' => true,
		);

		$has_legacy = false;
		foreach ( array_keys( $map ) as $legacy_key ) {
			if ( array_key_exists( $legacy_key, $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$has_legacy = true;
				break;
			}
		}
		if ( ! $has_legacy ) {
			foreach ( array_keys( $strip_keys ) as $strip_key ) {
				if ( array_key_exists( $strip_key, $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$has_legacy = true;
					break;
				}
			}
		}
		if ( ! $has_legacy ) {
			return;
		}

		$new_params = array();
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$key = (string) $key;
			if ( isset( $strip_keys[ $key ] ) ) {
				continue;
			}
			if ( isset( $map[ $key ] ) ) {
				$new_params[ $map[ $key ] ] = $value;
				continue;
			}
			$new_params[ $key ] = $value;
		}

		// Reset pagination when rewriting facet URLs.
		$path = preg_replace( '#/page/\d+/?#', '/', (string) $request_path );
		if ( ! is_string( $path ) || '' === $path ) {
			$path = '/';
		}

		$query_string = http_build_query( $new_params, '', '&', PHP_QUERY_RFC3986 );
		$target       = $path;
		if ( '' !== $query_string ) {
			$target .= ( false === strpos( $path, '?' ) ? '?' : '&' ) . $query_string;
		}

		header( 'Location: ' . $target, true, 301 );
		exit;
	}
}
