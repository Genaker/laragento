<?php

namespace Laragento\Modules;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\Store;

/** What the modules share. They use the connection of the models, so they work in Laravel, in Magento and in a plain script. */
abstract class Module
{
    protected static function db(): Connection
    {
        return (new Store)->getConnection();
    }

    protected static function table(string $table, ?string $as = null): Builder
    {
        return static::db()->table($table, $as);
    }

    /** ID of a store by its ID or code; without it the default store of the shop */
    protected static function storeId(int|string|null $store): int
    {
        if (is_int($store)) {
            return $store;
        }
        $id = $store === null
            ? static::table('store_website as w')
                ->join('store_group as g', 'g.group_id', '=', 'w.default_group_id')
                ->where('w.is_default', 1)->value('g.default_store_id')
            : static::table('store')->where('code', $store)->value('store_id');

        return $id === null ? throw new ModuleException("There is no store \"{$store}\"") : (int) $id;
    }

    protected static function websiteId(int $storeId): int
    {
        return (int) static::table('store')->where('store_id', $storeId)->value('website_id');
    }

    /** ID of a product: a text is its SKU, a number is its ID */
    protected static function productId(int|string|CatalogProductEntity $product): int
    {
        if ($product instanceof CatalogProductEntity) {
            return (int) $product->entity_id;
        }
        $id = static::table('catalog_product_entity')
            ->where(is_int($product) ? 'entity_id' : 'sku', $product)->value('entity_id');

        return $id === null ? throw new ModuleException("There is no product {$product}") : (int) $id;
    }
}
