<?php

namespace Laragento\Modules;

use Illuminate\Http\Request;
use Laragento\Events\OrderPaid;
use Laragento\Models\SalesPaymentTransaction;
use Laragento\Payments\FormGateway;
use Laragento\Payments\Gateway;
use Laragento\Payments\GatewayException;
use Laragento\Payments\Manual;
use Laragento\Payments\Method;
use Laragento\Payments\Payment;
use Laragento\Payments\Result;

/**
 * Payments online, without the payment settings and the payment modules of Magento. The keys are in your configuration:
 *
 *   Payments::make()->using(new Stripe(['secret' => '...', 'webhook_secret' => '...']), new PayPal([...]));
 *
 *   $number = Checkout::make()->place($cart, $email, $address, 'flatrate_flatrate', 'stripe');   // the order waits for the money
 *   $url = Payments::make()->start($number, $back, $cancel, $notify);                            // send the customer there
 *   Payments::make()->sync($number);                                                             // when the customer comes back: 'paid', 'open'...
 *   Payments::make()->notice('stripe', $request);                                                // the message of the provider
 *   Payments::make()->expire(60);                                                                // from time to time: nobody has paid for an hour
 *
 * A way to pay without a provider, such as BankAccount, leaves the order "Pending", and your own process ends it:
 *
 *   foreach (Payments::make()->waiting('bankaccount') as $number) {
 *       Payments::make()->account($number);                              // holder, type, routing, account: for the bank
 *       Payments::make()->confirm($number, $transaction);                // or Payments::make()->decline($number, 'No money on the account')
 *   }
 *
 * In Magento a paid order has an invoice and a transaction, as from its own modules, and the state "Processing". An order that is not paid
 * is canceled, its products are in the stock again, and the coupon can be used again.
 */
class Payments extends Module
{
    /** how long the customer can pay, in minutes */
    private int $minutes = 60;

    /** how many cards can be tried for one order on our page */
    private const TRIES = 5;

    /** @var array<string, Method> */
    private array $all = [];

    /** What the shop has now; the ones without keys are left out. They are shown in this order */
    public function using(Method ...$methods): void
    {
        $this->all = [];
        foreach ($methods as $method) {
            if ($method->isReady()) {
                $this->all[$method->code()] = $method;
            }
        }
    }

    /** Stripe wants at least 30 minutes */
    public function waitFor(int $minutes): void
    {
        $this->minutes = max(30, $minutes);
    }

    public function isOnline(string $method): bool
    {
        return ($this->all[$method] ?? null) instanceof Gateway;
    }

    /** @return array code => ['code', 'title', 'text', 'fields' to fill in, for those that have them], as Checkout::payments() */
    public function methods(?string $currency = null): array
    {
        return array_map(
            fn (Method $method) => ['code' => $method->code(), 'title' => $method->title(), 'text' => $method->text()]
                + ($method instanceof Manual ? ['fields' => $method->fields()] : []),
            array_filter($this->all, fn (Method $method) => $currency === null || $method->supports($currency))
        );
    }

    /** @internal what the customer has filled in, checked, for Checkout */
    public function read(string $method, #[\SensitiveParameter] array $details): array
    {
        $method = $this->all[$method] ?? null;

        return $method instanceof Manual ? $method->read($details) : ['row' => [], 'about' => []];
    }

    /** @return string[] numbers of the orders that wait for the money, the oldest first */
    public function waiting(string $method, int $limit = 500): array
    {
        return $this->table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')
            ->where('o.state', 'new')->where('p.method', $method)->orderBy('o.entity_id')->limit($limit)->pluck('o.increment_id')->all();
    }

    /**
     * The bank account of an order, for the process that takes the money. Never show or log it.
     *
     * @return array{holder: string, type: string, routing: string, account: string}|null null when there is none, or it is erased
     */
    public function account(string $number): ?array
    {
        $row = $this->table('sales_order_payment')->where('entity_id', $this->order($number)->payment)->first();
        $account = $row->cc_number_enc ? Secrets::make()->decrypt($row->cc_number_enc) : null;

        return $account === null ? null : [
            'holder' => $row->echeck_account_name, 'type' => $row->echeck_account_type, 'routing' => $row->echeck_routing_number, 'account' => $account,
        ];
    }

    /**
     * The money for an order "Pending" has come: it gets an invoice and goes on, as one that is paid online. A repeated call changes nothing.
     *
     * @param string $transaction from the bank, any text that is not used twice
     * @param float|null $amount what has come, in the currency of the order; another sum than the total stops the order for a look
     * @return string as sync()
     */
    public function confirm(string $number, string $transaction, ?float $amount = null): string
    {
        $order = $this->order($number);
        if (trim($transaction) === '') {
            throw new ModuleException('The payment has no number of the transaction');
        }

        return $this->take($order, Result::paid($transaction, $amount ?? (float) $order->grand_total, $order->order_currency_code));
    }

    /** The bank has not given the money: the order is canceled, and the number of the account is erased */
    public function decline(string $number, string $why = 'The payment was declined'): string
    {
        $order = $this->order($number);
        if ($order->state === 'new' && Orders::make()->cancel($number, $why)) {
            $this->table('sales_order_payment')->where('entity_id', $order->payment)->update(['cc_number_enc' => null]);
        }

        return $this->stateOf($this->order($number));
    }

    /**
     * Opens the payment for an order that waits for it. A repeated call gives the same page while it can be paid there.
     *
     * @param string $back where the customer comes after the payment, call sync() there
     * @param string|null $cancel where the customer comes without it
     * @param string|null $notify the address for the messages of the provider, for those that ask for it every time
     * @return string|null the address of the page of the provider; null when there is nothing to pay any more
     */
    public function start(string $number, string $back, ?string $cancel = null, ?string $notify = null): ?string
    {
        $order = $this->order($number);
        if (! $this->isWaiting($order)) {
            return null;
        }
        $gateway = $this->gateway($order->method);
        if ($order->about['gateway_payment'] ?? null) {
            $state = $this->sync($number);
            if ($state !== Result::OPEN) {
                return null;
            }
        }

        // two requests at the same time open one page: the second one waits here for the first
        return $this->db()->transaction(function () use ($order, $gateway, $back, $cancel, $notify) {
            $about = $this->about((string) $this->table('sales_order_payment')->where('entity_id', $order->payment)->lockForUpdate()->value('additional_information'));
            if (($about['gateway_payment'] ?? null) && ($about['gateway_until'] ?? 0) > time() + 60) {
                return $about['gateway_url'];
            }
            // the page opened before is over: nobody should pay there any more, and when somebody does, the order knows that payment too
            $old = array_values(array_filter([...($about['gateway_old'] ?? []), $about['gateway_payment'] ?? null]));
            if ($about['gateway_payment'] ?? null) {
                try {
                    $gateway->close($about['gateway_payment']);
                } catch (GatewayException) {
                    // closed or over already
                }
            }
            $until = time() + $this->minutes * 60;
            $store = Settings::make()->many(['general/store_information/name', 'general/locale/code'], (int) $order->store_id);
            $started = $gateway->start(new Payment(
                $order->increment_id, bin2hex(random_bytes(8)), (float) $order->grand_total, $order->order_currency_code, $order->customer_email,
                (string) $store['general/locale/code'], $store['general/store_information/name'] ?: $this->table('store')->where('store_id', $order->store_id)->value('name'),
                $until, $back, $cancel ?? $back, $notify
            ));
            $this->remember($order->payment, ['gateway_payment' => $started['id'], 'gateway_url' => $started['url'], 'gateway_until' => $until]
                + ($gateway instanceof FormGateway ? ['gateway_back' => $back, 'gateway_cancel' => $cancel ?? $back] : []) + ($old ? ['gateway_old' => $old] : []) + $about);

            return $started['url'];
        });
    }

    /**
     * Asks the provider about the payment of an order and writes the answer into the order. It can be called as often as you like.
     *
     * @return string "paid", "processing" (the bank thinks), "open" (the customer can still pay) or "canceled"
     */
    public function sync(string $number): string
    {
        $order = $this->order($number);
        $payment = $order->about['gateway_payment'] ?? null;
        // the money of a canceled order is looked at too: it has to go back
        if (! $payment || ! $this->isWaiting($order) && $order->state !== 'canceled') {
            return $this->stateOf($order);
        }

        $gateway = $this->gateway($order->method);
        [$result, $payment] = $this->look($order, $gateway, $this->isWaiting($order));

        return $this->settle($order, $result, $gateway, $payment);
    }

    /** @return string as sync(), but only what is known here, without a question to the provider */
    public function known(string $number): string
    {
        return $this->stateOf($this->order($number));
    }

    public function methodOf(string $number): string
    {
        return $this->order($number)->method;
    }

    /**
     * A message from a provider, with its signature checked
     *
     * @return mixed what to answer
     *
     * @throws GatewayException when it is not signed, answer with an error: a true provider will repeat it
     */
    public function notice(string $method, Request $request): mixed
    {
        $gateway = $this->gateway($method);
        $payment = $gateway->notice($request);
        if ($payment !== null && $number = $this->numberOf($method, $payment)) {
            $this->sync($number);
        }

        return $gateway->answer($request);
    }

    /**
     * What is on our page for the card, for a provider without its own one
     *
     * @return array{about: string, sum: string, locale: string, form: \Closure(): string, cancel: string}|array{url: string}|null "url" when there is nothing to pay any more
     */
    public function page(string $method, string $payment): ?array
    {
        $gateway = $this->isOnline($method) ? $this->gateway($method) : null;
        $number = $gateway instanceof FormGateway ? $this->numberOf($method, $payment) : null;
        if (! $number) {
            return null;
        }
        $order = $this->order($number);
        if (! $this->canPay($order)) {
            return ['url' => $order->about['gateway_back']];
        }
        $store = Settings::make()->many(['general/store_information/name', 'general/locale/code'], (int) $order->store_id);

        return [
            'about' => trim("{$store['general/store_information/name']} {$number}"), 'locale' => (string) $store['general/locale/code'],
            'sum' => Currencies::make()->format((float) $order->grand_total, $order->order_currency_code, (string) $store['general/locale/code']),
            'form' => fn () => $gateway->form((float) $order->grand_total, $order->order_currency_code), 'cancel' => $order->about['gateway_cancel'],
        ];
    }

    /**
     * The customer has filled in our page
     *
     * @return array{url: string}|array{message: string}|null where the customer goes now, or why the card is not taken: another one can be tried
     */
    public function submit(string $method, string $payment, #[\SensitiveParameter] array $fields): ?array
    {
        $gateway = $this->isOnline($method) ? $this->gateway($method) : null;
        $number = $gateway instanceof FormGateway ? $this->numberOf($method, $payment) : null;
        if (! $number) {
            return null;
        }
        // the second click waits here for the first one, and finds its payment
        [$result, $tries] = $this->db()->transaction(function () use ($number, $gateway, $payment, $fields) {
            $this->table('sales_order_payment')->where('entity_id', $this->order($number)->payment)->lockForUpdate()->first();
            $order = $this->order($number);
            if (! $this->canPay($order) || ($order->about['gateway_paid'] ?? false)) {
                return [null, 0];
            }
            $tries = ($order->about['gateway_tries'] ?? 0) + 1;
            // the answer to the last attempt could be lost
            $result = $gateway->check($payment);
            if ($result->state === Result::OPEN) {
                try {
                    $result = $gateway->pay($payment, (float) $order->grand_total, $order->order_currency_code, $fields);
                } catch (GatewayException $e) {
                    // nobody knows what has happened to this attempt, and it counts too
                    $this->remember($order->payment, ['gateway_tries' => $tries] + $order->about);

                    return [$e, $tries];
                }
            }
            $this->remember($order->payment, ($result->state === Result::FAILED ? ['gateway_tries' => $tries] : ['gateway_paid' => true]) + $order->about);

            return [$result, $tries];
        });
        if ($result instanceof GatewayException) {
            // too many attempts of which nobody knows the end: the order does not wait for more of them
            if ($tries >= self::TRIES && rescue(fn () => $this->cancel($number, 'The card could not be charged too many times'), report: false) !== null) {
                return ['url' => $this->order($number)->about['gateway_cancel']];
            }
            throw $result;
        }
        $order = $this->order($number);
        if ($result?->state === Result::FAILED) {
            if ($tries < self::TRIES) {
                return ['message' => $result->reason];
            }
            // somebody is trying cards that are not their own
            $this->cancel($number, 'The card was declined too many times');

            return ['url' => $order->about['gateway_cancel']];
        }
        if ($result) {
            $this->settle($order, $result, $gateway);
        }

        return ['url' => $order->about['gateway_back']];
    }

    /**
     * The customer does not want to pay: the order is canceled, and its products are in the cart again
     *
     * @return string as sync(): the money could have come in the last moment
     */
    public function cancel(string $number, string $why = 'The customer has not paid'): string
    {
        $order = $this->order($number);
        if (! $this->isWaiting($order)) {
            return $this->stateOf($order);
        }
        $gateway = $this->gateway($order->method);
        if ($payment = $order->about['gateway_payment'] ?? null) {
            // first nobody can pay any more, and then the last look
            try {
                $gateway->close($payment);
            } catch (GatewayException) {
                // it is paid or closed already, the answer to the next question says which
            }
            [$result, $payment] = $this->look($order, $gateway, false);
            if (in_array($result->state, [Result::PAID, Result::PROCESSING], true)) {
                return $this->settle($order, $result, $gateway, $payment);
            }
        }

        return $this->fail($order, $why);
    }

    /**
     * For the scheduler: orders that nobody has paid for in this time are canceled. Those with the money on its way wait
     *
     * @return array<string, string> number => its state now, or why the provider could not be asked
     */
    public function expire(?int $minutes = null): array
    {
        $before = gmdate('Y-m-d H:i:s', time() - 60 * ($minutes ?? $this->minutes + 5));
        $numbers = $this->table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')
            ->where('o.state', 'pending_payment')->whereIn('p.method', array_filter(array_keys($this->all), $this->isOnline(...)))->where('o.created_at', '<', $before)
            ->orderBy('o.entity_id')->limit(500)->pluck('o.increment_id');
        $result = [];
        foreach ($numbers as $number) {
            try {
                $result[$number] = $this->cancel($number, 'The time for the payment is over');
            } catch (GatewayException $e) {
                $result[$number] = $e->getMessage();
            }
        }

        return $result;
    }

    // inside

    /** @return array{Result, string} what the provider says, and about which payment: the money could have come to a page opened before */
    protected function look(object $order, Gateway $gateway, bool $isWanted): array
    {
        $payment = $order->about['gateway_payment'];
        $result = $gateway->check($payment, $isWanted);
        foreach ($result->state === Result::PAID ? [] : $order->about['gateway_old'] ?? [] as $old) {
            $before = $gateway->check($old, false);
            if ($before->state === Result::PAID && ! $before->isReturned) {
                return [$before, $old];
            }
        }

        return [$result, $payment];
    }

    protected function settle(object $order, Result $result, Gateway $gateway, ?string $payment = null): string
    {
        return match ($result->state) {
            // the provider has given the money back already: an order that waits is not paid by it
            Result::PAID => $result->isReturned && $this->isWaiting($order) ? $this->fail($order, 'The payment went back to the customer') : $this->take($order, $result, $gateway, $payment),
            Result::FAILED => $this->isWaiting($order) ? $this->fail($order, $result->reason ?: 'The payment was declined') : $this->stateOf($order),
            default => $this->isWaiting($order) ? $result->state : $this->stateOf($order),
        };
    }

    /** The money is there */
    protected function take(object $order, Result $result, ?Gateway $gateway = null, ?string $payment = null): string
    {
        [$state, $isPaid, $isLate] = $this->db()->transaction(function () use ($order, $result, $gateway) {
            $row = $this->table('sales_order')->where('entity_id', $order->entity_id)->lockForUpdate()->first();
            if ($this->table('sales_payment_transaction')->where('order_id', $row->entity_id)->where('txn_id', $result->transaction)->where('txn_type', 'capture')->exists()) {
                // the message of the provider and the customer have come together
                return [$this->stateOf($row), false, false];
            }
            SalesPaymentTransaction::forceCreate([
                'order_id' => $row->entity_id, 'payment_id' => $order->payment, 'txn_id' => $result->transaction, 'txn_type' => 'capture', 'is_closed' => 1,
                'additional_information' => $result->details ? json_encode(['raw_details_info' => $result->details]) : null, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->table('sales_order_payment')->where('entity_id', $order->payment)->update(['last_trans_id' => $result->transaction]);
            // read again under the lock: what another request has written since must stay
            $about = $this->about((string) $this->table('sales_order_payment')->where('entity_id', $order->payment)->lockForUpdate()->value('additional_information'));
            $this->remember($order->payment, $result->details + array_diff_key($about, ['gateway_url' => 1, 'gateway_until' => 1, 'gateway_tries' => 1]));
            $money = Currencies::make()->format($result->amount, $result->currency, 'en_US');
            // without a provider the order is new until now
            if (! $this->isWaiting($row) && ($gateway || $row->state !== 'new')) {
                Orders::make()->comment((int) $row->entity_id, "The payment of {$money} came after the order was closed. Transaction ID: \"{$result->transaction}\"");

                return [$this->stateOf($row), false, true];
            }
            if ($result->currency !== $row->order_currency_code || abs($result->amount - ($gateway?->asked((float) $row->grand_total, $result->currency) ?? $row->grand_total)) > 0.005) {
                Orders::make()->setState((int) $row->entity_id, 'payment_review', 'fraud');
                Orders::make()->comment((int) $row->entity_id, "Order is suspended as its capture amount {$money} is suspected to be fraudulent. Transaction ID: \"{$result->transaction}\"");

                return [Result::PROCESSING, false, false];
            }
            Invoices::make()->pay($row, $result->transaction);
            $this->table('sales_order')->where('entity_id', $row->entity_id)
                ->update(['send_email' => Settings::make()->isOn('sales_email/order/enabled', (int) $row->store_id) ? 1 : 0]);
            $base = Currencies::make()->format((float) $row->base_grand_total, $row->base_currency_code, 'en_US');
            Orders::make()->comment((int) $row->entity_id, "Registered notification about captured amount of {$base}. Transaction ID: \"{$result->transaction}\"", 'invoice', Orders::make()->statusOf('processing'));

            return [Result::PAID, true, false];
        });
        if ($isPaid) {
            $this->tell(new OrderPaid($order->increment_id, (int) $order->store_id, $order->method));
        }
        if ($isLate && $gateway) {
            $this->giveBack($order, $result, $gateway, $payment ?? $order->about['gateway_payment']);
        }

        return $state;
    }

    /** The order was canceled while the customer was paying: there is nothing to sell for this money */
    protected function giveBack(object $order, Result $result, Gateway $gateway, string $payment): void
    {
        $money = Currencies::make()->format($result->amount, $result->currency, 'en_US');
        try {
            $refund = $gateway->refund($result->transaction, $result->amount, $result->currency, $payment);
        } catch (GatewayException $e) {
            Orders::make()->comment((int) $order->entity_id, "Give {$money} back by hand, it did not work here: {$e->getMessage()}");

            return;
        }
        SalesPaymentTransaction::forceCreate([
            'order_id' => $order->entity_id, 'payment_id' => $order->payment, 'txn_id' => $refund, 'txn_type' => 'refund', 'is_closed' => 1,
            'parent_txn_id' => $result->transaction, 'created_at' => gmdate('Y-m-d H:i:s'),
            'parent_id' => $this->table('sales_payment_transaction')->where('order_id', $order->entity_id)->where('txn_id', $result->transaction)->value('transaction_id'),
        ]);
        Orders::make()->comment((int) $order->entity_id, "{$money} went back to the customer. Transaction ID: \"{$refund}\"");
    }

    protected function fail(object $order, string $why): string
    {
        if (Orders::make()->cancel($order->increment_id, $why)) {
            Carts::make()->restore((int) $order->quote_id);
        }

        return $this->stateOf($this->order($order->increment_id));
    }

    protected function canPay(object $order): bool
    {
        return $this->isWaiting($order) && ($order->about['gateway_until'] ?? 0) > time();
    }

    protected function isWaiting(object $order): bool
    {
        return $order->state === 'pending_payment';
    }

    protected function stateOf(object $order): string
    {
        return match ($order->state) {
            'canceled' => 'canceled',
            'pending_payment' => Result::OPEN,
            'payment_review', 'new' => Result::PROCESSING,
            default => Result::PAID,
        };
    }

    protected function gateway(string $method): Gateway
    {
        return $this->isOnline($method) ? $this->all[$method] : throw new ModuleException("The payment \"{$method}\" is not set up");
    }

    /** The order with 'payment' (ID of its row), 'method' and 'about' */
    protected function order(string $number): object
    {
        $order = $this->table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')->where('o.increment_id', $number)
            ->orderByDesc('o.entity_id')->first(['o.*', 'p.entity_id as payment', 'p.method', 'p.additional_information as about'])
            ?? throw new ModuleException("There is no order {$number}");
        $order->about = $this->about((string) $order->about);

        return $order;
    }

    /** Our IDs begin with the number of the order; for the others the last orders that wait are looked through */
    protected function numberOf(string $method, string $payment): ?string
    {
        $orders = $this->table('sales_order_payment as p')->join('sales_order as o', 'o.entity_id', '=', 'p.parent_id')->where('p.method', $method);
        $isThis = fn ($query) => $query->get(['o.increment_id', 'p.additional_information'])
            ->first(fn ($row) => in_array($payment, [($about = $this->about((string) $row->additional_information))['gateway_payment'] ?? null, ...$about['gateway_old'] ?? []], true))?->increment_id;
        $own = strrpos($payment, '-');

        return ($own ? $isThis((clone $orders)->where('o.increment_id', substr($payment, 0, $own))) : null)
            // quotes and slashes are written in another way in JSON, and IDs do not have them
            ?? $isThis($orders->where('p.additional_information', 'like', '%'.addcslashes($payment, '%_\\').'%')->where('o.created_at', '>', gmdate('Y-m-d H:i:s', time() - 40 * 86400)));
    }

    protected function about(string $json): array
    {
        return json_decode($json, true) ?: [];
    }

    protected function remember(int $payment, array $about): void
    {
        $this->table('sales_order_payment')->where('entity_id', $payment)->update(['additional_information' => json_encode($about)]);
    }
}
