<?php

namespace Tests\Feature;

use App\Providers\StoreProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laragento\B2B\Baskets;
use Laragento\B2B\Companies;
use Laragento\B2B\CustomerPrices;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Prices;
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
        // this one is in a widget of the home page: a CMS block is kept with its products, one for all; the own price is on the page of the product
        $this->price('24-MB02', 51.23);
        // nothing is kept yet: the customer sees the own price and does not put it there for the others
        $this->login('vip');
        $this->get('/')->assertSee('$51.23');
        $this->post('/customer/logout');
        $this->login('usual');
        $this->get('/')->assertSee('$59.00')->assertDontSee('$51.23');
        $this->post('/customer/logout');
        // twice: at first the page is counted, then it comes from the cache
        foreach ([1, 2] as $time) {
            $this->bag()->assertSee('$34.00')->assertDontSee('$24.37');
            $this->get('/')->assertSee('$59.00')->assertDontSee('$51.23');
            $this->login('vip');
            $this->get('/')->assertSee('$59.00')->assertDontSee('$51.23');
            $this->get('/fusion-backpack.html')->assertSee('$51.23');
            $this->bag()->assertSee('$24.37')->assertHeader('X-Laragento-Cache', 'SKIP');
            $this->get('/gear/bags.html')->assertSee('$24.37');
            $this->get('/catalogsearch/result?q=joust')->assertSee('$24.37');
            $this->post('/customer/logout');
            $this->login('usual');
            $this->get('/')->assertSee('$59.00')->assertDontSee('$51.23');
            $this->bag()->assertDontSee('$24.37');
            $this->post('/customer/logout');
        }
        $this->bag()->assertHeader('X-Laragento-Cache', 'HIT')->assertDontSee('$24.37');

        // STORE_CACHE_CMS_PRODUCTS=not-personal: the own price is in the block too
        config(['store.cache_cms_products' => 'not-personal']);
        (fn () => $this->bootCache())->call(new StoreProvider($this->app));
        $this->login('vip');
        $this->get('/')->assertSee('$51.23');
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
            $prices->save('company', $company, 'product', $this->id($sku), $price);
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

    /** For every quantity the nearest one: customer, company; product, basket, all */
    public function test_discounts_baskets_and_quantities(): void
    {
        $company = $this->company();
        $bags = app(Baskets::class)->create('Bags');
        $this->assertSame(['none'], app(Baskets::class)->add($bags, ['24-MB01', 'none']));
        $this->assertSame([], app(Baskets::class)->add($bags, ['24-MB01', '24-mb04', 'MH01']));
        $prices = app(CustomerPrices::class);
        $prices->save('company', $company, 'all', percent: 10);
        $prices->save('company', $company, 'all', percent: 12, qty: 20);
        $prices->save('company', $company, 'basket', $bags, percent: 25, qty: 3);
        $prices->save('company', $company, 'product', $this->id('24-MB04'), 20, qty: 5);
        $this->login('vip');
        // 24-MB01 is 34: 10%, then the basket, which is nearer than 12% from 20 pieces for all
        $this->assertSame([30.6, 30.6, 25.5, 25.5], $this->prices('24-MB01', [1, 2, 3, 20]));
        // 24-MB04 is 32: 10%, the basket, the product
        $this->assertSame([28.8, 24.0, 20.0, 20.0], $this->prices('24-MB04', [1, 3, 5, 50]));
        // a variant of a product in the basket; and a product that is only in "all"
        $this->assertSame([46.8, 39.0], $this->prices('MH01-M-Black', [1, 3]));
        $regular = Prices::make()->regular([$this->id('24-MB05')])[$this->id('24-MB05')];
        $this->assertSame([round($regular * 0.9, 2), round($regular * 0.88, 2)], $this->prices('24-MB05', [1, 20]));

        // the customer is before the company, but only from the quantity that is there
        $prices->save('customer', $this->customer, 'all', percent: 5, qty: 4);
        $this->assertSame([30.6, 25.5], $this->prices('24-MB01', [1, 3]));
        $prices->save('customer', $this->customer, 'all', percent: 5);
        $this->assertSame([32.3, 32.3], $this->prices('24-MB01', [1, 3]));
        $this->bag()->assertSee('$32.30')->assertHeader('X-Laragento-Cache', 'SKIP');
        $this->get('/chaz-kangeroo-hoodie.html')->assertSee('$49.40');

        app(Baskets::class)->remove($bags);
        $this->assertFalse(DB::table('laragento_price')->where('scope', 'basket')->where('target_id', $bags)->exists());
        foreach ([['all', 0, 5, null], ['all', 0, null, 101], ['product', 1, 5, 5], ['product', 1, null, null]] as [$scope, $target, $price, $percent]) {
            try {
                $prices->save('company', $company, $scope, $target, $price, $percent);
                $isSaved = true;
            } catch (ModuleException) {
                $isSaved = false;
            }
            $this->assertFalse($isSaved);
        }
    }

    /** What is in the category at the moment, and in its subcategories */
    public function test_categories_in_a_basket(): void
    {
        $company = $this->company();
        $category = fn (string $path) => (int) DB::table('url_rewrite')->where('entity_type', 'category')->where('request_path', $path)->where('store_id', 1)->value('entity_id');
        [$gear, $bags, $hoodies] = [$category('gear.html'), $category('gear/bags.html'), $category('men/tops-men/hoodies-and-sweatshirts-men.html')];
        $basket = app(Baskets::class)->create('Two categories');
        app(Baskets::class)->addCategories($basket, [$bags, $hoodies, 999999]);
        $this->assertSame([$bags, $hoodies], collect(app(Baskets::class)->categories($basket))->keys()->sort()->values()->all());
        app(CustomerPrices::class)->save('company', $company, 'basket', $basket, percent: 50);
        $this->login('vip');
        $this->assertSame([[17.0], [26.0]], [$this->prices('24-MB01', [1]), $this->prices('MH01-M-Black', [1])]);
        $bottle = $this->prices('24-UG06', [1]);

        // the bag leaves the category in Magento, and another product comes
        DB::table('catalog_category_product')->where('product_id', $this->id('24-MB01'))->delete();
        DB::table('catalog_category_product')->insert(['category_id' => $bags, 'product_id' => $this->id('24-UG06'), 'position' => 0]);
        $this->assertSame([[34.0], [round($bottle[0] / 2, 2)]], [$this->prices('24-MB01', [1]), $this->prices('24-UG06', [1])]);

        // a category with everything below it
        app(Baskets::class)->takeOutCategory($basket, $bags);
        $this->assertSame([32.0], $this->prices('24-MB04', [1]));
        DB::table('catalog_category_product')->where('product_id', $this->id('24-MB04'))->where('category_id', '!=', $bags)->delete();
        app(Baskets::class)->addCategories($basket, [$gear]);
        $this->assertSame([16.0], $this->prices('24-MB04', [1]));
    }

    public function test_the_admin_makes_a_basket(): void
    {
        $company = $this->company();
        $this->admin();
        $this->get('/manage/baskets')->assertOk()->assertSee('New basket');
        $url = $this->post('/manage/baskets', ['name' => 'Bags'])->headers->get('Location');
        $id = (int) basename($url);
        $this->post("/manage/baskets/{$id}/content", ['skus' => "24-MB01\nnone"])->assertSessionHasErrors('skus');
        $this->post("/manage/baskets/{$id}/content", ['skus' => "24-MB01\r\n24-MB04, 24-MB05"])->assertSessionHasNoErrors();
        $this->delete("/manage/baskets/{$id}/products/{$this->id('24-MB05')}")->assertRedirect();
        $this->assertSame(['24-MB01', '24-MB04'], app(Baskets::class)->products($id)->pluck('sku')->all());
        $all = app(Baskets::class)->allCategories();
        $chosen = array_slice(array_keys($all), 1, 2);
        $this->post("/manage/baskets/{$id}/content", ['categories' => $chosen])->assertSessionHasNoErrors();
        $this->delete("/manage/baskets/{$id}/categories/{$chosen[1]}")->assertRedirect();
        $this->assertSame([$chosen[0]], array_keys(app(Baskets::class)->categories($id)));

        $add = fn (array $fields) => $this->post('/manage/customer-prices', $fields + ['owner' => 'company', 'owner_id' => $company, 'kind' => 'percent']);
        $add(['scope' => 'basket', 'what' => 'Bags', 'value' => 15, 'qty' => 3])->assertSessionHasNoErrors();
        $add(['scope' => 'all', 'value' => 10])->assertSessionHasNoErrors();
        $add(['scope' => 'all', 'value' => 101])->assertSessionHasErrors('value');
        $add(['scope' => 'all', 'value' => 10, 'kind' => 'price'])->assertSessionHasErrors('value');
        $add(['scope' => 'basket', 'what' => 'Nothing', 'value' => 10])->assertSessionHasErrors('what');
        $this->get($url)->assertOk()->assertSee('24-MB04')->assertSee('ACME')->assertSee('value="15"', false)->assertSee($all[$chosen[0]]);
        $this->get("/manage/companies/{$company}")->assertOk()->assertSee('All products')->assertSee('Bags');
        $this->getJson('/manage/baskets/data')->assertOk()->assertSee('Bags');
        $this->getJson('/manage/customer-prices/data?filters='.urlencode(json_encode(['scope' => 'all'])))->assertOk()->assertSee('ACME');

        $send = fn (string $text) => $this->post('/manage/customer-prices/import', ['file' => UploadedFile::fake()->createWithContent('prices.csv', $text)]);
        $send("name,sku,basket,qty,price,discount\nACME,,Bags,3,,20\nACME,*,,1,,\nACME,24-MB01,,10,19.5,\n")->assertSessionHasNoErrors();
        $this->assertStringContainsString("ACME,,Bags,3,,20,,,\nACME,24-MB01,,10,19.5,,,,\n", $this->get('/manage/customer-prices/export')->streamedContent());
        $send("name,sku,basket,price,discount\nACME,,,5,\nACME,24-MB01,Bags,5,\nACME,*,,5,\nACME,24-MB01,,5,5\nACME,,Nothing,5,\n")->assertSessionHasErrors('file');
        $this->assertCount(5, session('errors')->get('file'));
        $this->put("/manage/baskets/{$id}", ['name' => 'All bags'])->assertRedirect();
        $this->delete("/manage/baskets/{$id}")->assertRedirect('/manage/baskets');
        $this->get($url)->assertNotFound();
    }

    public function test_a_price_of_one_website(): void
    {
        $prices = app(CustomerPrices::class);
        $bag = $this->id('24-MB01');
        $other = (int) DB::table('store_website')->insertGetId(['code' => 'other', 'name' => 'Other', 'sort_order' => 9, 'default_group_id' => 0, 'is_default' => 0], 'website_id');
        $prices->save('customer', $this->customer, 'product', $bag, 20);
        $prices->save('customer', $this->customer, 'product', $bag, 10.25, website: $other);
        $this->login('vip');
        $this->assertSame([20.0], $this->prices('24-MB01', [1]));
        $prices->save('customer', $this->customer, 'product', $bag, 24.75, website: 1);
        $prices->save('customer', $this->customer, 'product', $bag, 15, qty: 5);
        // the row of the website replaces only the one of all websites with the same quantity
        $this->assertSame([24.75, 24.75, 15.0], $this->prices('24-MB01', [1, 4, 5]));

        $this->admin();
        $this->get("/manage/customers/{$this->customer}")->assertOk()->assertSee('All Websites')->assertSee('value="20"', false)->assertDontSee('value="24.75"', false);
        $this->get("/manage/customers/{$this->customer}?website=1")->assertOk()->assertSee('value="24.75"', false)->assertDontSee('value="10.25"', false);
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'scope' => 'product', 'what' => '24-MB04', 'kind' => 'price', 'value' => 9, 'website' => $other]);
        $this->assertSame($other, (int) DB::table('laragento_price')->where('price', 9)->value('website_id'));
        $this->assertStringContainsString('24-MB01,,1,10.25,,other', $this->get('/manage/customer-prices/export')->streamedContent());
        $this->post('/manage/customer-prices/import', ['file' => UploadedFile::fake()->createWithContent('p.csv', "name,sku,price,website\nvip@example.com,24-MB01,5,none\n")])->assertSessionHasErrors('file');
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
        $this->post('/manage/customer-prices', ['scope' => 'product', 'target' => $this->id('24-MB01'), 'for' => 'ACME Ltd', 'kind' => 'price', 'value' => 22.5])->assertSessionHasNoErrors();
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
        $this->assertStringContainsString("vip@example.com,24-MB01,,1,20,,,,\nACME,24-MB01,,1,21.5,,,,\nACME,24-MB04,,10,17.25,,,,\n", $export);
        // the same file again changes nothing
        $send($export)->assertSessionHasNoErrors();
        $this->assertCount(3, $rows());

        // as Excel writes it, only for the company of the page: a new price, and one is removed
        $send("\xEF\xBB\xBFsku;qty;price\r\n24-MB01;1;19,95\r\n24-MB04;10;\r\n", ['owner' => 'company', 'owner_id' => $company])->assertSessionHasNoErrors();
        $this->assertSame([['customer', 1.0, 20.0], ['company', 1.0, 19.95]], $rows());

        $file = tempnam(sys_get_temp_dir(), 'prices');
        file_put_contents($file, "name,sku,price\nACME,24-MB01,18\n");
        $this->artisan('laragento:import', ['list' => 'customer-prices', 'file' => $file])->expectsOutput('Rows saved: 1, removed: 0')->assertSuccessful();
        file_put_contents($file, "name,sku,price\nACME,none,18\n");
        $this->artisan('laragento:import', ['list' => 'customer-prices', 'file' => $file])->assertFailed();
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
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'scope' => 'product', 'what' => '24-MB01', 'kind' => 'price', 'value' => 5])->assertRedirect('/manage/login');
        $this->admin();
        $this->get($url)->assertOk()->assertSee('Prices for this customer');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'scope' => 'product', 'what' => 'nothing', 'kind' => 'price', 'value' => 5])->assertSessionHasErrors('what');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'scope' => 'product', 'what' => '24-MB01', 'kind' => 'price', 'value' => -5])->assertSessionHasErrors('value');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'scope' => 'product', 'what' => '24-MB01', 'kind' => 'price', 'value' => 21.5, 'qty' => 1])->assertSessionHasNoErrors();
        $this->get($url)->assertSee('24-MB01')->assertSee('$34.00')->assertSee('value="21.5"', false)->assertSee('laragento-admin');
        // from the page of the product; the same quantity again is a new price
        $this->post('/manage/customer-prices', ['scope' => 'product', 'target' => $bag, 'for' => 'vip@example.com', 'kind' => 'price', 'value' => 20])->assertSessionHasNoErrors();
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
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->customer, 'scope' => 'product', 'what' => '24-MB01', 'kind' => 'price', 'value' => 5])->assertForbidden();
        $this->post('/manage/customer-prices/import')->assertForbidden();
        $this->get('/manage/customer-prices/export')->assertForbidden();
        $this->post('/manage/baskets', ['name' => 'x'])->assertForbidden();
        $this->delete('/manage/customer-prices/'.DB::table('laragento_price')->max('id'))->assertForbidden();
    }

    /** @return int with the customer "vip" in it */
    public function test_prices_of_another_company(): void
    {
        $prices = app(CustomerPrices::class);
        $companies = app(Companies::class);
        $mine = $this->company();
        [$other, $third] = [$companies->create('Globex'), $companies->create('Third')];
        $prices->save('company', $other, 'product', $this->id('24-MB01'), 20);
        $prices->save('company', $other, 'product', $this->id('24-MB04'), 10);
        $prices->save('company', $third, 'product', $this->id('24-MB05'), 1);
        $this->admin();
        $this->login('vip');
        $url = "/manage/companies/{$mine}/prices-from";
        $this->bag()->assertDontSee('$20.00');
        $this->put($url, ['prices_from' => 'ACME'])->assertSessionHasErrors('prices_from');
        $this->put($url, ['prices_from' => 'Nobody'])->assertSessionHasErrors('prices_from');
        $this->put($url, ['prices_from' => 'Globex'])->assertSessionHasNoErrors();
        $this->bag()->assertSee('$20.00');
        // an own price is before it, also when it is higher, and the rest stays
        $prices->save('company', $mine, 'product', $this->id('24-MB01'), 25);
        $this->bag()->assertSee('$25.00')->assertDontSee('$20.00');
        $this->get('/strive-shoulder-pack.html')->assertOk()->assertSee('$10.00');
        // only one step: the prices of the third company are not taken
        $companies->setRules($other, ['prices_from' => $third]);
        $this->get('/wayfarer-messenger-bag.html')->assertOk()->assertDontSee('$1.00');
        $this->get("/manage/companies/{$mine}")->assertOk()->assertSee('value="Globex"', false);
        $companies->remove($other);
        $this->assertNull($companies->find($mine)->prices_from);
        $this->get('/strive-shoulder-pack.html')->assertDontSee('$10.00');
    }

    private function company(): int
    {
        $id = app(Companies::class)->create('ACME');
        app(Companies::class)->assign($this->customer, $id);

        return $id;
    }

    /** @return float[] what the customer who is logged in pays for one, for each of the quantities */
    private function prices(string $sku, array $quantities): array
    {
        $this->app->forgetScopedInstances();

        return array_map(fn ($qty) => round(Prices::make()->final($sku, qty: $qty), 2), $quantities);
    }

    private function price(string $sku, float $price, float $qty = 1): void
    {
        app(CustomerPrices::class)->save('customer', $this->customer, 'product', $this->id($sku), $price, qty: $qty);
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
