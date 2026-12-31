<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laragento\Modules\Customers;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    private const EMAIL = 'store-tests@example.com';

    public function test_a_cart(): void
    {
        $this->get('/checkout/cart')->assertOk()->assertSee('You have no items in your shopping cart.');
        $this->get('/checkout')->assertRedirect('/checkout/cart');

        $this->add('24-MB01', 2)->assertOk()->assertJsonPath('count', 2);
        $colors = DB::table('eav_attribute_option_value as v')->join('eav_attribute_option as o', 'o.option_id', '=', 'v.option_id')
            ->join('eav_attribute as a', 'a.attribute_id', '=', 'o.attribute_id')->where('v.store_id', 0)
            ->whereIn('a.attribute_code', ['color', 'size'])->whereIn('v.value', ['Black', 'M'])->pluck('v.option_id', 'a.attribute_code')->all();
        $this->add('MH01', 1, $colors)->assertOk()->assertJsonPath('count', 3)->assertSee('Black');
        $this->get('/checkout/cart')->assertOk()->assertSee('$68.00')->assertSee('$52.00')->assertSee('$120.00');

        // without a color, too many, nothing
        $this->add('MH01')->assertStatus(422);
        $this->add('24-MB01', 100)->assertStatus(422);
        $this->from('/joust-duffle-bag.html')->post('/checkout/cart', ['product' => $this->id('24-MB01'), 'qty' => 100])
            ->assertRedirect('/joust-duffle-bag.html')->assertSessionHasErrors();

        $this->putJson('/checkout/cart', ['items' => ['24-MB01' => 1]])->assertOk()->assertJsonPath('count', 2);
        $this->put('/checkout/cart', ['items' => ['24-MB01' => 0, 'MH01-M-Black' => 0]])->assertRedirect();
        $this->get('/checkout/cart')->assertSee('You have no items in your shopping cart.');
    }

    public function test_a_coupon(): void
    {
        $this->coupon();
        $this->add('24-MB01');
        $this->putJson('/checkout/coupon', ['code' => 'WRONG'])->assertStatus(422);
        $this->put('/checkout/coupon', ['code' => 'TEN'])->assertSessionHas('message');
        $this->get('/checkout/cart')->assertSee('-$3.40');
        $this->put('/checkout/coupon', ['remove' => 1]);
        $this->get('/checkout/cart')->assertDontSee('-$3.40');
    }

    public function test_a_coupon_stays_after_the_login(): void
    {
        $this->coupon();
        Customers::make()->register('store-tests@example.com', 'Strong-pass-1', 'Anna', 'Bond');
        $this->add('24-MB01');
        $this->put('/checkout/coupon', ['code' => 'TEN'])->assertSessionHas('message');
        $this->post('/customer/login', ['email' => 'store-tests@example.com', 'password' => 'Strong-pass-1'])->assertRedirect('/customer/account');
        $this->get('/checkout/cart')->assertSee('-$3.40');
    }

    private function coupon(): void
    {
        $rule = DB::table('salesrule')->insertGetId([
            'name' => 'Ten', 'is_active' => 1, 'simple_action' => 'by_percent', 'discount_amount' => 10, 'coupon_type' => 2, 'stop_rules_processing' => 0,
        ], 'rule_id');
        DB::table('salesrule_website')->insert(['rule_id' => $rule, 'website_id' => 1]);
        DB::table('salesrule_customer_group')->insert([['rule_id' => $rule, 'customer_group_id' => 0], ['rule_id' => $rule, 'customer_group_id' => 1]]);
        DB::table('salesrule_coupon')->insert(['rule_id' => $rule, 'code' => 'TEN', 'is_primary' => 1, 'type' => 0]);
    }

    public function test_an_order_of_a_guest(): void
    {
        $this->add('24-MB04');
        $this->get('/checkout')->assertOk()->assertSee('Place Order')->assertSee('Credit card');
        // the tax is known when the address is known
        $numbers = $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate'])->assertOk()->json();
        $this->assertEquals(39.64, $numbers['total']);
        $this->assertStringContainsString('$2.64', $numbers['summary']);

        $order = ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'total' => 39.64];
        $orders = fn () => DB::table('sales_order')->where('customer_email', self::EMAIL)->count();
        $this->postJson('/checkout', ['payment' => 'card'] + $order)->assertStatus(422)->assertSee('declined');
        $this->postJson('/checkout', ['total' => 1] + $order)->assertStatus(422)->assertSee('prices have changed');
        $this->postJson('/checkout', ['address' => ['postcode' => ''] + self::ADDRESS] + $order)->assertStatus(422);
        $this->postJson('/checkout', ['email' => 'wrong'] + $order)->assertStatus(422);
        $this->postJson('/checkout', ['payment' => 'free'] + $order)->assertStatus(422);
        $this->assertSame(0, $orders());

        $this->postJson('/checkout', $order)->assertOk()->assertJsonPath('url', route('checkout.success'));
        $this->assertSame(1, $orders());
        $this->get('/checkout/success')->assertSee('Thank you for your purchase!')
            ->assertSee(DB::table('sales_order')->where('customer_email', self::EMAIL)->value('increment_id'));
        // the second click
        $this->postJson('/checkout', $order)->assertStatus(422);
        $this->assertSame(1, $orders());
    }

    public function test_the_email_about_an_order(): void
    {
        config(['mail.default' => 'array']);
        $this->setting('sales_email/order/enabled', 1);
        $sent = fn () => Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($one) => $one->getOriginalMessage());
        $order = ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'];
        $this->add('24-MB01');
        $this->postJson('/checkout', $order)->assertOk();
        $this->assertCount(1, $sent());
        $number = DB::table('sales_order')->where('customer_email', self::EMAIL)->value('increment_id');
        $this->assertStringContainsString("#{$number}", $sent()[0]->getHtmlBody());
        $this->assertStringContainsString('http://localhost', $sent()[0]->getHtmlBody());

        // the language of the view where the order is made
        $this->secondStoreView();
        $this->post('/change', ['store' => 'uk', 'path' => '']);
        $this->add('24-MB01');
        $this->postJson('/checkout', $order)->assertOk();
        $this->assertStringContainsString('Ваше замовлення', $sent()[1]->getSubject());
        foreach (['Спосіб оплати', 'Одержувач', 'Спортивна сумка', 'Товари'] as $text) {
            $this->assertStringContainsString($text, $sent()[1]->getHtmlBody());
        }

        // a broken mail server is not a broken order
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'nothing']]);
        $this->add('24-MB01');
        $this->postJson('/checkout', $order)->assertOk();
        $this->assertSame(3, DB::table('sales_order')->where('customer_email', self::EMAIL)->count());
        $this->assertSame(1, DB::table('sales_order')->where('customer_email', self::EMAIL)->whereNull('email_sent')->count());
    }

    public function test_another_billing_address_and_a_form_without_javascript(): void
    {
        $this->add('24-MB01');
        $this->post('/checkout', [
            'email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'banktransfer',
            'same' => 0, 'billing' => ['city' => 'Detroit'] + self::ADDRESS,
        ])->assertRedirect('/checkout/success');
        $order = DB::table('sales_order')->where('customer_email', self::EMAIL)->value('entity_id');
        $this->assertEquals(['billing' => 'Detroit', 'shipping' => 'Calder'], DB::table('sales_order_address')->where('parent_id', $order)->pluck('city', 'address_type')->all());
    }

    public function test_a_deleted_product_can_be_taken_out_of_the_cart(): void
    {
        $this->add('24-MB01');
        $this->add('24-MB04');
        DB::table('catalog_product_entity')->where('sku', '24-MB01')->delete();
        $this->get('/checkout/cart')->assertOk()->assertSee('24-MB01 has no price')->assertDontSee('Apply Discount Code');
        $line = DB::table('quote_item')->where('sku', '24-MB01')->orderByDesc('item_id')->value('item_id');
        $this->putJson('/checkout/cart', ['lines' => [$line => 0]])->assertOk();
        $this->get('/checkout/cart')->assertOk()->assertSee('Apply Discount Code')->assertDontSee('has no price');
    }

    public function test_products_of_a_group_come_together_or_not_at_all(): void
    {
        DB::table('cataloginventory_stock_item')->where('product_id', $this->id('24-MB04'))->update(['qty' => 0, 'is_in_stock' => 0]);
        $this->postJson('/checkout/cart', ['products' => [$this->id('24-MB01') => 1, $this->id('24-MB04') => 1]])->assertStatus(422);
        $this->get('/checkout/cart')->assertOk()->assertDontSee('Joust Duffle Bag');
    }
}
