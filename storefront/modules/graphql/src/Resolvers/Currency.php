<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Currencies;

class Currency implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $allowed = Currencies::make()->allowed($context->store());
        $base = Currencies::make()->base($context->store());
        $shown = $context->view['currency'];
        $sign = fn (string $code) => class_exists(\NumberFormatter::class)
            ? (new \NumberFormatter("{$context->view['locale']}@currency={$code}", \NumberFormatter::CURRENCY))->getSymbol(\NumberFormatter::CURRENCY_SYMBOL) : $code;

        return [
            'base_currency_code' => $base, 'base_currency_symbol' => $sign($base),
            'default_display_currency_code' => $shown, 'default_display_currency_symbol' => $sign($shown),
            // the mistake in the name is a field of Magento too
            'default_display_currecy_code' => $shown, 'default_display_currecy_symbol' => $sign($shown),
            'available_currency_codes' => array_keys($allowed),
            'exchange_rates' => array_map(fn ($code, $rate) => ['currency_to' => $code, 'rate' => $rate], array_keys($allowed), $allowed),
        ];
    }
}
