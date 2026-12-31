<?php

namespace Laragento\Payments;

use Illuminate\Http\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Square\Checkout\PaymentLinks\Requests\CreatePaymentLinkRequest;
use Square\Environments;
use Square\Exceptions\SquareApiException;
use Square\Exceptions\SquareException;
use Square\Locations\Requests\GetLocationsRequest;
use Square\Orders\Requests\GetOrdersRequest;
use Square\Orders\Requests\UpdateOrderRequest;
use Square\Payments\Requests\GetPaymentsRequest;
use Square\Refunds\Requests\RefundPaymentRequest;
use Square\SquareClient;
use Square\Types\CheckoutOptions;
use Square\Types\Fulfillment;
use Square\Types\Money;
use Square\Types\Order;
use Square\Types\OrderLineItem;
use Square\Utils\WebhooksHelper;

/**
 * Cards, Apple Pay, Google Pay and Cash App on the page of Square (a payment link). Needs composer require square/square.
 * Settings: token, webhook_secret, location when it is not the main one, and test for the sandbox.
 *
 * Square takes only the currency of the country of the shop: 'currencies' => ['CAD'], without it USD.
 * Messages (Developer Console > Webhooks): payment.updated. Its page has no link back without a payment.
 */
class Square extends Gateway
{
    protected const WHOLE = ['JPY'];

    private ?SquareClient $client = null;

    public function code(): string
    {
        return 'square';
    }

    protected function needs(): array
    {
        return ['token'];
    }

    public function supports(string $currency): bool
    {
        return in_array($currency, $this->setting('currencies', []) ?: ['USD'], true);
    }

    public function start(Payment $payment): array
    {
        $link = $this->ask(fn (SquareClient $square) => $square->checkout->paymentLinks->create(new CreatePaymentLinkRequest([
            'idempotencyKey' => $payment->key,
            'order' => new Order([
                'locationId' => $this->location($square), 'referenceId' => $payment->number,
                // one line: the discounts and the taxes are counted already
                'lineItems' => [new OrderLineItem(['name' => $payment->about(), 'quantity' => '1', 'basePriceMoney' => $this->money($payment->amount, $payment->currency)])],
            ]),
            'checkoutOptions' => new CheckoutOptions(['redirectUrl' => $payment->back, 'askForShippingAddress' => false, 'allowTipping' => false]),
            'paymentNote' => $payment->about(),
        ])))->getPaymentLink();

        // the e-mail is not sent: Square refuses the whole payment when it does not like it
        return ['id' => (string) $link?->getOrderId(), 'url' => $link?->getUrl() ?: throw $this->broken('there is no address of the page')];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        $order = $this->order($id);
        $results = [];
        foreach ($order->getTenders() ?? [] as $tender) {
            $payment = $this->ask(fn (SquareClient $square) => $square->payments->get(new GetPaymentsRequest(['paymentId' => $tender->getPaymentId() ?? $tender->getId()])))->getPayment();
            $money = $payment->getAmountMoney();
            $card = $payment->getCardDetails()?->getCard();
            $result = match ($payment->getStatus()) {
                'COMPLETED' => Result::paid($payment->getId(), $money->getAmount() / $this->coins($money->getCurrency()), $money->getCurrency(), [
                    'Card' => $card ? "{$card->getCardBrand()} •••• {$card->getLast4()}" : '',
                ]),
                'APPROVED', 'PENDING' => Result::processing(),
                'CANCELED', 'FAILED' => Result::open(),
                default => throw $this->broken("an unknown state of the payment: {$payment->getStatus()}"),
            };
            $results[$result->state] ??= $result;
        }

        return $results[Result::PAID] ?? $results[Result::PROCESSING]
            ?? ($order->getState() === 'CANCELED' ? Result::failed('The payment was canceled') : Result::open());
    }

    /** The page of a canceled order takes no money */
    public function close(string $id): void
    {
        $order = $this->order($id);
        $this->ask(fn (SquareClient $square) => $square->orders->update(new UpdateOrderRequest([
            'orderId' => $id, 'order' => new Order([
                'locationId' => $order->getLocationId(), 'state' => 'CANCELED', 'version' => $order->getVersion(),
                // Square adds a delivery to every order, and it has to be canceled too
                'fulfillments' => array_map(fn (Fulfillment $one) => new Fulfillment(['uid' => $one->getUid(), 'state' => 'CANCELED']), $order->getFulfillments() ?? []) ?: null,
            ]),
        ])));
    }

    public function notice(Request $request): ?string
    {
        $secret = (string) $this->setting('webhook_secret') ?: throw $this->broken('webhook_secret is not in the settings');
        if (! class_exists(WebhooksHelper::class)) {
            throw $this->broken('run "composer require square/square"');
        }
        // the address is signed too, as it is written in the panel of Square
        $address = (string) $this->setting('webhook_url') ?: $request->url();
        if (! WebhooksHelper::verifySignature($request->getContent(), (string) $request->header('x-square-hmacsha256-signature'), $secret, $address)) {
            throw $this->broken('the message is not from Square');
        }
        $id = $request->json('data.object.payment.order_id');

        return is_string($id) ? $id : null;
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        $refund = $this->ask(fn (SquareClient $square) => $square->refunds->refundPayment(new RefundPaymentRequest([
            // up to 45 letters
            'idempotencyKey' => 'refund-'.md5($transaction), 'paymentId' => $transaction, 'amountMoney' => $this->money($amount, $currency),
        ])))->getRefund();
        if (! in_array($refund?->getStatus(), ['PENDING', 'COMPLETED'], true)) {
            throw $this->broken('the refund is '.strtolower($refund?->getStatus() ?? 'refused'));
        }

        return $refund->getId();
    }

    /** The tests put another one here */
    protected function client(): SquareClient
    {
        return new SquareClient((string) $this->setting('token'), options: ['baseUrl' => ($this->isTest() ? Environments::Sandbox : Environments::Production)->value]);
    }

    private function order(string $id): Order
    {
        return $this->ask(fn (SquareClient $square) => $square->orders->get(new GetOrdersRequest(['orderId' => $id])))->getOrder() ?? throw $this->broken('there is no such payment');
    }

    private function location(SquareClient $square): string
    {
        return (string) $this->setting('location') ?: (string) $square->locations->get(new GetLocationsRequest(['locationId' => 'main']))->getLocation()?->getId();
    }

    private function money(float $amount, string $currency): Money
    {
        return new Money(['amount' => (int) round($amount * $this->coins($currency)), 'currency' => $currency]);
    }

    private function coins(string $currency): int
    {
        return in_array($currency, self::WHOLE, true) ? 1 : 100;
    }

    private function ask(\Closure $question): mixed
    {
        if (! class_exists(SquareClient::class)) {
            throw $this->broken('run "composer require square/square"');
        }
        try {
            return $question($this->client ??= $this->client());
        } catch (SquareApiException $e) {
            $error = $e->getErrors()[0] ?? null;
            throw $this->broken(trim("{$e->getStatusCode()} {$error?->getCode()} {$error?->getDetail()}"), $e);
        } catch (SquareException|ClientExceptionInterface $e) {
            throw $this->broken(strtok($e->getMessage(), "\n") ?: 'no answer', $e);
        }
    }
}
