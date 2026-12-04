<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Test\Unit\Model;

use Magento\GraphQl\Model\Query\ContextExtensionInterface;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use MageOS\RedirectGraphQl\Model\RequestStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Reading the store from the GraphQL context's extension attributes, and failing when it is not there.
 *
 * The context's extension attributes are a generated interface, so this class is in the
 * magento-generated group: CI's unit and Infection jobs have no generated classes and skip it.
 *
 * @group magento-generated
 */
#[Group('magento-generated')]
class RequestStoreTest extends TestCase
{
    public function testItReturnsTheContextsStore(): void
    {
        $store = $this->createStub(Store::class);

        $this->assertSame($store, (new RequestStore())->get($this->contextWith($store)));
    }

    public function testNoStoreFailsLoudly(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('the GraphQL context has no store view');

        (new RequestStore())->get($this->contextWith(null));
    }

    public function testAStoreThatIsNotAStoreModelFailsLoudly(): void
    {
        $this->expectException(\LogicException::class);

        (new RequestStore())->get($this->contextWith($this->createStub(StoreInterface::class)));
    }

    /**
     * @param StoreInterface|null $store
     * @return ContextInterface
     */
    private function contextWith(?StoreInterface $store): ContextInterface
    {
        $extension = $this->createStub(ContextExtensionInterface::class);
        $extension->method('getStore')->willReturn($store);
        $context = $this->createStub(ContextInterface::class);
        $context->method('getExtensionAttributes')->willReturn($extension);

        return $context;
    }
}
