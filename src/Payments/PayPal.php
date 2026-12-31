<?php

namespace Laragento\Payments;

use Illuminate\Http\Request;
use PaypalServerSdkLib\Authentication\ClientCredentialsAuthCredentialsBuilder;
use PaypalServerSdkLib\Environment;
use PaypalServerSdkLib\Exceptions\ApiException;
use PaypalServerSdkLib\Http\ApiResponse;
use PaypalServerSdkLib\Models\Builders\AmountWithBreakdownBuilder;
use PaypalServerSdkLib\Models\Builders\MoneyBuilder;
use PaypalServerSdkLib\Models\Builders\OrderRequestBuilder;
use PaypalServerSdkLib\Models\Builders\PaymentSourceBuilder;
use PaypalServerSdkLib\Models\Builders\PaypalWalletBuilder;
use PaypalServerSdkLib\Models\Builders\PaypalWalletExperienceContextBuilder;
use PaypalServerSdkLib\Models\Builders\PurchaseUnitRequestBuilder;
use PaypalServerSdkLib\Models\Builders\RefundRequestBuilder;
use PaypalServerSdkLib\Models\CheckoutPaymentIntent;
use PaypalServerSdkLib\Models\PaypalExperienceUserAction;
use PaypalServerSdkLib\Models\PaypalWalletContextShippingPreference;
use PaypalServerSdkLib\PaypalServerSdkClient;
use PaypalServerSdkLib\PaypalServerSdkClientBuilder;

/**
 * PayPal with its own SDK: composer require paypal/paypal-server-sdk. The customer agrees on the page of PayPal, and the money is taken
 * when check() is called after it. Settings: client_id, secret, and test for the sandbox.
 *
 * Messages (Apps & Credentials > Webhooks): CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.DECLINED, PAYMENT.CAPTURE.PENDING.
 */
class PayPal extends Gateway
{
    protected const WHOLE = ['JPY', 'HUF', 'TWD'];

    private const CURRENCIES = ['AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'JPY', 'MXN', 'MYR', 'NOK', 'NZD',
        'PHP', 'PLN', 'SEK', 'SGD', 'THB', 'TWD', 'USD'];

    private ?PaypalServerSdkClient $client = null;

    public function code(): string
    {
        return 'paypal';
    }

    public function title(): string
    {
        return (string) $this->setting('title', 'PayPal');
    }

    protected function needs(): array
    {
        return ['client_id', 'secret'];
    }

    public function supports(string $currency): bool
    {
        return in_array($currency, self::CURRENCIES, true) && parent::supports($currency);
    }

    public function start(Payment $payment): array
    {
        $page = PaypalWalletExperienceContextBuilder::init()
            ->brandName(mb_substr($payment->store, 0, 127))->locale(strtr($payment->locale, '_', '-'))
            // the address is asked by the store
            ->shippingPreference(PaypalWalletContextShippingPreference::NO_SHIPPING)->userAction(PaypalExperienceUserAction::PAY_NOW)
            ->returnUrl($payment->back)->cancelUrl($payment->cancel)->build();
        $unit = PurchaseUnitRequestBuilder::init(
            AmountWithBreakdownBuilder::init($payment->currency, $this->sum($payment->amount, $payment->currency))->build()
        )->description(mb_substr($payment->about(), 0, 127))->customId($payment->number)->build();
        $order = $this->ask(fn (PaypalServerSdkClient $paypal) => $paypal->getOrdersController()->createOrder([
            'body' => OrderRequestBuilder::init(CheckoutPaymentIntent::CAPTURE, [$unit])
                ->paymentSource(PaymentSourceBuilder::init()->paypal(PaypalWalletBuilder::init()->experienceContext($page)->build())->build())->build(),
            'paypalRequestId' => $payment->key,
        ]));
        $links = array_column($order['links'] ?? [], 'href', 'rel');

        return ['id' => $order['id'], 'url' => $links['payer-action'] ?? $links['approve'] ?? throw $this->broken('there is no address of the page')];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        $read = fn () => $this->ask(fn (PaypalServerSdkClient $paypal) => $paypal->getOrdersController()->getOrder(['id' => $id]));
        $order = $read();
        if ($order['status'] === 'APPROVED' && $isWanted) {
            $answer = $this->send(fn (PaypalServerSdkClient $paypal) => $paypal->getOrdersController()->captureOrder(['id' => $id, 'paypalRequestId' => "take-{$id}"]));
            $problem = $this->fields($answer)['details'][0] ?? [];
            // it can be taken already, by the message that has come at the same time
            if ($answer->isError() && ($problem['issue'] ?? '') !== 'ORDER_ALREADY_CAPTURED') {
                return $answer->getStatusCode() === 422 ? Result::failed($problem['description'] ?? 'The payment was declined') : throw $this->refused($answer);
            }
            $order = $read();
        }
        $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;
        if ($capture) {
            $paid = fn () => Result::paid($capture['id'], (float) $capture['amount']['value'], $capture['amount']['currency_code'], [
                'PayPal' => $order['payment_source']['paypal']['email_address'] ?? $order['payer']['email_address'] ?? '',
            ]);

            return match ($capture['status']) {
                'COMPLETED', 'PARTIALLY_REFUNDED' => $paid(),
                // what is refunded was paid before
                'REFUNDED' => $paid()->returned(),
                'PENDING' => Result::processing(),
                default => Result::failed('The payment was declined'),
            };
        }

        return $order['status'] === 'VOIDED' ? Result::failed('The payment was canceled') : Result::open();
    }

    /** Only the ID is taken from the message, and PayPal itself is asked about it: a false message changes nothing */
    public function notice(Request $request): ?string
    {
        $event = json_decode($request->getContent(), true);
        $type = is_array($event) && is_string($event['event_type'] ?? null) ? $event['event_type'] : '';
        $id = match (true) {
            str_starts_with($type, 'CHECKOUT.ORDER.') => $event['resource']['id'] ?? null,
            str_starts_with($type, 'PAYMENT.CAPTURE.') => $event['resource']['supplementary_data']['related_ids']['order_id'] ?? null,
            default => null,
        };

        return is_string($id) && preg_match('/^[A-Z0-9]{1,36}$/', $id) ? $id : null;
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        return $this->ask(fn (PaypalServerSdkClient $paypal) => $paypal->getPaymentsController()->refundCapturedPayment([
            'captureId' => $transaction, 'paypalRequestId' => "refund-{$transaction}",
            'body' => RefundRequestBuilder::init()->amount(MoneyBuilder::init($currency, $this->sum($amount, $currency))->build())->build(),
        ]))['id'];
    }

    /** The tests put another one here */
    protected function client(): PaypalServerSdkClient
    {
        return PaypalServerSdkClientBuilder::init()->timeout(20)->environment($this->isTest() ? Environment::SANDBOX : Environment::PRODUCTION)
            ->clientCredentialsAuthCredentials(ClientCredentialsAuthCredentialsBuilder::init($this->setting('client_id'), $this->setting('secret')))->build();
    }

    private function sum(float $amount, string $currency): string
    {
        return number_format($amount, in_array($currency, self::WHOLE, true) ? 0 : 2, '.', '');
    }

    private function ask(\Closure $question): array
    {
        $answer = $this->send($question);

        return $answer->isError() ? throw $this->refused($answer) : $this->fields($answer);
    }

    private function send(\Closure $question): ApiResponse
    {
        if (! class_exists(PaypalServerSdkClientBuilder::class)) {
            throw $this->broken('run "composer require paypal/paypal-server-sdk"');
        }
        try {
            return $question($this->client ??= $this->client());
        } catch (ApiException $e) {
            throw $this->broken($e->getMessage(), $e);
        }
    }

    private function refused(ApiResponse $answer): GatewayException
    {
        $fields = $this->fields($answer);

        return $this->broken("{$answer->getStatusCode()} ".($fields['details'][0]['issue'] ?? $fields['name'] ?? $fields['error'] ?? ''));
    }

    private function fields(ApiResponse $answer): array
    {
        $body = $answer->getBody();

        return json_decode(is_string($body) ? $body : json_encode($body), true) ?: [];
    }
}
