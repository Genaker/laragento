<?php

namespace App\Http\Middleware;

use App\Events\PageAsked;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lets modules stand in the way of a page, see PageAsked */
class AskPage
{
    public function handle(Request $request, Closure $next): Response
    {
        event($asked = new PageAsked($request));

        return $asked->answer ?? $next($request);
    }
}
