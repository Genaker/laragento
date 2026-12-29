<?php

namespace Laragento\Events;

use Laragento\Models\Quote;

/** Everything is checked and the order is not written yet. A ModuleException in a listener refuses: there is no order, the cart stays */
class OrderPlacing
{
    public function __construct(
        public readonly Quote $cart,
        public readonly string $email,
        public readonly array $address,
        public readonly array $billing,
        public readonly string $payment,
        public readonly ?string $delivery,
        public readonly float $total,
    ) {}
}
