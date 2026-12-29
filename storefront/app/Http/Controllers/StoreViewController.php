<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class StoreViewController
{
    /** To another store view, on the same page when it is there too, or to another currency */
    public function __invoke(Request $request, Shop $shop): RedirectResponse
    {
        $path = $request->string('path')->toString();
        if ($request->has('store')) {
            $path = $shop->changeStore($request->string('store')->toString(), $path);
        }
        if ($request->has('currency')) {
            $shop->changeCurrency($request->string('currency')->toString());
        }

        return redirect('/'.ltrim($path, '/\\'));
    }
}
