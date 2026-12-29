<?php

namespace App\Listeners;

use App\Jobs\SendDocumentEmail;
use App\Jobs\SendOrderEmail;
use App\Letters;
use Laragento\Events\OrderPaid;
use Laragento\Events\OrderPlaced;
use Laragento\Modules\Orders;

/**
 * The e-mail about an order; the settings are in Stores > Configuration > Sales Emails. An order that waits for the money has it
 * when it is paid: before that Emails::sendOrder() does nothing. After a payment there is the e-mail about the invoice too, as in Magento.
 */
class SendOrderLetter
{
    public function handle(OrderPlaced|OrderPaid $order): void
    {
        $url = url('/');
        // after the answer, so that nobody waits for the mail server
        app()->terminating(fn () => rescue(fn () => app(Letters::class)->send(new SendOrderEmail($order->number, $url))));
        if ($order instanceof OrderPaid) {
            app()->terminating(fn () => rescue(fn () => array_map(
                fn (array $invoice) => app(Letters::class)->send(new SendDocumentEmail('invoice', $invoice['number'], $url)),
                Orders::make()->get($order->number, ['invoices'])['invoices'] ?? []
            )));
        }
    }
}
