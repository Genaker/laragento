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
        /** @var array<string, array{label: string, amount: float, own: float}> what TotalsCounted has given, and own is in the currency of the order */
        public readonly array $credits = [],
        /** of the products, as it is counted now and in the base currency; the one in the cart can be from yesterday */
        public readonly float $subtotal = 0.0,
    ) {}
}
