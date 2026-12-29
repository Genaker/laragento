<?php

namespace MyShop\Pickup;

use Laragento\Events\OrderPlaced;
use Laragento\Modules\Orders;
use Psr\Log\LoggerInterface;

class TellTheShop
{
    public function __construct(private Orders $orders, private LoggerInterface $log) {}

    public function handle(OrderPlaced $event): void
    {
        $order = $this->orders->find($event->number);
        if ($order && $order['shipping_method'] === AddPickup::TITLE) {
            $this->log->info("{$order['name']} picks up the order {$event->number}");
        }
    }
}
