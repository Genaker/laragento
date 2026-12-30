<?php

namespace Laragento\Payments;

use anlutro\cURL\cURL;
use anlutro\cURL\Request as CurlRequest;
use Illuminate\Http\Request;
use WayForPay\SDK\Collection\ProductCollection;
use WayForPay\SDK\Contract\RequestInterface;
use WayForPay\SDK\Contract\RequestTransformerInterface;
use WayForPay\SDK\Credential\AccountSecretCredential;
use WayForPay\SDK\Domain\Client;
use WayForPay\SDK\Domain\Product;
use WayForPay\SDK\Domain\Reason;
use WayForPay\SDK\Domain\TransactionBase as Status;
use WayForPay\SDK\Handler\ServiceUrlHandler;
use WayForPay\SDK\Request\ApiRequest;
use WayForPay\SDK\Response\ServiceResponse;
use WayForPay\SDK\Wizard\CheckWizard;
use WayForPay\SDK\Wizard\PurchaseWizard;
use WayForPay\SDK\Wizard\RefundWizard;

/**
 * Cards with WayForPay and its own SDK: composer require wayforpay/php-sdk. Settings: merchant, secret, and domain when the store is
 * registered there with another one than it has.
 *
 * It has a public account for tests, nobody has to register: merchant "test_merch_n1", secret "flk3409refn54t54t*FNJRET". Its page is the
 * real one, but it declines every card: a payment that succeeds needs your own account.
 */
class WayForPay extends Gateway
{
    private const LANGUAGES = ['ru', 'en', 'de', 'es', 'it', 'pl', 'fr', 'ro', 'lv', 'sk', 'cs'];

    private const REFUNDED = [Status::STATUS_REFUNDED, Status::STATUS_VOIDED, Status::STATUS_REFUND_IN_PROCESSING];

    public function code(): string
    {
        return 'wayforpay';
    }

    protected function needs(): array
    {
        return ['merchant', 'secret'];
    }

    public function start(Payment $payment): array
    {
        // it wants a new ID for every attempt, and it is our ID of the payment too
        $id = "{$payment->number}-{$payment->key}";
        $language = $payment->language();
        $answer = $this->ask(function () use ($payment, $id, $language) {
            $form = PurchaseWizard::get($this->account())
                ->setOrderReference($id)->setOrderDate(new \DateTime)->setAmount($payment->amount)->setCurrency($payment->currency)
                ->setProducts(new ProductCollection([new Product($payment->about(), $payment->amount, 1)]))
                ->setMerchantDomainName($this->setting('domain') ?: parse_url($payment->back, PHP_URL_HOST))
                // take the money at once, whatever the account does by itself
                ->setMerchantTransactionType('SALE')
                ->setClient(new Client(null, null, $payment->email))
                ->setLanguage($language === 'uk' ? 'UA' : (in_array($language, self::LANGUAGES, true) ? strtoupper($language) : 'EN'))
                ->setOrderLifetime(max(60, $payment->until - time()))
                ->setReturnUrl($payment->back)->setServiceUrl((string) $payment->notify)
                ->getForm();

            // the form of the SDK is for a browser, and with this word it answers with the address of the page
            return $this->send($form->getEndpoint()->getUrl().'?behavior=offline', array_filter($form->getData()), false);
        });

        return ['id' => $id, 'url' => ($answer['url'] ?? '') ?: throw $this->broken($answer['reason'] ?? 'there is no address of the page')];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        $order = $this->order($id);
        $reason = $order->getReason();
        if ($reason->getCode() === Reason::CODE_ORDER_NOT_FOUND) {
            return Result::open();
        }

        $paid = fn () => Result::paid($id, $order->getAmount(), $order->getCurrency(), ['Card' => trim("{$order->getCardType()} {$order->getCardPan()}")]);

        return match ($order->getStatus()) {
            Status::STATUS_APPROVED => $paid(),
            // what is given back was paid before
            Status::STATUS_REFUNDED, Status::STATUS_VOIDED, Status::STATUS_REFUND_IN_PROCESSING => $paid()->returned(),
            // the same word before the customer has given a card, and while the bank thinks about it
            Status::STATUS_CREATED, Status::STATUS_IN_PROCESSING => $order->getCardPan() === '' ? Result::open() : Result::processing(),
            Status::STATUS_PENDING, Status::STATUS_WAIT_AUTH_COMPLETE => Result::processing(),
            Status::STATUS_DECLINED => Result::failed($reason->getMessage() ?: 'The payment was declined'),
            Status::STATUS_EXPIRED => Result::failed('The time for the payment is over'),
            default => throw $this->broken('an unknown state of the payment'),
        };
    }

    public function notice(Request $request): ?string
    {
        return $this->message($request)->getTransaction()->getOrderReference();
    }

    /** It repeats the message for four days until it gets this, signed */
    public function answer(Request $request): mixed
    {
        return json_decode((new ServiceUrlHandler($this->account()))->getSuccessResponse($this->message($request)->getTransaction()), true);
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        // the answer to the last attempt could be lost
        if (! in_array($this->order($id)->getStatus(), self::REFUNDED, true)) {
            $answer = $this->call(RefundWizard::get(...), fn (RefundWizard $wizard) => $wizard
                ->setOrderReference($id)->setAmount($amount)->setCurrency($currency)->setComment('Refund'));
            // it writes "refunded" too
            if (! in_array(strtolower((string) $answer->getTransactionStatus()), array_map(strtolower(...), self::REFUNDED), true)) {
                throw $this->broken('the refund is refused: '.$answer->getReason()->getMessage());
            }
        }

        return "refund-{$transaction}";
    }

    /** One question to the provider; $isJson: its API wants JSON, its page wants a form */
    protected function send(string $url, array $fields, bool $isJson): array
    {
        $curl = new cURL;
        $request = $curl->newRequest('POST', $url, $fields, $isJson ? CurlRequest::ENCODING_JSON : CurlRequest::ENCODING_QUERY)
            ->setOption(CURLOPT_CONNECTTIMEOUT, 10)->setOption(CURLOPT_TIMEOUT, 30);

        return json_decode((string) $curl->sendRequest($request)->body, true) ?: [];
    }

    private function order(string $id): object
    {
        return $this->call(CheckWizard::get(...), fn (CheckWizard $wizard) => $wizard->setOrderReference($id))->getOrder();
    }

    /** The SDK signs the question and checks the signature of the answer; its own way to the network waits for ever */
    private function call(\Closure $wizard, \Closure $fill): object
    {
        return $this->ask(function () use ($wizard, $fill) {
            /** @var ApiRequest $request */
            $request = $fill($wizard($this->account()))->getRequest();

            return $request->setTransformer(new class($this->send(...)) implements RequestTransformerInterface
            {
                public function __construct(private \Closure $send) {}

                public function transform(RequestInterface $transactionRequest)
                {
                    $fields = array_filter($transactionRequest->getTransactionData());

                    return $transactionRequest->getResponse(($this->send)($transactionRequest->getEndpoint()->getUrl(), $fields, true));
                }
            })->send();
        });
    }

    /** The signature is checked here */
    private function message(Request $request): ServiceResponse
    {
        $fields = json_decode($request->getContent(), true) ?: $request->post();

        return $this->ask(fn () => (new ServiceUrlHandler($this->account()))->parseRequestFromArray((array) $fields));
    }

    private function account(): AccountSecretCredential
    {
        return new AccountSecretCredential((string) $this->setting('merchant'), (string) $this->setting('secret'));
    }

    private function ask(\Closure $question): mixed
    {
        if (! class_exists(PurchaseWizard::class)) {
            throw $this->broken('run "composer require wayforpay/php-sdk"');
        }
        try {
            return $question();
        } catch (GatewayException $e) {
            throw $e;
        } catch (\Exception $e) {
            // the SDK writes the signature that it has expected into the message: that must not come into the log
            throw $this->broken($e::class.': '.preg_replace('/[A-Za-z0-9+\/=]{24,}/', '***', $e->getMessage()));
        }
    }
}
