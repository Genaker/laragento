<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Http\Request;
use Laragento\Models\Quote;
use Laragento\Modules\Addresses;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\ModuleException;

/** Everything on one page: contact, address, delivery, payment. The numbers are counted again after every change. */
class CheckoutController
{
    private const FIELDS = ['firstname', 'lastname', 'company', 'street', 'city', 'region_id', 'region', 'postcode', 'country_id', 'telephone'];

    public function __construct(private Shop $shop) {}

    public function show(Request $request)
    {
        $cart = $this->cart();
        if (! $cart) {
            return redirect()->route('cart');
        }
        $customer = $this->shop->customer();
        $addresses = $customer ? Addresses::list($customer) : [];
        $address = collect($addresses)->firstWhere('is_shipping') ?? $addresses[0] ?? [
            'firstname' => $customer?->firstname, 'lastname' => $customer?->lastname,
            'country_id' => \Laragento\Modules\Settings::get('general/country/default', 'US', $this->shop->store()),
        ];

        return view('checkout', [
            'addresses' => $addresses,
            'key' => (string) \Illuminate\Support\Str::uuid(),
            'address' => $address,
            'countries' => Addresses::countries($this->shop->store()),
            'payments' => Checkout::payments($this->shop->store(), config('store.payments')),
        ] + $this->numbers($request, $cart, $address));
    }

    /** The parts of the page that depend on the address, the delivery, the payment and the coupon */
    public function totals(Request $request)
    {
        $cart = $this->cart() ?? throw new ModuleException(__('You have no items in your shopping cart.'));
        $numbers = $this->numbers($request, $cart, $this->address($request, 'address'));

        return response()->json([
            'methods' => view('components.delivery', $numbers)->render(),
            'summary' => view('components.summary', $numbers)->render(),
            'total' => $numbers['totals']['total'],
        ]);
    }

    public function place(Request $request)
    {
        $key = substr($request->string('key')->toString(), 0, 100);
        if ($key !== '' && $key === $request->session()->get('order_key')) {
            // the second click, or "Back" and the button again
            return $this->done($request);
        }
        $cart = $this->cart() ?? throw new ModuleException(__('This cart is ordered already'));
        if ($request->input('payment') === 'card') {
            // the fields of the card have no names in the form: the number does not leave the browser
            throw new ModuleException(__('Your card was declined. This is a demonstration: no card is charged here, choose another way to pay.'));
        }
        $customer = $this->shop->customer();
        $address = $this->address($request, 'address');
        $billing = $request->boolean('same', true) ? null : $this->address($request, 'billing');
        $number = Checkout::place(
            $cart, $customer->email ?? $request->string('email')->trim()->toString(), $address, $request->input('method'),
            $request->string('payment')->toString(), $billing, is_numeric($request->input('total')) ? (float) $request->input('total') : null,
            config('store.payments'), $key
        );
        if ($customer && $request->boolean('save_address')) {
            Addresses::save($customer, $address);
        }
        $this->shop->closeCart();
        $request->session()->put(['order' => $number, 'order_key' => $key]);

        return $this->done($request);
    }

    private function done(Request $request)
    {
        return $request->expectsJson() ? response()->json(['url' => route('checkout.success')]) : redirect()->route('checkout.success');
    }

    public function success(Request $request)
    {
        $number = $request->session()->get('order');

        return $number ? view('success', ['number' => $number]) : redirect()->route('home');
    }

    private function cart(): ?Quote
    {
        $cart = $this->shop->cart();

        return $cart && $cart->items_count ? $cart : null;
    }

    private function numbers(Request $request, Quote $cart, array $address): array
    {
        $known = array_filter(array_intersect_key($address, array_flip(['country_id', 'region_id', 'region', 'postcode'])));

        return [
            'cart' => $cart, 'items' => Carts::items($cart),
            'totals' => Checkout::totals($cart, $known, $request->input('method') ?: null, $request->input('payment') ?: null),
        ];
    }

    /** One from the address book by its ID, or the fields of the form */
    private function address(Request $request, string $name): array
    {
        $id = $request->integer("{$name}_id");
        if ($id && $this->shop->customer()) {
            return collect(Addresses::list($this->shop->customer()))->firstWhere('id', $id) ?? throw new ModuleException(__('There is no such address'));
        }

        return array_intersect_key((array) $request->input($name), array_flip(self::FIELDS));
    }
}
