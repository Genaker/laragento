<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laragento\Events\OrderCanceled;
use Laragento\Events\OrderPaid;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;
use Laragento\Modules\Payments;
use Laragento\Modules\Secrets;
use Laragento\Modules\Tokens;
use Laragento\Payments\BankAccount;
use Laragento\Payments\GatewayException;
use Laragento\Payments\Result;
use Tests\TestCase;
use Tests\TestForm;
use Tests\TestPay;

/** That the orders are the same as from Magento is in tests/payments-in-magento.php; the SDKs of the providers are in PaymentProvidersTest */
class PaymentsTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'laragento-payments@example.com';

    private const BACK = 'https://shop.example.com/back';

    private const ADDRESS = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main St', 'city' => 'Calder', 'region_id' => 33,
        'postcode' => '49628-7978', 'country_id' => 'US', 'telephone' => '555-1234',
    ];

    private const ACCOUNT = ['holder' => 'Anna Bond', 'type' => 'checking', 'routing' => '021000021', 'account' => '000123456789'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        Tokens::make()->useKey('0123456789abcdef0123456789abcdef');
        DB::table('salesrule')->update(['is_active' => 0]);
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'carriers/tablerate/active'], ['value' => 0]);
        DB::table('cataloginventory_stock_item')->where('product_id', $this->product())->update(['qty' => 10, 'is_in_stock' => 1]);
        TestPay::reset();
        TestForm::reset();
        Payments::make()->using(new TestPay(['title' => 'Test pay']), new TestForm, new BankAccount);
    }

    protected function tearDown(): void
    {
        Payments::make()->using();
        parent::tearDown();
    }

    public function test_an_order_is_paid_once(): void
    {
        Event::fake([OrderPaid::class]);
        $number = $this->order();
        $this->assertSame(['pending_payment', 0], [$this->row($number)->state, (int) $this->row($number)->send_email]);
        $url = Payments::make()->start($number, self::BACK, null, 'https://shop.example.com/notify');
        $this->assertStringStartsWith('https://pay.example.com/', $url);
        $this->assertSame($url, Payments::make()->start($number, self::BACK), 'the second click opens the same page');
        $this->assertSame([39.0, 'USD', self::BACK], [TestPay::$started->amount, TestPay::$started->currency, TestPay::$started->cancel]);
        $this->assertSame('open', Payments::make()->sync($number));

        TestPay::$says = Result::processing();
        $this->assertSame('processing', Payments::make()->sync($number));
        TestPay::$says = Result::paid('T-1', 39, 'usd', ['Card' => 'Visa •••• 4242']);
        $this->assertSame(['paid', 'paid'], [Payments::make()->sync($number), Payments::make()->sync($number)]);
        $row = $this->row($number);
        $this->assertSame(['processing', 39.0, 0.0], [$row->state, (float) $row->total_paid, (float) $row->total_due]);
        $this->assertSame([1, 1], [DB::table('sales_invoice')->where('order_id', $row->entity_id)->count(), DB::table('sales_payment_transaction')->where('order_id', $row->entity_id)->count()]);
        $this->assertNull(Payments::make()->start($number, self::BACK), 'nothing to pay any more');
        $this->assertSame('paid', Payments::make()->cancel($number));
        Event::assertDispatchedTimes(OrderPaid::class, 1);
    }

    public function test_a_declined_payment_gives_the_products_and_the_cart_back(): void
    {
        Event::fake([OrderCanceled::class]);
        $cart = $this->cart();
        $before = $this->stock();
        $number = $this->order(cart: $cart);
        $this->assertSame($before - 1, $this->stock());
        Payments::make()->start($number, self::BACK);
        TestPay::$says = Result::failed('Not enough money');
        $this->assertSame('canceled', Payments::make()->sync($number));
        $this->assertSame($before, $this->stock());
        $this->assertSame(1, (int) $cart->refresh()->is_active);
        $this->assertStringContainsString('Not enough money', $this->comments($number));
        Event::assertDispatchedTimes(OrderCanceled::class, 1);
        $this->assertNotSame($number, $this->order(cart: $cart), 'the same cart is ordered again');
    }

    public function test_the_customer_leaves(): void
    {
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        $this->assertSame('canceled', Payments::make()->cancel($number));
        $this->assertSame(['start', 'close', 'last check'], TestPay::$asked, 'first nobody can pay, then the last look');

        // paid in the last moment
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        TestPay::$says = Result::paid('T-2', 39, 'USD');
        $this->assertSame('paid', Payments::make()->cancel($number));

        // without an answer nothing is canceled
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        TestPay::$isBroken = true;
        try {
            Payments::make()->cancel($number);
            $this->fail('no exception');
        } catch (GatewayException) {
            $this->assertSame('pending_payment', $this->row($number)->state);
        }
    }

    public function test_money_that_is_late_or_wrong(): void
    {
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        Payments::make()->cancel($number);
        TestPay::$says = Result::paid('T-3', 39, 'USD');
        $this->assertSame(['canceled', 'canceled'], [Payments::make()->sync($number), Payments::make()->sync($number)]);
        $this->assertSame(['refund 39 USD'], array_values(array_filter(TestPay::$asked, fn ($one) => str_starts_with($one, 'refund'))), 'it goes back once');

        foreach ([[1, 'USD'], [39, 'EUR']] as $i => [$amount, $currency]) {
            TestPay::$says = null;
            $number = $this->order();
            Payments::make()->start($number, self::BACK);
            TestPay::$says = Result::paid("T-wrong-{$i}", $amount, $currency);
            $this->assertSame('processing', Payments::make()->sync($number));
            $this->assertSame(['payment_review', 'fraud', 0], [$this->row($number)->state, $this->row($number)->status, DB::table('sales_invoice')->where('order_id', $this->row($number)->entity_id)->count()]);
        }
    }

    public function test_money_that_went_back_does_not_pay(): void
    {
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        TestPay::$says = Result::paid('T-back', 39, 'USD')->returned();
        $this->assertSame('canceled', Payments::make()->sync($number));
        $this->assertSame(0, DB::table('sales_invoice')->where('order_id', $this->row($number)->entity_id)->count());
    }

    public function test_a_page_that_was_opened_before(): void
    {
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        $payment = fn () => json_decode(DB::table('sales_order_payment')->where('parent_id', $this->row($number)->entity_id)->value('additional_information'), true);
        $first = $payment()['gateway_payment'];
        // its time is over, and the customer opens the payment again
        DB::table('sales_order_payment')->where('parent_id', $this->row($number)->entity_id)->update(['additional_information' => json_encode(['gateway_until' => time() + 30] + $payment())]);
        Payments::make()->start($number, self::BACK);
        $this->assertSame([$first], $payment()['gateway_old']);
        $this->assertNotSame($first, $payment()['gateway_payment']);
        $this->assertContains('close', TestPay::$asked);
        // the money comes to the first page: the order knows it
        TestPay::$says = Result::paid('T-old', 39, 'USD');
        $this->postJson('/api/payments/testpay/webhook', ['payment' => $first], ['Signature' => 'good'])->assertOk();
        $this->assertSame('processing', $this->row($number)->state);
    }

    public function test_money_on_an_old_page_of_a_canceled_order(): void
    {
        [$number, $first] = $this->openedTwice();
        // the customer has paid there and presses "cancel": the order is paid
        TestPay::$saysOf = [$first => Result::paid('T-old', 39, 'USD')];
        $this->assertSame('paid', Payments::make()->cancel($number));

        // the money comes after it is canceled: the payment that was paid goes back, not the last one
        [$number, $first] = $this->openedTwice();
        $this->assertSame('canceled', Payments::make()->cancel($number));
        TestPay::$saysOf = [$first => Result::paid('T-late', 39, 'USD')];
        $this->assertSame('canceled', Payments::make()->sync($number));
        $this->assertSame($first, TestPay::$refunded);
    }

    public function test_a_currency_without_cents(): void
    {
        $number = $this->order();
        DB::table('sales_order')->where('increment_id', $number)->update(['grand_total' => 38.5, 'order_currency_code' => 'JPY']);
        Payments::make()->start($number, self::BACK);
        // the provider has rounded the sum, that is not a fraud
        TestPay::$says = Result::paid('T-yen', 39, 'JPY');
        $this->assertSame('paid', Payments::make()->sync($number));
    }

    /** @return array{string, string} the number, and the payment of its first page, whose time is over */
    private function openedTwice(): array
    {
        TestPay::reset();
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        $row = DB::table('sales_order_payment')->where('parent_id', $this->row($number)->entity_id);
        $about = json_decode($row->value('additional_information'), true);
        $row->update(['additional_information' => json_encode(['gateway_until' => time() + 30] + $about)]);
        Payments::make()->start($number, self::BACK);

        return [$number, $about['gateway_payment']];
    }

    public function test_an_order_with_nothing_to_pay(): void
    {
        $id = DB::table('salesrule')->insertGetId(['name' => 'Laragento test', 'is_active' => 1, 'simple_action' => 'by_percent', 'discount_amount' => 100,
            'coupon_type' => 1, 'stop_rules_processing' => 0, 'apply_to_shipping' => 1], 'rule_id');
        DB::table('salesrule_website')->insert(['rule_id' => $id, 'website_id' => 1]);
        DB::table('salesrule_customer_group')->insert(['rule_id' => $id, 'customer_group_id' => 0]);
        Event::fake([OrderPaid::class]);
        $number = $this->order();
        $order = $this->row($number);
        // the provider has nothing to take, so the order does not wait for it and is paid, with an invoice
        $this->assertEquals([0, 'processing', 1], [$order->grand_total, $order->state, DB::table('sales_invoice')->where('order_id', $order->entity_id)->count()]);
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->assertNotContains('start', TestPay::$asked);
    }

    public function test_a_message_of_the_provider(): void
    {
        $number = $this->order();
        Payments::make()->start($number, self::BACK);
        $id = json_decode(DB::table('sales_order_payment')->where('parent_id', $this->row($number)->entity_id)->value('additional_information'), true)['gateway_payment'];
        TestPay::$says = Result::paid('T-4', 39, 'USD');
        $this->postJson('/api/payments/testpay/webhook', ['payment' => $id], ['Signature' => 'bad'])->assertStatus(400);
        $this->assertSame('pending_payment', $this->row($number)->state);
        $this->postJson('/api/payments/testpay/webhook', ['payment' => 'of-another-shop'], ['Signature' => 'good'])->assertOk();
        $this->postJson('/api/payments/testpay/webhook', ['payment' => $id], ['Signature' => 'good'])->assertOk()->assertJson(['received' => true]);
        $this->assertSame('processing', $this->row($number)->state);
        $this->postJson('/api/payments/bankaccount/webhook')->assertNotFound();
        $this->postJson('/api/payments/nothing/webhook')->assertNotFound();
    }

    public function test_nobody_has_paid_in_time(): void
    {
        [$old, $new] = [$this->order(), $this->order()];
        DB::table('sales_order')->where('increment_id', $old)->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
        $result = Payments::make()->expire();
        $this->assertSame('canceled', $result[$old]);
        $this->assertArrayNotHasKey($new, $result);
    }

    public function test_an_order_through_the_api(): void
    {
        $cart = Carts::make()->maskedId($this->cart());
        $order = ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'testpay'];
        $this->getJson("/api/carts/{$cart}/payment")->assertNotFound();
        $this->postJson("/api/carts/{$cart}/order", $order)->assertStatus(422)->assertSee('return_url');
        $this->postJson("/api/carts/{$cart}/order", ['return_url' => 'javascript:alert(1)'] + $order)->assertStatus(422);
        $order += ['return_url' => self::BACK, 'cancel_url' => 'https://shop.example.com/cart'];

        TestPay::$isBroken = true;
        $this->postJson("/api/carts/{$cart}/order", $order, ['Idempotency-Key' => 'one'])->assertStatus(502);
        TestPay::$isBroken = false;
        $first = $this->postJson("/api/carts/{$cart}/order", $order, ['Idempotency-Key' => 'one'])->assertCreated()->json();
        $this->assertStringEndsWith('/api/payments/testpay/webhook', TestPay::$started->notify);
        $this->assertSame($first, $this->postJson("/api/carts/{$cart}/order", $order, ['Idempotency-Key' => 'one'])->assertOk()->json(), 'the same order and the same page');
        $this->getJson("/api/carts/{$cart}/payment")->assertOk()->assertExactJson(['number' => $first['number'], 'state' => 'open']);
        $this->deleteJson("/api/carts/{$cart}/payment")->assertOk()->assertJsonPath('state', 'canceled');
        $this->getJson("/api/carts/{$cart}")->assertOk()->assertJsonPath('qty', 1);

        $this->postJson("/api/carts/{$cart}/order", $order)->assertCreated();
        TestPay::$says = Result::paid('T-5', 39, 'USD');
        $this->getJson("/api/carts/{$cart}/payment")->assertOk()->assertJsonPath('state', 'paid');
    }

    public function test_a_card_on_our_page(): void
    {
        $number = $this->order('testform');
        $url = Payments::make()->start($number, self::BACK, 'https://shop.example.com/cart');
        $this->assertStringContainsString("/api/payments/testform/page/{$number}-", $url);
        $this->get($url)->assertOk()->assertSee('<i>39 USD</i>', false)->assertSee('$39.00')->assertSee('https://shop.example.com/cart')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($url.'0')->assertNotFound();
        $this->get(str_replace('testform', 'testpay', $url))->assertNotFound();
        $this->postJson($url.'0', ['nonce' => 'good'])->assertNotFound();

        $this->postJson($url, ['nonce' => 'bad'])->assertOk()->assertExactJson(['message' => 'The card was declined']);
        $this->postJson($url, ['nonce' => 'bad'], ['Accept-Language' => 'xx'])->assertOk()->assertJsonMissingPath('url');
        $this->assertSame('open', Payments::make()->known($number), 'another card can be tried');
        $this->postJson($url, ['nonce' => 'good', 'ip' => '203.0.113.9'])->assertOk()->assertExactJson(['url' => self::BACK]);
        $this->assertSame('127.0.0.1', TestForm::$ip, 'the address is the true one, not from the form');
        $this->assertSame('paid', Payments::make()->known($number));
        $this->postJson($url, ['nonce' => 'good'])->assertOk()->assertExactJson(['url' => self::BACK]);
        $this->get($url)->assertRedirect(self::BACK);
        $this->assertSame(3, TestForm::$asked, 'the money is taken once');
        $this->assertSame(1, DB::table('sales_invoice')->where('order_id', $this->row($number)->entity_id)->count());
    }

    public function test_a_card_with_a_lost_answer_and_with_many_attempts(): void
    {
        $url = Payments::make()->start($number = $this->order('testform'), self::BACK);
        $this->postJson($url, ['nonce' => 'lost'])->assertOk()->assertJsonMissingPath('url');
        $this->postJson($url, ['nonce' => 'good'])->assertOk()->assertExactJson(['url' => self::BACK]);
        $this->assertSame(['paid', 1], [Payments::make()->known($number), TestForm::$asked], 'the first payment is found');

        $url = Payments::make()->start($number = $this->order('testform'), self::BACK, 'https://shop.example.com/cart');
        foreach (range(1, 4) as $try) {
            $this->postJson($url, ['nonce' => 'bad'])->assertJsonPath('message', 'The card was declined');
        }
        $this->postJson($url, ['nonce' => 'bad'])->assertExactJson(['url' => 'https://shop.example.com/cart']);
        $this->assertSame('canceled', Payments::make()->known($number));
        $this->postJson($url, ['nonce' => 'good'])->assertOk()->assertExactJson(['url' => self::BACK]);
        $this->assertSame(6, TestForm::$asked, 'a canceled order takes no money');
    }

    public function test_a_bank_account(): void
    {
        $ways = collect($this->getJson('/api/payments?currency=USD')->json())->keyBy('code');
        $this->assertSame(['holder', 'type', 'routing', 'account'], array_keys($ways['bankaccount']['fields']));
        $this->assertNotContains('bankaccount', array_column($this->getJson('/api/payments?currency=EUR')->json(), 'code'), 'only dollars');

        foreach (['holder' => '', 'type' => 'other', 'routing' => '021000022', 'account' => '12a4'] as $field => $wrong) {
            try {
                $this->order('bankaccount', [$field => $wrong] + self::ACCOUNT);
                $this->fail("{$field} is not checked");
            } catch (ModuleException) {
                $this->assertSame(0, DB::table('sales_order')->where('customer_email', self::EMAIL)->count());
            }
        }
        $number = $this->order('bankaccount', self::ACCOUNT);
        $this->assertSame(['new', 'pending'], [$this->row($number)->state, $this->row($number)->status]);
        $this->assertContains($number, Payments::make()->waiting('bankaccount'));
        $this->assertEquals(self::ACCOUNT, Payments::make()->account($number));

        // the whole number is nowhere, only encrypted
        $row = DB::table('sales_order_payment')->where('parent_id', $this->row($number)->entity_id)->first();
        $this->assertSame('6789', $row->cc_last_4);
        $this->assertStringNotContainsString('123456789', json_encode($row));
        $this->assertSame('Checking •••• 6789', Orders::make()->get($number, 'payment')['payment']['account']);

        // our process has asked the bank
        $this->assertSame(['paid', 'paid'], [Payments::make()->confirm($number, 'ACH-7'), Payments::make()->confirm($number, 'ACH-7')]);
        $this->assertSame(1, DB::table('sales_invoice')->where('order_id', $this->row($number)->entity_id)->count());
        $this->assertNotContains($number, Payments::make()->waiting('bankaccount'));
        $this->assertSame('paid', Payments::make()->decline($number), 'a paid order is not canceled');

        $number = $this->order('bankaccount', self::ACCOUNT);
        $this->assertSame('canceled', Payments::make()->decline($number, 'No such account'));
        $this->assertNull(Payments::make()->account($number), 'and the number of the account is erased');

        $number = $this->order('bankaccount', self::ACCOUNT);
        $this->assertSame(['processing', 'payment_review'], [Payments::make()->confirm($number, 'ACH-8', 10), $this->row($number)->state]);
    }

    public function test_secrets(): void
    {
        $old = Secrets::make()->encrypt('text');
        $this->assertStringStartsWith('0:3:', $old);
        Tokens::make()->useKey("0123456789abcdef0123456789abcdef\nbase64".base64_encode(str_repeat('k', 32)));
        $this->assertStringStartsWith('1:3:', Secrets::make()->encrypt('text'));
        $this->assertSame(['text', 'text'], [Secrets::make()->decrypt($old), Secrets::make()->decrypt(Secrets::make()->encrypt('text'))]);
        $this->assertSame([null, null, null], array_map(Secrets::make()->decrypt(...), ['', 'text', substr($old, 0, -6).'AAAA==']));
    }

    // inside

    private function cart(): Quote
    {
        $cart = Carts::make()->create();
        Carts::make()->add($cart, '24-MB01', 1);

        return $cart;
    }

    private function order(string $payment = 'testpay', array $details = [], ?Quote $cart = null): string
    {
        return Checkout::make()->place($cart ?? $this->cart(), self::EMAIL, self::ADDRESS, 'flatrate_flatrate', $payment, details: $details);
    }

    private function row(string $number): object
    {
        return DB::table('sales_order')->where('increment_id', $number)->first();
    }

    private function product(): int
    {
        return (int) DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
    }

    /** With several stocks Magento counts the reservations, without them the quantity */
    private function stock(): int
    {
        $reserved = DB::getSchemaBuilder()->hasTable('inventory_reservation') ? DB::table('inventory_reservation')->where('sku', '24-MB01')->sum('quantity') : 0;

        return (int) (DB::table('cataloginventory_stock_item')->where('product_id', $this->product())->value('qty') + $reserved);
    }

    private function comments(string $number): string
    {
        return DB::table('sales_order_status_history')->where('parent_id', $this->row($number)->entity_id)->pluck('comment')->implode("\n");
    }
}
