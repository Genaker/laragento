---
name: laragento-payment
description: Write a payment method for Laragento and its Laravel Storefront, such as Adyen, Mollie, Braintree, Klarna, LiqPay, a bank transfer or cash on delivery. Use when somebody asks to add, connect or fix a way to pay, a payment provider or its webhook in a project with genaker/laragento.
---

# A new way to pay

You write one class. Orders, invoices, transactions, stock, coupons, the cart, the webhook route and the API are done already in
`Laragento\Modules\Payments`: do not write them again, and do not write into the tables of Magento from the class. No payment
module and no payment settings of Magento are used, the keys are in the configuration of the project.

## 1. Choose the base class

| How the customer pays | Extend | Write | Example to read |
|---|---|---|---|
| On the page of a provider | `Laragento\Payments\Gateway` | `code`, `needs`, `start`, `check`, `notice`, `refund` | `Stripe`, `PayPal`, `Square`, `Flitt`, `WayForPay` |
| In fields for the card, made by the provider, on a page of the shop | `Laragento\Payments\FormGateway` | `code`, `needs`, `form`, `pay`, `check`, `refund` | `Braintree`, `AuthorizeNet` |
| Later, your own process says when the money is there | `Laragento\Payments\Manual` | `code`, `fields`, `read` | `BankAccount` |

Read the example in `vendor/genaker/laragento/src/Payments/` first. `Flitt` is the shortest one, `PayPal` shows a provider that
takes the money in a separate step.

Prefer the page of the provider when it has one. Card numbers must never come to the server of the shop: with `FormGateway` the
fields must be frames of the provider ("hosted fields", "elements"), and the server gets only a one-time token. When a provider
wants the card number itself, say so and stop.

## 2. Read about the provider before writing

Find these in its official documentation and in the code of its SDK. Never guess a name of a method, a field or a status:

1. The **official PHP SDK** and its Composer package. The class is only a wrapper around it. If there is none, use the HTTP client
   of Laravel, and say so in your answer.
2. How to open a payment page, and which ID it gives.
3. How to ask for the state of a payment by this ID, and **all** the states.
4. How a webhook is signed.
5. In what units the amount is: cents, or `39.99`. Currencies without cents (JPY) are the usual mistake.
6. The test keys and test cards, one that is paid and one that is declined.

## 3. The class of a provider

In a project it is `app/Payments/Acme.php`; for Laragento itself `src/Payments/Acme.php`, as a pull request.

```php
namespace App\Payments;

use Acme\Client;
use Acme\ApiException;
use Illuminate\Http\Request;
use Laragento\Payments\Gateway;
use Laragento\Payments\Payment;
use Laragento\Payments\Result;

/** Acme with its own SDK: composer require acme/acme-php. Settings: secret, webhook_secret */
class Acme extends Gateway
{
    public function code(): string
    {
        return 'acme';
    }

    protected function needs(): array
    {
        return ['secret'];
    }

    public function start(Payment $payment): array
    {
        $page = $this->ask(fn (Client $acme) => $acme->createPayment([
            'reference' => $payment->number, 'description' => $payment->about(), 'email' => $payment->email,
            'amount' => (int) round($payment->amount * 100), 'currency' => $payment->currency,
            'expires_at' => $payment->until, 'language' => $payment->language(),
            'success_url' => $payment->back, 'cancel_url' => $payment->cancel, 'webhook_url' => $payment->notify,
        ], idempotencyKey: $payment->key));

        return ['id' => $page->id, 'url' => $page->url];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        $payment = $this->ask(fn (Client $acme) => $acme->getPayment($id));

        return match ($payment->status) {
            'paid', 'refunded' => Result::paid($payment->transaction, $payment->amount / 100, $payment->currency, ['Card' => "•••• {$payment->last4}"]),
            'created' => Result::open(),
            'pending' => Result::processing(),
            'declined', 'canceled', 'expired' => Result::failed($payment->message ?: 'The payment was declined'),
            default => throw $this->broken("an unknown state of the payment: {$payment->status}"),
        };
    }

    public function notice(Request $request): ?string
    {
        $secret = (string) $this->setting('webhook_secret') ?: throw $this->broken('webhook_secret is not in the settings');
        if (! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), (string) $request->header('Acme-Signature'))) {
            throw $this->broken('the message is not from Acme');
        }

        return $request->json('payment.id');
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        return $this->ask(fn (Client $acme) => $acme->refund($transaction, (int) round($amount * 100), idempotencyKey: "refund-{$transaction}"))->id;
    }

    /** Every request goes through here: whatever is wrong becomes a GatewayException */
    private function ask(\Closure $question): mixed
    {
        if (! class_exists(Client::class)) {
            throw $this->broken('run "composer require acme/acme-php"');
        }
        try {
            return $question($this->client());
        } catch (ApiException $e) {
            throw $this->broken($e->getMessage(), $e);
        }
    }

    /** Apart, so that a test can put another one here */
    protected function client(): Client
    {
        return new Client($this->setting('secret'));
    }
}
```

What each method must do:

- **`code`** is written into the orders of Magento. Letters, digits and `_`, up to 32, and never change it later.
- **`start`** gets a `Payment`: `number`, `key`, `amount`, `currency`, `email`, `locale`, `store`, `until`, `back`, `cancel`, `notify`.
  Send one line with the whole amount, discounts and taxes are in it. `key` is new for each attempt: use it as the idempotency
  key. Send only what is needed: a provider can refuse the whole payment for an e-mail it does not like. `id` must be exactly what `check()` and `notice()` work with, without quotes and slashes.
- **`check`** is the only truth about the money, and it is called many times:
  - the same payment always gives the same `transaction`, this is how a second invoice is avoided;
  - `amount` and `currency` are from the **answer of the provider**, never from the order. They are compared with the order, and
    another sum becomes "Suspected Fraud";
  - a payment that was given back later is still `paid`;
  - `processing` when the customer has done everything and the bank thinks, `open` when the customer can still pay. An `open`
    order is canceled when the time is over, a `processing` one waits;
  - a state you do not know is an exception, never `failed`: `failed` cancels the order;
  - with `$isWanted = false` the order is being canceled. If the provider wants a separate "capture", do not capture then,
    answer `open`. See `PayPal`.
- **`notice`** checks the signature of the raw body (`getContent()`) and gives only the ID, or `null` for a message about something
  else. Never take the state or the amount from it. If the provider does not sign its messages, giving only the ID is still safe,
  because `check()` is asked after it.
- **`refund`** is called by itself when the money came for an order that is canceled already. It must not give money back twice.

Optional:

- **`close($id)`**: the customer has left, make the page unpayable, if the provider can do this;
- **`answer($request)`**: when the provider wants a certain text after its message;
- **`supports($currency)`**: when the provider takes only some currencies. The setting `currencies` does it without code.

`GatewayException` (`$this->broken()`) means "nothing is known": the order stays as it is and is asked about again. Only when
the page could not be opened (`start`), the order is canceled and the cart is back. Do not put keys
or data of the customer into its text, it goes to the log.

## 4. The class for fields on a page of the shop

The page, its address, the lock against two payments and the limit of 5 declined cards are done. Read `Braintree` and write:

- **`form($amount, $currency)`** gives HTML: the places for the fields, and the scripts of the provider with a pinned version. The script sets
  `page.submit`, a function that gives the fields for `pay()` or throws an `Error` with a text for the customer, then calls `page.ready()`.
  When the provider does not load, call `page.error()`. Put values into the script only with `json_encode(..., JSON_HEX_TAG)`.
- **`pay($id, $amount, $currency, $fields)`** takes the money. `$fields['ip']` is the customer's address, for the fraud filters of the provider. Give `$id` to the provider as the number of the order. A refusal is
  `Result::failed()`, the customer can try another card; no answer is an exception.
- **`check($id)`** finds the payment by this number. There can be several attempts: one that is paid wins, and with only refused ones the
  answer is `open`, not `failed`. Look how soon a new payment is found: for some seconds the list can be without it, then use the
  provider's own protection from repeated payments, see `AuthorizeNet`. It is asked before every `pay()`, so a payment with a lost answer is not taken twice.

Write into the class whether 3-D Secure works: banks in Europe want it.

## 5. The class for a payment that comes later

```php
namespace App\Payments;

use Laragento\Modules\ModuleException;
use Laragento\Payments\Manual;

/** The customer gives the number of a purchase order, and the company pays an invoice later */
class CompanyInvoice extends Manual
{
    public function code(): string
    {
        return 'companyinvoice';
    }

    public function fields(): array
    {
        return ['po' => ['label' => 'Purchase order number']];
    }

    public function read(#[\SensitiveParameter] array $details): array
    {
        $number = is_scalar($details['po'] ?? null) ? trim((string) $details['po']) : '';
        if (! preg_match('/^[\w-]{1,32}$/D', $number)) {
            throw new ModuleException('Write the purchase order number');
        }

        return ['row' => ['po_number' => $number], 'about' => ['purchase_order' => $number]];
    }
}
```

- `row` is columns of `sales_order_payment`, `about` is what everybody may see. A mistake of the customer is a `ModuleException`.
- Anything secret goes only into `row`, encrypted with `Laragento\Modules\Secrets::make()->encrypt()`, and only its last digits into `about`.
- The order is "Pending". Your own process ends it: `Payments::make()->waiting('companyinvoice')`, then `Payments::make()->confirm($number, $transaction)` or
  `Payments::make()->decline($number, $why)`. In the store also `php artisan laragento:payments:confirm` and `laragento:payments:decline`.
- `Payments::account()` is only for a bank account. Read your own columns yourself.

## 6. Switch it on

In the Laravel Storefront add it to `config/payments.php`, under `methods`. The key must be the same as `code()`:

```php
'acme' => ['class' => App\Payments\Acme::class, 'title' => 'Card', 'secret' => env('ACME_SECRET'), 'webhook_secret' => env('ACME_WEBHOOK_SECRET')],
```

In `.env` add `ACME_SECRET=...` and `acme` to `PAYMENTS`. Put the names of the keys without values into `.env.example`. Without all the keys from
`needs()` the method is not shown. After a change on a server run `php artisan config:cache`.

In another project call `Payments::make()->using(new Acme([...]))` in a service provider. The webhook route is one of `Laragento\Api::routes()`; without
them write a route that calls `Payments::make()->notice('acme', $request)`.

The webhook is `https://your-store/api/payments/acme/webhook`, there is no route to write. The scheduler (`php artisan schedule:run` in cron)
asks about the orders whose customers have closed the browser.

Never write a key into the code, a test, a commit or your answer. Work with test keys only, and ask the person to put them into
`.env`, or into one file outside of the repository, for example `~/.laragento/payments-test.env`, readable only by its owner. The login of a
test buyer belongs there too.

## 7. Check it

**First without the network.** Write a test with a fake client (`client()` above) and check:

- [ ] `start()` sends the right amount, currency and addresses, also for a currency without cents if the provider takes one;
- [ ] every state of the provider becomes the right one of ours, and an unknown one is an exception;
- [ ] `paid` has the transaction, the amount and the currency from the answer;
- [ ] two calls of `check()` give the same transaction;
- [ ] a message with a right signature gives the ID; a wrong one, an empty one and one with a changed body are refused;
- [ ] an error of the SDK becomes a `GatewayException`.

In Laragento itself add it to `tests/Feature/PaymentProvidersTest.php` and run `vendor/bin/phpunit --filter Payment` on MySQL and PostgreSQL.

**Then with the test keys**, in a shop for tests:

| Do this | The order in the admin panel of Magento |
|---|---|
| Pay with the good card | Processing, with an invoice and a transaction |
| Open the return address again | Still one invoice and one transaction |
| Pay with the declined card | Declined at the provider, or Canceled with the products back in the cart |
| Click "Pay" twice at the same time (`FormGateway`) | One invoice, and one payment at the provider |
| Go back without paying | Canceled, the products are in the cart and in the stock |
| Pay and close the browser before the return | Processing after the webhook, or after `laragento:payments:expire` when the time is over |

Webhooks need an address that the provider can reach. Many providers have a tool for this, such as `stripe listen`.

In your answer say what was checked with the real provider, what only with a fake one, and what was not checked.
