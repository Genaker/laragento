<?php

namespace Laragento\Payments;

use Flitt\Checkout;
use Flitt\Configuration;
use Flitt\Exception\MainException;
use Flitt\Order;
use Flitt\Result\Result as Message;
use Illuminate\Http\Request;

/**
 * Cards with Flitt and its own SDK: composer require flittpayments/php-sdk. Settings: merchant, secret.
 *
 * It has a public shop for tests, nobody has to register: merchant 1549901, secret "test". The card 4444 5555 1111 6666 is paid and
 * 4444 1111 5555 6666 is declined, with any date and CVV.
 */
class Flitt extends Gateway
{
    public function code(): string
    {
        return 'flitt';
    }

    protected function needs(): array
    {
        return ['merchant', 'secret'];
    }

    public function start(Payment $payment): array
    {
        // it wants a new ID for every attempt, and it is our ID of the payment too
        $id = "{$payment->number}-{$payment->key}";
        $page = $this->ask(fn () => Checkout::url(array_filter([
            'order_id' => $id, 'order_desc' => $payment->about(), 'amount' => $this->minor($payment->amount), 'currency' => $payment->currency,
            'response_url' => $payment->back, 'cancel_url' => $payment->cancel, 'server_callback_url' => $payment->notify,
            'sender_email' => $payment->email, 'lang' => $payment->language(), 'lifetime' => max(60, $payment->until - time()),
            // after a refusal the customer comes back to the store, where other ways to pay are
            'delayed' => 'N',
        ], fn ($value) => $value !== null)));

        return ['id' => $id, 'url' => $page->getUrl() ?: throw $this->broken('there is no address of the page')];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        $order = $this->ask(function () use ($id) {
            $answer = Order::status(['order_id' => $id]);

            return $answer->isValid() ? $answer->getData() : throw $this->broken('the answer has a wrong signature');
        });

        $paid = fn () => Result::paid(
            (string) $order['payment_id'], (int) ($order['actual_amount'] ?: $order['amount']) / 100, $order['actual_currency'] ?: $order['currency'],
            ['Card' => trim(($order['card_type'] ?? '').' '.($order['masked_card'] ?? ''))]
        );

        return match ($order['order_status'] ?? null) {
            'approved' => $paid(),
            // what is given back was paid before
            'reversed' => $paid()->returned(),
            'created' => Result::open(),
            'processing' => Result::processing(),
            'declined' => Result::failed(($order['response_description'] ?? '') ?: 'The payment was declined'),
            'expired' => Result::failed('The time for the payment is over'),
            default => throw $this->broken('an unknown state of the payment'),
        };
    }

    public function notice(Request $request): ?string
    {
        $fields = json_decode($request->getContent(), true) ?: $request->post();
        if (! $fields || ! $this->ask(fn () => (new Message($fields, $this->setting('secret'), '', false))->isValid())) {
            throw $this->broken('the message is not from Flitt');
        }

        return (string) $fields['order_id'];
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        $answer = $this->ask(fn () => Order::reverse([
            'order_id' => $id, 'amount' => $this->minor($amount), 'currency' => $currency, 'reverse_id' => "refund-{$transaction}",
        ])->getData());
        if (! in_array($answer['reverse_status'] ?? null, ['approved', 'processing', 'created'], true)) {
            throw $this->broken('the refund is '.($answer['reverse_status'] ?? 'refused'));
        }

        return (string) (($answer['transaction_id'] ?? '') ?: "refund-{$transaction}");
    }

    private function minor(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private function ask(\Closure $question): mixed
    {
        if (! class_exists(Configuration::class)) {
            throw $this->broken('run "composer require flittpayments/php-sdk"');
        }
        // the settings of its SDK are one for the whole program
        Configuration::setMerchantId((int) $this->setting('merchant'));
        Configuration::setSecretKey((string) $this->setting('secret'));
        try {
            return $question();
        } catch (MainException|\InvalidArgumentException $e) {
            throw $this->broken($e->getMessage(), $e);
        }
    }
}
