# Changelog

All notable changes to this module are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
[Semantic Versioning](https://semver.org/). Releases are cut from git tags —
the tag is the source of truth for the version (composer.json carries no
hardcoded version field).

## [Unreleased]

## [1.0.0] - 2026-12-05

First release. Requires `mage-os/module-redirect` ^1.0.

### Added

- GraphQL's `route` query answers from MageOS_Redirect's rules, through its matcher, so a headless
  storefront redirects as the Luma and Hyvä storefronts do. No schema is added: `route` keeps core's
  contract.
- Always-apply rules answer before core. Not-found-only rules and the automatic product redirect answer
  after core returns `null` or throws "no such entity"; otherwise core's own answer stands.
- A match answers `redirect_code` and `relative_url` with `type` null (`RoutableUrl`). `relative_url` is
  relative to the store's base link URL when the target is on the store's host, in either scheme, and
  absolute otherwise.
- A 410 rule answers `null`; a hand-written 303 rule answers 303 with the home page (`relative_url` `''`).
- A response carrying a rule's answer (a redirect, or a 410's `null`) is never page-cached; each
  response served from a rule is counted once per request.
- A `url` with no path, an empty one, or one over 8,192 bytes (path plus query) matches no rule.
- Not covered: the deprecated `urlResolver` query.
