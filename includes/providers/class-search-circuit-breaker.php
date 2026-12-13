<?php
/**
 * Circuit breaker for front-end search requests to Elasticsearch.
 *
 * @package PRC\Platform\ElasticPress
 */

namespace PRC\Platform\ElasticPress;

// phpcs:disable WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- The breaker state lives for seconds on purpose.

/**
 * Stops front-end search pages from waiting on a sick Elasticsearch cluster.
 *
 * A failed search already shows "Search is temporarily unavailable" with no MySQL
 * fallback, but each failure first waits the full request timeout. Under a crawler
 * that ties up PHP workers and keeps load on the cluster. This breaker counts
 * failures in the shared object cache and, past a threshold, skips Elasticsearch
 * for a short time and renders the same unavailable page at once.
 *
 * States, all kept in the object cache so every web node agrees:
 *
 * - Closed: search goes to Elasticsearch. Each request is counted per minute, and so is each failure.
 * - Open: `open` key exists. Search skips Elasticsearch.
 * - Half-open: `open` expired but `tripped` is still set. One request wins an atomic
 *   `wp_cache_add` lock and probes. A success closes the breaker. A failure opens it again.
 *
 * Scope: the front-end main search query only (`Plugin::is_frontend_search()`). Archives,
 * listings, taxonomy pages, REST, admin and secondary queries are never counted and never skipped.
 * If the object cache is unavailable the breaker does nothing, so search behaves as it did before.
 */
class Search_Circuit_Breaker {
	/**
	 * Failures in one minute that trip the breaker. Filter: `prc_elasticpress_search_breaker_threshold`.
	 *
	 * @var int
	 */
	const FAILURE_THRESHOLD = 10;

	/**
	 * Share of the minute's search requests that must fail for the breaker to trip.
	 *
	 * Keeps a busy site with a few slow queries from tripping. Filter: `prc_elasticpress_search_breaker_min_failure_ratio`.
	 *
	 * @var float
	 */
	const MIN_FAILURE_RATIO = 0.5;

	/**
	 * Seconds the breaker stays open. Filter: `prc_elasticpress_search_breaker_open_ttl`.
	 *
	 * @var int
	 */
	const OPEN_TTL = 45;

	/**
	 * Seconds one probe holds the half-open lock. A probe that never reports back frees the lock after this.
	 * Longer than `Plugin::SEARCH_REQUEST_TIMEOUT`. Filter: `prc_elasticpress_search_breaker_probe_ttl`.
	 *
	 * @var int
	 */
	const PROBE_TTL = 10;

	/**
	 * Seconds the `tripped` marker outlives the open flag. With no search traffic in that time the breaker resets.
	 *
	 * @var int
	 */
	const RECOVERY_WINDOW = 300;

	/**
	 * Seconds a per-minute counter lives.
	 *
	 * @var int
	 */
	const COUNTER_TTL = 120;

	/**
	 * Object cache group.
	 */
	const CACHE_GROUP = 'prc-ep-search-breaker';

	/**
	 * Cache key: the breaker is open. Expires after the open TTL.
	 */
	const KEY_OPEN = 'open';

	/**
	 * Cache key: the breaker tripped and has not closed yet. Outlives KEY_OPEN, which is how half-open is told from closed.
	 */
	const KEY_TRIPPED = 'tripped';

	/**
	 * Cache key: the half-open probe lock.
	 */
	const KEY_PROBE = 'probe';

	/**
	 * Query var: this request skipped Elasticsearch.
	 */
	const SKIPPED_VAR = 'prc_ep_breaker_skipped';

	/**
	 * Query var: this request is the half-open probe.
	 */
	const PROBE_VAR = 'prc_ep_breaker_probe';

	/**
	 * Query var: the minute bucket this request was counted in.
	 */
	const BUCKET_VAR = 'prc_ep_breaker_bucket';

	/**
	 * Option that switches the breaker on or off. Any value in OFF_VALUES turns it off; anything else, or no option, leaves it on.
	 */
	const OPTION_NAME = 'prc_elasticpress_search_breaker';

	/**
	 * Option values that switch the breaker off.
	 */
	const OFF_VALUES = array( 'off', '0', 'false', 'no', 'disabled' );

	/**
	 * The option's value for this request, read once.
	 *
	 * @var bool|null
	 */
	private ?bool $option_enabled = null;

	/**
	 * Constructor.
	 *
	 * @param Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		// Before ElasticPress's get_es_posts (10), so a skipped query never reaches it.
		$loader->add_filter( 'posts_pre_query', $this, 'before_search', 9, 2 );
		// After skip_mysql_fallback_for_search (11), once ElasticPress has reported elasticsearch_success.
		$loader->add_filter( 'posts_pre_query', $this, 'after_search', 12, 2 );
		$loader->add_filter( 'ep_skip_query_integration', $this, 'skip_integration', 20, 2 );
	}

	/**
	 * Decide whether this search request goes to Elasticsearch.
	 *
	 * A request that goes to Elasticsearch gets $posts back untouched. A skipped one gets the unavailable
	 * page and facet shells at once, and `ep_skip_query_integration` keeps ElasticPress from querying.
	 *
	 * @hook posts_pre_query priority 9
	 *
	 * @param array|null $posts Posts (null to continue).
	 * @param \WP_Query  $query Query.
	 * @return array|null
	 */
	public function before_search( $posts, $query ) {
		if ( null !== $posts || ! $this->is_guarded_query( $query ) || ! $this->cache_available() ) {
			return $posts;
		}

		if ( ! $this->flag_exists( self::KEY_TRIPPED ) ) {
			return $this->allow_closed_search( $posts, $query );
		}

		if ( ! $this->flag_exists( self::KEY_OPEN ) ) {
			$token = bin2hex( random_bytes( 16 ) );
			if ( wp_cache_add( self::KEY_PROBE, $token, self::CACHE_GROUP, $this->probe_ttl() ) ) {
				if ( $this->flag_exists( self::KEY_OPEN ) ) {
					$this->release_probe( $token );
					return $this->render_unavailable( $query );
				}
				if ( ! $this->flag_exists( self::KEY_TRIPPED ) ) {
					$this->release_probe( $token );
					return $this->allow_closed_search( $posts, $query );
				}
				$query->set( self::PROBE_VAR, $token );
				$this->log_transition( 'half-open', 'probing Elasticsearch with one search request' );
				return $posts;
			}
		}

		return $this->render_unavailable( $query );
	}

	/**
	 * Count a search under a closed breaker and let it proceed to Elasticsearch.
	 *
	 * @param array|null $posts Posts.
	 * @param \WP_Query  $query Query.
	 * @return array|null
	 */
	private function allow_closed_search( $posts, $query ) {
		$bucket = $this->current_bucket();
		$query->set( self::BUCKET_VAR, $bucket );
		$this->incr( $this->counter_key( 'attempts', $bucket ) );
		return $posts;
	}

	/**
	 * Give a skipped search the unavailable page: no posts, the `prc_ep_search_unavailable` flag, no-cache headers.
	 *
	 * Mirrors `Plugin::skip_mysql_fallback_for_search` so the page does not depend on that hook. If it
	 * ever goes away, an open breaker must not hand the query to MySQL.
	 *
	 * @param \WP_Query $query Query.
	 * @return array
	 */
	private function render_unavailable( $query ): array {
		$query->set( self::SKIPPED_VAR, true );
		$query->set( 'prc_ep_search_unavailable', true );
		$query->elasticsearch_success = false;
		$query->found_posts           = 0;
		$query->max_num_pages         = 0;
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-PRC-EP-Search-Breaker: open' );
		}

		return array();
	}

	/**
	 * Keep ElasticPress from querying for a request the breaker skipped.
	 *
	 * @hook ep_skip_query_integration priority 20
	 *
	 * @param bool  $skip  Whether another callback already skips integration.
	 * @param mixed $query Query.
	 * @return bool
	 */
	public function skip_integration( $skip, $query ) {
		return $query instanceof \WP_Query && $query->get( self::SKIPPED_VAR ) ? true : $skip;
	}

	/**
	 * Record how the search request went.
	 *
	 * @hook posts_pre_query priority 12
	 *
	 * @param array|null $posts Posts.
	 * @param \WP_Query  $query Query.
	 * @return array|null
	 */
	public function after_search( $posts, $query ) {
		if ( ! $query instanceof \WP_Query || $query->get( self::SKIPPED_VAR ) ) {
			return $posts;
		}

		$bucket = $query->get( self::BUCKET_VAR );
		$probe  = $query->get( self::PROBE_VAR );
		if ( ! $probe && '' === $bucket ) {
			return $posts;
		}
		$query->set( self::BUCKET_VAR, '' );
		$query->set( self::PROBE_VAR, false );

		$success = $query->elasticsearch_success ?? null;
		if ( $probe ) {
			if ( ! $this->owns_probe( $probe ) ) {
				return $posts;
			}
			if ( true === $success ) {
				$this->close( $probe );
			} elseif ( false === $success ) {
				$this->reopen( $probe );
			}
		} elseif ( false === $success ) {
			$this->record_failure( (int) $bucket );
		}

		return $posts;
	}

	/**
	 * Whether the breaker guards a query: the front-end main search that goes to Elasticsearch.
	 *
	 * Archives, listings, taxonomy pages, REST, admin and secondary queries are never guarded.
	 * Nonsense terms and pages past the search cap never reach Elasticsearch, so they are left out too.
	 *
	 * @param mixed $query Query.
	 * @return bool
	 */
	public function is_guarded_query( $query ): bool {
		return Plugin::is_frontend_search( $query )
			&& false !== $query->get( 'ep_integrate' )
			&& ! $query->get( 'prc_nonsense_search' )
			&& ! $query->get( 'prc_facets_ep_page_cap_exceeded' )
			&& $this->is_enabled();
	}

	/**
	 * Whether the breaker is switched on.
	 *
	 * The option `prc_elasticpress_search_breaker` turns it off without a deploy:
	 * `wp option update prc_elasticpress_search_breaker off`. The default is on. The option autoloads and
	 * is read once per request. The filter `prc_elasticpress_search_breaker_enabled` gets the option's
	 * result and has the last word. When this returns false the breaker reads and writes no cache state.
	 *
	 * @return bool
	 */
	private function is_enabled(): bool {
		if ( null === $this->option_enabled ) {
			$value                = get_option( self::OPTION_NAME, 'on' );
			$this->option_enabled = ! ( is_scalar( $value ) && in_array( strtolower( trim( (string) $value ) ), self::OFF_VALUES, true ) );
		}

		return (bool) apply_filters( 'prc_elasticpress_search_breaker_enabled', $this->option_enabled );
	}

	/**
	 * Count a failed search and trip the breaker when failures pass the threshold.
	 *
	 * @param int $bucket Minute bucket the request was counted in.
	 */
	private function record_failure( int $bucket ): void {
		$failures = $this->incr( $this->counter_key( 'failures', $bucket ) );
		if ( false === $failures || $failures < $this->threshold() ) {
			return;
		}

		$attempts = max( $failures, (int) wp_cache_get( $this->counter_key( 'attempts', $bucket ), self::CACHE_GROUP, true ) );
		if ( $failures / $attempts < $this->min_failure_ratio() ) {
			return;
		}

		// The add is atomic: one request wins it, so one request logs the transition.
		if ( wp_cache_add( self::KEY_OPEN, time(), self::CACHE_GROUP, $this->open_ttl() ) ) {
			wp_cache_set( self::KEY_TRIPPED, time(), self::CACHE_GROUP, $this->open_ttl() + self::RECOVERY_WINDOW );
			$this->log_transition(
				'open',
				sprintf( '%d of %d searches failed in the last minute, skipping Elasticsearch for %ds', $failures, $attempts, $this->open_ttl() )
			);
		}
	}

	/**
	 * A probe failed: open for another TTL.
	 *
	 * @param string $token Probe lock token.
	 */
	private function reopen( string $token ): void {
		wp_cache_set( self::KEY_OPEN, time(), self::CACHE_GROUP, $this->open_ttl() );
		wp_cache_set( self::KEY_TRIPPED, time(), self::CACHE_GROUP, $this->open_ttl() + self::RECOVERY_WINDOW );
		$this->release_probe( $token );
		$this->log_transition( 're-open', sprintf( 'probe failed, skipping Elasticsearch for another %ds', $this->open_ttl() ) );
	}

	/**
	 * A probe succeeded: close and start the counts over.
	 *
	 * @param string $token Probe lock token.
	 */
	private function close( string $token ): void {
		$bucket = $this->current_bucket();
		wp_cache_delete( self::KEY_OPEN, self::CACHE_GROUP );
		wp_cache_delete( self::KEY_TRIPPED, self::CACHE_GROUP );
		$this->release_probe( $token );
		wp_cache_delete( $this->counter_key( 'failures', $bucket ), self::CACHE_GROUP );
		wp_cache_delete( $this->counter_key( 'attempts', $bucket ), self::CACHE_GROUP );
		$this->log_transition( 'closed', 'probe succeeded, search is back on Elasticsearch' );
	}

	/**
	 * Whether this request still owns the half-open probe lock.
	 *
	 * @param mixed $token Probe lock token.
	 * @return bool
	 */
	private function owns_probe( $token ): bool {
		return is_string( $token )
			&& '' !== $token
			&& wp_cache_get( self::KEY_PROBE, self::CACHE_GROUP, true ) === $token;
	}

	/**
	 * Release the half-open probe lock if this request still holds it.
	 *
	 * @param string $token Probe lock token.
	 */
	private function release_probe( string $token ): void {
		if ( $this->owns_probe( $token ) ) {
			wp_cache_delete( self::KEY_PROBE, self::CACHE_GROUP );
		}
	}

	/**
	 * Write one log line for a state change and tell listeners.
	 *
	 * Only state changes log, so a busy crawler cannot flood the logs.
	 *
	 * @param string $state   New state.
	 * @param string $message Detail.
	 */
	private function log_transition( string $state, string $message ): void {
		error_log( sprintf( '[PRC ElasticPress] search circuit breaker %s: %s', strtoupper( $state ), $message ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

		/**
		 * Fires when the search circuit breaker changes state.
		 *
		 * @param string $state   `open`, `half-open`, `re-open` or `closed`.
		 * @param string $message Detail.
		 */
		do_action( 'prc_elasticpress_search_breaker_transition', $state, $message );
	}

	/**
	 * Whether a shared object cache is there to hold the state.
	 *
	 * Without one, each request has its own cache and the breaker could not see other requests.
	 *
	 * @return bool
	 */
	private function cache_available(): bool {
		return wp_using_ext_object_cache();
	}

	/**
	 * Whether a key exists in the shared cache. Skips the per-request copy so every node sees the same state.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	private function flag_exists( string $key ): bool {
		$found = false;
		wp_cache_get( $key, self::CACHE_GROUP, true, $found );
		return (bool) $found;
	}

	/**
	 * Increment a counter, creating it when missing. Atomic on memcached.
	 *
	 * @param string $key Key.
	 * @return int|false New value, or false when the cache refused.
	 */
	private function incr( string $key ) {
		$value = wp_cache_incr( $key, 1, self::CACHE_GROUP );
		if ( false === $value ) {
			if ( wp_cache_add( $key, 1, self::CACHE_GROUP, self::COUNTER_TTL ) ) {
				return 1;
			}
			// Another request created it between the incr and the add.
			$value = wp_cache_incr( $key, 1, self::CACHE_GROUP );
		}
		return false === $value ? false : (int) $value;
	}

	/**
	 * Counter key for a minute.
	 *
	 * @param string $name   `attempts` or `failures`.
	 * @param int    $bucket Minute bucket.
	 * @return string
	 */
	private function counter_key( string $name, int $bucket ): string {
		return $name . ':' . $bucket;
	}

	/**
	 * Current minute bucket.
	 *
	 * @return int
	 */
	private function current_bucket(): int {
		return (int) floor( time() / MINUTE_IN_SECONDS );
	}

	/**
	 * Failures per minute that trip the breaker.
	 *
	 * @return int
	 */
	private function threshold(): int {
		return max( 1, (int) apply_filters( 'prc_elasticpress_search_breaker_threshold', self::FAILURE_THRESHOLD ) );
	}

	/**
	 * Failure share of a minute's searches that trips the breaker.
	 *
	 * @return float
	 */
	private function min_failure_ratio(): float {
		return (float) apply_filters( 'prc_elasticpress_search_breaker_min_failure_ratio', self::MIN_FAILURE_RATIO );
	}

	/**
	 * Seconds the breaker stays open.
	 *
	 * @return int
	 */
	private function open_ttl(): int {
		return max( 1, (int) apply_filters( 'prc_elasticpress_search_breaker_open_ttl', self::OPEN_TTL ) );
	}

	/**
	 * Seconds a probe holds the half-open lock.
	 *
	 * @return int
	 */
	private function probe_ttl(): int {
		return max( 1, (int) apply_filters( 'prc_elasticpress_search_breaker_probe_ttl', self::PROBE_TTL ) );
	}
}
