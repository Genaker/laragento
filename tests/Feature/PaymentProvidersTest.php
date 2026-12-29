<?php

namespace Tests\Feature;

use Braintree\ClientTokenGateway;
use Braintree\Exception\Timeout;
use Braintree\Gateway as BraintreeClient;
use Braintree\Result\Error;
use Braintree\Result\Successful;
use Braintree\Transaction;
use Braintree\TransactionGateway;
use Flitt\Configuration;
use Flitt\HttpClient\ClientInterface as FlittClient;
use Illuminate\Http\Request;
use Laragento\Payments\Braintree;
use Laragento\Payments\Flitt;
use Laragento\Payments\Gateway;
use Laragento\Payments\GatewayException;
use Laragento\Payments\Payment;
use Laragento\Payments\PayPal;
use Laragento\Payments\Stripe;
use PaypalServerSdkLib\Controllers\OrdersController;
use PaypalServerSdkLib\Controllers\PaymentsController;
use PaypalServerSdkLib\Http\ApiResponse;
use PaypalServerSdkLib\PaypalServerSdkClient;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface as StripeClient;
use Stripe\HttpClient\CurlClient;
use Tests\TestCase;

/** What we send with the SDKs of the providers, and how their answers are understood. Nothing goes to the network */
class PaymentProvidersTest extends TestCase
{
    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        parent::tearDown();
    }

    public function test_stripe(): void
    {
        $http = $this->stripe();
        $stripe = new Stripe(['secret' => 'sk_test_1', 'webhook_secret' => 'whsec_1']);
        $http->answer = ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/1'];
        $this->assertSame(['id' => 'cs_1', 'url' => 'https://checkout.stripe.com/1'], $stripe->start($this->payment()));
        $sent = $http->params;
        $this->assertSame([3999, 'usd', 'https://shop.example.com/back', 'en'], [$sent['line_items'][0]['price_data']['unit_amount'], $sent['line_items'][0]['price_data']['currency'], $sent['success_url'], $sent['locale']]);
        $stripe->start($this->payment(500, 'JPY'));
        $this->assertSame(500, $http->params['line_items'][0]['price_data']['unit_amount'], 'yens have no cents');

        $session = fn (array $fields) => ['id' => 'cs_1', 'object' => 'checkout.session', 'currency' => 'usd', 'amount_total' => 3999] + $fields;
        $states = [
            'paid' => ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => ['id' => 'pi_1', 'object' => 'payment_intent', 'latest_charge' => [
                'id' => 'ch_1', 'object' => 'charge', 'payment_method_details' => ['card' => ['brand' => 'visa', 'last4' => '4242']]]]],
            'open' => ['status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null],
            'processing' => ['status' => 'complete', 'payment_status' => 'unpaid', 'payment_intent' => ['id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'processing']],
            'failed' => ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null],
        ];
        foreach ($states as $state => $fields) {
            $http->answer = $session($fields);
            $this->assertSame($state, $stripe->check('cs_1')->state);
        }
        $http->answer = $session($states['paid']);
        $paid = $stripe->check('cs_1');
        $this->assertSame(['pi_1', 39.99, 'USD', ['Card' => 'Visa •••• 4242']], [$paid->transaction, $paid->amount, $paid->currency, $paid->details]);

        $http->answer = ['id' => 're_1', 'object' => 'refund'];
        $this->assertSame('re_1', $stripe->refund('pi_1', 39.99, 'USD', 'cs_1'));
        $this->assertSame(['payment_intent' => 'pi_1', 'amount' => 3999], $http->params);

        $body = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_1', 'object' => 'checkout.session']]]);
        $time = time();
        $sign = fn (string $secret) => $this->request($body, ['HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret)]);
        $this->assertSame('cs_1', $stripe->notice($sign('whsec_1')));
        $this->assertRefused(fn () => $stripe->notice($sign('whsec_2')));
        $http->status = 401;
        $http->answer = ['error' => ['message' => 'Invalid API Key']];
        $this->assertRefused(fn () => $stripe->check('cs_1'));
    }

    public function test_paypal(): void
    {
        $answers = [];
        $asked = [];
        $answer = function (string $what) use (&$answers, &$asked) {
            return function (array $sent) use ($what, &$answers, &$asked) {
                $asked[] = [$what, json_decode(json_encode($sent), true)];
                [$status, $body] = array_shift($answers);

                return new ApiResponse(null, $status, null, [], null, json_encode($body));
            };
        };
        $orders = \Mockery::mock(OrdersController::class);
        foreach (['createOrder', 'getOrder', 'captureOrder'] as $method) {
            $orders->shouldReceive($method)->andReturnUsing($answer($method));
        }
        $payments = \Mockery::mock(PaymentsController::class);
        $payments->shouldReceive('refundCapturedPayment')->andReturnUsing($answer('refund'));
        $client = \Mockery::mock(PaypalServerSdkClient::class);
        $client->shouldReceive('getOrdersController')->andReturn($orders);
        $client->shouldReceive('getPaymentsController')->andReturn($payments);
        PayPalWithoutNetwork::$fake = $client;
        $paypal = new PayPalWithoutNetwork(['client_id' => 'a', 'secret' => 'b', 'test' => true]);

        $answers = [[200, ['id' => 'O1', 'links' => [['rel' => 'self', 'href' => 'https://api'], ['rel' => 'payer-action', 'href' => 'https://paypal.com/1']]]]];
        $this->assertSame(['id' => 'O1', 'url' => 'https://paypal.com/1'], $paypal->start($this->payment()));
        $body = $asked[0][1]['body'];
        $this->assertSame(['CAPTURE', '39.99', 'USD', '000000001'], [$body['intent'], $body['purchase_units'][0]['amount']['value'], $body['purchase_units'][0]['amount']['currency_code'], $body['purchase_units'][0]['custom_id']]);
        $this->assertSame('https://shop.example.com/back', $body['payment_source']['paypal']['experience_context']['return_url']);

        $order = fn (string $status, ?string $capture = null) => ['id' => 'O1', 'status' => $status, 'purchase_units' => [
            $capture ? ['payments' => ['captures' => [['id' => 'C1', 'status' => $capture, 'amount' => ['value' => '39.99', 'currency_code' => 'USD']]]]] : [],
        ], 'payer' => ['email_address' => 'anna@example.com']];
        $cases = [
            'open' => [[200, $order('PAYER_ACTION_REQUIRED')]],
            'paid' => [[200, $order('APPROVED')], [201, []], [200, $order('COMPLETED', 'COMPLETED')]],
            'processing' => [[200, $order('COMPLETED', 'PENDING')]],
            'failed' => [[200, $order('APPROVED')], [422, ['details' => [['issue' => 'INSTRUMENT_DECLINED', 'description' => 'The card was declined']]]]],
        ];
        foreach ($cases as $state => $answers) {
            $result = $paypal->check('O1');
            $this->assertSame($state, $result->state);
            $this->assertSame([], $answers, 'every answer was asked for');
        }
        $this->assertSame('The card was declined', $result->reason);
        // the message and the customer have come together
        $answers = [[200, $order('APPROVED')], [422, ['details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]]], [200, $order('COMPLETED', 'COMPLETED')]];
        $result = $paypal->check('O1');
        $this->assertSame(['paid', 'C1', 39.99, ['PayPal' => 'anna@example.com']], [$result->state, $result->transaction, $result->amount, $result->details]);
        // a canceled order takes no money
        $answers = [[200, $order('APPROVED')]];
        $this->assertSame('open', $paypal->check('O1', false)->state);
        $answers = [[401, ['error' => 'invalid_client']]];
        $this->assertRefused(fn () => $paypal->check('O1'));
        $answers = [[201, ['id' => 'R1', 'status' => 'COMPLETED']]];
        $this->assertSame('R1', $paypal->refund('C1', 39.99, 'USD', 'O1'));

        $this->assertSame('O1', $paypal->notice($this->request(json_encode(['event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => ['id' => 'O1']]))));
        $this->assertSame('O1', $paypal->notice($this->request(json_encode(['event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => ['id' => 'C1', 'supplementary_data' => ['related_ids' => ['order_id' => 'O1']]]]))));
        foreach (['', '[]', '{"event_type":["x"]}', '{"event_type":"CHECKOUT.ORDER.APPROVED","resource":{"id":"../1"}}'] as $wrong) {
            $this->assertNull($paypal->notice($this->request($wrong)));
        }
        $this->assertSame([true, false], [$paypal->supports('EUR'), $paypal->supports('UAH')]);
    }

    public function test_flitt(): void
    {
        $http = new class implements FlittClient
        {
            public array $answer = [];

            public array $sent = [];

            public function request($method, $url, $headers, $data)
            {
                $this->sent = json_decode($data, true)['request'] ?? [];

                return json_encode(['response' => $this->answer]);
            }
        };
        $flitt = new Flitt(['merchant' => '1549901', 'secret' => 'test']);
        $sign = function (array $fields): array {
            $values = array_filter($fields, fn ($value) => $value !== '' && $value !== null);
            ksort($values);

            return $fields + ['signature' => sha1(implode('|', ['test', ...array_values($values)]))];
        };
        Configuration::setHttpClient($http);
        $http->answer = ['response_status' => 'success', 'checkout_url' => 'https://pay.flitt.com/1'];
        $this->assertSame(['id' => '000000001-key1', 'url' => 'https://pay.flitt.com/1'], $flitt->start($this->payment()));
        $this->assertSame([3999, 'USD', 'https://shop.example.com/back'], [$http->sent['amount'], $http->sent['currency'], $http->sent['response_url']]);

        $order = fn (string $state) => $sign(['order_id' => '000000001-key1', 'order_status' => $state, 'response_status' => 'success', 'payment_id' => 77, 'amount' => '3999',
            'actual_amount' => '3999', 'currency' => 'USD', 'actual_currency' => 'USD', 'card_type' => 'VISA', 'masked_card' => '444455XXXXXX6666']);
        foreach (['approved' => 'paid', 'created' => 'open', 'processing' => 'processing', 'declined' => 'failed', 'expired' => 'failed'] as $theirs => $ours) {
            $http->answer = $order($theirs);
            $this->assertSame($ours, $flitt->check('000000001-key1')->state);
        }
        $http->answer = $order('approved');
        $paid = $flitt->check('000000001-key1');
        $this->assertSame(['77', 39.99, 'USD', ['Card' => 'VISA 444455XXXXXX6666']], [$paid->transaction, $paid->amount, $paid->currency, $paid->details]);
        $http->answer = ['order_status' => 'approved'] + $order('declined');
        $this->assertRefused(fn () => $flitt->check('000000001-key1'));

        $this->assertSame('000000001-key1', $flitt->notice($this->request(json_encode($order('approved')))));
        $this->assertRefused(fn () => $flitt->notice($this->request(json_encode(['amount' => '1'] + $order('approved')))));
        $this->assertRefused(fn () => $flitt->notice($this->request('')));
        $http->answer = ['response_status' => 'failure', 'error_message' => 'Wrong merchant', 'error_code' => 1];
        $this->assertRefused(fn () => $flitt->start($this->payment()));
    }

    public function test_braintree(): void
    {
        $sale = fn (string $status, array $more = []) => Transaction::factory($more + ['id' => 'b1', 'type' => 'sale', 'status' => $status, 'amount' => '39.99',
            'currencyIsoCode' => 'USD', 'creditCard' => ['cardType' => 'Visa', 'last4' => '1111', 'bin' => '411111', 'expirationMonth' => '12', 'expirationYear' => '2030']]);
        $sent = $found = null;
        $answer = new Successful($sale('submitted_for_settlement'));
        $transactions = \Mockery::mock(TransactionGateway::class);
        $transactions->shouldReceive('sale')->andReturnUsing(function (array $fields) use (&$sent, &$answer) {
            $sent = $fields;

            return $answer;
        });
        $transactions->shouldReceive('search')->andReturnUsing(function () use (&$found) {
            return $found ?? throw new Timeout;
        });
        $transactions->shouldReceive('find')->andReturnUsing(function () use (&$found) {
            return $found[0];
        });
        $transactions->shouldReceive('void')->once()->with('b1')->andReturn(new Successful($sale('voided')));
        $transactions->shouldReceive('refund')->once()->with('b1', '39.99')->andReturn(new Successful($sale('submitted_for_settlement', ['id' => 'b2', 'type' => 'credit'])));
        $tokens = \Mockery::mock(ClientTokenGateway::class);
        $tokens->shouldReceive('generate')->andReturn('token</script>1');
        $client = \Mockery::mock(BraintreeClient::class);
        $client->shouldReceive('transaction')->andReturn($transactions);
        $client->shouldReceive('clientToken')->andReturn($tokens);
        BraintreeWithoutNetwork::$fake = $client;
        $braintree = new BraintreeWithoutNetwork(['merchant' => 'm', 'public_key' => 'a', 'private_key' => 'b', 'test' => true]);

        $this->assertStringContainsString('token\u003C\/script\u003E1', $braintree->form(39.99, 'USD'));
        $paid = $braintree->pay('000000001-key1', 39.99, 'USD', ['nonce' => 'n1']);
        $this->assertSame(['paid', 'b1', 39.99, 'USD', ['Card' => 'Visa •••• 1111']], [$paid->state, $paid->transaction, $paid->amount, $paid->currency, $paid->details]);
        $this->assertSame(['amount' => '39.99', 'orderId' => '000000001-key1', 'paymentMethodNonce' => 'n1', 'options' => ['submitForSettlement' => true]], $sent);
        $answer = new Error(['errors' => [], 'params' => [], 'message' => 'Do Not Honor']);
        $this->assertSame('failed', $braintree->pay('000000001-key1', 39.99, 'USD', ['nonce' => 'n1'])->state);
        $sent = null;
        $this->assertSame(['failed', null], [$braintree->pay('000000001-key1', 39.99, 'USD', ['nonce' => ['x']])->state, $sent]);

        foreach (['settled' => 'paid', 'settling' => 'paid', 'settlement_pending' => 'processing', 'processor_declined' => 'open', 'voided' => 'open'] as $theirs => $ours) {
            $found = [$sale($theirs)];
            $this->assertSame($ours, $braintree->check('000000001-key1')->state);
        }
        $found = [$sale('processor_declined'), $sale('settled'), $sale('gateway_rejected')];
        $this->assertSame('paid', $braintree->check('000000001-key1')->state, 'the second card was paid');
        $found = [$sale('settled', ['type' => 'credit'])];
        $this->assertSame('open', $braintree->check('000000001-key1')->state, 'a refund is not a payment');
        $found = [$sale('something_new')];
        $this->assertRefused(fn () => $braintree->check('000000001-key1'));
        $found = null;
        $this->assertRefused(fn () => $braintree->check('000000001-key1'));

        $found = [$sale('submitted_for_settlement')];
        $this->assertSame('refund-b1', $braintree->refund('b1', 39.99, 'USD', ''));
        $found = [$sale('voided')];
        $this->assertSame('refund-b1', $braintree->refund('b1', 39.99, 'USD', ''), 'not twice');
        $found = [$sale('settled')];
        $this->assertSame('b2', $braintree->refund('b1', 39.99, 'USD', ''));
        $found = [$sale('settled', ['refundIds' => ['b2']])];
        $this->assertSame('b2', $braintree->refund('b1', 39.99, 'USD', ''), 'not twice');

        $this->assertSame([true, false], [$braintree->supports('USD'), $braintree->supports('EUR')]);
        $two = new BraintreeWithoutNetwork(['accounts' => ['USD' => 'shop_usd', 'EUR' => 'shop_eur']]);
        $answer = new Successful($sale('submitted_for_settlement'));
        $two->pay('1-1', 5, 'EUR', ['nonce' => 'n1']);
        $this->assertSame([true, 'shop_eur'], [$two->supports('EUR'), $sent['merchantAccountId']]);
    }

    // inside

    private function payment(float $amount = 39.99, string $currency = 'USD'): Payment
    {
        return new Payment('000000001', 'key1', $amount, $currency, 'anna@example.com', 'en_US', 'Our shop', time() + 3600,
            'https://shop.example.com/back', 'https://shop.example.com/cart', 'https://shop.example.com/notify');
    }

    private function request(string $body, array $server = []): Request
    {
        return Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'] + $server, content: $body);
    }

    private function assertRefused(\Closure $what): void
    {
        try {
            $what();
        } catch (GatewayException $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }
        $this->fail('It is not refused');
    }

    private function stripe(): StripeClient
    {
        ApiRequestor::setHttpClient($http = new class implements StripeClient
        {
            public array $answer = [];

            public array $params = [];

            public int $status = 200;

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->params = $params;

                return [json_encode($this->answer), $this->status, []];
            }
        });

        return $http;
    }
}

class PayPalWithoutNetwork extends PayPal
{
    public static PaypalServerSdkClient $fake;

    protected function client(): PaypalServerSdkClient
    {
        return self::$fake;
    }
}

class BraintreeWithoutNetwork extends Braintree
{
    public static BraintreeClient $fake;

    protected function client(): BraintreeClient
    {
        return self::$fake;
    }
}
