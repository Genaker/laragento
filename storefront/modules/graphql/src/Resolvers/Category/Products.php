<?php

namespace Laragento\GraphQl\Resolvers\Category;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Resolvers\Products as ProductList;

class Products implements Resolver
{
    public function __construct(private readonly ProductList $products) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return $this->products->find(['filter' => ['category_id' => ['eq' => (string) $value->id]]] + $args, $context, $info);
    }
}
