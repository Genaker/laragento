<?php

namespace Laragento\OneClick;

use Laragento\Payments\Manual;

/**
 * "Call to order" as a way to pay of its own, for STORE_ONE_CLICK_PAYMENT=callorder; by default the orders have "Check / Money Order" of Magento.
 * Nothing is paid and nothing is filled in. The order waits, an admin calls the customer and agrees on the rest.
 */
class CallToOrder extends Manual
{
    public const CODE = 'callorder';

    public function code(): string
    {
        return self::CODE;
    }

    public function title(): string
    {
        return (string) config('one_click.title');
    }

    public function text(): string
    {
        return 'We call you back and agree on the delivery and the payment.';
    }

    public function fields(): array
    {
        return [];
    }

    public function read(#[\SensitiveParameter] array $details): array
    {
        return ['row' => [], 'about' => []];
    }
}
