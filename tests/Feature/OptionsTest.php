<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laragento\Events\OrderPlaced;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Options;
use Laragento\Modules\Orders;
use Laragento\Modules\Products;
use Laragento\Modules\Tokens;
use Tests\CustomOptions;
use Tests\TestCase;

/** Customizable options, products without a delivery and an order that must not be made twice */
class OptionsTest extends TestCase
{
    use CustomOptions;
    use DatabaseTransactions;

    private const EMAIL = 'laragento-options@example.com';

    private const ADDRESS = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => ['1 Main St'], 'city' => 'Los Angeles', 'region' => 'CA',
        'postcode' => '90001', 'country_id' => 'US', 'telephone' => '555-1234',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        Tokens::useKey('the-key-of-the-tests');
        DB::table('salesrule')->update(['is_active' => 0]);
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'carriers/tablerate/active'], ['value' => 0]);
        $ids = DB::table('catalog_product_entity')->whereIn('sku', ['24-MB01', '24-MB04', 'MH01-M-Black'])->pluck('entity_id');
        DB::table('cataloginventory_stock_item')->whereIn('product_id', $ids)->update(['qty' => 10, 'is_in_stock' => 1]);
    }

    public function test_options_of_a_product(): void
    {
        $this->assertSame([], Options::of('24-MB01'));
        $this->assertFalse(Products::get('24-MB01')['must_choose']);
        $text = $this->customOption('24-MB01', 'Engraving', 'field', 5, ['sku' => 'ENG', 'max_characters' => 10]);
        $list = $this->customOption('24-MB01', 'Wrapping', 'drop_down', 0, ['is_require' => 1, 'price_type' => 'percent'], [['Paper', 10, 'PAP'], ['Silk', 50, null]]);
        $options = Options::of('24-MB01');
        $this->assertSame([$text, $list], array_column($options, 'id'));
        $this->assertSame(['title' => 'Engraving', 'type' => 'field', 'is_required' => false, 'max' => 10, 'price' => 5.0, 'percent' => null, 'sku' => 'ENG', 'values' => []],
            array_diff_key($options[0], ['id' => 1]));
        $this->assertSame([['Paper', null, 10.0, 'PAP'], ['Silk', null, 50.0, null]],
            array_map(fn ($one) => [$one['title'], $one['price'], $one['percent'], $one['sku']], $options[1]['values']));
        $this->assertSame(3.4, Options::cost($options[1]['values'][0], 34));
        $this->assertTrue(Products::get('24-MB01')['must_choose']);
        $this->assertSame($options, Products::get('24-MB01', with: ['options'])['options']);

        DB::table('catalog_product_option_title')->insert(['option_id' => $text, 'store_id' => 1, 'title' => 'Gravur']);
        \Laragento\Modules\Cache::clear();
        $this->assertSame('Gravur', Options::of('24-MB01', 1)[0]['title']);
    }

    public function test_a_cart(): void
    {
        $this->customOption('24-MB01', 'Engraving', 'field', 5, ['sku' => 'ENG', 'max_characters' => 10]);
        $this->customOption('24-MB01', 'Wrapping', 'drop_down', 0, ['is_require' => 1, 'price_type' => 'percent'], [['Paper', 10, 'PAP'], ['Silk', 50, null]]);
        $this->customOption('24-MB01', 'Gifts', 'checkbox', 0, [], [['Card', 1, 'C'], ['Bow', 2, 'B']]);
        $this->customOption('24-MB01', 'Day', 'date');
        $cart = Carts::create();
        $this->assertRefused('Choose "Wrapping"', fn () => Carts::add($cart, '24-MB01'));
        foreach ([
            'has no value' => ['Wrapping' => 'Wood'], 'place for 10' => ['Wrapping' => 'Silk', 'Engraving' => 'more than ten'], 'no option "Color"' => ['Wrapping' => 'Silk', 'Color' => 'x'],
            'only one value' => ['Wrapping' => ['Silk', 'Paper']], 'is a date' => ['Wrapping' => 'Silk', 'Day' => 'tomorrow'], 'not a real date' => ['Wrapping' => 'Silk', 'Day' => '2027-02-30'],
        ] as $reason => $options) {
            $this->assertRefused($reason, fn () => Carts::add($cart, '24-MB01', 1, [], $options));
        }
        $all = ['Engraving' => 'Anna', 'Wrapping' => 'paper', 'Gifts' => ['Card', 'Bow'], 'Day' => '2027-01-15'];
        Carts::add($cart, '24-MB01', 1, [], $all);
        Carts::add($cart, '24-MB01', 1, [], $all);
        Carts::add($cart, '24-MB01', 1, [], ['Wrapping' => 'Silk']);
        [$first, $second] = Carts::items($cart);
        // 34 + 5 + 10% + 1 + 2
        $this->assertEquals([2, 45.4, 90.8, '24-MB01-ENG-PAP-C-B'], [$first['qty'], $first['price'], $first['total'], $first['sku']]);
        $this->assertSame(['Engraving' => 'Anna', 'Wrapping' => 'Paper', 'Gifts' => 'Card, Bow'], array_slice($first['choice'], 0, 3));
        $this->assertStringContainsString('2027', $first['choice']['Day']);
        $this->assertEquals([1, 51], [$second['qty'], $second['price']]);

        // 3 are in the cart, 10 are in the shop
        $this->assertThrowsModule(fn () => Carts::update($cart, $first['id'], 10));
        Carts::update($cart, $second['id'], 4);
        $this->assertEquals(6, collect(Carts::items($cart))->sum('qty'));
        Carts::remove($cart, $first['id']);
        $this->assertSame([$second['id']], array_column(Carts::items($cart), 'id'));
    }

    public function test_two_lines_with_the_same_sku(): void
    {
        $this->customOption('24-MB01', 'Engraving');
        $cart = Carts::create();
        Carts::add($cart, '24-MB01', 1, [], ['Engraving' => 'Anna']);
        Carts::add($cart, '24-MB01', 1, [], ['Engraving' => 'Bob']);
        $this->assertThrowsModule(fn () => Carts::update($cart, '24-MB01', 2));
        $this->assertCount(2, Carts::items($cart));
    }

    public function test_the_number_of_queries_is_the_same_for_many_lines(): void
    {
        $this->customOption('24-MB01', 'Engraving', 'field', 1);
        $cart = Carts::create();
        $queries = function () use ($cart) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $items = Carts::items($cart);

            return [count($items), count(DB::getQueryLog())];
        };
        Carts::add($cart, '24-MB01', 1, [], ['Engraving' => 'one']);
        [$one, $few] = $queries();
        foreach (['two', 'three', 'four', 'five'] as $text) {
            Carts::add($cart, '24-MB01', 1, [], ['Engraving' => $text]);
        }
        $this->assertSame([1, 5, $few], [$one, ...$queries()]);
    }

    public function test_an_order(): void
    {
        $id = $this->customOption('MH01', 'Name on the back', 'field', 7, ['sku' => 'NAME']);
        $customer = Customers::register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $cart = Carts::create($customer);
        Carts::add($cart, 'MH01', 2, ['color' => 'Black', 'size' => 'M'], ['Name on the back' => 'Anna <3']);
        $this->assertEquals(59, Carts::items($cart)[0]['price']);
        $number = $this->place($cart);
        $items = DB::table('sales_order_item')->where('order_id', DB::table('sales_order')->where('increment_id', $number)->value('entity_id'))->orderBy('item_id')->get();
        $this->assertSame(['MH01-M-Black-NAME', 'MH01-M-Black-NAME'], $items->pluck('sku')->all());
        $options = json_decode($items[0]->product_options, true);
        $this->assertEquals([$id, 'Name on the back', 'Anna <3', 'field'],
            [$options['options'][0]['option_id'], $options['options'][0]['label'], $options['options'][0]['option_value'], $options['options'][0]['option_type']]);
        $this->assertEquals(8, DB::table('cataloginventory_stock_item as s')->join('catalog_product_entity as p', 'p.entity_id', '=', 's.product_id')
            ->where('p.sku', 'MH01-M-Black')->value('s.qty'), 'the variant is sold, its SKU in the order is longer');

        // the same once more
        $next = Carts::create($customer);
        $this->assertSame([], Orders::again($customer, $number, $next));
        $this->assertSame('Anna <3', Carts::items($next)[0]['choice']['Name on the back']);
    }

    public function test_a_product_without_a_delivery(): void
    {
        $this->makeVirtual('24-MB01');
        $cart = Carts::add(Carts::create(), '24-MB01', 2);
        $totals = Checkout::totals($cart);
        $this->assertEquals([68, 0, 68], [$totals['subtotal'], (float) $totals['shipping'], $totals['total']]);
        $number = Checkout::place($cart, self::EMAIL, self::ADDRESS, null, 'checkmo');
        $order = DB::table('sales_order')->where('increment_id', $number)->first();
        $this->assertEquals([1, 68, null], [$order->is_virtual, $order->grand_total, $order->shipping_method]);
        $this->assertSame(['billing'], DB::table('sales_order_address')->where('parent_id', $order->entity_id)->pluck('address_type')->all());

        // together with a bag the delivery is needed
        $both = Carts::add(Carts::add(Carts::create(), '24-MB01', 1), '24-MB04', 1);
        $this->assertEquals(5, Checkout::totals($both, self::ADDRESS, 'flatrate_flatrate')['shipping'], 'only the bag is delivered');
    }

    public function test_a_repeated_request(): void
    {
        Event::fake([OrderPlaced::class]);
        $cart = Carts::add(Carts::create(), '24-MB01');
        $number = $this->place($cart, 'key-1');
        $this->assertSame($number, $this->place($cart, 'key-1'));
        $this->assertRefused('already', fn () => $this->place($cart, 'key-2'));
        $this->assertRefused('already', fn () => $this->place($cart));
        $this->assertSame(1, DB::table('sales_order')->where('quote_id', $cart->entity_id)->count());
        Event::assertDispatchedTimes(OrderPlaced::class, 1);
        Event::assertDispatched(fn (OrderPlaced $event) => $event->number === $number);
    }

    public function test_api(): void
    {
        $this->customOption('24-MB01', 'Engraving', 'field', 5, ['is_require' => 1]);
        $product = DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $this->getJson("/api/products/{$product}/options")->assertOk()->assertJsonPath('0.title', 'Engraving');
        $this->getJson('/api/products/999999/options')->assertNotFound();
        $cart = $this->postJson('/api/carts')->json('id');
        $this->postJson("/api/carts/{$cart}/items", ['sku' => '24-MB01'])->assertStatus(422);
        $this->postJson("/api/carts/{$cart}/items", ['sku' => '24-MB01', 'custom' => ['Engraving' => 'Anna']])->assertOk();
        $lines = $this->postJson("/api/carts/{$cart}/items", ['sku' => '24-MB01', 'custom' => ['Engraving' => 'Bob']])->assertOk()->json('items.*.id');
        $this->putJson("/api/carts/{$cart}/lines/{$lines[0]}", ['qty' => 3])->assertOk()->assertJsonPath('items.0.qty', 3);
        $this->deleteJson("/api/carts/{$cart}/lines/{$lines[1]}")->assertOk()->assertJsonCount(1, 'items');
        // a line of somebody else
        $other = Carts::add(Carts::create(), '24-MB04');
        $this->deleteJson("/api/carts/{$cart}/lines/".Carts::items($other)[0]['id'])->assertStatus(422);
        $this->assertCount(1, Carts::items($other));

        $order = ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'];
        $this->postJson("/api/carts/{$cart}/order", $order, ['Idempotency-Key' => str_repeat('x', 256)])->assertStatus(422);
        $number = $this->postJson("/api/carts/{$cart}/order", $order, ['Idempotency-Key' => 'one'])->assertCreated()->json('number');
        $this->postJson("/api/carts/{$cart}/order", $order, ['Idempotency-Key' => 'one'])->assertOk()->assertJsonPath('number', $number)->assertHeader('Idempotency-Replayed', 'true');
        $this->postJson("/api/carts/{$cart}/order", $order, ['Idempotency-Key' => 'two'])->assertNotFound();

        $customer = Customers::register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $this->withToken(Tokens::issue($customer));
        $this->postJson('/api/carts/mine/items', ['sku' => '24-MB04'])->assertOk();
        $mine = $this->postJson('/api/carts/mine/order', $order, ['Idempotency-Key' => 'mine'])->assertCreated()->json('number');
        $this->postJson('/api/carts/mine/order', $order, ['Idempotency-Key' => 'mine'])->assertOk()->assertJsonPath('number', $mine);
        $this->assertSame(2, DB::table('sales_order')->where('customer_email', self::EMAIL)->count());
    }

    private function place(Quote $cart, ?string $key = null): string
    {
        return Checkout::place($cart, self::EMAIL, self::ADDRESS, 'flatrate_flatrate', 'checkmo', key: $key);
    }

    private function assertThrowsModule(\Closure $callback): void
    {
        $this->assertRefused('', $callback);
    }

    private function assertRefused(string $reason, \Closure $callback): void
    {
        try {
            $callback();
        } catch (ModuleException $e) {
            $this->assertStringContainsStringIgnoringCase($reason, $e->getMessage());

            return;
        }
        $this->fail("It is possible, but must be refused: {$reason}");
    }
}
