<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use Magento\Framework\App\Response\HttpInterface as HttpResponse;
use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-44: a response carrying our redirect is sent no-cache, also with a cacheable field
 * beside `route`; a live entity with no rule is cached as before.
 *
 * Every no-cache case here has a cacheable CMS field beside `route`, and that is the proof: a
 * typeless `route` result (our redirect, a 410's null) carries no tags in core anyway, so `route`
 * alone is no-cache with or without the plugin's `setCacheValidity(false)`, and such a case could
 * not fail. Beside a CMS page, which core tags and caches on its own, only the plugin's call can
 * make the response no-cache; the control (no rule) shows the same two fields cacheable together.
 *
 * What tells the two apart in this harness is core's tag header, not Cache-Control or the debug
 * header: a cacheable response carries the entity's tags (`cat_p_<id>`, `cms_p`) in `X-Magento-Tags`;
 * a no-cache response carries only the page cache's own `FPC` tag. Observed on this rig,
 * Cache-Control reads `no-cache` and `X-Magento-Cache-Debug` reads `MISS` on every response,
 * cacheable or not, so they are asserted only as necessary conditions. One request per test method.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac44CacheTest extends GraphQlTestCase
{
    /**
     * @return void
     */
    public function testAnAlwaysApplyRedirectBesideACacheableFieldIsSentNoCache(): void
    {
        $product = $this->product('p');
        $path    = $this->entityPath('product', (int) $product->getId());
        $this->rule(['request_path' => $path, 'target_path' => $this->prefix . 'elsewhere']);

        $response = $this->route($path, $this->besideField());

        $this->assertRouteRedirect($response, 301, $this->prefix . 'elsewhere');
        $this->assertSentNoCache($response);
    }

    /**
     * @return void
     */
    public function testANotFoundStageRedirectBesideACacheableFieldIsSentNoCache(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
        ]);

        $response = $this->route($this->prefix . 'old', $this->besideField());

        $this->assertRouteRedirect($response, 301, $this->prefix . 'new');
        $this->assertSentNoCache($response);
    }

    /**
     * A 410 answers `null` and is just as uncacheable beside a cacheable field (§6.12: every match,
     * a 410 included, calls `setCacheValidity(false)`).
     *
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testA410BesideACacheableFieldIsSentNoCache(bool $notFoundOnly): void
    {
        $path = $this->prefix . 'gone';
        if (!$notFoundOnly) {
            $path = $this->entityPath('product', (int) $this->product('p')->getId());
        }
        $this->rule([
            'request_path'   => $path,
            'target_path'    => null,
            'redirect_type'  => 410,
            'not_found_only' => $notFoundOnly,
        ]);

        $response = $this->route($path, $this->besideField());

        $this->assertNull($this->routeOf($response), 'route answers null for a 410 rule.');
        $this->assertSentNoCache($response);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function stages(): array
    {
        return ['always-apply' => [false], 'not-found-only' => [true]];
    }

    /**
     * Control: a live product with no rule for it is cached as core caches it (tagged with the
     * product), whether or not rules exist for other paths.
     *
     * @dataProvider rulesElsewhere
     * @param bool $ruleElsewhere
     * @return void
     */
    #[DataProvider('rulesElsewhere')]
    public function testALiveEntityWithNoRuleIsCachedAsBefore(bool $ruleElsewhere): void
    {
        if ($ruleElsewhere) {
            $this->rule(['request_path' => $this->prefix . 'other', 'target_path' => $this->prefix . 'x']);
            $this->rule([
                'request_path'   => $this->prefix . 'other-404',
                'target_path'    => $this->prefix . 'y',
                'not_found_only' => true,
            ]);
        }
        $product = $this->product('p');
        $path    = $this->entityPath('product', (int) $product->getId());

        $response = $this->route($path);

        $route = $this->routeOf($response);
        $this->assertSame('SimpleProduct', $route['__typename'] ?? null, 'Core answered the product.');
        $this->assertContains('cat_p_' . $product->getId(), $this->cacheTags($response), 'The product\'s tag.');
        $this->assertSame('MISS', $this->cacheDebug($response), 'Cacheable: a first request is a MISS.');
    }

    /**
     * Control for the "beside" cases: with no rule, the same two fields are cacheable together.
     *
     * @return void
     */
    public function testWithNoRuleTheFieldBesideRouteIsCacheableToo(): void
    {
        $product = $this->product('p');
        $path    = $this->entityPath('product', (int) $product->getId());

        $response = $this->route($path, $this->besideField());

        $tags = $this->cacheTags($response);
        $this->assertContains('cat_p_' . $product->getId(), $tags, 'The product\'s tag.');
        $this->assertContains('cms_p', $tags, 'The CMS field\'s tag.');
        $this->assertSame('MISS', $this->cacheDebug($response), 'Cacheable: a first request is a MISS.');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function rulesElsewhere(): array
    {
        return ['no rule at all' => [false], 'rules for other paths' => [true]];
    }

    /**
     * The page cache's debug header (`MISS` or `HIT` for a cacheable response), or ''.
     *
     * @param HttpResponse $response
     * @return string
     */
    private function cacheDebug(HttpResponse $response): string
    {
        $header = $response->getHeader('X-Magento-Cache-Debug');

        return $header ? (string) $header->getFieldValue() : '';
    }

    /**
     * The query part for a cacheable CMS page (made here).
     *
     * @return string
     */
    private function besideField(): string
    {
        $this->cmsPage($this->prefix . 'page');

        return 'cmsPage(identifier: ' . json_encode($this->prefix . 'page', JSON_UNESCAPED_SLASHES)
            . ') { title }';
    }

    /**
     * @param HttpResponse $response
     * @return void
     */
    private function assertSentNoCache(HttpResponse $response): void
    {
        $control = $this->cacheControl($response);
        $this->assertStringContainsString('no-cache', $control, 'Cache-Control: ' . $control);
        $this->assertStringNotContainsString('public', $control, 'Cache-Control: ' . $control);
        // The page cache's own `FPC` tag is added to every response it handles, cacheable or not.
        $this->assertSame(
            [],
            array_values(array_diff($this->cacheTags($response), ['FPC'])),
            'No entity tags (the CMS field beside route is cacheable by itself): not cacheable.'
        );
    }
}
