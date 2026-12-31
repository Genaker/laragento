<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;

class Country implements Resolver
{
    public function __construct(private readonly Countries $countries) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        if (empty($args['id'])) {
            throw new GraphQlException('Country "id" value should be specified');
        }

        return $this->countries->all($context)[$args['id']]
            ?? throw new GraphQlException("The country isn't available.", GraphQlException::NOT_FOUND);
    }
}
