<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Models\Quote;
use Laragento\Modules\Addresses;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;
use Laragento\Modules\Tokens;
use Tests\TestCase;

/** The numbers are compared with the ones of Magento in tests/checkout-in-magento.php; here is what they must be by hand */
class CheckoutTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'laragento-checkout@example.com';
    private const CALIFORNIA = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => ['1 Main St', 'Apt 2'], 'city' => 'Los Angeles', 'region' => 'CA',
        'postcode' => '90001', 'country_id' => 'US', 'telephone' => '555-1234',
    ];
    private const MICHIGAN = ['region' => 'Michigan', 'region_id' => 33, 'postcode' => '49628-7978', 'city' => 'Calder'] + self::CALIFORNIA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        Tokens::make()->useKey('the-key-of-the-tests');
        // only the rules of the tests
        DB::table('salesrule')->update(['is_active' => 0]);
        $this->setting('carriers/tablerate/active', 0);
        DB::table('cataloginventory_stock_item')->whereIn('product_id', $this->ids(['24-MB01', '24-MB04', 'MH01-M-Black']))
            ->update(['qty' => 10, 'is_in_stock' => 1]);
        foreach (['24-MB01' => 34, '24-MB04' => 32] as $sku => $price) {
            $this->assertEquals($price, \Laragento\Modules\Prices::make()->final($sku), 'the prices of the demo store');
        }
    }

    /** MySQL shows a transaction the data as it was at its first usual SELECT. After a wait for another order that is the old quantity */
    public function test_the_last_one_is_not_sold_twice(): void
    {
        $cart = $this->cart(['24-MB01' => 1]);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->place($cart);
        $isLock = fn (string $table) => fn ($sql) => preg_match("/from .{$table}. .*for update/", $sql) === 1;
        $first = array_key_first(array_filter($queries, $isLock('quote')));
        $last = array_key_first(array_filter($queries, $isLock('cataloginventory_stock_item')));
        $this->assertNotNull($first);
        $this->assertGreaterThan($first, $last);
        foreach (array_slice($queries, $first, $last - $first) as $sql) {
            $this->assertStringContainsString('for update', $sql, 'before the products are locked');
        }
    }

    // the numbers

    public function test_totals(): void
    {
        $cart = $this->cart(['24-MB01' => 2, '24-MB04' => 1]);
        $totals = Checkout::make()->totals($cart);
        $this->assertEquals([100, 0, 15, 0, 115, 'flatrate_flatrate'], $this->numbers($totals));
        // 8.25% of 24-MB04; the other bag has no tax class, and the delivery has no tax
        $this->assertEquals([100, 0, 15, 2.64, 117.64, 'flatrate_flatrate'], $this->numbers(Checkout::make()->totals($cart, self::MICHIGAN)));
        $this->assertEquals([0], [Checkout::make()->totals($cart, ['country_id' => 'DE'])['tax']]);

        $this->setting('carriers/flatrate/type', 'O');
        $this->setting('carriers/flatrate/handling_fee', 2);
        $this->assertEquals(7, Checkout::make()->totals($cart)['shipping']);
        $this->setting('carriers/flatrate/sallowspecific', 1);
        $this->setting('carriers/flatrate/specificcountry', 'DE,FR');
        $this->assertSame([[], null], [Checkout::make()->totals($cart)['methods'], Checkout::make()->totals($cart)['method']]);
        $this->assertCount(1, Checkout::make()->totals($cart, ['country_id' => 'FR'])['methods']);
    }

    public function test_discounts(): void
    {
        $cart = $this->cart(['24-MB01' => 2, '24-MB04' => 1]);
        $discount = fn () => Checkout::make()->totals($cart)['discount'];
        $id = $this->rule('by_percent', 10);
        $this->assertEquals(10, $discount());
        $this->assertEquals([100, 10, 15, 2.38, 107.38, 'flatrate_flatrate'], $this->numbers(Checkout::make()->totals($cart, self::MICHIGAN)), 'the tax is after the discount');
        $change = fn (array $values) => DB::table('salesrule')->where('rule_id', $id)->update($values);
        $change(['simple_action' => 'by_fixed', 'discount_amount' => 5]);
        $this->assertEquals(15, $discount());
        $change(['simple_action' => 'cart_fixed', 'discount_amount' => 10]);
        $this->assertEquals(10, $discount());
        $change(['discount_amount' => 1000]);
        $this->assertEquals(100, $discount(), 'not more than the products');
        $change(['simple_action' => 'buy_x_get_y', 'discount_amount' => 1, 'discount_step' => 1]);
        $this->assertEquals(34, $discount(), 'buy one, get one');

        $change(['simple_action' => 'by_percent', 'discount_amount' => 50, 'discount_step' => 0, 'discount_qty' => 1]);
        $this->assertEquals(33, $discount(), 'one of each');
        $change(['discount_amount' => 10, 'discount_qty' => 0, 'apply_to_shipping' => 1]);
        $this->assertEquals(11.5, $discount());
        $second = $this->rule('by_percent', 50, ['sort_order' => 1]);
        $this->assertEquals(10 + 1.5 + 45, $discount(), 'one after another');
        $change(['stop_rules_processing' => 1]);
        $this->assertEquals(11.5, $discount());
        $change(['is_active' => 0]);
        DB::table('salesrule')->where('rule_id', $second)->update(['from_date' => gmdate('Y-m-d', time() + 5 * 86400)]);
        $this->assertEquals(0, $discount(), 'not yet');
        DB::table('salesrule')->where('rule_id', $second)->update(['from_date' => null, 'to_date' => gmdate('Y-m-d', time() - 5 * 86400)]);
        $this->assertEquals(0, $discount(), 'not any more');
    }

    public function test_conditions(): void
    {
        $cart = $this->cart(['24-MB01' => 2, '24-MB04' => 1]);
        $type = 'Magento\\SalesRule\\Model\\Rule\\Condition\\';
        $all = fn (string $class, array ...$inner) => ['type' => $type.$class, 'attribute' => null, 'operator' => null, 'value' => '1', 'aggregator' => 'all', 'conditions' => $inner];
        $one = fn (string $class, string $field, string $operator, mixed $value) => ['type' => $type.$class, 'attribute' => $field, 'operator' => $operator, 'value' => $value];
        $id = $this->rule('by_percent', 10);
        $discount = function (?array $conditions, ?array $actions = null, array $address = []) use ($cart, $id) {
            DB::table('salesrule')->where('rule_id', $id)->update(['conditions_serialized' => json_encode($conditions), 'actions_serialized' => json_encode($actions)]);

            return Checkout::make()->totals($cart, $address)['discount'];
        };
        $this->assertEquals(10, $discount($all('Combine', $one('Address', 'base_subtotal', '>=', '100'))));
        $this->assertEquals(0, $discount($all('Combine', $one('Address', 'base_subtotal', '>', '100'))));
        $this->assertEquals(10, $discount($all('Combine', $one('Address', 'region_id', '==', '33')), null, self::MICHIGAN));
        $this->assertEquals(0, $discount($all('Combine', $one('Address', 'region_id', '==', '33')), null, ['country_id' => 'US', 'region_id' => 12]));
        $this->assertEquals(6.8, $discount(null, $all('Product\\Combine', $one('Product', 'sku', '==', '24-MB01'))));
        $this->assertEquals(3.2, $discount(null, $all('Product\\Combine', $one('Product', 'sku', '!()', '24-MB01, 24-MB02'))));
        $this->assertEquals(10, $discount($all('Combine', $all('Product\\Found', $one('Product', 'sku', '==', '24-MB04')))));
        $this->assertEquals(0, $discount($all('Combine', $all('Product\\Found', $one('Product', 'sku', '==', '24-MB02')))));

        // an unknown condition is not a wrong price
        $this->expectException(ModuleException::class);
        $this->expectExceptionMessage('Laragento test');
        $discount($all('Combine', $one('Weather', 'sun', '==', '1')));
    }

    public function test_coupons(): void
    {
        $id = $this->rule('by_percent', 10, ['coupon_type' => 2]);
        $coupon = DB::table('salesrule_coupon')->insertGetId(['rule_id' => $id, 'code' => 'TEN', 'is_primary' => 1, 'type' => 0], 'coupon_id');
        $cart = $this->cart(['24-MB01' => 1]);
        $this->assertEquals(0, Checkout::make()->totals($cart)['discount']);
        $this->assertSame('TEN', Checkout::make()->coupon($cart, ' TEN ')->coupon_code);
        // in MySQL "ten" is the coupon "TEN", so everywhere
        Checkout::make()->coupon($cart, 'ten');
        $this->assertEquals(3.4, Checkout::make()->totals($cart)['discount']);
        Checkout::make()->coupon($cart, 'TEN');
        $totals = Checkout::make()->totals($cart);
        $this->assertEquals([3.4, ['TEN'], 'TEN'], [$totals['discount'], $totals['discount_labels'], $totals['coupon']]);
        $this->assertNull(Checkout::make()->coupon($cart, '')->coupon_code);

        $isWrong = function (array $values) use ($cart, $coupon) {
            DB::table('salesrule_coupon')->where('coupon_id', $coupon)->update($values);
            $this->assertRefused('coupon', fn () => Checkout::make()->coupon($cart, 'TEN'));
        };
        $this->assertRefused('coupon', fn () => Checkout::make()->coupon($cart, 'NOTHING'));
        $isWrong(['usage_limit' => 3, 'times_used' => 3]);
        $isWrong(['usage_limit' => null, 'expiration_date' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)]);
        DB::table('salesrule_coupon')->where('coupon_id', $coupon)->update(['expiration_date' => null, 'usage_per_customer' => 1, 'times_used' => 0]);
        DB::table('salesrule')->where('rule_id', $id)->update(['uses_per_coupon' => 1]);

        // one time for a customer
        $customer = $this->customer();
        $order = function () use ($customer) {
            $cart = $this->cart(['24-MB01' => 1], $customer);
            Checkout::make()->coupon($cart, 'TEN');

            return $this->place($cart);
        };
        $this->assertEquals(-3.4, DB::table('sales_order')->where('increment_id', $order())->value('discount_amount'));
        $this->assertEquals(1, DB::table('salesrule_coupon')->where('coupon_id', $coupon)->value('times_used'));
        $this->assertRefused('coupon', $order);
    }

    public function test_free_delivery(): void
    {
        $cart = $this->cart(['24-MB01' => 2]);
        $id = $this->rule('by_percent', 0, ['simple_free_shipping' => 1]);
        $this->assertEquals([68, 0, 0, 0, 68, 'flatrate_flatrate'], $this->numbers(Checkout::make()->totals($cart)));
        DB::table('salesrule')->where('rule_id', $id)->update(['is_active' => 0]);
        $this->setting('carriers/freeshipping/active', 1);
        $this->setting('carriers/freeshipping/free_shipping_subtotal', 69);
        $this->assertCount(1, Checkout::make()->totals($cart)['methods']);
        $this->setting('carriers/freeshipping/free_shipping_subtotal', 68);
        $this->assertEquals(0, Checkout::make()->totals($cart, [], 'freeshipping_freeshipping')['shipping']);
    }

    // the order

    public function test_order(): void
    {
        $cart = $this->cart(['24-MB01' => 2]);
        Carts::make()->add($cart, 'MH01', 1, ['color' => 'Black', 'size' => 'M']);
        $total = Checkout::make()->totals($cart, self::MICHIGAN, 'flatrate_flatrate')['total'];
        $number = $this->place($cart, self::MICHIGAN, $total);
        $order = DB::table('sales_order')->where('increment_id', $number)->first();
        $this->assertEquals([$total, 'new', 'pending', 1, 3, self::EMAIL],
            [$order->grand_total, $order->state, $order->status, $order->customer_is_guest, $order->total_qty_ordered, $order->customer_email]);
        $this->assertSame(['24-MB01', 'MH01-M-Black', 'MH01-M-Black'], DB::table('sales_order_item')->where('order_id', $order->entity_id)->orderBy('item_id')->pluck('sku')->all());
        $this->assertEquals([8, 9], array_map($this->stock(...), ['24-MB01', 'MH01-M-Black']));
        $this->assertSame(1, DB::table('sales_order_grid')->where('increment_id', $number)->count());
        $this->assertSame(['Michigan', "1 Main St\nApt 2"], array_values((array) DB::table('sales_order_address')->where('parent_id', $order->entity_id)->first(['region', 'street'])));

        // the button was clicked twice
        $this->assertRefused('already', fn () => $this->place($cart));
        $this->assertSame(1, DB::table('sales_order')->where('quote_id', $cart->entity_id)->count());
        $this->assertEquals(8, $this->stock('24-MB01'));
        $this->assertSame((int) $number + 1, (int) $this->place($this->cart(['24-MB01' => 1])));
    }

    public function test_a_canceled_order_gives_back_what_it_took(): void
    {
        $before = $this->stock('24-MB01');
        // this setting of Magento is only about the status "In Stock"
        $this->setting('cataloginventory/options/can_back_in_stock', 0);
        \Laragento\Modules\Orders::make()->cancel($this->place($this->cart(['24-MB01' => 2])));
        $this->assertEquals($before, $this->stock('24-MB01'));
        // nothing is taken, so nothing comes back
        $this->setting('cataloginventory/options/can_subtract', 0);
        $this->setting('cataloginventory/options/can_back_in_stock', 1);
        \Laragento\Modules\Orders::make()->cancel($this->place($this->cart(['24-MB01' => 2])));
        $this->assertEquals($before, $this->stock('24-MB01'));
    }

    public function test_order_that_is_not_possible(): void
    {
        $cart = $this->cart(['24-MB01' => 2]);
        $place = fn (array $change = [], array $address = []) => Checkout::make()->place(...$change + [
            'cart' => $cart, 'email' => self::EMAIL, 'address' => $address + self::CALIFORNIA, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo',
        ]);
        $this->assertRefused('e-mail', fn () => $place(['email' => 'nothing']));
        foreach (['firstname' => 'first name', 'city' => 'city', 'telephone' => 'phone', 'postcode' => 'postcode', 'region' => 'state', 'street' => 'street'] as $field => $name) {
            $this->assertRefused($name, fn () => $place([], [$field => $field === 'street' ? [] : '']));
        }
        $this->assertRefused('country', fn () => $place([], ['country_id' => 'XX']));
        $this->assertRefused('pay', fn () => $place(['payment' => 'paypal']));
        $this->assertRefused('pay', fn () => $place(['payment' => 'banktransfer']));
        $this->assertRefused('delivery', fn () => $place(['method' => 'nothing']));
        $this->assertRefused('prices', fn () => $place(['expected' => 1.0]));
        $this->setting('checkout/options/guest_checkout', 0);
        $this->assertRefused('Log in', $place);
        $this->setting('checkout/options/guest_checkout', 1);
        $this->setting('sales/minimum_order/active', 1);
        $this->setting('sales/minimum_order/amount', 500);
        $this->assertRefused('smallest', $place);
        $this->setting('sales/minimum_order/active', 0);
        DB::table('cataloginventory_stock_item')->whereIn('product_id', $this->ids(['24-MB01']))->update(['qty' => 1]);
        $this->assertRefused('enough', $place);
        DB::table('cataloginventory_stock_item')->whereIn('product_id', $this->ids(['24-MB01']))->update(['qty' => 10]);
        $this->setAttribute('product', $this->ids(['24-MB01'])[0], 'status', 2);
        $this->assertRefused('for sale', $place);
        $this->setAttribute('product', $this->ids(['24-MB01'])[0], 'status', 1);

        $this->assertSame(0, DB::table('sales_order')->where('customer_email', self::EMAIL)->count(), 'nothing is left of the wrong ones');
        $this->assertEquals(10, $this->stock('24-MB01'));
        $number = $place(['payment' => 'banktransfer', 'payments' => ['banktransfer'], 'billing' => ['city' => 'Fresno'] + self::CALIFORNIA]);
        $order = DB::table('sales_order')->where('increment_id', $number)->first();
        $this->assertSame('banktransfer', DB::table('sales_order_payment')->where('parent_id', $order->entity_id)->value('method'));
        $this->assertEquals(['billing' => 'Fresno', 'shipping' => 'Los Angeles'], DB::table('sales_order_address')->where('parent_id', $order->entity_id)->pluck('city', 'address_type')->all());
        $this->assertRefused('empty', fn () => $place(['cart' => Carts::make()->create()]));
    }

    public function test_address_book(): void
    {
        $customer = $this->customer();
        $first = Addresses::make()->save($customer, self::CALIFORNIA);
        $second = Addresses::make()->save($customer, self::MICHIGAN);
        $this->assertSame([[$first, true, 'California', 12], [$second, false, 'Michigan', 33]],
            array_map(fn ($one) => [$one['id'], $one['is_shipping'], $one['region'], (int) $one['region_id']], Addresses::make()->list($customer)));
        Addresses::make()->save($customer, ['city' => 'Detroit'] + self::MICHIGAN, $second, true);
        $this->assertSame([[false, 'Los Angeles'], [true, 'Detroit']], array_map(fn ($one) => [$one['is_shipping'], $one['city']], Addresses::make()->list($customer)));

        $other = Customers::make()->register('laragento-other@example.com', 'Strong-pass-1', 'Eve', 'Other');
        $this->assertRefused('address', fn () => Addresses::make()->save($other, self::CALIFORNIA, $first));
        Addresses::make()->delete($other, $first);
        $this->assertCount(2, Addresses::make()->list($customer), 'of another customer');
        Addresses::make()->delete($customer, $second);
        $this->assertNull($customer->default_shipping);
        $countries = Addresses::make()->countries();
        $this->assertSame('California', $countries['US']['regions'][12]);
        $this->assertSame('Ukraine', $countries['UA']['name']);
        // the Netherlands Antilles are not there since 2010, and Curaçao would be in the list twice
        $this->assertArrayNotHasKey('AN', $countries);
        $this->assertSame(array_values(array_unique(array_column($countries, 'name'))), array_column($countries, 'name'));
    }

    // the API

    public function test_api_of_a_visitor(): void
    {
        $cart = $this->postJson('/api/carts')->assertCreated()->json('id');
        $items = $this->postJson("/api/carts/{$cart}/items", ['sku' => 'MH01', 'options' => ['color' => 'Black', 'size' => 'M']])->assertOk()->json('items');
        $this->assertEquals(['Color' => 'Black', 'Size' => 'M'], $items[0]['choice']);
        $this->assertStringContainsString('black', $items[0]['image']);
        $this->assertSame('chaz-kangeroo-hoodie.html', $items[0]['url']);
        $id = $this->rule('by_percent', 10, ['coupon_type' => 2]);
        DB::table('salesrule_coupon')->insert(['rule_id' => $id, 'code' => 'TEN', 'is_primary' => 1, 'type' => 0]);
        $this->putJson("/api/carts/{$cart}/coupon", ['code' => 'NOTHING'])->assertStatus(422);
        $this->putJson("/api/carts/{$cart}/coupon", ['code' => 'TEN'])->assertOk();
        $totals = $this->getJson("/api/carts/{$cart}/totals?country_id=US&region_id=33&postcode=49628-7978")->assertOk()
            ->assertJsonPath('coupon', 'TEN')->assertJsonPath('methods.0.code', 'flatrate_flatrate')->json();
        $this->assertGreaterThan(0, $totals['tax']);
        $this->getJson('/api/payments')->assertOk()->assertJsonPath('0.code', 'checkmo');
        $this->getJson('/api/countries')->assertOk()->assertJsonPath('US.regions.33', 'Michigan');
        $order = ['email' => self::EMAIL, 'address' => self::MICHIGAN, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'total' => $totals['total']];
        $this->postJson("/api/carts/{$cart}/order", ['total' => 1] + $order)->assertStatus(422);
        $this->postJson("/api/carts/{$cart}/order", ['address' => 'nothing'] + $order)->assertStatus(422);
        $number = $this->postJson("/api/carts/{$cart}/order", $order)->assertCreated()->json('number');
        $this->assertEquals($totals['total'], DB::table('sales_order')->where('increment_id', $number)->value('grand_total'));
        $this->postJson("/api/carts/{$cart}/order", $order)->assertNotFound();
    }

    public function test_api_of_a_customer(): void
    {
        $customer = $this->customer();
        $this->getJson('/api/customer/addresses')->assertUnauthorized();
        $this->withToken(Tokens::make()->issue($customer));
        $id = $this->postJson('/api/customer/addresses', self::CALIFORNIA)->assertCreated()->json('0.id');
        $this->postJson('/api/customer/addresses', ['city' => ''] + self::CALIFORNIA)->assertStatus(422);
        $this->putJson("/api/customer/addresses/{$id}", ['city' => 'Fresno'] + self::CALIFORNIA)->assertOk()->assertJsonPath('0.city', 'Fresno');
        $address = $this->getJson('/api/customer/addresses')->assertOk()->json('0');
        $this->postJson('/api/carts/mine/items', ['sku' => '24-MB01', 'qty' => 2])->assertOk();
        $number = $this->postJson('/api/carts/mine/order', ['address' => $address, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'])->assertCreated()->json('number');
        $this->assertSame($number, Orders::make()->ofCustomer($customer)['items'][0]['number']);
        $this->getJson("/api/customer/orders/{$number}")->assertOk()->assertJsonPath('shipping_address.city', 'Fresno')->assertJsonPath('items.0.qty', 2);
        $this->getJson('/api/carts/mine')->assertOk()->assertJsonPath('items', []);
        $this->deleteJson("/api/customer/addresses/{$id}")->assertNoContent();
        $this->getJson('/api/customer/addresses')->assertOk()->assertExactJson([]);
    }

    // inside

    private function cart(array $products, ?CustomerEntity $customer = null): Quote
    {
        $cart = Carts::make()->create($customer);
        foreach ($products as $sku => $qty) {
            Carts::make()->add($cart, $sku, $qty);
        }

        return $cart;
    }

    private function place(Quote $cart, array $address = self::CALIFORNIA, ?float $expected = null): string
    {
        return Checkout::make()->place($cart, self::EMAIL, $address, 'flatrate_flatrate', 'checkmo', null, $expected);
    }

    private function numbers(array $totals): array
    {
        return array_map(fn ($field) => $totals[$field], ['subtotal', 'discount', 'shipping', 'tax', 'total', 'method']);
    }

    private function rule(string $action, float $amount, array $values = []): int
    {
        $id = DB::table('salesrule')->insertGetId($values + [
            'name' => 'Laragento test', 'is_active' => 1, 'simple_action' => $action, 'discount_amount' => $amount, 'coupon_type' => 1, 'stop_rules_processing' => 0,
        ], 'rule_id');
        DB::table('salesrule_website')->insert(['rule_id' => $id, 'website_id' => 1]);
        foreach ([0, 1] as $group) {
            DB::table('salesrule_customer_group')->insert(['rule_id' => $id, 'customer_group_id' => $group]);
        }

        return $id;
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

    private function ids(array $skus): array
    {
        return DB::table('catalog_product_entity')->whereIn('sku', $skus)->pluck('entity_id')->map(fn ($id) => (int) $id)->all();
    }

    private function stock(string $sku): float
    {
        return (float) DB::table('cataloginventory_stock_item')->where('product_id', $this->ids([$sku])[0])->value('qty');
    }

    private function customer(): CustomerEntity
    {
        return Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
    }

    private function setting(string $path, mixed $value): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
    }
}
