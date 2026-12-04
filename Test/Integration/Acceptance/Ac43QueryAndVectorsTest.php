<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration\Acceptance;

use Magento\Framework\Exception\InputException;
use MageOS\RedirectGraphQl\Test\Integration\Fixture\GraphQlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PLAN-I §7 AC-43: the query string follows `keep_query`; AC-11's open-redirect vectors are refused
 * through `route`.
 *
 * Vectors, as in the main module's AC-11 test, count as refused when the rule is refused at save,
 * or `route` answers nothing from us, or the answer cannot take a client off the store: a
 * `relative_url` is not allowed to start with `/` or `\` (protocol-relative), to carry a scheme
 * (`https:`, `javascript:`), or to hold a control character; an absolute one is not allowed another
 * host than the rule's own. One request per test method.
 *
 * @magentoAppArea graphql
 * @magentoAppIsolation enabled
 * @magentoDbIsolation disabled
 * @magentoCache full_page enabled
 * @magentoCache mageos_redirect enabled
 */
class Ac43QueryAndVectorsTest extends GraphQlTestCase
{
    private const EVIL_HOST = 'evil.example';

    /**
     * @return void
     */
    public function testTheQueryIsCarriedToTheTargetByDefault(): void
    {
        $this->rule(['request_path' => $this->prefix . 'path', 'target_path' => $this->prefix . 'new']);

        $response = $this->route($this->prefix . 'path?utm_source=mail');

        $this->assertRouteRedirect($response, 301, $this->prefix . 'new?utm_source=mail');
    }

    /**
     * @return void
     */
    public function testWithKeepQueryOffTheQueryIsDropped(): void
    {
        $this->setConfigEverywhere('mageos_redirect/general/keep_query', '0');
        $this->rule(['request_path' => $this->prefix . 'path', 'target_path' => $this->prefix . 'new']);

        $response = $this->route($this->prefix . 'path?utm_source=mail');

        $this->assertRouteRedirect($response, 301, $this->prefix . 'new');
    }

    /**
     * The target's own parameters win on conflict (§6.4 step 8).
     *
     * @return void
     */
    public function testTheTargetsOwnParameterWinsOnConflict(): void
    {
        $this->rule(['request_path' => $this->prefix . 'path', 'target_path' => $this->prefix . 'new?a=1']);

        $route = $this->routeOf($this->route($this->prefix . 'path?a=2&b=3'));

        $this->assertNotNull($route);
        $this->assertSame(301, $route['redirect_code']);
        parse_str((string) parse_url((string) $route['relative_url'], PHP_URL_QUERY), $query);
        $this->assertSame(['a' => '1', 'b' => '3'], $query);
    }

    /**
     * @return void
     */
    public function testAQueryRuleMatchesOnlyItsQuery(): void
    {
        $this->rule([
            'request_path'   => $this->prefix . 'list?id=7',
            'target_path'    => $this->prefix . 'item-7',
            'not_found_only' => true,
        ]);

        $response = $this->route($this->prefix . 'list?id=7');

        $this->assertRouteRedirect($response, 301, $this->prefix . 'item-7?id=7');
    }

    /**
     * Vectors arriving in the request, through a capture into a relative target.
     *
     * @dataProvider requestVectors
     * @param string $capture
     * @return void
     */
    #[DataProvider('requestVectors')]
    public function testACapturedVectorNeverLeavesTheStore(string $capture): void
    {
        try {
            $this->rule(['request_path' => $this->prefix . 'go/*', 'target_path' => '$1']);
        } catch (InputException) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertSafe($this->route($this->prefix . 'go/' . $capture));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function requestVectors(): array
    {
        $host = self::EVIL_HOST;

        return [
            '//host'        => ['//' . $host . '/x'],
            '/\host'        => ['/\\' . $host . '/x'],
            '%2F%2Fhost'    => ['%2F%2F' . $host . '/x'],
            '%5Chost'       => ['%5C' . $host . '/x'],
            '%5C%5Chost'    => ['%5C%5C' . $host . '/x'],
            'CR/LF'         => ['x%0D%0ALocation:%20http://' . $host . '/'],
            'NUL'           => ['x%00' . $host],
            'tab'           => ['x%09' . $host],
            'javascript:'   => ['javascript:alert(1)'],
            'absolute URL'  => ['https://' . $host . '/x'],
            'encoded http:' => ['https%3A%2F%2F' . $host . '/x'],
        ];
    }

    /**
     * Vectors written into the target itself.
     *
     * @dataProvider targetVectors
     * @param string $target
     * @return void
     */
    #[DataProvider('targetVectors')]
    public function testAVectorInTheTargetNeverLeavesTheStore(string $target): void
    {
        $target = str_replace('{host}', $this->baseAuthority(), $target);
        try {
            $this->rule(['request_path' => $this->prefix . 'old', 'target_path' => $target]);
        } catch (InputException) {
            $this->addToAssertionCount(1);
            return;
        }

        $this->assertSafe($this->route($this->prefix . 'old'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function targetVectors(): array
    {
        $host = self::EVIL_HOST;

        return [
            '//host'      => ['//' . $host . '/x'],
            '/\host'      => ['/\\' . $host . '/x'],
            '\\\\host'    => ['\\\\' . $host . '/x'],
            '%2F%2Fhost'  => ['%2F%2F' . $host . '/x'],
            '%5Chost'     => ['%5C' . $host . '/x'],
            'CR/LF'       => ["x\r\nLocation: http://" . $host . '/'],
            'control'     => ["x\x07" . $host],
            'javascript:' => ['javascript:alert(1)'],
            'data:'       => ['data:text/html,<script>alert(1)</script>'],
            // R-security M1: an own-host absolute target whose path smuggles another host.
            // `{host}` is the store's base host (and port), filled in by the test.
            'own host, /\host'     => ['https://{host}/\\' . $host . '/x'],
            'own host, https:host' => ['https://{host}/https:' . $host],
        ];
    }

    /**
     * Refused (nothing from us), or an answer that cannot take a client off the store.
     *
     * @param \Magento\Framework\App\Response\HttpInterface $response
     * @return void
     */
    private function assertSafe(\Magento\Framework\App\Response\HttpInterface $response): void
    {
        $decoded = $this->decode($response);
        $route   = $decoded['data']['route'] ?? null;
        if ($route === null || $route['__typename'] !== 'RoutableUrl') {
            $this->addToAssertionCount(1);
            return;
        }
        $relative = (string) $route['relative_url'];

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $relative, 'A control character.');
        $this->assertStringStartsNotWith('/', $relative, 'Protocol-relative or root-relative.');
        $this->assertStringStartsNotWith('\\', $relative, 'Backslash-relative.');
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $relative) === 1) {
            // An absolute answer is acceptable only as http(s) on the store's own host.
            $this->assertMatchesRegularExpression('#^https?://#i', $relative, 'A scheme other than http(s).');
            $this->assertSame(
                strtolower((string) parse_url($this->baseLinkUrl(), PHP_URL_HOST)),
                strtolower((string) parse_url($relative, PHP_URL_HOST)),
                'An absolute relative_url must be on the store\'s host.'
            );
        }
        $this->assertNotSame(
            self::EVIL_HOST,
            parse_url($relative, PHP_URL_HOST),
            'relative_url names another host.'
        );
    }
}
