<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;

class Cart implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $cart = Carts::make()->find($args['cart_id']) ?? throw new GraphQlException("Could not find a cart with ID \"{$args['cart_id']}\"", GraphQlException::NOT_FOUND);
        if (! $cart->is_active) {
            throw new GraphQlException("The cart isn't active.", GraphQlException::NOT_FOUND);
        }
        if ((int) $cart->customer_id !== (int) ($context->customer->entity_id ?? 0)) {
            throw new GraphQlException("The current user cannot perform operations on cart \"{$args['cart_id']}\"", GraphQlException::NOT_ALLOWED);
        }

        return $this->of($cart, $args['cart_id']);
    }

    public function of(Quote $cart, string $id): array
    {
        $coupon = $cart->coupon_code ? ['code' => $cart->coupon_code] : null;

        return [
            'id' => $id, 'email' => $cart->customer_email, 'is_virtual' => (bool) $cart->is_virtual, 'total_quantity' => (float) $cart->items_qty,
            'applied_coupon' => $coupon, 'applied_coupons' => $coupon ? [$coupon] : null,
            // for the resolvers under this one
            'quote' => $cart,
        ];
    }
}
