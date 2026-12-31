<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\ProductParts;
use Laragento\GraphQl\Resolver;

class PriceTiers implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $tiers = $value->part('tiers', fn (array $ids) => ProductParts::make()->tiers($ids, $context->group(), $context->store())) ?? [];
        $regular = (float) $value->prices()['min_regular'];
        $lowest = [];
        foreach ($tiers as $tier) {
            $price = $tier['percent'] === null ? $tier['price'] : $regular * (1 - $tier['percent'] / 100);
            if (! isset($lowest[(string) $tier['qty']]) || $price < $lowest[(string) $tier['qty']]['price']) {
                $lowest[(string) $tier['qty']] = ['price' => $price] + $tier;
            }
        }

        return array_map(fn ($tier) => [
            'quantity' => $tier['qty'], 'final_price' => $context->money($tier['price']),
            'discount' => $tier['percent'] === null ? Discount::between($context->convert($regular), $context->convert($tier['price']))
                : ['amount_off' => round($context->convert($regular) * $tier['percent'] / 100, 2), 'percent_off' => $tier['percent']],
        ], array_values($lowest));
    }
}
