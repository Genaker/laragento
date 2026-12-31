<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Page;
use Laragento\GraphQl\Resolver;

class CategoryList implements Resolver
{
    public function __construct(private readonly Categories $categories) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $ids = $this->categories->find($args['filters'] ?? null, $context);

        return $context->categories($info->path, array_keys($info->getFieldSelection()))
            // Magento does not refuse a page 0 here: it is the first one
            ->add(Page::of(['currentPage' => max(1, $args['currentPage']), 'pageSize' => max(1, $args['pageSize'])])->slice($ids));
    }
}
