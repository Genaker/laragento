<?php

namespace Laragento\Events;

/**
 * The prices for groups and quantities (tier prices) of these products are read, and a listener may add its own, such as a price for one
 * customer. The lowest price wins, as in Magento:
 *
 * $found->add($productId, qty: 1, price: 24.5);
 * $found->add($productId, qty: 10, percent: 15);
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

    /** @param float|null $price in the base currency, or @param float|null $percent of the usual price is taken off */
    public function add(int $product, float $qty, ?float $price = null, ?float $percent = null): void
    {
        $this->rows[$product]['own-'.count($this->rows[$product] ?? [])] = (object) [
            'entity_id' => $product, 'all_groups' => 0, 'customer_group_id' => $this->group, 'qty' => $qty, 'value' => $price ?? 0, 'percentage_value' => $percent,
        ];
    }
}
