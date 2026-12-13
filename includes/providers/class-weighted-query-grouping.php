<?php
/**
 * Runs each fuzzy text clause once per field list instead of once per post type.
 *
 * @package PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

/**
 * ElasticPress weighting splits the search query into one clause per post
 * type. Each clause repeats the same phrase, fuzzy and cross_fields matches
 * with that post type's field list. The fuzzy match is the costly one: ES
 * expands the search term against the term dictionary of every field in every
 * segment before it can run, and it does that once for each copy.
 *
 * Post types with the same field list produce the same fuzzy match. This class
 * moves that match out of the per-type clauses into one clause per distinct
 * field list, filtered to the post types that share it. The matching
 * documents, the totals, the aggregation buckets and the ranking stay the
 * same. Scores can differ in the last float digits because the same terms are
 * added in a different order.
 *
 * When the query does not have the exact shape ElasticPress builds, the query
 * is left alone.
 */
class Weighted_Query_Grouping {
	/**
	 * Constructor.
	 *
	 * @param Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		// After ElasticPress weighting (ep_formatted_args 20) and before facet aggregations are finalized (30).
		$loader->add_filter( 'ep_post_formatted_args', $this, 'group_fuzzy_clauses', 25, 1 );
	}

	/**
	 * Hoist the per-post-type fuzzy matches into one clause per field list.
	 *
	 * @param array $formatted_args The ES request body.
	 * @return array
	 */
	public function group_fuzzy_clauses( $formatted_args ) {
		if ( ! is_array( $formatted_args ) ) {
			return $formatted_args;
		}

		$path = $this->find_weighted_should( $formatted_args['query'] ?? null, array( 'query' ) );
		if ( null === $path ) {
			return $formatted_args;
		}

		$should = $this->get_at_path( $formatted_args, $path );

		$grouped = $this->group( $should );
		if ( null === $grouped ) {
			return $formatted_args;
		}

		$this->set_at_path( $formatted_args, $path, $grouped );

		return $formatted_args;
	}

	/**
	 * Path to the weighted per-post-type should list, or null.
	 *
	 * ElasticPress nests it at query > function_score > query > bool > should.
	 * The facets and search features may wrap that in bool > must lists.
	 *
	 * @param mixed $node The query node.
	 * @param array $path Path to $node.
	 * @return array|null
	 */
	private function find_weighted_should( $node, array $path ) {
		if ( ! is_array( $node ) ) {
			return null;
		}

		if ( isset( $node['function_score']['query']['bool']['should'] ) && is_array( $node['function_score']['query']['bool']['should'] ) ) {
			if ( array( 'should' ) !== array_keys( $node['function_score']['query']['bool'] ) ) {
				return null;
			}
			return array_merge( $path, array( 'function_score', 'query', 'bool', 'should' ) );
		}

		if ( isset( $node['bool']['must'] ) && is_array( $node['bool']['must'] ) ) {
			foreach ( $node['bool']['must'] as $index => $child ) {
				$found = $this->find_weighted_should( $child, array_merge( $path, array( 'bool', 'must', $index ) ) );
				if ( null !== $found ) {
					return $found;
				}
			}
		}

		return null;
	}

	/**
	 * Rebuild the should list with one fuzzy clause per field list.
	 *
	 * @param array $should The per-post-type clauses.
	 * @return array|null New list, or null when nothing changes.
	 */
	private function group( array $should ) {
		$stripped = array();
		$groups   = array();

		foreach ( $should as $clause ) {
			$parts = $this->split_clause( $clause );
			if ( null === $parts ) {
				return null;
			}
			$stripped[] = $parts['clause'];

			$key = md5( (string) wp_json_encode( $parts['fuzzy'] ) );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'fuzzy' => $parts['fuzzy'],
					'types' => array(),
				);
			}
			$groups[ $key ]['types'][] = $parts['post_type'];
		}

		if ( count( $groups ) >= count( $should ) ) {
			return null;
		}

		foreach ( $groups as $group ) {
			$stripped[] = array(
				'bool' => array(
					'must'   => array( array( 'multi_match' => $group['fuzzy'] ) ),
					'filter' => array(
						array( 'terms' => array( 'post_type.raw' => $group['types'] ) ),
					),
				),
			);
		}

		return $stripped;
	}

	/**
	 * Split one per-post-type clause into its fuzzy match and the rest.
	 *
	 * Expected shape:
	 * bool > must > [ bool > should > [ phrase, fuzzy, cross_fields ] ],
	 * bool > filter > [ match post_type.raw ].
	 *
	 * @param mixed $clause One entry of the should list.
	 * @return array|null Keys clause, fuzzy and post_type, or null when the shape differs.
	 */
	private function split_clause( $clause ) {
		if ( ! is_array( $clause ) || array( 'bool' ) !== array_keys( $clause ) ) {
			return null;
		}
		$bool = $clause['bool'];
		if ( ! is_array( $bool ) || array( 'must', 'filter' ) !== array_keys( $bool ) ) {
			return null;
		}
		if ( ! is_array( $bool['must'] ) || 1 !== count( $bool['must'] ) || ! is_array( $bool['filter'] ) || 1 !== count( $bool['filter'] ) ) {
			return null;
		}

		$post_type = $bool['filter'][0]['match']['post_type.raw'] ?? null;
		if ( ! is_string( $post_type ) || array( 'match' ) !== array_keys( $bool['filter'][0] ) || 1 !== count( $bool['filter'][0]['match'] ) ) {
			return null;
		}

		$inner = $bool['must'][0];
		if ( ! is_array( $inner ) || array( 'bool' ) !== array_keys( $inner ) || array( 'should' ) !== array_keys( $inner['bool'] ) || ! is_array( $inner['bool']['should'] ) ) {
			return null;
		}

		$fuzzy_index = null;
		foreach ( $inner['bool']['should'] as $index => $match ) {
			if ( ! is_array( $match ) || array( 'multi_match' ) !== array_keys( $match ) || ! is_array( $match['multi_match'] ) ) {
				return null;
			}
			if ( isset( $match['multi_match']['fuzziness'] ) ) {
				if ( null !== $fuzzy_index ) {
					return null;
				}
				$fuzzy_index = $index;
			}
		}

		if ( null === $fuzzy_index || count( $inner['bool']['should'] ) < 2 ) {
			return null;
		}

		$fuzzy = $inner['bool']['should'][ $fuzzy_index ]['multi_match'];
		unset( $inner['bool']['should'][ $fuzzy_index ] );
		$inner['bool']['should'] = array_values( $inner['bool']['should'] );

		$bool['must'] = array( $inner );

		return array(
			'clause'    => array( 'bool' => $bool ),
			'fuzzy'     => $fuzzy,
			'post_type' => $post_type,
		);
	}

	/**
	 * Read a nested value.
	 *
	 * @param array $data Data.
	 * @param array $path Keys.
	 * @return mixed
	 */
	private function get_at_path( array $data, array $path ) {
		foreach ( $path as $key ) {
			$data = $data[ $key ];
		}
		return $data;
	}

	/**
	 * Write a nested value.
	 *
	 * @param array $data  Data, by reference.
	 * @param array $path  Keys.
	 * @param mixed $value Value.
	 */
	private function set_at_path( array &$data, array $path, $value ): void {
		$ref = &$data;
		foreach ( $path as $key ) {
			$ref = &$ref[ $key ];
		}
		$ref = $value;
	}
}
