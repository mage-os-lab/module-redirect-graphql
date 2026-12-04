# CLAUDE.md — MageOS_RedirectGraphQl

Orientation for an AI agent or a new contributor. It points into `README.md` (for merchants and
developers) and into MageOS_Redirect's `docs/` rather than repeating them.

## What this module is, and is not

`mage-os/module-redirect-graph-ql` answers GraphQL's `route` query from MageOS_Redirect's rules, so
a headless storefront redirects as Luma and Hyvä do. It is one plugin, one small service and no
schema: `route` keeps core's contract.

It is **not** a second matcher, it has no rules, tables, config or admin of its own (those are
MageOS_Redirect's), and it does not cover the deprecated `urlResolver` query.

## How it works

One around plugin on `Magento\UrlRewriteGraphQl\Model\Resolver\Route::resolve()`
(`Plugin/RoutePlugin.php`, `etc/graphql/di.xml`):
1. Parse `url` as core does: path without the leading `/`, and the query.
2. Always-apply rules answer first.
3. Otherwise core resolves; a non-null answer is returned unchanged.
4. On `null` or `GraphQlNoSuchEntityException`, not-found-only rules (then the automatic product
   redirect) answer; otherwise core's answer stands (the `null`, or the exception rethrown).

A match answers `redirect_code` and `relative_url` with `type` null (`RoutableUrl`). 303 (a
hand-written rule; the matcher sends it home) is answered as is. `relative_url` is relative to the
store's base link URL when on that host in **either scheme** (no leading `/`; home is `''`), else
absolute; a target that would stay ambiguous once made relative (a second `/` or `\`, or a
`scheme:`-looking start) is returned absolute. A 410 rule answers `null`. Every match (410 included)
calls `CacheableQuery::setCacheValidity(false)` and is counted once through MageOS_Redirect's
`HitRecorderInterface` (not when the answer has no rule: the disabled-product redirect). A missing,
empty or path-less `url` (`?x=1`, `#f`) goes straight to core for its own answer or input error.

Why around: always-apply rules must answer before core would return a live entity, and not-found-only
rules only after core answered `null` or threw. A before or after plugin cannot make the first decision
and still skip core's work. The justification is in the plugin's PHPDoc and `etc/graphql/di.xml`.

## Design points that must not drift

- **Never match a path here.** Ask `MageOS\Redirect\Api\RedirectMatcherInterface`; the storefront
  and GraphQL must answer a path the same way. That includes the 8,192-byte request cap: it is the
  matcher's, never re-implemented here.
- **The plugin holds no state.** Request state lives in MageOS_Redirect's services, which reset
  themselves.
- **Rules match the path as given.** Core's `customUrlLocator` is deliberately not consulted.
- **Matched answers are never cacheable.** Dropping `setCacheValidity(false)` would let a redirect be
  page-cached beside cacheable fields.
- **`Model/RequestStore` is the one reader of the context's `store` extension attribute.** It reads a
  generated class (`ContextExtensionInterface`), which is why its test is in the `magento-generated`
  group and the plugin's unit tests never touch it. It fails loudly when the context has no store,
  rather than guessing a store view.
- **The plugin list is frozen.** Changing it needs the integration sandbox deleted before the next
  run (compiled interceptors hard-code plugin classes).

## Layout

| Path | What |
|---|---|
| `Plugin/RoutePlugin.php` | The one plugin: the four steps, the answer, the relative-URL rule |
| `Model/RequestStore.php` | Which store view the GraphQL request is for |
| `etc/graphql/di.xml` | Plugs `Route::resolve()` (item `mageos_redirect_route`) |
| `etc/module.xml` | Sequence: MageOS_Redirect, Magento_UrlRewriteGraphQl, Magento_GraphQlCache, Magento_StoreGraphQl |
| `Test/Unit/` | Plugin and `RequestStore` unit tests |
| `Test/Integration/Acceptance/` | AC-40 to AC-46 and the 303 route test; `Fixture/GraphQlTestCase.php` is their base |
| `Test/Integration/PluginWiringTest.php` | The plugin is an around plugin on `Route::resolve()` in the graphql area, and only there |
| `README.md` | What `route` returns for each rule type, caching, hits, turning it off |
| `CHANGELOG.md`, `SECURITY.md` | Release notes; reporting a vulnerability |

There is no `docs/` directory: MageOS_Redirect's `docs/matching.md` (rules, precedence, safety) and
`docs/extending.md` (the matcher and hit recorder) cover what this module relies on.

## Checks

From the test rig root (`/home/mark/testing`), with both modules linked as `MageOS Redirect` and
`MageOS RedirectGraphQl`:

```bash
bin/test-unit app/code/MageOS/RedirectGraphQl/Test/Unit
bin/test-integration app/code/MageOS/RedirectGraphQl/Test/Integration
bin/php-run sh -c 'cd app/code/MageOS/RedirectGraphQl && /var/www/html/vendor/bin/phpcs -q -s --standard=phpcs.xml.dist'
```

PHPStan, php-cs-fixer, the module's own PHPUnit and Infection run with the module's own tool versions
in a throwaway copy, as CI does; until `mage-os/module-redirect` is published, that copy installs it
from a path repository (the build plan's §10.1 has the recipe).

**What only CI proves:** PHP 8.5, the supported Magento legs, `setup:di:compile`, and this module's own
CI at all, which cannot resolve `mage-os/module-redirect` until that is published. The rig proves the
no-cache behaviour by cache tags only, not through a full-page-cache or Varnish layer.

## Conventions

- Injected services only; no ObjectManager, no static helpers. Every public method has PHPDoc that
  says why.
- Tests carry both `@dataProvider` and `#[DataProvider]`; integration-test properties are nullable;
  `createStub()` unless a test sets expectations; a test doubling a generated class is in the
  `magento-generated` group.
- US spelling in admin text (this module has none), British in code and docs.
- Infection thresholds (70 / 85) are never lowered to pass, and tool configs are never tuned to turn
  red green.
