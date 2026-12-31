<?php

namespace Laragento\GraphQl\Data;

use Illuminate\Database\Eloquent\Model;
use Laragento\Models\CatalogProductEntity;

class ProductSet extends NodeSet
{
    /** Fields that are not an attribute, or are made of others */
    private const MADE_OF = [
        'image' => ['image', 'image_label', 'name'], 'small_image' => ['small_image', 'small_image_label', 'name'],
        'thumbnail' => ['thumbnail', 'thumbnail_label', 'name'],
        'media_gallery' => ['image', 'small_image', 'thumbnail', 'swatch_image', 'name'], 'media_gallery_entries' => ['image', 'small_image', 'thumbnail', 'swatch_image'],
        'new_from_date' => ['news_from_date'], 'new_to_date' => ['news_to_date'],
        'special_price' => ['special_price', 'special_from_date', 'special_to_date'],
    ];

    protected function model(): Model
    {
        return new CatalogProductEntity;
    }

    protected function node(int $id): Product
    {
        return new Product($id, $this);
    }

    protected function codesOf(string $field): array
    {
        $attributes = Attributes::make()->all('catalog_product');

        // everything else has a query of its own
        return array_values(array_filter([...self::MADE_OF[$field] ?? [$field], 'type_id', 'sku'], fn ($code) => isset($attributes[$code]) || $code === 'type_id'));
    }
}
