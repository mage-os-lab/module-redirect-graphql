<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §9 Phase 3b, item 2, through GraphQL: a manual rule whose redirect_type was written as 303
 * straight into its row answers `redirect_code` 303 to the store's home page, whatever its target,
 * as the storefront does (Ac3bHandWritten303Test). The home page is `relative_url` `''` (nothing
 * after the base link URL; the lead's decision).
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac3bHandWritten303RouteTest extends GraphQlTestCase
{
    /**
     * @dataProvider targets
     * @param string $kind
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('targets')]
    public function testAHandWritten303SendsToTheHomePageWhateverTheTarget(string $kind, bool $notFoundOnly): void
    {
        $data = [
            'request_path'   => $this->prefix . 'old',
            'redirect_type'  => 301,
            'not_found_only' => $notFoundOnly,
        ];
        if ($kind === 'cms') {
            $page = $this->cmsPage($this->prefix . 'page');
            $data += [
                'target_type'      => RedirectInterface::TARGET_TYPE_CMS_PAGE,
                'target_path'      => null,
                'target_entity_id' => (int) $page->getId(),
            ];
        } else {
            $data += ['target_path' => $this->prefix . 'elsewhere'];
        }
        $rule = $this->rule($data);
        $this->writeRedirectTypeDirectly((int) $rule->getRedirectId(), 303);

        $route = $this->routeOf($this->route($this->prefix . 'old'));

        $this->assertNotNull($route, 'route answered null, not the 303.');
        $this->assertSame(303, $route['redirect_code']);
        $this->assertSame('', $route['relative_url'], 'The home page is the empty relative URL.');
        $this->assertSame('RoutableUrl', $route['__typename']);
        $this->assertNull($route['type']);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function targets(): array
    {
        return [
            'url, always-apply'      => ['url', false],
            'url, not-found-only'    => ['url', true],
            'cms page, always-apply' => ['cms', false],
            'cms page, not-found-only' => ['cms', true],
        ];
    }
}
