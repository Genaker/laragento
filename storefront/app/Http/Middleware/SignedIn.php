<?php

namespace App\Http\Middleware;

use App\Shop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only for customers; a visitor comes back here after the login */
class SignedIn
{
    public function __construct(protected Shop $shop) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->shop->customer() ? $next($request) : redirect()->guest(route('login'));
    }
}
