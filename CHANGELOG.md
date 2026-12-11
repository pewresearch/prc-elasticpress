# @prc/elasticpress

## 2.2.4

### Patch Changes

- 997aaa7: The facets context provider now adds a `no-posts` class on the initial server render when a query has zero results, so `.hide-if__no-publications` content is hidden on empty pages. The class is not updated on client-side facet changes, so people can still clear their facets.
- Updated dependencies [c4ed0fa]
    - @prc/components@1.3.5

## 2.0.3

### Patch Changes

- 1d96db5: These plugins now require the renamed PRC Shared plugin, `prc-shared`, instead of `prc-scripts`.
