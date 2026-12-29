<?php

namespace MyShop\Pickup;

use Laragento\Events\DeliveryFound;

/** One more way of delivery at the checkout and in the API; the order in Magento has its code */
class AddPickup
{
    public const TITLE = 'Pick up in the shop';

    public function handle(DeliveryFound $found): void
    {
        $found->methods['pickup_shop'] = ['code' => 'pickup_shop', 'title' => self::TITLE, 'price' => (float) config('pickup.price')];
    }
}
