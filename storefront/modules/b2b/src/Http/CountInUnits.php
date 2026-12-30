<?php

namespace Laragento\B2B\Http;

use Closure;
use Illuminate\Http\Request;
use Laragento\B2B\Units;
use Symfony\Component\HttpFoundation\Response;

/** The form of a product with "2" and "Box of 12" puts 24 pieces into the cart or into a shopping list, which know nothing about units */
class CountInUnits
{
    public function __construct(protected Units $units) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('cart.add', 'lists.add') && is_numeric($request->input('unit')) && $request->input('unit') > 0 && is_numeric($request->input('qty', 1))) {
            $request->merge(['qty' => $this->units->pieces($request->integer('product'), $request->integer('unit'), (float) $request->input('qty', 1))]);
        }

        return $next($request);
    }
}
