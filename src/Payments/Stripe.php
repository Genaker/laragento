<?php

namespace Laragento\Payments;

use Illuminate\Http\Request;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\StripeClient;
use Stripe\Webhook;

/**
 * Cards, Apple Pay, Google Pay and what else is switched on in the account of Stripe, on its own page (Stripe Checkout).
 * Needs composer require stripe/stripe-php. Settings: secret, webhook_secret.
 *
 * Messages (Developers > Webhooks): checkout.session.completed, checkout.session.async_payment_succeeded,
 * checkout.session.async_payment_failed, checkout.session.expired.
 */
class Stripe extends Gateway
{
    /** without cents; ISK and UGX are written as if they had them */
    protected const WHOLE = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    private const THOUSANDTHS = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    private const LANGUAGES = ['bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'hr', 'hu', 'id', 'it', 'ja', 'ko', 'lt', 'lv', 'ms', 'mt',
        'nb', 'nl', 'pl', 'pt', 'ro', 'ru', 'sk', 'sl', 'sv', 'th', 'tr', 'vi', 'zh'];

    public function code(): string
    {
        return 'stripe';
    }

    protected function needs(): array
    {
        return ['secret'];
    }

    public function start(Payment $payment): array
    {
        $session = $this->ask(fn (StripeClient $stripe) => $stripe->checkout->sessions->create([
            'mode' => 'payment',
            // one line: the discounts and the taxes are counted already
            'line_items' => [['quantity' => 1, 'price_data' => [
                'currency' => strtolower($payment->currency), 'unit_amount' => $this->minor($payment->amount, $payment->currency),
                'product_data' => ['name' => $payment->about()],
            ]]],
            'client_reference_id' => $payment->number,
            'metadata' => ['order' => $payment->number],
            'payment_intent_data' => ['description' => $payment->about(), 'metadata' => ['order' => $payment->number]],
            'customer_email' => $payment->email,
            'locale' => in_array($payment->language(), self::LANGUAGES, true) ? $payment->language() : 'auto',
            // Stripe takes from 30 minutes to 24 hours
            'expires_at' => max(time() + 1860, min($payment->until, time() + 86000)),
            'success_url' => $payment->back, 'cancel_url' => $payment->cancel,
        ], ['idempotency_key' => $payment->key]));

        return ['id' => $session->id, 'url' => (string) $session->url];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        $session = $this->ask(fn (StripeClient $stripe) => $stripe->checkout->sessions->retrieve($id, ['expand' => ['payment_intent.latest_charge']]));
        $intent = $session->payment_intent;
        if ($session->payment_status === Session::PAYMENT_STATUS_PAID) {
            $card = $intent?->latest_charge?->payment_method_details?->card ?? null;

            return Result::paid((string) $intent->id, $this->major((int) $session->amount_total, $session->currency), $session->currency, [
                'Card' => $card ? ucfirst((string) $card->brand).' •••• '.$card->last4 : '',
            ]);
        }

        return match (true) {
            $session->status === 'expired' => Result::failed('The time for the payment is over'),
            $session->status === 'open' => Result::open(),
            // a payment from a bank account is on its way for some days
            $intent?->status === 'processing' => Result::processing(),
            default => Result::failed((string) ($intent?->last_payment_error?->message ?? 'The payment was declined')),
        };
    }

    public function close(string $id): void
    {
        $this->ask(fn (StripeClient $stripe) => $stripe->checkout->sessions->expire($id));
    }

    public function notice(Request $request): ?string
    {
        $secret = (string) $this->setting('webhook_secret') ?: throw $this->broken('webhook_secret is not in the settings');
        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (UnexpectedValueException|SignatureVerificationException $e) {
            throw $this->broken('the message is not from Stripe', $e);
        }

        return str_starts_with($event->type, 'checkout.session.') ? $event->data->object->id : null;
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        return $this->ask(fn (StripeClient $stripe) => $stripe->refunds->create([
            'payment_intent' => $transaction, 'amount' => $this->minor($amount, $currency),
        ], ['idempotency_key' => "refund-{$transaction}"]))->id;
    }

    /** Stripe counts in the smallest coins of a currency */
    private function minor(float $amount, string $currency): int
    {
        return (int) round($amount * $this->coins($currency));
    }

    private function major(int $amount, string $currency): float
    {
        return $amount / $this->coins($currency);
    }

    private function coins(string $currency): int
    {
        return match (true) {
            in_array(strtoupper($currency), self::WHOLE, true) => 1,
            in_array(strtoupper($currency), self::THOUSANDTHS, true) => 1000,
            default => 100,
        };
    }

    private function ask(\Closure $question): mixed
    {
        if (! class_exists(StripeClient::class)) {
            throw $this->broken('run "composer require stripe/stripe-php"');
        }
        try {
            return $question(new StripeClient(['api_key' => $this->setting('secret')]));
        } catch (ApiErrorException $e) {
            throw $this->broken($e->getMessage(), $e);
        }
    }
}
