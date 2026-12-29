<?php

namespace App;

/** The colors and sizes of a configurable product, ready to be shown: with swatches, pictures and prices in the currency of the visitor */
class Choices
{
    public function __construct(protected Shop $shop) {}

    /**
     * @param  array  $product  with 'configurations' and 'swatches', see Laragento\Modules\Products
     * @return array{attributes: array, variants: array} every option with its swatch
     */
    public function of(array $product): array
    {
        ['configurations' => $choice, 'swatches' => $swatches] = $product;
        foreach ($choice['attributes'] as &$attribute) {
            foreach ($attribute['options'] as &$option) {
                $option['swatch'] = $swatches[$attribute['code']][$option['id']] ?? null;
            }
        }
        foreach ($choice['variants'] as &$variant) {
            $variant['image'] = app(Pictures::class)->url($variant['image']);
            $variant['amount'] = $variant['price'];
            foreach (['price', 'old_price'] as $field) {
                $variant[$field] = $variant[$field] === null ? null : $this->shop->money($variant[$field]);
            }
        }

        return $choice;
    }
}
