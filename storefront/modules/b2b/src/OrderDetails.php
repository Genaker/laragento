<?php

namespace Laragento\B2B;

use App\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;

/**
 * What a company writes into its order: "po-number", the number in its own system, and "delivery-date", the day when it wants the products. Both can be
 * empty. They come with the form of the checkout, or in the API, as po_number and delivery_date. The number is in the field of Magento
 * for it, and both are in the history of the order, so Magento shows them too.
 */
class OrderDetails
{
    /** As the column of Magento */
    public const LONGEST_NUMBER = 32;

    public function __construct(protected Request $request, protected Orders $orders) {}

    public function isOn(string $feature): bool
    {
        return app(Features::class)->isOn($feature);
    }

    /** The first day that can be chosen */
    public function earliest(): string
    {
        return now()->addDays(config('b2b.delivery_days'))->toDateString();
    }

    public function placing(OrderPlacing $placing): void
    {
        if (mb_strlen($this->poNumber()) > self::LONGEST_NUMBER) {
            throw new ModuleException(__('The number of your purchase order can have up to :count letters', ['count' => self::LONGEST_NUMBER]));
        }
        $date = $this->deliveryDate();
        if ($date !== '' && $placing->delivery !== null && (! Carbon::canBeCreatedFromFormat($date, 'Y-m-d') || $date < $this->earliest())) {
            throw new ModuleException(__('The day of delivery can be from :date', ['date' => $this->earliest()]));
        }
    }

    public function placed(OrderPlaced $placed): void
    {
        $order = DB::table('sales_order')->where('increment_id', $placed->number)->first(['entity_id', 'is_virtual']);
        if (! $order) {
            return;
        }
        if (($number = $this->poNumber()) !== '') {
            DB::table('sales_order_payment')->where('parent_id', $order->entity_id)->update(['po_number' => $number]);
            $this->orders->comment((int) $order->entity_id, __('Purchase order number').": {$number}", isVisible: true);
        }
        if (! $order->is_virtual && ($date = $this->deliveryDate()) !== '') {
            DB::table('laragento_order_detail')->insertOrIgnore(['number' => $placed->number, 'delivery_date' => $date]);
            $this->orders->comment((int) $order->entity_id, __('Wanted day of delivery').": {$date}", isVisible: true);
        }
    }

    /** @return array<string, string> name => value of what this order has */
    public function of(string $number): array
    {
        $po = DB::table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')->where('o.increment_id', $number)->value('p.po_number');

        return array_filter([__('Purchase order number') => $po, __('Wanted day of delivery') => DB::table('laragento_order_detail')->where('number', $number)->value('delivery_date')]);
    }

    public function poNumber(): string
    {
        return $this->isOn('po-number') ? $this->text('po_number') : '';
    }

    protected function deliveryDate(): string
    {
        return $this->isOn('delivery-date') ? $this->text('delivery_date') : '';
    }

    protected function text(string $field): string
    {
        $value = $this->request->input($field);

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
