<?php

namespace App;

use Closure;
use Illuminate\Contracts\Session\Session;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Payments;
use Laragento\Payments\GatewayException;

/** The order of this visitor that waits for the money on the page of a provider */
class OnlinePayment
{
    public function __construct(protected Session $session, protected Shop $shop, protected Payments $payments) {}

    public function wait(string $number): void
    {
        $this->session->put('paying', $number);
    }

    public function number(): ?string
    {
        return $this->session->get('paying');
    }

    /** In the address "back without a payment" that the provider gets: a link from another site cannot cancel the order */
    public function key(): string
    {
        return hash_hmac('sha256', (string) $this->number(), (string) config('app.key'));
    }

    /** @return string|null the page of the provider; null when there is nothing to pay */
    public function start(): ?string
    {
        $number = $this->number();
        if ($number === null) {
            return null;
        }
        try {
            $url = $this->payments->start($number, route('checkout.paid'), route('checkout.canceled', ['key' => $this->key()]), route('laragento.payment', $this->payments->methodOf($number)));
        } catch (GatewayException $e) {
            report($e);
            rescue(fn () => $this->settle(fn () => $this->payments->cancel($number, 'The payment could not be opened')));
            throw new ModuleException(__('The payment does not work now, try again or choose another way to pay'));
        }
        $url ?? $this->session->forget('paying');

        return $url;
    }

    /**
     * Asks the provider: the truth is what it says, not that the customer came back
     *
     * @param  Closure  $question  $this->payments->sync(...) or $this->payments->cancel(...)
     * @return string the state of the payment: paid, canceled, open...
     *
     * @throws GatewayException when the provider does not answer
     */
    public function settle(Closure $question): string
    {
        $number = $this->number();
        $state = $question($number);
        if ($state === 'canceled') {
            $this->shop->reopenCart($number);
            $this->session->forget(['order', 'order_key']);
        }
        $state === 'open' || $this->session->forget('paying');

        return $state;
    }
}
