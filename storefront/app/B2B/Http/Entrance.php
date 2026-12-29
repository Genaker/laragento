<?php

namespace App\B2B\Http;

use App\B2B\CustomerCatalog;
use App\B2B\CustomerPrices;
use App\B2B\LoginOnly;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The only place where B2B stands in the way of a page, before the cache of whole pages. With "login-only" a visitor gets the login page, and
 * after the login the page that was asked for. The page of a customer with own prices or an own catalog is not kept for others.
 */
class Entrance
{
    public function __construct(protected LoginOnly $door, protected CustomerPrices $prices, protected CustomerCatalog $catalog) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->door->isOn() && ! $this->door->isOpen()) {
            return $request->expectsJson() ? response()->json(['message' => __('Please sign in.')], 401) : redirect()->guest(route('login'));
        }
        if ($request->isMethod('GET') && ($this->prices->isPersonal() || $this->catalog->isPersonal())) {
            $request->attributes->set('personal', true);
        }

        return $next($request);
    }
}
