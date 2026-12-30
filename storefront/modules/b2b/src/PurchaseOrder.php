<?php

namespace Laragento\B2B;

use Laragento\Modules\ModuleException;
use Laragento\Payments\Manual;

/** "Purchase Order" of Magento: the company pays later by an invoice, see PaymentTerms. Only companies with payment terms see it */
class PurchaseOrder extends Manual
{
    public const CODE = 'purchaseorder';

    public function code(): string
    {
        return self::CODE;
    }

    public function fields(): array
    {
        // with "po-number" the checkout has this field for every way to pay
        return app(OrderDetails::class)->isOn('po-number') ? [] : ['po_number' => ['label' => 'Purchase order number']];
    }

    public function read(#[\SensitiveParameter] array $details): array
    {
        $number = is_scalar($details['po_number'] ?? null) ? trim((string) $details['po_number']) : app(OrderDetails::class)->poNumber();
        if ($number === '' || mb_strlen($number) > 32) {
            throw new ModuleException(__('Write the number of your purchase order, up to 32 letters'));
        }
        $days = app(PaymentTerms::class)->days() ?? throw new ModuleException('Choose a way to pay');

        return ['row' => ['po_number' => $number], 'about' => ['days' => $days, 'due' => now()->addDays($days)->toDateString()]];
    }
}
