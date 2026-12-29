<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;

/**
 * Can this quantity be bought: Stock::check('24-MB01', 3) is null when it can, otherwise the reason
 *
 * For one stock. If the shop has the inventory of Adobe (MSI), the orders that are not shipped yet are taken into account.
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
    public static function check(int|string|CatalogProductEntity $product, float $qty = 1, int $group = 0): ?string
    {
        $id = static::productId($product);
        $item = static::items([$id], $group)[$id] ?? null;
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
    public static function available(int|string|CatalogProductEntity $product): ?float
    {
        $id = static::productId($product);

        return static::rest(static::items([$id])[$id] ?? null);
    }

    /**
     * The stock of many products
     *
     * @param int[] $ids
     * @return array<int, array{in_stock: bool, qty: ?float}> "qty" as in available(); for a configurable, grouped or bundle product it
     *   is null, its products have it
     */
    public static function many(array $ids): array
    {
        return Cache::batch(function () use ($ids) {
            $sellable = array_flip(static::sellable($ids));
            $types = static::types($ids);
            $items = static::items($ids);

            return array_combine($ids, array_map(fn ($id) => [
                'in_stock' => isset($sellable[$id]),
                'qty' => in_array($types[$id] ?? '', self::PARENTS, true) ? null : static::rest($items[$id] ?? null),
            ], $ids));
        });
    }

    private static function rest(?object $item): ?float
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
    public static function sellable(array $ids): array
    {
        return Cache::batch(fn () => static::inStock($ids));
    }

    private static function inStock(array $ids): array
    {
        $result = [];
        foreach (array_chunk($ids, 1000) as $part) {
            $types = static::types($part);
            $parents = ['configurable' => [], 'grouped' => []];
            // the stock of what is inside is read with the same query
            static::items(array_merge($part, ...Catalog::children($part), ...Catalog::children($part, 'grouped')));
            foreach (static::items($part) as $id => $item) {
                $isAlone = in_array($types[$id] ?? '', ['simple', 'virtual', 'downloadable'], true);
                if ($item->manage_stock && (! $item->is_in_stock || ($isAlone && ! $item->backorders && $item->qty <= $item->min_qty))) {
                    continue;
                }
                isset($parents[$types[$id] ?? '']) ? $parents[$types[$id]][] = $id : $result[] = $id;
            }
            foreach (array_filter($parents) as $type => $list) {
                $children = Catalog::children($list, $type);
                $sellable = array_flip(static::inStock(array_values(array_unique(array_merge([], ...array_values($children))))));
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
    public static function subtract(int $product, float $qty): bool
    {
        $item = static::items([$product])[$product] ?? null;
        if (! $item?->manage_stock) {
            return false;
        }
        $left = $item->qty - $qty;
        $isOver = $left <= $item->min_qty && ! $item->backorders;
        static::table('cataloginventory_stock_item')->where('product_id', $product)->where('stock_id', 1)
            ->update(['qty' => $left] + ($isOver ? ['is_in_stock' => 0, 'stock_status_changed_auto' => 1] : []));
        // the index: other products are counted by the cron of Magento
        static::table('cataloginventory_stock_status')->where('product_id', $product)
            ->update(['qty' => $left] + ($isOver ? ['stock_status' => 0] : []));

        return $isOver;
    }

    /** After a canceled order, in a shop without Multi-Source Inventory */
    public static function giveBack(int $product, float $qty): void
    {
        $item = static::items([$product])[$product] ?? null;
        if (! $item?->manage_stock) {
            return;
        }
        $left = $item->qty + $qty;
        $isBack = $left > $item->min_qty;
        static::table('cataloginventory_stock_item')->where('product_id', $product)->where('stock_id', 1)
            ->update(['qty' => $left] + ($isBack ? ['is_in_stock' => 1, 'stock_status_changed_auto' => 1] : []));
        static::table('cataloginventory_stock_status')->where('product_id', $product)
            ->update(['qty' => $left] + ($isBack ? ['stock_status' => 1] : []));
    }

    /** Products whose stock is not more than this. @return array SKU => quantity, the smallest first */
    public static function low(float $qty = 5, int $limit = 100): array
    {
        $isCounted = Settings::isOn('cataloginventory/item_options/manage_stock');

        return static::table('cataloginventory_stock_item as s')
            ->join('catalog_product_entity as p', 'p.entity_id', '=', 's.product_id')
            ->whereIn('p.type_id', ['simple', 'virtual', 'downloadable'])
            ->where('s.stock_id', 1)
            ->where('s.qty', '<=', $qty)
            ->where(fn ($query) => $query
                ->where(fn ($own) => $own->where('s.use_config_manage_stock', 0)->where('s.manage_stock', 1))
                ->when($isCounted, fn ($all) => $all->orWhere('s.use_config_manage_stock', 1)))
            ->orderBy('s.qty')->orderBy('p.sku')
            ->limit($limit)
            ->get(['p.sku', 's.qty'])
            ->mapWithKeys(fn ($row) => [$row->sku => (float) $row->qty])->all();
    }

    /** The rows of the stock with the settings of the shop in place of "Use Config Settings" */
    private static function items(array $ids, int $group = 0): array
    {
        return Cache::each("stock.{$group}", $ids, fn ($missing) => static::readItems($missing, $group), isLive: true);
    }

    private static function readItems(array $ids, int $group): array
    {
        $paths = array_map(fn ($field) => "cataloginventory/item_options/{$field}", array_keys(self::FIELDS));
        $settings = Settings::many($paths);
        $rows = static::table('cataloginventory_stock_item')->whereIntegerInRaw('product_id', $ids)->where('stock_id', 1)
            ->get(['product_id', 'qty', 'is_in_stock', 'is_qty_decimal', ...array_keys(self::FIELDS), ...array_values(self::FIELDS)]);
        $reserved = static::reserved($ids);
        $items = [];
        foreach ($rows as $row) {
            foreach (self::FIELDS as $field => $flag) {
                $value = $row->$flag ? $settings["cataloginventory/item_options/{$field}"] : $row->$field;
                $row->$field = $field === 'min_sale_qty' ? static::ofGroup($value, $group) : (float) $value;
            }
            $row->qty = (float) $row->qty + ($reserved[$row->product_id] ?? 0);
            $items[(int) $row->product_id] = $row;
        }

        return $items;
    }

    /** The smallest quantity can be different for groups: {"0":1,"2":10}, where 32000 is all groups */
    private static function ofGroup(mixed $value, int $group): float
    {
        $groups = is_string($value) && str_starts_with($value, '{') ? json_decode($value, true) : null;

        return (float) (is_array($groups) ? $groups[$group] ?? $groups[32000] ?? 1 : $value);
    }

    /** Sold but not shipped yet, a negative number */
    private static function reserved(array $ids): array
    {
        static $hasReservations = [];
        $name = static::db()->getName().static::db()->getDatabaseName();
        if (! ($hasReservations[$name] ??= static::db()->getSchemaBuilder()->hasTable('inventory_reservation'))) {
            return [];
        }

        return static::table('inventory_reservation as r')->join('catalog_product_entity as p', 'p.sku', '=', 'r.sku')
            ->where('r.stock_id', 1)->whereIntegerInRaw('p.entity_id', $ids)
            ->groupBy('p.entity_id')->selectRaw('p.entity_id, SUM(r.quantity) AS reserved')
            ->pluck('reserved', 'entity_id')->map(fn ($qty) => (float) $qty)->all();
    }
}
