<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Unit\Plugin;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\GraphQlCache\Model\CacheableQuery;
use Magento\Store\Model\Store;
use Magento\UrlRewriteGraphQl\Model\Resolver\Route;
use MageOS\Redirect\Api\Data\MatchResultInterface;
use MageOS\Redirect\Api\HitRecorderInterface;
use MageOS\Redirect\Api\RedirectMatcherInterface;
use MageOS\RedirectGraphQl\Model\RequestStore;
use MageOS\RedirectGraphQl\Plugin\RoutePlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The route plugin's steps (PLAN-I §6.12): parse, always-apply stage, core, not-found stage, the
 * answer's shape, cache validity and the single hit.
 *
 * The store comes from a RequestStore double, so no generated class is needed and the class runs
 * in CI's unit and Infection jobs (RequestStoreTest covers the generated context attribute).
 */
class RoutePluginTest extends TestCase
{
    private const BASE = 'https://shop.example/';

    /**
     * The store view 7 the RequestStore double hands out; set by context().
     *
     * @var Store|null
     */
    private ?Store $store = null;

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function parsedUrls(): array
    {
        return [
            'plain path'            => ['old-page.html', 'old-page.html', ''],
            'leading slash'         => ['/old-page.html', 'old-page.html', ''],
            'query kept'            => ['/old-page.html?a=1&b=2', 'old-page.html', 'a=1&b=2'],
            'home'                  => ['/', '/', ''],
            'home with query'       => ['/?a=1', '/', 'a=1'],
            'unparseable is a path' => ['http:///x', 'http:///x', ''],
        ];
    }

    /**
     * @dataProvider parsedUrls
     * @param string $url
     * @param string $path
     * @param string $query
     * @return void
     */
    #[DataProvider('parsedUrls')]
    public function testTheUrlIsParsedAsCoreDoesAndTheStoreComesFromTheContext(
        string $url,
        string $path,
        string $query
    ): void {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())->method('match')
            ->with($path, $query, 7, RedirectMatcherInterface::STAGE_ALWAYS)
            ->willReturn($this->matchResult(1, 301, self::BASE . 'new'));

        $answer = $this->plugin($matcher)->aroundResolve(
            $this->createStub(Route::class),
            $this->neverCalled(),
            $this->createStub(Field::class),
            $this->context(),
            $this->createStub(ResolveInfo::class),
            null,
            ['url' => $url]
        );

        $this->assertSame(301, $answer['redirect_code']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function locations(): array
    {
        return [
            'same host'          => [self::BASE . 'new-page', 'new-page'],
            'query kept'         => [self::BASE . 'new?a=1', 'new?a=1'],
            'home page'          => [self::BASE, ''],
            'home without slash' => ['https://shop.example', ''],
            'host case'          => ['HTTPS://SHOP.example/new', 'new'],
            'other host'         => ['https://other.example/new', 'https://other.example/new'],
            'look-alike host'    => ['https://shop.example.evil.test/new', 'https://shop.example.evil.test/new'],
        ];
    }

    /**
     * @dataProvider locations
     * @param string $location
     * @param string $relative
     * @return void
     */
    #[DataProvider('locations')]
    public function testAMatchAnswersTheStatusCodeAndALocationRelativeToTheBaseLinkUrl(
        string $location,
        string $relative
    ): void {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($this->matchResult(5, 308, $location));

        $answer = $this->resolve($this->plugin($matcher), 'x', $this->neverCalled());

        $this->assertSame(['redirect_code' => 308, 'relative_url' => $relative, 'type' => null], $answer);
    }

    /**
     * @return array<int, array{int}>
     */
    public static function redirectCodes(): array
    {
        return [301 => [301], 302 => [302], 303 => [303], 307 => [307], 308 => [308]];
    }

    /**
     * @dataProvider redirectCodes
     * @param int $code
     * @return void
     */
    #[DataProvider('redirectCodes')]
    public function testEveryRedirectCodeIsAnsweredAsTheMatcherGaveIt(int $code): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($this->matchResult(5, $code, self::BASE));

        $answer = $this->resolve($this->plugin($matcher), 'x', $this->neverCalled());

        $this->assertSame(['redirect_code' => $code, 'relative_url' => '', 'type' => null], $answer);
    }

    public function testAnAlwaysApplyMatchNeverReachesCore(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())->method('match')->willReturn($this->matchResult(5, 301, self::BASE . 'a'));

        $this->resolve($this->plugin($matcher), 'x', $this->neverCalled());
    }

    public function testACoreAnswerIsReturnedUnchangedAndTheNotFoundStageIsNotAsked(): void
    {
        $coreAnswer = ['redirect_code' => 301, 'relative_url' => 'rewrite', 'type' => 'CMS_PAGE'];
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())->method('match')
            ->with($this->anything(), $this->anything(), $this->anything(), RedirectMatcherInterface::STAGE_ALWAYS)
            ->willReturn(null);
        $cache = $this->createMock(CacheableQuery::class);
        $cache->expects($this->never())->method('setCacheValidity');
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->never())->method('record');

        $answer = $this->resolve(
            new RoutePlugin($matcher, $recorder, $cache, $this->requestStore()),
            'x',
            static fn (): array => $coreAnswer
        );

        $this->assertSame($coreAnswer, $answer);
    }

    public function testANullFromCoreAsksTheNotFoundStageAndItsMatchAnswers(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->exactly(2))->method('match')->willReturnCallback(
            fn (string $p, string $q, int $s, string $stage): ?MatchResultInterface =>
                $stage === RedirectMatcherInterface::STAGE_NOT_FOUND
                    ? $this->matchResult(9, 302, self::BASE . 'found')
                    : null
        );

        $answer = $this->resolve($this->plugin($matcher), 'gone-page', static fn () => null);

        $this->assertSame(['redirect_code' => 302, 'relative_url' => 'found', 'type' => null], $answer);
    }

    public function testANullFromCoreStandsWhenTheNotFoundStageHasNothing(): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn(null);

        $this->assertNull($this->resolve($this->plugin($matcher), 'x', static fn () => null));
    }

    public function testCoresNoSuchEntityExceptionIsAnsweredByTheNotFoundStage(): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturnCallback(
            fn (string $p, string $q, int $s, string $stage): ?MatchResultInterface =>
                $stage === RedirectMatcherInterface::STAGE_NOT_FOUND
                    ? $this->matchResult(9, 301, self::BASE . 'cat')
                    : null
        );

        $answer = $this->resolve($this->plugin($matcher), 'x', static function (): never {
            throw new GraphQlNoSuchEntityException(__('No such entity'));
        });

        $this->assertSame(301, $answer['redirect_code']);
    }

    public function testCoresNoSuchEntityExceptionIsRethrownWhenNoRuleApplies(): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn(null);
        $exception = new GraphQlNoSuchEntityException(__('No such entity'));

        try {
            $this->resolve($this->plugin($matcher), 'x', static function () use ($exception): never {
                throw $exception;
            });
            $this->fail('The exception must be rethrown.');
        } catch (GraphQlNoSuchEntityException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function testAnyOtherCoreExceptionPropagatesWithoutAskingTheNotFoundStage(): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->once())->method('match')->willReturn(null);

        $this->expectException(GraphQlInputException::class);
        $this->resolve($this->plugin($matcher), 'x', static function (): never {
            throw new GraphQlInputException(__('bad'));
        });
    }

    public function testA410RuleAnswersNullAndIsStillCountedAndUncacheable(): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($this->matchResult(4, 410, null));
        $cache = $this->createMock(CacheableQuery::class);
        $cache->expects($this->once())->method('setCacheValidity')->with(false);
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->once())->method('record')->with(4, 7);

        $answer = $this->resolve(
            new RoutePlugin($matcher, $recorder, $cache, $this->requestStore()),
            'x',
            $this->neverCalled()
        );

        $this->assertNull($answer);
    }

    public function testAMatchIsMarkedUncacheableAndCountedOnce(): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($this->matchResult(11, 301, self::BASE . 'n'));
        $cache = $this->createMock(CacheableQuery::class);
        $cache->expects($this->once())->method('setCacheValidity')->with(false);
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->once())->method('record')->with(11, 7);

        $this->resolve(new RoutePlugin($matcher, $recorder, $cache, $this->requestStore()), 'x', $this->neverCalled());
    }

    public function testAnAnswerWithoutARuleIsUncacheableButHasNothingToCount(): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($this->matchResult(null, 301, self::BASE . 'n'));
        $cache = $this->createMock(CacheableQuery::class);
        $cache->expects($this->once())->method('setCacheValidity')->with(false);
        $recorder = $this->createMock(HitRecorderInterface::class);
        $recorder->expects($this->never())->method('record');

        $this->resolve(new RoutePlugin($matcher, $recorder, $cache, $this->requestStore()), 'x', $this->neverCalled());
    }

    /**
     * @return array<string, array{mixed[]|null}>
     */
    public static function missingUrls(): array
    {
        return [
            'no args'   => [null],
            'no url'    => [[]],
            'empty url' => [['url' => '']],
            'blank url' => [['url' => '  ']],
            'zero'      => [['url' => '0']],
            'no path: query only' => [['url' => '?x=1']],
            'no path: fragment only' => [['url' => '#f']],
        ];
    }

    /**
     * @dataProvider missingUrls
     * @param mixed[]|null $args
     * @return void
     */
    #[DataProvider('missingUrls')]
    public function testAMissingUrlGoesStraightToCoreForItsOwnInputError(?array $args): void
    {
        $matcher = $this->createMock(RedirectMatcherInterface::class);
        $matcher->expects($this->never())->method('match');

        $answer = $this->plugin($matcher)->aroundResolve(
            $this->createStub(Route::class),
            static fn () => 'core',
            $this->createStub(Field::class),
            $this->context(),
            $this->createStub(ResolveInfo::class),
            null,
            $args
        );

        $this->assertSame('core', $answer);
    }

    /**
     * @return array<string, array{string, string, string, bool, string}>
     */
    public static function storeBases(): array
    {
        $home = 'https://shop.example/';
        $plain = 'http://shop.example/';

        return [
            'secure-only store, https location'  => [$home, $home, 'https://shop.example/a?b=1', true, 'a?b=1'],
            'secure-only store, http location'   => [$home, $home, 'http://shop.example/a', true, 'a'],
            'http location, https store'         => [$home, $plain, 'http://shop.example/a', true, 'a'],
            'https location, http-configured'    => [$home, $plain, 'https://shop.example/a', false, 'a'],
            'other scheme home page'             => [$home, $plain, 'http://shop.example/', true, ''],
            'store code, same'                   => [
                'https://shop.example/en/', 'http://shop.example/en/', 'https://shop.example/en/a', true, 'a',
            ],
            'store code, other scheme'           => [
                'https://shop.example/en/', 'http://shop.example/en/', 'http://shop.example/en/a', true, 'a',
            ],
            'store code home'                    => [
                'https://shop.example/en/', 'http://shop.example/en/', 'https://shop.example/en', true, '',
            ],
            'outside the store code'             => [
                'https://shop.example/en/', 'http://shop.example/en/', 'https://shop.example/de/a', true,
                'https://shop.example/de/a',
            ],
            'other port is another host'         => [$home, $plain, 'https://shop.example:8443/a', true,
                'https://shop.example:8443/a'],
        ];
    }

    /**
     * @dataProvider storeBases
     * @param string $secureBase
     * @param string $unsecureBase
     * @param string $location
     * @param bool $isSecure
     * @param string $expected
     * @return void
     */
    #[DataProvider('storeBases')]
    public function testALocationOnTheStoresOwnHostInEitherSchemeIsRelative(
        string $secureBase,
        string $unsecureBase,
        string $location,
        bool $isSecure,
        string $expected
    ): void {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($this->matchResult(5, 301, $location));

        $answer = $this->resolve(
            $this->plugin($matcher),
            'x',
            $this->neverCalled(),
            $this->context($secureBase, $unsecureBase, $isSecure)
        );

        $this->assertSame($expected, $answer['relative_url']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dangerousLocations(): array
    {
        return [
            'backslash authority'  => ['https://shop.example/\\evil.example/x'],
            'double slash'         => ['https://shop.example//evil.example/x'],
            'slash then backslash' => ['https://shop.example//\\evil.example'],
            'scheme without slash' => ['https://shop.example/https:evil.example'],
            'javascript scheme'    => ['https://shop.example/javascript:alert(1)'],
            'other scheme'         => ['http://shop.example/https:evil.example'],
            'backslash only'       => ['https://shop.example/\\'],
        ];
    }

    /**
     * @dataProvider dangerousLocations
     * @param string $location
     * @return void
     */
    #[DataProvider('dangerousLocations')]
    public function testALocationThatCouldLeaveTheStoreWhenRelativeStaysAbsolute(string $location): void
    {
        $matcher = $this->createStub(RedirectMatcherInterface::class);
        $matcher->method('match')->willReturn($this->matchResult(5, 301, $location));

        $answer = $this->resolve($this->plugin($matcher), 'x', $this->neverCalled());

        $this->assertSame($location, $answer['relative_url']);
    }

    /**
     * @param RedirectMatcherInterface $matcher
     * @return RoutePlugin
     */
    private function plugin(RedirectMatcherInterface $matcher): RoutePlugin
    {
        return new RoutePlugin(
            $matcher,
            $this->createStub(HitRecorderInterface::class),
            $this->createStub(CacheableQuery::class),
            $this->requestStore()
        );
    }

    /**
     * A RequestStore handing out the store view context() set up (the default one if it wasn't called).
     *
     * @return RequestStore
     */
    private function requestStore(): RequestStore
    {
        $requestStore = $this->createStub(RequestStore::class);
        $requestStore->method('get')->willReturnCallback(
            fn (): Store => $this->store ?? $this->storeView(self::BASE, 'http://shop.example/', true)
        );

        return $requestStore;
    }

    /**
     * Store view 7, with the given link base URLs per scheme.
     *
     * @param string $secureBase
     * @param string $unsecureBase
     * @param bool $isSecure Whether the store view is configured for https
     * @return Store
     */
    private function storeView(string $secureBase, string $unsecureBase, bool $isSecure): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn('7');
        $store->method('isUrlSecure')->willReturn($isSecure);
        $store->method('getBaseUrl')->willReturnCallback(
            static fn (string $type, ?bool $secure = null): string => $secure ? $secureBase : $unsecureBase
        );

        return $store;
    }

    /**
     * @param RoutePlugin $plugin
     * @param string $url
     * @param callable $proceed
     * @param ContextInterface|null $context
     * @return mixed
     */
    private function resolve(RoutePlugin $plugin, string $url, callable $proceed, ?ContextInterface $context = null)
    {
        return $plugin->aroundResolve(
            $this->createStub(Route::class),
            $proceed,
            $this->createStub(Field::class),
            $context ?? $this->context(),
            $this->createStub(ResolveInfo::class),
            null,
            ['url' => $url]
        );
    }

    /**
     * A proceed that fails the test if core is asked.
     *
     * @return callable
     */
    private function neverCalled(): callable
    {
        return function (): never {
            $this->fail('Core must not resolve.');
        };
    }

    /**
     * A GraphQL context whose store is view 7, with the given link base URLs per scheme.
     *
     * @param string $secureBase
     * @param string $unsecureBase
     * @param bool $isSecure Whether the store view is configured for https
     * @return ContextInterface
     */
    private function context(
        string $secureBase = self::BASE,
        string $unsecureBase = 'http://shop.example/',
        bool $isSecure = true
    ): ContextInterface {
        $this->store = $this->storeView($secureBase, $unsecureBase, $isSecure);

        return $this->createStub(ContextInterface::class);
    }

    /**
     * @param int|null $redirectId
     * @param int $status
     * @param string|null $location
     * @return MatchResultInterface
     */
    private function matchResult(?int $redirectId, int $status, ?string $location): MatchResultInterface
    {
        $result = $this->createStub(MatchResultInterface::class);
        $result->method('getRedirectId')->willReturn($redirectId);
        $result->method('getStatusCode')->willReturn($status);
        $result->method('getLocation')->willReturn($location);

        return $result;
    }
}
