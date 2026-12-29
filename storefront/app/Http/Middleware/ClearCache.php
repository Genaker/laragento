<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laragento\Modules\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Magento tells Varnish which pages are old: "PURGE /" with X-Magento-Tags-Pattern: ((^|,)cat_p_12(,|$))|((^|,)cat_c_4(,|$))
 * Here the same request clears the cache of the store, so Magento needs only its address, see README.md
 */
class ClearCache
{
    public function handle(Request $request, Closure $next): Response
    {
        Cache::make()->newRequest();
        if ($request->getMethod() !== 'PURGE') {
            // to show a page everything is read once; to change something it is read again each time
            return $request->isMethodSafe() ? Cache::make()->batch(fn () => $next($request)) : $next($request);
        }
        // behind a proxy everybody would have its address
        if (! in_array($request->server('REMOTE_ADDR'), config('store.purge_from'), true) || $request->headers->has('X-Forwarded-For')) {
            return response('Not allowed', 405);
        }
        $pattern = (string) $request->header('X-Magento-Tags-Pattern');
        if ($pattern === '') {
            return response('X-Magento-Tags-Pattern is needed', 400);
        }
        preg_match_all('/\(\^\|,\)([\w-]+)\(,\|\$\)/', $pattern, $found);
        // ".*" is everything, and so is what we do not understand
        $found[1] ? Cache::make()->clearTags($found[1]) : Cache::make()->clear();

        return response('Purged');
    }
}
