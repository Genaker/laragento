<?php

namespace Laragento\Payments;

use Illuminate\Http\Request;
use Laragento\Modules\ModuleException;

/**
 * One way to pay online. A new one is a class with four methods, see Stripe, PayPal and Flitt. The talk with the provider is the work of its own SDK:
 *
 *   start()   opens a payment at the provider and gives the address of its page
 *   check()   asks the provider what is with the payment
 *   notice()  says which payment a message from the provider is about
 *   refund()  gives the money back
 *
 * Everything about orders, invoices, transactions and the stock is in Modules\Payments and is the same for all of them. A message of a
 * provider only says "look at this payment": the truth is always what check() has answered.
 */
abstract class Gateway extends Method
{
    /** Currencies that the provider takes without cents */
    protected const WHOLE = [];

    /** @return array{id: string, url: string} the payment at the provider, and where the customer pays */
    abstract public function start(Payment $payment): array;

    /** @param bool $isWanted false when the order is canceled already: do not take money that has not been taken yet */
    abstract public function check(string $id, bool $isWanted = true): Result;

    /** ID of the payment in this message, as from start(); null when it is about something else. A message with a wrong signature is an exception */
    abstract public function notice(Request $request): ?string;

    /** @return string the transaction of the refund */
    abstract public function refund(string $transaction, float $amount, string $currency, string $id): string;

    /** What the customer pays for this sum: 1234.50 HUF is 1235 HUF where cents are not taken */
    public function asked(float $amount, string $currency): float
    {
        return round($amount, in_array(strtoupper($currency), static::WHOLE, true) ? 0 : 2);
    }

    /** The customer has left: nobody may pay any more, when the provider can do this */
    public function close(string $id): void {}

    /** What the provider wants to hear after its message */
    public function answer(Request $request): mixed
    {
        return ['received' => true];
    }

    /** For the log and for the customer: the provider did not answer, or not as it should */
    protected function broken(string $why, ?\Throwable $e = null): GatewayException
    {
        return new GatewayException("{$this->code()}: {$why}", 0, $e);
    }
}
