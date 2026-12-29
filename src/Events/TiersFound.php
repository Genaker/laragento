<?php

namespace Laragento\Events;

/**
 * The prices for groups and quantities (tier prices) of these products are read, and a listener may add its own, such as a price for one
 * customer. The lowest price wins, as in Magento:
 *
 * $found->add($productId, qty: 1, price: 24.5);
 *
 * If a price depends on the customer, the pages with it must not be kept in a cache for everybody.
 */
class TiersFound
{
    public function __construct(
        /** @var array<int, array<string, object>> ID of the product => rows of catalog_product_entity_tier_price */
        public array $rows,
        /** @var int[] everything that was asked for */
        public readonly array $ids,
        public readonly int $group,
        public readonly int $website,
    ) {}

    /** In the base currency. For the same quantity the last one replaces the ones before it */
    public function add(int $product, float $qty, float $price): void
    {
        $this->rows[$product]["own-{$qty}"] = (object) [
            'entity_id' => $product, 'all_groups' => 0, 'customer_group_id' => $this->group, 'qty' => $qty, 'value' => $price, 'percentage_value' => null,
        ];
    }
}
