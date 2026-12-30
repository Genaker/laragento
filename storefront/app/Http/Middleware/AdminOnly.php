<?php

namespace App\Http\Middleware;

use App\Admin\Panel;
use Closure;
use Illuminate\Http\Request;
use Laragento\Modules\Cache;
use Symfony\Component\HttpFoundation\Response;

/** The pages of the panel, only for the admins of Magento. Nobody keeps them and shows them inside of another page, and of the cache they use only the settings */
class AdminOnly
{
    public function __construct(protected Panel $panel) {}

    public function handle(Request $request, Closure $next, string $who = 'admin'): Response
    {
        // the cache is for the storefront: an admin sees what is in the database now, only the settings are kept
        Cache::make()->live();
        if ($who === 'admin' && ! $this->panel->admin()) {
            abort_if($request->expectsJson(), 401);

            return redirect()->guest(route('admin.login'));
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
