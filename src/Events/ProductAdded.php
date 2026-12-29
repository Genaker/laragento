<?php

namespace Laragento\Events;

use Laragento\Models\Quote;

/** A product is in the cart. $qty is how many were added now */
class ProductAdded
{
    public function __construct(
        public readonly Quote $cart,
        public readonly int $product,
        public readonly float $qty,
    ) {}
}
