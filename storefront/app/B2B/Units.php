<?php

namespace App\B2B;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Events\OrderPlaced;
use Laragento\Events\TiersFound;
use Laragento\Modules\Cache;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;

/**
 * Units of sale: a product is sold by the piece, and also in boxes or on pallets. Magento knows only pieces, and so do the cart, the stock
 * and the order here: a box of 12 is 12 pieces. A unit can have its own price of one piece, which is for that quantity and more. Units of a
 * configurable product are for all its variants.
 *
 * $units->save($productId, 'Box', 12, price: 3.5);
 */
class Units
{
    public function __construct(protected Orders $orders) {}

    /** @return Collection<int, object> id, name, qty and price, the smallest first */
    public function of(int $product): Collection
    {
        return $this->many([$product])[$product] ?? collect();
    }

    /** @return array<int, Collection> ID of the product => its units */
    public function many(array $products): array
    {
        return Cache::make()->each('units', $products, fn ($ids) => DB::table('laragento_unit')->whereIntegerInRaw('product_id', $ids)->orderBy('qty')->orderBy('id')->get()
            ->each(fn ($unit) => $unit->qty = (float) $unit->qty)->groupBy('product_id')->all(), isLive: true);
    }

    /** A unit with this name gets the new quantity and price */
    public function save(int $product, string $name, float $qty, ?float $price = null): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || $qty <= 0 || ($price !== null && $price < 0)) {
            throw new ModuleException(__('The name, the quantity or the price of the unit is wrong'));
        }
        DB::table('laragento_unit')->updateOrInsert(['product_id' => $product, 'name' => $name], ['qty' => $qty, 'price' => $price]);
        $this->changed($product);
    }

    public function remove(int $product, string $name): void
    {
        DB::table('laragento_unit')->where(['product_id' => $product, 'name' => trim($name)])->delete();
        $this->changed($product);
    }

    /** How many pieces it is */
    public function pieces(int $product, int $unit, float $qty): float
    {
        $found = $this->of($product)->firstWhere('id', $unit) ?? throw new ModuleException(__('There is no such unit any more, choose another one'));

        return $qty * $found->qty;
    }

    /** "2 × Box", in the largest unit that fits without a rest; nothing when there is none */
    public function text(int $product, float $pieces): ?string
    {
        $unit = $this->of($product)->reverse()->first(fn ($unit) => $unit->qty > 1 && $pieces >= $unit->qty && abs(fmod($pieces, $unit->qty)) < 0.0001);

        return $unit ? round($pieces / $unit->qty)." × {$unit->name}" : null;
    }

    /** The price of a unit is a price from its quantity */
    public function found(TiersFound $found): void
    {
        foreach (Cache::make()->each('unit-prices', $found->ids, $this->prices(...), isLive: true) as $product => $prices) {
            foreach ($prices as [$qty, $price]) {
                $found->add($product, $qty, $price);
            }
        }
    }

    /** @return array<int, array> ID of the product => [quantity, price], a variant has those of its configurable product too */
    protected function prices(array $products): array
    {
        $parents = [];
        foreach (DB::table('catalog_product_super_link')->whereIntegerInRaw('product_id', $products)->get(['product_id', 'parent_id']) as $row) {
            $parents[(int) $row->product_id][] = (int) $row->parent_id;
        }
        $units = $this->many([...$products, ...array_merge([], ...array_values($parents))]);
        $prices = [];
        foreach ($products as $id) {
            foreach ([$id, ...$parents[$id] ?? []] as $one) {
                foreach ($units[$one] ?? [] as $unit) {
                    $unit->price === null || $prices[$id][] = [$unit->qty, (float) $unit->price];
                }
            }
        }

        return $prices;
    }

    /** For those who pack it, also in Magento: the history of the order has the units */
    public function placed(OrderPlaced $placed): void
    {
        $order = (int) DB::table('sales_order')->where('increment_id', $placed->number)->value('entity_id');
        $lines = [];
        foreach (DB::table('sales_order_item')->where('order_id', $order)->whereNull('parent_item_id')->orderBy('item_id')->get(['product_id', 'sku', 'qty_ordered']) as $item) {
            if ($text = $this->text((int) $item->product_id, (float) $item->qty_ordered)) {
                $lines[] = "{$item->sku}: {$text}";
            }
        }
        $lines && $this->orders->comment($order, implode("\n", $lines), isVisible: true);
    }

    /** The pages with this product, and with its variants, show the price */
    protected function changed(int $product): void
    {
        $variants = DB::table('catalog_product_super_link')->where('parent_id', $product)->pluck('product_id')->all();
        Cache::make()->clearTags(array_map(fn ($id) => "cat_p_{$id}", [$product, ...$variants]));
    }
}
