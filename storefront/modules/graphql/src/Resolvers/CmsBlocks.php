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

        return ['items' => array_map(fn ($id) => $this->block(is_numeric($id) ? (int) $id : (string) $id, $context)
            // one that is not there does not take the others away
            ?? new GraphQlException("The CMS block with the \"{$id}\" ID doesn't exist.", GraphQlException::NOT_FOUND), $identifiers)];
    }

    public function block(int|string $id, Context $context): ?array
    {
        $block = Finder::make()->cms('block', $id, $context->store());

        return $block === null ? null : ['identifier' => $block->identifier, 'title' => $block->title, 'content' => $context->html($block->content)];
    }
}
