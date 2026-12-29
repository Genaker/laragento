<?php

namespace Laragento\Modules;

use Illuminate\Database\Query\Builder;

/**
 * The tables of Multi-Source Inventory (MSI). A website sells from one stock, and a stock is a few sources: warehouses or shops.
 * Laragento\Modules\Stock asks here, so nothing else has to know whether the shop has MSI.
 *
 * The stock number 1 is the one that every shop has, its quantities are also in the old tables.
 */
class Inventory extends Module
{
    public const DEFAULT_STOCK = 1;

    /** @var array<string, bool> */
    private static array $isOn = [];

    private static bool $isWanted = true;

    /** A shop that has switched the modules Magento_Inventory* off still has their tables: use(false) */
    public static function use(bool $isWanted): void
    {
        self::$isWanted = $isWanted;
    }

    public static function isOn(): bool
    {
        return self::$isWanted
            && (self::$isOn[static::db()->getName().static::db()->getDatabaseName()] ??= static::db()->getSchemaBuilder()->hasTable('inventory_reservation'));
    }

    /** The stock that the website of this store sells from */
    public static function stockOf(int $storeId): int
    {
        if (! static::isOn()) {
            return self::DEFAULT_STOCK;
        }

        return Cache::once("stock.of.{$storeId}", fn () => (int) (static::table('inventory_stock_sales_channel as c')
            ->join('store_website as w', 'w.code', '=', 'c.code')->join('store as s', 's.website_id', '=', 'w.website_id')
            ->where('c.type', 'website')->where('s.store_id', $storeId)->value('c.stock_id') ?? self::DEFAULT_STOCK));
    }

    /**
     * What is in the sources of a stock together. Only sources that are enabled, and only where the product is "In Stock"
     *
     * @param int[] $ids
     * @return array<int, float> ID of the product => quantity; a product that is in no source is not here
     */
    public static function quantities(array $ids, int $stock): array
    {
        return static::sums(static::sources($stock)->whereIntegerInRaw('p.entity_id', $ids));
    }

    /**
     * The same, for each source. Orders that are not shipped yet are not subtracted: Magento chooses the source when it ships
     *
     * @param int[] $ids
     * @return array<int, array> ID of the product => list of ['code', 'name', 'qty'], in the order of the sources in the stock
     */
    public static function bySource(array $ids, int $stock): array
    {
        $found = [];
        foreach (static::isOn() ? static::sources($stock)->whereIntegerInRaw('p.entity_id', $ids)->orderBy('l.priority')->orderBy('s.source_code')
            ->get(['p.entity_id', 's.source_code', 's.name', 'i.quantity']) : [] as $row) {
            $found[(int) $row->entity_id][] = ['code' => $row->source_code, 'name' => $row->name, 'qty' => (float) $row->quantity];
        }

        return $found;
    }

    /**
     * Sold but not shipped yet
     *
     * @param int[] $ids
     * @return array<int, float> ID of the product => a negative number
     */
    public static function reserved(array $ids, int $stock): array
    {
        return ! static::isOn() ? [] : static::sums(static::table('inventory_reservation as i')->join('catalog_product_entity as p', 'p.sku', '=', 'i.sku')
            ->where('i.stock_id', $stock)->whereIntegerInRaw('p.entity_id', $ids));
    }

    /**
     * An order takes products (a negative quantity) or gives them back. Magento subtracts them from a source when they are shipped
     *
     * @param array<int, float> $changes ID of the product => quantity
     * @param string $event order_placed or order_canceled
     */
    public static function reserve(array $changes, int $storeId, string $event, int $orderId, string $number): void
    {
        $skus = static::table('catalog_product_entity')->whereIntegerInRaw('entity_id', array_keys($changes))->pluck('sku', 'entity_id')->all();
        $stock = static::stockOf($storeId);
        $metadata = json_encode(['event_type' => $event, 'object_type' => 'order', 'object_id' => (string) $orderId, 'object_increment_id' => $number]);
        static::table('inventory_reservation')->insert(array_values(array_map(fn ($id) => [
            'stock_id' => $stock, 'sku' => $skus[$id], 'quantity' => $changes[$id], 'metadata' => $metadata,
        ], array_keys(array_intersect_key($changes, $skus)))));
    }

    /** Leaves the products that can be bought, as the index of Magento says. @param string $id the column with the ID */
    public static function onlySalable(Builder $query, string $id, int $storeId): void
    {
        $stock = static::stockOf($storeId);
        $query->whereExists(fn ($exists) => $stock === self::DEFAULT_STOCK
            ? $exists->from('cataloginventory_stock_status as s')->whereColumn('s.product_id', $id)->where('s.stock_status', 1)
            : $exists->from("inventory_stock_{$stock} as s")->join('catalog_product_entity as sp', 'sp.sku', '=', 's.sku')->whereColumn('sp.entity_id', $id)->where('s.is_salable', 1));
    }

    /** Writes into the index that the products are in stock or not. Magento does it with its queue, and it does not know about our orders */
    public static function index(array $ids, bool $isSalable, int $storeId): void
    {
        if (! $ids) {
            return;
        }
        $stock = static::stockOf($storeId);
        $stock === self::DEFAULT_STOCK
            ? static::table('cataloginventory_stock_status')->whereIntegerInRaw('product_id', $ids)->update(['stock_status' => (int) $isSalable])
            : static::table("inventory_stock_{$stock}")->whereIn('sku', static::table('catalog_product_entity')->whereIntegerInRaw('entity_id', $ids)->pluck('sku')->all())
                ->update(['is_salable' => (int) $isSalable]);
    }

    /** The products of a stock with their rows in its sources. For the other modules */
    public static function sources(int $stock): Builder
    {
        return static::table('inventory_source_item as i')->join('catalog_product_entity as p', 'p.sku', '=', 'i.sku')
            ->join('inventory_source as s', 's.source_code', '=', 'i.source_code')
            ->join('inventory_source_stock_link as l', 'l.source_code', '=', 'i.source_code')
            ->where('l.stock_id', $stock)->where('s.enabled', 1)->where('i.status', 1);
    }

    private static function sums(Builder $query): array
    {
        return $query->groupBy('p.entity_id')->selectRaw('p.entity_id, SUM(i.quantity) AS total')->pluck('total', 'entity_id')->map(fn ($qty) => (float) $qty)->all();
    }
}
