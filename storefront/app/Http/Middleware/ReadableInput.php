<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A text that is not UTF-8 is refused here: PostgreSQL does not take it, and nobody types it */
class ReadableInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $input = $request->input();
        array_walk_recursive($input, fn ($text) => abort_if(is_string($text) && (! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")), 400));

        return $next($request);
    }
}
