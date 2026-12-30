<?php

namespace Laragento\Modules;

use Laragento\Events\CouponChanged;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\PaymentsFound;
use Laragento\Events\TotalsCounted;
use Laragento\Models\Quote;

/**
 * From a cart to an order, with the discounts, the delivery and the taxes of the shop:
 *
 * Checkout::make()->totals($cart, $address);                                  // and the ways of delivery for this address
 * Checkout::make()->place($cart, $email, $address, 'flatrate_flatrate', 'checkmo'); // the number of the order
 *
 * For payments that need no answer of a bank: Check / Money Order and Bank Transfer, and for the ones online from Payments. The order is the same as Magento makes:
 * the admin panel shows it, takes the money and ships it. After it there is the event Laragento\Events\OrderPlaced; for the e-mail see Emails.
 * What cannot be counted the same way as in Magento (a fixed product tax, an unusual rule) is an exception.
 */
class Checkout extends Module
{
    private const PAYMENTS = ['checkmo', 'banktransfer'];

    /** @var string[] tags of the products that this order has sold out */
    private static array $soldOut = [];

    /**
     * @param string[] $also ways to pay that you allow although they are off in the admin panel
     * @param string|null $currency only those that take this currency
     * @return array code => ['code', 'title', 'text', 'fields' to fill in, only for some]; first the ones from your configuration, see Payments
     */
    public function payments(int|string|null $store = null, array $also = [], ?string $currency = null): array
    {
        $storeId = $this->storeId($store);
        $methods = Payments::make()->methods($currency);
        foreach (self::PAYMENTS as $code) {
            if (in_array($code, $also, true) || Settings::make()->isOn("payment/{$code}/active", $storeId)) {
                $methods[$code] = $this->payment($code, $storeId);
            }
        }
        $this->tell($found = new PaymentsFound($methods, $storeId, $currency));

        return $found->methods;
    }

    /** Puts a coupon on the cart; an empty one takes it off */
    public function coupon(Quote $cart, string $code): Quote
    {
        $code = trim($code);
        if ($code !== '') {
            $rule = CartRules::make()->coupon($code, (int) $cart->customer_group_id, $cart->customer_id, (int) $cart->store_id)
                ?? throw new ModuleException("The coupon \"{$code}\" is wrong or cannot be used now");
            $code = $rule->code;
            if (! in_array((int) $rule->rule_id, $this->count($cart, [], null, null, $code)['rules'], true)) {
                throw new ModuleException("The coupon \"{$code}\" is not for these products");
            }
        }
        $this->table('quote')->where('entity_id', $cart->entity_id)->update(['coupon_code' => $code ?: null, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->tell(new CouponChanged($cart->refresh(), $code ?: null));

        return $cart;
    }

    /**
     * @param array $address at least 'country_id', with 'region_id' and 'postcode' the taxes and the delivery are exact
     * @param string|null $method code of the delivery; without it the first one
     * @return array{subtotal: float, discount: float, discount_labels: array, shipping: float, tax: float, total: float,
     *   method: ?string, methods: array, coupon: ?string, credits: array, currency: array} the sums are in the base currency of the shop, and in 'currency' they are
     *   in the one of the customer: ['code', 'rate', 'subtotal', 'discount', 'shipping', 'tax', 'total']
     */
    public function totals(Quote $cart, array $address = [], ?string $method = null, ?string $payment = null): array
    {
        $count = $this->count($cart, $address, $method, $payment, $cart->coupon_code);

        return array_intersect_key($count, array_flip(['subtotal', 'subtotal_with_tax', 'discount', 'discount_labels', 'shipping', 'shipping_with_tax', 'tax', 'total', 'credits', 'is_tax_inside', 'method', 'methods']))
            + ['coupon' => $cart->coupon_code, 'currency' => ['code' => $cart->quote_currency_code]
                + array_intersect_key($count['own'], array_flip(['rate', 'subtotal', 'subtotal_with_tax', 'discount', 'shipping', 'shipping_with_tax', 'tax', 'total']))];
    }

    /**
     * @param array $address firstname, lastname, street, city, region_id or region, postcode, country_id, telephone
     * @param array|null $billing the same when it is another address
     * @param float|null $expected the total that the customer saw: with another one now there is an exception and no order
     * @param string[] $payments the same as $also in payments()
     * @param string|null $key any unique text of this request. When the same request comes again, because the answer was lost on the way,
     *   the same key gives the number of the same order; without it there is an exception that the cart is ordered
     * @param array $details what the customer has filled in for this way to pay, see 'fields' in payments()
     * @return string the number of the order
     */
    public function place(
        Quote $cart, string $email, array $address, ?string $method, string $payment,
        ?array $billing = null, ?float $expected = null, array $payments = [], ?string $key = null, #[\SensitiveParameter] array $details = []
    ): string {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        $storeId = (int) $cart->store_id;
        if (! isset($this->payments($storeId, $payments, $cart->quote_currency_code)[$payment])) {
            throw new ModuleException('Choose a way to pay');
        }
        $details = Payments::make()->read($payment, $details);
        if (! $cart->customer_id && ! Settings::make()->isOn('checkout/options/guest_checkout', $storeId)) {
            throw new ModuleException('Log in to place an order');
        }
        // the countries of the website of the cart, not of the whole shop
        $address = Addresses::make()->check($address, (int) $cart->store_id);
        $billing = $billing === null ? $address : Addresses::make()->check($billing, (int) $cart->store_id);

        self::$soldOut = [];
        $isNew = true;
        $order = $this->db()->transaction(function () use ($cart, $email, $address, $billing, $method, $payment, $expected, $storeId, $key, $details, &$isNew) {
            // two clicks on the button make one order
            $row = $this->table('quote')->where('entity_id', $cart->entity_id)->lockForUpdate()->first(['is_active']);
            if (! $row?->is_active) {
                if ($number = $this->orderOf([(int) $cart->entity_id], $key)) {
                    $isNew = false;

                    return $number;
                }
                throw new ModuleException('This cart is ordered already');
            }
            $sold = $this->reserve($cart);
            $count = $this->count($cart, $address, $method, $payment, $cart->coupon_code, $billing);
            if ($count['method'] === null && ! $count['is_virtual']) {
                throw new ModuleException('Choose a way of delivery');
            }
            if ($method !== null && ! $count['is_virtual'] && $count['method'] !== $method) {
                throw new ModuleException('This way of delivery is not for this address');
            }
            // "save10" is the coupon "SAVE10" in MySQL, so here too
            if ($cart->coupon_code && ! in_array(mb_strtolower($cart->coupon_code), array_map(mb_strtolower(...), $count['coupons']), true)) {
                throw new ModuleException("The coupon \"{$cart->coupon_code}\" cannot be used any more");
            }
            if ($expected !== null && abs($expected - $count['total']) > 0.005) {
                throw new ModuleException('The prices have changed, look at the order again');
            }
            $minimum = Settings::make()->isOn('sales/minimum_order/active', $storeId) ? (float) Settings::make()->get('sales/minimum_order/amount', 0, $storeId) : 0;
            // of the products: a discount on the delivery does not make them cheaper
            $worth = $count['subtotal'] - (Settings::make()->isOn('sales/minimum_order/include_discount_amount', $storeId) ? $count['discount'] - $count['shipping_discount'] : 0);
            if (Settings::make()->isOn('sales/minimum_order/tax_including', $storeId)) {
                $worth += $count['tax'] + array_sum(array_column(array_diff_key($count['taxes'], ['shipping' => 1]), 'inside'));
            }
            if ($minimum > 0 && $this->cents($worth) < $minimum) {
                throw new ModuleException("The smallest order is {$minimum}");
            }
            $this->tell(new OrderPlacing($cart, $email, $address, $billing, $payment, $count['method'], $count['total'], $count['credits'], $count['subtotal']));

            return $this->save($cart, $email, $address, $billing, $payment, $this->spread($count), $sold, $key, $details);
        });
        // the pages with the last one of something are old, and only now, when others see the order too
        Cache::make()->clearTags(self::$soldOut);
        $isNew && $this->tell(new OrderPlaced($order, $storeId));
        $isNew && $this->payNothing($order, $payment);

        return $order;
    }

    /** A coupon or a balance has paid everything, so the provider has nothing to take: the order is paid at once, with an invoice and OrderPaid */
    protected function payNothing(string $number, string $payment): void
    {
        if (Payments::make()->isOnline($payment) && (float) $this->table('sales_order')->where('increment_id', $number)->orderByDesc('entity_id')->value('grand_total') <= 0) {
            Payments::make()->confirm($number, "free-{$number}", 0.0);
        }
    }

    /**
     * The order that a request with this key has made already, or null: the first question when a request can be a repeated one
     *
     * @param string|null $cart the masked ID of the cart of a visitor; for a customer the last carts are looked through
     */
    public function repeated(?string $key, ?string $cart, ?\Laragento\Models\CustomerEntity $customer = null): ?string
    {
        if ((string) $key === '') {
            return null;
        }

        return $this->orderOf($this->closed($cart, $customer), $key);
    }

    /** The last order of a cart, or of a customer, or null: for the questions about its payment */
    public function last(?string $cart, ?\Laragento\Models\CustomerEntity $customer = null): ?string
    {
        return $this->table('sales_order')->whereIntegerInRaw('quote_id', $this->closed($cart, $customer))->orderByDesc('entity_id')->value('increment_id');
    }

    /** @return int[] */
    protected function closed(?string $cart, ?\Laragento\Models\CustomerEntity $customer): array
    {
        return ($customer ? $this->table('quote')->where('customer_id', $customer->entity_id)->where('is_active', 0)->orderByDesc('entity_id')->limit(10)->pluck('entity_id')
            : $this->table('quote_id_mask')->where('masked_id', (string) $cart)->pluck('quote_id'))->all();
    }

    /** @param int[] $carts */
    protected function orderOf(array $carts, ?string $key): ?string
    {
        if ((string) $key === '' || ! $carts) {
            return null;
        }
        $orders = $this->table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')
            // after a canceled one the customer goes on with the same cart
            ->whereIntegerInRaw('o.quote_id', $carts)->where('o.state', '!=', 'canceled')->get(['o.increment_id', 'p.additional_information']);

        return $orders->first(fn ($order) => (json_decode((string) $order->additional_information, true)['request'] ?? null) === $this->mark($key))->increment_id ?? null;
    }

    protected function mark(string $key): string
    {
        return hash('sha256', $key);
    }

    // the numbers

    protected function count(
        Quote $cart, array $address, ?string $method, ?string $payment, ?string $coupon, ?array $billing = null
    ): array {
        $storeId = (int) $cart->store_id;
        Taxes::make()->checkSettings($storeId);
        $rate = Currencies::make()->rate($cart->quote_currency_code, $storeId);
        $address += ['country_id' => Settings::make()->get('general/country/default', null, $storeId), 'region_id' => null, 'region' => null, 'postcode' => null];
        $lines = $this->lines($cart, $storeId);
        if (! $lines) {
            throw new ModuleException('The cart is empty');
        }
        $main = array_filter($lines, fn ($line) => ! $line['parent']);
        $isVirtual = ! array_filter($main, fn ($line) => ! $line['is_virtual']);
        $isBilling = $isVirtual || Settings::make()->get('tax/calculation/based_on', null, $storeId) === 'billing';
        $settings = Settings::make()->many([
            'tax/calculation/price_includes_tax', 'tax/calculation/shipping_includes_tax', 'tax/calculation/discount_tax', 'tax/classes/shipping_tax_class',
        ], $storeId);
        $deliveryClass = (int) $settings['tax/classes/shipping_tax_class'];
        $rates = Taxes::make()->forAddress([...array_column($main, 'tax_class'), $deliveryClass], $isBilling && $billing ? $billing : $address, (int) $cart->customer_group_id, $storeId);
        // the discounts are from the prices without a tax, or with it
        $priceOf = $settings['tax/calculation/discount_tax'] ? 'price_with_tax' : 'price';
        $shopPrices = array_column($lines, 'price', 'id');
        $sumsOf = fn (float $rate) => array_map(fn ($line) => [
            'price' => $this->cents($shopPrices[$line['id']] * $rate), 'qty' => $line['qty'], 'discount' => 0.0, 'class' => $line['tax_class'],
            'is_inside' => (bool) $settings['tax/calculation/price_includes_tax'],
        ], $main);
        foreach (['' => 1.0, 'own_' => $rate] as $own => $times) {
            $before = Taxes::make()->count($sumsOf($times), $rates, $storeId);
            foreach ($lines as $id => $line) {
                $lines[$id] = [
                    "{$own}price" => $before[$id]['price'] ?? 0.0, "{$own}row" => $before[$id]['row'] ?? 0.0,
                    "{$own}discount_price" => $before[$id][$priceOf] ?? 0.0, "{$own}row_with_tax" => $before[$id]['row_with_tax'] ?? 0.0,
                ] + $line;
            }
        }
        $main = array_intersect_key($lines, $main);
        $subtotal = $this->cents(array_sum(array_column($main, 'row')));
        // the delivery looks at the sums as they are in the shop
        $worth = $settings['tax/calculation/price_includes_tax'] ? $this->cents(array_sum(array_column($main, 'row_with_tax'))) : $subtotal;
        $physical = array_filter($main, fn ($line) => ! $line['is_virtual']);
        $rulesFor = fn (?string $chosen) => CartRules::make()->apply($lines, [
            'base_subtotal' => $subtotal, 'total_qty' => array_sum(array_column($physical, 'qty')),
            'weight' => array_sum(array_column($physical, 'row_weight')), 'shipping_method' => $chosen, 'payment_method' => $payment,
        ] + $address, (int) $cart->customer_group_id, $cart->customer_id, $storeId, $coupon, $rate);
        $rules = $rulesFor($method);
        $methods = $isVirtual ? [] : $this->methods($main, $rules, $worth, $address, $storeId);
        $chosen = $isVirtual ? null : ($method !== null && isset($methods[$method]) ? $method : array_key_first($methods));
        if ($chosen !== $method) {
            // a rule can be about the way of delivery
            $rules = $rulesFor($chosen);
            $methods = $isVirtual ? [] : $this->methods($main, $rules, $worth, $address, $storeId);
            $chosen = isset($methods[$chosen]) ? $chosen : null;
        }
        $shipping = $methods[$chosen]['price'] ?? 0.0;
        $sum = function (string $own, float $shipping, float $rate) use ($main, $rules, $rates, $sumsOf, $settings, $deliveryClass, $priceOf, $storeId): array {
            $delivery = ['price' => $shipping, 'qty' => 1, 'discount' => 0.0, 'class' => $deliveryClass, 'is_inside' => (bool) $settings['tax/calculation/shipping_includes_tax']];
            $delivery['discount'] = CartRules::make()->ofDelivery($rules['delivery'], Taxes::make()->count([$delivery], $rates, $storeId)[0][$priceOf], $rate);
            $sums = $sumsOf($rate);
            foreach ($sums as $id => $line) {
                $sums[$id]['discount'] = $rules['lines'][$id]["{$own}discount"];
            }
            $taxes = Taxes::make()->count($sums + ['shipping' => $delivery], $rates, $storeId);
            $ofProducts = array_diff_key($taxes, ['shipping' => 1]);
            $subtotal = $this->cents(array_sum(array_column($ofProducts, 'row')));
            $discount = $this->cents(array_sum(array_column($rules['lines'], "{$own}discount")) + $delivery['discount']);
            $tax = $this->cents(array_sum(array_column($taxes, 'tax')));
            $inside = $this->cents(array_sum(array_column($taxes, 'inside')));

            return [
                'subtotal' => $subtotal, 'discount' => $discount, 'shipping' => $taxes['shipping']['row'], 'shipping_discount' => $delivery['discount'], 'tax' => $tax,
                'subtotal_with_tax' => $this->cents(array_sum(array_column($ofProducts, 'row_with_tax'))), 'shipping_with_tax' => $taxes['shipping']['row_with_tax'],
                'total' => $this->cents($subtotal - $discount + $taxes['shipping']['row'] + $tax + $inside), 'taxes' => $taxes, 'rate' => $rate,
            ];
        };
        $base = $sum('', $shipping, 1.0);

        $own = $rate === 1.0 ? $base : $sum('own_', $this->cents($shipping * $rate), $rate);
        $credits = $this->credits($cart, $base, $own);

        return [
            // the same in the currency of the customer
            'own' => $own, 'credits' => $credits,
            'lines' => $lines, 'is_free' => $rules['is_free'], 'rules' => $rules['rules'], 'of_lines' => $rules['lines'], 'is_virtual' => $isVirtual,
            'is_tax_inside' => (bool) $settings['tax/calculation/price_includes_tax'], 'discount_labels' => $rules['labels'], 'method' => $chosen, 'methods' => array_values($methods), 'coupons' => $rules['coupons'],
            'weight' => array_sum(array_column($physical, 'row_weight')),
        ] + $base;
    }

    /** What is paid with the credits: the totals become less, everything else stays */
    protected function credits(Quote $cart, array &$base, array &$own): array
    {
        $this->tell($counted = new TotalsCounted($cart, $base['total']));
        $credits = [];
        foreach ($counted->credits as $code => $credit) {
            $amount = min($base['total'], $this->cents($credit['amount']));
            if ($amount <= 0) {
                continue;
            }
            // the last one pays the last cent in the other currency too
            $ownAmount = $amount === $base['total'] ? $own['total'] : min($own['total'], $this->cents($amount * $own['rate']));
            $base['total'] = $this->cents($base['total'] - $amount);
            $own['total'] = $this->cents($own['total'] - $ownAmount);
            $credits[$code] = ['label' => $credit['label'], 'amount' => $amount, 'own' => $ownAmount];
        }

        return $credits;
    }

    /**
     * In an order the credits are a discount of the products, in proportion to what each of them costs, and what is left of them is
     * a discount of the delivery: when Magento refunds a part of the delivery in another currency, it does not round its discount.
     */
    protected function spread(array $count): array
    {
        if (! $count['credits']) {
            return $count;
        }
        array_push($count['discount_labels'], ...array_column($count['credits'], 'label'));
        foreach (['' => 'amount', 'own_' => 'own'] as $own => $field) {
            $sums = $own ? $count['own'] : $count;
            $credit = $this->cents(array_sum(array_column($count['credits'], $field)));
            $worth = [];
            foreach (array_diff_key($sums['taxes'], ['shipping' => 1]) as $id => $line) {
                $worth[$id] = $line['row'] - $count['of_lines'][$id]["{$own}discount"] + $line['tax'] + $line['inside'];
            }
            $all = $this->cents(array_sum($worth));
            $ofProducts = min($credit, $all);
            $passed = $given = 0.0;
            foreach ($worth as $id => $one) {
                $passed += $one;
                // from the whole sum every time, so the cents of all the parts are the credit exactly
                $part = $this->cents($all > 0 ? $ofProducts * $passed / $all : 0) - $given;
                $given += $part;
                $count['of_lines'][$id]["{$own}discount"] = $this->cents($count['of_lines'][$id]["{$own}discount"] + $part);
            }
            $sums['shipping_discount'] = $this->cents($sums['shipping_discount'] + $credit - $ofProducts);
            $sums['discount'] = $this->cents($sums['discount'] + $credit);
            $own ? $count['own'] = $sums : $count = ['of_lines' => $count['of_lines']] + $sums;
        }

        return $count;
    }

    protected function methods(array $lines, array $rules, float $subtotal, array $address, int $storeId): array
    {
        foreach ($lines as $id => $line) {
            $lines[$id]['free'] = $rules['lines'][$id]['free'];
        }

        return Delivery::make()->methods([
            'lines' => $lines, 'subtotal' => $subtotal, 'is_free' => $rules['is_free'],
            'with_discount' => $subtotal - array_sum(array_column($rules['lines'], 'discount')),
        ], $address, $storeId);
    }

    /** @return array ID of the item => what the rules, the taxes and the delivery need to know */
    protected function lines(Quote $cart, int $storeId): array
    {
        // the prices and the stock of now
        $items = $this->table('quote_item')->where('quote_id', $cart->entity_id)->orderBy('item_id')->get()->keyBy('item_id');
        $sold = $items->whereNotNull('parent_item_id')->pluck('product_id', 'parent_item_id');
        $prices = Carts::make()->prices($items, (int) $cart->customer_group_id, $storeId);
        $classes = \Laragento\Models\CatalogProductEntity::forStore($storeId)->select('entity_id')->selectAttributes(['tax_class_id'])
            ->whereIntegerInRaw('entity_id', $items->pluck('product_id')->all())->pluck('tax_class_id', 'entity_id');
        $chosen = Options::make()->inCart($items->keys()->all());
        // without discounts and options
        $regular = Prices::make()->regular($items->whereNull('parent_item_id')->map(fn ($item) => (int) ($sold[$item->item_id] ?? $item->product_id))->unique()->values()->all(), $storeId);
        $lines = [];
        foreach ($items as $id => $item) {
            $parent = $item->parent_item_id ? (int) $item->parent_item_id : null;
            $lines[(int) $id] = [
                'id' => (int) $id, 'parent' => $parent, 'product' => (int) $item->product_id, 'sku' => $item->sku, 'type' => $item->product_type,
                'qty' => (float) $item->qty, 'price' => $parent ? 0.0 : $prices[$id], 'weight' => (float) $item->weight,
                'row_weight' => $parent || $item->is_virtual ? 0.0 : $item->weight * $item->qty, 'is_virtual' => (bool) $item->is_virtual,
                // the tax of a configurable product is the one of what is inside
                'tax_class' => (int) ($classes[$sold[$id] ?? $item->product_id] ?? 0), 'item' => $item, 'chosen' => $chosen[$id] ?? [],
                'shop_price' => $parent ? 0.0 : $regular[$sold[$id] ?? $item->product_id] ?? $prices[$id],
            ];
        }

        return $lines;
    }

    // the order

    /** Takes the products from the stock. @return array of ['product', 'sku', 'qty'] */
    protected function reserve(Quote $cart): array
    {
        // MySQL shows a transaction the data as it was at the first usual SELECT, so until the products are locked every SELECT locks too.
        // Otherwise an order that has waited for another one sees the old quantity, and the last product is sold twice
        $items = $this->table('quote_item')->where('quote_id', $cart->entity_id)->lockForUpdate()->get();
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
        $this->table('cataloginventory_stock_item')->whereIntegerInRaw('product_id', array_keys($sold))->orderBy('product_id')->lockForUpdate()->get(['item_id']);
        $cart->refresh();
        // with options the SKU in the cart is longer
        $skus = $this->table('catalog_product_entity')->whereIntegerInRaw('entity_id', array_keys($sold))->pluck('sku', 'entity_id');
        foreach ($sold as $id => $line) {
            $sold[$id]['sku'] = $skus[$id] ?? $line['sku'];
        }
        $enabled = \Laragento\Models\CatalogProductEntity::forStore((int) $cart->store_id)->select('entity_id')
            ->whereIntegerInRaw('entity_id', Catalog::make()->shown($items->pluck('product_id')->map(fn ($id) => (int) $id)->all(), (int) $cart->store_id))->whereAttribute('status', 1)->pluck('entity_id')->all();
        foreach ($items as $item) {
            if (! in_array((int) $item->product_id, array_map('intval', $enabled), true)) {
                throw new ModuleException("The product {$item->sku} is not for sale any more");
            }
        }
        foreach ($sold as $line) {
            if (Stock::make()->check($line['product'], $line['qty'], (int) $cart->customer_group_id, (int) $cart->store_id)) {
                throw new ModuleException("There are not enough {$line['sku']}");
            }
        }

        return array_values($sold);
    }

    protected function save(
        Quote $cart, string $email, array $address, array $billing, string $payment, array $count, array $sold, ?string $key, array $details
    ): string {
        $storeId = (int) $cart->store_id;
        $now = gmdate('Y-m-d H:i:s');
        $number = $this->nextNumber('order', $storeId);
        $store = $this->table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')
            ->join('store_website as w', 'w.website_id', '=', 's.website_id')->where('s.store_id', $storeId)
            ->first(['s.name as store', 'g.name as group', 'w.name as website', 'w.website_id']);
        $storeName = "{$store->website}\n{$store->group}\n{$store->store}";
        $first = $cart->customer_firstname ?? $billing['firstname'];
        $last = $cart->customer_lastname ?? $billing['lastname'];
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
        $about = Payments::make()->methods()[$payment] ?? $this->payment($payment, $storeId);
        $text = ['checkmo' => 'mailing_address', 'banktransfer' => 'instructions'][$payment] ?? null;
        $this->table('sales_order_payment')->insert($details['row'] + [
            'parent_id' => $orderId, 'method' => $payment, 'amount_ordered' => $own['total'], 'base_amount_ordered' => $count['total'],
            'shipping_amount' => $own['shipping'], 'base_shipping_amount' => $count['shipping'],
            'additional_information' => json_encode(['method_title' => $about['title']] + $details['about'] + array_filter([
                'payable_to' => $payment === 'checkmo' ? Settings::make()->get('payment/checkmo/payable_to', null, $storeId) : null,
                (string) $text => $text ? Settings::make()->get("payment/{$payment}/{$text}", null, $storeId) : null,
                'request' => (string) $key === '' ? null : $this->mark($key),
            ])),
        ]);
        if ($this->db()->getSchemaBuilder()->hasTable('sales_order_status_change_history')) {
            $this->table('sales_order_status_change_history')->insert(['order_id' => $orderId, 'status' => $status, 'created_at' => $now]);
        }
        $this->saveToGrid($orderId, $address, $billing, $payment, $count, $labels);
        $this->subtract($sold, $storeId, $number, $orderId);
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
        $this->table('sales_order_grid')->insert($row);
    }

    /** The stock: with Multi-Source Inventory a sold product is reserved until it is shipped */
    protected function subtract(array $sold, int $storeId, string $number, int $orderId): void
    {
        if (Inventory::make()->isOn()) {
            $changes = array_map(fn ($line) => -$line['qty'], array_column($sold, null, 'product'));
            Inventory::make()->reserve($changes, $storeId, 'order_placed', $orderId, $number);
            array_push(self::$soldOut, ...array_map(fn ($id) => "cat_p_{$id}", Stock::make()->follow(array_keys($changes), $storeId)));

            return;
        }
        if (! Settings::make()->isOn('cataloginventory/options/can_subtract')) {
            return;
        }
        foreach ($sold as $line) {
            // null is a product that nobody counts
            if (Stock::make()->subtract($line['product'], $line['qty'])) {
                self::$soldOut[] = "cat_p_{$line['product']}";
            }
        }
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

    protected function payment(string $code, int $storeId): array
    {
        $texts = $code === 'checkmo' ? ['payable_to' => 'Make Check payable to: ', 'mailing_address' => 'Send Check to: '] : ['instructions' => ''];
        $lines = [];
        foreach ($texts as $field => $label) {
            $text = Settings::make()->get("payment/{$code}/{$field}", null, $storeId);
            $lines[] = $text ? $label.$text : null;
        }

        return ['code' => $code, 'title' => Settings::make()->get("payment/{$code}/title", null, $storeId), 'text' => implode("\n", array_filter($lines))];
    }

    /** The same sums in the main currency of the shop */
    protected function base(array $sums): array
    {
        return array_combine(array_map(fn ($key) => "base_{$key}", array_keys($sums)), $sums);
    }
}
