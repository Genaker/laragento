<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CatalogCategoryProduct;

/**
 * What a visitor of the shop may see, by the same rules as Magento.
 */
class Catalog
{
    private const STATUS_ENABLED = 1;

    /** Visibility "Catalog" and "Catalog, Search" */
    private const VISIBLE_IN_CATALOG = [2, 4];

    /** Visibility "Not Visible Individually": the sizes and colors of a configurable product */
    private const NOT_VISIBLE = 1;

    /** Customers who are not logged in */
    private const GUEST_GROUP = 0;

    /** Products of a category that are switched on and not hidden */
    public static function productsOfCategory(int $categoryId): Builder
    {
        return CatalogCategoryProduct::where('category_id', $categoryId)
            ->whereExists(fn ($query) => self::productAttribute($query, 'status', [self::STATUS_ENABLED]))
            ->whereExists(fn ($query) => self::productAttribute($query, 'visibility', self::VISIBLE_IN_CATALOG));
    }

    /** The category with the most products among those that are switched on */
    public static function largestCategoryId(): ?int
    {
        $id = CatalogCategoryProduct::query()
            ->whereExists(fn ($query) => self::attribute(
                $query, 'catalog_category_entity_int', EavFlattener::CATEGORY_ENTITY_TYPE_ID, 'category_id', 'is_active', [1]
            ))
            ->groupBy('category_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('category_id');

        return $id === null ? null : (int) $id;
    }

    /** Can the product have a page of its own? */
    public static function isProductVisible(array $attributes): bool
    {
        return (int) ($attributes['status'] ?? 0) === self::STATUS_ENABLED
            && (int) ($attributes['visibility'] ?? self::NOT_VISIBLE) !== self::NOT_VISIBLE;
    }

    /**
     * The price a guest pays, from Magento's price index: with special prices and rules, and for a
     * configurable product, which has no price of its own, the lowest one of its parts.
     *
     * @param  int[]  $productIds
     * @return array<int,float> entity_id -> price; a product that is not in the index is absent
     */
    public static function prices(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        return DB::table('catalog_product_index_price')
            ->whereIn('entity_id', $productIds)
            ->where('customer_group_id', self::GUEST_GROUP)
            ->groupBy('entity_id')
            ->selectRaw('entity_id, MIN(min_price) AS price')
            ->pluck('price', 'entity_id')
            ->filter(fn ($price) => $price !== null)
            ->map(fn ($price) => (float) $price)
            ->all();
    }

    /**
     * Magento's descriptions are HTML written in the admin panel. Its directives, {{media url="..."}} and
     * others, only work inside Magento, so they are left out.
     */
    public static function html(?string $text): string
    {
        return (string) preg_replace('/\{\{.*?\}\}/s', '', (string) $text);
    }

    private static function productAttribute($query, string $code, array $values): void
    {
        self::attribute(
            $query, 'catalog_product_entity_int', EavFlattener::PRODUCT_ENTITY_TYPE_ID, 'product_id', $code, $values
        );
    }

    /** Condition for catalog_category_product: the product or the category has one of the values */
    private static function attribute($query, string $table, int $entityType, string $idColumn, string $code, array $values): void
    {
        $query->selectRaw('1')
            ->from($table.' as value')
            ->join('eav_attribute as attribute', 'attribute.attribute_id', '=', 'value.attribute_id')
            ->whereColumn('value.entity_id', 'catalog_category_product.'.$idColumn)
            ->where('attribute.entity_type_id', $entityType)
            ->where('attribute.attribute_code', $code)
            ->where('value.store_id', 0)
            ->whereIn('value.value', $values);
    }
}
