<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** The browser asks for STORE_TOOLS_USER and STORE_TOOLS_PASSWORD before it shows Pulse or Telescope */
class ToolsLogin
{
    private const TRIES = 10;

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'tools-login:'.$request->ip();
        abort_if(RateLimiter::tooManyAttempts($key, self::TRIES), 429);
        if (! self::isAllowed($request)) {
            // the first visit has no password yet, that is not a wrong one
            $request->getPassword() !== null && RateLimiter::hit($key);

            return response('The login is in STORE_TOOLS_USER and STORE_TOOLS_PASSWORD of .env', 401, ['WWW-Authenticate' => 'Basic realm="Laragento", charset="UTF-8"']);
        }

        return $next($request);
    }

    public static function isAllowed(Request $request): bool
    {
        $password = config('tools.password');

        return $password !== ''
            && hash_equals(config('tools.user'), (string) $request->getUser())
            && hash_equals($password, (string) $request->getPassword());
    }
}
