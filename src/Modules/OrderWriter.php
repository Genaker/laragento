<?php

namespace Laragento\Modules;

use Laragento\Models\Quote;

/**
 * Writes the order that Checkout has counted into the tables of Magento: the order, its addresses, items, taxes, payment and the row of the grid,
 * then marks the rules as used and closes the cart. Checkout decides, this class only writes.
 */
class OrderWriter extends Module
{
    /**
     * Inside the transaction of Checkout::place().
     *
     * @param  array  $count  what Checkout has counted
     * @param  array  $sold  what OrderStock::reserve() gave
     * @param  string|null  $request  the mark of the request, so that the same request makes one order
     * @return string the number of the order
     */
    public function write(
        Quote $cart, string $email, array $address, array $billing, string $payment, string $title, array $count, array $sold, ?string $request, array $details
    ): string {
        $storeId = (int) $cart->store_id;
        $now = gmdate('Y-m-d H:i:s');
        $number = $this->nextNumber('order', $storeId);
        $store = $this->table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')
            ->join('store_website as w', 'w.website_id', '=', 's.website_id')->where('s.store_id', $storeId)
            ->first(['s.name as store', 'g.name as group', 'w.name as website', 'w.website_id']);
        $storeName = "{$store->website}\n{$store->group}\n{$store->store}";
        // the names in an order are shorter than the ones of an account
        $first = mb_substr($cart->customer_firstname ?? $billing['firstname'], 0, 128);
        $last = mb_substr($cart->customer_lastname ?? $billing['lastname'], 0, 128);
        // the money comes later, see Payments; a free order has nothing to wait for
        $isWaiting = Payments::make()->isOnline($payment) && $count['own']['total'] > 0;
        [$state, $status] = $isWaiting ? ['pending_payment', Orders::make()->statusOf('pending_payment')]
            : ['new', Payments::make()->isOnline($payment) ? 'pending' : Settings::make()->get("payment/{$payment}/order_status", 'pending', $storeId)];
        $methodTitle = array_column($count['methods'], 'title', 'code')[$count['method']] ?? null;
        $labels = implode(', ', $count['discount_labels']);
        $main = array_filter($count['lines'], fn ($line) => ! $line['parent']);
        $sums = function (array $of) use ($main): array {
            $inside = array_sum(array_map(fn ($id) => $of['taxes'][$id]['inside'], array_keys($main)));

            return [
                'subtotal' => $of['subtotal'], 'discount_amount' => -$of['discount'], 'shipping_amount' => $of['shipping'],
                'shipping_tax_amount' => $of['taxes']['shipping']['tax'], 'shipping_discount_amount' => $of['shipping_discount'],
                'tax_amount' => $of['tax'], 'grand_total' => $of['total'], 'subtotal_incl_tax' => $of['subtotal_with_tax'],
                'shipping_incl_tax' => $of['shipping_with_tax'], 'total_due' => $of['total'],
                'discount_tax_compensation_amount' => $inside,
            ];
        };
        $own = $count['own'];
        $orderId = (int) $this->table('sales_order')->insertGetId($sums($own) + $this->base($sums($count)) + [
            'shipping_discount_tax_compensation_amount' => $own['taxes']['shipping']['inside'],
            'base_shipping_discount_tax_compensation_amnt' => $count['taxes']['shipping']['inside'],
            'state' => $state, 'status' => $status, 'increment_id' => $number, 'protect_code' => bin2hex(random_bytes(16)),
            'store_id' => $storeId, 'store_name' => $storeName, 'quote_id' => $cart->entity_id, 'is_virtual' => (int) $count['is_virtual'],
            'shipping_method' => $count['method'], 'shipping_description' => $methodTitle,
            'coupon_code' => $cart->coupon_code, 'discount_description' => $labels ?: null, 'applied_rule_ids' => implode(',', $count['rules']) ?: null,
            'customer_id' => $cart->customer_id, 'customer_group_id' => (int) $cart->customer_group_id, 'customer_email' => $email,
            'customer_firstname' => $first, 'customer_lastname' => $last, 'customer_is_guest' => $cart->customer_id ? 0 : 1, 'customer_note_notify' => 1,
            'total_qty_ordered' => array_sum(array_column($main, 'qty')), 'total_item_count' => count($main), 'weight' => $count['weight'],
            'base_currency_code' => $cart->base_currency_code, 'order_currency_code' => $cart->quote_currency_code,
            'store_currency_code' => $cart->base_currency_code, 'global_currency_code' => $cart->global_currency_code,
            'base_to_global_rate' => 1, 'base_to_order_rate' => $own['rate'], 'store_to_base_rate' => 0, 'store_to_order_rate' => 0,
            // with asynchronous sending Magento sends the e-mail; without the money it is too early
            'send_email' => ! $isWaiting && Settings::make()->isOn('sales_email/order/enabled', $storeId) ? 1 : 0, 'created_at' => $now, 'updated_at' => $now,
        ], 'entity_id');

        $addresses = [];
        foreach (($count['is_virtual'] ? [] : ['shipping' => $address]) + ['billing' => $billing] as $type => $fields) {
            $addresses["{$type}_address_id"] = $this->table('sales_order_address')->insertGetId(
                $fields + ['parent_id' => $orderId, 'address_type' => $type, 'email' => $email], 'entity_id'
            );
        }
        $this->table('sales_order')->where('entity_id', $orderId)->update($addresses);
        $itemIds = Cache::make()->batch(fn () => $this->saveItems($orderId, $storeId, $count, $now));
        $this->saveTaxes($orderId, $count['taxes'], $own['taxes'], $itemIds);
        $text = ['checkmo' => 'mailing_address', 'banktransfer' => 'instructions'][$payment] ?? null;
        $this->table('sales_order_payment')->insert($details['row'] + [
            'parent_id' => $orderId, 'method' => $payment, 'amount_ordered' => $own['total'], 'base_amount_ordered' => $count['total'],
            'shipping_amount' => $own['shipping'], 'base_shipping_amount' => $count['shipping'],
            'additional_information' => json_encode(['method_title' => $title] + $details['about'] + array_filter([
                'payable_to' => $payment === 'checkmo' ? Settings::make()->get('payment/checkmo/payable_to', null, $storeId) : null,
                (string) $text => $text ? Settings::make()->get("payment/{$payment}/{$text}", null, $storeId) : null,
                'request' => $request,
            ])),
        ]);
        if ($this->db()->getSchemaBuilder()->hasTable('sales_order_status_change_history')) {
            $this->table('sales_order_status_change_history')->insert(['order_id' => $orderId, 'status' => $status, 'created_at' => $now]);
        }
        $this->saveToGrid($orderId, $address, $billing, $payment, $count, $labels);
        OrderStock::make()->subtract($sold, $storeId, $number, $orderId);
        $this->useRules($cart, $count['rules']);
        $this->closeCart($cart, $email, $first, $last, $number, $count, $now);

        return $number;
    }

    /** @return array ID of the item in the cart => in the order */
    protected function saveItems(int $orderId, int $storeId, array $count, string $now): array
    {
        $withOptions = array_filter($count['lines'], fn ($line) => $line['chosen']);
        Options::make()->many(array_column($withOptions, 'product'), $storeId);
        $options = $this->table('quote_item_option')->whereIntegerInRaw('item_id', array_keys($count['lines']))->get()->groupBy('item_id');
        $names = array_column(array_map(fn ($line) => (array) $line['item'], array_filter($count['lines'], fn ($line) => $line['parent'])), 'name', 'parent_item_id');
        // with options the SKU in the cart is longer
        $inside = array_column(array_filter($count['lines'], fn ($line) => $line['parent']), 'product', 'parent');
        $skus = $inside ? $this->table('catalog_product_entity')->whereIntegerInRaw('entity_id', $inside)->pluck('sku', 'entity_id') : [];
        $ids = [];
        foreach ($count['lines'] as $id => $line) {
            $of = $count['of_lines'][$id];
            $none = array_fill_keys(['tax', 'percent', 'price', 'row', 'price_with_tax', 'row_with_tax', 'inside'], 0);
            $tax = $count['taxes'][$id] ?? $none;
            $ownTax = $count['own']['taxes'][$id] ?? $none;
            $own = ($options[$id] ?? collect())->pluck('value', 'code');
            $product = ['info_buyRequest' => json_decode($own['info_buyRequest'] ?? '{}', true)];
            $qty = $line['parent'] ? $count['lines'][$line['parent']]['qty'] * $line['qty'] : $line['qty'];
            if ($line['type'] === 'configurable') {
                $product += [
                    'attributes_info' => $this->chosen(json_decode($own['attributes'] ?? '{}', true), $storeId),
                    'simple_name' => $names[$id] ?? $line['item']->name, 'simple_sku' => $skus[$inside[$id] ?? 0] ?? $line['sku'], 'product_calculations' => 1, 'shipment_type' => 0,
                ];
            }
            if ($line['chosen']) {
                $product['options'] = array_map(fn ($one) => [
                    'label' => $one['label'], 'value' => htmlspecialchars($one['value'], ENT_QUOTES | ENT_SUBSTITUTE), 'print_value' => in_array($one['type'], ['field', 'area'], true) ? $one['raw'] : htmlspecialchars($one['value'], ENT_QUOTES | ENT_SUBSTITUTE),
                    'option_id' => (string) $one['id'], 'option_type' => $one['type'], 'option_value' => $one['raw'], 'custom_view' => false,
                ], Options::make()->words($line['product'], $line['chosen'], $storeId));
            }
            // what is delivered free weighs nothing for the delivery
            $free = $count['is_free'] || $of['free'] === true ? $line['qty'] : (float) $of['free'];
            $sums = fn (float $discount, array $tax) => [
                'price' => $tax['price'], 'tax_amount' => $tax['tax'], 'discount_amount' => $discount, 'row_total' => $tax['row'],
                'price_incl_tax' => $tax['price_with_tax'], 'row_total_incl_tax' => $tax['row_with_tax'], 'discount_tax_compensation_amount' => $tax['inside'],
            ];
            $ids[$id] = (int) $this->table('sales_order_item')->insertGetId($sums($of['own_discount'], $ownTax)
                + $this->base($sums($of['discount'], $tax)) + [
                    'base_original_price' => $line['shop_price'], 'original_price' => round($line['shop_price'] * $count['own']['rate'], 4),
                    'order_id' => $orderId, 'parent_item_id' => $line['parent'] ? $ids[$line['parent']] : null, 'quote_item_id' => $id,
                    'store_id' => $storeId, 'product_id' => $line['product'], 'product_type' => $line['type'], 'product_options' => json_encode($product),
                    'sku' => $line['sku'], 'name' => $line['item']->name, 'weight' => $line['weight'] ?: null, 'row_weight' => $line['row_weight'] ? $line['weight'] * max(0, $line['qty'] - $free) : 0,
                    'is_virtual' => (int) $line['is_virtual'], 'is_qty_decimal' => (int) $line['item']->is_qty_decimal, 'no_discount' => 0,
                    'free_shipping' => (int) (bool) $of['free'], 'qty_ordered' => $qty, 'tax_percent' => $tax['percent'], 'discount_percent' => $of['percent'],
                    'applied_rule_ids' => implode(',', $of['rules']) ?: null, 'created_at' => $now, 'updated_at' => $now,
                ], 'item_id');
        }

        return $ids;
    }

    /** What the customer has chosen in a configurable product, in words */
    protected function chosen(array $options, int $storeId): array
    {
        $attributes = Products::make()->attributeLabels(array_keys($options), $storeId);
        $labels = Products::make()->optionLabels(array_values($options), $storeId);

        return array_map(fn ($attribute, $option) => [
            'label' => $attributes[$attribute] ?? '', 'value' => $labels[$option] ?? '', 'option_id' => (int) $attribute, 'option_value' => (string) $option,
        ], array_keys($options), $options);
    }

    protected function saveTaxes(int $orderId, array $taxes, array $ownTaxes, array $itemIds): void
    {
        $rows = [];
        foreach ($taxes as $line => $tax) {
            foreach ($tax['applied'] as $key => $applied) {
                $rows[$key] ??= $applied + ['total' => 0, 'own' => 0, 'items' => []];
                $rows[$key]['total'] += $applied['amount'];
                $own = $ownTaxes[$line]['applied'][$key]['amount'];
                $rows[$key]['own'] += $own;
                $rows[$key]['items'][$line] = [$applied['amount'], $own];
            }
        }
        foreach ($rows as $row) {
            foreach ($row['rates'] as $rate) {
                $part = $row['percent'] ? $rate['percent'] / $row['percent'] : 0;
                $taxId = $this->table('sales_order_tax')->insertGetId([
                    'order_id' => $orderId, 'code' => $rate['code'], 'title' => $rate['title'], 'percent' => $rate['percent'],
                    'amount' => $row['own'], // Magento has columns for the order of the rates too, and leaves zeros there
                    'priority' => 0, 'position' => 0, 'process' => 0,
                    'base_amount' => $row['total'], 'base_real_amount' => $row['total'] * $part,
                ], 'tax_id');
                foreach ($row['items'] as $line => [$amount, $own]) {
                    $this->table('sales_order_tax_item')->insert([
                        'tax_id' => $taxId, 'item_id' => $itemIds[$line] ?? null, 'tax_percent' => $rate['percent'], 'amount' => $own,
                        'base_amount' => $amount, 'real_amount' => $own * $part, 'real_base_amount' => $amount * $part,
                        'taxable_item_type' => $line === 'shipping' ? 'shipping' : 'product',
                    ]);
                }
            }
        }
    }

    /** The list of orders in the admin panel */
    protected function saveToGrid(int $orderId, array $address, array $billing, string $payment, array $count, string $labels): void
    {
        $order = $this->table('sales_order')->where('entity_id', $orderId)->first();
        $line = fn (array $fields) => implode(',', array_filter(array_map(fn ($field) => $fields[$field] ?? null, ['street', 'city', 'region', 'postcode', 'country_id'])));
        $row = [
            'shipping_name' => $count['is_virtual'] ? null : "{$address['firstname']} {$address['lastname']}",
            'billing_name' => "{$billing['firstname']} {$billing['lastname']}", 'billing_address' => $line($billing),
            'shipping_address' => $count['is_virtual'] ? null : $line($address), 'shipping_information' => $order->shipping_description,
            'customer_group' => (string) $order->customer_group_id, 'shipping_and_handling' => $order->base_shipping_amount, 'subtotal' => $order->base_subtotal,
            'customer_name' => "{$order->customer_firstname} {$order->customer_lastname}", 'payment_method' => $payment,
        ];
        foreach (['entity_id', 'status', 'store_id', 'store_name', 'customer_id', 'base_grand_total', 'grand_total', 'increment_id',
            'base_currency_code', 'order_currency_code', 'created_at', 'updated_at', 'customer_email'] as $field) {
            $row[$field] = $order->$field;
        }
        // two names or a whole address in one short column
        $this->table('sales_order_grid')->insert(array_map(fn ($value) => is_string($value) ? mb_substr($value, 0, 255) : $value, $row));
    }

    protected function useRules(Quote $cart, array $rules): void
    {
        $this->table('salesrule')->whereIntegerInRaw('rule_id', $rules)->increment('times_used');
        $coupon = $cart->coupon_code ? $this->firstInAnyCase(fn () => $this->table('salesrule_coupon'), 'code', $cart->coupon_code) : null;
        if ($coupon) {
            $this->table('salesrule_coupon')->where('coupon_id', $coupon->coupon_id)->increment('times_used');
        }
        if (! $cart->customer_id) {
            return;
        }
        $add = function (string $table, array $key): void {
            if (! $this->table($table)->where($key)->increment('times_used')) {
                $this->table($table)->insert($key + ['times_used' => 1]);
            }
        };
        foreach ($rules as $rule) {
            $add('salesrule_customer', ['rule_id' => $rule, 'customer_id' => $cart->customer_id]);
        }
        if ($coupon) {
            $add('salesrule_coupon_usage', ['coupon_id' => $coupon->coupon_id, 'customer_id' => $cart->customer_id]);
        }
    }

    protected function closeCart(Quote $cart, string $email, string $first, string $last, string $number, array $count, string $now): void
    {
        $own = $count['own'];
        $this->table('quote')->where('entity_id', $cart->entity_id)->update([
            'is_active' => 0, 'reserved_order_id' => $number, 'customer_email' => $email, 'customer_firstname' => $first, 'customer_lastname' => $last,
            'subtotal' => $own['subtotal'], 'base_subtotal' => $count['subtotal'], 'subtotal_with_discount' => $own['subtotal'] - $own['discount'],
            'base_subtotal_with_discount' => $count['subtotal'] - $count['discount'], 'grand_total' => $own['total'], 'base_grand_total' => $count['total'],
            'applied_rule_ids' => implode(',', $count['rules']) ?: null, 'trigger_recollect' => 0, 'updated_at' => $now,
        ]);
        $cart->refresh();
    }

    /** The same sums in the main currency of the shop */
    protected function base(array $sums): array
    {
        return array_combine(array_map(fn ($key) => "base_{$key}", array_keys($sums)), $sums);
    }
}
