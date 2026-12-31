<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Categories;

class Route implements Resolver
{
    public function __construct(private readonly UrlResolver $urls, private readonly CmsPage $pages) {}

    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $found = $this->urls->find($args['url'], $context->store());
        if ($found === null) {
            return null;
        }
        $own = ['relative_url' => $found['path'], 'redirect_code' => $found['code'], 'type' => $found['type']];
        if ($found['type'] === 'CMS_PAGE') {
            $page = $this->pages->page($found['id'], $context);

            return $page === null ? null : $own + $page;
        }
        $fields = array_keys($info->getFieldSelection());
        if ($found['type'] === 'CATEGORY') {
            return Finder::make()->categories(['ids' => [$found['id']]], $context->store()) ? $context->categories($info->path, $fields)->one($found['id'])->with($own) : null;
        }
        $isShown = Categories::make()->list([$found['id']], [], 'position', 1, 1, $context->group(), $context->store(), ['total'], [2, 3, 4])['total'] > 0;

        return $isShown ? $context->products($info->path, $fields)->one($found['id'])->with($own) : null;
    }
}
