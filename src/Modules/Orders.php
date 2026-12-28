<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/** "My Orders" of a customer. New orders: see Checkout. */
class Orders extends Module
{
    /**
     * @return array{items: array, total: int, page: int, pages: int}
     */
    public static function ofCustomer(CustomerEntity $customer, int $page = 1, int $perPage = 10): array
    {
        if ($perPage < 1 || $perPage > 100) {
            throw new ModuleException('A page has from 1 to 100 orders');
        }
        $query = static::table('sales_order')->where('customer_id', $customer->entity_id);
        $total = $query->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $rows = $query->orderByDesc('created_at')->orderByDesc('entity_id')->forPage($page, $perPage)->get();
        $statuses = static::statuses($rows->pluck('status')->all());

        return [
            'items' => $rows->map(fn ($row) => static::short($row, $statuses))->all(),
            'total' => $total, 'page' => $page, 'pages' => $pages,
        ];
    }

    /** One order with its products, sums and addresses; null when it is not of this customer */
    public static function get(CustomerEntity $customer, string $number): ?array
    {
        $row = static::table('sales_order')->where('customer_id', $customer->entity_id)->where('increment_id', $number)->first();
        if (! $row) {
            return null;
        }
        $addresses = static::table('sales_order_address')->where('parent_id', $row->entity_id)->get()->keyBy('address_type');
        $address = fn (string $type) => isset($addresses[$type]) ? [
            'name' => trim("{$addresses[$type]->firstname} {$addresses[$type]->lastname}"),
            'street' => $addresses[$type]->street, 'city' => $addresses[$type]->city, 'region' => $addresses[$type]->region,
            'postcode' => $addresses[$type]->postcode, 'country' => $addresses[$type]->country_id, 'phone' => $addresses[$type]->telephone,
        ] : null;

        return static::short($row, static::statuses([$row->status])) + [
            'items' => static::table('sales_order_item')->where('order_id', $row->entity_id)->whereNull('parent_item_id')
                ->orderBy('item_id')->get()->map(fn ($item) => [
                    'sku' => $item->sku, 'name' => $item->name, 'qty' => (float) $item->qty_ordered,
                    'price' => (float) $item->price, 'total' => (float) $item->row_total,
                ])->all(),
            'subtotal' => (float) $row->subtotal, 'shipping' => (float) $row->shipping_amount,
            'discount' => (float) $row->discount_amount, 'tax' => (float) $row->tax_amount,
            'shipping_method' => $row->shipping_description,
            'shipping_address' => $address('shipping'), 'billing_address' => $address('billing'),
        ];
    }

    /**
     * "Reorder": the products of an old order go to a cart, with the prices of today
     *
     * @return string[] the names of those that cannot be bought now
     */
    public static function again(CustomerEntity $customer, string $number, \Laragento\Models\Quote $cart): array
    {
        $order = static::table('sales_order')->where('customer_id', $customer->entity_id)->where('increment_id', $number)->value('entity_id')
            ?? throw new ModuleException('There is no such order');
        $codes = static::table('eav_attribute')->where('entity_type_id', 4)->pluck('attribute_code', 'attribute_id');
        $missed = [];
        foreach (static::table('sales_order_item')->where('order_id', $order)->whereNull('parent_item_id')->orderBy('item_id')->get() as $item) {
            $choice = [];
            foreach (json_decode((string) $item->product_options, true)['info_buyRequest']['super_attribute'] ?? [] as $attribute => $option) {
                $choice[$codes[$attribute] ?? $attribute] = $option;
            }
            try {
                Carts::add($cart, (int) $item->product_id, (float) $item->qty_ordered, $choice);
            } catch (ModuleException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $missed[] = $item->name;
            }
        }

        return $missed;
    }

    private static function short(object $row, array $statuses): array
    {
        return [
            'number' => $row->increment_id, 'date' => substr($row->created_at, 0, 10),
            'status' => $statuses[$row->status] ?? $row->status, 'grand_total' => (float) $row->grand_total,
            'currency' => $row->order_currency_code,
        ];
    }

    private static function statuses(array $codes): array
    {
        return static::table('sales_order_status')->whereIn('status', $codes)->pluck('label', 'status')->all();
    }
}
