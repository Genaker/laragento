<?php

namespace Laragento\Events;

/**
 * The ways of delivery for a cart. A listener may add, change or remove them:
 *
 * $found->methods['post_office'] = ['code' => 'post_office', 'title' => 'Post office', 'price' => 3.5];
 */
class DeliveryFound
{
    public function __construct(
        /** @var array<string, array{code: string, title: string, price: float}> the prices are in the base currency */
        public array $methods,
        /** @var array 'lines' of 'qty', 'row', 'weight', 'is_virtual'; 'subtotal', 'with_discount', 'qty' */
        public readonly array $cart,
        public readonly array $address,
        public readonly int $store,
    ) {}
}
