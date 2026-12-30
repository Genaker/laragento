<?php

namespace App\Http\Controllers;

use App\OnlinePayment;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Payments;
use Laragento\Payments\GatewayException;

/** To the page of the payment provider and back */
class PaymentController
{
    public function __construct(protected OnlinePayment $payment, protected Payments $payments) {}

    /** The customer goes on with the payment, from the note in the cart */
    public function pay(): RedirectResponse
    {
        return $this->payment->number() === null ? redirect()->route('cart') : redirect()->away($this->payment->start() ?? route('checkout.success'));
    }

    public function paid(Request $request): RedirectResponse
    {
        return $this->back($request, $this->payments->sync(...));
    }

    /** Back without a payment */
    public function canceled(Request $request): RedirectResponse
    {
        // without the key of the address the provider is only asked, as after a payment
        $isAsked = hash_equals($this->payment->key(), (string) $request->query('key'));

        return $this->back($request, $isAsked ? $this->payments->cancel(...) : $this->payments->sync(...));
    }

    protected function back(Request $request, Closure $question): RedirectResponse
    {
        if ($this->payment->number() === null) {
            return redirect()->route($request->session()->has('order') ? 'checkout.success' : 'cart');
        }
        try {
            $state = $this->payment->settle($question);
        } catch (GatewayException $e) {
            report($e);

            return redirect()->route('cart')->withErrors(__('We do not know yet if the payment has come. Look here again in a minute.'));
        }

        return match ($state) {
            'canceled' => redirect()->route('cart')->withErrors(__('The payment was not made, and your products are in the cart again.')),
            'open' => redirect()->route('cart'),
            default => redirect()->route('checkout.success'),
        };
    }
}
