<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Wishlists;

class WishlistController
{
    public function __construct(private Shop $shop) {}

    public function show(): View
    {
        return view('account.wishlist', ['items' => Wishlists::items($this->shop->customer(), $this->shop->store())]);
    }

    public function add(Request $request, int $product): RedirectResponse
    {
        if (! $this->shop->customer()) {
            // after the login the visitor is on the page of the product again
            $request->session()->put('url.intended', url()->previous());

            return redirect()->route('login')->withErrors(__('You must login or register to add items to your wishlist.'));
        }
        Wishlists::add($this->shop->customer(), $product, 1, $this->shop->store());

        return back()->with('message', __('The product is in your wish list.'));
    }

    public function remove(int $item): RedirectResponse
    {
        if ($this->shop->customer()) {
            Wishlists::remove($this->shop->customer(), $item);
        }

        return back()->with('message', __('The product is not in your wish list any more.'));
    }
}
