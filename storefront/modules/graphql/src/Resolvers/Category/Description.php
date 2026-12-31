<?php

namespace Laragento\GraphQl\Resolvers\Category;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;

class Description implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $text = $value->value('description');

        return $text === null ? null : $context->html($text);
    }
}
