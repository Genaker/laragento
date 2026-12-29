<?php

namespace Tests\Feature;

use App\Enterprise\Companies;
use App\Enterprise\CustomerPrices;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Customers;
use Tests\Enterprise;
use Tests\TestCase;

/** One customer has own prices, and nobody else sees them: on the pages, in the cart, in the order and in the API */
class CustomerPriceTest extends TestCase
{
    use Enterprise;

    private const PASSWORD = 'Strong-pass-1';

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['vip', 'usual'] as $name) {
            Customers::make()->register("{$name}@example.com", self::PASSWORD, 'Anna', 'Bond');
        }
        $this->customer = (int) DB::table('customer_entity')->where('email', 'vip@example.com')->value('entity_id');
    }

    public function test_pages_and_the_cache_of_them(): void
    {
        // right after a change of the settings nothing is kept
        DB::table('core_config_data')->update(['updated_at' => '2020-01-01 00:00:00']);
        $this->price('24-MB01', 24.37);
        // twice: at first the page is counted, then it comes from the cache
        foreach ([1, 2] as $time) {
            $this->bag()->assertSee('$34.00')->assertDontSee('$24.37');
            $this->login('vip');
            $this->bag()->assertSee('$24.37')->assertHeader('X-Laragento-Cache', 'SKIP');
            $this->get('/gear/bags.html')->assertSee('$24.37');
            $this->get('/catalogsearch/result?q=joust')->assertSee('$24.37');
            $this->post('/customer/logout');
            $this->login('usual');
            $this->bag()->assertDontSee('$24.37');
            $this->post('/customer/logout');
        }
        $this->bag()->assertHeader('X-Laragento-Cache', 'HIT')->assertDontSee('$24.37');
    }

    public function test_the_cart_and_the_order(): void
    {
        $this->price('24-MB04', 20);
        $this->price('24-MB04', 15.5, 3);
        $this->add('24-MB04');
        $this->get('/checkout/cart')->assertSee('$32.00');
        // the cart of the guest gets the prices of the customer
        $this->login('vip');
        $this->get('/checkout/cart')->assertSee('$20.00')->assertDontSee('$32.00');
        $this->get('/affirm-water-bottle.html');
        $this->putJson('/checkout/cart', ['items' => ['24-MB04' => 3]])->assertOk();
        $this->get('/checkout/cart')->assertSee('$15.50')->assertSee('$46.50');

        $form = ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'];
        $total = $this->postJson('/checkout/totals', $form)->json('total');
        $this->postJson('/checkout', $form + ['total' => $total])->assertOk();
        $order = DB::table('sales_order')->where('customer_email', 'vip@example.com')->first();
        $this->assertEquals(46.5, $order->base_subtotal);
        $this->assertEquals(15.5, DB::table('sales_order_item')->where('order_id', $order->entity_id)->value('base_price'));
    }

    public function test_variants(): void
    {
        $this->price('MH01', 40);
        $this->price('MH01-M-Black', 33.13);
        $this->login('vip');
        $this->get('/chaz-kangeroo-hoodie.html')->assertOk()->assertSee('$33.13');
        $colors = DB::table('eav_attribute_option_value as v')->join('eav_attribute_option as o', 'o.option_id', '=', 'v.option_id')
            ->join('eav_attribute as a', 'a.attribute_id', '=', 'o.attribute_id')->where('v.store_id', 0)
            ->whereIn('a.attribute_code', ['color', 'size'])->whereIn('v.value', ['Black', 'Gray', 'M'])->get(['v.value', 'v.option_id', 'a.attribute_code']);
        foreach (['Black' => '$33.13', 'Gray' => '$40.00'] as $color => $price) {
            $options = $colors->whereIn('value', [$color, 'M'])->pluck('option_id', 'attribute_code')->all();
            $this->add('MH01', 1, $options)->assertOk();
            $this->get('/checkout/cart')->assertSee($price);
        }
    }

    public function test_a_higher_price_changes_nothing(): void
    {
        $this->price('24-MB01', 99);
        $this->login('vip');
        $this->bag()->assertSee('$34.00')->assertDontSee('$99');
    }

    /** The price of the customer, then of the company, then the usual one */
    public function test_the_price_of_a_company(): void
    {
        $company = app(Companies::class)->create('ACME');
        app(Companies::class)->assign($this->customer, $company);
        $prices = app(CustomerPrices::class);
        foreach (['24-MB01' => 28, '24-MB04' => 25, 'MH01' => 41, '24-MB02' => 999] as $sku => $price) {
            $prices->save('company', $company, $this->id($sku), $price);
        }
        // higher than the one of the company, and still it is the one that is used
        $this->price('24-MB01', 30);
        $this->price('MH01-M-Black', 45);
        $this->login('vip');
        $this->bag()->assertSee('$30.00')->assertDontSee('$28.00')->assertHeader('X-Laragento-Cache', 'SKIP');
        $this->add('24-MB04')->assertOk();
        $this->get('/checkout/cart')->assertSee('$25.00');
        $page = $this->get('/gear/bags.html')->assertSee('$30.00')->assertSee('$25.00')->assertDontSee('$999');
        $this->assertStringNotContainsString('$28.00', $page->getContent());
        $this->get('/chaz-kangeroo-hoodie.html')->assertSee('$41.00');

        // a colleague has no own prices
        $this->post('/customer/logout');
        app(Companies::class)->assign((int) DB::table('customer_entity')->where('email', 'usual@example.com')->value('entity_id'), $company);
        $this->login('usual');
        $this->bag()->assertSee('$28.00');
        // and outside of the company there are only usual prices
        app(Companies::class)->remove($company);
        $this->bag()->assertSee('$34.00')->assertDontSee('$28.00');
        $this->assertFalse(DB::table('laragento_price')->where('owner', 'company')->where('owner_id', $company)->exists());
    }

    public function test_the_admin_makes_a_company(): void
    {
        $this->admin();
        $this->get('/manage/companies')->assertOk()->assertSee('New company');
        $url = $this->post('/manage/companies', ['name' => 'ACME'])->headers->get('Location');
        $id = (int) basename($url);
        $this->post('/manage/companies', ['name' => 'ACME']);
        $this->assertSame(1, DB::table('laragento_company')->where('name', 'ACME')->count());
        $this->post("/manage/companies/{$id}/customers", ['email' => 'nobody@example.com'])->assertSessionHasErrors('email');
        $this->post("/manage/companies/{$id}/customers", ['email' => 'vip@example.com'])->assertSessionHasNoErrors();
        $this->put("/manage/companies/{$id}", ['name' => 'ACME Ltd']);
        // from the page of the product, by the name
        $this->post('/manage/customer-prices', ['product' => $this->id('24-MB01'), 'for' => 'ACME Ltd', 'price' => 22.5])->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('ACME Ltd')->assertSee('vip@example.com')->assertSee('value="22.5"', false);
        $this->get("/manage/products/{$this->id('24-MB01')}")->assertSee('ACME Ltd');
        $this->get("/manage/customers/{$this->customer}")->assertSee('value="ACME Ltd"', false);
        $this->getJson('/manage/companies/data')->assertOk()->assertSee('ACME Ltd');
        $this->getJson('/manage/customer-prices/data?filters='.urlencode(json_encode(['owner' => 'company'])))->assertOk()->assertSee('ACME Ltd');

        $this->put("/manage/customers/{$this->customer}/company", ['company' => 'Nothing'])->assertSessionHasErrors('company');
        $this->put("/manage/customers/{$this->customer}/company", ['company' => ''])->assertSessionHasNoErrors();
        $this->assertNull(app(Companies::class)->ofCustomer($this->customer));
        $this->put("/manage/customers/{$this->customer}/company", ['company' => 'ACME Ltd']);
        $this->assertSame($id, (int) app(Companies::class)->ofCustomer($this->customer)->id);
        $this->delete("/manage/companies/{$id}")->assertRedirect('/manage/companies');
        $this->get($url)->assertNotFound();
    }

    public function test_a_file_of_prices(): void
    {
        $company = app(Companies::class)->create('ACME');
        $this->admin();
        $send = fn (string $text, array $more = []) => $this->post('/manage/customer-prices/import', ['file' => UploadedFile::fake()->createWithContent('prices.csv', $text)] + $more);
        $rows = fn () => DB::table('laragento_price')->whereIn('owner_id', [$company, $this->customer])->orderBy('id')->get()->map(fn ($row) => [$row->owner, (float) $row->qty, (float) $row->price])->all();

        // one mistake, and nothing is saved
        $send("name,sku,qty,price\nvip@example.com,24-MB01,1,20\nNobody,24-MB01,1,20\nACME,none,1,20\nACME,24-MB01,-1,20\nACME,24-MB01,1,x\n")->assertSessionHasErrors('file');
        $this->assertSame(['Line 3', 'Line 4', 'Line 5', 'Line 6'], array_map(fn ($text) => strtok($text, ':'), session('errors')->get('file')));
        $send("sku,cost\n24-MB01,5\n")->assertSessionHasErrors('file');
        $this->assertSame([], $rows());

        $send("name,sku,qty,price\nVIP@example.com,24-MB01,1,20\nACME,24-MB01,,21.5\nACME,24-MB04,10,17.25\n")->assertSessionHasNoErrors();
        $this->assertSame([['customer', 1.0, 20.0], ['company', 1.0, 21.5], ['company', 10.0, 17.25]], $rows());
        $export = $this->get('/manage/customer-prices/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("vip@example.com,24-MB01,1,20\nACME,24-MB01,1,21.5\nACME,24-MB04,10,17.25\n", $export);
        // the same file again changes nothing
        $send($export)->assertSessionHasNoErrors();
        $this->assertCount(3, $rows());

        // as Excel writes it, only for the company of the page: a new price, and one is removed
        $send("\xEF\xBB\xBFsku;qty;price\r\n24-MB01;1;19,95\r\n24-MB04;10;\r\n", ['owner' => 'company', 'owner_id' => $company])->assertSessionHasNoErrors();
        $this->assertSame([['customer', 1.0, 20.0], ['company', 1.0, 19.95]], $rows());

        $file = tempnam(sys_get_temp_dir(), 'prices');
        file_put_contents($file, "name,sku,price\nACME,24-MB01,18\n");
        $this->artisan('laragento:prices:import', ['file' => $file])->expectsOutput('Prices saved: 1, removed: 0')->assertSuccessful();
        file_put_contents($file, "name,sku,price\nACME,none,18\n");
        $this->artisan('laragento:prices:import', ['file' => $file])->assertFailed();
        unlink($file);
        $this->assertSame([['customer', 1.0, 20.0], ['company', 1.0, 18.0]], $rows());
    }

    public function test_the_api(): void
    {
        $this->price('24-MB01', 24.37);
        $token = $this->postJson('/api/customer/token', ['email' => 'vip@example.com', 'password' => self::PASSWORD])->assertOk()->json('token');
        $this->getJson('/api/products/sku/24-MB01', ['Authorization' => "Bearer {$token}"])->assertOk()->assertSee('24.37');
        $this->getJson('/api/products/sku/24-MB01')->assertOk()->assertDontSee('24.37');
    }

    public function test_the_admin_sets_prices(): void
    {
        [$bag, $url] = [$this->id('24-MB01'), "/manage/customers/{$this->customer}"];
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'sku' => '24-MB01', 'price' => 5])->assertRedirect('/manage/login');
        $this->admin();
        $this->get($url)->assertOk()->assertSee('Prices for this customer');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'sku' => 'nothing', 'price' => 5])->assertSessionHasErrors('sku');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'sku' => '24-MB01', 'price' => -5])->assertSessionHasErrors('price');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'sku' => '24-MB01', 'price' => 21.5, 'qty' => 1])->assertSessionHasNoErrors();
        $this->get($url)->assertSee('24-MB01')->assertSee('$34.00')->assertSee('value="21.5"', false)->assertSee('laragento-admin');
        // from the page of the product; the same quantity again is a new price
        $this->post('/manage/customer-prices', ['product' => $bag, 'for' => 'vip@example.com', 'price' => 20])->assertSessionHasNoErrors();
        $this->get("/manage/products/{$bag}")->assertOk()->assertSee('vip@example.com')->assertSee('value="20"', false);
        $rows = DB::table('laragento_price')->where('owner_id', $this->customer)->get();
        $this->assertCount(1, $rows);
        $this->getJson('/manage/customer-prices/data?filters='.urlencode(json_encode(['sku' => '24-MB01'])))->assertOk()->assertSee('vip@example.com')->assertSee('$20.00');
        $this->get("/manage/customer-prices/{$rows[0]->id}")->assertOk()->assertSee('24-MB01');
        $this->delete("/manage/customer-prices/{$rows[0]->id}")->assertRedirect();
        $this->assertFalse(DB::table('laragento_price')->where('owner_id', $this->customer)->exists());
    }

    public function test_an_admin_without_the_right(): void
    {
        $this->price('24-MB01', 20);
        $this->admin('Magento_Customer::manage');
        $this->get("/manage/customers/{$this->customer}")->assertOk()->assertDontSee('Prices for this customer');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'sku' => '24-MB01', 'price' => 5])->assertForbidden();
        $this->post('/manage/customer-prices/import')->assertForbidden();
        $this->get('/manage/customer-prices/export')->assertForbidden();
        $this->delete('/manage/customer-prices/'.DB::table('laragento_price')->max('id'))->assertForbidden();
    }

    private function price(string $sku, float $price, float $qty = 1): void
    {
        app(CustomerPrices::class)->save('customer', $this->customer, $this->id($sku), $price, $qty);
    }

    private function bag()
    {
        return $this->get('/joust-duffle-bag.html')->assertOk();
    }

    private function login(string $name): void
    {
        $this->post('/customer/login', ['email' => "{$name}@example.com", 'password' => self::PASSWORD])->assertSessionHasNoErrors();
    }
}
