<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Integration;

use Magento\Framework\Interception\DefinitionInterface;
use Magento\Framework\Interception\PluginListInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\UrlRewriteGraphQl\Model\Resolver\Route;
use PHPUnit\Framework\TestCase;

/**
 * The route plugin is an around plugin on Route::resolve() in the graphql area (PLAN-I §6.12), and
 * only there.
 *
 * @magentoAppArea graphql
 */
class PluginWiringTest extends TestCase
{
    /**
     * @return void
     */
    public function testTheRoutePluginWrapsResolve(): void
    {
        $next = Bootstrap::getObjectManager()->get(PluginListInterface::class)->getNext(Route::class, 'resolve');

        $this->assertSame('mageos_redirect_route', $next[DefinitionInterface::LISTENER_AROUND] ?? null);
    }
}
