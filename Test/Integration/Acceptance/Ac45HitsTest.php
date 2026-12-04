<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use MageOS\Redirect\Api\Data\RedirectInterface;
use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-45: a GraphQL redirect is counted once (the rule's hits go up by exactly 1).
 *
 * Both stages, and a control: when core answers a live entity and the not-found-only rule over it
 * never applies, nothing is counted. One request per test method.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac45HitsTest extends GraphQlTestCase
{
    /**
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testARedirectIsCountedOnce(bool $notFoundOnly): void
    {
        $rule = $this->rule([
            'request_path'   => $this->prefix . 'old',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => $notFoundOnly,
        ]);
        $this->assertSame(0, $this->hits($rule), 'The rule starts with no hits.');

        $response = $this->route($this->prefix . 'old');

        $this->assertRouteRedirect($response, 301, $this->prefix . 'new');
        $this->assertSame(1, $this->hits($rule), 'Counted exactly once.');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function stages(): array
    {
        return ['always-apply' => [false], 'not-found-only' => [true]];
    }

    /**
     * @return void
     */
    public function testAHandWritten303IsCountedOnce(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);
        $this->writeRedirectTypeDirectly((int) $rule->getRedirectId(), 303);

        $response = $this->route($this->prefix . 'old');

        $this->assertSame(303, $this->routeOf($response)['redirect_code'] ?? null);
        $this->assertSame(1, $this->hits($rule), 'Counted exactly once.');
    }

    /**
     * A 410 answers `null` but is a match all the same: counted once (§6.12).
     *
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testA410IsCountedOnce(bool $notFoundOnly): void
    {
        $path = $this->prefix . 'gone';
        if (!$notFoundOnly) {
            $path = $this->entityPath('product', (int) $this->product('p')->getId());
        }
        $rule = $this->rule([
            'request_path'   => $path,
            'target_path'    => null,
            'redirect_type'  => 410,
            'not_found_only' => $notFoundOnly,
        ]);

        $response = $this->route($path);

        $this->assertNull($this->routeOf($response), 'route answers null for a 410 rule.');
        $this->assertSame(1, $this->hits($rule), 'Counted exactly once.');
    }

    /**
     * Two `route` fields for the same URL in one request are one served response: one hit
     * (R-security M2).
     *
     * @return void
     */
    public function testTwoAliasesForTheSameUrlInOneRequestCountOnce(): void
    {
        $rule = $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);

        $decoded = $this->decode($this->routeTwice($this->prefix . 'old'));

        $this->assertArrayNotHasKey('errors', $decoded);
        foreach (['a', 'b'] as $alias) {
            $this->assertSame(301, $decoded['data'][$alias]['redirect_code'] ?? null, 'Alias ' . $alias);
            $this->assertSame($this->prefix . 'new', $decoded['data'][$alias]['relative_url'] ?? null);
        }
        $this->assertSame(1, $this->hits($rule), 'Two aliases, one request: counted exactly once.');
    }

    /**
     * @return void
     */
    public function testARuleThatDoesNotApplyIsNotCounted(): void
    {
        $page = $this->cmsPage($this->prefix . 'live');
        $rule = $this->rule([
            'request_path'   => $this->prefix . 'live',
            'target_path'    => $this->prefix . 'new',
            'not_found_only' => true,
        ]);

        $response = $this->route($this->prefix . 'live');

        $this->assertSame('CmsPage', $this->routeOf($response)['__typename'] ?? null);
        $this->assertSame(0, $this->hits($rule), 'Core answered the live page: no hit.');
        $this->assertNotNull($page->getId());
    }

    /**
     * The rule's total hits as the repository reads them now.
     *
     * @param RedirectInterface $rule
     * @return int
     */
    private function hits(RedirectInterface $rule): int
    {
        return (int) $this->rules()->getById((int) $rule->getRedirectId())->getHits();
    }
}
