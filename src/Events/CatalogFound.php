<?php

namespace Laragento\Events;

/**
 * These products and categories are about to be shown or sold, and a listener may hide some of them, such as from one customer:
 *
 * $found->hideProducts([24, 31]);
 * $found->hideCategories([4]);
 *
 * What is hidden is nowhere: not in lists, search, the menu, the filters, the prices "from", the sitemap, and it cannot be bought. If it
 * depends on the customer, the pages must not be kept in a cache for everybody.
 */
class CatalogFound
{
    /** @var array<int, true> */
    public array $hiddenProducts = [];

    /** @var array<int, true> */
    public array $hiddenCategories = [];

    public function __construct(
        /** @var int[] */
        public readonly array $products,
        /** @var int[] */
        public readonly array $categories,
        public readonly int $store,
        public readonly int $website,
    ) {}

    /** @param int[] $ids */
    public function hideProducts(array $ids): void
    {
        $this->hiddenProducts += array_fill_keys($ids, true);
    }

    /** @param int[] $ids */
    public function hideCategories(array $ids): void
    {
        $this->hiddenCategories += array_fill_keys($ids, true);
    }
}
