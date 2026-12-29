<?php

namespace Laragento\Payments;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * A provider without a page of its own: the form is on a page of Laragento, and the fields for the card in it are frames of the provider, so
 * the number of the card does not come to your server here either. A new one is a class with four methods, see Braintree:
 *
 *   form()    the fields and the script of the provider
 *   pay()     takes the money, once, with what the script has given
 *   check() and refund() are as in Gateway
 */
abstract class FormGateway extends Gateway
{
    /**
     * HTML for the page, see page.php. Its script sets page.submit, a function that gives the fields for pay() or throws an Error with a text
     * for the customer, and then calls page.ready()
     */
    abstract public function form(float $amount, string $currency): string;

    /**
     * Takes the money. Result::failed() is a refusal, the customer can try another card; GatewayException when the answer is not known
     *
     * @param string $id is ours, give it to the provider as the number of the order: check() looks for the payment by it
     * @param array $fields from page.submit, and 'ip' of the customer: without it a provider sees all payments come from one address, your server
     */
    abstract public function pay(string $id, float $amount, string $currency, #[\SensitiveParameter] array $fields): Result;

    public function start(Payment $payment): array
    {
        if (! Route::has('laragento.payment.page')) {
            throw $this->broken('the page for the payment is one of Laragento\Api::routes()');
        }
        $id = "{$payment->number}-{$payment->key}";

        return ['id' => $id, 'url' => route('laragento.payment.page', [$this->code(), $id])];
    }

    /** The answer comes at once, most of them send no messages about it */
    public function notice(Request $request): ?string
    {
        return null;
    }
}
