<?php

namespace Laragento\Events;

/**
 * A new order is in the database. A usual event of Laravel, for an e-mail, a CRM or a warehouse:
 *
 * Event::listen(function (OrderPlaced $event) { $order = Orders::make()->find($event->number); });
 *
 * It comes once for an order, also when the request was repeated. When Magento makes the order, there is no event.
 */
class OrderPlaced
{
    public function __construct(public readonly string $number, public readonly int $store) {}
}
