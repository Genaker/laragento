<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Http\Request;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Newsletter;
use Laragento\Modules\Wishlists;

/** The wish list and the newsletter */
class WishlistController
{
    public function __construct(private Shop $shop) {}

    public function show()
    {
        $customer = $this->shop->customer() ?? null;

        return $customer ? view('account.wishlist', ['items' => Wishlists::items($customer, $this->shop->store())]) : redirect()->guest(route('login'));
    }

    public function add(Request $request, int $product)
    {
        if (! $this->shop->customer()) {
            // after the login the visitor is on the page of the product again
            $request->session()->put('url.intended', url()->previous());

            return redirect()->route('login')->withErrors(__('You must login or register to add items to your wishlist.'));
        }
        Wishlists::add($this->shop->customer(), $product, 1, $this->shop->store());

        return back()->with('message', __('The product is in your wish list.'));
    }

    public function remove(int $item)
    {
        if ($this->shop->customer()) {
            Wishlists::remove($this->shop->customer(), $item);
        }

        return back()->with('message', __('The product is not in your wish list any more.'));
    }

    /** From the bottom of every page, and from the account, where it can be switched off */
    public function newsletter(Request $request)
    {
        $customer = $this->shop->customer();
        if ($request->boolean('off')) {
            $customer ? Newsletter::unsubscribe($customer, $this->shop->store()) : throw new ModuleException(__('Log in first'));

            return back()->with('message', __('We have removed your newsletter subscription.'));
        }
        $email = $request->string('email')->trim()->toString();
        Newsletter::subscribe($customer && ($email === '' || strcasecmp($email, $customer->email) === 0) ? $customer : $email, $this->shop->store());

        return back()->with('message', __('Thank you for your subscription.'));
    }
}
