<?php

namespace Tests\Feature;

use Tests\Enterprise;
use Tests\TestCase;

/** The module is installed, both features are off: the store is as without it */
class NovaPoshtaOffTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return '';
    }

    public function test_nothing_of_it_is_in_the_store(): void
    {
        config(['nova_poshta.countries' => ['US']]);
        $this->get('/nova-poshta/cities?q=%D0%9B%D1%8C%D0%B2%D1%96%D0%B2')->assertNotFound();
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertOk()->assertDontSee('nova_poshta_branch', false)->assertDontSee('Cash On Delivery');
        $order = ['email' => 'np@example.com', 'address' => self::ADDRESS, 'key' => uniqid()];
        $this->postJson('/checkout', $order + ['method' => 'novaposhta_warehouse', 'payment' => 'checkmo'])->assertStatus(422);
        $this->postJson('/checkout', $order + ['method' => 'flatrate_flatrate', 'payment' => 'cashondelivery'])->assertStatus(422);
    }
}
