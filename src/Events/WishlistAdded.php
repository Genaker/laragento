<?php

namespace Laragento\Events;

use Laragento\Models\CustomerEntity;

/** A product is in the wish list of a customer */
class WishlistAdded
{
    public function __construct(
        public readonly CustomerEntity $customer,
        public readonly int $product,
        public readonly float $qty,
    ) {}
}
