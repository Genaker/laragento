<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Checkout;
use Laragento\Modules\Customers;
use Laragento\Modules\Settings;
use Tests\Enterprise;
use Tests\TestCase;

/** The customer leaves a phone or an e-mail, and the order with "Call to order" is there for an admin to call back */
class OneClickTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'one-click';
    }

    private function order(): object
    {
        return DB::table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')
            ->join('sales_order_address as a', fn ($join) => $join->on('a.parent_id', '=', 'o.entity_id')->where('a.address_type', 'billing'))
            ->orderByDesc('o.entity_id')->first(['o.entity_id', 'o.state', 'o.customer_id', 'o.customer_email', 'o.customer_is_guest', 'p.method', 'p.additional_information',
                'a.firstname', 'a.lastname', 'a.telephone']);
    }

    private function mistake(array $fields): string
    {
        $this->post('/one-click', $fields)->assertSessionHasErrors();

        return session('errors')->first();
    }

    public function test_a_visitor_leaves_a_phone(): void
    {
        $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('Buy in one click');
        $this->post('/one-click/add', ['product' => $this->id('24-MB01'), 'qty' => 2])->assertRedirect('/one-click');
        $this->get('/checkout/cart')->assertOk()->assertSee('Order in one click');
        $this->get('/one-click')->assertOk()->assertSee('Joust Duffle Bag × 2')->assertSee('id="one-click-phone"', false)->assertDontSee('id="one-click-email"', false);
        $before = DB::table('sales_order')->count();
        $this->post('/one-click', ['name' => 'Anna Maria Bond', 'phone' => '+380 50 123 45 67', 'comment' => 'After 6 pm', 'email' => 'not-asked@example.com', 'key' => 'k1'])
            ->assertSessionHasNoErrors()->assertRedirect('/checkout/success');
        $this->assertSame($before + 1, DB::table('sales_order')->count());
        $order = $this->order();
        // nobody has asked for an e-mail: the letter about the order comes to the shop
        $shop = Settings::make()->get('trans_email/ident_sales/email');
        $this->assertSame(['new', 'checkmo', 'Anna', 'Maria Bond', '+380 50 123 45 67', 1, $shop],
            [$order->state, $order->method, $order->firstname, $order->lastname, $order->telephone, (int) $order->customer_is_guest, $order->customer_email]);
        $this->assertSame('Check / Money order', json_decode($order->additional_information, true)['method_title']);
        $comment = DB::table('sales_order_status_history')->where('parent_id', $order->entity_id)->orderByDesc('entity_id')->value('comment');
        $this->assertStringContainsString('+380 50 123 45 67', $comment);
        $this->assertStringContainsString('After 6 pm', $comment);
        $this->get('/checkout/success')->assertOk();
        // the same request again makes no second order, and the cart is empty
        $this->post('/one-click', ['name' => 'Anna Maria Bond', 'phone' => '+380 50 123 45 67', 'key' => 'k1'])->assertRedirect('/checkout/success');
        $this->assertSame($before + 1, DB::table('sales_order')->count());
        $this->get('/one-click')->assertRedirect('/checkout/cart');
    }

    public function test_what_the_customer_has_to_leave(): void
    {
        $this->add('24-MB01');
        $this->assertSame('Write a phone number, such as +380 50 123 45 67', $this->mistake(['name' => 'Anna']));
        $this->assertSame('Write a phone number, such as +380 50 123 45 67', $this->mistake(['name' => 'Anna', 'phone' => '12-ab']));
        $this->assertSame('Write your name', $this->mistake(['phone' => '+380501234567']));
        config(['one_click.contact' => 'any', 'one_click.name' => false, 'one_click.comment' => false]);
        $this->get('/one-click')->assertSee('id="one-click-phone"', false)->assertSee('id="one-click-email"', false)->assertDontSee('id="one-click-name"', false)->assertDontSee('id="one-click-comment"', false);
        $this->assertSame('Write a phone number or an e-mail address', $this->mistake([]));
        $this->assertSame('Write an e-mail address', $this->mistake(['email' => 'anna']));
        config(['one_click.contact' => 'both']);
        $this->assertSame('Write an e-mail address', $this->mistake(['phone' => '+380501234567']));
        config(['one_click.contact' => 'email']);
        $this->get('/one-click')->assertDontSee('id="one-click-phone"', false);
        $this->post('/one-click', ['email' => 'anna@example.com', 'phone' => 'not asked'])->assertSessionHasNoErrors()->assertRedirect('/checkout/success');
        $order = $this->order();
        $this->assertSame(['anna@example.com', '-', '-', '-'], [$order->customer_email, $order->firstname, $order->lastname, $order->telephone]);
    }

    public function test_a_customer_who_is_logged_in(): void
    {
        $customer = Customers::make()->register('one-click@example.com', 'Strong-pass-1', 'John', 'Smith');
        $this->post('/customer/login', ['email' => 'one-click@example.com', 'password' => 'Strong-pass-1'])->assertSessionHasNoErrors();
        $this->post('/one-click/add', ['product' => $this->id('24-MB01')])->assertRedirect('/one-click');
        $this->get('/one-click')->assertOk()->assertSee('value="John Smith"', false);
        $this->post('/one-click', ['name' => 'John Smith', 'phone' => '050 123 45 67'])->assertSessionHasNoErrors()->assertRedirect('/checkout/success');
        $order = $this->order();
        $this->assertEquals([$customer->entity_id, 'one-click@example.com', 0, 'checkmo'], [$order->customer_id, $order->customer_email, $order->customer_is_guest, $order->method]);
    }

    public function test_the_places_of_the_button(): void
    {
        // "Check / Money Order" of Magento is the way to pay; this module adds none
        $this->assertArrayNotHasKey('callorder', Checkout::make()->payments(1, ['callorder']));
        config(['one_click.places' => ['cart']]);
        $this->get('/joust-duffle-bag.html')->assertOk()->assertDontSee('Buy in one click');
        $this->post('/one-click/add', ['product' => $this->id('24-MB01')])->assertNotFound();
        $this->add('24-MB01');
        $this->get('/checkout/cart')->assertOk()->assertSee('Order in one click');
        config(['one_click.places' => ['product']]);
        $this->get('/checkout/cart')->assertOk()->assertDontSee('Order in one click');
    }

    public function test_a_way_to_pay_that_is_off_in_magento(): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'payment/checkmo/active'], ['value' => '0']);
        Cache::make()->clear();
        $this->add('24-MB01');
        $this->assertArrayNotHasKey('checkmo', Checkout::make()->payments(1));
        $this->post('/one-click', ['name' => 'Anna', 'phone' => '+380501234567'])->assertSessionHasNoErrors()->assertRedirect('/checkout/success');
        $this->assertSame('checkmo', $this->order()->method);
    }
}
