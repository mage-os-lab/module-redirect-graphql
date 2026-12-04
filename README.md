# MageOS_RedirectGraphQl

Makes GraphQL's `route` query answer the redirect rules of
`MageOS_Redirect` (`mage-os/module-redirect`) the way the storefront does, so a headless storefront
redirects as Luma and Hyvä do. It adds no schema: `route` keeps core's contract.

## Install

```bash
composer require mage-os/module-redirect-graph-ql
bin/magento module:enable MageOS_RedirectGraphQl
bin/magento setup:upgrade
```

## What it does

A plugin on `Magento\UrlRewriteGraphQl\Model\Resolver\Route::resolve()` asks
`MageOS\Redirect\Api\RedirectMatcherInterface`, the same service the storefront router uses:

1. Rules that apply whether or not the page exists answer first.
2. Otherwise core resolves, and a live entity or a core `url_rewrite` redirect is returned unchanged.
3. When core answers `null` or throws "no such entity" (a disabled product, an unknown path), the
   rules that apply only when a page is not found answer, then the automatic product redirect.
4. If nothing applies, core's own answer stands: the `null`, or the exception.

Rules match the requested path as given. Core's `customUrlLocator` is not consulted. A `url` with no
path (`?x=1`, `#f`), or an empty one, goes to core untouched.

A redirect comes back as a `RoutableUrl` (`type` null):

| Field | Value |
| --- | --- |
| `redirect_code` | The rule's status code: 301, 302, 307 or 308 (303 for a hand-written rule, below) |
| `relative_url` | The target relative to the store's base link URL when it is on that host (no leading `/`, query kept; the home page is an empty string); otherwise the absolute URL |

### The store's own host, in either scheme

A target on the store's own host counts as the store whichever scheme it carries: the store view's
secure and unsecure link base URLs (store code included) both count. A target that would stay
ambiguous when made relative (a second `/` or a `\` after the base, or text that looks like a
`scheme:`) is returned absolute.

### 410 and 303

- **410 (gone):** `route` has no "gone", so a 410 rule answers `null`. To the client that looks the
  same as "no such page". The request is still counted.
- **303:** only a rule written into the database by hand can hold 303. The matcher sends such a rule's
  visitors to the store's home page, so `route` answers `redirect_code` 303 with `relative_url` `''`,
  which means the home page. Clients that only know 301 and 302 should treat any non-zero code as a
  redirect.

### Caching

A response that carries a rule's answer (a redirect, or a 410's `null`) is marked uncacheable, also
when another cacheable field sits beside `route`. The cost: **a matched URL is never page-cached, so
every request for it reaches the origin.** A live entity with no rule is cached as before.

### Hit counts

Each response served from a rule (a 410 included) is counted through `HitRecorderInterface`, subject to
the store's count-hits setting. Several `route` aliases for the same URL in one request are counted
once (the recorder de-duplicates per request). The automatic redirect for a disabled product serves no
rule, so it is not counted, as on the storefront.

### Very long URLs

A `url` whose path plus query is longer than 8,192 bytes matches no rule, as on the storefront
(MageOS_Redirect's `docs/matching.md`); `route` then answers as core does.

## Cost

For a store with no always-apply rules, a `route` request on a live entity adds no queries to the
redirect module's tables. Core's lookups are unchanged.

## Not covered

The deprecated `urlResolver` query is not covered. Use `route`.

## Turning it off, and extending it

- **Off:** disable the plugin in your project's `etc/graphql/di.xml`:

  ```xml
  <type name="Magento\UrlRewriteGraphQl\Model\Resolver\Route">
      <plugin name="mageos_redirect_route" disabled="true"/>
  </type>
  ```

- **Extending:** change the answers by a DI preference on
  `MageOS\Redirect\Api\RedirectMatcherInterface`; the storefront then follows too. Don't plug this
  plugin.
- **Plugin order:** the order relative to other plugins on `Route::resolve()` isn't guaranteed.

## Requirements

`mage-os/module-redirect` and Magento's GraphQL, GraphQL cache, Store GraphQL (it declares the
`store` attribute of the GraphQL context) and URL rewrite GraphQL modules.
