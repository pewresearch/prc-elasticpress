/**
 * Facet counts the server left to the REST endpoint
 * (`elasticpress/deferred-facet-counts` flag).
 */

/**
 * WordPress Dependencies
 */
import { store, getServerState } from '@wordpress/interactivity';

/**
 * Internal Dependencies
 */
import { debugLog } from './facet-helpers';

// Every facet template inits; only the first starts the request for a page.
let requestedCounts = '';

/**
 * Fetch facet counts from the signed endpoint URL. The endpoint reads facet
 * selections from the page's own query string, so it is forwarded. A 503 means
 * another request is building the same counts: retry.
 *
 * @param {string} countsUrl Signed endpoint URL from the server state.
 * @param {string} search    The page's query string.
 * @return {Promise<Object|null>} `{ facets, isDisabled }`, or null on failure.
 */
async function fetchFacetCounts(countsUrl, search) {
	const url = new URL(countsUrl, window.location.origin);
	const params = new URLSearchParams(search);
	url.searchParams.forEach((value, key) => params.set(key, value));
	url.search = params.toString();

	for (let attempt = 0; attempt < 3; attempt++) {
		const response = await fetch(url);
		if (503 !== response.status) {
			return response.ok ? response.json() : null;
		}
		await new Promise((resolve) => setTimeout(resolve, 1000));
	}
	return null;
}

const { state } = store('prc-ep/facets-context-provider', {
	actions: {
		/**
		 * Load the counts for the current page, once. Runs on facet template
		 * init and after each navigation, so it reads the newest server state.
		 */
		*loadFacetCounts() {
			const { facetsPending, facetCountsUrl, isDisabled } =
				getServerState();
			const requestKey = facetCountsUrl + window.location.search;
			if (requestKey === requestedCounts) {
				return;
			}
			requestedCounts = requestKey;
			state.facetsPending = facetsPending;
			state.isDisabled = isDisabled;
			if (!facetsPending) {
				return;
			}

			const counts = yield fetchFacetCounts(
				facetCountsUrl,
				window.location.search
			).catch((error) => {
				debugLog('Facet counts request failed', error);
				return null;
			});

			// A later navigation owns the state now.
			if (requestKey !== requestedCounts) {
				return;
			}
			if (counts) {
				state.facets = counts.facets;
			}
			state.isDisabled = !counts || counts.isDisabled;
			state.facetsPending = false;
		},
	},
});
