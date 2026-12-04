<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-42: a 410 rule returns `null` (`route` has no "gone"); with no rule, every core
 * answer (an entity, a url_rewrite redirect, `null`, the exception) is unchanged.
 *
 * "No rule" is run twice: with no rule at all, and with a rule elsewhere, so the matcher runs and
 * finds nothing for the path. One request per test method.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac42CoreAnswersTest extends GraphQlTestCase
{
    /**
     * @dataProvider stages
     * @param bool $notFoundOnly
     * @return void
     */
    #[DataProvider('stages')]
    public function testA410RuleAnswersNull(bool $notFoundOnly): void
    {
        $path = $this->prefix . 'gone';
        if (!$notFoundOnly) {
            // Always-apply: over a live product's URL, so core would have answered the entity.
            $path = $this->entityPath('product', (int) $this->product('p')->getId());
        }
        $this->rule([
            'request_path'   => $path,
            'target_path'    => null,
            'redirect_type'  => 410,
            'not_found_only' => $notFoundOnly,
        ]);

        $response = $this->route($path);

        $this->assertNull($this->routeOf($response), 'route answers null for a 410 rule.');
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function stages(): array
    {
        return ['always-apply' => [false], 'not-found-only' => [true]];
    }

    /**
     * @dataProvider rulesElsewhere
     * @param bool $ruleElsewhere
     * @return void
     */
    #[DataProvider('rulesElsewhere')]
    public function testALiveEntityIsCoresAnswerUnchanged(bool $ruleElsewhere): void
    {
        $this->maybeRuleElsewhere($ruleElsewhere);
        $product = $this->product('p');
        $path    = $this->entityPath('product', (int) $product->getId());

        $route = $this->routeOf($this->route($path));

        $this->assertNotNull($route);
        $this->assertSame('SimpleProduct', $route['__typename']);
        $this->assertSame($product->getSku(), $route['sku']);
        $this->assertSame(0, $route['redirect_code']);
        $this->assertSame('PRODUCT', $route['type']);
        $this->assertSame($path, $route['relative_url']);
    }

    /**
     * @dataProvider rulesElsewhere
     * @param bool $ruleElsewhere
     * @return void
     */
    #[DataProvider('rulesElsewhere')]
    public function testAUrlRewriteRedirectIsCoresAnswerUnchanged(bool $ruleElsewhere): void
    {
        $this->maybeRuleElsewhere($ruleElsewhere);
        $product = $this->product('p');
        $target  = $this->entityPath('product', (int) $product->getId());
        $this->writeRewrite($this->prefix . 'moved', $target, 301, 'product', (int) $product->getId());

        $route = $this->routeOf($this->route($this->prefix . 'moved'));

        $this->assertNotNull($route);
        $this->assertSame(301, $route['redirect_code']);
        $this->assertSame($target, $route['relative_url']);
        $this->assertSame('PRODUCT', $route['type']);
    }

    /**
     * @dataProvider rulesElsewhere
     * @param bool $ruleElsewhere
     * @return void
     */
    #[DataProvider('rulesElsewhere')]
    public function testAnUnknownPathIsCoresNull(bool $ruleElsewhere): void
    {
        $this->maybeRuleElsewhere($ruleElsewhere);

        $this->assertNull($this->routeOf($this->route($this->prefix . 'nothing-here')));
    }

    /**
     * @dataProvider rulesElsewhere
     * @param bool $ruleElsewhere
     * @return void
     */
    #[DataProvider('rulesElsewhere')]
    public function testCoresNoSuchEntityExceptionIsRethrown(bool $ruleElsewhere): void
    {
        $this->maybeRuleElsewhere($ruleElsewhere);
        $this->writeRewrite($this->prefix . 'custom', $this->prefix . 'custom-target', 0, 'custom', 0);

        $decoded = $this->decode($this->route($this->prefix . 'custom'));

        $this->assertArrayHasKey('errors', $decoded, 'core\'s exception reaches the client.');
        $this->assertStringContainsString(
            'No such entity found with matching URL key',
            (string) $decoded['errors'][0]['message']
        );
        $this->assertSame('graphql-no-such-entity', $decoded['errors'][0]['extensions']['category'] ?? null);
        $this->assertNull($decoded['data']['route'] ?? null);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function rulesElsewhere(): array
    {
        return ['no rule at all' => [false], 'a rule for another path' => [true]];
    }

    /**
     * Optionally make one rule of each stage for paths no test here asks for.
     *
     * @param bool $make
     * @return void
     */
    private function maybeRuleElsewhere(bool $make): void
    {
        if (!$make) {
            return;
        }
        $this->rule(['request_path' => $this->prefix . 'unrelated-always', 'target_path' => $this->prefix . 'x']);
        $this->rule([
            'request_path'   => $this->prefix . 'unrelated-404',
            'target_path'    => $this->prefix . 'y',
            'not_found_only' => true,
        ]);
    }
}
