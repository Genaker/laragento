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

    public function __construct(protected Shop $shop, protected Saved $saved, protected Wishlists $wishlists) {}

    public function show(): View
    {
        $code = $this->wishlists->code($this->shop->customer());

        return view('account.wishlist', [
            'items' => $this->wishlists->items($this->shop->customer(), $this->shop->store()),
            'link' => $code ? $this->shop->address("wishlist/shared/index/code/{$code}") : null,
        ]);
    }

    /** For everybody who has the link: a list of presents */
    public function shared(string $code): View
    {
        return view('wishlist', $this->wishlists->shared($code, $this->shop->group(), $this->shop->store()) ?? abort(404));
    }

    public function share(): RedirectResponse
    {
        $this->wishlists->share($this->shop->customer());

        return redirect()->route('wishlist');
    }

    public function unshare(): RedirectResponse
    {
        $this->wishlists->unshare($this->shop->customer());

        return redirect()->route('wishlist')->with('message', __('Only you see your wish list now. The old link does not work any more.'));
    }

    public function add(Request $request, int $product): JsonResponse|RedirectResponse
    {
        if (! $this->shop->customer()) {
            // after the login the visitor is on the page of the product again
            $request->session()->put('url.intended', url()->previous());

            return redirect()->route('login')->withErrors(__('You must login or register to add items to your wishlist.'));
        }
        $this->wishlists->add($this->shop->customer(), $product, 1, $this->shop->store());

        return $this->done('The product is in your wish list.');
    }

    public function remove(int $item): JsonResponse|RedirectResponse
    {
        if ($this->shop->customer()) {
            $this->wishlists->remove($this->shop->customer(), $item);
        }

        return $this->done('The product is not in your wish list any more.');
    }
}
