<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Ratings;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Reviews;
use Laragento\Modules\Settings;

class ReviewRatings implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        if (! Settings::make()->isOn('catalog/review/active', $context->store())) {
            return ['items' => []];
        }
        $stars = Ratings::make()->stars();

        return ['items' => array_map(fn ($rating) => [
            'id' => Uid::of($rating['id']), 'name' => $rating['code'],
            'values' => array_map(fn ($option, $value) => ['value_id' => Uid::of($option), 'value' => (string) $value], array_keys($stars[$rating['id']] ?? []), $stars[$rating['id']] ?? []),
        ], Reviews::make()->ratings($context->store()))];
    }
}
