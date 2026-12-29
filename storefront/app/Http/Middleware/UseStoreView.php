<?php

namespace App\Http\Middleware;

use App\Shop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The words of the pages are in the language of the store view: lang/uk.json for uk_UA */
class UseStoreView
{
    public function __construct(protected Shop $shop) {}

    public function handle(Request $request, Closure $next): Response
    {
        // a link from a search engine opens the page in its language
        $code = $request->isMethod('GET') ? $request->query('___store') : null;
        if (is_string($code) && isset($this->shop->views()[$code]) && $code !== $this->shop->view()['code']) {
            $this->shop->changeStore($code, '');
        }
        app()->setLocale(substr($this->shop->view()['locale'], 0, 2));

        return $next($request);
    }
}
