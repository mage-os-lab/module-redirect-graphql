<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Mark's "cap at 8 KiB" (R-security): a `route` `url` whose path plus query is longer than 8,192
 * bytes is not matched, even by a rule that would otherwise match it: core answers (here `null`:
 * no rewrite). Exactly 8,192 bytes still matches.
 *
 * The length is of the `url` argument as sent (path, `?` and query, without a leading slash). Two
 * shapes: the length in the path (a wildcard rule) and in the query (an exact rule that carries the
 * query to the target). One request per test method.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac43UrlLengthTest extends GraphQlTestCase
{
    private const LIMIT = 8192;

    /**
     * @dataProvider lengths
     * @param int $length
     * @param bool $matches
     * @return void
     */
    #[DataProvider('lengths')]
    public function testALongPathMatchesUpToTheLimitOnly(int $length, bool $matches): void
    {
        $this->rule(['request_path' => $this->prefix . 'big/*', 'target_path' => $this->prefix . 'new']);
        $head = $this->prefix . 'big/';
        $url  = $head . str_repeat('a', $length - \strlen($head));
        $this->assertSame($length, \strlen($url), 'The fixture URL has the intended length.');

        $response = $this->route($url);

        if ($matches) {
            $this->assertRouteRedirect($response, 301, $this->prefix . 'new');
        } else {
            $this->assertNull($this->routeOf($response), 'Over the limit: core\'s answer, no redirect.');
        }
    }

    /**
     * @dataProvider lengths
     * @param int $length
     * @param bool $matches
     * @return void
     */
    #[DataProvider('lengths')]
    public function testALongQueryMatchesUpToTheLimitOnly(int $length, bool $matches): void
    {
        $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $this->prefix . 'new']);
        $head  = $this->prefix . 'old?q=';
        $value = str_repeat('a', $length - \strlen($head));
        $this->assertSame($length, \strlen($head . $value), 'The fixture URL has the intended length.');

        $response = $this->route($head . $value);

        if ($matches) {
            $this->assertRouteRedirect($response, 301, $this->prefix . 'new?q=' . $value);
        } else {
            $this->assertNull($this->routeOf($response), 'Over the limit: core\'s answer, no redirect.');
        }
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function lengths(): array
    {
        return [
            'exactly 8,192 bytes' => [self::LIMIT, true],
            '8,193 bytes'         => [self::LIMIT + 1, false],
        ];
    }
}
