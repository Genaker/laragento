<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Data\Product;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Products;
use Laragento\Modules\Stock;

class OptionsSelection implements Resolver
{
    public function __construct(private readonly ConfigurableOptions $options, private readonly MediaGallery $gallery) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $chosen = [];
        foreach ($args['configurableOptionValueUids'] ?? [] as $uid) {
            $parts = explode('/', Uid::read($uid));
            count($parts) === 3 && $chosen[(int) $parts[1]] = (int) $parts[2];
        }
        $variants = $value->variants();
        $forSale = array_flip(Stock::make()->sellable(array_column($variants, 'id'), $context->store()));
        $variants = array_filter($variants, fn ($one) => isset($forSale[$one['id']]));
        $choices = array_map(fn ($one) => array_column($one['choice'], 'value', 'attribute'), $variants);
        // the variants that have everything that is chosen
        $left = array_filter($choices, fn ($choice) => ! array_diff_assoc($chosen, $choice));
        $supers = $value->part('super', fn (array $ids) => Finder::make()->superAttributes($ids)) ?? [];
        $asked = $info->getFieldSelection(1);
        $isOne = count($left) === 1 && count($chosen) === count($supers);

        return [
            'options_available_for_selection' => array_map(fn ($super) => [
                'attribute_code' => $super['code'],
                'option_value_uids' => array_values(array_unique(array_map(fn ($choice) => Uid::of('configurable', $super['attribute'], $choice[$super['attribute']]), $left))),
            ], $left ? $supers : []),
            'configurable_options' => $this->notChosen($value, array_filter($supers, fn ($super) => ! isset($chosen[$super['attribute']])), $left, $context->store()),
            'media_gallery' => isset($asked['media_gallery']) ? $this->pictures($context, $info, array_map(fn ($key) => $variants[$key]['id'], array_keys($left))) : [],
            'variant' => $isOne ? $context->products([...$info->path, 'variant'], is_array($asked['variant'] ?? null) ? array_keys($asked['variant']) : [])
                ->one($variants[array_key_first($left)]['id']) : null,
        ];
    }

    private function notChosen(Product $product, array $supers, array $left, int $store): array
    {
        $labels = Products::make()->attributeLabels(array_column($supers, 'attribute'), $store);

        return array_map(fn ($super) => [
            'uid' => Uid::of($super['id']), 'attribute_code' => $super['code'], 'label' => $labels[$super['attribute']] ?? $super['code'],
            'values' => array_map(fn ($one) => [
                'uid' => $one['uid'], 'label' => $one['label'], 'is_use_default' => false, 'swatch' => $one['swatch_data'],
                'is_available' => in_array($one['value_index'], array_column($left, $super['attribute']), true),
            ], $this->options->values($product, $super, $store)),
        ], array_values($supers));
    }

    /** The pictures of all variants that are left, each picture once */
    private function pictures(Context $context, ResolveInfo $info, array $ids): array
    {
        $pictures = [];
        foreach ($context->products([...$info->path, 'media_gallery'], ['media_gallery'])->add($ids) as $variant) {
            foreach ($variant->media() as $one) {
                $pictures["{$one['file']} {$one['position']}"] ??= $this->gallery->one($one, $variant, null);
            }
        }

        return array_values($pictures);
    }
}
