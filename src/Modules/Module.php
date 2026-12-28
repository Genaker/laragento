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
        $stores = static::stores();
        $id = $store === null ? $stores['default'] : $stores['codes'][$store] ?? null;

        return $id ?? throw new ModuleException("There is no store \"{$store}\"");
    }

    protected static function websiteId(int $storeId): int
    {
        return static::stores()['websites'][$storeId] ?? 0;
    }

    /** @return array{default: ?int, codes: array<string, int>, websites: array<int, int>} */
    private static function stores(): array
    {
        return Cache::remember(Cache::CONFIG, 'stores', function () {
            $rows = static::table('store as s')->join('store_website as w', 'w.website_id', '=', 's.website_id')
                ->leftJoin('store_group as g', 'g.group_id', '=', 'w.default_group_id')
                ->get(['s.store_id', 's.code', 's.website_id', 'w.is_default', 'g.default_store_id']);
            $default = $rows->firstWhere('is_default', 1)?->default_store_id;

            return [
                'default' => $default === null ? null : (int) $default,
                'codes' => $rows->pluck('store_id', 'code')->map(fn ($id) => (int) $id)->all(),
                'websites' => $rows->pluck('website_id', 'store_id')->map(fn ($id) => (int) $id)->all(),
            ];
        }, ['stores']);
    }

    /** @param int[] $ids @return array<int, string> ID => simple, configurable... */
    protected static function types(array $ids): array
    {
        return Cache::each('types', $ids, fn ($missing) => static::table('catalog_product_entity')
            ->whereIntegerInRaw('entity_id', $missing)->pluck('type_id', 'entity_id')->all());
    }

    /** ID of a product: a text is its SKU, a number is its ID */
    protected static function productId(int|string|CatalogProductEntity $product): int
    {
        if ($product instanceof CatalogProductEntity) {
            return (int) $product->entity_id;
        }
        $field = is_int($product) ? 'entity_id' : 'sku';
        $id = Cache::once("product.{$field}.{$product}", fn () => static::table('catalog_product_entity')
            ->where($field, $product)->value('entity_id'));

        return $id === null ? throw new ModuleException("There is no product {$product}") : (int) $id;
    }
}
