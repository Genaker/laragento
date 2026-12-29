<?php

namespace Laragento\Payments;

use net\authorize\api\constants\ANetEnvironment;
use net\authorize\api\contract\v1 as Api;
use net\authorize\api\controller;

/**
 * Cards with Authorize.Net and its own SDK: composer require authorizenet/authorizenet. Settings: login, key (Transaction Key), and test for
 * the sandbox. The form for the card is its Accept, in a window over our page; it works only on a page with https.
 *
 * An account of Authorize.Net has one currency: 'currencies' => ['CAD'], without it USD.
 */
class AuthorizeNet extends FormGateway
{
    private const PAID = ['capturedPendingSettlement', 'settledSuccessfully'];

    /** a filter of Authorize.Net or the merchant has to look at it */
    private const WAITS = ['authorizedPendingCapture', 'FDSPendingReview', 'FDSAuthorizedPendingReview', 'underReview', 'approvedReview'];

    private const REFUSED = ['declined', 'expired', 'generalError', 'communicationError', 'failedReview', 'voided', 'settlementError'];

    /** The same card, sum and order in this time is a repeated payment for Authorize.Net, in seconds; it is the longest one */
    private const REPEATED = '28800';

    /** its code of the error for a repeated payment */
    private const IS_REPEATED = '11';

    /** the token of the card is used, or older than 15 minutes */
    private const IS_OLD = 'E00114';

    public function code(): string
    {
        return 'authorizenet';
    }

    protected function needs(): array
    {
        return ['login', 'key'];
    }

    public function supports(string $currency): bool
    {
        return in_array($currency, $this->setting('currencies', []) ?: ['USD'], true);
    }

    public function form(float $amount, string $currency): string
    {
        $merchant = $this->ask(new Api\GetMerchantDetailsRequest, controller\GetMerchantDetailsController::class);
        [$login, $key] = array_map(e(...), [(string) $this->setting('login'), (string) $merchant->getPublicClientKey()]);
        [$title, $button] = array_map(fn ($text) => e(__($text)), ['Card', 'Pay']);
        $script = 'https://js'.($this->isTest() ? 'test' : '').'.authorize.net/v3/AcceptUI.js';

        return <<<HTML
            <button type="button" class="AcceptUI" id="card" hidden data-apiLoginID="{$login}" data-clientKey="{$key}" data-responseHandler="cardIsRead"
                data-billingAddressOptions='{"show":true,"required":false}' data-acceptUIFormHeaderTxt="{$title}" data-acceptUIFormBtnTxt="{$button}"></button>
            <script>
            let answer = null;
            function cardIsRead(card) {
                page.button().disabled = true;
                if (card.messages.resultCode === 'Ok') return answer.resolve({ nonce: card.opaqueData.dataValue });
                console.error(card.messages.message);
                answer.reject(new Error(''));
            }
            page.submit = () => new Promise((resolve, reject) => {
                answer = { resolve, reject };
                document.getElementById('card').click();
                // the window can be closed without an answer
                page.ready();
            });
            addEventListener('load', () => window.AcceptUI ? page.ready() : page.error());
            </script>
            <script src="{$script}"></script>
            HTML;
    }

    public function pay(string $id, float $amount, string $currency, #[\SensitiveParameter] array $fields): Result
    {
        $nonce = $fields['nonce'] ?? null;
        if (! is_string($nonce) || $nonce === '') {
            return Result::failed('The card was declined');
        }
        $card = (new Api\OpaqueDataType)->setDataDescriptor('COMMON.ACCEPT.INAPP.PAYMENT')->setDataValue($nonce);
        $request = (new Api\TransactionRequestType)->setTransactionType('authCaptureTransaction')->setAmount($this->sum($amount))->setCurrencyCode($currency)
            ->setPayment((new Api\PaymentType)->setOpaqueData($card))
            ->setOrder((new Api\OrderType)->setInvoiceNumber($this->invoice($id))->setDescription($id));
        // its filters count the payments from one address; it knows only the short addresses
        if (filter_var($fields['ip'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $request->setCustomerIP($fields['ip']);
        }
        $request->addToTransactionSettings((new Api\SettingType)->setSettingName('duplicateWindow')->setSettingValue(self::REPEATED));
        $answer = $this->transaction($request);
        if ($answer === null) {
            return Result::failed('The card was declined');
        }
        $error = ($answer->getErrors() ?: [null])[0];

        return match ((string) $answer->getResponseCode()) {
            '1' => Result::paid((string) $answer->getTransId(), $amount, $currency, $this->card($answer)),
            '2' => Result::failed('The card was declined'),
            '4' => Result::processing(),
            '3' => $error?->getErrorCode() === self::IS_REPEATED
                // the answer to the first payment was lost, and it is not in the list yet
                ? throw $this->broken('this payment is made already') : Result::failed('The card was declined'),
            default => throw $this->broken("an unknown answer to the payment: {$answer->getResponseCode()}"),
        };
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        $results = [];
        foreach ($this->transactions($id, ! $isWanted) as $payment) {
            // others are refunds
            $result = match (true) {
                in_array($payment->getTransactionStatus(), self::PAID, true) => Result::paid(
                    (string) $payment->getTransId(), (float) $payment->getSettleAmount(), ($this->setting('currencies', []) ?: ['USD'])[0], $this->card($payment)
                ),
                in_array($payment->getTransactionStatus(), self::WAITS, true) => Result::processing(),
                in_array($payment->getTransactionStatus(), self::REFUSED, true), str_starts_with((string) $payment->getTransactionStatus(), 'refund') => Result::open(),
                default => throw $this->broken("an unknown state of the payment: {$payment->getTransactionStatus()}"),
            };
            $results[$result->state] ??= $result;
        }

        // after a refusal the customer can try another card
        return $results[Result::PAID] ?? $results[Result::PROCESSING] ?? Result::open();
    }

    /** Only settled money is refunded, before that the payment is taken back as a whole */
    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        $payment = $this->ask((new Api\GetTransactionDetailsRequest)->setTransId($transaction), controller\GetTransactionDetailsController::class)->getTransaction();
        if ($payment->getTransactionStatus() === 'voided') {
            return "refund-{$transaction}";
        }
        $request = (new Api\TransactionRequestType)->setRefTransId($transaction);
        $isSettled = $payment->getTransactionStatus() === 'settledSuccessfully';
        if ($isSettled) {
            $card = (new Api\CreditCardType)->setCardNumber(substr((string) $payment->getPayment()->getCreditCard()->getCardNumber(), -4))->setExpirationDate('XXXX');
            $request->setTransactionType('refundTransaction')->setAmount($this->sum($amount))->setPayment((new Api\PaymentType)->setCreditCard($card));
        } else {
            $request->setTransactionType('voidTransaction');
        }
        $answer = $this->transaction($request);
        if ((string) $answer?->getResponseCode() !== '1') {
            throw $this->broken('the refund: '.(($answer?->getErrors() ?: [null])[0]?->getErrorText() ?? 'refused'));
        }

        return $isSettled ? (string) $answer->getTransId() : "refund-{$transaction}";
    }

    /** The tests put another one here */
    protected function send(Api\ANetApiRequestType $request, string $controller): ?Api\ANetApiResponseType
    {
        return (new $controller($request))->executeWithApiResponse($this->isTest() ? ANetEnvironment::SANDBOX : ANetEnvironment::PRODUCTION);
    }

    /**
     * The payments of an order. The settled ones are in the lists of the last days, they are asked only before an order is canceled
     *
     * @return iterable<Api\TransactionSummaryType>
     */
    private function transactions(string $id, bool $isLastLook): iterable
    {
        $sorting = (new Api\TransactionListSortingType)->setOrderBy('submitTimeUTC')->setOrderDescending(true);
        $all = function (Api\ANetApiRequestType $request, string $controller) use ($id, $sorting) {
            for ($page = 1; $page <= 100; $page++) {
                $request->setSorting($sorting)->setPaging((new Api\PagingType)->setLimit(1000)->setOffset($page));
                $list = $this->ask($request, $controller)->getTransactions() ?? [];
                foreach ($list as $payment) {
                    if ($payment->getInvoiceNumber() === $this->invoice($id)) {
                        yield $payment;
                    }
                }
                if (count($list) < 1000) {
                    return;
                }
            }
        };
        yield from $all(new Api\GetUnsettledTransactionListRequest, controller\GetUnsettledTransactionListController::class);
        if ($isLastLook) {
            $days = (new Api\GetSettledBatchListRequest)->setFirstSettlementDate(new \DateTime('-2 days', new \DateTimeZone('UTC')))
                ->setLastSettlementDate(new \DateTime('now', new \DateTimeZone('UTC')));
            foreach ($this->ask($days, controller\GetSettledBatchListController::class)->getBatchList() ?? [] as $batch) {
                yield from $all((new Api\GetTransactionListRequest)->setBatchId($batch->getBatchId()), controller\GetTransactionListController::class);
            }
        }
    }

    /** Up to 20 letters: the number of the order, and as much of the key as fits */
    private function invoice(string $id): string
    {
        return substr($id, 0, 20);
    }

    private function card(Api\TransactionResponseType|Api\TransactionSummaryType $payment): array
    {
        return ['Card' => trim($payment->getAccountType().' •••• '.substr((string) $payment->getAccountNumber(), -4))];
    }

    private function sum(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /** @return Api\TransactionResponseType|null null when the token of the card is too old, nothing was done */
    private function transaction(Api\TransactionRequestType $request): ?Api\TransactionResponseType
    {
        $answer = $this->ask((new Api\CreateTransactionRequest)->setTransactionRequest($request), controller\CreateTransactionController::class, false);

        $result = $answer->getTransactionResponse();
        if ((string) $result?->getResponseCode() !== '') {
            return $result;
        }
        $message = ($answer->getMessages()->getMessage() ?: [null])[0];

        return $message?->getCode() === self::IS_OLD ? null : throw $this->broken("{$message?->getCode()} {$message?->getText()}");
    }

    private function ask(Api\ANetApiRequestType $request, string $controller, bool $isStrict = true): Api\ANetApiResponseType
    {
        if (! class_exists($controller)) {
            throw $this->broken('run "composer require authorizenet/authorizenet"');
        }
        $request->setMerchantAuthentication((new Api\MerchantAuthenticationType)->setName($this->setting('login'))->setTransactionKey($this->setting('key')));
        try {
            $answer = $this->send($request, $controller);
        } catch (\Throwable $e) {
            throw $this->broken($e->getMessage(), $e);
        }
        $messages = $answer?->getMessages() ?? throw $this->broken('no answer');
        $message = ($messages->getMessage() ?: [null])[0];
        if ($isStrict && $messages->getResultCode() !== 'Ok') {
            throw $this->broken("{$message?->getCode()} {$message?->getText()}");
        }

        return $answer;
    }
}
