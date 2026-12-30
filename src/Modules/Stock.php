<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;

/**
 * Can this quantity be bought: Stock::make()->check('24-MB01', 3) is null when it can, otherwise the reason
 *
 * Everything is for a store, without it for the default one. With Multi-Source Inventory it is the stock of its website: all of its
 * sources together, without the orders that are not shipped yet. See Laragento\Modules\Inventory.
 */
class Stock extends Module
{
    private const PARENTS = ['configurable', 'grouped', 'bundle'];

    private const FIELDS = [
        'manage_stock' => 'use_config_manage_stock',
        'backorders' => 'use_config_backorders',
        'min_qty' => 'use_config_min_qty',
        'min_sale_qty' => 'use_config_min_sale_qty',
        'max_sale_qty' => 'use_config_max_sale_qty',
        'notify_stock_qty' => 'use_config_notify_stock_qty',
        'enable_qty_increments' => 'use_config_enable_qty_inc',
        'qty_increments' => 'use_config_qty_increments',
    ];

    /**
     * The reason why not, with the codes of Magento
     *
     * @return string|null qty_min, qty_max, qty_increments, qty_decimal, out_stock or qty_available
     */
    public function check(int|string|CatalogProductEntity $product, float $qty = 1, int $group = 0, int|string|null $store = null): ?string
    {
        $id = $this->productId($product);
        $item = $this->items([$id], $this->storeId($store), $group)[$id] ?? null;
        if ($item === null) {
            return 'out_stock';
        }
        if ($item->min_sale_qty && $qty < $item->min_sale_qty) {
            return 'qty_min';
        }
        if ($item->max_sale_qty && $qty > $item->max_sale_qty) {
            return 'qty_max';
        }
        if (! $item->is_qty_decimal && floor($qty) !== $qty) {
            return 'qty_decimal';
        }
        if ($item->enable_qty_increments && $item->qty_increments
            && abs($qty / $item->qty_increments - round($qty / $item->qty_increments)) > 0.0001
        ) {
            return 'qty_increments';
        }
        if (! $item->manage_stock) {
            return null;
        }
        if (! $item->is_in_stock) {
            return 'out_stock';
        }

        return $item->qty - $item->min_qty - $qty < 0 && ! $item->backorders ? 'qty_available' : null;
    }

    /** How many can be sold now; null means that nobody counts them, or it can be ordered in advance */
    public function available(int|string|CatalogProductEntity $product, int|string|null $store = null): ?float
    {
        $id = $this->productId($product);

        return $this->rest($this->items([$id], $this->storeId($store))[$id] ?? null);
    }

    /**
     * The stock of many products
     *
     * @param int[] $ids
     * @return array<int, array{in_stock: bool, qty: ?float}> "qty" as in available(); for a configurable, grouped or bundle product it
     *   is null, its products have it
     */
    public function many(array $ids, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return Cache::make()->batch(function () use ($ids, $storeId) {
            $sellable = array_flip($this->sellable($ids, $storeId));
            $types = $this->types($ids);
            $items = $this->items($ids, $storeId);

            return array_combine($ids, array_map(fn ($id) => [
                'in_stock' => isset($sellable[$id]),
                'qty' => in_array($types[$id] ?? '', self::PARENTS, true) ? null : $this->rest($items[$id] ?? null),
            ], $ids));
        });
    }

    /**
     * How many are in every warehouse, in a shop with Multi-Source Inventory
     *
     * @param int[] $ids
     * @return array<int, array> ID => list of ['code', 'name', 'qty']; the orders that are not shipped yet are still in these numbers
     */
    public function sources(array $ids, int|string|null $store = null): array
    {
        return Inventory::make()->bySource($ids, Inventory::make()->stockOf($this->storeId($store)));
    }

    protected function rest(?object $item): ?float
    {
        if ($item === null || ($item->manage_stock && ! $item->is_in_stock)) {
            return 0.0;
        }

        return $item->manage_stock && ! $item->backorders ? max(0.0, $item->qty - $item->min_qty) : null;
    }

    /**
     * The ones of these products that are in stock. A configurable or grouped product needs one that is, inside.
     *
     * @param int[] $ids
     * @return int[]
     */
    public function sellable(array $ids, int|string|null $store = null): array
    {
        return Cache::make()->batch(fn () => $this->inStock($ids, $this->storeId($store)));
    }

    protected function inStock(array $ids, int $storeId): array
    {
        $result = [];
        foreach (array_chunk($ids, 1000) as $part) {
            $types = $this->types($part);
            $parents = ['configurable' => [], 'grouped' => []];
            // the stock of what is inside is read with the same query
            $this->items(array_merge($part, ...Catalog::make()->children($part), ...Catalog::make()->children($part, 'grouped')), $storeId);
            foreach ($this->items($part, $storeId) as $id => $item) {
                $isAlone = in_array($types[$id] ?? '', ['simple', 'virtual', 'downloadable'], true);
                if ($item->manage_stock && (! $item->is_in_stock || ($isAlone && ! $item->backorders && $item->qty <= $item->min_qty))) {
                    continue;
                }
                isset($parents[$types[$id] ?? '']) ? $parents[$types[$id]][] = $id : $result[] = $id;
            }
            foreach (array_filter($parents) as $type => $list) {
                $children = Catalog::make()->children($list, $type);
                $sellable = array_flip($this->inStock(array_values(array_unique(array_merge([], ...array_values($children)))), $storeId));
                foreach ($children as $id => $inside) {
                    if (array_intersect_key(array_flip($inside), $sellable)) {
                        $result[] = $id;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * After an order, in a shop without Multi-Source Inventory; a product that nobody counts does not change
     *
     * @return bool was it the last one
     */
    public function subtract(int $product, float $qty): bool
    {
        $item = $this->readItems([$product], Inventory::DEFAULT_STOCK, 0, true)[$product] ?? null;
        if (! $item?->manage_stock) {
            return false;
        }
        $left = $item->qty - $qty;
        $isOver = $left <= $item->min_qty && ! $item->backorders;
        $this->table('cataloginventory_stock_item')->where('product_id', $product)->where('stock_id', 1)
            ->update(['qty' => $left] + ($isOver ? ['is_in_stock' => 0, 'stock_status_changed_auto' => 1] : []));
        // the index: other products are counted by the cron of Magento
        $this->table('cataloginventory_stock_status')->where('product_id', $product)
            ->update(['qty' => $left] + ($isOver ? ['stock_status' => 0] : []));

        return $isOver;
    }

    /** After a canceled order, in a shop without Multi-Source Inventory */
    public function giveBack(int $product, float $qty, bool $isInStockAgain = true): void
    {
        $item = $this->readItems([$product], Inventory::DEFAULT_STOCK, 0, true)[$product] ?? null;
        if (! $item?->manage_stock) {
            return;
        }
        $left = $item->qty + $qty;
        $isBack = $isInStockAgain && $left > $item->min_qty;
        $this->table('cataloginventory_stock_item')->where('product_id', $product)->where('stock_id', 1)
            ->update(['qty' => $left] + ($isBack ? ['is_in_stock' => 1, 'stock_status_changed_auto' => 1] : []));
        $this->table('cataloginventory_stock_status')->where('product_id', $product)
            ->update(['qty' => $left] + ($isBack ? ['stock_status' => 1] : []));
    }

    /**
     * After an order that has reserved products, in a shop with Multi-Source Inventory: the lists of products follow
     *
     * @param int[] $ids
     * @return int[] those that are not in stock now, with the configurable and grouped products around them
     */
    public function follow(array $ids, int $storeId): array
    {
        $around = array_map('intval', [
            ...$this->table('catalog_product_super_link')->whereIntegerInRaw('product_id', $ids)->pluck('parent_id')->all(),
            ...$this->table('catalog_product_link')->where('link_type_id', 3)->whereIntegerInRaw('linked_product_id', $ids)->pluck('product_id')->all(),
        ]);
        $all = array_values(array_unique([...$ids, ...$around]));
        $sellable = $this->inStock($all, $storeId);
        Inventory::make()->index($sellable, true, $storeId);
        Inventory::make()->index($gone = array_values(array_diff($all, $sellable)), false, $storeId);

        return $gone;
    }

    /** Products whose stock is not more than this. @return array SKU => quantity, the smallest first */
    public function low(float $qty = 5, int $limit = 100, int|string|null $store = null): array
    {
        $stock = Inventory::make()->stockOf($this->storeId($store));
        // a product that is in no source of the stock is not sold there
        $sums = $stock === Inventory::DEFAULT_STOCK ? null : Inventory::make()->sources($stock)->groupBy('p.entity_id')->selectRaw('p.entity_id, SUM(i.quantity) AS qty');
        $column = $sums ? 'q.qty' : 's.qty';
        $isCounted = Settings::make()->isOn('cataloginventory/item_options/manage_stock');

        return $this->table('cataloginventory_stock_item as s')
            ->join('catalog_product_entity as p', 'p.entity_id', '=', 's.product_id')
            ->whereIn('p.type_id', ['simple', 'virtual', 'downloadable'])
            ->when($sums, fn ($query) => $query->joinSub($sums, 'q', 'q.entity_id', '=', 'p.entity_id'))
            ->where('s.stock_id', 1)
            ->where($column, '<=', $qty)
            ->where(fn ($query) => $query
                ->where(fn ($own) => $own->where('s.use_config_manage_stock', 0)->where('s.manage_stock', 1))
                ->when($isCounted, fn ($all) => $all->orWhere('s.use_config_manage_stock', 1)))
            ->orderBy($column)->orderBy('p.sku')
            ->limit($limit)
            ->get(['p.sku', $column])
            ->mapWithKeys(fn ($row) => [$row->sku => (float) $row->qty])->all();
    }

    /** The rows of the stock with the settings of the shop in place of "Use Config Settings" */
    protected function items(array $ids, int $storeId, int $group = 0): array
    {
        $stock = Inventory::make()->stockOf($storeId);

        return Cache::make()->each("stock.{$stock}.{$group}", $ids, fn ($missing) => $this->readItems($missing, $stock, $group), isLive: true);
    }

    /** @param bool $isLocked the newest quantity, and nobody changes it until the end of the transaction */
    protected function readItems(array $ids, int $stock, int $group, bool $isLocked = false): array
    {
        $paths = array_map(fn ($field) => "cataloginventory/item_options/{$field}", array_keys(self::FIELDS));
        $settings = Settings::make()->many($paths);
        $rows = $this->table('cataloginventory_stock_item')->whereIntegerInRaw('product_id', $ids)->where('stock_id', 1)
            ->when($isLocked, fn ($query) => $query->lockForUpdate())->get(['product_id', 'qty', 'is_in_stock', 'is_qty_decimal', ...array_keys(self::FIELDS), ...array_values(self::FIELDS)]);
        $reserved = Inventory::make()->reserved($ids, $stock);
        // the settings of a product are in the old table for every stock, and its quantity only for the default one
        $isOther = $stock !== Inventory::DEFAULT_STOCK;
        $types = $isOther ? $this->types($ids) : [];
        $quantities = $isOther ? Inventory::make()->quantities($ids, $stock) : [];
        $items = [];
        foreach ($rows as $row) {
            foreach (self::FIELDS as $field => $flag) {
                $value = $row->$flag ? $settings["cataloginventory/item_options/{$field}"] : $row->$field;
                $row->$field = $field === 'min_sale_qty' ? $this->ofGroup($value, $group) : (float) $value;
            }
            if ($isOther && ! in_array($types[$row->product_id] ?? '', self::PARENTS, true)) {
                $row->qty = $quantities[$row->product_id] ?? 0;
                $row->is_in_stock = (int) isset($quantities[$row->product_id]);
            }
            $row->qty = (float) $row->qty + ($reserved[$row->product_id] ?? 0);
            $items[(int) $row->product_id] = $row;
        }

        return $items;
    }

    /** The smallest quantity can be different for groups: {"0":1,"2":10}, where 32000 is all groups */
    protected function ofGroup(mixed $value, int $group): float
    {
        $groups = is_string($value) && str_starts_with($value, '{') ? json_decode($value, true) : null;

        return (float) (is_array($groups) ? $groups[$group] ?? $groups[32000] ?? 1 : $value);
    }
}
