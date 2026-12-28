<?php

namespace Laragento\Modules;

use Laragento\Models\Quote;

/**
 * From a cart to an order, with the discounts, the delivery and the taxes of the shop:
 *
 * Checkout::totals($cart, $address);                                  // and the ways of delivery for this address
 * Checkout::place($cart, $email, $address, 'flatrate_flatrate', 'checkmo'); // the number of the order
 *
 * For payments that need no answer of a bank: Check / Money Order and Bank Transfer. The order is the same as Magento makes:
 * the admin panel shows it, takes the money and ships it. Magento sends its e-mail only with
 * "Asynchronous sending" in Stores > Configuration > Sales > Sales Emails, otherwise your application does it.
 * What cannot be counted the same way as in Magento (prices with a tax inside, another currency, an unusual rule) is an exception.
 */
class Checkout extends Module
{
    private const PAYMENTS = ['checkmo', 'banktransfer'];

    /**
     * @param string[] $also ways to pay that you allow although they are off in the admin panel
     * @return array code => ['code', 'title', 'text']
     */
    public static function payments(int|string|null $store = null, array $also = []): array
    {
        $storeId = static::storeId($store);
        $methods = [];
        foreach (self::PAYMENTS as $code) {
            if (in_array($code, $also, true) || Settings::isOn("payment/{$code}/active", $storeId)) {
                $methods[$code] = static::payment($code, $storeId);
            }
        }

        return $methods;
    }

    /** Puts a coupon on the cart; an empty one takes it off */
    public static function coupon(Quote $cart, string $code): Quote
    {
        $code = trim($code);
        if ($code !== '') {
            $rule = CartRules::coupon($code, (int) $cart->customer_group_id, $cart->customer_id, (int) $cart->store_id)
                ?? throw new ModuleException("The coupon \"{$code}\" is wrong or cannot be used now");
            $code = $rule->code;
            if (! in_array((int) $rule->rule_id, static::count($cart, [], null, null, $code)['rules'], true)) {
                throw new ModuleException("The coupon \"{$code}\" is not for these products");
            }
        }
        static::table('quote')->where('entity_id', $cart->entity_id)->update(['coupon_code' => $code ?: null, 'updated_at' => gmdate('Y-m-d H:i:s')]);

        return $cart->refresh();
    }

    /**
     * @param array $address at least 'country_id', with 'region_id' and 'postcode' the taxes and the delivery are exact
     * @param string|null $method code of the delivery; without it the first one
     * @return array{subtotal: float, discount: float, discount_labels: array, shipping: float, tax: float, total: float,
     *   method: ?string, methods: array, coupon: ?string}
     */
    public static function totals(Quote $cart, array $address = [], ?string $method = null, ?string $payment = null): array
    {
        $count = static::count($cart, $address, $method, $payment, $cart->coupon_code);

        return array_intersect_key($count, array_flip(['subtotal', 'discount', 'discount_labels', 'shipping', 'tax', 'total', 'method', 'methods']))
            + ['coupon' => $cart->coupon_code];
    }

    /**
     * @param array $address firstname, lastname, street, city, region_id or region, postcode, country_id, telephone
     * @param array|null $billing the same when it is another address
     * @param float|null $expected the total that the customer saw: with another one now there is an exception and no order
     * @param string[] $payments the same as $also in payments()
     * @return string the number of the order
     */
    public static function place(
        Quote $cart, string $email, array $address, ?string $method, string $payment,
        ?array $billing = null, ?float $expected = null, array $payments = []
    ): string {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        $storeId = (int) $cart->store_id;
        if (! isset(static::payments($storeId, $payments)[$payment])) {
            throw new ModuleException('Choose a way to pay');
        }
        if (! $cart->customer_id && ! Settings::isOn('checkout/options/guest_checkout', $storeId)) {
            throw new ModuleException('Log in to place an order');
        }
        $address = Addresses::check($address);
        $billing = $billing === null ? $address : Addresses::check($billing);

        return static::db()->transaction(function () use ($cart, $email, $address, $billing, $method, $payment, $expected, $storeId) {
            // two clicks on the button make one order
            $row = static::table('quote')->where('entity_id', $cart->entity_id)->lockForUpdate()->first(['is_active']);
            if (! $row?->is_active) {
                throw new ModuleException('This cart is ordered already');
            }
            $cart->refresh();
            $sold = static::reserve($cart);
            $count = static::count($cart, $address, $method, $payment, $cart->coupon_code, $billing);
            if ($count['method'] === null && ! $count['is_virtual']) {
                throw new ModuleException('Choose a way of delivery');
            }
            if ($method !== null && ! $count['is_virtual'] && $count['method'] !== $method) {
                throw new ModuleException('This way of delivery is not for this address');
            }
            if ($cart->coupon_code && ! in_array($cart->coupon_code, $count['coupons'], true)) {
                throw new ModuleException("The coupon \"{$cart->coupon_code}\" cannot be used any more");
            }
            if ($expected !== null && abs($expected - $count['total']) > 0.005) {
                throw new ModuleException('The prices have changed, look at the order again');
            }
            $minimum = Settings::isOn('sales/minimum_order/active', $storeId) ? (float) Settings::get('sales/minimum_order/amount', 0, $storeId) : 0;
            if ($count['subtotal'] - $count['discount'] < $minimum) {
                throw new ModuleException("The smallest order is {$minimum}");
            }

            return static::save($cart, $email, $address, $billing, $payment, $count, $sold);
        });
    }

    // the numbers

    private static function count(
        Quote $cart, array $address, ?string $method, ?string $payment, ?string $coupon, ?array $billing = null
    ): array {
        $storeId = (int) $cart->store_id;
        Taxes::checkSettings($storeId);
        if ($cart->base_currency_code !== $cart->quote_currency_code) {
            throw new ModuleException('An order in another currency can be placed only in Magento');
        }
        $address += ['country_id' => Settings::get('general/country/default', null, $storeId), 'region_id' => null, 'region' => null, 'postcode' => null];
        $lines = static::lines($cart, $storeId);
        if (! $lines) {
            throw new ModuleException('The cart is empty');
        }
        $main = array_filter($lines, fn ($line) => ! $line['parent']);
        $isVirtual = ! array_filter($main, fn ($line) => ! $line['is_virtual']);
        $subtotal = round(array_sum(array_column($main, 'row')), 2);
        $physical = array_filter($main, fn ($line) => ! $line['is_virtual']);
        $rulesFor = fn (?string $chosen) => CartRules::apply($lines, [
            'base_subtotal' => $subtotal, 'total_qty' => array_sum(array_column($physical, 'qty')),
            'weight' => array_sum(array_column($physical, 'row_weight')), 'shipping_method' => $chosen, 'payment_method' => $payment,
        ] + $address, (int) $cart->customer_group_id, $cart->customer_id, $storeId, $coupon);
        $rules = $rulesFor($method);
        $methods = $isVirtual ? [] : static::methods($main, $rules, $subtotal, $address, $storeId);
        $chosen = $isVirtual ? null : ($method !== null && isset($methods[$method]) ? $method : array_key_first($methods));
        if ($chosen !== $method) {
            // a rule can be about the way of delivery
            $rules = $rulesFor($chosen);
            $methods = $isVirtual ? [] : static::methods($main, $rules, $subtotal, $address, $storeId);
            $chosen = isset($methods[$chosen]) ? $chosen : null;
        }
        $shipping = $methods[$chosen]['price'] ?? 0.0;
        $shippingDiscount = CartRules::ofDelivery($rules['delivery'], $shipping);

        $sums = [];
        foreach ($main as $id => $line) {
            $sums[$id] = ['row' => $line['row'], 'discount' => $rules['lines'][$id]['discount'], 'class' => $line['tax_class']];
        }
        $sums['shipping'] = [
            'row' => $shipping, 'discount' => $shippingDiscount, 'class' => (int) Settings::get('tax/classes/shipping_tax_class', 0, $storeId),
        ];
        $isBilling = $isVirtual || Settings::get('tax/calculation/based_on', null, $storeId) === 'billing';
        $taxes = Taxes::count($sums, $isBilling && $billing ? $billing : $address, (int) $cart->customer_group_id, $storeId);
        $discount = round(array_sum(array_column($rules['lines'], 'discount')) + $shippingDiscount, 2);
        $tax = round(array_sum(array_column($taxes, 'tax')), 2);

        return [
            'lines' => $lines, 'is_free' => $rules['is_free'], 'rules' => $rules['rules'], 'of_lines' => $rules['lines'], 'taxes' => $taxes, 'is_virtual' => $isVirtual,
            'subtotal' => $subtotal, 'discount' => $discount, 'discount_labels' => $rules['labels'], 'shipping_discount' => $shippingDiscount,
            'shipping' => $shipping, 'tax' => $tax, 'total' => round($subtotal - $discount + $shipping + $tax, 2),
            'method' => $chosen, 'methods' => array_values($methods), 'coupons' => $rules['coupons'],
            'weight' => array_sum(array_column($physical, 'row_weight')),
        ];
    }

    private static function methods(array $lines, array $rules, float $subtotal, array $address, int $storeId): array
    {
        foreach ($lines as $id => $line) {
            $lines[$id]['free'] = $rules['lines'][$id]['free'];
        }

        return Delivery::methods([
            'lines' => $lines, 'subtotal' => $subtotal, 'is_free' => $rules['is_free'],
            'with_discount' => $subtotal - array_sum(array_column($rules['lines'], 'discount')),
        ], $address, $storeId);
    }

    /** @return array ID of the item => what the rules, the taxes and the delivery need to know */
    private static function lines(Quote $cart, int $storeId): array
    {
        // the prices and the stock of now
        $items = static::table('quote_item')->where('quote_id', $cart->entity_id)->orderBy('item_id')->get()->keyBy('item_id');
        $sold = $items->whereNotNull('parent_item_id')->pluck('product_id', 'parent_item_id');
        $quantities = [];
        foreach ($items->whereNull('parent_item_id') as $id => $item) {
            $quantities[$sold[$id] ?? $item->product_id] = (float) $item->qty;
        }
        $prices = Prices::many(array_keys($quantities), (int) $cart->customer_group_id, $quantities, $storeId);
        $classes = \Laragento\Models\CatalogProductEntity::forStore($storeId)->select('entity_id')->selectAttributes(['tax_class_id'])
            ->whereIntegerInRaw('entity_id', $items->pluck('product_id')->all())->pluck('tax_class_id', 'entity_id');
        $lines = [];
        foreach ($items as $id => $item) {
            $parent = $item->parent_item_id ? (int) $item->parent_item_id : null;
            $price = $parent ? 0.0 : $prices[$sold[$id] ?? $item->product_id] ?? throw new ModuleException("The product {$item->sku} has no price");
            $lines[(int) $id] = [
                'id' => (int) $id, 'parent' => $parent, 'product' => (int) $item->product_id, 'sku' => $item->sku, 'type' => $item->product_type,
                'qty' => (float) $item->qty, 'price' => $price, 'row' => round($price * $item->qty, 2), 'weight' => (float) $item->weight,
                'row_weight' => $parent || $item->is_virtual ? 0.0 : $item->weight * $item->qty, 'is_virtual' => (bool) $item->is_virtual,
                // the tax of a configurable product is the one of what is inside
                'tax_class' => (int) ($classes[$sold[$id] ?? $item->product_id] ?? 0), 'item' => $item,
            ];
        }

        return $lines;
    }

    // the order

    /** Takes the products from the stock. @return array of ['product', 'sku', 'qty'] */
    private static function reserve(Quote $cart): array
    {
        $items = static::table('quote_item')->where('quote_id', $cart->entity_id)->get();
        $quantities = $items->whereNull('parent_item_id')->pluck('qty', 'item_id');
        $parents = $items->pluck('parent_item_id')->filter()->flip();
        $sold = [];
        foreach ($items as $item) {
            if (! isset($parents[$item->item_id])) {
                $sold[$item->product_id] = [
                    'product' => (int) $item->product_id, 'sku' => $item->sku,
                    'qty' => ($sold[$item->product_id]['qty'] ?? 0) + (float) ($quantities[$item->parent_item_id ?? $item->item_id]),
                ];
            }
        }
        // always in the same order, so two orders do not wait for each other
        ksort($sold);
        static::table('cataloginventory_stock_item')->whereIntegerInRaw('product_id', array_keys($sold))->orderBy('product_id')->lockForUpdate()->get(['item_id']);
        $enabled = \Laragento\Models\CatalogProductEntity::forStore((int) $cart->store_id)->select('entity_id')
            ->whereIntegerInRaw('entity_id', $items->pluck('product_id')->all())->whereAttribute('status', 1)->pluck('entity_id')->all();
        foreach ($items as $item) {
            if (! in_array((int) $item->product_id, array_map('intval', $enabled), true)) {
                throw new ModuleException("The product {$item->sku} is not for sale any more");
            }
        }
        foreach ($sold as $line) {
            if (Stock::check($line['product'], $line['qty'], (int) $cart->customer_group_id)) {
                throw new ModuleException("There are not enough {$line['sku']}");
            }
        }

        return array_values($sold);
    }

    private static function save(
        Quote $cart, string $email, array $address, array $billing, string $payment, array $count, array $sold
    ): string {
        $storeId = (int) $cart->store_id;
        $now = gmdate('Y-m-d H:i:s');
        $number = static::number($storeId);
        $store = static::table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')
            ->join('store_website as w', 'w.website_id', '=', 's.website_id')->where('s.store_id', $storeId)
            ->first(['s.name as store', 'g.name as group', 'w.name as website', 'w.website_id', 'w.code']);
        $storeName = "{$store->website}\n{$store->group}\n{$store->store}";
        $first = $cart->customer_firstname ?? $billing['firstname'];
        $last = $cart->customer_lastname ?? $billing['lastname'];
        $status = Settings::get("payment/{$payment}/order_status", 'pending', $storeId);
        $methodTitle = array_column($count['methods'], 'title', 'code')[$count['method']] ?? null;
        $labels = implode(', ', $count['discount_labels']);
        $main = array_filter($count['lines'], fn ($line) => ! $line['parent']);
        $taxOfProducts = array_sum(array_map(fn ($id) => $count['taxes'][$id]['before'], array_keys($main)));
        $shippingTax = $count['taxes']['shipping'];
        $sums = [
            'subtotal' => $count['subtotal'], 'discount_amount' => -$count['discount'], 'shipping_amount' => $count['shipping'],
            'shipping_tax_amount' => $shippingTax['tax'], 'shipping_discount_amount' => $count['shipping_discount'],
            'tax_amount' => $count['tax'], 'grand_total' => $count['total'], 'subtotal_incl_tax' => $count['subtotal'] + $taxOfProducts,
            'shipping_incl_tax' => $count['shipping'] + $shippingTax['before'], 'total_due' => $count['total'],
            'discount_tax_compensation_amount' => 0,
        ];
        $orderId = (int) static::table('sales_order')->insertGetId($sums + static::base($sums) + [
            'shipping_discount_tax_compensation_amount' => 0, 'base_shipping_discount_tax_compensation_amnt' => 0,
            'state' => 'new', 'status' => $status, 'increment_id' => $number, 'protect_code' => bin2hex(random_bytes(16)),
            'store_id' => $storeId, 'store_name' => $storeName, 'quote_id' => $cart->entity_id, 'is_virtual' => (int) $count['is_virtual'],
            'shipping_method' => $count['method'], 'shipping_description' => $methodTitle,
            'coupon_code' => $cart->coupon_code, 'discount_description' => $labels ?: null, 'applied_rule_ids' => implode(',', $count['rules']) ?: null,
            'customer_id' => $cart->customer_id, 'customer_group_id' => (int) $cart->customer_group_id, 'customer_email' => $email,
            'customer_firstname' => $first, 'customer_lastname' => $last, 'customer_is_guest' => $cart->customer_id ? 0 : 1, 'customer_note_notify' => 1,
            'total_qty_ordered' => array_sum(array_column($main, 'qty')), 'total_item_count' => count($main), 'weight' => $count['weight'],
            'base_currency_code' => $cart->base_currency_code, 'order_currency_code' => $cart->base_currency_code,
            'store_currency_code' => $cart->base_currency_code, 'global_currency_code' => $cart->global_currency_code,
            'base_to_global_rate' => 1, 'base_to_order_rate' => 1, 'store_to_base_rate' => 0, 'store_to_order_rate' => 0,
            // with asynchronous sending Magento sends the e-mail
            'send_email' => 1, 'created_at' => $now, 'updated_at' => $now,
        ], 'entity_id');

        $addresses = [];
        foreach (($count['is_virtual'] ? [] : ['shipping' => $address]) + ['billing' => $billing] as $type => $fields) {
            $addresses["{$type}_address_id"] = static::table('sales_order_address')->insertGetId(
                $fields + ['parent_id' => $orderId, 'address_type' => $type, 'email' => $email], 'entity_id'
            );
        }
        static::table('sales_order')->where('entity_id', $orderId)->update($addresses);
        $itemIds = static::saveItems($orderId, $storeId, $count, $now);
        static::saveTaxes($orderId, $count['taxes'], $itemIds);
        $about = static::payment($payment, $storeId);
        $text = ['checkmo' => 'mailing_address', 'banktransfer' => 'instructions'][$payment];
        static::table('sales_order_payment')->insert([
            'parent_id' => $orderId, 'method' => $payment, 'amount_ordered' => $count['total'], 'base_amount_ordered' => $count['total'],
            'shipping_amount' => $count['shipping'], 'base_shipping_amount' => $count['shipping'],
            'additional_information' => json_encode(['method_title' => $about['title']] + array_filter([
                'payable_to' => $payment === 'checkmo' ? Settings::get('payment/checkmo/payable_to', null, $storeId) : null,
                $text => Settings::get("payment/{$payment}/{$text}", null, $storeId),
            ])),
        ]);
        if (static::db()->getSchemaBuilder()->hasTable('sales_order_status_change_history')) {
            static::table('sales_order_status_change_history')->insert(['order_id' => $orderId, 'status' => $status, 'created_at' => $now]);
        }
        static::saveToGrid($orderId, $address, $billing, $payment, $count, $labels);
        static::subtract($sold, $store, $number, $orderId);
        static::useRules($cart, $count['rules']);
        static::closeCart($cart, $email, $first, $last, $number, $count, $now);

        return $number;
    }

    /** @return array ID of the item in the cart => in the order */
    private static function saveItems(int $orderId, int $storeId, array $count, string $now): array
    {
        $options = static::table('quote_item_option')->whereIntegerInRaw('item_id', array_keys($count['lines']))->get()->groupBy('item_id');
        $names = array_column(array_map(fn ($line) => (array) $line['item'], array_filter($count['lines'], fn ($line) => $line['parent'])), 'name', 'parent_item_id');
        $ids = [];
        foreach ($count['lines'] as $id => $line) {
            $of = $count['of_lines'][$id];
            $tax = $count['taxes'][$id] ?? ['tax' => 0, 'percent' => 0, 'before' => 0];
            $own = ($options[$id] ?? collect())->pluck('value', 'code');
            $product = ['info_buyRequest' => json_decode($own['info_buyRequest'] ?? '{}', true)];
            $qty = $line['parent'] ? $count['lines'][$line['parent']]['qty'] * $line['qty'] : $line['qty'];
            if ($line['type'] === 'configurable') {
                $product += [
                    'attributes_info' => static::chosen(json_decode($own['attributes'] ?? '{}', true), $storeId),
                    'simple_name' => $names[$id] ?? $line['item']->name, 'simple_sku' => $line['sku'], 'product_calculations' => 1, 'shipment_type' => 0,
                ];
            }
            // what is delivered free weighs nothing for the delivery
            $free = $count['is_free'] || $of['free'] === true ? $line['qty'] : (float) $of['free'];
            $sums = [
                'price' => $line['price'], 'original_price' => $line['price'], 'tax_amount' => $tax['tax'], 'discount_amount' => $of['discount'],
                'row_total' => $line['row'], 'price_incl_tax' => round(($line['row'] + $tax['before']) / $line['qty'], 2),
                'row_total_incl_tax' => $line['row'] + $tax['before'], 'discount_tax_compensation_amount' => 0,
            ];
            $ids[$id] = (int) static::table('sales_order_item')->insertGetId($sums + static::base($sums) + [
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
    private static function chosen(array $options, int $storeId): array
    {
        $attributes = Products::attributeLabels(array_keys($options), $storeId);
        $labels = Products::optionLabels(array_values($options), $storeId);

        return array_map(fn ($attribute, $option) => [
            'label' => $attributes[$attribute] ?? '', 'value' => $labels[$option] ?? '', 'option_id' => (int) $attribute, 'option_value' => (string) $option,
        ], array_keys($options), $options);
    }

    private static function saveTaxes(int $orderId, array $taxes, array $itemIds): void
    {
        $rows = [];
        foreach ($taxes as $line => $tax) {
            foreach ($tax['applied'] as $key => $applied) {
                $rows[$key] ??= $applied + ['total' => 0, 'items' => []];
                $rows[$key]['total'] += $applied['amount'];
                $rows[$key]['items'][$line] = $applied['amount'];
            }
        }
        $process = 0;
        foreach ($rows as $row) {
            foreach ($row['rates'] as $rate) {
                $part = $row['percent'] ? $rate['percent'] / $row['percent'] : 0;
                $taxId = static::table('sales_order_tax')->insertGetId([
                    'order_id' => $orderId, 'code' => $rate['code'], 'title' => $rate['title'], 'percent' => $rate['percent'],
                    'priority' => $rate['priority'], 'position' => $rate['position'], 'process' => $process, 'amount' => $row['total'],
                    'base_amount' => $row['total'], 'base_real_amount' => $row['total'] * $part,
                ], 'tax_id');
                foreach ($row['items'] as $line => $amount) {
                    static::table('sales_order_tax_item')->insert([
                        'tax_id' => $taxId, 'item_id' => $itemIds[$line] ?? null, 'tax_percent' => $rate['percent'], 'amount' => $amount,
                        'base_amount' => $amount, 'real_amount' => $amount * $part, 'real_base_amount' => $amount * $part,
                        'taxable_item_type' => $line === 'shipping' ? 'shipping' : 'product',
                    ]);
                }
            }
            $process++;
        }
    }

    /** The list of orders in the admin panel */
    private static function saveToGrid(int $orderId, array $address, array $billing, string $payment, array $count, string $labels): void
    {
        $order = static::table('sales_order')->where('entity_id', $orderId)->first();
        $line = fn (array $fields) => implode(',', array_filter(array_map(fn ($field) => $fields[$field] ?? null, ['street', 'city', 'region', 'postcode', 'country_id'])));
        $row = [
            'shipping_name' => $count['is_virtual'] ? null : "{$address['firstname']} {$address['lastname']}",
            'billing_name' => "{$billing['firstname']} {$billing['lastname']}", 'billing_address' => $line($billing),
            'shipping_address' => $count['is_virtual'] ? null : $line($address), 'shipping_information' => $order->shipping_description,
            'customer_group' => (string) $order->customer_group_id, 'shipping_and_handling' => $order->shipping_amount,
            'customer_name' => "{$order->customer_firstname} {$order->customer_lastname}", 'payment_method' => $payment,
        ];
        foreach (['entity_id', 'status', 'store_id', 'store_name', 'customer_id', 'base_grand_total', 'grand_total', 'increment_id',
            'base_currency_code', 'order_currency_code', 'created_at', 'updated_at', 'customer_email', 'subtotal'] as $field) {
            $row[$field] = $order->$field;
        }
        static::table('sales_order_grid')->insert($row);
    }

    /** The stock: with Multi-Source Inventory a sold product is reserved until it is shipped */
    private static function subtract(array $sold, object $store, string $number, int $orderId): void
    {
        if (static::db()->getSchemaBuilder()->hasTable('inventory_reservation')) {
            $stock = static::table('inventory_stock_sales_channel')->where('type', 'website')->where('code', $store->code)->value('stock_id') ?? 1;
            foreach ($sold as $line) {
                static::table('inventory_reservation')->insert([
                    'stock_id' => $stock, 'sku' => $line['sku'], 'quantity' => -$line['qty'], 'metadata' => json_encode([
                        'event_type' => 'order_placed', 'object_type' => 'order', 'object_id' => (string) $orderId, 'object_increment_id' => $number,
                    ]),
                ]);
            }

            return;
        }
        if (! Settings::isOn('cataloginventory/options/can_subtract')) {
            return;
        }
        foreach ($sold as $line) {
            // null is a product that nobody counts
            Stock::subtract($line['product'], $line['qty']);
        }
    }

    private static function useRules(Quote $cart, array $rules): void
    {
        static::table('salesrule')->whereIntegerInRaw('rule_id', $rules)->increment('times_used');
        $coupon = $cart->coupon_code ? static::table('salesrule_coupon')->where('code', $cart->coupon_code)->first() : null;
        if ($coupon) {
            static::table('salesrule_coupon')->where('coupon_id', $coupon->coupon_id)->increment('times_used');
        }
        if (! $cart->customer_id) {
            return;
        }
        $add = function (string $table, array $key): void {
            if (! static::table($table)->where($key)->increment('times_used')) {
                static::table($table)->insert($key + ['times_used' => 1]);
            }
        };
        foreach ($rules as $rule) {
            $add('salesrule_customer', ['rule_id' => $rule, 'customer_id' => $cart->customer_id]);
        }
        if ($coupon) {
            $add('salesrule_coupon_usage', ['coupon_id' => $coupon->coupon_id, 'customer_id' => $cart->customer_id]);
        }
    }

    private static function closeCart(Quote $cart, string $email, string $first, string $last, string $number, array $count, string $now): void
    {
        $withDiscount = $count['subtotal'] - $count['discount'];
        static::table('quote')->where('entity_id', $cart->entity_id)->update([
            'is_active' => 0, 'reserved_order_id' => $number, 'customer_email' => $email, 'customer_firstname' => $first, 'customer_lastname' => $last,
            'subtotal' => $count['subtotal'], 'base_subtotal' => $count['subtotal'], 'subtotal_with_discount' => $withDiscount,
            'base_subtotal_with_discount' => $withDiscount, 'grand_total' => $count['total'], 'base_grand_total' => $count['total'],
            'applied_rule_ids' => implode(',', $count['rules']) ?: null, 'trigger_recollect' => 0, 'updated_at' => $now,
        ]);
        $cart->refresh();
    }

    /** The next number, from the table that Magento takes it from */
    private static function number(int $storeId): string
    {
        $sequence = static::table('sales_sequence_meta as m')->join('sales_sequence_profile as p', 'p.meta_id', '=', 'm.meta_id')
            ->where('m.entity_type', 'order')->where('m.store_id', $storeId)->where('p.is_active', 1)->first()
            ?? throw new ModuleException('The store has no numbers for orders');
        $table = $sequence->sequence_table;
        $value = (int) static::table($table)->insertGetId([], 'sequence_value');

        return $sequence->prefix.sprintf("%'.09d", ($value - $sequence->start_value) * $sequence->step + $sequence->start_value).$sequence->suffix;
    }

    private static function payment(string $code, int $storeId): array
    {
        $texts = $code === 'checkmo' ? ['payable_to' => 'Make Check payable to: ', 'mailing_address' => 'Send Check to: '] : ['instructions' => ''];
        $lines = [];
        foreach ($texts as $field => $label) {
            $text = Settings::get("payment/{$code}/{$field}", null, $storeId);
            $lines[] = $text ? $label.$text : null;
        }

        return ['code' => $code, 'title' => Settings::get("payment/{$code}/title", null, $storeId), 'text' => implode("\n", array_filter($lines))];
    }

    /** The same sums in the main currency of the shop */
    private static function base(array $sums): array
    {
        return array_combine(array_map(fn ($key) => "base_{$key}", array_keys($sums)), $sums);
    }
}
