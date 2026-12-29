<?php

namespace Laragento\Modules;

/**
 * The invoice for everything in an order that is paid, as Magento makes it. For a part of an order use the admin panel.
 */
class Invoices extends Module
{
    private const SUMS = ['subtotal', 'tax_amount', 'discount_amount', 'shipping_amount', 'shipping_tax_amount', 'grand_total', 'subtotal_incl_tax',
        'shipping_incl_tax', 'discount_tax_compensation_amount'];

    private const ITEM_SUMS = ['price', 'tax_amount', 'discount_amount', 'row_total', 'price_incl_tax', 'row_total_incl_tax', 'discount_tax_compensation_amount'];

    /**
     * The whole order is paid: an invoice, the sums of the order, and its new state. Call it in a transaction, with the order locked.
     *
     * @param object $order the row of sales_order
     * @param string|null $transaction from the bank or the provider
     * @return string the number of the invoice
     */
    public static function pay(object $order, ?string $transaction = null): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $number = static::nextNumber('invoice', (int) $order->store_id);
        $items = static::table('sales_order_item')->where('order_id', $order->entity_id)->orderBy('item_id')->get();
        $both = fn (array $fields) => [...$fields, ...array_map(fn ($field) => "base_{$field}", $fields)];
        $invoice = [
            'store_id' => $order->store_id, 'order_id' => $order->entity_id, 'state' => 2, 'increment_id' => $number, 'transaction_id' => $transaction,
            'total_qty' => $items->sum('qty_ordered'), 'can_void_flag' => 0,
            'shipping_discount_tax_compensation_amount' => $order->shipping_discount_tax_compensation_amount,
            'base_shipping_discount_tax_compensation_amnt' => $order->base_shipping_discount_tax_compensation_amnt,
            'created_at' => $now, 'updated_at' => $now,
        ];
        foreach ([...$both(self::SUMS), 'billing_address_id', 'shipping_address_id', 'store_currency_code', 'order_currency_code', 'base_currency_code',
            'global_currency_code', 'store_to_base_rate', 'store_to_order_rate', 'base_to_global_rate', 'base_to_order_rate', 'discount_description'] as $field) {
            $invoice[$field] = $order->$field;
        }
        $id = (int) static::table('sales_invoice')->insertGetId($invoice, 'entity_id');

        foreach ($items as $item) {
            $row = ['parent_id' => $id, 'order_item_id' => $item->item_id, 'qty' => $item->qty_ordered];
            foreach (['product_id', 'sku', 'name', 'description', 'base_cost', ...$item->parent_item_id ? ['price', 'base_price'] : $both(self::ITEM_SUMS)] as $field) {
                $row[$field] = $item->$field;
            }
            static::table('sales_invoice_item')->insert($row);
            $paid = ['qty_invoiced' => $item->qty_ordered];
            foreach (['' , 'base_'] as $base) {
                $paid += [
                    "{$base}row_invoiced" => $item->{"{$base}row_total"}, "{$base}tax_invoiced" => $item->{"{$base}tax_amount"},
                    "{$base}discount_invoiced" => $item->{"{$base}discount_amount"},
                    "{$base}discount_tax_compensation_invoiced" => $item->{"{$base}discount_tax_compensation_amount"},
                ];
            }
            static::table('sales_order_item')->where('item_id', $item->item_id)->update($paid);
        }

        $paid = $ofPayment = [];
        foreach (['', 'base_'] as $base) {
            foreach (['subtotal', 'tax', 'discount', 'shipping', 'shipping_tax', 'discount_tax_compensation'] as $part) {
                // the names in the table of orders are like that
                $of = $part === 'subtotal' ? $part : "{$part}_amount";
                $part === 'shipping_tax' || $paid["{$base}{$part}_invoiced"] = $order->{"{$base}{$of}"};
            }
            $paid += ["{$base}total_invoiced" => $order->{"{$base}grand_total"}, "{$base}total_paid" => $order->{"{$base}grand_total"}, "{$base}total_due" => 0];
            $ofPayment += ["{$base}amount_paid" => $order->{"{$base}grand_total"}, "{$base}shipping_captured" => $order->{"{$base}shipping_amount"}];
        }
        // without a delivery nothing is left to do
        $state = $order->is_virtual ? 'complete' : 'processing';
        static::table('sales_order_payment')->where('parent_id', $order->entity_id)->update($ofPayment);
        static::table('sales_order')->where('entity_id', $order->entity_id)->update($paid + ['base_total_invoiced_cost' => $items->sum(fn ($item) => $item->base_cost * $item->qty_ordered)]);
        static::table('sales_order_grid')->where('entity_id', $order->entity_id)->update(['total_paid' => $order->grand_total, 'base_total_paid' => $order->base_grand_total]);
        Orders::setState((int) $order->entity_id, $state);
        static::saveToGrid($id, $invoice, $order);

        return $number;
    }

    /** The list of invoices in the admin panel */
    private static function saveToGrid(int $id, array $invoice, object $order): void
    {
        $known = static::table('sales_order_grid')->where('entity_id', $order->entity_id)
            ->first(['customer_name', 'payment_method', 'billing_name', 'billing_address', 'shipping_address', 'shipping_information']);
        $row = [
            'entity_id' => $id, 'order_increment_id' => $order->increment_id, 'order_created_at' => $order->created_at, 'store_name' => $order->store_name,
            'customer_email' => $order->customer_email, 'customer_group_id' => $order->customer_group_id,
            'subtotal' => $order->base_subtotal, 'shipping_and_handling' => $order->base_shipping_amount,
        ] + (array) $known;
        foreach (['increment_id', 'state', 'store_id', 'order_id', 'store_currency_code', 'order_currency_code', 'base_currency_code', 'global_currency_code',
            'grand_total', 'base_grand_total', 'created_at', 'updated_at'] as $field) {
            $row[$field] = $invoice[$field];
        }
        static::table('sales_invoice_grid')->insert($row);
    }
}
