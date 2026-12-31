<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;

class Category implements Resolver
{
    public function __construct(private readonly Categories $categories) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $id = $args['id'] ?? Finder::make()->root($context->store());
        if (! $this->categories->find(['ids' => ['eq' => $id]], $context)) {
            throw new GraphQlException("Category doesn't exist", GraphQlException::NOT_FOUND);
        }

        return $context->categories($info->path, array_keys($info->getFieldSelection()))->one($id);
    }
}
