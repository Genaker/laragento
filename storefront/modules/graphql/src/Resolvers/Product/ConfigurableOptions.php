<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Data\Product;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Products;

class ConfigurableOptions implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $supers = $value->part('super', fn (array $ids) => Finder::make()->superAttributes($ids)) ?? [];
        $labels = Products::make()->attributeLabels(array_column($supers, 'attribute'), $context->store());

        return array_map(fn ($one) => [
            'id' => $one['id'], 'uid' => Uid::of('configurable', $value->id, $one['attribute']), 'attribute_id' => (string) $one['attribute'],
            'attribute_id_v2' => $one['attribute'], 'attribute_uid' => Uid::of($one['attribute']), 'attribute_code' => $one['code'],
            'label' => $labels[$one['attribute']] ?? $one['code'], 'product_id' => $value->id, 'position' => $one['position'], 'use_default' => $one['use_default'],
            'values' => $this->values($value, $one, $context->store()),
        ], $supers);
    }

    /** @param array $super one of Finder::superAttributes() @return array what the variants have, in the order of the admin panel */
    public function values(Product $product, array $super, int $store): array
    {
        $chosen = [];
        foreach ($product->variants() as $variant) {
            $option = $variant['choice'][$super['code']] ?? null;
            if ($option) {
                $chosen[$option['value']] = $option['label'];
            }
        }
        $ids = array_keys($chosen);
        $order = Products::make()->optionOrder($ids, $store);
        $common = Products::make()->optionLabels($ids, 0);
        $swatches = Products::make()->swatchesOf($ids, $store);
        usort($ids, fn ($a, $b) => [$order[$a] ?? 0, $a] <=> [$order[$b] ?? 0, $b]);

        return array_map(fn ($id) => [
            'value_index' => $id, 'uid' => Uid::of('configurable', $super['attribute'], $id), 'label' => $chosen[$id], 'store_label' => $chosen[$id],
            'default_label' => $common[$id] ?? $chosen[$id], 'use_default_value' => true, 'swatch_data' => $this->swatch($swatches[$id] ?? null),
        ], $ids);
    }

    private function swatch(?array $swatch): ?array
    {
        return $swatch === null ? null : match ($swatch['type']) {
            'color' => ['__typename' => 'ColorSwatchData', 'value' => $swatch['value']],
            // "value" is the file, "thumbnail" is its address
            'image' => ['__typename' => 'ImageSwatchData', 'thumbnail' => $swatch['value'], 'value' => explode('attribute/swatch', $swatch['value'], 2)[1] ?? $swatch['value']],
            default => ['__typename' => 'TextSwatchData', 'value' => $swatch['value']],
        };
    }
}
