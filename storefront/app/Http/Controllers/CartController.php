<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\ModuleException;

class CartController
{
    public function __construct(protected Shop $shop, protected Carts $carts, protected Checkout $checkout) {}

    public function show(): View
    {
        $cart = $this->shop->cart();
        $totals = $problem = null;
        try {
            $totals = $cart && $cart->items_count ? $this->checkout->totals($cart) : null;
        } catch (ModuleException $e) {
            // a product is deleted: the visitor sees which one and takes it out
            $problem = __($e->getMessage());
        }

        return view('cart', ['cart' => $cart, 'items' => $cart ? $this->carts->items($cart) : [], 'totals' => $totals, 'problem' => $problem]);
    }

    /** product, qty, options[color]=49, custom[ID]=text for customizable options */
    public function add(Request $request): JsonResponse|RedirectResponse
    {
        // a grouped product sends the quantities of what is inside it
        $quantities = $request->has('products') ? array_filter((array) $request->input('products'), fn ($qty) => (float) $qty > 0)
            : [$request->integer('product') => $request->input('qty', 1)];
        if (! $quantities) {
            throw new ModuleException(__('Choose the quantity'));
        }
        $cart = $this->shop->openCart();
        // all of them or nothing
        DB::transaction(function () use ($quantities, $cart, $request) {
            foreach ($quantities as $id => $qty) {
                $this->carts->add($cart, (int) $id, (float) $qty, array_filter((array) $request->input('options')), (array) $request->input('custom'));
            }
        });

        return $this->answer($request, __('You added it to your shopping cart.'));
    }

    /** lines[ID] = quantity, 0 takes the product out; items[SKU] is the same when no other line has this SKU */
    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $cart = $this->shop->cart();
        foreach ($cart ? (array) $request->input('items') : [] as $sku => $qty) {
            $this->carts->update($cart, (string) $sku, (float) $qty);
        }
        foreach ($cart ? (array) $request->input('lines') : [] as $id => $qty) {
            $this->carts->update($cart, (int) $id, (float) $qty);
        }

        return $this->answer($request, __('The cart is updated.'));
    }

    public function coupon(Request $request): JsonResponse|RedirectResponse
    {
        $code = $request->boolean('remove') ? '' : $request->string('code')->toString();
        if ($this->shop->cart()) {
            $this->checkout->coupon($this->shop->cart(), $code);
        }

        return $this->answer($request, $code === '' ? __('The coupon is taken off.') : __('You used coupon code ":code".', ['code' => $code]));
    }

    protected function answer(Request $request, string $message): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message, 'count' => (float) $this->shop->cart()?->items_qty, 'html' => view('components.minicart', ['shop' => $this->shop])->render()])
            : back()->with('message', $message);
    }
}
