<?php

namespace Laragento\Events;

/** The money for an order has come through Modules\Payments, and its invoice is in the database. It comes once for an order */
class OrderPaid
{
    public function __construct(public readonly string $number, public readonly int $store, public readonly string $method) {}
}
