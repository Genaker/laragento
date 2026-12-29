<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Tests\TestCase;

/** Customizable options, products without a delivery, taxes inside of the prices and the button that is clicked twice */
class OptionsTest extends TestCase
{
    private const EMAIL = 'store-options@example.com';

    private function order(array $more = []): array
    {
        return $more + ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'];
    }

    public function test_the_page_of_a_product_has_a_field_for_every_type(): void
    {
        $text = $this->customOption('24-MB01', 'Engraving', 'field', 5, ['max_characters' => 10, 'is_require' => 1]);
        $list = [['One', 1, null], ['Two', 2, null]];
        $ids = [];
        foreach (['area' => [], 'drop_down' => $list, 'radio' => $list, 'checkbox' => $list, 'multiple' => $list, 'date' => [], 'date_time' => [], 'time' => []] as $type => $values) {
            $ids[$type] = $this->customOption('24-MB01', "Type {$type}", $type, 0, [], $values);
        }
        $page = $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('Engraving')->assertSee('+$5.00')->assertSee('maxlength="10"', false)
            ->assertSee("name=\"custom[{$text}]\"", false)->assertSee('type="datetime-local"', false)->assertSee('type="time"', false)->assertSee('type="date"', false);
        foreach ($ids as $type => $id) {
            $page->assertSee("Type {$type}")->assertSee("name=\"custom[{$id}]".(in_array($type, ['checkbox', 'multiple'], true) ? '[]"' : '"'), false);
        }

        $this->add('24-MB01')->assertStatus(422)->assertSee('Engraving');
        $add = fn (array $custom) => $this->postJson('/checkout/cart', ['product' => $this->id('24-MB01'), 'qty' => 1, 'custom' => $custom]);
        // an empty field comes too
        $add([$text => 'Anna', $ids['area'] => '', $ids['radio'] => '', $ids['date_time'] => '2027-01-15T18:30'])->assertOk()->assertSee('Anna');
        $add([$text => 'Bob <b>'])->assertOk()->assertDontSee('Bob <b>', false);
        $this->get('/checkout/cart')->assertSee('Engraving: Anna')->assertSee('Bob <b>')->assertSee('$78.00');
        $lines = DB::table('quote_item as i')->join('quote as q', 'q.entity_id', '=', 'i.quote_id')->orderByDesc('i.item_id')->limit(2)->pluck('i.item_id')->all();
        $this->putJson('/checkout/cart', ['lines' => [$lines[0] => 0, $lines[1] => 2]])->assertOk()->assertJsonPath('count', 2);
        $this->get('/checkout/cart')->assertSee('Anna')->assertDontSee('Bob');
        $this->postJson('/checkout', $this->order())->assertOk();
        $options = json_decode(DB::table('sales_order_item')->orderByDesc('item_id')->value('product_options'), true)['options'];
        $this->assertSame(['Anna', '2027-01-15 18:30:00'], array_column($options, 'option_value'));
    }

    public function test_a_product_without_a_delivery(): void
    {
        $this->makeVirtual('24-MB01');
        $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('Add to Cart');
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertOk()->assertDontSee('Shipping Methods')->assertSee('Billing address');
        $this->postJson('/checkout', array_diff_key($this->order(), ['method' => 1]))->assertOk();
        $order = DB::table('sales_order')->where('customer_email', self::EMAIL)->first();
        $this->assertEquals([1, null, 34], [$order->is_virtual, $order->shipping_method, $order->grand_total]);
    }

    public function test_taxes_inside_of_the_prices(): void
    {
        $this->setting('tax/calculation/price_includes_tax', 1);
        // the taxes of the shop are the ones of the customer
        $this->setting('tax/calculation/cross_border_trade_enabled', 1);
        Cache::make()->clear();
        $this->add('24-MB04')->assertOk();
        // 32 with 8.25% inside
        $numbers = $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate'])->assertOk()->json();
        $this->assertEquals(37, $numbers['total']);
        $this->assertStringContainsString('Including tax', $numbers['summary']);
        $this->assertStringContainsString('$2.44', $numbers['summary']);
        $this->assertStringContainsString('data-total="subtotal">$32.00', $numbers['summary']);
    }

    public function test_the_button_is_clicked_twice(): void
    {
        $this->add('24-MB01');
        preg_match('/name="key" value="([\w-]{36})"/', $this->get('/checkout')->getContent(), $found);
        $orders = fn () => DB::table('sales_order')->where('customer_email', self::EMAIL)->count();
        $order = $this->order(['key' => $found[1]]);
        $url = $this->postJson('/checkout', $order)->assertOk()->json('url');
        $this->postJson('/checkout', $order)->assertOk()->assertJsonPath('url', $url);
        $this->post('/checkout', $order)->assertRedirect($url);
        $this->assertSame(1, $orders());
        // a new cart is a new order
        $this->add('24-MB01');
        preg_match('/name="key" value="([\w-]{36})"/', $this->get('/checkout')->getContent(), $next);
        $this->assertNotSame($found[1], $next[1]);
        $this->postJson('/checkout', ['key' => $next[1]] + $order)->assertOk();
        $this->assertSame(2, $orders());
    }
}
