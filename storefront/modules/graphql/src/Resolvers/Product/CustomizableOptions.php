<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\ProductParts;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Options;

class CustomizableOptions implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $options = $value->part('options', fn (array $ids) => Options::make()->many($ids, $context->store())) ?: null;
        if ($options === null) {
            return null;
        }
        $more = $value->part('option_details', fn (array $ids) => array_fill_keys($ids, ProductParts::make()->optionDetails($ids)));

        return array_map(fn ($one) => $this->one($one, $more, $value->value('sku'), $context), $options);
    }

    private const TYPES = [
        'field' => 'Field', 'area' => 'Area', 'file' => 'File', 'date' => 'Date', 'date_time' => 'Date', 'time' => 'Date',
        'drop_down' => 'DropDown', 'radio' => 'Radio', 'checkbox' => 'Checkbox', 'multiple' => 'Multiple',
    ];

    private function one(array $one, array $more, string $sku, Context $context): array
    {
        $uid = Uid::of('custom-option', $one['id']);
        $details = $more['options'][$one['id']];
        $price = fn (array $of) => ['price' => $of['percent'] ?? $of['price'], 'price_type' => $of['percent'] === null ? 'FIXED' : 'PERCENT', 'sku' => $of['sku']];

        return [
            '__typename' => 'Customizable'.(self::TYPES[$one['type']] ?? 'Field').'Option', 'option_id' => $one['id'], 'uid' => $uid, 'title' => $one['title'],
            'required' => $one['is_required'], 'sort_order' => $details->sort_order, 'product_sku' => $sku,
            'value' => $one['values'] ? array_map(fn ($of) => $price($of) + [
                'option_type_id' => $of['id'], 'uid' => Uid::of('custom-option', $one['id'], $of['id']), 'title' => $of['title'], 'sort_order' => $more['values'][$of['id']] ?? 0,
            ], array_values($one['values'])) : $price($one) + [
                'uid' => $uid, 'max_characters' => $one['max'] ?? 0, 'type' => strtoupper($one['type']), 'file_extension' => $details->file_extension,
                'image_size_x' => $details->image_size_x, 'image_size_y' => $details->image_size_y,
            ],
        ];
    }
}
