<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Plugin;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\UrlInterface;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\GraphQlCache\Model\CacheableQuery;
use Magento\Store\Model\Store;
use Magento\UrlRewriteGraphQl\Model\Resolver\Route;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\RedirectGraphQl\Model\RequestStore;

/**
 * Answers GraphQL's `route` query from MageOS_Redirect's rules, as the storefront does.
 *
 * It never matches a path itself: RedirectMatcherInterface is the one matching service, so a path
 * is answered the same way here as by the storefront router. It holds no state.
 */
class RoutePlugin
{
    /**
     * @param RedirectMatcherInterface $matcher
     * @param HitRecorderInterface $hitRecorder
     * @param CacheableQuery $cacheableQuery
     * @param RequestStore $requestStore Which store view the GraphQL request is for
     */
    public function __construct(
        private readonly RedirectMatcherInterface $matcher,
        private readonly HitRecorderInterface $hitRecorder,
        private readonly CacheableQuery $cacheableQuery,
        private readonly RequestStore $requestStore
    ) {
    }

    /**
     * Answer a redirect rule before core (always-apply) or after core finds nothing (not-found-only).
     *
     * An around plugin, because the two stages sit on either side of core's lookup: always-apply
     * rules must answer before core would return a live entity, and not-found-only rules (and the
     * automatic product redirect) only after core answered `null` or threw "no such entity". A
     * before or after plugin can't make the first decision and still skip core's work.
     *
     * Core's answer is returned unchanged when it is non-null, and is the answer again (the `null`,
     * or the exception rethrown) when no rule applies. A match answers with the rule's status code
     * and location and a null `type` (a `RoutableUrl`); a 410 rule answers `null`, as `route` has no
     * "gone". Every match marks the response uncacheable and is counted once.
     *
     * @param Route $subject
     * @param callable $proceed
     * @param Field $field
     * @param ContextInterface $context
     * @param ResolveInfo $info
     * @param mixed[]|null $value
     * @param mixed[]|null $args
     * @throws GraphQlNoSuchEntityException Core's exception, when no rule applies to it
     * @return mixed
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function aroundResolve(
        Route $subject,
        callable $proceed,
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        ?array $args = null
    ) {
        $url = $args['url'] ?? null;
        // Core's own guard (empty(trim())), so "0" reaches core's input error as it does without us.
        $parsed = \is_string($url) && !empty(trim($url)) ? $this->parseUrl($url) : null;
        if ($parsed === null) {
            // No url, or one with no path ("?x=1", "#f"): there is nothing to match, and core
            // gives its own answer or error.
            return $proceed($field, $context, $info, $value, $args);
        }

        $store = $this->requestStore->get($context);
        $storeId = (int) $store->getId();
        [$path, $query] = $parsed;

        $result = $this->matcher->match($path, $query, $storeId, RedirectMatcherInterface::STAGE_ALWAYS);
        if ($result !== null) {
            return $this->answer($result, $store);
        }

        try {
            $coreAnswer = $proceed($field, $context, $info, $value, $args);
        } catch (GraphQlNoSuchEntityException $exception) {
            $result = $this->matcher->match($path, $query, $storeId, RedirectMatcherInterface::STAGE_NOT_FOUND);
            if ($result === null) {
                throw $exception;
            }

            return $this->answer($result, $store);
        }
        if ($coreAnswer !== null) {
            return $coreAnswer;
        }
        $result = $this->matcher->match($path, $query, $storeId, RedirectMatcherInterface::STAGE_NOT_FOUND);

        return $result === null ? null : $this->answer($result, $store);
    }

    /**
     * Split `url` into the matcher's path and query exactly as core's resolver does.
     *
     * Core uses parse_url() (the whole string is the path when it can't parse) and strips leading
     * slashes unless the path is only `/`. The matcher ignores slashes either side, so the path is
     * the same one core looks up. Rules match the requested path as given: core's
     * `customUrlLocator` (which can map a path to another before core's lookup) is not consulted.
     *
     * @param string $url
     * @return string[]|null [path, query]; null when the url has no path part
     */
    private function parseUrl(string $url): ?array
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $parts = parse_url($url);
        if (!\is_array($parts)) {
            $parts = ['path' => $url];
        }
        if (!isset($parts['path'])) {
            return null;
        }
        $path = (string) $parts['path'];
        if ($path !== '/') {
            $path = ltrim($path, '/');
        }

        return [$path, (string) ($parts['query'] ?? '')];
    }

    /**
     * Turn a match into `route`'s answer, mark the response uncacheable and count it.
     *
     * @param MatchResultInterface $result
     * @param Store $store
     * @return array<string, int|string|null>|null Null for a 410 rule
     */
    private function answer(MatchResultInterface $result, Store $store): ?array
    {
        $this->cacheableQuery->setCacheValidity(false);
        $redirectId = $result->getRedirectId();
        if ($redirectId !== null) {
            $this->hitRecorder->record($redirectId, (int) $store->getId());
        }
        $location = $result->getLocation();
        if ($location === null) {
            return null;
        }

        return [
            'redirect_code' => $result->getStatusCode(),
            'relative_url' => $this->relativeTo($location, $store),
            'type' => null,
        ];
    }

    /**
     * The location relative to the store's base link URL when it is on that host, else absolute.
     *
     * The store's own host counts in either scheme: the matcher builds locations on the scheme the
     * store view is configured for (`isUrlSecure()`), and a location in the other scheme is still
     * the store. A relative answer has no leading `/` and keeps its query; the home page is `''`.
     *
     * @param string $location
     * @param Store $store
     * @return string
     */
    private function relativeTo(string $location, Store $store): string
    {
        $schemeless = $this->withoutScheme($location);
        if ($schemeless === null) {
            // Not http(s), or the pattern failed: the location can't be shown to be on the store,
            // so it stays absolute.
            return $location;
        }
        $secure = $store->isUrlSecure();
        // The configured scheme's base first (the one the matcher builds), then the other one's.
        // Bases are compared without their scheme, so a secure-only store still recognises an
        // http location on its host, and the other way round.
        foreach ([$secure, !$secure] as $useSecure) {
            $base = $this->withoutScheme(
                rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $useSecure), '/') . '/'
            );
            if ($base === null || $base === '/') {
                // The store has no usable base URL to compare with.
                continue;
            }
            if (strcasecmp($schemeless . '/', $base) === 0) {
                return '';
            }
            if (strncasecmp($schemeless, $base, \strlen($base)) !== 0) {
                continue;
            }
            $rest = substr($schemeless, \strlen($base));
            // Anything after the base that a client would read as more than a path from the base
            // (a second `/` or a `\`, which browsers treat as `/`, or a `scheme:` prefix) could
            // make a relative answer leave the store, so such a location is returned absolute.
            if ($rest !== ltrim($rest, '/\\') || preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $rest) === 1) {
                return $location;
            }

            return $rest;
        }

        return $location;
    }

    /**
     * A URL without its `http://` or `https://` prefix; null when it has neither.
     *
     * Uses preg_match() rather than preg_replace(): a failed match (`false`) is read as "not shown to be
     * http(s)", which ends in the absolute location, the safe answer. The pattern is a constant and
     * the subject a string, so no unit test can make PCRE fail here.
     *
     * @param string $url
     * @return string|null
     */
    private function withoutScheme(string $url): ?string
    {
        if (preg_match('#^https?://#i', $url, $prefix) !== 1) {
            return null;
        }

        return substr($url, \strlen($prefix[0]));
    }
}
