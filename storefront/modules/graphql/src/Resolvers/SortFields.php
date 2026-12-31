<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Attributes;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Products;
use Laragento\Modules\Settings;

class SortFields implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $names = ['position' => 'Position'];
        $sorted = array_filter(Attributes::make()->all('catalog_product'), fn ($one) => $one['is_sorted']);
        $labels = Products::make()->attributeLabels(array_column($sorted, 'id'), $context->store());
        foreach ($sorted as $code => $one) {
            $names[$code] = $labels[$one['id']] ?? $one['label'];
        }

        return [
            'default' => Settings::make()->get('catalog/frontend/default_sort_by', 'position', $context->store()),
            'options' => array_map(fn ($code, $name) => ['value' => $code, 'label' => $name], array_keys($names), $names),
        ];
    }
}
