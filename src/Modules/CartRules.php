<?php

namespace Laragento\Modules;

/**
 * Marketing > Cart Price Rules, with coupons. Checkout uses it.
 *
 * It knows the conditions about the sum, the quantity, the weight and the address of the cart, and about the products in it;
 * all four actions of the admin panel, the discount of the delivery and free delivery. A rule with anything else stops the
 * checkout with an exception: a customer must not see another price here than in Magento.
 *
 * @phpstan-type Line array{id: int, parent: ?int, product: int, sku: string, type: string, qty: float, price: float, row: float, row_weight: float}
 */
class CartRules extends Module
{
    private const CONDITION = 'Magento\\SalesRule\\Model\\Rule\\Condition\\';

    private const ADDRESS_FIELDS = [
        'base_subtotal', 'total_qty', 'weight', 'payment_method', 'shipping_method', 'postcode', 'region', 'region_id', 'country_id',
    ];

    /** @var array<int, array> every line of the cart, the products inside others too */
    protected array $lines = [];

    protected array $address = [];

    protected int $storeId = 0;

    /** @var array<int, array> */
    protected array $children = [];

    /** @var array<string, array{0: string, 1: mixed}> type of the field and the value, by "product/attribute" */
    protected array $values = [];

    /** @var array<int, float> ID of the line => its price in the currency that is counted now */
    protected array $prices = [];

    /** Rate of this currency; the sums of the rules are in the base one */
    protected float $rate = 1.0;

    /** @var array<int, array<int, float>> rule => line => its part of a discount for the whole cart, in the base currency */
    protected array $shares = [];

    /** The rules for one cart: an object of its own, so another cart does not see it */
    protected function ofCart(array $lines, array $address, int $storeId): static
    {
        $cart = clone $this;
        [$cart->lines, $cart->address, $cart->storeId] = [$lines, $address, $storeId];
        $cart->prices = array_map(fn ($line) => $line['discount_price'], $lines);
        foreach ($lines as $line) {
            if ($line['parent']) {
                $cart->children[$line['parent']][] = $line;
            }
        }

        return $cart;
    }

    /**
     * @param array $lines ID => line
     * @param array $address with base_subtotal, total_qty, weight, shipping_method, payment_method and the fields of the address
     * @param float $rate of the currency of the customer; a line has 'own_discount_price' in it
     * @return array{lines: array, rules: int[], labels: string[], is_free: bool, delivery: array} a line has 'discount', 'own_discount' (in the
     *   currency of the customer), 'percent', 'rules' and 'free' (true, or how many of them are delivered free); 'delivery' is for ofDelivery()
     */
    public function apply(
        array $lines, array $address, int $group, ?int $customerId, int $storeId, ?string $coupon = null, float $rate = 1.0
    ): array {
        // the checkout applies them twice when a way of delivery is not chosen yet
        $rules = Cache::make()->each("cart_rules.{$group}.{$customerId}.{$storeId}.{$coupon}", [0],
            fn () => [$this->rules($group, $customerId, $storeId, $coupon)], isLive: true)[0];
        $cart = $this->ofCart($lines, $address, $storeId);
        $result = $cart->run($rules);
        $own = $result;
        if ($rate !== 1.0) {
            // the same rules again: the cents are rounded in each currency on their own, as in Magento
            $cart->rate = $rate;
            $cart->prices = array_map(fn ($line) => $line['own_discount_price'], $lines);
            $own = $cart->run($rules);
        }
        foreach ($own['lines'] as $id => $line) {
            $result['lines'][$id]['own_discount'] = $line['discount'];
        }

        return $result;
    }

    /** The discount of the delivery: rules with "Apply to Shipping Amount" */
    public function ofDelivery(array $rules, float $price, float $rate = 1.0): float
    {
        $discount = 0.0;
        foreach ($rules as $rule) {
            $more = $rule->simple_action === 'by_percent' ? ($price - $discount) * min(100, $rule->discount_amount) / 100 : $rule->discount_amount * $rate;
            $discount = $this->cents(min($discount + $more, $price));
            if ($rule->stop_rules_processing) {
                break;
            }
        }

        return $discount;
    }

    /** The rule of a coupon that can be used now, or null. @return object{rule_id: int, name: string, coupon_id: int}|null */
    public function coupon(string $code, int $group, ?int $customerId, int $storeId): ?object
    {
        foreach ($code === '' ? [] : $this->rules($group, $customerId, $storeId, $code) as $rule) {
            if (isset($rule->coupon_id)) {
                return $rule;
            }
        }

        return null;
    }

    protected function run(array $rules): array
    {
        // the products that the rules are about go first: it decides which of them gets the last cent
        $order = [];
        foreach ($rules as $rule) {
            foreach ($this->lines as $id => $line) {
                if ($this->known($rule, fn () => $this->matches($rule->actions, $line))) {
                    $order[$id] = true;
                }
            }
        }
        $rules = array_filter($rules, fn ($rule) => $this->known($rule, fn () => $this->isFor($rule)));
        $order = array_keys($order + array_fill_keys(array_keys($this->lines), true));
        $result = array_map(fn () => ['discount' => 0.0, 'percent' => 0.0, 'rules' => [], 'free' => false], $this->lines);
        $isStopped = $rest = $applied = [];
        foreach ($rules as $rule) {
            $isFixed = $rule->simple_action === 'cart_fixed';
            $isBuy = $rule->simple_action === 'buy_x_get_y';
            if ($rule->apply_to_shipping && ($isFixed || $isBuy)) {
                throw $this->unknown($rule);
            }
            $mine = array_filter($order, fn ($id) => ! $this->lines[$id]['parent'] && $this->matches($rule->actions, $this->lines[$id]));
            if ($isFixed) {
                $shares = $this->shares($rule, $mine, $result, $isStopped);
            }
            foreach ($mine as $id) {
                $line = $this->lines[$id];
                if (isset($isStopped[$id])
                    || ($isBuy && $rule->discount_step >= $line['qty']) || (! $isBuy && ! $isFixed && $rule->discount_step > $line['qty'])
                ) {
                    continue;
                }
                $discount = $isFixed ? $shares[$id] : $this->discount($rule, $line, $result[$id]);
                $key = (string) $result[$id]['percent'];
                if ($key && $line['row'] > 0) {
                    $discount += $rest[$key] ?? 0;
                    $rest[$key] = $discount - $this->cents($discount);
                }
                $result[$id]['discount'] = min($result[$id]['discount'] + $this->cents($discount), $this->prices[$id] * $line['qty']);
                $result[$id]['rules'][] = $applied[] = (int) $rule->rule_id;
                if ($rule->stop_rules_processing) {
                    $isStopped[$id] = true;
                }
            }
        }

        $delivery = array_values(array_filter($rules, fn ($rule) => $rule->apply_to_shipping));
        $applied = [...$applied, ...array_map(fn ($rule) => (int) $rule->rule_id, $delivery)];

        return [
            'delivery' => $delivery,
            'coupons' => array_values(array_filter(array_map(
                fn ($rule) => in_array((int) $rule->rule_id, $applied, true) ? $rule->code ?? null : null, $rules
            ))),
            'rules' => array_values(array_unique($applied)),
            'labels' => $this->labels($rules, $applied),
        ] + $this->freeDelivery($rules, $result);
    }

    /** A sum for the whole cart is divided between the products by what they cost after the discounts before it */
    protected function shares(object $rule, array $ids, array $result, array $isStopped): array
    {
        if ($this->rate !== 1.0) {
            $ids = array_filter($ids, fn ($id) => ! isset($isStopped[$id]));

            return array_map(fn ($id) => min($this->cents($this->shares[$rule->rule_id][$id] * $this->rate), $this->prices[$id] * $this->qty($rule, $this->lines[$id])),
                array_combine($ids, $ids));
        }
        $sums = [];
        foreach ($ids as $id) {
            $sums[$id] = $this->qty($rule, $this->lines[$id]) * $this->prices[$id];
        }
        $total = array_sum($sums) - array_sum(array_map(fn ($id) => $result[$id]['discount'], $ids));
        $left = (float) $rule->discount_amount;
        $rest = 0.000001;
        $shares = [];
        $number = count($ids);
        foreach ($ids as $id) {
            if (isset($isStopped[$id])) {
                // it is counted in the sum, but its part is given to nobody
                continue;
            }
            $share = $total != 0 ? $rule->discount_amount * min(1, ($sums[$id] - $result[$id]['discount']) / $total) : 0;
            if ($share) {
                $share += $rest;
                $rest = $share - $this->cents($share);
            }
            $share = $this->cents($share);
            $this->shares[$rule->rule_id][$id] = $share;
            $share = min($share, $sums[$id]);
            if ($number-- <= 1) {
                $share = min($share, $left);
            }
            $left = $this->cents($left - $share);
            $shares[$id] = max(0, $share);
        }

        return $shares;
    }

    protected function qty(object $rule, array $line): float
    {
        return $rule->discount_qty > 0 ? min($line['qty'], (float) $rule->discount_qty) : $line['qty'];
    }

    protected function discount(object $rule, array $line, array &$result): float
    {
        $qty = $this->qty($rule, $line);
        $amount = (float) $rule->discount_amount;
        $price = $this->prices[$line['id']];
        $step = (float) $rule->discount_step;
        if ($rule->simple_action === 'buy_x_get_y') {
            if (! $step || $amount > $step) {
                return 0;
            }
            $periods = floor($qty / ($step + $amount));

            return ($periods * $amount + max(0, $qty - $periods * ($step + $amount) - $step))
                * max(0, $price - $result['discount'] / $line['qty']);
        }
        if ($step) {
            $qty = floor($qty / $step) * $step;
        }
        if ($rule->simple_action === 'by_fixed') {
            return min($price * $line['qty'] - $result['discount'], $amount * $this->rate * $qty);
        }
        $percent = min(100, $amount);
        if (! ($rule->discount_qty > 0) || $rule->discount_qty >= $qty) {
            $result['percent'] = min(100, $result['percent'] + $percent);
        }

        return $this->cents(($qty * $price - $result['discount']) * $percent / 100);
    }

    /** Free delivery is for some products, or for the whole cart when one product matches */
    protected function freeDelivery(array $rules, array $result): array
    {
        $isAll = true;
        foreach ($this->lines as $id => $line) {
            if ($line['parent']) {
                continue;
            }
            $isFree = false;
            foreach ($rules as $rule) {
                if (! $this->matches($rule->actions, $line)) {
                    continue;
                }
                $isFree = $isFree || (int) $rule->simple_free_shipping === 2;
                if ((int) $rule->simple_free_shipping === 1) {
                    $result[$id]['free'] = $rule->discount_qty > 0 ? (float) $rule->discount_qty : true;
                }
                if ($rule->stop_rules_processing) {
                    break;
                }
            }
            if ($isFree) {
                return ['lines' => $result, 'is_free' => true];
            }
            $isAll = $isAll && $result[$id]['free'];
        }

        return ['is_free' => $isAll && $this->lines !== []] + ['lines' => $result];
    }

    protected function isFor(object $rule): bool
    {
        $address = $this->address;
        // a rule about some products has its conditions about the sum of these products, as in the newest Magento
        if (! empty($rule->actions['conditions'])) {
            $lines = array_filter($this->lines, fn ($line) => ! $line['parent'] && $this->matches($rule->actions, $line));
            if ($lines) {
                $address['base_subtotal'] = array_sum(array_column($lines, 'row'));
                $address['total_qty'] = array_sum(array_column($lines, 'qty'));
                $address['weight'] = array_sum(array_column($lines, 'row_weight'));
            }
        }

        return $this->isTrue($rule->conditions, fn ($condition) => $this->check($condition, $address));
    }

    /** One condition about the whole cart */
    protected function check(array $condition, array $address): bool
    {
        switch (substr($condition['type'], strlen(self::CONDITION))) {
            case 'Combine':
                return $this->isTrue($condition, fn ($inner) => $this->check($inner, $address));
            case 'Address':
                if (! in_array($condition['attribute'], self::ADDRESS_FIELDS, true)) {
                    throw new \DomainException;
                }

                return $this->compare($address[$condition['attribute']] ?? null, $condition, false);
            case 'Product\\Found':
                $isAll = $condition['aggregator'] === 'all';
                $isWanted = (bool) $condition['value'];
                $isFound = false;
                foreach ($this->lines as $line) {
                    $matches = $this->matches($condition, $line);
                    if (! $isWanted && ! $matches) {
                        return false;
                    }
                    if ($matches && ($isWanted || ! $isAll)) {
                        return true;
                    }
                    $isFound = $isFound || $matches;
                }

                return $isFound;
            case 'Product\\Subselect':
                $field = ['qty' => 'qty', 'base_row_total' => 'row'][$condition['attribute']] ?? throw new \DomainException;
                $lines = array_filter($this->lines, fn ($line) => ! $line['parent'] && ($this->matches($condition, $line)
                    || array_filter($this->children[$line['id']] ?? [], fn ($child) => $this->matches($condition, $child))));

                return $this->compare(array_sum(array_column($lines, $field)), $condition, false);
        }
        throw new \DomainException;
    }

    protected function isTrue(array $combine, \Closure $check): bool
    {
        $isAll = $combine['aggregator'] === 'all';
        $isWanted = (bool) $combine['value'];
        foreach ($combine['conditions'] ?? [] as $condition) {
            $isMet = $check($condition) === $isWanted;
            if ($isMet !== $isAll) {
                return $isMet;
            }
        }

        return $isAll || empty($combine['conditions']);
    }

    /** The conditions about products: a configurable product matches also by what is inside it */
    protected function matches(array $combine, array $line): bool
    {
        $isAll = $combine['aggregator'] === 'all';
        $isWanted = (bool) $combine['value'];
        foreach ($combine['conditions'] ?? [] as $condition) {
            $lines = [...$this->children[$line['id']] ?? [], $line];
            if (($condition['attribute_scope'] ?? null) === 'parent') {
                $lines = [$line['parent'] ? $this->lines[$line['parent']] : $line];
            } elseif (($condition['attribute_scope'] ?? null) === 'children') {
                $lines = $this->children[$line['id']] ?? [$line];
            }
            $is = false;
            foreach ($lines as $one) {
                $is = $is || (str_ends_with($condition['type'], 'Combine') ? $this->matches($condition, $one) : $this->product($condition, $one));
            }
            if (($is === $isWanted) !== $isAll) {
                return ! $isAll;
            }
        }

        return $isAll || empty($combine['conditions']);
    }

    protected function product(array $condition, array $line): bool
    {
        $holder = $line['parent'] ? $this->lines[$line['parent']] : $line;
        $code = $condition['attribute'];
        $values = ['quote_item_price' => $holder['price'], 'quote_item_qty' => $holder['qty'], 'quote_item_row_total' => $holder['row']];
        if (isset($values[$code])) {
            return $this->compare($values[$code], $condition, false);
        }
        if ($code === 'category_ids') {
            return $this->compare($this->categories($line['product']), $condition, true);
        }
        [$type, $value] = $this->value($line['product'], $code);
        if ($value === null && $line['type'] === 'configurable' && ($condition['attribute_scope'] ?? null) !== 'parent'
            && isset($this->children[$line['id']])
        ) {
            [$type, $value] = $this->value($this->children[$line['id']][0]['product'], $code);
        }
        if ($type === 'date') {
            $condition['value'] = strtotime((string) $condition['value']);
            $value = strtotime((string) $value);
        }

        return $this->compare($type === 'multiselect' ? array_filter(explode(',', (string) $value), 'strlen') : $value, $condition, $type === 'multiselect');
    }

    /** The categories of a product with the ones above them */
    protected function categories(int $product): array
    {
        return ($this->values["{$product}/category_ids"] ??= ['category', (function () use ($product) {
            // the same tables for every line of the cart
            $tables = Cache::make()->once('rules.category-tables', function () {
                $tables = ['catalog_category_product'];
                foreach ($this->table('store')->where('store_id', '>', 0)->pluck('store_id') as $store) {
                    $table = "catalog_category_product_index_store{$store}";
                    $tables[] = $this->db()->getSchemaBuilder()->hasTable($table) ? $table : 'catalog_category_product_index';
                }

                return array_values(array_unique($tables));
            });

            return collect($tables)->flatMap(fn ($table) => $this->table($table)->where('product_id', $product)->pluck('category_id'))
                ->unique()->values()->all();
        })()])[1];
    }

    protected function value(int $product, string $code): array
    {
        return $this->values["{$product}/{$code}"] ??= (function () use ($product, $code) {
            if (in_array($code, ['sku', 'attribute_set_id', 'type_id'], true)) {
                return ['text', $this->table('catalog_product_entity')->where('entity_id', $product)->value($code)];
            }
            $attribute = Cache::make()->once("rules.attribute.{$code}", fn () => $this->table('eav_attribute as a')
                ->join('eav_entity_type as t', 't.entity_type_id', '=', 'a.entity_type_id')
                ->where('t.entity_type_code', 'catalog_product')->where('a.attribute_code', $code)
                ->first(['a.attribute_id', 'a.backend_type', 'a.frontend_input']));
            if (! $attribute || ! in_array($attribute->backend_type, ['int', 'varchar', 'text', 'decimal', 'datetime'], true)) {
                throw new \DomainException;
            }

            return [
                ['multiselect' => 'multiselect', 'date' => 'date'][$attribute->frontend_input] ?? 'text',
                $this->table("catalog_product_entity_{$attribute->backend_type}")->where('entity_id', $product)
                    ->where('attribute_id', $attribute->attribute_id)->whereIn('store_id', [0, $this->storeId])
                    ->orderByDesc('store_id')->value('value'),
            ];
        })();
    }

    /** @param bool $isList the field has several values: categories, multiselect */
    protected function compare(mixed $value, array $condition, bool $isList): bool
    {
        $operator = $condition['operator'];
        $wanted = $condition['value'];
        if ($isList && in_array($operator, ['==', '!='], true) && is_scalar($wanted)) {
            $operator = $operator === '==' ? '{}' : '!{}';
        }
        if ($isList || in_array($operator, ['()', '!()'], true)) {
            $wanted = is_array($wanted) ? $wanted : preg_split('#\s*[,;]\s*#', (string) $wanted, -1, PREG_SPLIT_NO_EMPTY);
        } elseif (is_array($wanted)) {
            $wanted = count($wanted) === 1 ? reset($wanted) : throw new \DomainException;
        }
        $is = match ($operator) {
            '==', '!=', '===' => $this->isSame($value, $wanted),
            '<=', '>' => is_scalar($value) ? $value <= $wanted : null,
            '>=', '<' => is_scalar($value) ? $value >= $wanted : null,
            '{}', '!{}' => is_array($wanted) ? (bool) array_intersect($wanted, $value)
                : preg_match('~'.preg_quote((string) $wanted, '~').'~iu', (string) $value) === 1,
            '()', '!()' => is_array($value) ? (bool) array_intersect($value, $wanted)
                : (bool) array_filter($wanted, fn ($one) => $this->isSame($value, $one)),
            default => throw new \DomainException,
        };

        return $is !== null && in_array($operator, ['!=', '>', '<', '!{}', '!()'], true) ? ! $is : (bool) $is;
    }

    protected function isSame(mixed $value, mixed $wanted): bool
    {
        if (is_numeric($value) && is_numeric($wanted)) {
            // "01234" is a postcode, not a number
            return preg_match('/^0\d+$/', $value.' '.$wanted) || preg_match('/^0\d+$/', $value) || preg_match('/^0\d+$/', $wanted)
                ? (string) $value === (string) $wanted : $value == $wanted;
        }

        return mb_strtolower((string) $value) === mb_strtolower((string) $wanted);
    }

    /** The rules of now for this group, in their order */
    protected function rules(int $group, ?int $customerId, int $storeId, ?string $code): array
    {
        $websiteId = $this->websiteId($storeId);
        $today = Settings::make()->now($storeId)->format('Y-m-d');
        $coupon = $code ? $this->firstInAnyCase(fn () => $this->table('salesrule_coupon'), 'code', $code) : null;
        if ($coupon && (($coupon->usage_limit && $coupon->times_used >= $coupon->usage_limit)
            || ($coupon->expiration_date && substr($coupon->expiration_date, 0, 10) < $today)
            || ($customerId && $coupon->usage_per_customer && $coupon->usage_per_customer <= $this->table('salesrule_coupon_usage')
                ->where('coupon_id', $coupon->coupon_id)->where('customer_id', $customerId)->value('times_used')))
        ) {
            $coupon = null;
        }
        $rules = $this->table('salesrule as r')->join('salesrule_website as w', 'w.rule_id', '=', 'r.rule_id')
            ->join('salesrule_customer_group as g', 'g.rule_id', '=', 'r.rule_id')
            ->where('w.website_id', $websiteId)->where('g.customer_group_id', $group)
            ->where('r.is_active', 1)
            ->where(fn ($type) => $type->where('r.coupon_type', 1)
                ->when($coupon, fn ($with) => $with->orWhere(fn ($own) => $own->where('r.coupon_type', '>', 1)->where('r.rule_id', $coupon->rule_id))))
            ->where(fn ($from) => $from->whereNull('r.from_date')->orWhere('r.from_date', '<=', $today))
            ->where(fn ($to) => $to->whereNull('r.to_date')->orWhere('r.to_date', '>=', $today))
            ->orderBy('r.sort_order')->orderBy('r.rule_id')->get(['r.*'])->all();
        $used = $customerId ? $this->table('salesrule_customer')->where('customer_id', $customerId)->pluck('times_used', 'rule_id') : [];
        $rules = array_filter($rules, fn ($rule) => ! $rule->uses_per_customer || ($used[$rule->rule_id] ?? 0) < $rule->uses_per_customer);
        foreach ($rules as $rule) {
            if ($coupon && (int) $rule->rule_id === (int) $coupon->rule_id) {
                $rule->coupon_id = $coupon->coupon_id;
                $rule->code = $coupon->code;
            }
            $empty = ['aggregator' => 'all', 'value' => 1, 'conditions' => []];
            $rule->conditions = (json_decode((string) $rule->conditions_serialized, true) ?: []) + $empty;
            $rule->actions = (json_decode((string) $rule->actions_serialized, true) ?: []) + $empty;
            if (! in_array($rule->simple_action, ['by_percent', 'by_fixed', 'cart_fixed', 'buy_x_get_y'], true)) {
                throw $this->unknown($rule);
            }
        }

        return $rules;
    }

    /** What the customer sees near the discount: the label of the store, or the coupon */
    protected function labels(array $rules, array $applied): array
    {
        if (! $applied) {
            return [];
        }
        $labels = $this->table('salesrule_label')->whereIntegerInRaw('rule_id', $applied)->whereIn('store_id', [0, $this->storeId])
            ->orderBy('store_id')->pluck('label', 'rule_id');
        $result = [];
        foreach ($rules as $rule) {
            if (in_array((int) $rule->rule_id, $applied, true)) {
                $result[] = ($labels[$rule->rule_id] ?? null) ?: (isset($rule->code) ? ($rule->description ?: $rule->code) : null);
            }
        }

        return array_values(array_unique(array_filter($result)));
    }

    /** Conditions that this class does not know are an error with the name of the rule */
    protected function known(object $rule, \Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (\DomainException) {
            throw $this->unknown($rule);
        }
    }

    protected function unknown(object $rule): ModuleException
    {
        return new ModuleException("The cart price rule \"{$rule->name}\" can be counted only by Magento");
    }
}
