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

    /** @return array{default: ?int, codes: array<string, int>, first: array<string, int>, websites: array<int, int>} "first" is the default store of a website */
    protected static function stores(): array
    {
        return Cache::remember(Cache::CONFIG, 'websites', function () {
            $rows = static::table('store as s')->join('store_website as w', 'w.website_id', '=', 's.website_id')
                ->leftJoin('store_group as g', 'g.group_id', '=', 'w.default_group_id')
                ->get(['s.store_id', 's.code', 's.website_id', 'w.is_default', 'g.default_store_id', 'w.code as website']);
            $default = $rows->firstWhere('is_default', 1)?->default_store_id;

            return [
                'default' => $default === null ? null : (int) $default,
                'codes' => $rows->pluck('store_id', 'code')->map(fn ($id) => (int) $id)->all(),
                'first' => $rows->pluck('default_store_id', 'website')->map(fn ($id) => (int) $id)->all(),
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
        $id = is_int($product) ? (static::types([$product]) ? $product : null)
            : Cache::once("product.sku.{$product}", fn () => static::table('catalog_product_entity')->where('sku', $product)->value('entity_id'));

        return $id === null ? throw new ModuleException("There is no product {$product}") : (int) $id;
    }

    /** The next number of an order or an invoice, from the table that Magento takes it from */
    protected static function nextNumber(string $type, int $storeId): string
    {
        $sequence = static::table('sales_sequence_meta as m')->join('sales_sequence_profile as p', 'p.meta_id', '=', 'm.meta_id')
            ->where('m.entity_type', $type)->where('m.store_id', $storeId)->where('p.is_active', 1)->first()
            ?? throw new ModuleException("The store has no numbers for {$type}s");
        $value = (int) static::table($sequence->sequence_table)->insertGetId([], 'sequence_value');

        return $sequence->prefix.sprintf("%'.09d", ($value - $sequence->start_value) * $sequence->step + $sequence->start_value).$sequence->suffix;
    }

    /** An event for the application, when there is one */
    protected static function tell(object $event): void
    {
        $application = \Illuminate\Container\Container::getInstance();
        if ($application->bound('events')) {
            $application->make('events')->dispatch($event);
        }
    }

    /** A sum of money. PHP 8.4 makes 54.49 of a half of a cent that is a bit less than 54.495 inside of the computer; this is 54.50, as in Magento */
    protected static function cents(float $amount): float
    {
        return round((float) (string) $amount, 2);
    }
}
