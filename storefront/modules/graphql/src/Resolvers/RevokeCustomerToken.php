<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Tokens;

/** Log out on all devices */
class RevokeCustomerToken implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        Tokens::make()->revoke($context->customer());

        return ['result' => true];
    }
}
