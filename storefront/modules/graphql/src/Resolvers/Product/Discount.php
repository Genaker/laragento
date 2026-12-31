<?php

namespace Laragento\GraphQl\Resolvers\Product;

/** How much cheaper it is */
final class Discount
{
    /** @return array{amount_off: float, percent_off: float} */
    public static function between(float $regular, float $final): array
    {
        $off = $regular - $final;

        return $off > 0.0001 && $regular > 0.0001 ? ['amount_off' => round($off, 2), 'percent_off' => round($off / $regular * 100, 2)] : ['amount_off' => 0.0, 'percent_off' => 0.0];
    }
}
