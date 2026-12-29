<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Catalog;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Prices;
use Laragento\Modules\Reports;
use Laragento\Modules\Settings;
use Laragento\Modules\Stock;
use Laragento\Modules\Urls;
use Tests\TestCase;

/** The logic without Magento. That it gives the same as Magento is checked in tests/modules-in-magento.php */
class ModulesTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'laragento-modules@example.com';

    // settings

    public function test_setting_of_the_store_wins(): void
    {
        $this->assertSame('mine', Settings::make()->get('laragento/test', 'mine'));
        foreach (['default' => 0, 'websites' => 1, 'stores' => 1] as $scope => $id) {
            DB::table('core_config_data')->insert(['scope' => $scope, 'scope_id' => $id, 'path' => 'laragento/test', 'value' => $scope]);
            $this->assertSame($scope, Settings::make()->get('laragento/test', null, 1));
            $this->assertSame('default', Settings::make()->get('laragento/test'));
        }
        $this->assertSame('stores', Settings::make()->get('laragento/test', null, 'default'));
        $this->assertFalse(Settings::make()->isOn('laragento/nothing'));
        $this->expectException(ModuleException::class);
        Settings::make()->get('laragento/test', null, 'nothing');
    }

    // prices and stock

    public function test_special_price_only_in_its_dates(): void
    {
        $id = $this->id('24-MB04');
        DB::table('catalogrule_product_price')->where('product_id', $id)->delete();
        foreach (['special_price', 'special_from_date', 'special_to_date'] as $code) {
            $this->setAttribute('product', $id, $code, null);
        }
        $this->setAttribute('product', $id, 'price', 50);
        $this->assertSame(50.0, Prices::make()->final('24-MB04'));
        $this->setAttribute('product', $id, 'special_price', 30);
        $this->assertSame(30.0, Prices::make()->final('24-MB04'));
        $today = Settings::make()->now();
        $this->setAttribute('product', $id, 'special_to_date', $today->format('Y-m-d 00:00:00'));
        $this->assertSame(30.0, Prices::make()->final('24-MB04'), 'the last day is included');
        $this->setAttribute('product', $id, 'special_to_date', $today->subDay()->format('Y-m-d 00:00:00'));
        $this->assertSame(50.0, Prices::make()->final('24-MB04'));
        DB::table('catalogrule_product_price')->insert([
            'rule_date' => $today->format('Y-m-d'), 'customer_group_id' => 2, 'product_id' => $id, 'rule_price' => 25, 'website_id' => 1,
        ]);
        $this->assertSame([50.0, 25.0], [Prices::make()->final('24-MB04'), Prices::make()->final('24-MB04', 2)]);
    }

    public function test_configurable_product_costs_as_its_cheapest(): void
    {
        $children = Catalog::make()->children([$this->id('MH01')])[$this->id('MH01')];
        DB::table('catalogrule_product_price')->whereIn('product_id', $children)->delete();
        $this->setAttribute('product', $children[0], 'price', 3);
        $this->assertSame(3.0, Prices::make()->final('MH01'));
        DB::table('cataloginventory_stock_item')->where('product_id', $children[0])->update(['is_in_stock' => 0]);
        $this->assertGreaterThan(3.0, Prices::make()->final('MH01'), 'one that is out of stock does not count');
    }

    public function test_stock(): void
    {
        $this->stock('24-MB04', 3);
        $this->assertNull(Stock::make()->check('24-MB04', 3));
        $this->assertSame('qty_available', Stock::make()->check('24-MB04', 4));
        $this->assertSame(3.0, Stock::make()->available('24-MB04'));
        $this->assertSame(3.0, Stock::make()->low(3, 5000)['24-MB04']);
        $this->stock('24-MB04', 0, 0);
        $this->assertSame('out_stock', Stock::make()->check('24-MB04'));
        $this->assertSame([], Stock::make()->sellable([$this->id('24-MB04')]));
    }

    // catalog and addresses

    public function test_variant_of_a_choice(): void
    {
        $options = Catalog::make()->options('MH01');
        $this->assertSame(['color', 'size'], collect($options)->keys()->sort()->values()->all());
        $id = Catalog::make()->variant('MH01', ['color' => 'black', 'size' => 'M']);
        $this->assertSame('MH01-M-Black', DB::table('catalog_product_entity')->where('entity_id', $id)->value('sku'));
        $this->expectException(ModuleException::class);
        Catalog::make()->variant('MH01', ['color' => 'Black']);
    }

    public function test_addresses(): void
    {
        $path = Urls::make()->product('24-MB04');
        $this->assertSame(['product', $this->id('24-MB04'), 200], [Urls::make()->find($path)['type'], Urls::make()->find($path)['id'], Urls::make()->find($path)['code']]);
        $this->assertNull(Urls::make()->find('there-is-no-such-page'));
        $this->assertNull(Urls::make()->find('/'));
        DB::table('url_rewrite')->insert([
            'entity_type' => 'custom', 'entity_id' => 0, 'request_path' => 'laragento-old', 'target_path' => $path,
            'redirect_type' => 301, 'store_id' => 1, 'is_autogenerated' => 0,
        ]);
        $this->assertSame([$path, 301], [Urls::make()->find('/laragento-old/')['redirect'], Urls::make()->find('laragento-old')['code']]);
    }

    // customers

    public function test_registration_and_login(): void
    {
        $customer = $this->customer();
        $this->assertSame($customer->entity_id, Customers::make()->login(self::EMAIL, 'Strong-pass-1')?->entity_id);
        $this->assertNull(Customers::make()->login(self::EMAIL, 'Strong-pass-2'));
        $this->assertNull(Customers::make()->login('nobody-'.self::EMAIL, 'Strong-pass-1'));
        Customers::make()->setPassword($customer, 'Strong-pass-2');
        $this->assertNotNull(Customers::make()->login(self::EMAIL, 'Strong-pass-2'));
        foreach ([[self::EMAIL, 'Strong-pass-1'], ['new-'.self::EMAIL, 'short'], ['new-'.self::EMAIL, 'onlysmallletters'], ['wrong', 'Strong-pass-1']] as [$email, $password]) {
            try {
                Customers::make()->register($email, $password, 'Anna', 'Bond');
                $this->fail("{$email} with {$password} was registered");
            } catch (ModuleException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_account_is_blocked_after_mistakes(): void
    {
        DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => 'customer/password/lockout_failures', 'value' => 3]);
        $this->customer();
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull(Customers::make()->login(self::EMAIL, 'wrong'));
        }
        $this->assertTrue(Customers::make()->isLocked(Customers::make()->find(self::EMAIL)));
        $this->assertNull(Customers::make()->login(self::EMAIL, 'Strong-pass-1'), 'also with the right password');
        DB::table('customer_entity')->where('email', self::EMAIL)->update(['lock_expires' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->assertNotNull(Customers::make()->login(self::EMAIL, 'Strong-pass-1'));
        $this->assertSame(0, (int) Customers::make()->find(self::EMAIL)->failures_num);
    }

    // carts

    public function test_cart(): void
    {
        $this->stock('24-MB04', 10);
        $price = Prices::make()->final('24-MB04');
        $cart = Carts::make()->create();
        Carts::make()->add($cart, '24-MB04');
        Carts::make()->add($cart, '24-MB04', 2);
        $this->assertSame([1, 3.0, round($price * 3, 2)], [$cart->items_count, $cart->items_qty, $cart->subtotal]);
        Carts::make()->add($cart, 'MH01', 1, ['color' => 'Black', 'size' => 'M']);
        $this->assertSame(['24-MB04', 'MH01-M-Black'], array_column(Carts::make()->items($cart), 'sku'));
        Carts::make()->update($cart, 'MH01-M-Black', 2);
        $this->assertSame(5.0, $cart->items_qty);
        Carts::make()->remove($cart, 'MH01-M-Black');
        $this->assertSame(1, DB::table('quote_item')->where('quote_id', $cart->entity_id)->count(), 'with the item inside');
        $mask = Carts::make()->maskedId($cart);
        $this->assertSame($mask, Carts::make()->maskedId($cart));
        $this->assertSame($cart->entity_id, Carts::make()->find($mask)->entity_id);
        Carts::make()->remove($cart, '24-MB04');
        $this->assertSame([0, 0.0], [$cart->items_count, $cart->subtotal]);
    }

    public function test_what_a_cart_does_not_take(): void
    {
        $this->stock('24-MB04', 2);
        $cart = Carts::make()->create();
        Carts::make()->add($cart, '24-MB04', 2);
        foreach ([
            fn () => Carts::make()->add($cart, '24-MB04'),
            fn () => Carts::make()->add($cart, 'MH01'),
            fn () => Carts::make()->add($cart, 'nothing'),
            fn () => Carts::make()->add($cart, '24-MB04', -1),
            fn () => Carts::make()->add($cart, '24-MB04', 1, ['color' => 'Red']),
            fn () => Carts::make()->update($cart, 'nothing', 1),
        ] as $number => $wrong) {
            try {
                $wrong();
                $this->fail("Number {$number} was taken");
            } catch (ModuleException) {
                $this->assertSame(2.0, Quote::find($cart->entity_id)->items_qty);
            }
        }
        $this->setAttribute('product', $this->id('24-MB04'), 'status', 2);
        $this->expectException(ModuleException::class);
        Carts::make()->add(Carts::make()->create(), '24-MB04');
    }

    public function test_cart_of_a_customer(): void
    {
        $customer = $this->customer();
        $cart = Carts::make()->create($customer);
        $this->assertSame($cart->entity_id, Carts::make()->create($customer)->entity_id);
        $this->assertSame([self::EMAIL, 0, 1], [$cart->customer_email, $cart->customer_is_guest, $cart->customer_group_id]);
        DB::table('quote')->where('entity_id', $cart->entity_id)->update(['is_active' => 0]);
        $this->assertNotSame($cart->entity_id, Carts::make()->create($customer)->entity_id);
        $this->expectException(ModuleException::class);
        Carts::make()->add($cart, '24-MB04');
    }

    // reports

    public function test_reports(): void
    {
        // 05:00 in UTC is still the day before in Los Angeles; the third order is canceled
        $order = fn (string $time, float $total, string $state = 'complete') => $this->order($time, $total, $state);
        $first = $order('2019-03-02 05:00:00', 10);
        $order('2019-03-02 09:00:00', 30);
        $order('2019-03-02 10:00:00', 100, 'canceled');
        DB::table('sales_order_item')->insert([
            'order_id' => $first, 'store_id' => 1, 'sku' => 'laragento-1', 'name' => 'One', 'qty_ordered' => 3, 'qty_canceled' => 1,
            'base_row_total' => 10, 'product_type' => 'simple',
        ]);
        $days = Reports::make()->sales('2019-03-01', '2019-03-02');
        $this->assertSame(['2019-03-01' => 10.0, '2019-03-02' => 30.0], $days->pluck('total', 'period')->all());
        $this->assertSame([['period' => '2019-03', 'orders' => 2, 'items' => 2.0, 'total' => 40.0, 'refunded' => 0.0, 'average' => 20.0]],
            Reports::make()->sales('2019-03-01', '2019-03-31', 'month')->all());
        $this->assertSame([['sku' => 'laragento-1', 'name' => 'One', 'qty' => 2.0, 'total' => 10.0]], Reports::make()->bestsellers('2019-03-01', '2019-03-01')->all());
        $this->assertSame([['email' => self::EMAIL, 'orders' => 2, 'total' => 40.0]], Reports::make()->customers('2019-03-01', '2019-03-31')->all());

        DB::table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => 'general/locale/timezone', 'value' => 'Asia/Kathmandu']);
        $this->assertSame(['2019-03-02'], Reports::make()->sales('2019-03-01', '2019-03-03')->pluck('period')->all());
    }

    public function test_abandoned_carts(): void
    {
        $cart = Carts::make()->create($this->customer());
        Carts::make()->add($cart, 'MH01', 1, ['color' => 'Black', 'size' => 'M']);
        $ids = fn () => Reports::make()->abandonedCarts(2, 1000)->pluck('id')->all();
        $this->assertNotContains($cart->entity_id, $ids());
        DB::table('quote')->where('entity_id', $cart->entity_id)->update(['updated_at' => CarbonImmutable::now('UTC')->subHours(3)->format('Y-m-d H:i:s')]);
        $this->assertContains($cart->entity_id, $ids());
    }

    // for the tests

    private function id(string $sku): int
    {
        return (int) DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id');
    }

    private function stock(string $sku, float $qty, int $isInStock = 1): void
    {
        DB::table('cataloginventory_stock_item')->where('product_id', $this->id($sku))->update(['qty' => $qty, 'is_in_stock' => $isInStock]);
    }

    private function customer(): CustomerEntity
    {
        return Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
    }

    private function order(string $time, float $total, string $state): int
    {
        return DB::table('sales_order')->insertGetId([
            'state' => $state, 'status' => $state, 'store_id' => 1, 'created_at' => $time, 'customer_email' => self::EMAIL,
            'base_grand_total' => $total, 'grand_total' => $total, 'total_qty_ordered' => 1,
        ], 'entity_id');
    }
}
