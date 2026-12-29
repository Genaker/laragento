<?php

namespace Laragento\Events;

/**
 * The final prices are counted, and a listener may change them, for the pages, the cart and the order:
 *
 * Event::listen(function (PricesFound $found) { $found->prices[$id] = 10.0; });
 *
 * Only products that are sold as they are: the price of a configurable product is the lowest one of its variants. A page can be in the cache
 * for everybody of a customer group, so a price must not depend on anything else than the group and the store.
 */
class PricesFound
{
    public function __construct(
        /** @var array<int, float> ID of the product => price in the base currency */
        public array $prices,
        public readonly int $group,
        public readonly int $store,
    ) {}
}
