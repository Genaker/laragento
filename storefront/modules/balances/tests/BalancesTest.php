<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laragento\Balances\Balances;
use Laragento\Balances\Credits;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Tests\Enterprise;
use Tests\TestCase;

/** Gift cards, store credit and points. They are on only here, so all the other tests show that nothing of it is there by default */
class BalancesTest extends TestCase
{
    use Enterprise;

    private const EMAIL = 'store-tests@example.com';

    private const PASSWORD = 'Strong-pass-1';

    public function test_a_part_of_an_order_is_paid_with_a_gift_card(): void
    {
        $card = $this->card(1000);
        $this->add('24-MB04');
        $this->get('/checkout')->assertOk()->assertSee('Gift card');
        // small letters and no dashes are the same code
        $this->putJson('/checkout/credit', ['code' => strtolower(str_replace('-', '', $card->code))])->assertOk();
        $numbers = $this->totals();
        $this->assertEquals(29.64, $numbers['total']);
        $this->assertStringContainsString('-$10.00', $numbers['summary']);
        $this->assertStringNotContainsString($card->code, $numbers['summary']);

        $order = $this->order(29.64);
        $this->assertEquals([29.64, 2.64, -10, 32, 5], [$order->base_grand_total, $order->base_tax_amount, $order->base_discount_amount, $order->base_subtotal, $order->base_shipping_amount]);
        $this->assertStringContainsString(substr($card->code, -4), $order->discount_description);
        $this->assertSums($order);
        $this->assertSame(0, $this->left($card->id));

        // the money comes back once
        $this->assertSame(0, $this->settle()['returned']);
        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['state' => 'canceled']);
        $this->assertSame(1, $this->settle()['returned']);
        $this->assertSame(0, $this->settle()['returned']);
        $this->assertSame(1000, $this->left($card->id));
        $this->assertSame([$order->increment_id, $order->increment_id, null], app(Balances::class)->changes($card->id)->pluck('number')->all());
    }

    public function test_the_whole_order_is_paid_with_two_cards(): void
    {
        [$first, $second] = [$this->card(1001), $this->card(10000)];
        $this->add('24-MB04');
        foreach ([$first, $second] as $card) {
            $this->putJson('/checkout/credit', ['code' => $card->code])->assertOk();
        }
        $this->assertEquals(0, $this->totals()['total']);
        $order = $this->order(0);
        $this->assertEquals([0, -39.64], [$order->base_grand_total, $order->base_discount_amount]);
        $this->assertSums($order);
        $this->assertSame([0, 11001 - 3964], [$this->left($first->id), $this->left($second->id)]);
    }

    public function test_an_order_in_another_currency(): void
    {
        $this->allowEur();
        $card = $this->card(1001);
        $this->add('24-MB04', 3);
        $this->post('/change', ['currency' => 'EUR', 'path' => 'checkout']);
        $this->putJson('/checkout/credit', ['code' => $card->code])->assertOk();
        $order = $this->order($this->totals()['total']);
        $this->assertSame('EUR', $order->order_currency_code);
        $this->assertEquals(-10.01, $order->base_discount_amount);
        $this->assertEqualsWithDelta(-5.005, $order->discount_amount, 0.0051);
        $this->assertSums($order);
        $this->assertSame(0, $this->left($card->id));
    }

    public function test_a_card_that_cannot_be_used(): void
    {
        $this->add('24-MB04');
        $balances = app(Balances::class);
        $expired = $balances->find($balances->giftCard(1000, expires: '2020-01-01 00:00:00'));
        $disabled = $this->card(1000);
        $balances->switch($disabled->id, false);
        $empty = $this->card(1000);
        $balances->change($empty->id, -1000, 'changed');
        foreach (['', 'WRONG', $expired->code, $disabled->code, $empty->code] as $code) {
            $this->putJson('/checkout/credit', ['code' => $code])->assertStatus(422);
        }
        $this->assertEquals(39.64, $this->totals()['total']);

        $card = $this->card(1000);
        $this->putJson('/checkout/credit', ['code' => $card->code])->assertOk();
        $this->putJson('/checkout/credit', ['remove' => $card->id])->assertOk();
        $this->assertEquals(39.64, $this->totals()['total']);

        // switched off after it was added
        $this->putJson('/checkout/credit', ['code' => $card->code])->assertOk();
        $this->assertEquals(29.64, $this->totals()['total']);
        $balances->switch($card->id, false);
        $this->place(29.64)->assertStatus(422)->assertSee('prices have changed');
        $this->assertSame(1000, $this->left($card->id));
    }

    public function test_the_same_money_is_not_spent_twice(): void
    {
        $card = $this->card(1000);
        $this->add('24-MB04');
        $this->putJson('/checkout/credit', ['code' => $card->code])->assertOk();
        $this->assertEquals(29.64, $this->totals()['total']);
        // another cart was faster
        app(Balances::class)->change($card->id, -600, 'spent');
        $this->place(29.64)->assertStatus(422);
        $this->assertSame(400, $this->left($card->id));
        $this->order(35.64);
        $this->assertSame(0, $this->left($card->id));

        $this->expectException(ModuleException::class);
        app(Balances::class)->change($card->id, -1, 'spent');
    }

    public function test_store_credit_and_points_of_a_customer(): void
    {
        $this->get('/customer/balance')->assertRedirect('/customer/login');
        $this->add('24-MB04');
        $this->putJson('/checkout/credit', ['kind' => 'points', 'use' => 1])->assertStatus(422);
        [$credit, $points] = $this->customer(500, 1000);
        $this->get('/checkout')->assertSee('Use store credit ($5.00)')->assertSee('Use 1000 points ($10.00)');
        $this->putJson('/checkout/credit', ['kind' => 'store-credit', 'use' => 1])->assertOk();
        $this->putJson('/checkout/credit', ['kind' => 'points', 'use' => 1])->assertOk();
        $this->assertEquals(24.64, $this->totals()['total']);
        $this->putJson('/checkout/credit', ['kind' => 'store-credit', 'use' => 0])->assertOk();
        $this->assertEquals(29.64, $this->totals()['total']);
        // never a gift card by this way
        $this->putJson('/checkout/credit', ['kind' => 'gift-cards', 'use' => 1])->assertStatus(422);

        $order = $this->order(29.64);
        $this->assertSame([500, 0], [$this->left($credit), $this->left($points)]);
        $this->get('/customer/balance')->assertOk()->assertSee('$5.00')->assertSee($order->increment_id);
        $this->get('/customer/account')->assertSee('/customer/balance');
    }

    public function test_the_credit_of_another_customer(): void
    {
        $this->customer(500, 0);
        $other = app(Balances::class)->ofCustomer('store-credit', 1);
        app(Balances::class)->change($other->id, 900, 'given');
        $this->add('24-MB04');
        // even if the row is there
        DB::table('laragento_balance_cart')->insert(['cart_id' => DB::table('quote')->where('customer_email', self::EMAIL)->max('entity_id'), 'balance_id' => $other->id]);
        $this->assertEquals(39.64, $this->totals()['total']);
        $this->from('/customer/balance')->post('/customer/balance/card', ['code' => $other->code])->assertSessionHas('message', 'This gift card is wrong, empty or expired');
    }

    public function test_points_for_an_order(): void
    {
        [, $points] = $this->customer(0, 0);
        $this->add('24-MB04');
        $order = $this->order(39.64);
        $this->assertSame(0, $this->settle()['earned']);
        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['state' => 'complete', 'base_total_paid' => 39.64, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->settle();
        $this->settle();
        $this->assertSame(39, $this->left($points));
        // a part is spent already, so only the rest is taken
        app(Balances::class)->change($points, -30, 'changed');
        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['state' => 'closed']);
        $this->settle();
        $this->settle();
        $this->assertSame(0, $this->left($points));
    }

    public function test_a_gift_card_is_bought(): void
    {
        $this->add('24-MB04', 2);
        $order = $this->order($this->totals()['total']);
        $cards = fn () => DB::table('laragento_balance')->where('email', self::EMAIL)->get();
        $this->settle();
        $this->assertCount(0, $cards());
        DB::table('sales_order')->where('entity_id', $order->entity_id)
            ->update(['state' => 'processing', 'total_paid' => $order->grand_total, 'total_due' => 0, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->settle();
        $this->settle();
        // without the tax, and every card once
        $this->assertEquals([3200, 3200], $cards()->pluck('amount')->all());
        $this->assertStringStartsWith(gmdate('Y-m-d', time() + 30 * 86400), $cards()[0]->expires_at);
        $this->app->terminate();
        $letters = Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($letter) => $letter->toString())->implode("\n");
        $this->assertStringContainsString($cards()[0]->code, $letters);
        $this->assertStringContainsString($cards()[1]->code, $letters);

        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['state' => 'closed']);
        $this->settle();
        $this->assertEquals([0, 0], $cards()->map(fn ($card) => (int) $card->is_active)->all());
    }

    public function test_the_admin_pages(): void
    {
        $this->admin();
        $this->get('/manage/gift-cards')->assertOk()->assertSee('New gift card');
        $this->post('/manage/gift-cards', ['amount' => -5])->assertSessionHasErrors('amount');
        $to = $this->post('/manage/gift-cards', ['amount' => '25.50', 'email' => self::EMAIL, 'until' => gmdate('Y-m-d', time() + 86400 * 9), 'comment' => 'Sorry'])->headers->get('Location');
        $id = (int) basename($to);
        $this->get($to)->assertOk()->assertSee('$25.50')->assertSee('Sorry')->assertSee('laragento-admin');
        $this->post("/manage/balances/{$id}", ['amount' => -5.5, 'comment' => 'By phone']);
        $this->post("/manage/balances/{$id}", ['amount' => 5])->assertSessionHasErrors('comment');
        $this->post("/manage/balances/{$id}", ['amount' => -100, 'comment' => 'Too much']);
        $this->assertSame(2000, $this->left($id));
        $this->post("/manage/balances/{$id}", ['active' => 0]);
        $this->getJson('/manage/gift-cards/data?filters='.urlencode(json_encode(['email' => self::EMAIL])))->assertOk()->assertSee('$20.00')->assertSee('Disabled');

        $to = $this->post('/manage/customers/1/points')->headers->get('Location');
        $this->post('/manage/balances/'.basename($to), ['amount' => 50, 'comment' => 'Birthday']);
        $this->get($to)->assertOk()->assertSee('+50')->assertDontSee('$50');
        $this->getJson('/manage/balances/data')->assertOk()->assertSee('50');
        $this->get('/manage/customers/1')->assertOk()->assertSee('/manage/customers/1/store-credit');
        $this->post('/manage/customers/0/points')->assertNotFound();
    }

    public function test_an_admin_without_the_right(): void
    {
        $card = $this->card(1000);
        $this->post("/manage/balances/{$card->id}", ['amount' => 5, 'comment' => 'x'])->assertRedirect('/manage/login');
        $this->admin('Magento_Sales::sales_order');
        $this->get('/manage/orders')->assertOk()->assertDontSee('/manage/gift-cards');
        $this->post('/manage/gift-cards', ['amount' => 5])->assertForbidden();
        $this->post("/manage/balances/{$card->id}", ['amount' => 5, 'comment' => 'x'])->assertForbidden();
        $this->post('/manage/customers/1/points')->assertForbidden();
        $this->assertSame(1000, $this->left($card->id));
    }

    private function card(int $cents): object
    {
        return app(Balances::class)->find(app(Balances::class)->giftCard($cents));
    }

    private function left(int $id): int
    {
        return (int) app(Balances::class)->find($id)->amount;
    }

    private function settle(): array
    {
        return app(Credits::class)->settle();
    }

    /** @return int[] the store credit and the points of a new customer who is logged in */
    private function customer(int $credit, int $points): array
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertSessionHasNoErrors();
        $id = (int) DB::table('customer_entity')->where('email', self::EMAIL)->value('entity_id');
        $ids = [];
        foreach (['store-credit' => $credit, 'points' => $points] as $kind => $amount) {
            $ids[] = $balance = (int) app(Balances::class)->ofCustomer($kind, $id)->id;
            $amount && app(Balances::class)->change($balance, $amount, 'given');
        }

        return $ids;
    }

    private function totals(): array
    {
        return $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate'])->assertOk()->json();
    }

    private function place(float $total)
    {
        return $this->postJson('/checkout', ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'total' => $total]);
    }

    private function order(float $total): object
    {
        $this->place($total)->assertOk();

        return DB::table('sales_order')->where('customer_email', self::EMAIL)->orderByDesc('entity_id')->first();
    }

    /** As Magento counts: the parts make the total, and the discounts of the items and of the delivery make the discount */
    private function assertSums(object $order): void
    {
        foreach (['', 'base_'] as $of) {
            $total = $order->{"{$of}subtotal"} + $order->{"{$of}shipping_amount"} + $order->{"{$of}tax_amount"} + $order->{"{$of}discount_amount"} + $order->{"{$of}discount_tax_compensation_amount"};
            $this->assertEqualsWithDelta($order->{"{$of}grand_total"}, $total, 0.00001);
            $items = DB::table('sales_order_item')->where('order_id', $order->entity_id)->sum("{$of}discount_amount");
            $this->assertEqualsWithDelta(-$order->{"{$of}discount_amount"}, $items + $order->{"{$of}shipping_discount_amount"}, 0.00001);
        }
    }
}
