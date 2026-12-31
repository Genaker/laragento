<?php

namespace Laragento\GraphQl\Resolvers\Category;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Resolvers\CmsBlocks;

class CmsBlock implements Resolver
{
    public function __construct(private readonly CmsBlocks $blocks) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return $this->blocks->block($value->part('cms_block', function (array $ids) use ($value, $context) {
            $pages = array_filter(array_combine($ids, array_map(fn ($id) => (int) $value->set->value($id, 'landing_page'), $ids)));
            $blocks = $pages ? Finder::make()->blocks(array_values($pages), $context->store()) : [];

            return array_filter(array_map(fn ($page) => $blocks[$page] ?? null, $pages));
        }), $context);
    }
}
