<?php

namespace App\Listeners;

use App\Jobs\SendOrderEmail;
use App\Letters;
use Laragento\Events\OrderPaid;
use Laragento\Events\OrderPlaced;

/**
 * The e-mail about an order; the settings are in Stores > Configuration > Sales Emails. An order that waits for the money has it
 * when it is paid: before that Emails::sendOrder() does nothing.
 */
class SendOrderLetter
{
    public function handle(OrderPlaced|OrderPaid $order): void
    {
        $url = url('/');
        // after the answer, so that nobody waits for the mail server
        app()->terminating(fn () => rescue(fn () => app(Letters::class)->send(new SendOrderEmail($order->number, $url))));
    }
}
