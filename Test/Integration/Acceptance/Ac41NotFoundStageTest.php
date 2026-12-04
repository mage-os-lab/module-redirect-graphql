<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;

/**
 * PLAN-I §7 AC-41, the 404 stage: an unknown path and a disabled product's URL return the
 * not-found-only rule's redirect; a live page returns core's entity unchanged; option B with the
 * switch on returns the category for the product's own URL. Also falsifies F11 and F16.
 *
 * Also §6.12 step 4's other branch: core's `GraphQlNoSuchEntityException` is answered by the 404
 * stage too. One request per test method.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac41NotFoundStageTest extends GraphQlTestCase
{
    /**
     * @return void
     */
    public function testAnUnknownPathAnswersTheNotFoundOnlyRule(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
            'redirect_type'  => 302,
        ]);

        $response = $this->route($this->prefix . 'old');

        $this->assertRouteRedirect($response, 302, $this->prefix . 'new');
    }

    /**
     * @return void
     */
    public function testADisabledProductsUrlAnswersTheNotFoundOnlyRule(): void
    {
        $product = $this->product('p', ['status' => Status::STATUS_DISABLED]);
        $path    = $this->entityPath('product', (int) $product->getId());
        $this->rule(['request_path' => $path, 'target_path' => $this->prefix . 'new', 'not_found_only' => true]);

        $response = $this->route($path);

        $this->assertRouteRedirect($response, 301, $this->prefix . 'new');
    }

    /**
     * A rewrite core answers with an exception (a non-redirect entry with no entity) is a 404 too.
     *
     * @return void
     */
    public function testAPathCoreAnswersWithAnExceptionAnswersTheNotFoundOnlyRule(): void
    {
        $this->writeRewrite($this->prefix . 'custom', $this->prefix . 'custom-target', 0, 'custom', 0);
        $this->rule([
            'request_path'   => $this->prefix . 'custom',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
        ]);

        $response = $this->route($this->prefix . 'custom');

        $this->assertRouteRedirect($response, 301, $this->prefix . 'new');
    }

    /**
     * The page exists, so a not-found-only rule over it never applies: core's entity, unchanged.
     *
     * @return void
     */
    public function testALivePageReturnsCoresEntityUnchanged(): void
    {
        $page = $this->cmsPage($this->prefix . 'live');
        $this->rule([
            'request_path'   => $this->prefix . 'live',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
        ]);

        $response = $this->route($this->prefix . 'live');

        $route = $this->routeOf($response);
        $this->assertNotNull($route);
        $this->assertSame('CmsPage', $route['__typename']);
        $this->assertSame($this->prefix . 'live', $route['identifier']);
        $this->assertSame(0, $route['redirect_code']);
        $this->assertSame('CMS_PAGE', $route['type']);
        $this->assertSame($this->entityPath('cms-page', (int) $page->getId()), $route['relative_url']);
    }

    /**
     * Option B (§6.8) with the switch on: a disabled product's own URL answers its deepest active
     * category.
     *
     * @return void
     */
    public function testOptionBWithTheSwitchOnAnswersTheCategory(): void
    {
        $this->automatic('disabled_products', '1');
        $category = $this->category('a');
        $product  = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $category->getId()],
        ]);
        $path = $this->entityPath('product', (int) $product->getId());

        $response = $this->route($path);

        $this->assertRouteRedirect($response, 301, $this->entityPath('category', (int) $category->getId()));
    }

    /**
     * Control for option B: switched off, the disabled product is a plain not-found (`null`, or core's
     * exception: F16), never a redirect.
     *
     * @return void
     */
    public function testOptionBSwitchedOffAnswersNoRedirect(): void
    {
        $this->automatic('disabled_products', '0');
        $category = $this->category('a');
        $product  = $this->product('p', [
            'status'       => Status::STATUS_DISABLED,
            'category_ids' => [(int) $category->getId()],
        ]);

        $response = $this->route($this->entityPath('product', (int) $product->getId()));

        $this->assertNull($this->decode($response)['data']['route'] ?? null, 'No route answer.');
    }
}
