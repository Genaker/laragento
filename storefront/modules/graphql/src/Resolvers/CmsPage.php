<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Urls;

class CmsPage implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $id = $args['id'] ?? $args['identifier'] ?? throw new GraphQlException('"Page id/identifier should be specified');

        return $this->page($id, $context) ?? throw new GraphQlException("The CMS page with the \"{$id}\" ID doesn't exist.", GraphQlException::NOT_FOUND);
    }

    public function page(int|string $id, Context $context): ?array
    {
        $page = Finder::make()->cms('page', $id, $context->store());

        return $page === null ? null : [
            '__typename' => 'CmsPage', 'identifier' => $page->identifier, 'url_key' => $page->identifier, 'title' => $page->title, 'content_heading' => $page->content_heading,
            'content' => $context->html($page->content), 'page_layout' => $page->page_layout, 'meta_title' => $page->meta_title,
            'meta_description' => $page->meta_description, 'meta_keywords' => $page->meta_keywords,
            'relative_url' => Urls::make()->page((int) $page->page_id, $context->store()) ?? $page->identifier, 'redirect_code' => 0, 'type' => 'CMS_PAGE',
        ];
    }
}
