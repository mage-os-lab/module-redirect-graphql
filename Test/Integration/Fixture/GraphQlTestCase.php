<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Fixture;

use Magento\Framework\App\Response\HttpInterface as HttpResponse;
use Magento\Framework\UrlInterface;
use Magento\GraphQlCache\Controller\AbstractGraphqlCacheTest;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\UrlRewrite\Model\UrlPersistInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\Redirect\Test\Integration\Fixture\BuildsCatalog;
use MageOS\Redirect\Test\Integration\Fixture\CreatesCmsPages;
use MageOS\Redirect\Test\Integration\Fixture\CrossesRequestBoundaries;
use MageOS\Redirect\Test\Integration\Fixture\ManagesRules;
use MageOS\Redirect\Test\Integration\Fixture\PriorityRules;

/**
 * Base for the acceptance tests of `MageOS_RedirectGraphQl` (PLAN-I §6.12, AC-40 to AC-46): a GraphQL
 * `route` request goes through core's GraphQL controller, with the page-cache plugin on as core's
 * own GraphQlCache tests have it (AbstractGraphqlCacheTest), and rules are made through the main
 * module's repository (its fixture traits).
 *
 * Every concrete class declares, in its own docblock (class-level annotations are not inherited):
 * `@magentoAppArea graphql`, `@magentoAppIsolation enabled`, `@magentoDbIsolation disabled` (rules are
 * committed so their change events run; tearDown() deletes them), `@magentoCache full_page enabled`
 * and `@magentoCache mageos_redirect enabled`.
 *
 * A test method makes one GraphQL request at most: a second dispatch in one integration test
 * inherits core's request state.
 */
abstract class GraphQlTestCase extends AbstractGraphqlCacheTest
{
    use BuildsCatalog;
    use CreatesCmsPages;
    use CrossesRequestBoundaries;
    use ManagesRules;
    use PriorityRules;

    /**
     * This test's path prefix, e.g. `ac40-6578c0a1b2c3d/`.
     *
     * @var string|null
     */
    protected ?string $prefix = null;

    /**
     * Request paths of the URL rewrites this test wrote by hand.
     *
     * @var string[]|null
     */
    private ?array $rewritePaths = [];

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $short        = substr(static::class, (int) strrpos(static::class, '\\') + 1);
        $this->prefix = strtolower(substr($short, 0, 4)) . '-' . uniqid() . '/';
        $this->cleanRuleCache();
        $this->flushPageCache();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->deleteCatalog();
        $this->deleteRules();
        $this->deleteRulesUnder((string) $this->prefix);
        $this->deleteCmsPages();
        $this->deleteRewrites();
        $this->cleanRuleCache();
        $this->prefix = null;
        parent::tearDown();
    }

    /**
     * Dispatch `{ route(url: ...) { ... } <beside> }` as a GET request.
     *
     * The selection covers every shape `route` answers: the common fields, and the entities a test
     * expects core to answer with.
     *
     * @param string $url The `url` argument, as a client sends it (no leading slash needed)
     * @param string $beside More fields of the same query, e.g. a cacheable `cmsPage(...)`
     * @return HttpResponse
     */
    protected function route(string $url, string $beside = ''): HttpResponse
    {
        $argument = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $query    = '{ route(url: ' . $argument . ') {'
            . ' __typename redirect_code relative_url type'
            . ' ... on SimpleProduct { sku }'
            . ' ... on CmsPage { identifier }'
            . ' ... on CategoryTree { uid }'
            . ' } ' . $beside . ' }';

        return $this->dispatchGraphQlGETRequest(['query' => $query]);
    }

    /**
     * Dispatch one request holding `route` twice, as aliases `a` and `b`, for the same URL.
     *
     * @param string $url
     * @return HttpResponse
     */
    protected function routeTwice(string $url): HttpResponse
    {
        $argument  = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $selection = '{ __typename redirect_code relative_url type }';
        $query     = '{ a: route(url: ' . $argument . ') ' . $selection
            . ' b: route(url: ' . $argument . ') ' . $selection . ' }';

        return $this->dispatchGraphQlGETRequest(['query' => $query]);
    }

    /**
     * The store view's base link URL authority (host, with the port when it has one).
     *
     * @return string
     */
    protected function baseAuthority(): string
    {
        $base = $this->baseLinkUrl();
        $port = parse_url($base, PHP_URL_PORT);

        return (string) parse_url($base, PHP_URL_HOST) . ($port ? ':' . $port : '');
    }

    /**
     * The decoded JSON body of a GraphQL response.
     *
     * @param HttpResponse $response
     * @return array<string, mixed>
     */
    protected function decode(HttpResponse $response): array
    {
        /** @var \Magento\Framework\App\Response\Http $response */
        $decoded = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($decoded, 'The response is JSON: ' . (string) $response->getContent());

        return $decoded;
    }

    /**
     * The `route` object of a response that has no errors (null if `route` answered null).
     *
     * @param HttpResponse $response
     * @return array<string, mixed>|null
     */
    protected function routeOf(HttpResponse $response): ?array
    {
        $decoded = $this->decode($response);
        $this->assertArrayNotHasKey('errors', $decoded, 'No GraphQL errors: ' . json_encode($decoded['errors'] ?? []));
        $this->assertArrayHasKey('route', $decoded['data'] ?? [], 'The response has a route field.');

        return $decoded['data']['route'];
    }

    /**
     * Assert that `route` answered with one of our redirects.
     *
     * @param HttpResponse $response
     * @param int $code
     * @param string $relativeUrl
     * @return void
     */
    protected function assertRouteRedirect(HttpResponse $response, int $code, string $relativeUrl): void
    {
        $route = $this->routeOf($response);

        $this->assertNotNull($route, 'route answered null, not a redirect.');
        $this->assertSame($code, $route['redirect_code'], 'redirect_code.');
        $this->assertSame($relativeUrl, $route['relative_url'], 'relative_url.');
        $this->assertSame('RoutableUrl', $route['__typename'], '__typename.');
        $this->assertNull($route['type'], 'type.');
    }

    /**
     * The response's Cache-Control header, or ''.
     *
     * @param HttpResponse $response
     * @return string
     */
    protected function cacheControl(HttpResponse $response): string
    {
        $header = $response->getHeader('Cache-Control');

        return $header ? (string) $header->getFieldValue() : '';
    }

    /**
     * The response's X-Magento-Tags header, as a list ([] when it has none).
     *
     * @param HttpResponse $response
     * @return string[]
     */
    protected function cacheTags(HttpResponse $response): array
    {
        $header = $response->getHeader('X-Magento-Tags');

        return $header ? explode(',', (string) $header->getFieldValue()) : [];
    }

    /**
     * Write a URL rewrite by hand (a redirect, or an entry with no entity), through core's persistence
     * service, and remember it for tearDown().
     *
     * @param string $requestPath
     * @param string $targetPath
     * @param int $redirectType 0 for none, or 301 / 302
     * @param string $entityType
     * @param int $entityId
     * @return void
     */
    protected function writeRewrite(
        string $requestPath,
        string $targetPath,
        int $redirectType,
        string $entityType,
        int $entityId
    ): void {
        $objectManager = Bootstrap::getObjectManager();
        $rewrite       = $objectManager->create(UrlRewrite::class, ['data' => [
            UrlRewrite::ENTITY_TYPE   => $entityType,
            UrlRewrite::ENTITY_ID     => $entityId,
            UrlRewrite::REQUEST_PATH  => $requestPath,
            UrlRewrite::TARGET_PATH   => $targetPath,
            UrlRewrite::STORE_ID      => $this->defaultStoreViewId(),
            UrlRewrite::REDIRECT_TYPE => $redirectType,
        ]]);
        $objectManager->get(UrlPersistInterface::class)->replace([$rewrite]);
        $this->rewritePaths[] = $requestPath;
    }

    /**
     * Delete the URL rewrites this test wrote by hand.
     *
     * @return void
     */
    protected function deleteRewrites(): void
    {
        $persist = Bootstrap::getObjectManager()->get(UrlPersistInterface::class);
        foreach ($this->rewritePaths ?? [] as $path) {
            $persist->deleteByData([UrlRewrite::REQUEST_PATH => $path]);
        }
        $this->rewritePaths = [];
    }

    /**
     * The store view's base link URL, which relative targets are placed under (PLAN-I §6.4 step 7).
     *
     * @param int|null $storeId Null for the default store view
     * @return string
     */
    protected function baseLinkUrl(?int $storeId = null): string
    {
        $storeManager = Bootstrap::getObjectManager()->get(StoreManagerInterface::class);

        return (string) $storeManager
            ->getStore($storeId ?? $this->defaultStoreViewId())
            ->getBaseUrl(UrlInterface::URL_TYPE_LINK);
    }
}
