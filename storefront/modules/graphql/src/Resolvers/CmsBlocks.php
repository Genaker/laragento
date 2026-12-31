<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;

class CmsBlocks implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $identifiers = $args['identifiers'] ?? [] ?: throw new GraphQlException('"identifiers" of CMS blocks should be specified');

        $names = array_map(fn ($id) => is_numeric($id) ? (int) $id : (string) $id, $identifiers);
        $blocks = Finder::make()->blocks($names, $context->store());

        return ['items' => array_map(fn ($name) => $this->block($blocks[$name] ?? null, $context)
            // one that is not there does not take the others away
            ?? new GraphQlException("The CMS block with the \"{$name}\" ID doesn't exist.", GraphQlException::NOT_FOUND), $names)];
    }

    public function block(?object $block, Context $context): ?array
    {
        return $block === null ? null : ['identifier' => $block->identifier, 'title' => $block->title, 'content' => $context->html($block->content)];
    }
}
