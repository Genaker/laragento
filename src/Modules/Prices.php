<?php

namespace Laragento\Modules;

use Illuminate\Support\Collection;
use Laragento\Eav\Values;
use Laragento\Events\PricesFound;
use Laragento\Events\TiersFound;
use Laragento\Models\CatalogProductEntity;

/**
 * What a product costs for a customer now: Prices::make()->final('24-MB01', group: 2, qty: 10)
 *
 * It is the smallest of the price, the special price in its dates, the price for this quantity and group (tier price) and
 * the catalog price rules. A configurable or grouped product costs as its cheapest product, "from".
 * The money is in the base currency, without taxes and without custom options.
 */
class Prices extends Module
{
    private const ALONE = ['simple', 'virtual', 'downloadable'];

    /** @param int $group ID of the customer group, 0 is a visitor who is not logged in */
    public function final(
        int|string|CatalogProductEntity $product,
        int $group = 0,
        float $qty = 1,
        int|string|null $store = null
    ): ?float {
        $id = $this->productId($product);

        return $this->many([$id], $group, $qty, $store)[$id] ?? null;
    }

    /**
     * Prices of many products with a few queries, for a page of a category
     *
     * @param int[] $ids
     * @param float|array $qty the same for all, or ID => quantity
     * @return array<int, float> ID => price; a product that cannot be bought (no price, no products inside) is not here
     */
    public function many(array $ids, int $group = 0, float|array $qty = 1, int|string|null $store = null): array
    {
        return Cache::make()->batch(fn () => $this->count($ids, $group, $qty, $this->storeId($store)));
    }

    protected function count(array $ids, int $group, float|array $qty, int $storeId): array
    {
        $prices = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $part) {
            $types = new Collection($this->types($part));
            // for these products and everything inside them at once
            $inside = array_merge([], ...Catalog::make()->children($part, 'configurable', $storeId), ...Catalog::make()->children($part, 'grouped', $storeId));
            $this->values([...$part, ...$inside], $storeId);
            $alone = array_merge($this->ofTypes($types, self::ALONE), $inside);
            $this->tierRows($alone, $group, $this->websiteId($storeId));
            $this->rules($alone, $group, $storeId);
            $inside && Stock::make()->sellable([...$part, ...$inside], $storeId);
            $own = $this->alone($this->ofTypes($types, self::ALONE), $group, $qty, $storeId);
            // a bundle and types of other modules: what Magento has counted
            $others = array_diff($types->keys()->all(), $this->ofTypes($types, [...self::ALONE, 'configurable', 'grouped']));
            if ($others) {
                $websiteId = $this->websiteId($storeId);
                $own += Cache::make()->each("index.{$websiteId}.{$group}", $others, fn ($missing) => $this->table('catalog_product_index_price')
                    ->whereIntegerInRaw('entity_id', $missing)->where('customer_group_id', $group)->where('website_id', $websiteId)
                    ->pluck('min_price', 'entity_id')->map(fn ($price) => (float) $price)->all(), isLive: true);
            }
            $this->tell($found = new PricesFound($own, $group, $storeId));
            $prices += $found->prices;
            foreach (['configurable', 'grouped'] as $type) {
                $prices += $this->cheapest($this->ofTypes($types, [$type]), $type, $group, $storeId);
            }
        }

        return $prices;
    }

    /**
     * The usual prices, to cross out when the final one is lower
     *
     * @param int[] $ids
     * @return array<int, float> ID => price
     */
    public function regular(array $ids, int|string|null $store = null): array
    {
        return Cache::make()->batch(fn () => $this->usual($ids, $this->storeId($store)));
    }

    protected function usual(array $ids, int $storeId): array
    {
        $children = Catalog::make()->children($ids, 'configurable', $storeId) + Catalog::make()->children($ids, 'grouped', $storeId);
        $own = (new Collection($this->values(array_merge($ids, ...array_values($children)), $storeId)))->map(fn ($row) => $row->price);
        $prices = [];
        foreach ($ids as $id) {
            $price = isset($children[$id]) ? $own->only($children[$id])->whereNotNull()->min() : $own[$id] ?? null;
            if ($price !== null) {
                $prices[$id] = (float) $price;
            }
        }

        return $prices;
    }

    /**
     * Prices for quantities, as the table "Buy 10 for $5 each"
     *
     * @return array quantity => price, only the ones that are lower than the usual price
     */
    public function tiers(int|string|CatalogProductEntity $product, int $group = 0, int|string|null $store = null): array
    {
        $id = $this->productId($product);
        $storeId = $this->storeId($store);

        // the data is loaded once and then counted for every quantity
        return Cache::make()->batch(function () use ($id, $group, $storeId) {
            $one = $this->many([$id], $group, 1, $storeId)[$id] ?? null;
            $tiers = [];
            foreach ($this->tierRows([$id], $group, $this->websiteId($storeId))[$id] ?? [] as $row) {
                $price = $this->many([$id], $group, (float) $row->qty, $storeId)[$id] ?? null;
                if ($row->qty > 1 && $price !== null && $price < $one) {
                    $tiers[(string) (float) $row->qty] = $price;
                }
            }
            ksort($tiers, SORT_NUMERIC);

            return $tiers;
        });
    }

    // inside

    protected function ofTypes(Collection $types, array $wanted): array
    {
        return $types->filter(fn ($type) => in_array($type, $wanted, true))->keys()->all();
    }

    protected function alone(array $ids, int $group, float|array $qty, int $storeId): array
    {
        if (! $ids) {
            return [];
        }
        $websiteId = $this->websiteId($storeId);
        $today = Settings::make()->now($storeId)->format('Y-m-d');
        $tiers = $this->tierRows($ids, $group, $websiteId);
        $rules = $this->rules($ids, $group, $storeId);
        $prices = [];
        foreach ($this->values($ids, $storeId) as $id => $product) {
            if ($product->price === null) {
                continue;
            }
            $price = (float) $product->price;
            $final = min($price, $this->tier($tiers[$id] ?? [], $price, is_array($qty) ? $qty[$id] ?? 1 : $qty));
            // both days are included; zero means that there is no special price
            if ((float) $product->special_price
                && (! $product->special_from_date || $product->special_from_date->format('Y-m-d') <= $today)
                && (! $product->special_to_date || $product->special_to_date->format('Y-m-d') >= $today)
            ) {
                $final = min($final, (float) $product->special_price);
            }
            if (isset($rules[$id])) {
                $final = min($final, (float) $rules[$id]);
            }
            $prices[$id] = max(0.0, $final);
        }

        return $prices;
    }

    /** @return array<int, float|string> ID => the price of the catalog price rules for today */
    protected function rules(array $ids, int $group, int $storeId): array
    {
        $today = Settings::make()->now($storeId)->format('Y-m-d');
        $websiteId = $this->websiteId($storeId);

        return Cache::make()->each("rules.{$today}.{$websiteId}.{$group}", $ids, fn ($missing) => $this->table('catalogrule_product_price')
            ->whereIntegerInRaw('product_id', $missing)
            ->where('rule_date', $today)->where('website_id', $websiteId)->where('customer_group_id', $group)
            ->pluck('rule_price', 'product_id')->all(), isLive: true);
    }

    /** @return array<int, object> ID => the price, the special price and the dates of it */
    protected function values(array $ids, int $storeId): array
    {
        return Cache::make()->each("prices.{$storeId}", $ids, fn ($missing) => array_map(fn ($row) => (object) $row,
            Values::read(new CatalogProductEntity(), $missing, ['price', 'special_price', 'special_from_date', 'special_to_date'], $storeId)), isLive: true);
    }

    protected function cheapest(array $ids, string $type, int $group, int $storeId): array
    {
        if (! $ids) {
            return [];
        }
        $children = Catalog::make()->children($ids, $type, $storeId);
        $all = array_values(array_unique(array_merge([], ...array_values($children))));
        $sellable = array_flip(Stock::make()->sellable($all, $storeId));
        $own = $this->many($all, $group, 1, $storeId);
        $prices = [];
        foreach ($children as $parent => $list) {
            // when nothing is in stock, the page still shows a price
            $list = array_filter($list, fn ($id) => isset($sellable[$id])) ?: $list;
            $list = array_intersect_key($own, array_flip($list));
            if ($list) {
                $prices[$parent] = min($list);
            }
        }

        return $prices;
    }

    /** Rows for this group and for all groups; a price of the website replaces the same one of all websites */
    protected function tierRows(array $ids, int $group, int $websiteId): array
    {
        $rows = Cache::make()->each("tiers.{$websiteId}.{$group}", $ids, fn ($missing) => $this->readTiers($missing, $group, $websiteId), isLive: true);
        $ids && $this->tell($found = new TiersFound($rows, $ids, $group, $websiteId));

        return $ids ? $found->rows : [];
    }

    protected function readTiers(array $ids, int $group, int $websiteId): array
    {
        $rows = $this->table('catalog_product_entity_tier_price')->whereIntegerInRaw('entity_id', $ids)
            ->whereIn('website_id', [0, $websiteId])
            ->where(fn ($query) => $query->where('all_groups', 1)->orWhere('customer_group_id', $group))
            ->orderBy('website_id')
            ->get(['entity_id', 'all_groups', 'customer_group_id', 'qty', 'value', 'percentage_value']);
        $result = [];
        foreach ($rows as $row) {
            $result[$row->entity_id][($row->all_groups ? 'all' : $row->customer_group_id).'-'.(float) $row->qty] = $row;
        }

        return $result;
    }

    protected function tier(array $rows, float $price, float $qty): float
    {
        $best = $price;
        $bestQty = 0.0;
        $isForAll = true;
        foreach ($rows as $row) {
            $value = $row->percentage_value !== null
                ? $price * (1 - $row->percentage_value / 100)
                : (float) $row->value;
            if ($qty < $row->qty || $row->qty < $bestQty
                || ((float) $row->qty === $bestQty && ! $isForAll && $row->all_groups)
            ) {
                continue;
            }
            if ($value < $best) {
                [$best, $bestQty, $isForAll] = [$value, (float) $row->qty, (bool) $row->all_groups];
            }
        }

        return $best;
    }
}
