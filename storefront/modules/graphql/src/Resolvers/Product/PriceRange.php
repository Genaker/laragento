<?php

namespace Laragento\GraphQl\Resolvers\Product;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;

class PriceRange implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $prices = $value->prices();

        return ['minimum_price' => $this->price($prices['min_regular'], $prices['min'], $context), 'maximum_price' => $this->price($prices['max_regular'], $prices['max'], $context)];
    }

    private function price(?float $regular, ?float $final, Context $context): array
    {
        $regular = $context->money($regular ?? $final);
        $final = $context->money($final);

        return ['regular_price' => $regular, 'final_price' => $final, 'discount' => Discount::between((float) $regular['value'], (float) $final['value']), 'fixed_product_taxes' => []];
    }
}
