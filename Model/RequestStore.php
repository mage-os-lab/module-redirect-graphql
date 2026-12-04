<?php

declare(strict_types=1);

namespace MageOS\RedirectGraphQl\Model;

use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Store\Model\Store;

/**
 * Which store view a GraphQL request is for.
 *
 * The store is an extension attribute of the GraphQL context (declared by Magento_StoreGraphQl),
 * and reading it goes through `ContextExtensionInterface`, a class Magento generates. This service
 * is the one place that reads it, so the route plugin and its unit tests never touch a generated
 * class: CI's unit and Infection runs have none, so only this class's own small test (in the
 * `magento-generated` group) needs it.
 */
class RequestStore
{
    /**
     * The store view the request is for.
     *
     * Fails rather than guessing: a request with no store, or one that isn't a store model, would
     * make the plugin match and count rules for the wrong store view.
     *
     * @param ContextInterface $context
     * @throws \LogicException The context has no store
     * @return Store
     */
    public function get(ContextInterface $context): Store
    {
        $store = $context->getExtensionAttributes()->getStore();
        if (!$store instanceof Store) {
            throw new \LogicException(
                'MageOS_RedirectGraphQl: the GraphQL context has no store view; is Magento_StoreGraphQl enabled?'
            );
        }

        return $store;
    }
}
