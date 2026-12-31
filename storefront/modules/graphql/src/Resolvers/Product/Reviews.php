<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Finder;
use Laragento\GraphQl\GraphQlException;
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
        foreach (['currentPage', 'pageSize'] as $name) {
            if ($args[$name] < 1) {
                throw new GraphQlException("{$name} value must be greater than 0.");
            }
        }
        $found = ReviewsModule::make()->list($value->id, $args['currentPage'], min(100, $args['pageSize']), $context->store());
        $times = $found['items'] ? Finder::make()->reviewTimes(array_column($found['items'], 'id')) : [];

        return [
            'items' => array_map(fn ($one) => [
                'summary' => $one['title'], 'text' => $one['text'], 'nickname' => $one['nickname'], 'created_at' => $times[$one['id']], 'product' => $value,
                // five stars are 100
                'average_rating' => $one['ratings'] ? round(array_sum(array_column($one['ratings'], 'stars')) * 20 / count($one['ratings']), 2) : 0,
                'ratings_breakdown' => array_map(fn ($rating) => ['name' => $rating['label'], 'value' => (string) $rating['stars']], $one['ratings']),
            ], $found['items']),
            'page_info' => ['page_size' => $args['pageSize'], 'current_page' => $args['currentPage'], 'total_pages' => $found['total'] ? $found['pages'] : 0],
        ];
    }
}
