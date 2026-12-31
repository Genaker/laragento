<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;

class Image implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return [
            '__typename' => 'ProductImage', 'url' => $value->picture($value->value($info->fieldName)),
            'label' => $value->value("{$info->fieldName}_label") ?: $value->value('name'),
        ];
    }
}
