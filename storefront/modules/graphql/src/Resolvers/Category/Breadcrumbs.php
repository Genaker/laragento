<?php

namespace Laragento\GraphQl\Resolvers\Category;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;

class Breadcrumbs implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        // the first two are the root of all roots and the root of this store
        $above = array_map('intval', array_slice(explode('/', $value->value('path')), 2, -1));
        $shown = $above ? array_intersect_key(array_flip($above), Finder::make()->categories(['ids' => $above], $context->store())) : [];

        return array_map(fn ($one) => [
            'category_id' => $one->id, 'category_uid' => Uid::of($one->id), 'category_name' => $one->value('name'), 'category_level' => $one->value('level'),
            'category_url_key' => $one->value('url_key'), 'category_url_path' => $one->value('url_path'),
        ], $context->categories($info->path, ['name', 'level', 'url_key', 'url_path'])->add(array_keys($shown))) ?: null;
    }
}
