<?php

namespace Tests\Feature;

use App\Providers\StoreProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laragento\Modules\Payments;
use Laragento\Modules\Tokens;
use Laragento\Payments\BankAccount;
use Laragento\Payments\Result;
use Tests\TestCase;
use Tests\TestPay;

class PaymentsTest extends TestCase
{
    private const ORDER = ['email' => 'store-payments@example.com', 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate'];

    protected function setUp(): void
    {
        parent::setUp();
        TestPay::reset();
        config(['payments.on' => ['testpay', 'bankaccount'], 'mail.default' => 'array']);
        Tokens::make()->useKey(str_repeat('k', 32));
        Payments::make()->using(new TestPay(['title' => 'Test pay']), new BankAccount);
        $this->setting('sales_email/order/enabled', 1);
        $this->add('24-MB01');
    }

    public function test_a_payment_online(): void
    {
        $this->get('/checkout')->assertOk()->assertSee('Test pay')->assertDontSee('Credit card');
        $url = $this->postJson('/checkout', ['payment' => 'testpay', 'key' => 'k1'] + self::ORDER)->assertOk()->json('url');
        $this->assertStringStartsWith('https://pay.example.com/', $url);
        $this->assertSame($url, $this->postJson('/checkout', ['payment' => 'testpay', 'key' => 'k1'] + self::ORDER)->json('url'), 'the second click');
        $this->assertSame([0, 'pending_payment'], [$this->mails(), $this->order()->state]);

        // the customer has pressed "Back" in the browser
        $this->get('/checkout')->assertRedirect('/checkout/cart');
        $this->get('/checkout/cart')->assertSee('waits for the payment');
        $this->get('/checkout/pay')->assertRedirect($url);
        $this->get('/checkout/paid')->assertRedirect('/checkout/cart');

        TestPay::$says = Result::paid('T-1', 39, 'USD');
        // some providers bring the customer with a form and without the session
        $this->post('/checkout/paid', ['anything' => 1])->assertStatus(303)->assertRedirect('/checkout/paid')->assertCookieMissing(config('session.cookie'));
        $this->get('/checkout/paid')->assertRedirect('/checkout/success');
        $this->get('/checkout/success')->assertOk()->assertSee($this->order()->increment_id)->assertDontSee('pending until');
        // the letters about the order and about the invoice
        $this->assertSame([2, 'processing'], [$this->mails(), $this->order()->state]);
        $this->get('/checkout/cart')->assertDontSee('waits for the payment');
    }

    public function test_the_cart_is_back_without_a_payment(): void
    {
        $this->postJson('/checkout', ['payment' => 'testpay', 'key' => 'k1'] + self::ORDER)->assertOk();
        // a link from another site has no key: the provider is only asked, and the order still waits
        $this->get('/checkout/canceled')->assertRedirect('/checkout/cart');
        $this->get('/checkout/canceled?key=wrong')->assertRedirect('/checkout/cart');
        $this->assertSame('pending_payment', $this->order()->state);
        $this->get('/checkout/canceled?key='.hash_hmac('sha256', $this->order()->increment_id, config('app.key')))->assertRedirect('/checkout/cart');
        $this->get('/checkout/cart')->assertSee('Joust Duffle Bag')->assertDontSee('waits for the payment');
        $this->assertSame([0, 'canceled'], [$this->mails(), $this->order()->state]);

        // the provider does not answer: no order is left, and the same cart can be paid in another way
        TestPay::$isBroken = true;
        $this->postJson('/checkout', ['payment' => 'testpay', 'key' => 'k2'] + self::ORDER)->assertStatus(422)->assertSee('does not work now');
        $this->postJson('/checkout', ['payment' => 'checkmo', 'key' => 'k3'] + self::ORDER)->assertOk()->assertJsonPath('url', route('checkout.success'));
        $this->assertSame(['canceled' => 2, 'new' => 1], DB::table('sales_order')->where('customer_email', self::ORDER['email'])->selectRaw('state, count(*) as n')->groupBy('state')->orderBy('state')->pluck('n', 'state')->map(fn ($n) => (int) $n)->all());
    }

    public function test_a_bank_account(): void
    {
        $this->get('/checkout')->assertOk()->assertSee('name="details[routing]"', false)->assertSee('name="details[account]"', false);
        $details = ['holder' => 'Anna Bond', 'type' => 'savings', 'routing' => '021000022', 'account' => '000123456789'];
        // the number of the account does not go to the session with the other fields
        $this->from('/checkout')->post('/checkout', ['payment' => 'bankaccount', 'details' => $details] + self::ORDER)->assertRedirect('/checkout')->assertSessionHasErrors();
        $this->assertStringNotContainsString('123456789', json_encode(session()->all()));

        $this->postJson('/checkout', ['payment' => 'bankaccount', 'details' => ['routing' => '021000021'] + $details] + self::ORDER)->assertOk()->assertJsonPath('url', route('checkout.success'));
        $this->get('/checkout/success')->assertSee('pending until the money comes');
        $this->assertSame([1, 'pending'], [$this->mails(), $this->order()->status]);
        $mail = Mail::mailer('array')->getSymfonyTransport()->messages()[0]->getOriginalMessage()->getHtmlBody();
        $this->assertStringContainsString('Savings •••• 6789', $mail);
        $this->assertStringNotContainsString('123456789', $mail);

        $number = $this->order()->increment_id;
        $this->artisan('laragento:payments:waiting')->expectsOutput($number)->assertOk();
        $this->artisan('laragento:payments:confirm', ['number' => $number, 'transaction' => 'ACH-1'])->expectsOutput('paid')->assertOk();
        $this->assertSame('processing', $this->order()->state);
    }

    public function test_the_ways_to_pay_are_in_the_settings(): void
    {
        config(['payments.on' => ['bankaccount', 'flitt', 'stripe', 'paypal'], 'payments.methods.flitt.merchant' => 1549901, 'payments.methods.flitt.secret' => 'test',
            'payments.methods.stripe.secret' => null, 'payments.methods.paypal.client_id' => null]);
        (new StoreProvider($this->app))->boot();
        $this->assertSame(['bankaccount', 'flitt'], array_keys(Payments::make()->methods()), 'in this order, and without those that have no keys');
    }

    private function order(): object
    {
        return DB::table('sales_order')->where('customer_email', self::ORDER['email'])->orderByDesc('entity_id')->first();
    }

    private function mails(): int
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->count();
    }
}
