/**
 * Hover prefetch helpers for the facet template view script.
 *
 * These hold no store state and import nothing, so that `view.js` stays focused
 * on the Interactivity API store and the logic can run under `node --test`.
 *
 * @package
 */

/**
 * Internal Dependencies
 */
import { toggleSelection, withSortByDate } from './facet-helpers.js';

/**
 * Request header that marks a facet hover prefetch. The facet-search-guard
 * edge worker reads it. It is a hint, not proof of a person: any client can
 * send it, so the worker only gives it a higher rate limit.
 */
export const PREFETCH_HEADER = 'X-PRC-Prefetch';

/**
 * Milliseconds the pointer must rest on a facet choice before it is prefetched.
 * A pointer sweep down a list then sends no requests until it stops.
 */
export const HOVER_PREFETCH_DELAY_MS = 150;

/**
 * The selection a click on a facet choice would produce, as the URL builder
 * takes it. Hovering must prefetch the URL that the click loads.
 *
 * @param {Object} state     - The store state (`selected`, `epSortByDate`)
 * @param {string} facetSlug - The facet of the hovered choice
 * @param {Object} choice    - The hovered choice (`value`, `type`)
 * @return {Object} The selection after the click
 */
export function selectionAfterClick(state, facetSlug, choice) {
	const { selected, epSortByDate } = state;
	return withSortByDate(
		{
			...selected,
			[facetSlug]: toggleSelection(
				selected?.[facetSlug],
				choice.value,
				choice.type
			),
		},
		epSortByDate
	);
}

/**
 * Fetch a page for a prefetch, with the prefetch marker header.
 *
 * The Interactivity API router cannot add a header to its own prefetch, so the
 * view script fetches the HTML and passes it to `router.actions.prefetch()`.
 *
 * @param {string}   url       The URL to prefetch.
 * @param {Function} fetchImpl The fetch function. Defaults to `window.fetch`.
 * @return {Promise<string|null>} The page HTML, or null when the request failed.
 */
export async function fetchPrefetchHtml(
	url,
	fetchImpl = (...args) => window.fetch(...args)
) {
	try {
		const response = await fetchImpl(url, {
			headers: { [PREFETCH_HEADER]: '1' },
		});
		if (200 !== response.status) {
			return null;
		}
		return await response.text();
	} catch {
		return null;
	}
}

/**
 * Whether a URL is the page already on screen. The router holds the current
 * page in its cache under its path and query, so a prefetch of it does nothing.
 *
 * @param {string} url The URL to check.
 * @return {boolean} True when the path and query match the current page.
 */
export function isCurrentPage(url) {
	const { pathname, search } = window.location;
	return pagePath(url) === pathname + search;
}

/**
 * The router cache key of a URL: its path and query.
 *
 * @param {string} url The URL.
 * @return {string} The path and query.
 */
function pagePath(url) {
	const next = new URL(url, window.location.href);
	return next.pathname + next.search;
}

/**
 * Pages the router has, or is about to have, keyed by `pagePath()`. The router
 * only sees a prefetch once its HTML arrives, so this map lets a click wait for
 * an in-flight prefetch instead of sending a second request.
 */
const pages = new Map();

/**
 * Navigate the router to a page. Waits for an in-flight prefetch of it first,
 * so the router reuses that request. Both pages are recorded as held before
 * the navigation starts, so a hover timer that fires during it sends nothing.
 *
 * @param {Object} router     The `@wordpress/interactivity-router` module.
 * @param {string} currentUrl The URL on screen before the navigation.
 * @param {string} url        The URL to navigate to.
 * @return {Promise<void>} Resolves once the router has navigated.
 */
export function navigatePage(router, currentUrl, url) {
	const path = pagePath(url);
	const prefetched = pages.get(path);
	const navigation = (async () => {
		try {
			await prefetched;
		} catch {
			// A prefetch that failed must not stop the navigation.
		}
		await router.actions.navigate(url);
	})();
	pages.set(pagePath(currentUrl), Promise.resolve());
	pages.set(path, navigation);
	return navigation;
}

/**
 * Prefetch a page into the Interactivity API router, with the marker header.
 * The current page and pages the router already has are skipped. On a failed
 * fetch the router is left alone, so a click still loads the page itself.
 *
 * @param {Object} router The `@wordpress/interactivity-router` module.
 * @param {string} url    The URL to prefetch.
 * @return {Promise<void>} Resolves once the router has the page, or the fetch failed.
 */
export function prefetchPage(router, url) {
	if (isCurrentPage(url)) {
		return Promise.resolve();
	}
	const path = pagePath(url);
	if (!pages.has(path)) {
		const prefetch = fetchPrefetchHtml(url).then((html) => {
			if (null === html) {
				if (pages.get(path) === prefetch) {
					pages.delete(path);
				}
				return;
			}
			return router.actions.prefetch(url, { html });
		});
		pages.set(path, prefetch);
	}
	return pages.get(path);
}

/**
 * Create a debouncer for hover prefetches. Only the last scheduled URL runs,
 * and only once the pointer has rested for the delay.
 *
 * @param {Function} prefetch Called with the URL once the delay passes.
 * @return {{schedule: Function, cancel: Function}} The debouncer.
 */
export function createHoverPrefetcher(prefetch) {
	let timer = null;
	const cancel = () => {
		clearTimeout(timer);
		timer = null;
	};
	return {
		schedule(url, delay = HOVER_PREFETCH_DELAY_MS) {
			cancel();
			timer = setTimeout(() => {
				timer = null;
				prefetch(url);
			}, delay);
		},
		cancel,
	};
}
