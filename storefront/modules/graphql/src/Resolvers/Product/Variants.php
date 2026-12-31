<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;

class Variants implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $variants = $value->variants();
        $asked = $info->getFieldSelection(1)['product'] ?? [];
        $set = $context->products([...$info->path, 'product'], is_array($asked) ? array_keys($asked) : []);
        foreach ($value->set->loaded('variants') as $others) {
            $set->add(array_column($others, 'id'));
        }

        return array_map(fn ($one) => [
            'product' => $set->one($one['id']),
            'attributes' => array_map(fn ($code, $option) => [
                'code' => $code, 'label' => $option['label'], 'value_index' => $option['value'], 'uid' => Uid::of('configurable', $option['attribute'], $option['value']),
            ], array_keys($one['choice']), $one['choice']),
        ], $variants);
    }
}
