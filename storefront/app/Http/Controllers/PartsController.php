<?php

namespace App\Http\Controllers;

use App\Http\Middleware\PageCache;
use App\Saved;
use App\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What belongs to one visitor in a page that is the same for everybody: the token of the forms, the cart, the wish list, the comparison,
 * the name and a message. The browser asks for it once per page, see "parts" in public/js/store.js; Magento calls it customer sections.
 */
class PartsController
{
    public function __invoke(Request $request, Shop $shop, Saved $saved): JsonResponse
    {
        $session = $request->session();
        $message = $session->get('message');

        return response()->json([
            'token' => csrf_token(),
            'html' => array_combine(PageCache::LIVE, array_map(fn (string $name) => view("live.{$name}")->render(), PageCache::LIVE)),
            'cart' => (float) $shop->cart()?->items_qty,
            'saved' => $saved->state(),
            // the page before came from a cache and could not show it
            'message' => $message ?? $session->get('errors')?->first(),
            'isError' => $message === null,
        ])->header('Cache-Control', 'no-store, private');
    }
}
