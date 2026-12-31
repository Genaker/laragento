<?php

namespace Laragento\GraphQl\Resolvers\Cart;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\CartRows;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Checkout;

class Prices implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $cart = $value['quote'];
        $money = fn (float $sum) => ['value' => round($sum, 2), 'currency' => $cart->quote_currency_code];
        // Magento has no sums of an empty cart too. Only Magento counts what is in a bundle, so there its own last sums are right
        $sums = $cart->items_count ? CartRows::make()->bundleSums($cart) ?? Checkout::make()->totals($cart) : null;
        $own = $sums['currency'] ?? array_fill_keys(['subtotal', 'subtotal_with_tax', 'discount', 'shipping', 'shipping_with_tax', 'tax', 'total'], 0.0);
        // a cart has no address yet, so the delivery is not in the sum
        $tax = $own['tax'] - ($own['shipping_with_tax'] - $own['shipping']);

        return [
            'grand_total' => $money($own['total'] - $own['shipping_with_tax']), 'grand_total_excluding_tax' => $money($own['total'] - $own['shipping_with_tax'] - $tax),
            'subtotal_excluding_tax' => $money($own['subtotal']), 'subtotal_including_tax' => $money($own['subtotal_with_tax']),
            'subtotal_with_discount_excluding_tax' => $money($own['subtotal'] - $own['discount']),
            'applied_taxes' => $tax > 0.0001 ? [['label' => 'Tax', 'amount' => $money($tax)]] : [],
            'discounts' => $own['discount'] > 0.0001 ? [['label' => implode(', ', $sums['discount_labels']) ?: 'Discount', 'amount' => $money($own['discount'])]] : null,
        ];
    }
}
