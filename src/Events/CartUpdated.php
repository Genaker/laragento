<?php

namespace Laragento\Events;

use Laragento\Models\Quote;

/** The quantity in a line of the cart is another one, 0 when it was removed */
class CartUpdated
{
    public function __construct(
        public readonly Quote $cart,
        public readonly int $product,
        public readonly float $qty,
    ) {}
}
