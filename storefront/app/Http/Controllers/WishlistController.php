<?php

namespace App\Http\Controllers;

use App\Saved;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Wishlists;

class WishlistController
{
    use AnswersWithSaved;

    public function __construct(private Shop $shop, private Saved $saved) {}

    public function show(): View
    {
        return view('account.wishlist', ['items' => Wishlists::items($this->shop->customer(), $this->shop->store())]);
    }

    public function add(Request $request, int $product): JsonResponse|RedirectResponse
    {
        if (! $this->shop->customer()) {
            // after the login the visitor is on the page of the product again
            $request->session()->put('url.intended', url()->previous());

            return redirect()->route('login')->withErrors(__('You must login or register to add items to your wishlist.'));
        }
        Wishlists::add($this->shop->customer(), $product, 1, $this->shop->store());

        return $this->done('The product is in your wish list.');
    }

    public function remove(int $item): JsonResponse|RedirectResponse
    {
        if ($this->shop->customer()) {
            Wishlists::remove($this->shop->customer(), $item);
        }

        return $this->done('The product is not in your wish list any more.');
    }
}
