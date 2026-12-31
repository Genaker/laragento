<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Page;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Reviews as ReviewsModule;
use Laragento\Modules\Settings;

class Reviews implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        if (! Settings::make()->isOn('catalog/review/active', $context->store())) {
            return ['items' => [], 'page_info' => ['page_size' => $args['pageSize'], 'current_page' => 1, 'total_pages' => 0]];
        }
        $page = Page::of($args);
        // of all the products of the list
        $found = $value->part("reviews {$page->number} {$page->size}", fn (array $ids) => ReviewsModule::make()->lists($ids, $page->number, min(100, $page->size), $context->store()));

        return [
            'items' => array_map(fn ($one) => [
                'summary' => $one['title'], 'text' => $one['text'], 'nickname' => $one['nickname'], 'created_at' => $one['created_at'], 'product' => $value,
                // five stars are 100
                'average_rating' => $one['ratings'] ? round(array_sum(array_column($one['ratings'], 'stars')) * 20 / count($one['ratings']), 2) : 0,
                'ratings_breakdown' => array_map(fn ($rating) => ['name' => $rating['label'], 'value' => (string) $rating['stars']], $one['ratings']),
            ], $found['items']),
            'page_info' => $page->info($found['total'] ? $found['pages'] : 0),
        ];
    }
}
