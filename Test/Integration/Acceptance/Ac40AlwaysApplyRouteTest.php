<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-40: `route` for an always-apply rule over a live product URL returns `redirect_code`
 * 301, the target as `relative_url` and `__typename` `RoutableUrl`; an absolute target on another
 * host comes back absolute.
 *
 * Also the other redirect types (§6.4 step 9) and an entity target. One request per test method.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac40AlwaysApplyRouteTest extends GraphQlTestCase
{
    /**
     * @dataProvider codes
     * @param int $code
     * @return void
     */
    #[DataProvider('codes')]
    public function testAnAlwaysApplyRuleOverALiveProductUrlAnswersTheRedirect(int $code): void
    {
        $product = $this->product('p');
        $path    = $this->entityPath('product', (int) $product->getId());
        $this->rule(['request_path' => $path, 'target_path' => $this->prefix . 'elsewhere', 'redirect_type' => $code]);

        $response = $this->route($path);

        $this->assertRouteRedirect($response, $code, $this->prefix . 'elsewhere');
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function codes(): array
    {
        return ['301' => [301], '302' => [302], '307' => [307], '308' => [308]];
    }

    /**
     * @return void
     */
    public function testAnAbsoluteTargetOnAnotherHostComesBackAbsolute(): void
    {
        $product = $this->product('p');
        $path    = $this->entityPath('product', (int) $product->getId());
        $this->rule(['request_path' => $path, 'target_path' => 'https://other.example/new/page']);

        $response = $this->route($path);

        $this->assertRouteRedirect($response, 301, 'https://other.example/new/page');
    }

    /**
     * Mark: "treat as relative". An absolute target on the store's own host, in the other scheme
     * (http for https and the reverse), comes back as a relative `relative_url`.
     *
     * @return void
     */
    public function testATargetOnTheStoresOwnHostWithTheOtherSchemeComesBackRelative(): void
    {
        $base = $this->baseLinkUrl();
        $this->assertMatchesRegularExpression('#^https?://#', $base);
        $other = str_starts_with($base, 'https://')
            ? 'http://' . substr($base, \strlen('https://'))
            : 'https://' . substr($base, \strlen('http://'));
        $this->rule([
            'request_path' => $this->prefix . 'old',
            'target_path'  => $other . $this->prefix . 'landing',
        ]);

        $response = $this->route($this->prefix . 'old');

        $this->assertRouteRedirect($response, 301, $this->prefix . 'landing');
    }

    /**
     * An entity target is placed as its own URL, relative to the base link URL.
     *
     * @return void
     */
    public function testACmsPageTargetAnswersThePagesRelativeUrl(): void
    {
        $page = $this->cmsPage($this->prefix . 'landing');
        $this->rule([
            'request_path'     => $this->prefix . 'old',
            'target_type'      => RedirectInterface::TARGET_TYPE_CMS_PAGE,
            'target_path'      => null,
            'target_entity_id' => (int) $page->getId(),
        ]);

        $response = $this->route($this->prefix . 'old');

        $this->assertRouteRedirect($response, 301, $this->entityPath('cms-page', (int) $page->getId()));
    }

    /**
     * A leading slash in the `url` argument is ignored, as core ignores it.
     *
     * @return void
     */
    public function testALeadingSlashInTheUrlArgumentStillMatches(): void
    {
        $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);

        $response = $this->route('/' . $this->prefix . 'old');

        $this->assertRouteRedirect($response, 301, $this->prefix . 'new');
    }
}
