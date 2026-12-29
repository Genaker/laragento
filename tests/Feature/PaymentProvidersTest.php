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
use Laragento\Payments\AuthorizeNet;
use Laragento\Payments\Braintree;
use Laragento\Payments\Flitt;
use Laragento\Payments\Gateway;
use Laragento\Payments\GatewayException;
use Laragento\Payments\Payment;
use Laragento\Payments\PayPal;
use Laragento\Payments\Square;
use Laragento\Payments\Stripe;
use Laragento\Payments\WayForPay;
use net\authorize\api\contract\v1\ANetApiRequestType;
use net\authorize\api\contract\v1\ANetApiResponseType;
use PaypalServerSdkLib\Controllers\OrdersController;
use PaypalServerSdkLib\Controllers\PaymentsController;
use PaypalServerSdkLib\Http\ApiResponse;
use PaypalServerSdkLib\PaypalServerSdkClient;
use Psr\Http\Client\ClientInterface as HttpClient;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Square\SquareClient;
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

    public function test_wayforpay(): void
    {
        $way = new WayForPayWithoutNetwork(['merchant' => 'shop', 'secret' => 'key']);
        $id = '000000001-key1';
        $sign = fn (array $fields) => hash_hmac('md5', implode(';', $fields), 'key');
        $way->answers = [['url' => 'https://secure.wayforpay.com/page?vkh=1']];
        $this->assertSame(['id' => $id, 'url' => 'https://secure.wayforpay.com/page?vkh=1'], $way->start($this->payment()));
        [$url, $sent, $isJson] = $way->sent[0];
        $this->assertSame(['https://secure.wayforpay.com/pay?behavior=offline', false], [$url, $isJson]);
        $this->assertSame([39.99, 'USD', 'SALE', 'EN', 'shop.example.com', 'https://shop.example.com/back', 'https://shop.example.com/notify', 'anna@example.com'], [$sent['amount'], $sent['currency'],
            $sent['merchantTransactionType'], $sent['language'], $sent['merchantDomainName'], $sent['returnUrl'], $sent['serviceUrl'], $sent['clientEmail']]);
        $this->assertSame($sign(['shop', 'shop.example.com', $id, $sent['orderDate'], '39.99', 'USD', 'Our shop: 000000001', 1, '39.99']), $sent['merchantSignature']);
        $this->assertEqualsWithDelta(3600, $sent['orderLifetime'], 5);
        $way->answers = [['reason' => 'Invalid signature', 'reasonCode' => 1113], []];
        $this->assertRefused(fn () => $way->start($this->payment()));
        $this->assertRefused(fn () => $way->start($this->payment()));

        $order = function (string $state, array $more = []) use ($id, $sign): array {
            $fields = $more + ['merchantAccount' => 'shop', 'orderReference' => $id, 'amount' => 39.99, 'currency' => 'USD', 'authCode' => '541963', 'cardPan' => '41****1111',
                'transactionStatus' => $state, 'reasonCode' => 1100, 'reason' => 'Ok', 'cardType' => 'Visa', 'createdDate' => 1798518796, 'processingDate' => 1798518807];
            $signed = array_map(fn ($name) => $fields[$name], ['merchantAccount', 'orderReference', 'amount', 'currency', 'authCode', 'cardPan', 'transactionStatus', 'reasonCode']);

            return $fields + ['merchantSignature' => $sign($signed)];
        };
        $states = ['Approved' => 'paid', 'Refunded' => 'paid', 'Voided' => 'paid', 'RefundInProcessing' => 'paid', 'InProcessing' => 'processing', 'Pending' => 'processing',
            'WaitingAuthComplete' => 'processing', 'Declined' => 'failed', 'Expired' => 'failed'];
        foreach ($states as $theirs => $ours) {
            $way->answers = [$order($theirs)];
            $this->assertSame($ours, $way->check($id)->state, $theirs);
        }
        $way->answers = [$order('Approved')];
        $paid = $way->check($id);
        $this->assertSame([$id, 39.99, 'USD', ['Card' => 'Visa 41****1111']], [$paid->transaction, $paid->amount, $paid->currency, $paid->details]);
        $way->answers = [$order('InProcessing', ['cardPan' => ''])];
        $this->assertSame('open', $way->check($id)->state, 'nobody has given a card');
        $way->answers = [$order('Declined', ['reasonCode' => 1127, 'reason' => 'Order Not Found', 'amount' => '', 'createdDate' => '', 'processingDate' => ''])];
        $this->assertSame('open', $way->check($id)->state, 'the page was never opened');
        $way->answers = [['transactionStatus' => 'Approved'] + $order('Declined'), [], $order('Something')];
        $this->assertRefused(fn () => $way->check($id));
        $this->assertRefused(fn () => $way->check($id));
        $this->assertRefused(fn () => $way->check($id));

        $message = $this->request(json_encode($order('Approved')));
        $this->assertSame($id, $way->notice($message));
        $answer = $way->answer($message);
        $this->assertSame([$id, 'accept', $sign([$id, 'accept', $answer['time']])], [$answer['orderReference'], $answer['status'], $answer['signature']]);
        $this->assertRefused(fn () => $way->notice($this->request(json_encode(['amount' => 1] + $order('Approved')))));
        $this->assertRefused(fn () => $way->notice($this->request('')));

        $refund = fn (string $state) => ['merchantAccount' => 'shop', 'orderReference' => $id, 'transactionStatus' => $state, 'reasonCode' => 1100, 'reason' => 'Ok',
            'merchantSignature' => $sign(['shop', $id, $state, 1100])];
        $way->sent = [];
        $way->answers = [$order('Approved'), $refund('refunded')];
        $this->assertSame("refund-{$id}", $way->refund($id, 39.99, 'USD', $id));
        $this->assertSame(['CHECK_STATUS', 'REFUND'], array_column(array_column($way->sent, 1), 'transactionType'));
        $this->assertSame([39.99, 'USD', $sign(['shop', $id, '39.99', 'USD'])], [$way->sent[1][1]['amount'], $way->sent[1][1]['currency'], $way->sent[1][1]['merchantSignature']]);
        $way->answers = [$order('Refunded')];
        $this->assertSame("refund-{$id}", $way->refund($id, 39.99, 'USD', $id), 'it is given back only once');
        $this->assertCount(3, $way->sent);
        $way->answers = [$order('Approved'), $refund('Declined')];
        $this->assertRefused(fn () => $way->refund($id, 39.99, 'USD', $id));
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

    public function test_square(): void
    {
        $http = new class implements HttpClient
        {
            public array $answers = [];

            public array $sent = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = [$request->getMethod().' '.$request->getUri()->getPath(), json_decode((string) $request->getBody(), true)];
                $answer = array_shift($this->answers);

                return new \GuzzleHttp\Psr7\Response(isset($answer['errors']) ? 400 : 200, ['Content-Type' => 'application/json'], json_encode($answer));
            }
        };
        SquareWithoutNetwork::$http = $http;
        $square = new SquareWithoutNetwork(['token' => 't', 'webhook_secret' => 'w', 'test' => true]);
        $http->answers = [['location' => ['id' => 'L1']], ['payment_link' => ['id' => 'P1', 'version' => 1, 'order_id' => 'O1', 'url' => 'https://square.link/1']]];
        $this->assertSame(['id' => 'O1', 'url' => 'https://square.link/1'], $square->start($this->payment()));
        [$address, $sent] = $http->sent[1];
        $this->assertSame(['POST /v2/online-checkout/payment-links', 'key1', 'L1', '000000001', 3999, 'USD', 'https://shop.example.com/back'], [$address, $sent['idempotency_key'], $sent['order']['location_id'],
            $sent['order']['reference_id'], $sent['order']['line_items'][0]['base_price_money']['amount'], $sent['order']['line_items'][0]['base_price_money']['currency'], $sent['checkout_options']['redirect_url']]);
        $this->assertStringNotContainsString('anna@example.com', json_encode($sent), 'a wrong e-mail would refuse the payment');
        $yen = new SquareWithoutNetwork(['token' => 't', 'location' => 'L2', 'currencies' => ['JPY']]);
        $http->answers = [['payment_link' => ['id' => 'P1', 'version' => 1, 'order_id' => 'O1', 'url' => 'https://square.link/1']]];
        $yen->start($this->payment(500, 'JPY'));
        $this->assertSame([500, 'L2'], [end($http->sent)[1]['order']['line_items'][0]['base_price_money']['amount'], end($http->sent)[1]['order']['location_id']]);
        $this->assertSame([true, false, true], [$square->supports('USD'), $square->supports('EUR'), $yen->supports('JPY')]);

        $order = fn (string $state, int $tenders = 0) => ['order' => ['id' => 'O1', 'location_id' => 'L1', 'state' => $state, 'version' => 3, 'fulfillments' => [['uid' => 'F1', 'state' => 'PROPOSED']],
            'tenders' => array_fill(0, $tenders, ['id' => 'T1', 'type' => 'CARD', 'payment_id' => 'T1'])]];
        $payment = fn (string $status) => ['payment' => ['id' => 'T1', 'status' => $status, 'amount_money' => ['amount' => 3999, 'currency' => 'USD'], 'card_details' => ['card' => ['card_brand' => 'VISA', 'last_4' => '1111']]]];
        foreach (['COMPLETED' => 'paid', 'APPROVED' => 'processing', 'PENDING' => 'processing', 'FAILED' => 'open'] as $theirs => $ours) {
            $http->answers = [$order('OPEN', 1), $payment($theirs)];
            $this->assertSame($ours, $square->check('O1')->state);
        }
        $http->answers = [$order('OPEN', 2), $payment('FAILED'), $payment('COMPLETED')];
        $paid = $square->check('O1');
        $this->assertSame(['paid', 'T1', 39.99, 'USD', ['Card' => 'VISA •••• 1111']], [$paid->state, $paid->transaction, $paid->amount, $paid->currency, $paid->details]);
        foreach (['OPEN' => 'open', 'CANCELED' => 'failed'] as $theirs => $ours) {
            $http->answers = [$order($theirs)];
            $this->assertSame($ours, $square->check('O1')->state);
        }
        $http->answers = [$order('OPEN', 1), $payment('SOMETHING_NEW')];
        $this->assertRefused(fn () => $square->check('O1'));
        $http->answers = [['errors' => [['category' => 'API_ERROR', 'code' => 'BAD_REQUEST', 'detail' => 'Wrong']]]];
        $this->assertRefused(fn () => $square->check('O1'));

        $http->answers = [$order('OPEN'), $order('CANCELED')];
        $square->close('O1');
        $this->assertSame(['CANCELED', 3, [['uid' => 'F1', 'state' => 'CANCELED']]], [end($http->sent)[1]['order']['state'], end($http->sent)[1]['order']['version'], end($http->sent)[1]['order']['fulfillments']]);
        $refund = fn (string $status) => ['refund' => ['id' => 'R1', 'status' => $status, 'amount_money' => ['amount' => 3999, 'currency' => 'USD']]];
        $http->answers = [$refund('PENDING')];
        $this->assertSame('R1', $square->refund('T1', 39.99, 'USD', 'O1'));
        $this->assertSame(['T1', 3999], [end($http->sent)[1]['payment_id'], end($http->sent)[1]['amount_money']['amount']]);
        $http->answers = [$refund('REJECTED')];
        $this->assertRefused(fn () => $square->refund('T1', 39.99, 'USD', 'O1'));

        $body = json_encode(['type' => 'payment.updated', 'data' => ['object' => ['payment' => ['id' => 'T1', 'order_id' => 'O1']]]]);
        $sign = fn (string $secret, string $text) => $this->request($text, ['HTTP_X_SQUARE_HMACSHA256_SIGNATURE' => base64_encode(hash_hmac('sha256', 'http://localhost'.$body, $secret, true))]);
        $this->assertSame('O1', $square->notice($sign('w', $body)));
        $this->assertRefused(fn () => $square->notice($sign('x', $body)));
        $this->assertRefused(fn () => $square->notice($sign('w', $body.' ')));
        $this->assertRefused(fn () => $square->notice($sign('w', '')));
    }

    public function test_authorizenet(): void
    {
        $fake = new AuthorizeNetWithoutNetwork(['login' => 'l', 'key' => 'k', 'test' => true]);
        $fake->answers = [['publicClientKey' => 'public"1']];
        $this->assertStringContainsString('data-clientKey="public&quot;1"', $fake->form(39.99, 'USD'));

        $id = '000000001-0123456789abcdef';
        $said = fn (string $code, array $more = []) => ['transactionResponse' => ['responseCode' => $code, 'transId' => 'a1', 'accountType' => 'Visa', 'accountNumber' => 'XXXX1111'] + $more];
        $refused = ['messages' => ['resultCode' => 'Error', 'message' => [['code' => 'E00027', 'text' => 'The transaction was unsuccessful.']]]];
        $fake->answers = [$said('1')];
        $paid = $fake->pay($id, 39.99, 'USD', ['nonce' => 'n1', 'ip' => '203.0.113.9']);
        $this->assertSame(['paid', 'a1', 39.99, 'USD', ['Card' => 'Visa •••• 1111']], [$paid->state, $paid->transaction, $paid->amount, $paid->currency, $paid->details]);
        $sent = end($fake->sent)['transactionRequest'];
        $this->assertSame(['39.99', 'USD', 'n1', '000000001-0123456789', $id], [$sent['amount'], $sent['currencyCode'], $sent['payment']['opaqueData']['dataValue'], $sent['order']['invoiceNumber'], $sent['order']['description']]);
        $this->assertSame('203.0.113.9', $sent['customerIP']);
        $fake->answers = [$said('1')];
        $fake->pay($id, 39.99, 'USD', ['nonce' => 'n1', 'ip' => '2001:db8::1']);
        $this->assertArrayNotHasKey('customerIP', array_filter(end($fake->sent)['transactionRequest']), 'it knows only short addresses');
        $this->assertSame(['settingName' => 'duplicateWindow', 'settingValue' => '28800'], $sent['transactionSettings']['setting'][0] ?? $sent['transactionSettings'][0]);
        $fake->answers = [$refused + $said('2'), $said('4'), $refused + $said('3', ['errors' => [['errorCode' => '8', 'errorText' => 'The card has expired.']]])];
        $this->assertSame(['failed', 'processing', 'failed'], array_map(fn () => $fake->pay($id, 39.99, 'USD', ['nonce' => 'n1'])->state, [1, 2, 3]));
        $fake->answers = [$refused + $said('3', ['errors' => [['errorCode' => '11', 'errorText' => 'A duplicate transaction has been submitted.']]])];
        $this->assertRefused(fn () => $fake->pay($id, 39.99, 'USD', ['nonce' => 'n1']));
        $error = fn (string $code) => ['messages' => ['resultCode' => 'Error', 'message' => [['code' => $code, 'text' => 'Wrong']]]];
        $fake->answers = [$error('E00114')];
        $this->assertSame('failed', $fake->pay($id, 39.99, 'USD', ['nonce' => 'old'])->state);
        $fake->answers = [$error('E00007')];
        $this->assertRefused(fn () => $fake->pay($id, 39.99, 'USD', ['nonce' => 'n1']));
        $this->assertSame('failed', $fake->pay($id, 39.99, 'USD', [])->state, 'nothing is sent without a card');

        $one = fn (string $status, string $invoice = '000000001-0123456789') => ['transId' => 'a1', 'transactionStatus' => $status, 'invoiceNumber' => $invoice, 'settleAmount' => 39.99, 'accountType' => 'Visa', 'accountNumber' => 'XXXX1111'];
        foreach (['capturedPendingSettlement' => 'paid', 'FDSPendingReview' => 'processing', 'declined' => 'open', 'voided' => 'open', 'refundPendingSettlement' => 'open'] as $theirs => $ours) {
            $fake->answers = [['transactions' => [$one($theirs)]]];
            $this->assertSame($ours, $fake->check($id)->state, $theirs);
        }
        $fake->answers = [['transactions' => [$one('capturedPendingSettlement', '000000002-0123456789'), $one('declined'), $one('capturedPendingSettlement')]]];
        $this->assertSame(['paid', 39.99, 'USD'], [($result = $fake->check($id))->state, $result->amount, $result->currency]);
        $fake->answers = [['transactions' => [$one('capturedPendingSettlement', '000000002-0123456789')]]];
        $this->assertSame('open', $fake->check($id)->state, 'another order');
        $fake->answers = [['transactions' => []], ['batchList' => [['batchId' => '7']]], ['transactions' => [$one('settledSuccessfully')]]];
        $this->assertSame('paid', $fake->check($id, false)->state, 'the bank has taken it before the order was canceled');
        $fake->answers = [['transactions' => [$one('somethingNew')]]];
        $this->assertRefused(fn () => $fake->check($id));

        $payment = fn (string $status) => ['transaction' => ['transId' => 'a1', 'transactionStatus' => $status, 'payment' => ['creditCard' => ['cardNumber' => 'XXXX1111', 'expirationDate' => 'XXXX']]]];
        $refund = function (array ...$answers) use ($fake, $id) {
            [$fake->answers, $fake->sent] = [$answers, []];

            return [$fake->refund('a1', 39.99, 'USD', $id), $fake->sent[1]['transactionRequest']['transactionType'] ?? null];
        };
        $this->assertSame(['refund-a1', 'voidTransaction'], $refund($payment('capturedPendingSettlement'), $said('1')));
        $this->assertSame(['refund-a1', null], $refund($payment('voided')), 'not twice');
        $this->assertSame(['a2', 'refundTransaction'], $refund($payment('settledSuccessfully'), ['transactionResponse' => ['responseCode' => '1', 'transId' => 'a2']]));
        $this->assertSame(['1111', '39.99'], [$fake->sent[1]['transactionRequest']['payment']['creditCard']['cardNumber'], $fake->sent[1]['transactionRequest']['amount']]);
        $this->assertRefused(fn () => $refund($payment('settledSuccessfully'), $refused + $said('3')));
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

class WayForPayWithoutNetwork extends WayForPay
{
    public array $answers = [];

    public array $sent = [];

    protected function send(string $url, array $fields, bool $isJson): array
    {
        $this->sent[] = [$url, $fields, $isJson];

        return array_shift($this->answers);
    }
}

class AuthorizeNetWithoutNetwork extends AuthorizeNet
{
    public array $answers = [];

    public array $sent = [];

    protected function send(ANetApiRequestType $request, string $controller): ?ANetApiResponseType
    {
        $this->sent[] = json_decode(json_encode($request), true);
        $type = str_replace(['controller', 'Controller'], ['contract\\v1', 'Response'], $controller);
        ($answer = new $type)->set(array_shift($this->answers) + ['messages' => ['resultCode' => 'Ok', 'message' => [['code' => 'I00001', 'text' => 'Successful.']]]]);

        return $answer;
    }
}

class SquareWithoutNetwork extends Square
{
    public static HttpClient $http;

    protected function client(): SquareClient
    {
        return new SquareClient('t', options: ['client' => self::$http, 'maxRetries' => 0]);
    }
}
