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
        $all = $value->part('breadcrumbs', function (array $ids) use ($value, $context) {
            // the first two are the root of all roots and the root of this store
            $above = array_map(fn ($id) => array_map('intval', array_slice(explode('/', (string) $value->set->value($id, 'path')), 2, -1)), array_combine($ids, $ids));
            $wanted = array_values(array_unique(array_merge([], ...array_values($above))));
            $shown = $wanted ? Finder::make()->categories(['ids' => $wanted], $context->store()) : [];

            return array_map(fn ($list) => array_values(array_filter($list, fn ($id) => isset($shown[$id]))), $above);
        }) ?? [];
        $set = $context->categories($info->path, ['name', 'level', 'url_key', 'url_path']);
        $set->add(array_merge([], ...$value->set->loaded('breadcrumbs')));

        return array_map(fn ($one) => [
            'category_id' => $one->id, 'category_uid' => Uid::of($one->id), 'category_name' => $one->value('name'), 'category_level' => $one->value('level'),
            'category_url_key' => $one->value('url_key'), 'category_url_path' => $one->value('url_path'),
        ], $set->add($all)) ?: null;
    }
}
