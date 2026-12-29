<?php

namespace Laragento\Events;

use Laragento\Models\Quote;

/** A coupon was put on the cart, or taken off: then it is null */
class CouponChanged
{
    public function __construct(
        public readonly Quote $cart,
        public readonly ?string $code,
    ) {}
}
