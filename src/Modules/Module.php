<?php

namespace Laragento\Modules;

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\Store;

/**
 * What the modules share. They use the connection of the models, so they work in Laravel, in Magento and in a plain script.
 *
 * Laravel gives a module to a constructor: __construct(protected Prices $prices). In all other places it is Prices::make()->final(...).
 * Both are from the container, so a class of your own can be there instead: $this->app->singleton(Prices::class, MyPrices::class);
 */
abstract class Module
{
    /** The module, or your class that is bound in its place */
    public static function make(): static
    {
        $container = Container::getInstance();
        $container->bound(static::class) || $container->singleton(static::class);

        return $container->make(static::class);
    }

    protected function db(): Connection
    {
        return (new Store)->getConnection();
    }

    protected function table(string $table, ?string $as = null): Builder
    {
        return $this->db()->table($table, $as);
    }

    /**
     * The row whose text is this one, also with other capitals. MySQL compares so itself; PostgreSQL compares exactly, so "Anna@example.com" would
     * not be the "anna@example.com" of the account. The exact text is asked first, as that uses the index.
     *
     * @param  \Closure(): (\Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder)  $query  a new query each time
     */
    protected function firstInAnyCase(\Closure $query, string $column, string $text): ?object
    {
        return $query()->where($column, $text)->first()
            ?? ($this->db()->getDriverName() === 'pgsql' ? $query()->whereRaw("lower({$column}) = ?", [mb_strtolower($text)])->first() : null);
    }

    /** ID of a store by its ID or code; without it the default store of the shop */
    protected function storeId(int|string|null $store): int
    {
        if (is_int($store)) {
            return $store;
        }
        $stores = $this->stores();
        $id = $store === null ? $stores['default'] : $stores['codes'][$store] ?? null;

        return $id ?? throw new ModuleException("There is no store \"{$store}\"");
    }

    protected function websiteId(int $storeId): int
    {
        return $this->stores()['websites'][$storeId] ?? 0;
    }

    /** @return array{default: ?int, codes: array<string, int>, first: array<string, int>, websites: array<int, int>} "first" is the default store of a website */
    protected function stores(): array
    {
        return Cache::make()->remember(Cache::CONFIG, 'websites', function () {
            $rows = $this->table('store as s')->join('store_website as w', 'w.website_id', '=', 's.website_id')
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
    protected function types(array $ids): array
    {
        return Cache::make()->each('types', $ids, fn ($missing) => $this->table('catalog_product_entity')
            ->whereIntegerInRaw('entity_id', $missing)->pluck('type_id', 'entity_id')->all());
    }

    /** ID of a product: a text is its SKU, a number is its ID */
    protected function productId(int|string|CatalogProductEntity $product): int
    {
        if ($product instanceof CatalogProductEntity) {
            return (int) $product->entity_id;
        }
        $id = is_int($product) ? ($this->types([$product]) ? $product : null)
            : Cache::make()->once("product.sku.{$product}", fn () => $this->table('catalog_product_entity')->where('sku', $product)->value('entity_id'));

        return $id === null ? throw new ModuleException("There is no product {$product}") : (int) $id;
    }

    /** The next number of an order or an invoice, from the table that Magento takes it from */
    protected function nextNumber(string $type, int $storeId): string
    {
        $sequence = $this->table('sales_sequence_meta as m')->join('sales_sequence_profile as p', 'p.meta_id', '=', 'm.meta_id')
            ->where('m.entity_type', $type)->where('m.store_id', $storeId)->where('p.is_active', 1)->first()
            ?? throw new ModuleException("The store has no numbers for {$type}s");
        $value = (int) $this->table($sequence->sequence_table)->insertGetId([], 'sequence_value');

        return $sequence->prefix.sprintf("%'.09d", ($value - $sequence->start_value) * $sequence->step + $sequence->start_value).$sequence->suffix;
    }

    /** An event for the application, when there is one */
    /** @param class-string $event */
    protected function isHeard(string $event): bool
    {
        $application = Container::getInstance();

        return $application->bound('events') && $application->make('events')->hasListeners($event);
    }

    protected function tell(object $event): void
    {
        $application = Container::getInstance();
        if ($application->bound('events')) {
            $application->make('events')->dispatch($event);
        }
    }

    /** A sum of money. PHP 8.4 makes 54.49 of a half of a cent that is a bit less than 54.495 inside of the computer; this is 54.50, as in Magento */
    protected function cents(float $amount): float
    {
        return round((float) (string) $amount, 2);
    }
}
