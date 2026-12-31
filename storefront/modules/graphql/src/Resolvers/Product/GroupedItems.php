<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\ProductParts;
use Laragento\GraphQl\Resolver;

class GroupedItems implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $items = $value->part('grouped', fn (array $ids) => ProductParts::make()->grouped($ids)) ?? [];
        $asked = $info->getFieldSelection(1)['product'] ?? [];
        $set = $context->products([...$info->path, 'product'], is_array($asked) ? array_keys($asked) : []);
        foreach ($value->set->loaded('grouped') as $others) {
            $set->add(array_column($others, 'id'));
        }

        return array_map(fn ($one) => ['position' => $one['position'], 'qty' => $one['qty'] ?: 1.0, 'product' => $set->one($one['id'])], $items);
    }
}
