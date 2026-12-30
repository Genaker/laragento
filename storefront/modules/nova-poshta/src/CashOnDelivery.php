<?php

namespace Laragento\NovaPoshta;

use Laragento\Modules\ModuleException;
use Laragento\Modules\Settings;
use Laragento\Payments\Manual;

/**
 * "Cash On Delivery" of Magento: the customer pays when the parcel comes. The order has the code "cashondelivery" that Magento knows, so its
 * admin panel works with it as usual. The name and the text are the ones of Stores > Configuration > Sales > Payment Methods.
 */
class CashOnDelivery extends Manual
{
    public const CODE = 'cashondelivery';

    public function code(): string
    {
        return self::CODE;
    }

    public function title(): string
    {
        return (string) (Settings::make()->get('payment/cashondelivery/title') ?: 'Cash On Delivery');
    }

    public function text(): string
    {
        return (string) Settings::make()->get('payment/cashondelivery/instructions');
    }

    public function fields(): array
    {
        return [];
    }

    public function read(#[\SensitiveParameter] array $details): array
    {
        return ['row' => [], 'about' => []];
    }

    /** Only with the deliveries of the config, when there are some */
    public function check(string $payment, ?string $delivery): void
    {
        $with = config('nova_poshta.cod_deliveries');
        if ($payment === self::CODE && $with && ! in_array($delivery, $with, true)) {
            throw new ModuleException(__('Cash on delivery is not for this way of delivery. Choose another way to pay.'));
        }
    }
}
