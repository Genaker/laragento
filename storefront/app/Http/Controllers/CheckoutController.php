<?php

namespace App\Http\Controllers;

use App\Shop;
use Illuminate\Http\Request;
use Laragento\Models\Quote;
use Laragento\Modules\Addresses;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Payments;
use Laragento\Payments\GatewayException;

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
            'payments' => Checkout::payments($this->shop->store(), config('store.payments'), $cart->quote_currency_code),
            // the card that is always declined shows the form only while there is no real one
            'isDemo' => ! array_filter(config('payments.on'), Payments::isOnline(...)),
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
            config('store.payments'), $key, (array) $request->input('details', [])
        );
        if ($customer && $request->boolean('save_address')) {
            Addresses::save($customer, $address);
        }
        $this->shop->closeCart();
        $request->session()->put(['order' => $number, 'order_key' => $key]);
        if (Payments::isOnline($request->string('payment')->toString())) {
            $request->session()->put('paying', $number);
        }

        return $this->done($request);
    }

    /** To the page of the provider when the order waits for the money, else to "Thank you" */
    private function done(Request $request)
    {
        $url = $this->pageOfProvider($request) ?? route('checkout.success');

        return $request->expectsJson() ? response()->json(['url' => $url]) : redirect()->away($url);
    }

    private function pageOfProvider(Request $request): ?string
    {
        $number = $request->session()->get('paying');
        if (! $number) {
            return null;
        }
        try {
            $url = Payments::start($number, route('checkout.paid'), route('checkout.canceled'), route('laragento.payment', Payments::methodOf($number)));
        } catch (GatewayException $e) {
            report($e);
            rescue(fn () => $this->finish($request, Payments::cancel($number, 'The payment could not be opened')));
            throw new ModuleException(__('The payment does not work now, try again or choose another way to pay'));
        }
        $url ?? $request->session()->forget('paying');

        return $url;
    }

    /** The customer goes on with the payment, from the note in the cart */
    public function pay(Request $request)
    {
        return $request->session()->has('paying') ? $this->done($request) : redirect()->route('cart');
    }

    /** Back from the page of the provider; the truth is what the provider says, not that the customer is here */
    public function paid(Request $request)
    {
        return $this->ask($request, Payments::sync(...));
    }

    /** Back without a payment */
    public function canceled(Request $request)
    {
        return $this->ask($request, Payments::cancel(...));
    }

    private function ask(Request $request, \Closure $question)
    {
        $number = $request->session()->get('paying');
        if (! $number) {
            return redirect()->route($request->session()->has('order') ? 'checkout.success' : 'cart');
        }
        try {
            $state = $question($number);
        } catch (GatewayException $e) {
            report($e);

            return redirect()->route('cart')->withErrors(__('We do not know yet if the payment has come. Look here again in a minute.'));
        }
        $this->finish($request, $state);

        return match ($state) {
            'canceled' => redirect()->route('cart')->withErrors(__('The payment was not made, and your products are in the cart again.')),
            'open' => redirect()->route('cart'),
            default => redirect()->route('checkout.success'),
        };
    }

    private function finish(Request $request, string $state): void
    {
        if ($state === 'canceled') {
            $this->shop->reopenCart($request->session()->get('paying'));
            $request->session()->forget(['order', 'order_key']);
        }
        $state === 'open' || $request->session()->forget('paying');
    }

    public function success(Request $request)
    {
        $number = $request->session()->get('order');

        return $number ? view('success', ['number' => $number, 'isPaid' => Payments::known($number) === 'paid']) : redirect()->route('home');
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
