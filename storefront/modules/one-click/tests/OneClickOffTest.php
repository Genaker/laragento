<?php

namespace Tests\Feature;

use Laragento\Modules\Checkout;
use Tests\Enterprise;
use Tests\TestCase;

class OneClickOffTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'shopping-lists';
    }

    public function test_without_one_click_in_the_settings_nothing_of_it_is_there(): void
    {
        $this->add('24-MB01');
        $this->get('/joust-duffle-bag.html')->assertOk()->assertDontSee('Buy in one click');
        $this->get('/checkout/cart')->assertOk()->assertDontSee('Order in one click');
        $this->get('/one-click')->assertNotFound();
        $this->post('/one-click', ['phone' => '+380501234567'])->assertStatus(405);
        $this->assertArrayNotHasKey('callorder', Checkout::make()->payments(1, ['callorder']));
    }
}
