<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/**
 * "My Orders" of a customer, and any order with its documents for the back office. New orders: see Checkout.
 *
 * Orders::make()->get('000000001')                                  any order by its number: check first who asks
 * Orders::make()->get('000000001', ['items', 'invoices'])           with these parts, Orders::make()->full('000000001') has all of them
 * Orders::make()->get($customer, '000000001')                       for the page of a customer: null when it is an order of somebody else
 */
class Orders extends Module
{
    /** What can be added to an order: the new keys */
    /** Parts of an order that the customer may see too => the name of the table */
    public const DOCUMENTS = ['invoices' => 'invoice', 'shipments' => 'shipment', 'creditmemos' => 'creditmemo'];

    public const PARTS = ['items', 'addresses', 'payment', 'invoices', 'shipments', 'creditmemos', 'history'];

    private const STATES = ['invoice' => [1 => 'pending', 2 => 'paid', 3 => 'canceled'], 'creditmemo' => [1 => 'pending', 2 => 'refunded', 3 => 'canceled']];

    /**
     * @return array{items: array, total: int, page: int, pages: int}
     */
    public function ofCustomer(CustomerEntity $customer, int $page = 1, int $perPage = 10): array
    {
        return $this->ofCustomers([$customer->entity_id], $page, $perPage);
    }

    /**
     * The orders of several customers together, such as of one company
     *
     * @param int[] $customers IDs
     * @return array{items: array, total: int, page: int, pages: int} each one has "customer" too
     */
    public function ofCustomers(array $customers, int $page = 1, int $perPage = 10): array
    {
        if ($perPage < 1 || $perPage > 100) {
            throw new ModuleException('A page has from 1 to 100 orders');
        }
        $query = $this->table('sales_order')->whereIn('customer_id', $customers);
        $total = $query->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $rows = $query->orderByDesc('created_at')->orderByDesc('entity_id')->forPage($page, $perPage)->get();
        $statuses = $this->statuses($rows->pluck('status')->all());

        return [
            'items' => $rows->map(fn ($row) => $this->short($row, $statuses) + ['customer' => (int) $row->customer_id])->all(),
            'total' => $total, 'page' => $page, 'pages' => $pages,
        ];
    }

    /**
     * An order by its number, as find(). With a customer first it is only an own order, with its products, sums and addresses.
     *
     * @param CustomerEntity|int|string $customer the customer, or the number of the order (an integer is its ID)
     * @param string|string[] $number the number when the customer is first, otherwise the parts to add, from PARTS
     */
    public function get(CustomerEntity|int|string $customer, string|array $number = [], array $with = []): ?array
    {
        if (! $customer instanceof CustomerEntity) {
            return $this->find($customer, (array) $number);
        }
        if (! is_string($number)) {
            throw new ModuleException('Which order of the customer? Its number is needed');
        }

        $row = $this->table('sales_order')->where('customer_id', $customer->entity_id)->where('increment_id', $number)->first();
        return $row ? $this->show($row, $with) : null;
    }

    /**
     * The order of somebody without an account, who knows its number, the last name of the payer and the e-mail or the postcode. Limit how
     * often one address may ask: the numbers go one after another.
     *
     * @return array|null the same as get() for a customer
     */
    public function ofGuest(string $number, string $lastname, string $proof, int|string|null $store = null, array $with = []): ?array
    {
        $simple = fn (?string $text) => mb_strtolower(trim((string) $text));
        $row = $this->table('sales_order')->where('increment_id', trim($number))->orderByDesc('entity_id')->first();
        if (! $row || $simple($lastname) === '' || $simple($proof) === '' || $this->websiteId((int) $row->store_id) !== $this->websiteId($this->storeId($store))) {
            return null;
        }
        $payer = $this->table('sales_order_address')->where('parent_id', $row->entity_id)->where('address_type', 'billing')->first(['lastname', 'email', 'postcode']);
        $isRight = $payer && $simple($payer->lastname) === $simple($lastname)
            && in_array($simple($proof), [$simple($payer->email ?? $row->customer_email), $simple($payer->postcode)], true);

        return $isRight ? $this->show($row, $with) : null;
    }

    /** What the customer sees of an order */
    protected function show(object $row, array $with): array
    {
        $documents = [];
        foreach ($with as $part) {
            $documents[$part] = isset(self::DOCUMENTS[$part]) ? $this->documents(self::DOCUMENTS[$part], 'order_id', (int) $row->entity_id)
                : throw new ModuleException("An order of a customer has no part \"{$part}\"");
        }
        $addresses = $this->addresses((int) $row->entity_id);

        return $this->short($row, $this->statuses([$row->status])) + [
            'items' => $this->table('sales_order_item')->where('order_id', $row->entity_id)->whereNull('parent_item_id')
                ->orderBy('item_id')->get()->map(fn ($item) => [
                    'sku' => $item->sku, 'name' => $item->name, 'qty' => (float) $item->qty_ordered,
                    'price' => (float) $item->price, 'total' => (float) $item->row_total,
                    'price_with_tax' => (float) $item->price_incl_tax, 'total_with_tax' => (float) $item->row_total_incl_tax, 'choice' => $this->choice($item),
                ])->all(),
        ] + $this->sums($row) + [
            'shipping_method' => $row->shipping_description,
            'shipping_address' => $addresses['shipping'], 'billing_address' => $addresses['billing'],
        ] + $documents;
    }

    /**
     * "Reorder": the products of an old order go to a cart, with the prices of today
     *
     * @return string[] the names of those that cannot be bought now
     */
    public function again(CustomerEntity $customer, string $number, \Laragento\Models\Quote $cart): array
    {
        $order = $this->table('sales_order')->where('customer_id', $customer->entity_id)->where('increment_id', $number)->value('entity_id')
            ?? throw new ModuleException('There is no such order');
        $codes = $this->table('eav_attribute')->where('entity_type_id', 4)->pluck('attribute_code', 'attribute_id');
        $missed = [];
        foreach ($this->table('sales_order_item')->where('order_id', $order)->whereNull('parent_item_id')->orderBy('item_id')->get() as $item) {
            $choice = [];
            $chosen = json_decode((string) $item->product_options, true) ?: [];
            foreach ($chosen['info_buyRequest']['super_attribute'] ?? [] as $attribute => $option) {
                $choice[$codes[$attribute] ?? $attribute] = $option;
            }
            try {
                Carts::make()->add($cart, (int) $item->product_id, (float) $item->qty_ordered, $choice, array_column($chosen['options'] ?? [], 'option_value', 'option_id'));
            } catch (ModuleException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $missed[] = $item->name;
            }
        }

        return $missed;
    }

    /**
     * Any order: a text is its number, an integer is its ID. The money is in the currency of the order.
     *
     * @param string[] $with from PARTS
     */
    public function find(int|string $order, array $with = []): ?array
    {
        $row = $this->table('sales_order')->where(is_int($order) ? 'entity_id' : 'increment_id', $order)->orderByDesc('entity_id')->first();
        if ($unknown = array_diff($with, self::PARTS)) {
            throw new ModuleException('An order has no part "'.reset($unknown).'", there are '.implode(', ', self::PARTS));
        }
        if (! $row) {
            return null;
        }
        $id = (int) $row->entity_id;
        $result = ['id' => $id] + $this->short($row, $this->statuses([$row->status])) + [
            'state' => $row->state, 'store' => (int) $row->store_id,
            'customer' => $row->customer_id === null ? null : (int) $row->customer_id, 'email' => $row->customer_email,
            'name' => trim("{$row->customer_firstname} {$row->customer_lastname}"), 'coupon' => $row->coupon_code,
        ] + $this->sums($row) + [
            'paid' => (float) $row->total_paid, 'refunded' => (float) $row->total_refunded, 'shipping_method' => $row->shipping_description,
        ];
        foreach ($with as $part) {
            $result[$part] = match ($part) {
                'items' => $this->items($id),
                'addresses' => $this->addresses($id),
                'payment' => $this->payment($id),
                'invoices' => $this->documents('invoice', 'order_id', $id),
                'shipments' => $this->documents('shipment', 'order_id', $id),
                'creditmemos' => $this->documents('creditmemo', 'order_id', $id),
                'history' => $this->history($id),
            };
        }

        return $result;
    }

    /** An order with everything about it */
    public function full(int|string $order): ?array
    {
        return $this->find($order, self::PARTS);
    }

    /** One invoice by its number (a text) or ID (a number): number, date, state, the sums, items, and 'order' with the number of the order */
    public function invoice(int|string $number): ?array
    {
        return $this->documents('invoice', is_int($number) ? 'entity_id' : 'increment_id', $number)[0] ?? null;
    }

    /** One shipment by its number, with 'tracks' */
    public function shipment(string $number): ?array
    {
        return $this->documents('shipment', 'increment_id', $number)[0] ?? null;
    }

    public function creditmemo(string $number): ?array
    {
        return $this->documents('creditmemo', 'increment_id', $number)[0] ?? null;
    }

    /**
     * An order that is not paid and not shipped is not needed any more: its products are in the stock again, and its coupon can be used again
     *
     * @return bool false when it cannot be canceled, or is canceled already
     */
    public function cancel(string $number, string $comment = ''): bool
    {
        $products = [];
        $order = $this->db()->transaction(function () use ($number, $comment, &$products) {
            $order = $this->table('sales_order')->where('increment_id', $number)->orderByDesc('entity_id')->lockForUpdate()->first();
            if (! $order || ! in_array($order->state, ['new', 'pending_payment', 'payment_review'], true) || $order->total_invoiced > 0 || $order->total_paid > 0) {
                return null;
            }
            $items = $this->table('sales_order_item')->where('order_id', $order->entity_id)->orderBy('item_id')->get();
            $parents = $items->pluck('parent_item_id')->filter()->flip();
            $sold = [];
            foreach ($items as $item) {
                // Magento does not count what is inside of a configurable product
                $item->parent_item_id || $this->table('sales_order_item')->where('item_id', $item->item_id)->update([
                    'qty_canceled' => $item->qty_ordered, 'tax_canceled' => $item->base_tax_amount,
                    'discount_tax_compensation_canceled' => $item->discount_tax_compensation_amount,
                ]);
                if (! isset($parents[$item->item_id]) && $item->product_id) {
                    $sold[(int) $item->product_id] = ($sold[(int) $item->product_id] ?? 0) + (float) $item->qty_ordered;
                }
            }
            $canceled = [];
            foreach (['', 'base_'] as $base) {
                $canceled += [
                    "{$base}subtotal_canceled" => $order->{"{$base}subtotal"}, "{$base}tax_canceled" => $order->{"{$base}tax_amount"},
                    "{$base}shipping_canceled" => $order->{"{$base}shipping_amount"}, "{$base}discount_canceled" => abs((float) $order->{"{$base}discount_amount"}),
                    "{$base}total_canceled" => $order->{"{$base}grand_total"},
                ];
            }
            $this->table('sales_order')->where('entity_id', $order->entity_id)->update($canceled);
            $this->setState((int) $order->entity_id, 'canceled');
            $comment === '' || $this->comment((int) $order->entity_id, $comment);
            $this->backToStock($sold, $order);
            $this->forgetRules($order);
            $products = array_keys($sold);

            return $order;
        });
        if (! $order) {
            return false;
        }
        Cache::make()->clearTags(array_map(fn ($id) => "cat_p_{$id}", $products));
        $this->tell(new \Laragento\Events\OrderCanceled($order->increment_id, (int) $order->store_id));

        return true;
    }

    /** "Hold" in Magento: nobody can ship or invoice the order until release(). False when its state does not allow it */
    public function hold(string $number, string $comment = ''): bool
    {
        return $this->db()->transaction(function () use ($number, $comment) {
            $order = $this->table('sales_order')->where('increment_id', $number)->orderByDesc('entity_id')->lockForUpdate()->first(['entity_id', 'state', 'status']);
            if (! $order || ! in_array($order->state, ['new', 'processing'], true)) {
                return false;
            }
            $this->table('sales_order')->where('entity_id', $order->entity_id)->update(['hold_before_state' => $order->state, 'hold_before_status' => $order->status]);
            $this->setState((int) $order->entity_id, 'holded');
            $comment === '' || $this->comment((int) $order->entity_id, $comment);

            return true;
        });
    }

    /** "Unhold" in Magento: the order goes on from the state it had before. False when it is not on hold */
    public function release(string $number, string $comment = ''): bool
    {
        return $this->db()->transaction(function () use ($number, $comment) {
            $order = $this->table('sales_order')->where('increment_id', $number)->orderByDesc('entity_id')->lockForUpdate()->first(['entity_id', 'state', 'hold_before_state', 'hold_before_status']);
            if ($order?->state !== 'holded') {
                return false;
            }
            $this->setState((int) $order->entity_id, $order->hold_before_state ?: 'new', $order->hold_before_status);
            $this->table('sales_order')->where('entity_id', $order->entity_id)->update(['hold_before_state' => null, 'hold_before_status' => null]);
            $comment === '' || $this->comment((int) $order->entity_id, $comment);

            return true;
        });
    }

    /**
     * A note in the history of an order. $about is 'order', 'invoice', 'shipment' or 'creditmemo'
     *
     * @param bool $isTold the customer has got it by e-mail, which is your work; this only marks it
     * @param bool $isVisible the customer sees it in the account
     */
    public function comment(int $order, string $text, string $about = 'order', ?string $status = null, bool $isTold = false, bool $isVisible = false): void
    {
        $this->table('sales_order_status_history')->insert([
            'parent_id' => $order, 'is_customer_notified' => (int) $isTold, 'is_visible_on_front' => (int) $isVisible, 'comment' => $text, 'entity_name' => $about,
            'status' => $status ?? $this->table('sales_order')->where('entity_id', $order)->value('status'), 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /** Only writes it; the sums and the stock are the work of cancel() and Invoices */
    public function setState(int $order, string $state, ?string $status = null): void
    {
        $status ??= $this->statusOf($state);
        $now = gmdate('Y-m-d H:i:s');
        $this->table('sales_order')->where('entity_id', $order)->update(['state' => $state, 'status' => $status, 'updated_at' => $now]);
        $this->table('sales_order_grid')->where('entity_id', $order)->update(['status' => $status, 'updated_at' => $now]);
        if ($this->db()->getSchemaBuilder()->hasTable('sales_order_status_change_history')) {
            $this->table('sales_order_status_change_history')->insert(['order_id' => $order, 'status' => $status, 'created_at' => $now]);
        }
    }

    /** The status of a state, Stores > Order Status can have another one */
    public function statusOf(string $state): string
    {
        return $this->table('sales_order_status_state')->where('state', $state)->where('is_default', 1)->value('status') ?? $state;
    }

    /** Needs a login to be seen */
    public function isOfCustomer(string $number): bool
    {
        return $this->table('sales_order')->where('increment_id', $number)->whereNotNull('customer_id')->exists();
    }

    // inside

    /** @param array<int, float> $sold product => quantity */
    protected function backToStock(array $sold, object $order): void
    {
        ksort($sold);
        if (Inventory::make()->isOn()) {
            Inventory::make()->reserve($sold, (int) $order->store_id, 'order_canceled', (int) $order->entity_id, (string) $order->increment_id);
            Stock::make()->follow(array_keys($sold), (int) $order->store_id);

            return;
        }
        // what the order has taken comes back, as in Magento: the setting "back in stock" is only about the status "In Stock"
        if (Settings::make()->isOn('cataloginventory/options/can_subtract')) {
            foreach ($sold as $product => $qty) {
                Stock::make()->giveBack($product, $qty, Settings::make()->isOn('cataloginventory/options/can_back_in_stock'));
            }
        }
    }

    /** The price rules and the coupon were not used */
    protected function forgetRules(object $order): void
    {
        $less = fn ($query) => $query->where('times_used', '>', 0)->decrement('times_used');
        $rules = array_filter(array_map('intval', explode(',', (string) $order->applied_rule_ids)));
        $less($this->table('salesrule')->whereIntegerInRaw('rule_id', $rules));
        $coupon = $order->coupon_code ? $this->firstInAnyCase(fn () => $this->table('salesrule_coupon'), 'code', $order->coupon_code)?->coupon_id : null;
        $coupon && $less($this->table('salesrule_coupon')->where('coupon_id', $coupon));
        if ($order->customer_id) {
            $less($this->table('salesrule_customer')->whereIntegerInRaw('rule_id', $rules)->where('customer_id', $order->customer_id));
            $coupon && $less($this->table('salesrule_coupon_usage')->where('coupon_id', $coupon)->where('customer_id', $order->customer_id));
        }
    }

    /** The size and the color, and the options that the customer has chosen or written: name => value */
    protected function choice(object $item): array
    {
        $options = json_decode((string) $item->product_options, true) ?: [];

        // Magento keeps the values of its options ready for a page
        return array_column($options['attributes_info'] ?? [], 'value', 'label')
            + array_map(fn ($value) => html_entity_decode((string) $value, ENT_QUOTES), array_column($options['options'] ?? [], 'value', 'label'));
    }

    protected function items(int $order): array
    {
        $rows = $this->table('sales_order_item')->where('order_id', $order)->orderBy('item_id')->get();
        $inside = $rows->whereNotNull('parent_item_id')->groupBy('parent_item_id');
        $item = fn (object $row) => [
            'id' => (int) $row->item_id, 'product' => $row->product_id === null ? null : (int) $row->product_id, 'type' => $row->product_type,
            'sku' => $row->sku, 'name' => $row->name, 'qty' => (float) $row->qty_ordered, 'invoiced' => (float) $row->qty_invoiced,
            'shipped' => (float) $row->qty_shipped, 'refunded' => (float) $row->qty_refunded, 'canceled' => (float) $row->qty_canceled,
            'price' => (float) $row->price, 'tax' => (float) $row->tax_amount, 'discount' => (float) $row->discount_amount, 'total' => (float) $row->row_total,
            'price_with_tax' => (float) $row->price_incl_tax, 'total_with_tax' => (float) $row->row_total_incl_tax,
        ];

        return $rows->whereNull('parent_item_id')->values()->map(fn ($row) => $item($row) + [
            'choice' => $this->choice($row),
            // what is in a bundle; a configurable product has its variant here
            'inside' => ($inside[$row->item_id] ?? collect())->map($item)->values()->all(),
        ])->all();
    }

    /** @return array{shipping: ?array, billing: ?array} */
    protected function addresses(int $order): array
    {
        $rows = $this->table('sales_order_address')->where('parent_id', $order)->get()->keyBy('address_type');

        return ['shipping' => $this->address($rows['shipping'] ?? null), 'billing' => $this->address($rows['billing'] ?? null)];
    }

    protected function address(?object $row): ?array
    {
        return $row ? [
            'name' => trim("{$row->firstname} {$row->lastname}"),
            'street' => $row->street, 'city' => $row->city, 'region' => $row->region,
            'postcode' => $row->postcode, 'country' => $row->country_id, 'phone' => $row->telephone,
        ] : null;
    }

    /** Only the method and the sums: the other fields can have data of cards */
    protected function payment(int $order): ?array
    {
        $row = $this->table('sales_order_payment')->where('parent_id', $order)->orderBy('entity_id')->first();
        $about = json_decode((string) $row?->additional_information, true) ?: [];

        return $row ? [
            'method' => $row->method, 'title' => $about['method_title'] ?? $row->method, 'account' => $about['account'] ?? null,
            'ordered' => (float) $row->amount_ordered, 'paid' => (float) $row->amount_paid, 'refunded' => (float) $row->amount_refunded,
        ] : null;
    }

    protected function history(int $order): array
    {
        $rows = $this->table('sales_order_status_history')->where('parent_id', $order)->orderBy('created_at')->orderBy('entity_id')->get();
        $statuses = $this->statuses($rows->pluck('status')->filter()->unique()->values()->all());

        return $rows->map(fn ($row) => [
            'date' => $row->created_at, 'status' => $statuses[$row->status] ?? $row->status, 'comment' => $row->comment,
            // may the customer see it?
            'is_visible' => (bool) $row->is_visible_on_front, 'is_sent' => (bool) $row->is_customer_notified,
        ])->all();
    }

    /** @param string $type invoice, shipment or creditmemo */
    protected function documents(string $type, string $column, int|string $value): array
    {
        $rows = $this->table("sales_{$type} as d")->join('sales_order as o', 'o.entity_id', '=', 'd.order_id')
            ->where("d.{$column}", $value)->orderBy('d.entity_id')->get(['d.*', 'o.increment_id as order_number']);
        $ids = $rows->pluck('entity_id')->all();
        // what is inside of a configurable product or a bundle has a row too
        $items = $ids ? $this->table("sales_{$type}_item as i")->join('sales_order_item as o', 'o.item_id', '=', 'i.order_item_id')
            ->whereIntegerInRaw('i.parent_id', $ids)->whereNull('o.parent_item_id')->orderBy('i.entity_id')->get(['i.*', 'o.product_options'])->groupBy('parent_id') : [];
        $tracks = $ids && $type === 'shipment' ? $this->table('sales_shipment_track')->whereIntegerInRaw('parent_id', $ids)->orderBy('entity_id')
            ->get()->groupBy('parent_id') : [];

        return $rows->map(fn ($row) => [
            'number' => $row->increment_id, 'date' => substr($row->created_at, 0, 10), 'order' => $row->order_number,
        ] + ($type === 'shipment' ? [
            'qty' => (float) $row->total_qty,
            'tracks' => ($tracks[$row->entity_id] ?? collect())->map(fn ($track) => [
                'carrier' => $track->carrier_code, 'title' => $track->title, 'number' => $track->track_number,
            ])->all(),
        ] : [
            'state' => self::STATES[$type][$row->state] ?? null, 'grand_total' => (float) $row->grand_total, 'currency' => $row->order_currency_code,
        ] + $this->sums($row)) + [
            'items' => ($items[$row->entity_id] ?? collect())->map(fn ($item) => [
                'sku' => $item->sku, 'name' => $item->name, 'qty' => (float) $item->qty,
                'price' => (float) $item->price, 'total' => (float) $item->row_total,
            ] + (isset($item->row_total_incl_tax) ? ['total_with_tax' => (float) $item->row_total_incl_tax] : []) + ['choice' => $this->choice($item)])->all(),
        ])->all();
    }

    protected function sums(object $row): array
    {
        return [
            'subtotal' => (float) $row->subtotal, 'shipping' => (float) $row->shipping_amount,
            'discount' => (float) $row->discount_amount, 'tax' => (float) $row->tax_amount,
            // a shop with taxes inside of the prices shows these
            'subtotal_with_tax' => (float) $row->subtotal_incl_tax, 'shipping_with_tax' => (float) $row->shipping_incl_tax,
        ];
    }

    protected function short(object $row, array $statuses): array
    {
        return [
            'number' => $row->increment_id, 'date' => substr($row->created_at, 0, 10),
            'status' => $statuses[$row->status] ?? $row->status, 'grand_total' => (float) $row->grand_total,
            'currency' => $row->order_currency_code,
        ];
    }

    protected function statuses(array $codes): array
    {
        return $this->table('sales_order_status')->whereIn('status', $codes)->pluck('label', 'status')->all();
    }
}
