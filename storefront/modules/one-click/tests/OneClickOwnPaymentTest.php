<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Checkout;
use Tests\Enterprise;
use Tests\TestCase;

/** STORE_ONE_CLICK_PAYMENT=callorder: the orders have the own way to pay "Call to order" in place of one of Magento */
class OneClickOwnPaymentTest extends TestCase
{
    use Enterprise {
        createApplication as private createWithFeatures;
    }

    protected function features(): string
    {
        return 'one-click';
    }

    public function createApplication()
    {
        $_SERVER['STORE_ONE_CLICK_PAYMENT'] = $_ENV['STORE_ONE_CLICK_PAYMENT'] = 'callorder';
        try {
            return $this->createWithFeatures();
        } finally {
            unset($_SERVER['STORE_ONE_CLICK_PAYMENT'], $_ENV['STORE_ONE_CLICK_PAYMENT']);
        }
    }

    private function payment(): object
    {
        return DB::table('sales_order_payment')->orderByDesc('entity_id')->first(['method', 'additional_information']);
    }

    public function test_the_order_has_the_own_way_to_pay(): void
    {
        $this->add('24-MB01');
        $this->post('/one-click', ['name' => 'Anna', 'phone' => '+380501234567'])->assertSessionHasNoErrors()->assertRedirect('/checkout/success');
        $this->assertSame(['callorder', 'Call to order'], [$this->payment()->method, json_decode($this->payment()->additional_information, true)['method_title']]);
    }

    public function test_it_is_in_the_usual_checkout_only_when_the_config_says_so(): void
    {
        $this->add('24-MB01');
        $this->assertArrayNotHasKey('callorder', Checkout::make()->payments(1));
        $this->get('/checkout')->assertOk()->assertDontSee('Call to order');
        $order = ['email' => 'anna@example.com', 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'callorder'];
        $this->post('/checkout', $order)->assertSessionHasErrors();
        config(['one_click.in_checkout' => true]);
        $this->get('/checkout')->assertOk()->assertSee('Call to order');
        $this->post('/checkout', $order)->assertSessionHasNoErrors()->assertRedirect('/checkout/success');
        $this->assertSame('callorder', $this->payment()->method);
    }
}
