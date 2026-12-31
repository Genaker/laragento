<?php

namespace Laragento\GraphQl\Resolvers\Category;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;

class Children implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $children = $value->children();
        $set = $context->categories($info->path, array_keys($info->getFieldSelection()));
        $set->add(array_merge([], ...$value->set->loaded('children')));

        return $set->add($children);
    }
}
