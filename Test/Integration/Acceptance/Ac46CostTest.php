<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\Redirect\Test\Integration\Fixture\QueryLog;
use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;

/**
 * PLAN-I §7 AC-46: a store with no always-apply rules adds 0 queries to a `route` request for a live
 * entity.
 *
 * As the main module's AC-18 measures the router: the store has a not-found-only rule (so it has
 * rules, just no always-apply ones), its "any rules?" flags are warmed by a matcher call and the
 * request-scoped state is reset (a long-lived process between requests), then the one `route`
 * request runs under the connection's profiler. Statements naming the module's tables are the
 * ones counted, which is the main module's AC-18 method: an unrelated core query (a config read, a
 * store lookup) the plugin might add would not show here. Those are what the plugin could add of
 * its own. The "Redirect Rules" cache type is enabled
 * (the docblock), or the flags would be read from the database every time.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac46CostTest extends GraphQlTestCase
{
    /**
     * @return void
     */
    public function testALiveEntityCostsNoQueryOnTheModulesTablesInAStoreWithNoAlwaysApplyRules(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
        ]);
        $product = $this->product('p');
        $path    = $this->entityPath('product', (int) $product->getId());
        $this->assertNull(
            $this->matcher()->match(
                $this->prefix . 'warm-up',
                '',
                $this->defaultStoreViewId(),
                RedirectMatcherInterface::STAGE_ALWAYS
            ),
            'Warm-up: the store has no always-apply rule for the path.'
        );
        $this->endRequest();

        $response = null;
        $queries  = QueryLog::of(function () use ($path, &$response): void {
            $response = $this->route($path);
        });

        $route = $this->routeOf($response);
        $this->assertSame('SimpleProduct', $route['__typename'] ?? null, 'Core answered the live product.');
        $redirectTables = $queries->onRedirectTables();
        $this->assertSame(
            [],
            $redirectTables->all(),
            'The plugin touched the module\'s tables:' . $redirectTables->describe()
        );
    }

    /**
     * @return RedirectMatcherInterface
     */
    private function matcher(): RedirectMatcherInterface
    {
        return $this->objectManager->get(RedirectMatcherInterface::class);
    }
}
