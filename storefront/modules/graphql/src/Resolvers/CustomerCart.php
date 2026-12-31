<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Carts;

class CustomerCart implements Resolver
{
    public function __construct(private readonly Cart $carts) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $customer = $context->customer ?? throw new GraphQlException('The request is allowed for logged in customer', GraphQlException::NOT_ALLOWED);
        $cart = Carts::make()->ofCustomer($customer, $context->store()) ?? Carts::make()->create($customer, $context->store());

        return $this->carts->of($cart, Carts::make()->maskedId($cart));
    }
}
