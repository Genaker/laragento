<?php

namespace Laragento\Events;

/** An order was canceled here: nobody paid for it in time, or Orders::cancel() was called */
class OrderCanceled
{
    public function __construct(public readonly string $number, public readonly int $store) {}
}
