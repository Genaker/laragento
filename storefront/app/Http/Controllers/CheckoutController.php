<?php

namespace App\Http\Controllers;

use App\Captcha;
use App\OnlinePayment;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laragento\Models\Quote;
use Laragento\Modules\Addresses;
use Laragento\Modules\Agreements;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Payments;
use Laragento\Modules\Settings;

/** Everything on one page: contact, address, delivery, payment. The numbers are counted again after every change. */
class CheckoutController
{
    private const FIELDS = ['firstname', 'lastname', 'company', 'street', 'city', 'region_id', 'region', 'postcode', 'country_id', 'telephone'];

    public function __construct(
        protected Shop $shop,
        protected OnlinePayment $payment,
        protected Addresses $addresses,
        protected Agreements $agreements,
        protected Captcha $captcha,
        protected Carts $carts,
        protected Checkout $checkout,
        protected Payments $payments,
        protected Settings $settings,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        $cart = $this->cart();
        if (! $cart) {
            return redirect()->route('cart');
        }
        $customer = $this->shop->customer();
        $addresses = $customer ? $this->addresses->forOrder($customer) : [];
        $address = collect($addresses)->firstWhere('is_shipping') ?? $addresses[0] ?? [
            'firstname' => $customer?->firstname, 'lastname' => $customer?->lastname,
            'country_id' => $this->settings->get('general/country/default', 'US', $this->shop->store()),
        ];

        return view('checkout', [
            'addresses' => $addresses,
            'key' => (string) Str::uuid(),
            'address' => $address,
            'countries' => $this->addresses->countries($this->shop->store()),
            'payments' => $this->checkout->payments($this->shop->store(), config('store.payments'), $cart->quote_currency_code),
            'agreements' => $this->agreements->list($this->shop->store()),
            // the card that is always declined shows the form only while there is no real one
            'isDemo' => ! array_filter(config('payments.on'), $this->payments->isOnline(...)),
        ] + $this->numbers($request, $cart, $address));
    }

    /** The parts of the page that depend on the address, the delivery, the payment and the coupon */
    public function totals(Request $request): JsonResponse
    {
        $cart = $this->cart() ?? throw new ModuleException(__('You have no items in your shopping cart.'));
        $numbers = $this->numbers($request, $cart, $this->address($request, 'address'));

        return response()->json([
            'methods' => view('components.delivery', $numbers)->render(),
            'summary' => view('components.summary', $numbers)->render(),
            'total' => $numbers['totals']['total'],
        ]);
    }

    public function place(Request $request): JsonResponse|RedirectResponse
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
        $this->agreements->check((array) $request->input('agreements', []), $this->shop->store());
        $this->captcha->check('checkout', $request);
        $customer = $this->shop->customer();
        $address = $this->address($request, 'address');
        $billing = $request->boolean('same', true) ? null : $this->address($request, 'billing');
        $number = $this->checkout->place(
            $cart, $customer->email ?? $request->string('email')->trim()->toString(), $address, $this->code($request, 'method'),
            $request->string('payment')->toString(), $billing, is_numeric($request->input('total')) ? (float) $request->input('total') : null,
            config('store.payments'), $key, (array) $request->input('details', [])
        );
        $this->shop->closeCart();
        $request->session()->put(['order' => $number, 'order_key' => $key]);
        if ($customer && $request->boolean('save_address')) {
            // the order is there already, whatever happens to the address book
            rescue(fn () => $this->addresses->save($customer, $address));
        }
        if ($this->payments->isOnline($request->string('payment')->toString())) {
            $this->payment->wait($number);
        }

        return $this->done($request);
    }

    /** To the page of the provider when the order waits for the money, else to "Thank you" */
    protected function done(Request $request): JsonResponse|RedirectResponse
    {
        $url = $this->payment->start() ?? route('checkout.success');

        return $request->expectsJson() ? response()->json(['url' => $url]) : redirect()->away($url);
    }

    public function success(Request $request): View|RedirectResponse
    {
        $number = $request->session()->get('order');

        return $number ? view('success', ['number' => $number, 'isPaid' => $this->payments->known($number) === 'paid']) : redirect()->route('home');
    }

    protected function cart(): ?Quote
    {
        $cart = $this->shop->cart();

        return $cart && $cart->items_count ? $cart : null;
    }

    /** Not a list or something else that is not a code */
    protected function code(Request $request, string $name): ?string
    {
        $code = $request->input($name);

        return is_string($code) && $code !== '' ? $code : null;
    }

    protected function numbers(Request $request, Quote $cart, array $address): array
    {
        $known = array_filter(array_intersect_key($address, array_flip(['country_id', 'region_id', 'region', 'postcode'])));

        return [
            'cart' => $cart, 'items' => $this->carts->items($cart),
            'totals' => $this->checkout->totals($cart, $known, $this->code($request, 'method'), $this->code($request, 'payment')),
        ];
    }

    /** One from the address book by its ID, or the fields of the form */
    protected function address(Request $request, string $name): array
    {
        // a text for an address that a listener has added
        $id = $request->string("{$name}_id")->toString();
        if (! in_array($id, ['', '0'], true) && $this->shop->customer()) {
            return collect($this->addresses->forOrder($this->shop->customer()))->first(fn ($one) => (string) $one['id'] === $id) ?? throw new ModuleException(__('There is no such address'));
        }

        return array_filter(array_intersect_key((array) $request->input($name), array_flip(self::FIELDS)), is_scalar(...));
    }
}
