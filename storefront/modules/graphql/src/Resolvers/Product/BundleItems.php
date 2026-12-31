<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\ProductParts;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;

class BundleItems implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $items = $value->part('bundle', fn (array $ids) => ProductParts::make()->bundled($ids, $context->store())) ?? [];
        $asked = $info->getFieldSelection(2)['options']['product'] ?? [];
        $set = $context->products([...$info->path, 'options', 'product'], ['name', ...(is_array($asked) ? array_keys($asked) : [])]);
        foreach ($value->set->loaded('bundle') as $others) {
            $set->add(array_column(array_merge(...array_column($others, 'options')), 'product'));
        }

        return array_map(fn ($item) => [
            'of' => $value, 'uid' => Uid::of('bundle', $item['option_id']), 'sku' => $value->value('sku'),
            'options' => array_map(fn ($one) => [
                'uid' => Uid::of('bundle', $item['option_id'], $one['id'], $one['quantity']), 'qty' => $one['quantity'],
                'label' => $set->one($one['product'])->value('name'), 'product' => $set->one($one['product']),
            ] + $one, $item['options']),
        ] + $item, $items);
    }
}
