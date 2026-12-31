<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Products;

/** Related products, up-sells and cross-sells */
class Linked implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $type = substr($info->fieldName, 0, -strlen('_products'));
        $all = $value->part($info->fieldName, fn (array $ids) => Products::make()->linkedTo($ids, $type, $context->store()));
        $set = $context->products($info->path, array_keys($info->getFieldSelection()));
        // what all the products of the list are linked to is read at once
        $set->add(array_merge([], ...$value->set->loaded($info->fieldName)));

        return $set->add($all);
    }
}
