<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;

class CategoryList implements Resolver
{
    public function __construct(private readonly Categories $categories) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $ids = $this->categories->find($args['filters'] ?? null, $context);

        return $context->categories($info->path, array_keys($info->getFieldSelection()))->add(array_slice($ids, ($args['currentPage'] - 1) * $args['pageSize'], $args['pageSize']));
    }
}
