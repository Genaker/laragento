<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Enterprise;
use Tests\TestCase;

/** The own number of a customer and the wanted day of delivery in the checkout */
class OrderDetailsTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'po-number,delivery-date';
    }

    public function test_they_are_in_the_order_and_in_its_history(): void
    {
        config(['b2b.delivery_days' => 2]);
        $day = now()->addDays(2)->toDateString();
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertOk()->assertSee('name="po_number"', false)->assertSee("min=\"{$day}\"", false);
        $this->order(['delivery_date' => now()->addDay()->toDateString()])->assertStatus(422)->assertSee($day);
        $this->order(['delivery_date' => 'tomorrow'])->assertStatus(422);
        $this->order(['po_number' => str_repeat('1', 33)])->assertStatus(422)->assertSee('32');
        $this->order(['po_number' => ' PO-77 ', 'delivery_date' => $day])->assertOk();

        $number = session('order');
        $order = (int) DB::table('sales_order')->where('increment_id', $number)->value('entity_id');
        $this->assertSame('PO-77', DB::table('sales_order_payment')->where('parent_id', $order)->value('po_number'));
        $this->assertSame($day, substr(DB::table('laragento_order_detail')->where('number', $number)->value('delivery_date'), 0, 10));
        $this->assertSame(['Purchase order number: PO-77', "Wanted day of delivery: {$day}"], DB::table('sales_order_status_history')->where('parent_id', $order)
            ->where('is_visible_on_front', 1)->orderBy('entity_id')->pluck('comment')->all());
        $this->admin();
        $this->get("/manage/orders/{$order}")->assertOk()->assertSee('PO-77')->assertSee($day);
    }

    public function test_both_can_be_empty(): void
    {
        $this->add('24-MB01')->assertOk();
        $this->order(['po_number' => '', 'delivery_date' => ''])->assertOk();
        $order = (int) DB::table('sales_order')->where('increment_id', session('order'))->value('entity_id');
        $this->assertNull(DB::table('sales_order_payment')->where('parent_id', $order)->value('po_number'));
        $this->assertFalse(DB::table('laragento_order_detail')->where('number', session('order'))->exists());
        $this->assertFalse(DB::table('sales_order_status_history')->where('parent_id', $order)->where('comment', 'like', 'Purchase%')->exists());
    }

    private function order(array $fields)
    {
        return $this->postJson('/checkout', $fields + ['email' => 'po@example.com', 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'key' => uniqid()]);
    }
}
