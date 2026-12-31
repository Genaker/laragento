<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Catalog;

class Categories implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $all = $value->part('categories', function (array $ids) use ($context) {
            $of = Finder::make()->categoriesOf($ids, $context->store());
            $shown = Finder::make()->categories(['ids' => array_values(array_unique(array_merge([], ...array_values($of))))], $context->store());
            $shown = array_flip(Catalog::make()->shownCategories(array_keys($shown), $context->store()));

            return array_map(fn ($list) => array_values(array_filter($list, fn ($id) => isset($shown[$id]))), $of);
        }) ?? [];

        $set = $context->categories($info->path, array_keys($info->getFieldSelection()));
        // the categories of all the products of the list are read at once
        $set->add(array_merge([], ...$value->set->loaded('categories')));

        return $set->add($all);
    }
}
