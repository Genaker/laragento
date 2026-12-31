<?php

namespace Laragento\Modules;

use Illuminate\Support\Collection;
use Laragento\Events\CartUpdated;
use Laragento\Events\ProductAdded;
use Laragento\Events\ProductAdding;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\CustomerEntity;
use Laragento\Models\Quote;

/**
 * A cart that is filled here and ordered with Checkout or in Magento:
 *
 * $cart = Carts::make()->create();
 * Carts::make()->add($cart, '24-MB01', 2);
 * Carts::make()->add($cart, 'MH01', 1, ['color' => 'Black', 'size' => 'M']);
 * Carts::make()->maskedId($cart); // for the REST and GraphQL of Magento: addresses, delivery, payment and the order
 *
 * The subtotal is counted here. Taxes, delivery and coupons are counted by Checkout, or by Magento when it opens the cart.
 * For simple, virtual and configurable products, also with customizable options, see Options.
 */
class Carts extends Module
{
    /** More pieces do not fit into the tables of Magento */
    private const MOST = 99999999;

    /** The cart of an order that was canceled at once: the customer goes on with it. A newer cart with products is not touched */
    public function restore(int $id): ?Quote
    {
        $cart = Quote::find($id);
        if (! $cart || $cart->is_active) {
            return $cart;
        }
        if ($cart->customer_id) {
            $newer = $this->table('quote')->where('customer_id', $cart->customer_id)->where('store_id', $cart->store_id)->where('is_active', 1);
            if ((clone $newer)->where('items_count', '>', 0)->exists()) {
                return null;
            }
            $newer->update(['is_active' => 0]);
        }
        $this->table('quote')->where('entity_id', $id)->update(['is_active' => 1, 'reserved_order_id' => null, 'updated_at' => gmdate('Y-m-d H:i:s')]);

        return $cart->refresh();
    }

    /** The cart that became this order, when it is open again */
    public function ofOrder(string $number): ?Quote
    {
        $cart = Quote::find((int) $this->table('sales_order')->where('increment_id', $number)->value('quote_id'));

        return $cart?->is_active ? $cart : null;
    }

    /** A new cart; of a customer, it is the cart that the customer has now */
    public function create(?CustomerEntity $customer = null, int|string|null $store = null): Quote
    {
        $storeId = $this->storeId($store);
        if ($customer && $cart = $this->ofCustomer($customer, $storeId)) {
            return $cart;
        }
        $currency = Settings::make()->many(['currency/options/base', 'currency/options/default'], $storeId);
        $main = Settings::make()->get('currency/options/base');
        $id = $this->db()->transaction(function () use ($customer, $storeId, $currency, $main) {
            $id = $this->table('quote')->insertGetId([
                'store_id' => $storeId,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'is_active' => 1,
                'is_virtual' => 0,
                'is_multi_shipping' => 0,
                'items_count' => 0,
                'items_qty' => 0,
                'global_currency_code' => $main,
                'base_currency_code' => $currency['currency/options/base'],
                'store_currency_code' => $currency['currency/options/base'],
                'quote_currency_code' => $currency['currency/options/default'],
                'customer_id' => $customer?->entity_id,
                'customer_group_id' => $customer->group_id ?? 0,
                'customer_email' => $customer?->email,
                'customer_firstname' => $customer?->firstname,
                'customer_lastname' => $customer?->lastname,
                'customer_is_guest' => $customer ? 0 : 1,
                'trigger_recollect' => 1,
            ], 'entity_id');
            // Magento adds up the products of the addresses: without them the sum of the cart is zero there
            foreach (['billing', 'shipping'] as $type) {
                $this->table('quote_address')->insert([
                    'quote_id' => $id, 'address_type' => $type, 'customer_id' => $customer?->entity_id, 'email' => $customer?->email,
                    'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }

            return $id;
        });

        return Quote::findOrFail($id);
    }

    public function ofCustomer(CustomerEntity $customer, int|string|null $store = null): ?Quote
    {
        $cart = Quote::where('customer_id', $customer->entity_id)->where('store_id', $this->storeId($store))
            ->where('is_active', 1)->orderByDesc('updated_at')->orderByDesc('entity_id')->first();
        if ($cart && (int) $cart->customer_group_id !== (int) $customer->group_id) {
            // the customer is in another group now, and it has its own prices
            $cart->customer_group_id = (int) $customer->group_id;
            $this->change($cart, fn () => $this->table('quote')->where('entity_id', $cart->entity_id)->update(['customer_group_id' => $cart->customer_group_id]));
        }

        return $cart;
    }

    /** By the ID that maskedId() gave */
    public function find(string $maskedId): ?Quote
    {
        $id = $this->table('quote_id_mask')->where('masked_id', $maskedId)->value('quote_id');

        return $id ? Quote::where('is_active', 1)->find($id) : null;
    }

    /** An ID that nobody can guess, for a cookie and for the REST and GraphQL of Magento */
    public function maskedId(Quote $cart): string
    {
        $mask = $this->table('quote_id_mask')->where('quote_id', $cart->entity_id)->value('masked_id');
        if (! $mask) {
            $mask = bin2hex(random_bytes(16));
            $this->table('quote_id_mask')->insert(['quote_id' => $cart->entity_id, 'masked_id' => $mask]);
        }

        return $mask;
    }

    /**
     * After a login: the products of the visitor go to the cart of the customer, with what was there before.
     * What cannot be bought any more is left out.
     */
    public function giveTo(Quote $cart, CustomerEntity $customer): Quote
    {
        $own = $this->create($customer, (int) $cart->store_id);
        if ($cart->customer_id || $cart->entity_id === $own->entity_id) {
            return $own;
        }

        return $this->db()->transaction(function () use ($cart, $own) {
            // two logins at the same time: the second one waits here and finds the cart given already
            if (! $this->table('quote')->where('entity_id', $cart->entity_id)->lockForUpdate()->value('is_active')) {
                return $own->refresh();
            }
            $this->move($cart, $own);
            try {
                $cart->coupon_code && Checkout::make()->coupon($own->refresh(), $cart->coupon_code);
            } catch (ModuleException) {
                // a coupon only for visitors without an account
            }
            $this->table('quote')->where('entity_id', $cart->entity_id)->update(['is_active' => 0]);

            return $own->refresh();
        });
    }

    protected function move(Quote $cart, Quote $own): void
    {
        $choices = $this->table('quote_item_option as o')->join('quote_item as i', 'i.item_id', '=', 'o.item_id')
            ->where('i.quote_id', $cart->entity_id)->where('o.code', 'attributes')->pluck('o.value', 'o.item_id')
            ->map(fn ($json) => json_decode((string) $json, true) ?: []);
        $codes = $this->table('eav_attribute')->whereIntegerInRaw('attribute_id', $choices->flatMap(fn ($choice) => array_keys($choice))->unique()->all())
            ->pluck('attribute_code', 'attribute_id');
        $items = $this->table('quote_item')->where('quote_id', $cart->entity_id)->whereNull('parent_item_id')->orderBy('item_id')->get();
        $custom = Options::make()->inCart($items->pluck('item_id')->all());
        foreach ($items as $item) {
            $choice = $choices[$item->item_id] ?? [];
            try {
                $this->add($own, (int) $item->product_id, (float) $item->qty, collect($choice)->mapWithKeys(fn ($value, $id) => [$codes[$id] => $value])->all(),
                    $custom[$item->item_id] ?? []);
            } catch (ModuleException) {
            }
        }
    }

    /** After a change of the store view or of the currency: the names and the prices of the products are from there */
    public function moveTo(Quote $cart, int|string $store, ?string $currency = null): Quote
    {
        $storeId = $this->storeId($store);
        $currency ??= $cart->quote_currency_code;
        $allowed = Currencies::make()->allowed($storeId);
        $currency = isset($allowed[$currency]) ? $currency : Settings::make()->get('currency/options/default', Currencies::make()->base($storeId), $storeId);
        $this->table('quote')->where('entity_id', $cart->entity_id)->update([
            'store_id' => $storeId, 'quote_currency_code' => $currency, 'base_currency_code' => Currencies::make()->base($storeId),
            'store_currency_code' => Currencies::make()->base($storeId), 'base_to_quote_rate' => $allowed[$currency] ?? 1,
        ]);

        return $this->change($cart->refresh(), function () use ($cart, $storeId) {
            $items = $this->table('quote_item')->where('quote_id', $cart->entity_id)->get(['item_id', 'product_id']);
            $names = CatalogProductEntity::forStore($storeId)->select('entity_id')->selectAttributes(['name'])
                ->whereIntegerInRaw('entity_id', $items->pluck('product_id')->all())->pluck('name', 'entity_id');
            foreach ($items as $item) {
                $this->table('quote_item')->where('item_id', $item->item_id)->update(['store_id' => $storeId, 'name' => $names[$item->product_id]]);
            }
        });
    }

    /**
     * @param  array  $choice  for a configurable product, ['color' => 'Black', 'size' => 'M']
     * @param  array  $options  customizable options by their titles or IDs, ['Engraving' => 'Anna'], see Options
     */
    public function add(Quote $cart, int|string $product, float $qty = 1, array $choice = [], array $options = []): Quote
    {
        $product = $this->productId($product);
        $this->change($cart, function (int $storeId) use ($cart, $product, $qty, $choice, $options) {
            $main = $this->product($product, $storeId);
            if (! Catalog::make()->shown([$product], $storeId)) {
                throw new ModuleException("The product {$main->sku} is not for sale");
            }
            if ($qty <= 0) {
                throw new ModuleException('The quantity must be more than zero');
            }
            $this->tell(new ProductAdding($cart, $product, $qty, $choice, $options));
            $request = ['qty' => $qty];
            $sold = $main;
            $variant = null;
            if ($main->type_id === 'configurable') {
                $variant = Catalog::make()->findVariant($main->entity_id, $choice, $storeId);
                $sold = $this->product($variant['id'], $storeId);
                $request['super_attribute'] = array_column($variant['choice'], 'value', 'attribute');
            } elseif (! in_array($main->type_id, ['simple', 'virtual'], true)) {
                throw new ModuleException("A {$main->type_id} product can be added only in Magento");
            } elseif ($choice) {
                throw new ModuleException("The product {$main->sku} has nothing to choose");
            }
            $chosen = Options::make()->check($main->entity_id, $options, $storeId);
            $sku = Options::make()->sku($main->entity_id, $sold->sku, $chosen, $storeId);
            if ($chosen) {
                $request['options'] = Options::make()->request($main->entity_id, $chosen, $storeId);
            }
            $same = $this->same($cart, $main->entity_id, $variant ? $sold->entity_id : null, $chosen);
            $this->checkStock($cart, $sold, $qty);
            if ($same) {
                $this->table('quote_item')->where('item_id', $same->item_id)->update(['qty' => $same->qty + $qty]);

                return;
            }
            // it weighs as much as the chosen one
            $main->weight = $sold->weight;
            $itemId = $this->insertItem($cart, $main, $sku, $qty, $request);
            if ($chosen) {
                $this->options($itemId, $main->entity_id, ['option_ids' => implode(',', array_keys($chosen))]
                    + collect($chosen)->mapWithKeys(fn ($value, $id) => ["option_{$id}" => $value])->all());
            }
            if ($variant) {
                $childId = $this->insertItem($cart, $sold, $sold->sku, 1, $request, $itemId);
                $this->options($childId, $sold->entity_id, ['parent_product_id' => $main->entity_id]);
                $this->options($itemId, $main->entity_id, [
                    'attributes' => json_encode($request['super_attribute']),
                ]);
                $this->options($itemId, $sold->entity_id, [
                    "product_qty_{$sold->entity_id}" => 1, 'simple_product' => $sold->entity_id,
                ]);
            }
        });
        $this->tell(new ProductAdded($cart, $product, $qty));

        return $cart;
    }

    /**
     * Changes the quantity, 0 removes the product
     *
     * @param  int|string  $line  a text is the SKU, for a configurable product the one that is chosen; a number is the 'id' from items().
     *                            Two lines can have the same SKU and another engraving: for them only the ID is exact
     */
    public function update(Quote $cart, int|string $line, float $qty): Quote
    {
        $product = 0;
        $this->change($cart, function (int $storeId) use ($cart, $line, $qty, &$product) {
            $found = $this->table('quote_item')->where('quote_id', $cart->entity_id)->whereNull('parent_item_id')
                ->where(is_int($line) ? 'item_id' : 'sku', $line)->get(['item_id', 'qty', 'product_id']);
            $item = $found->first() ?? throw new ModuleException("There is no {$line} in the cart");
            if ($found->count() > 1) {
                throw new ModuleException("There are several {$line} with different options in the cart, use the ID of the line");
            }
            $product = (int) $item->product_id;
            if ($qty <= 0) {
                // the child item and the options go with it
                $this->table('quote_item')->where('item_id', $item->item_id)->delete();

                return;
            }
            $sold = $this->table('quote_item')->where('parent_item_id', $item->item_id)->value('product_id') ?? $item->product_id;
            $this->checkStock($cart, $this->product((int) $sold, $storeId), $qty - $item->qty);
            $this->table('quote_item')->where('item_id', $item->item_id)->update(['qty' => $qty]);
        });
        $this->tell(new CartUpdated($cart, $product, max(0, $qty)));

        return $cart;
    }

    public function remove(Quote $cart, int|string $line): Quote
    {
        return $this->update($cart, $line, 0);
    }

    /**
     * What the visitor sees
     *
     * @return array of ['id', 'sku', 'name', 'qty', 'price', 'total', 'product' => ID, 'url', 'image', 'choice' => ['Color' => 'Black', 'Engraving' => 'Anna']]
     */
    public function items(Quote $cart): array
    {
        // kept for this cart until it changes: every change of a cart, here and in Magento, writes a new time and new sums to it
        return Cache::make()->remember(Cache::DATA, "cart.{$cart->entity_id}", fn () => Cache::make()->batch(fn () => $this->lines($cart)), [],
            fn () => implode('|', [$cart->updated_at, $cart->items_count, $cart->items_qty, $cart->subtotal, $cart->grand_total]));
    }

    protected function lines(Quote $cart): array
    {
        $storeId = (int) $cart->store_id;
        $rows = $this->table('quote_item')->where('quote_id', $cart->entity_id)->orderBy('item_id')->get();
        $inside = $rows->whereNotNull('parent_item_id')->pluck('product_id', 'parent_item_id');
        $urls = Urls::make()->many('product', $rows->pluck('product_id')->all(), $storeId);
        $images = Products::make()->images($rows->pluck('product_id')->all(), $storeId);
        $choices = $this->table('quote_item_option')->whereIntegerInRaw('item_id', $rows->pluck('item_id')->all())->where('code', 'attributes')
            ->pluck('value', 'item_id')->map(fn ($json) => json_decode($json, true) ?: []);
        $attributes = Products::make()->attributeLabels($choices->flatMap(fn ($choice) => array_keys($choice))->unique()->values()->all(), $storeId);
        $options = Products::make()->optionLabels($choices->flatMap(fn ($choice) => array_values($choice))->unique()->values()->all(), $storeId);

        $custom = Options::make()->inCart($rows->pluck('item_id')->all());
        // all at once, Options::words() asks for each line
        Options::make()->many($rows->whereIn('item_id', array_keys($custom))->pluck('product_id')->all(), $storeId);

        return $rows->whereNull('parent_item_id')->values()->map(fn ($item) => [
            'id' => (int) $item->item_id, 'sku' => $item->sku, 'name' => $item->name, 'qty' => (float) $item->qty,
            'price' => (float) $item->base_price, 'total' => (float) $item->base_row_total,
            // in the currency of the cart
            'own_price' => $this->cents((float) $item->row_total / $item->qty), 'own_total' => (float) $item->row_total,
            'product' => (int) $item->product_id, 'url' => $urls[$item->product_id] ?? null,
            // the black one has a black picture
            'image' => $images[$inside[$item->item_id] ?? 0] ?? $images[$item->product_id] ?? null,
            'choice' => collect($choices[$item->item_id] ?? [])
                ->mapWithKeys(fn ($option, $attribute) => [$attributes[$attribute] ?? $attribute => $options[$option] ?? $option])->all()
                + array_column(Options::make()->words((int) $item->product_id, $custom[$item->item_id] ?? [], $storeId), 'value', 'label'),
        ])->all();
    }

    // inside

    /** One change of a cart at a time, and the numbers after it */
    protected function change(Quote $cart, \Closure $change): Quote
    {
        $this->db()->transaction(function () use ($cart, $change) {
            $row = $this->table('quote')->where('entity_id', $cart->entity_id)->lockForUpdate()->first(['is_active', 'store_id']);
            if (! $row || ! $row->is_active) {
                throw new ModuleException('This cart is ordered or deleted');
            }
            $change((int) $row->store_id);
            $this->count($cart, (int) $row->store_id);
        });

        return $cart->refresh();
    }

    protected function product(int $id, int $storeId): object
    {
        $product = CatalogProductEntity::forStore($storeId)
            ->select(['entity_id', 'type_id', 'sku'])
            ->selectAttributes(['name', 'status', 'weight'])->findOrFail($id);
        $isHere = $this->table('catalog_product_website')->where('product_id', $id)
            ->where('website_id', $this->websiteId($storeId))->exists();
        if ((int) $product->status !== 1 || ! $isHere) {
            throw new ModuleException("The product {$product->sku} is not for sale");
        }

        return $product;
    }

    /** With what is in the cart already, alone or inside a configurable product */
    protected function checkStock(Quote $cart, object $product, float $more): void
    {
        $rows = $this->table('quote_item')->where('quote_id', $cart->entity_id)->get(['item_id', 'parent_item_id', 'product_id', 'product_type', 'qty'])->keyBy('item_id');
        $inCart = $rows->filter(fn ($row) => (int) $row->product_id === (int) $product->entity_id && $row->product_type !== 'configurable')
            ->sum(fn ($row) => (float) ($rows[$row->parent_item_id] ?? $row)->qty);
        if ($inCart + $more > self::MOST) {
            throw new ModuleException('The quantity is too large');
        }
        $reason = Stock::make()->check($product->entity_id, (float) $inCart + $more, (int) $cart->customer_group_id, (int) $cart->store_id);
        if ($reason) {
            throw new ModuleException(match ($reason) {
                'out_stock' => "The product {$product->sku} is out of stock",
                'qty_available' => "There are not enough {$product->sku}",
                default => "This quantity of {$product->sku} cannot be bought: {$reason}",
            });
        }
    }

    /** The line with exactly the same: the variant and what is written in the options */
    protected function same(Quote $cart, int $product, ?int $variant, array $chosen): ?object
    {
        $items = $this->table('quote_item as i')->leftJoin('quote_item as c', 'c.parent_item_id', '=', 'i.item_id')
            ->where('i.quote_id', $cart->entity_id)->whereNull('i.parent_item_id')->where('i.product_id', $product)
            ->where(fn ($inside) => $variant ? $inside->where('c.product_id', $variant) : $inside->whereNull('c.item_id'))->get(['i.item_id', 'i.qty']);
        $options = Options::make()->inCart($items->pluck('item_id')->all());

        return $items->first(fn ($item) => ($options[$item->item_id] ?? []) == $chosen);
    }

    /**
     * What one piece costs now in every line, with its options
     *
     * @param  Collection  $items  rows of quote_item, the ones inside others too
     * @return array<int, float> ID of the line => price
     */
    public function prices(Collection $items, int $group, int $storeId): array
    {
        $prices = Cache::make()->batch(fn () => $this->pricesOf($items, $group, $storeId));
        $lost = $items->whereNull('parent_item_id')->first(fn ($item) => ! isset($prices[(int) $item->item_id]));

        return $lost ? throw new ModuleException("The product {$lost->sku} has no price") : $prices;
    }

    /** @return array<int, float> without the lines of products that have no price any more */
    protected function pricesOf(Collection $items, int $group, int $storeId): array
    {
        $inside = $items->whereNotNull('parent_item_id')->pluck('product_id', 'parent_item_id');
        $options = Options::make()->inCart($items->pluck('item_id')->all());
        Options::make()->many($items->whereIn('item_id', array_keys($options))->pluck('product_id')->all(), $storeId);
        // the same product can be in two lines, and each has the price for its own quantity
        $rounds = [];
        foreach ($items->whereNull('parent_item_id') as $item) {
            $product = (int) ($inside[$item->item_id] ?? $item->product_id);
            for ($round = 0; isset($rounds[$round][$product]); $round++);
            $rounds[$round][$product] = $item;
        }
        $result = [];
        foreach ($rounds as $lines) {
            $prices = Prices::make()->many(array_keys($lines), $group, array_map(fn ($item) => (float) $item->qty, $lines), $storeId);
            foreach ($lines as $product => $item) {
                if (isset($prices[$product])) {
                    $result[(int) $item->item_id] = Options::make()->price((int) $item->product_id, $prices[$product], $options[$item->item_id] ?? [], $storeId);
                }
            }
        }

        return $result;
    }

    protected function insertItem(
        Quote $cart, object $product, string $sku, float $qty, array $request, ?int $parentId = null
    ): int {
        $id = $this->table('quote_item')->insertGetId([
            'quote_id' => $cart->entity_id, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
            'product_id' => $product->entity_id, 'store_id' => $cart->store_id, 'parent_item_id' => $parentId,
            'is_virtual' => $product->type_id === 'virtual' ? 1 : 0, 'sku' => $sku, 'name' => $product->name,
            'weight' => $product->weight, 'qty' => $qty, 'product_type' => $product->type_id,
        ], 'item_id');
        $this->options($id, $product->entity_id, ['info_buyRequest' => json_encode($request)]);

        return $id;
    }

    protected function options(int $itemId, int $productId, array $options): void
    {
        foreach ($options as $code => $value) {
            $this->table('quote_item_option')->insert([
                'item_id' => $itemId, 'product_id' => $productId, 'code' => $code, 'value' => (string) $value,
            ]);
        }
    }

    /** The prices of now for the quantities and the group of now, and the sum */
    protected function count(Quote $cart, int $storeId): void
    {
        $items = $this->table('quote_item')->where('quote_id', $cart->entity_id)->get();
        $visible = $items->whereNull('parent_item_id');
        $prices = Cache::make()->batch(fn () => $this->pricesOf($items, (int) $cart->customer_group_id, $storeId));
        $rate = Currencies::make()->rate($cart->fresh()->quote_currency_code, $storeId);
        $subtotal = $own = 0.0;
        foreach ($visible as $item) {
            // a deleted product keeps its last price until it is taken out: Checkout does not order it
            $price = $prices[$item->item_id] ?? (float) $item->base_price;
            $total = $this->cents($this->cents($price) * $item->qty);
            $ownTotal = $this->cents($this->cents($price * $rate) * $item->qty);
            $subtotal += $total;
            $own += $ownTotal;
            $this->table('quote_item')->where('item_id', $item->item_id)->update([
                'price' => $price, 'base_price' => $price, 'row_total' => $ownTotal, 'base_row_total' => $total,
                'row_weight' => (float) $item->weight * $item->qty,
            ]);
        }
        $this->table('quote')->where('entity_id', $cart->entity_id)->update([
            'items_count' => $visible->count(),
            'items_qty' => $visible->sum('qty'),
            'is_virtual' => $visible->isNotEmpty() && $visible->every(fn ($item) => (bool) $item->is_virtual) ? 1 : 0,
            'subtotal' => $own, 'base_subtotal' => $subtotal,
            'subtotal_with_discount' => $own, 'base_subtotal_with_discount' => $subtotal,
            'grand_total' => $own, 'base_grand_total' => $subtotal,
            'updated_at' => gmdate('Y-m-d H:i:s'),
            // Magento counts everything again when it opens the cart
            'trigger_recollect' => 1,
        ]);
    }
}
