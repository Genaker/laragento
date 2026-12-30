<?php

namespace Laragento\B2B;

use App\Shop;
use Illuminate\Support\Facades\DB;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\PaymentsFound;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;

/**
 * Order now and pay later: a company has some days to pay, such as 30, and can have a credit limit. In Magento it is the method "Purchase
 * Order" with the number of the purchase order of the company. When the money has come, press the button on the page of the order in the
 * admin panel, or make its invoice in Magento: then it is paid, and its sum is free in the limit again.
 */
class PaymentTerms
{
    public function __construct(protected Buyer $buyer, protected Companies $companies, protected Shop $shop, protected Orders $orders) {}

    /** How many days the company of this visitor has; nothing is no payment terms */
    public function days(): ?int
    {
        $customer = $this->buyer->customer();
        $days = $customer ? $this->companies->ofCustomer($customer)?->payment_days : null;

        return $days === null ? null : (int) $days;
    }

    public function found(PaymentsFound $found): void
    {
        if (! isset($found->methods[PurchaseOrder::CODE])) {
            return;
        }
        $days = $this->days();
        if ($days === null) {
            unset($found->methods[PurchaseOrder::CODE]);

            return;
        }
        $company = $this->companies->ofCustomer((int) $this->buyer->customer());
        $text = __('Pay by invoice within :days days.', ['days' => $days]);
        if ($company->credit_limit !== null) {
            $text .= ' '.__('Your company can still order for :sum.', ['sum' => $this->shop->money(max(0, $company->credit_limit - $this->owed($company->id)))]);
        }
        $found->methods[PurchaseOrder::CODE]['text'] = $text;
    }

    public function placing(OrderPlacing $placing): void
    {
        if ($placing->payment !== PurchaseOrder::CODE) {
            return;
        }
        $company = $placing->cart->customer_id ? $this->companies->ofCustomer((int) $placing->cart->customer_id) : null;
        if ($company?->payment_days === null) {
            throw new ModuleException('Choose a way to pay');
        }
        // two customers of the company at the same time: the second one waits for the order of the first
        $limit = DB::table('laragento_company')->where('id', $company->id)->lockForUpdate()->value('credit_limit');
        if ($limit !== null && round($this->owed($company->id) + $placing->total, 2) > (float) $limit) {
            throw new ModuleException(__('The credit limit of your company is not enough for this order. Choose another way to pay.'));
        }
    }

    /** The history of the order says it too, so Magento shows it */
    public function placed(OrderPlaced $placed): void
    {
        if ($due = $this->due($placed->number)) {
            $this->orders->comment((int) DB::table('sales_order')->where('increment_id', $placed->number)->value('entity_id'), __('Pay until').": {$due}", isVisible: true);
        }
    }

    /** What was ordered so for the company and is not paid yet, in the base currency; also by who has left it since */
    public function owed(int $company): float
    {
        return (float) DB::table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')
            ->join('laragento_company_order as c', 'c.order_id', '=', 'o.entity_id')->where('c.company_id', $company)
            ->where('p.method', PurchaseOrder::CODE)->whereNotIn('o.state', ['canceled', 'closed'])
            ->sum(DB::raw('o.base_grand_total - coalesce(o.base_total_paid, 0)'));
    }

    /** @return string|null the day until which this order must be paid */
    public function due(string $number): ?string
    {
        $about = DB::table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')->where('o.increment_id', $number)
            ->where('p.method', PurchaseOrder::CODE)->value('p.additional_information');

        return json_decode((string) $about, true)['due'] ?? null;
    }
}
