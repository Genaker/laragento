<?php

namespace Laragento\GraphQl\Resolvers\Category;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Resolvers\CmsBlocks;

class CmsBlock implements Resolver
{
    public function __construct(private readonly CmsBlocks $blocks) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $id = (int) $value->value('landing_page');

        return $id ? $this->blocks->block($id, $context) : null;
    }
}
