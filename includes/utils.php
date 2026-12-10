<?php
/**
 * ElasticPress utility functions.
 *
 * The vip-config server-redirects contributor loads this file before WordPress boots, to 404 search spam. Keep
 * the top level to declarations only: no WordPress calls and no side effects at load time.
 *
 * @package PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

/**
 * Latin letters for search-term regex character classes (with the /u flag): ASCII, Latin-1 letters
 * (not × or ÷), Latin Extended-A/B, Latin Extended Additional, and combining diacritical marks.
 *
 * Keep in sync with the Latin ranges in edge-workers/workers/facet-search-guard/assembly/spam.ts.
 */
const SEARCH_LATIN_LETTERS = 'A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{024F}\x{1E00}-\x{1EFF}\x{0300}-\x{036F}';

/**
 * Whether a search term looks like spam / nonsense.
 *
 * Keep in sync with isNonsenseSearchTerm() in edge-workers/workers/facet-search-guard/assembly/spam.ts.
 * The edge worker cannot call PHP, so the heuristic is duplicated there. The shared cases in
 * tests/edge-workers/fixtures/search-spam-cases.json test both copies.
 *
 * @param string $term Decoded search term. A '+' is a literal plus (a search operator), not a space.
 * @return bool
 */
function is_nonsense_search_term( $term ) {
	if ( ! is_string( $term ) || '' === $term ) {
		return true;
	}

	// Consecutive spaces (e.g. is++mary+trump++a++democrat).
	if ( preg_match( '/\s\s/', $term ) ) {
		return true;
	}

	// Only punctuation / separators after stripping common URL noise. Invalid UTF-8 fails the /u patterns.
	$stripped = preg_replace( '/[\+\-_\s]+/u', '', $term );
	if ( ! is_string( $stripped ) || '' === $stripped || ! preg_match( '/[0-9' . SEARCH_LATIN_LETTERS . ']/u', $stripped ) ) {
		return true;
	}

	// Need at least one alphanumeric token of length >= 2 (preserves single-word search).
	$token_count = preg_match_all( '/[0-9' . SEARCH_LATIN_LETTERS . ']{2,}/u', $term );
	return ! $token_count;
}

/**
 * Whether a /search request URI has characters outside printable ASCII and Latin letters.
 *
 * Catches spam such as emoji and CJK search terms. The URI is percent-decoded first, so the check
 * also covers encoded query values (ep_filter_*) and bytes that are not valid UTF-8.
 *
 * Keep in sync with uriHasNonLatin() in edge-workers/workers/facet-search-guard/assembly/spam.ts.
 *
 * @param string $request_uri Raw request URI, as in $_SERVER['REQUEST_URI'].
 * @return bool True when the URI contains /search and a non-Latin character.
 */
function search_uri_has_non_latin( $request_uri ) {
	$request_uri = (string) $request_uri;
	if ( false === strpos( $request_uri, '/search' ) ) {
		return false;
	}
	return 0 !== preg_match( '/[^\x20-\x7E' . SEARCH_LATIN_LETTERS . ']/u', rawurldecode( $request_uri ) );
}

/**
 * Format a label.
 *
 * @param string $label The label to format.
 * @return string The formatted label.
 */
function format_label( $label ) {
	// If the label is a datetime let's check if its in the years only format and if so, return the year.
	if ( strtotime( $label ) !== false ) {
		return preg_match( '/^\d{4}$/', $label ) ? $label : gmdate( 'Y', strtotime( $label ) );
	}
	// Render any ampersands and such in the label.
	return html_entity_decode( $label );
}

/**
 * Constructs a cache key based on the current query and selected facets.
 *
 * @param array $query The current query.
 * @param array $selected The selected facets.
 * @return string The cache key.
 */
function construct_cache_key( $query = array(), $selected = array() ) {
	$invalidate = '07/20/2026-ep-only';

	// Ensure $query is an array.
	if ( ! is_array( $query ) ) {
		$query = array();
	}

	// Every page of a listing shares one entry. Page 1 carries `page`, later pages `paged`, in a different order.
	unset( $query['paged'], $query['page'] );
	ksort( $query );

	// Ensure $selected is an array.
	if ( ! is_array( $selected ) ) {
		$selected = array();
	}

	// Construct an md5 hash of the query and selected facets and a quick invalidation method.
	return md5(
		wp_json_encode(
			array(
				'query'      => $query,
				'selected'   => $selected,
				'invalidate' => $invalidate,
			)
		)
	);
}

/**
 * Constructs a cache group based on the current URL.
 *
 * @return string|false The cache group, or false if the current URL is not valid.
 */
function construct_cache_group() {
	global $wp;
	// Construct an array of URL parameters from the current request to WP.
	$url_params = wp_parse_url( '/' . add_query_arg( array(), $wp->request . '/' ) );
	if ( ! is_array( $url_params ) || ! array_key_exists( 'path', $url_params ) ) {
		return false;
	}
	// Remove pagination from the cache group.
	return preg_replace( '/\/page\/[0-9]+/', '', $url_params['path'] );
}
