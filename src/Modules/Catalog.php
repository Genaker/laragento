<?php

namespace Laragento\Modules;

use Laragento\Eav\Values;
use Laragento\Events\CatalogFound;
use Laragento\Models\CatalogProductEntity;

/** Products inside other products, and what a customer can choose */
class Catalog extends Module
{
    /** Without those that a listener of CatalogFound hides. @param int[] $products @return int[] in the same order */
    public function shown(array $products, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        $products && $this->tell($found = new CatalogFound($products, [], $storeId, $this->websiteId($storeId)));

        return empty($found->hiddenProducts) ? $products : array_values(array_filter($products, fn ($id) => ! isset($found->hiddenProducts[$id])));
    }

    /** @param int[] $categories @return int[] in the same order */
    public function shownCategories(array $categories, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);
        $categories && $this->tell($found = new CatalogFound([], $categories, $storeId, $this->websiteId($storeId)));

        return empty($found->hiddenCategories) ? $categories : array_values(array_filter($categories, fn ($id) => ! isset($found->hiddenCategories[$id])));
    }

    /**
     * Enabled products of configurable or grouped ones
     *
     * @param int[] $ids
     * @return array<int, int[]> ID => IDs of its products
     */
    public function children(array $ids, string $type = 'configurable', int|string|null $store = null): array
    {
        $children = $this->allChildren($ids, $type, $store);
        $shown = array_flip($this->shown(array_values(array_unique(array_merge([], ...array_values($children)))), $store));

        return array_filter(array_map(fn ($inside) => array_values(array_filter($inside, fn ($id) => isset($shown[$id]))), $children));
    }

    protected function allChildren(array $ids, string $type, int|string|null $store): array
    {
        $storeId = $this->storeId($store);
        // only products of this type have something inside
        $ids = array_keys(array_filter($this->types($ids), fn ($one) => $one === $type));
        $children = Cache::make()->each("children.{$type}.{$storeId}", $ids, fn ($missing) => $this->enabled($missing, $type, $storeId));
        // a change of a color or a size changes the page of the main product
        Cache::make()->tag(...array_map(fn ($id) => "cat_p_{$id}", array_merge([], ...array_values($children))));

        return $children;
    }

    protected function enabled(array $ids, string $type, int $storeId): array
    {
        [$link, $parent, $child] = $type === 'configurable'
            ? ['catalog_product_super_link', 'l.parent_id', 'l.product_id'] : ['catalog_product_link', 'l.product_id', 'l.linked_product_id'];
        $children = $types = [];
        foreach (array_chunk($ids, 1000) as $part) {
            $rows = CatalogProductEntity::forStore($storeId)->join("{$link} as l", $child, '=', 'catalog_product_entity.entity_id')
                ->whereIntegerInRaw($parent, $part)
                ->when($type !== 'configurable', fn ($query) => $query->where('l.link_type_id', 3))
                ->whereAttribute('status', 1)
                ->whereIn('catalog_product_entity.entity_id', $this->table('catalog_product_website')->select('product_id')
                    ->where('website_id', $this->websiteId($storeId)))
                ->orderBy('l.link_id')->toBase()->get(["{$parent} as parent", 'catalog_product_entity.entity_id as child', 'catalog_product_entity.type_id']);
            foreach ($rows as $row) {
                $children[(int) $row->parent][] = (int) $row->child;
                $types[(int) $row->child] = $row->type_id;
            }
        }
        Cache::make()->know('types', $types);

        return $children;
    }

    /**
     * What to choose in a configurable product: ['color' => ['Black', 'Red'], 'size' => ['S', 'M']]
     */
    public function options(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $options = [];
        foreach ($this->variants($product, $store) as $variant) {
            foreach ($variant['choice'] as $code => $option) {
                $options[$code][$option['value']] = $option['label'];
            }
        }

        return array_map('array_values', $options);
    }

    /**
     * ID of the simple product for a choice: Catalog::make()->variant('MH01', ['color' => 'Black', 'size' => 'M'])
     *
     * @param array $choice code of the attribute => text or ID of the option
     */
    public function variant(int|string|CatalogProductEntity $product, array $choice, int|string|null $store = null): int
    {
        return $this->findVariant($this->productId($product), $choice, $this->storeId($store))['id'];
    }

    /** @return array{id: int, choice: array} the choice is code => ['attribute' => ID, 'value' => ID, 'label' => text] */
    public function findVariant(int $productId, array $choice, int $storeId): array
    {
        $variants = $this->variants($productId, $storeId);
        $codes = array_keys($variants[0]['choice'] ?? []);
        if (! $codes || array_diff($codes, array_keys($choice)) || array_diff(array_keys($choice), $codes) || $choice !== array_filter($choice, 'is_scalar')) {
            throw new ModuleException('Choose the options of the product: '.implode(', ', $codes));
        }
        // the ID of an option first, in all variants: a size with the label "32" must not be taken for the option 32
        $isSame = [fn (array $option, string $wanted) => (string) $option['value'] === $wanted, fn (array $option, string $wanted) => strcasecmp($option['label'], $wanted) === 0];
        foreach ($isSame as $isChosen) {
            foreach ($variants as $variant) {
                foreach ($variant['choice'] as $code => $option) {
                    if (! $isChosen($option, (string) $choice[$code])) {
                        continue 2;
                    }
                }

                return $variant;
            }
        }
        throw new ModuleException('There is no such product: '.implode(', ', $choice));
    }

    /**
     * All that can be chosen in a configurable product
     *
     * @return array of ['id' => ID of the simple product, 'choice' => [code => ['attribute' => ID, 'value' => ID, 'label' => text]]]
     */
    public function variants(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $productId = $this->productId($product);
        $storeId = $this->storeId($store);

        return $this->variantsOf([$productId], $storeId)[$productId] ?? [];
    }

    /** @param int[] $ids @return array ID => the same as variants(), for the configurable ones of these products */
    public function variantsOf(array $ids, int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        $variants = Cache::make()->each("variants.{$storeId}", $ids, fn ($missing) => $this->readVariants($missing, $storeId));
        $shown = array_flip($this->shown(array_column(array_merge([], ...array_values($variants)), 'id'), $storeId));

        return array_filter(array_map(fn ($inside) => array_values(array_filter($inside, fn ($one) => isset($shown[$one['id']]))), $variants));
    }

    protected function readVariants(array $ids, int $storeId): array
    {
        $attributes = [];
        foreach ($this->table('catalog_product_super_attribute as s')
            ->join('eav_attribute as a', 'a.attribute_id', '=', 's.attribute_id')
            ->whereIntegerInRaw('s.product_id', $ids)->orderBy('s.position')->orderBy('s.product_super_attribute_id')
            ->get(['s.product_id', 'a.attribute_code', 'a.attribute_id']) as $row) {
            $attributes[(int) $row->product_id][(int) $row->attribute_id] = $row->attribute_code;
        }
        if (! $attributes) {
            return [];
        }
        $codes = array_values(array_unique(array_merge(...array_values($attributes))));
        $children = $this->allChildren(array_keys($attributes), 'configurable', $storeId);
        // the SKU and the photo of the variants are needed next, so they come with the same query
        $rows = Values::read(new CatalogProductEntity(), array_merge([], ...array_values($children)), [...$codes, 'sku', 'image'], $storeId);
        Cache::make()->know("variant.{$storeId}", array_map(fn ($row) => (object) ['sku' => $row['sku'], 'image' => $row['image']], $rows));
        $options = array_merge([], ...array_map(fn ($row) => array_values(array_intersect_key($row, array_flip($codes))), array_values($rows)));
        $labels = Products::make()->optionLabels(array_values(array_unique(array_filter($options))), $storeId);
        $variants = [];
        foreach ($children as $parent => $inside) {
            sort($inside);
            foreach ($inside as $id) {
                $choice = [];
                foreach ($attributes[$parent] as $attribute => $code) {
                    $choice[$code] = ['attribute' => $attribute, 'value' => (int) $rows[$id][$code], 'label' => (string) ($labels[$rows[$id][$code]] ?? '')];
                }
                $variants[$parent][] = ['id' => $id, 'choice' => $choice];
            }
        }

        return $variants;
    }
}
