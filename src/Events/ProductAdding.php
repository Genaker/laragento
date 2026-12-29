<?php

namespace Laragento\Events;

use Laragento\Models\Quote;

/** Before a product goes to the cart. A ModuleException in a listener refuses, and the customer sees its text */
class ProductAdding
{
    public function __construct(
        public readonly Quote $cart,
        public readonly int $product,
        public readonly float $qty,
        public readonly array $choice,
        public readonly array $options,
    ) {}
}
