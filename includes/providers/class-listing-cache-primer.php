<?php
/**
 * Batch-primes object caches for listing queries that ElasticPress answered.
 *
 * @package PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

use WP_Post;
use WP_Query;

/**
 * Warms the post, meta, term and featured-image caches for a whole result set in one pass.
 *
 * ElasticPress builds post objects from `_source` and turns off WP_Query result caching when
 * a persistent object cache exists, so core never primes anything for these queries. The loop
 * then pays one cache get per post, per taxonomy and per meta lookup (`get_post_class()`,
 * `get_the_terms()`, `get_post_thumbnail_id()`, `get_post()` in blocks). Under load every
 * memcached round trip is slow, and the number of trips is what hurts.
 *
 * This class reads each cache group once per result set with `wp_cache_get_multiple()` and loads
 * only the missing rows from MySQL. It never writes ElasticPress objects into the cache: every
 * entry it creates comes from a MySQL read inside WordPress core, and existing entries are left alone.
 *
 * Scope: `isPubListingQuery` queries on the primary site where ElasticPress reported
 * `elasticsearch_success`. A MySQL fallback, a breaker skip, an over-cap page and any other
 * query are left to WordPress core.
 */
class Listing_Cache_Primer {
	/**
	 * Most posts primed per query. Listings page at 10-50; this stops a stray large query from fanning out.
	 *
	 * @var int
	 */
	const MAX_POSTS = 100;

	/**
	 * Constructor.
	 *
	 * @param Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		// After cap_pub_listing_max_num_pages (10), once the result set is final.
		$loader->add_filter( 'the_posts', $this, 'prime_listing_caches', 20, 2 );
	}

	/**
	 * Prime caches for the posts of an ElasticPress-backed listing query.
	 *
	 * Returns `$posts` untouched.
	 *
	 * @hook the_posts priority 20
	 *
	 * @param array|null    $posts Posts.
	 * @param WP_Query|null $query Query.
	 * @return array|null
	 */
	public function prime_listing_caches( $posts, $query = null ) {
		if ( ! is_array( $posts ) || empty( $posts ) || ! $query instanceof WP_Query ) {
			return $posts;
		}

		if ( ! $this->should_prime( $query ) ) {
			return $posts;
		}

		$ids   = array();
		$types = array();
		foreach ( $posts as $post ) {
			if ( count( $ids ) >= self::MAX_POSTS ) {
				break;
			}
			if ( ! $this->is_current_site_elasticpress_post( $post ) ) {
				continue;
			}
			$ids[ (int) $post->ID ] = (int) $post->ID;
			if ( is_string( $post->post_type ) && '' !== $post->post_type ) {
				$types[ $post->post_type ] = $post->post_type;
			}
		}

		if ( empty( $ids ) ) {
			return $posts;
		}

		self::prime_ids( array_values( $ids ), array_values( $types ) );

		return $posts;
	}

	/**
	 * Prime the post, meta, term and featured-image caches for post IDs.
	 *
	 * Every call reads a cache group once and queries MySQL only for IDs missing from it.
	 *
	 * @param int[]    $ids   Post IDs from this site.
	 * @param string[] $types Post types of those posts.
	 * @return void
	 */
	public static function prime_ids( array $ids, array $types ): void {
		if ( empty( $ids ) ) {
			return;
		}

		// Post rows first, without terms or meta. Those two caches are only filled for rows that were
		// missing here, so cached posts with cold terms or meta need the explicit calls below.
		_prime_post_caches( $ids, false, false );

		update_postmeta_cache( $ids );

		if ( ! empty( $types ) ) {
			update_object_term_cache( $ids, $types );
		}

		$thumbnail_ids = array();
		foreach ( $ids as $id ) {
			$thumbnail_id = (int) get_post_thumbnail_id( $id );
			if ( $thumbnail_id > 0 ) {
				$thumbnail_ids[ $thumbnail_id ] = $thumbnail_id;
			}
		}
		if ( ! empty( $thumbnail_ids ) ) {
			$thumbnail_ids = array_values( $thumbnail_ids );
			_prime_post_caches( $thumbnail_ids, false, false );
			update_postmeta_cache( $thumbnail_ids );
		}
	}

	/**
	 * Whether this query is a listing that ElasticPress answered.
	 *
	 * @param WP_Query $query Query.
	 * @return bool
	 */
	private function should_prime( WP_Query $query ): bool {
		if ( ! $query->get( 'isPubListingQuery' ) ) {
			return false;
		}

		// Only a query ElasticPress served. A MySQL fallback, a breaker skip and a query ElasticPress never saw all lack this flag, and core primes the MySQL ones.
		if ( true !== ( $query->elasticsearch_success ?? null ) ) {
			return false;
		}

		// WP_Query defaults `fields` to "all". ID-only and id=>parent results have no post objects to prime for.
		if ( ! in_array( (string) $query->get( 'fields' ), array( '', 'all' ), true ) ) {
			return false;
		}

		if ( defined( 'PRC_PRIMARY_SITE_ID' ) && PRC_PRIMARY_SITE_ID !== get_current_blog_id() ) {
			return false;
		}

		/**
		 * Filter whether listing caches are primed in bulk.
		 *
		 * @param bool     $enabled Whether to prime. Default true.
		 * @param WP_Query $query   The listing query.
		 */
		return (bool) apply_filters( 'prc_elasticpress_prime_listing_caches', true, $query );
	}

	/**
	 * Whether a result is a post object ElasticPress built for the current site.
	 *
	 * Results from another site in a network search share IDs with this site, so priming them would cache the wrong rows.
	 *
	 * @param mixed $post Result.
	 * @return bool
	 */
	private function is_current_site_elasticpress_post( $post ): bool {
		if ( ! $post instanceof WP_Post || empty( $post->ID ) || empty( $post->elasticsearch ) ) {
			return false;
		}
		if ( isset( $post->site_id ) && (int) get_current_blog_id() !== (int) $post->site_id ) {
			return false;
		}
		return true;
	}
}
