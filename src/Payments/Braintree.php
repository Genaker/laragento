<?php

namespace Laragento\Payments;

use Braintree\Exception as BraintreeException;
use Braintree\Gateway as Client;
use Braintree\Transaction;
use Braintree\TransactionSearch;

/**
 * Cards with Braintree and its own SDK: composer require braintree/braintree_php. Settings: merchant, public_key, private_key, and test for
 * the sandbox. The fields for the card are its Hosted Fields.
 *
 * An account of Braintree has one currency, and Braintree itself does not say when it is not the one of the order. So give yours:
 * 'currencies' => ['EUR'] for the main account, or 'accounts' => ['USD' => 'shop_usd', 'EUR' => 'shop_eur']. Without them it is USD.
 */
class Braintree extends FormGateway
{
    protected const WHOLE = ['CLP', 'JPY', 'KRW', 'PYG', 'VND', 'XAF', 'XOF', 'XPF'];

    private const PAID = [Transaction::SUBMITTED_FOR_SETTLEMENT, Transaction::SETTLING, Transaction::SETTLED, Transaction::SETTLEMENT_CONFIRMED];

    private const WAITS = [Transaction::AUTHORIZING, Transaction::AUTHORIZED, Transaction::SETTLEMENT_PENDING];

    private const REFUSED = [Transaction::PROCESSOR_DECLINED, Transaction::GATEWAY_REJECTED, Transaction::FAILED, Transaction::VOIDED,
        Transaction::AUTHORIZATION_EXPIRED, Transaction::SETTLEMENT_DECLINED];

    private ?Client $client = null;

    public function code(): string
    {
        return 'braintree';
    }

    protected function needs(): array
    {
        return ['merchant', 'public_key', 'private_key'];
    }

    public function supports(string $currency): bool
    {
        return in_array($currency, array_keys($this->setting('accounts', [])) ?: $this->setting('currencies', []) ?: ['USD'], true);
    }

    public function form(float $amount, string $currency): string
    {
        $token = json_encode($this->ask(fn (Client $braintree) => $braintree->clientToken()->generate(
            array_filter(['merchantAccountId' => $this->setting('accounts', [])[$currency] ?? null])
        )), JSON_HEX_TAG);
        [$number, $date, $cvv, $wrong] = array_map(__(...), ['Card number', 'Valid until', 'CVV', 'Check the number, the date and the CVV of the card']);
        $wrong = json_encode($wrong, JSON_HEX_TAG);
        [$number, $date, $cvv] = array_map(e(...), [$number, $date, $cvv]);

        return <<<HTML
            <label for="number">{$number}</label><div class="field" id="number"></div>
            <div class="row"><div><label for="date">{$date}</label><div class="field" id="date"></div></div>
            <div><label for="cvv">{$cvv}</label><div class="field" id="cvv"></div></div></div>
            <script src="https://js.braintreegateway.com/web/3.148.0/js/client.min.js"></script>
            <script src="https://js.braintreegateway.com/web/3.148.0/js/hosted-fields.min.js"></script>
            <script>
            (async () => {
                const client = await braintree.client.create({ authorization: {$token} });
                const fields = await braintree.hostedFields.create({
                    client, styles: { input: { 'font-size': '16px' } },
                    fields: { number: { container: '#number' }, expirationDate: { container: '#date', placeholder: 'MM / YY' }, cvv: { container: '#cvv' } },
                });
                page.submit = () => fields.tokenize().then(card => ({ nonce: card.nonce }), e => { throw new Error(e.type === 'CUSTOMER' ? {$wrong} : ''); });
                page.ready();
            })().catch(() => page.error());
            </script>
            HTML;
    }

    public function pay(string $id, float $amount, string $currency, #[\SensitiveParameter] array $fields): Result
    {
        $nonce = $fields['nonce'] ?? null;
        if (! is_string($nonce) || $nonce === '') {
            return Result::failed('The card was declined');
        }
        $answer = $this->ask(fn (Client $braintree) => $braintree->transaction()->sale(array_filter([
            'amount' => $this->sum($amount, $currency), 'orderId' => $id, 'paymentMethodNonce' => $nonce,
            'merchantAccountId' => $this->setting('accounts', [])[$currency] ?? null, 'options' => ['submitForSettlement' => true],
        ])));

        return $answer->success ? $this->read($answer->transaction) : Result::failed('The card was declined');
    }

    /** One of the attempts could be paid although its answer was lost, so all of them are looked at */
    public function check(string $id, bool $isWanted = true): Result
    {
        $results = $this->ask(function (Client $braintree) use ($id) {
            $results = [];
            foreach ($braintree->transaction()->search([TransactionSearch::orderId()->is($id)]) as $transaction) {
                // a refund has the same number of the order
                if ($transaction->type === Transaction::SALE) {
                    $result = $this->read($transaction);
                    $results[$result->state] ??= $result;
                }
            }

            return $results;
        });

        // after a refusal the customer can try another card
        return $results[Result::PAID] ?? $results[Result::PROCESSING] ?? Result::open();
    }

    /** Money that the bank has not sent yet is not refunded, the payment is taken back as a whole */
    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        return $this->ask(function (Client $braintree) use ($transaction, $amount, $currency) {
            $payment = $braintree->transaction()->find($transaction);
            if (! empty($payment->refundIds)) {
                return (string) $payment->refundIds[0];
            }
            if ($payment->status === Transaction::VOIDED) {
                return "refund-{$transaction}";
            }
            $isSent = in_array($payment->status, [Transaction::SETTLING, Transaction::SETTLED], true);
            $answer = $isSent ? $braintree->transaction()->refund($transaction, $this->sum($amount, $currency)) : $braintree->transaction()->void($transaction);
            if (! $answer->success) {
                throw $this->broken("the refund: {$answer->message}");
            }

            return $isSent ? $answer->transaction->id : "refund-{$transaction}";
        });
    }

    /** The tests put another one here */
    protected function client(): Client
    {
        return new Client(['environment' => $this->isTest() ? 'sandbox' : 'production', 'merchantId' => $this->setting('merchant'),
            'publicKey' => $this->setting('public_key'), 'privateKey' => $this->setting('private_key'), 'timeout' => 30]);
    }

    private function read(Transaction $payment): Result
    {
        $card = $payment->creditCardDetails;

        return match (true) {
            in_array($payment->status, self::PAID, true) => Result::paid($payment->id, (float) $payment->amount, $payment->currencyIsoCode, [
                'Card' => $card?->last4 ? "{$card->cardType} •••• {$card->last4}" : '',
            ]),
            in_array($payment->status, self::WAITS, true) => Result::processing(),
            in_array($payment->status, self::REFUSED, true) => Result::failed('The card was declined'),
            default => throw $this->broken("an unknown state of the payment: {$payment->status}"),
        };
    }

    private function sum(float $amount, string $currency): string
    {
        return number_format($amount, in_array($currency, self::WHOLE, true) ? 0 : 2, '.', '');
    }

    private function ask(\Closure $question): mixed
    {
        if (! class_exists(Client::class)) {
            throw $this->broken('run "composer require braintree/braintree_php"');
        }
        try {
            return $question($this->client ??= $this->client());
        } catch (BraintreeException $e) {
            throw $this->broken(trim(class_basename($e).' '.$e->getMessage()), $e);
        }
    }
}
