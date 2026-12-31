<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;

/** Magento gives every part of a bundle the prices of the whole bundle */
class BundlePriceRange implements Resolver
{
    public function __construct(private readonly PriceRange $prices) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return $this->prices->resolve($value['of'], $args, $context, $info);
    }
}
