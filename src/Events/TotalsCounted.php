<?php

namespace Laragento\Events;

use Laragento\Models\Quote;

/**
 * The sums of a cart are counted, with the discounts and the taxes. A listener may pay a part of them with money that the shop owes
 * to the customer, such as a gift card:
 *
 * $counted->credits['gift-card'] = ['label' => 'Gift card', 'amount' => 25.0];
 *
 * The taxes stay the same. In the order it is a discount, so Magento counts its invoices and refunds from the money that is really paid.
 */
class TotalsCounted
{
    /** @var array<string, array{label: string, amount: float}> in the base currency; what is more than the total is not taken */
    public array $credits = [];

    public function __construct(
        public readonly Quote $cart,
        /** in the base currency */
        public readonly float $total,
    ) {}
}
