<?php

namespace Laragento\OneClick\Http;

use App\Captcha;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\ModuleException;
use Laragento\OneClick\OneClick;

class OneClickController
{
    public function __construct(protected Shop $shop, protected Carts $carts, protected OneClick $oneClick, protected Captcha $captcha) {}

    /** The button on the page of a product: the product with the chosen color, size and quantity goes into the cart, and the cart is ordered */
    public function add(Request $request): RedirectResponse
    {
        abort_unless($this->oneClick->isAt('product'), 404);
        $this->carts->add($this->shop->openCart(), $request->integer('product'), (float) $request->input('qty', 1),
            array_filter((array) $request->input('options')), (array) $request->input('custom'));

        return redirect()->route('one-click');
    }

    public function show(): View|RedirectResponse
    {
        if (! $cart = $this->cart()) {
            return redirect()->route('cart');
        }

        return view('one-click.form', ['fields' => $this->oneClick->fields(), 'items' => $this->carts->items($cart), 'totals' => $this->oneClick->totals($cart),
            'customer' => $this->shop->customer(), 'shop' => $this->shop]);
    }

    public function place(Request $request): RedirectResponse
    {
        $key = substr($request->string('key')->toString(), 0, 100);
        if ($key !== '' && $key === $request->session()->get('order_key')) {
            // the second click, or "Back" and the button again
            return redirect()->route('checkout.success');
        }
        $cart = $this->cart() ?? throw new ModuleException(__('This cart is ordered already'));
        $this->captcha->check('checkout', $request);
        $number = $this->oneClick->place($cart, $this->oneClick->check($request->all()), $this->shop->customer(), $key);
        $this->shop->closeCart();
        $request->session()->put(['order' => $number, 'order_key' => $key]);

        return redirect()->route('checkout.success');
    }

    protected function cart(): ?Quote
    {
        $cart = $this->shop->cart();

        return $cart && $cart->items_count ? $cart : null;
    }
}
