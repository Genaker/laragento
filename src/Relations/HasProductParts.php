<?php

namespace Laragento\Relations;

use Illuminate\Support\Collection;
use Laragento\Media\Gallery;
use Laragento\Models\CatalogProductEntityMediaGallery;
use Laragento\Models\CatalogProductSuperLink;
use Laragento\Modules\Products;
use Laragento\Modules\Stock;

/** The parts of a product with the logic of Magento: CatalogProductEntity::with(['gallery', 'variants', 'prices', 'stock']) */
trait HasProductParts
{
    /** Photos and videos, see Laragento\Media\Gallery */
    public function gallery(): Part
    {
        return new Part(
            $this,
            fn (array $ids, int $group, ?int $storeId) => Gallery::ofProducts($ids, $storeId),
            new CatalogProductEntityMediaGallery(),
            // the ones that are hidden only in a store are counted too
            fn ($query, string $id) => $query->where($query->qualifyColumn('disabled'), 0)
                ->join('catalog_product_entity_media_gallery_value_to_entity as part', 'part.value_id', '=', $query->qualifyColumn('value_id'))
                ->whereColumn('part.entity_id', $id)
        );
    }

    /** What can be bought in a configurable product: id, sku, options, price, old_price, in_stock, image */
    public function variants(): Part
    {
        return new Part(
            $this,
            fn (...$for) => array_map(fn ($one) => new Collection($one['variants']), static::readPart('configurations', ...$for)),
            new CatalogProductSuperLink(),
            fn ($query, string $id) => $query->whereColumn($query->qualifyColumn('parent_id'), $id)
        );
    }

    /** The variants together with what to choose: ['attributes' => [...], 'variants' => [...]] */
    public function configurations(): Part
    {
        return $this->part('configurations');
    }

    /** What it costs now: price, old_price, is_from */
    public function prices(): Part
    {
        return new Part($this, fn (...$for) => array_map(fn ($one) => new Collection($one), Products::make()->prices(...$for)));
    }

    /** in_stock, and qty: how many can be sold, null when nobody counts them or they are counted in the variants */
    public function stock(): Part
    {
        return new Part($this, fn (array $ids, int $group = 0, int|string|null $store = null) => array_map(fn ($one) => new Collection($one), Stock::make()->many($ids, $store)));
    }

    /** Short data of the related products that a visitor can see, as in Products::cards() */
    public function related(): Part
    {
        return $this->part('related');
    }

    public function upsell(): Part
    {
        return $this->part('upsell');
    }

    public function crosssell(): Part
    {
        return $this->part('crosssell');
    }

    private function part(string $name): Part
    {
        return new Part($this, fn (...$for) => array_map(fn ($one) => new Collection($one), static::readPart($name, ...$for)));
    }

    private static function readPart(string $name, array $ids, int $group, ?int $storeId): array
    {
        return Products::make()->parts($ids, [$name], $group, $storeId)[$name];
    }
}
