<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Customers;
use Tests\TestCase;

/** Customers of one group have their own prices, and nobody else sees them: on the pages, in the cart, in the order and in the API */
class GroupPriceTest extends TestCase
{
    private const PASSWORD = 'Strong-pass-1';

    private const BAG = 24.37;

    private const HOODIE = 33.13;

    private int $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('payment/checkmo/active', 1);
        $this->group = DB::table('customer_group')->insertGetId(['customer_group_code' => 'Laragento VIP', 'tax_class_id' => 3], 'customer_group_id');
        // Magento counts the index of prices for a new group itself
        $rows = DB::table('catalog_product_index_price')->where('customer_group_id', 0)->get()
            ->map(fn ($row) => ['customer_group_id' => $this->group] + (array) $row);
        $rows->chunk(500)->each(fn ($some) => DB::table('catalog_product_index_price')->insert($some->values()->all()));
        // "Customer Group Price" of the admin panel: for a simple product, and for one size and color of a configurable one
        foreach (['24-MB01' => self::BAG, 'MH01-M-Black' => self::HOODIE] as $sku => $price) {
            DB::table('catalog_product_entity_tier_price')->insert([
                'entity_id' => $this->id($sku), 'all_groups' => 0, 'customer_group_id' => $this->group, 'qty' => 1, 'value' => $price, 'website_id' => 0,
            ]);
        }
        foreach (['vip' => $this->group, 'usual' => 1] as $name => $group) {
            $customer = Customers::make()->register("{$name}@example.com", self::PASSWORD, 'Anna', 'Bond');
            DB::table('customer_entity')->where('entity_id', $customer->entity_id)->update(['group_id' => $group]);
        }
    }

    public function test_pages(): void
    {
        [$bag, $hoodie] = [$this->price('24-MB01'), $this->price('MH01')];
        $this->assertGreaterThan(self::BAG, $bag);
        $this->assertGreaterThan(self::HOODIE, $hoodie);
        // twice: at first the page is counted, then it comes from the cache
        foreach ([1, 2] as $time) {
            $this->assertPrices($bag, $hoodie);
            $this->login('vip');
            $this->assertPrices(self::BAG, self::HOODIE);
            $this->post('/customer/logout');
            $this->login('usual');
            $this->assertPrices($bag, $hoodie);
            $this->post('/customer/logout');
        }
        $this->assertPrices($bag, $hoodie);
    }

    public function test_the_cart_and_the_order(): void
    {
        $usual = $this->price('24-MB01');
        $this->add('24-MB01', 2)->assertOk();
        $this->assertCart($usual * 2);
        // the products were chosen before the login
        $this->login('vip');
        $this->assertCart(self::BAG * 2);
        $this->add('MH01', 1, $this->black())->assertOk();
        $this->assertCart(self::BAG * 2 + self::HOODIE);

        $this->post('/checkout', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'])->assertRedirect('/checkout/success');
        $order = DB::table('sales_order')->where('customer_email', 'vip@example.com')->first();
        $this->assertEquals([$this->group, self::BAG * 2 + self::HOODIE], [$order->customer_group_id, (float) $order->base_subtotal]);
        $this->assertEquals([self::BAG, self::HOODIE], DB::table('sales_order_item')->where('order_id', $order->entity_id)->whereNull('parent_item_id')
            ->orderBy('item_id')->pluck('base_price')->map(fn ($price) => (float) $price)->all());
    }

    public function test_an_open_cart_after_a_change_of_the_group(): void
    {
        $this->login('usual');
        $this->add('24-MB01', 2)->assertOk();
        $this->assertCart($this->price('24-MB01') * 2);
        DB::table('customer_entity')->where('email', 'usual@example.com')->update(['group_id' => $this->group]);
        $this->get('/checkout/cart');
        $this->assertCart(self::BAG * 2);
    }

    public function test_api(): void
    {
        $usual = $this->price('24-MB01');
        foreach (['vip' => self::BAG, 'usual' => $usual] as $name => $price) {
            $token = $this->postJson('/api/customer/token', ['email' => "{$name}@example.com", 'password' => self::PASSWORD])->assertOk()->json('token');
            $headers = ['Authorization' => "Bearer {$token}"];
            $this->getJson('/api/products/sku/24-MB01?fields=price', $headers)->assertExactJson(['price' => $price]);
            $this->postJson('/api/carts/mine/items', ['sku' => '24-MB01'], $headers)->assertJsonPath('subtotal', fn ($sum) => (float) $sum === (float) $price);
        }
        $this->getJson('/api/products/sku/24-MB01?fields=price')->assertExactJson(['price' => $usual]);
    }

    private function login(string $name): void
    {
        $this->post('/customer/login', ['email' => "{$name}@example.com", 'password' => self::PASSWORD])->assertRedirect();
    }

    private function price(string $sku): float
    {
        return (float) $this->getJson("/api/products/sku/{$sku}")->json('price');
    }

    private function assertPrices(float $bag, float $hoodie): void
    {
        $money = fn (float $price) => '$'.number_format($price, 2);
        foreach (['/joust-duffle-bag.html' => $bag, '/chaz-kangeroo-hoodie.html' => $hoodie,
            '/gear/bags.html' => $bag, '/men/tops-men/hoodies-and-sweatshirts-men.html?p=2' => $hoodie] as $url => $price) {
            $page = $this->get($url)->assertOk()->assertSee($money($price));
            foreach (array_diff([self::BAG, self::HOODIE], [$bag, $hoodie]) as $secret) {
                $page->assertDontSee($money($secret));
            }
        }
    }

    private function assertCart(float $subtotal): void
    {
        $this->assertEquals($subtotal, (float) DB::table('quote')->where('is_active', 1)->orderByDesc('entity_id')->value('base_subtotal'));
        $this->get('/checkout/cart')->assertOk()->assertSee('$'.number_format($subtotal, 2));
    }

    private function black(): array
    {
        return ['size' => 'M', 'color' => 'Black'];
    }
}
