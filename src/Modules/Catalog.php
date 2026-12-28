<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;

/** Products inside other products, and what a customer can choose */
class Catalog extends Module
{
    /**
     * Enabled products of configurable or grouped ones
     *
     * @param int[] $ids
     * @return array<int, int[]> ID => IDs of its products
     */
    public static function children(array $ids, string $type = 'configurable', int|string|null $store = null): array
    {
        $storeId = static::storeId($store);
        // only products of this type have something inside
        $ids = array_keys(array_filter(static::types($ids), fn ($one) => $one === $type));
        $children = Cache::each("children.{$type}.{$storeId}", $ids, fn ($missing) => static::enabled($missing, $type, $storeId));
        // a change of a color or a size changes the page of the main product
        Cache::tag(...array_map(fn ($id) => "cat_p_{$id}", array_merge([], ...array_values($children))));

        return $children;
    }

    private static function enabled(array $ids, string $type, int $storeId): array
    {
        [$link, $parent, $child] = $type === 'configurable'
            ? ['catalog_product_super_link', 'l.parent_id', 'l.product_id'] : ['catalog_product_link', 'l.product_id', 'l.linked_product_id'];
        $children = $types = [];
        foreach (array_chunk($ids, 1000) as $part) {
            $rows = CatalogProductEntity::forStore($storeId)->join("{$link} as l", $child, '=', 'catalog_product_entity.entity_id')
                ->whereIntegerInRaw($parent, $part)
                ->when($type !== 'configurable', fn ($query) => $query->where('l.link_type_id', 3))
                ->whereAttribute('status', 1)
                ->whereIn('catalog_product_entity.entity_id', static::table('catalog_product_website')->select('product_id')
                    ->where('website_id', static::websiteId($storeId)))
                ->orderBy('l.link_id')->toBase()->get(["{$parent} as parent", 'catalog_product_entity.entity_id as child', 'catalog_product_entity.type_id']);
            foreach ($rows as $row) {
                $children[(int) $row->parent][] = (int) $row->child;
                $types[(int) $row->child] = $row->type_id;
            }
        }
        Cache::know('types', $types);

        return $children;
    }

    /**
     * What to choose in a configurable product: ['color' => ['Black', 'Red'], 'size' => ['S', 'M']]
     */
    public static function options(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $options = [];
        foreach (static::variants($product, $store) as $variant) {
            foreach ($variant['choice'] as $code => $option) {
                $options[$code][$option['value']] = $option['label'];
            }
        }

        return array_map('array_values', $options);
    }

    /**
     * ID of the simple product for a choice: Catalog::variant('MH01', ['color' => 'Black', 'size' => 'M'])
     *
     * @param array $choice code of the attribute => text or ID of the option
     */
    public static function variant(int|string|CatalogProductEntity $product, array $choice, int|string|null $store = null): int
    {
        return static::findVariant(static::productId($product), $choice, static::storeId($store))['id'];
    }

    /** @return array{id: int, choice: array} the choice is code => ['attribute' => ID, 'value' => ID, 'label' => text] */
    public static function findVariant(int $productId, array $choice, int $storeId): array
    {
        $variants = static::variants($productId, $storeId);
        $codes = array_keys($variants[0]['choice'] ?? []);
        if (! $codes || array_diff($codes, array_keys($choice)) || array_diff(array_keys($choice), $codes)) {
            throw new ModuleException('Choose the options of the product: '.implode(', ', $codes));
        }
        foreach ($variants as $variant) {
            foreach ($variant['choice'] as $code => $option) {
                if ((string) $option['value'] !== (string) $choice[$code]
                    && strcasecmp($option['label'], (string) $choice[$code]) !== 0
                ) {
                    continue 2;
                }
            }

            return $variant;
        }
        throw new ModuleException('There is no such product: '.implode(', ', $choice));
    }

    /**
     * All that can be chosen in a configurable product
     *
     * @return array of ['id' => ID of the simple product, 'choice' => [code => ['attribute' => ID, 'value' => ID, 'label' => text]]]
     */
    public static function variants(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $productId = static::productId($product);
        $storeId = static::storeId($store);

        return Cache::once("variants.{$productId}.{$storeId}", fn () => static::variantsOf($productId, $storeId));
    }

    private static function variantsOf(int $productId, int $storeId): array
    {
        $attributes = static::table('catalog_product_super_attribute as s')
            ->join('eav_attribute as a', 'a.attribute_id', '=', 's.attribute_id')
            ->where('s.product_id', $productId)->orderBy('s.position')->orderBy('s.product_super_attribute_id')
            ->pluck('a.attribute_code', 'a.attribute_id')->all();
        if (! $attributes) {
            return [];
        }
        $codes = array_values($attributes);
        $children = CatalogProductEntity::forStore($storeId)->select('entity_id')
            ->selectAttributes($codes)->selectLabels($codes)
            ->whereIntegerInRaw('entity_id', static::children([$productId], 'configurable', $storeId)[$productId] ?? [])
            ->orderBy('entity_id')->get();
        $variants = [];
        foreach ($children as $child) {
            $choice = [];
            foreach ($attributes as $id => $code) {
                $choice[$code] = ['attribute' => (int) $id, 'value' => (int) $child->$code, 'label' => (string) $child->{$code.'_label'}];
            }
            $variants[] = ['id' => (int) $child->entity_id, 'choice' => $choice];
        }

        return $variants;
    }
}
