<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laragento\B2B\Companies;
use Laragento\B2B\CustomerCatalog;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Categories;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Sitemap;
use Laragento\Modules\Tokens;
use Tests\Enterprise;
use Tests\TestCase;

/** Products and categories that are hidden from everyone, a company or a customer, or shown only to them */
class CustomerCatalogTest extends TestCase
{
    use Enterprise;

    private const EMAIL = 'vip@example.com';

    private const PASSWORD = 'Strong-pass-1';

    private int $customer;

    private int $company;

    protected function prepareShop(): void
    {
        parent::prepareShop();
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->customer = (int) DB::table('customer_entity')->where('email', self::EMAIL)->value('entity_id');
        $this->company = app(Companies::class)->create('ACME');
        app(Companies::class)->assign($this->customer, $this->company);
    }

    public function test_a_hidden_product_is_nowhere(): void
    {
        $this->bag()->assertOk();
        $before = Categories::make()->products($this->category('gear/bags.html'), perPage: 200)['total'];
        $this->rule('everyone', 'product', $this->id('24-MB01'), false);

        $this->bag()->assertNotFound();
        $this->get('/catalogsearch/result?q=joust')->assertOk()->assertDontSee('/joust-duffle-bag.html');
        $this->get('/gear/bags.html')->assertOk()->assertDontSee('/joust-duffle-bag.html');
        $list = Categories::make()->products($this->category('gear/bags.html'), perPage: 200);
        $this->assertSame([$before - 1, $before - 1], [$list['total'], count($list['items'])]);
        $this->getJson("/api/products/{$this->id('24-MB01')}")->assertNotFound();
        $this->assertStringNotContainsString('joust-duffle-bag.html', json_encode(Sitemap::make()->urls('products-1'), JSON_UNESCAPED_SLASHES));
        $this->add('24-MB01')->assertStatus(422);
        $this->rule('everyone', 'product', $this->id('24-MB01'), null);
        $this->add('24-MB01')->assertOk();
        $this->rule('everyone', 'product', $this->id('24-MB01'), false);
        // it was in the cart before
        $this->postJson('/checkout', ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'total' => 42.4])->assertStatus(422);

        // the company sees it, and one of its customers does not
        $this->rule('company', 'product', $this->id('24-MB01'), true);
        $this->login();
        $this->bag()->assertOk()->assertHeader('X-Laragento-Cache', 'SKIP');
        $this->add('24-MB01')->assertOk();
        $this->rule('customer', 'product', $this->id('24-MB01'), false);
        $this->bag()->assertNotFound();
        $this->rule('customer', 'product', $this->id('24-MB01'), null);
        $this->bag()->assertOk();
    }

    public function test_a_header_does_not_hide_who_is_logged_in(): void
    {
        $this->rule('company', 'product', $this->id('24-MB01'), false);
        $this->login();
        $this->bag()->assertNotFound();
        // a token is for the API only
        $this->get('/joust-duffle-bag.html', ['Authorization' => 'Bearer x'])->assertNotFound();
        $this->postJson('/checkout/cart', ['sku' => '24-MB01'], ['Authorization' => 'Bearer x'])->assertStatus(422);
    }

    public function test_the_sitemap_is_the_one_of_everybody(): void
    {
        $this->rule('everyone', 'product', $this->id('24-MB01'), false);
        $this->rule('company', 'product', $this->id('24-MB01'), true);
        $this->login();
        $this->bag()->assertOk();
        // it is kept for all visitors and robots, whoever asks first
        $this->get('/sitemap-products-1.xml')->assertOk()->assertDontSee('joust-duffle-bag.html')->assertSee('.html');
    }

    public function test_a_hidden_category(): void
    {
        [$gear, $bags] = [$this->category('gear.html'), $this->category('gear/bags.html')];
        $this->get('/')->assertSee('/gear/bags.html');
        $this->rule('everyone', 'category', $bags, false);
        // the page of before is not from the cache
        $this->get('/')->assertOk()->assertDontSee('/gear/bags.html')->assertSee('/gear/watches.html');
        $this->get('/gear/bags.html')->assertNotFound();
        // a link that somebody has written into a text of Magento stays
        $this->assertNotContains($bags, array_column(Categories::make()->get($gear)['children'], 'id'));
        // the bag is in Gear too, but the deeper category is nearer
        $this->bag()->assertNotFound();
        $this->getJson("/api/categories/{$bags}")->assertNotFound();
        $this->assertStringNotContainsString('/gear/bags.html', json_encode($this->getJson('/api/categories')->assertOk()->json(), JSON_UNESCAPED_SLASHES));
        $this->assertStringNotContainsString('gear/bags.html', json_encode(Sitemap::make()->urls('categories'), JSON_UNESCAPED_SLASHES));

        // the product alone is nearer than its category
        $this->rule('everyone', 'product', $this->id('24-MB01'), true);
        $this->bag()->assertOk()->assertDontSee('/gear/bags.html');
        $this->rule('everyone', 'product', $this->id('24-MB01'), null);

        // all of Gear is hidden and the company sees only the bags: they are in the menu without Gear
        $this->rule('everyone', 'category', $bags, null);
        $this->rule('everyone', 'category', $gear, false);
        $this->rule('company', 'category', $bags, true);
        $this->bag()->assertNotFound();
        $this->login();
        $this->bag()->assertOk();
        $this->get('/')->assertOk()->assertSee('/gear/bags.html')->assertDontSee('/gear/watches.html');
        $this->get('/gear.html')->assertNotFound();
        $this->get('/gear/bags.html')->assertOk()->assertSee('/joust-duffle-bag.html');

        // the assignment of Magento at the moment
        DB::table('catalog_category_product')->where('category_id', $bags)->where('product_id', $this->id('24-MB01'))->delete();
        $this->bag()->assertNotFound();
    }

    public function test_a_rule_of_one_website(): void
    {
        $save = fn (bool $isShown, int $website) => app(CustomerCatalog::class)->save('everyone', 0, 'product', $this->id('24-MB01'), $isShown, website: $website);
        $save(false, 99);
        $this->bag()->assertOk();
        $save(false, 0);
        $this->bag()->assertNotFound();
        $save(true, 1);
        $this->bag()->assertOk();
    }

    public function test_a_hidden_variant(): void
    {
        $page = '/chaz-kangeroo-hoodie.html';
        $variants = fn () => count($this->getJson("/api/products/{$this->id('MH01')}/configurations")->assertOk()->json('variants'));
        $all = $variants();
        $this->rule('everyone', 'product', $this->id('MH01-M-Black'), false);
        $this->assertSame($all - 1, $variants());
        $this->get($page)->assertOk();
        // the main product hides all of them
        $this->rule('everyone', 'product', $this->id('MH01'), false);
        $this->get($page)->assertNotFound();
        $this->add('MH01-M-Gray')->assertStatus(422);
    }

    public function test_the_api_knows_the_customer(): void
    {
        $this->rule('company', 'product', $this->id('24-MB01'), false);
        $token = Tokens::make()->issue(CustomerEntity::findOrFail($this->customer));
        $this->getJson("/api/products/{$this->id('24-MB01')}")->assertOk();
        $this->getJson("/api/products/{$this->id('24-MB01')}", ['Authorization' => "Bearer {$token}"])->assertNotFound();
    }

    public function test_the_admin_hides_and_shows(): void
    {
        $this->admin();
        $bags = $this->category('gear/bags.html');
        $this->get('/manage/customer-catalog')->assertOk()->assertSee('Hide');
        $send = fn (array $fields) => $this->post('/manage/customer-catalog', $fields);
        $send(['categories' => [$bags, $this->category('gear.html')], 'show' => 0])->assertSessionHasNoErrors();
        $send(['what' => '24-MB01', 'for' => 'ACME', 'show' => 1])->assertSessionHasNoErrors();
        $send(['what' => '24-MB01', 'owner' => 'customer', 'owner_id' => $this->customer, 'show' => 0])->assertSessionHasNoErrors();
        $send(['what' => 'none', 'show' => 0])->assertSessionHasErrors('what');
        $send(['what' => '24-MB01', 'for' => 'Nobody', 'show' => 0])->assertSessionHasErrors('for');
        $send(['categories' => [999999], 'show' => 0])->assertSessionHasErrors('categories');
        $this->assertSame(4, DB::table('laragento_catalog')->count());
        $this->get("/manage/companies/{$this->company}")->assertOk()->assertSee('24-MB01')->assertSee('Shown');
        $this->get("/manage/customers/{$this->customer}")->assertOk()->assertSee('Hidden');
        $this->get("/manage/products/{$this->id('24-MB01')}")->assertOk()->assertSee('ACME')->assertSee(self::EMAIL);
        $this->getJson('/manage/customer-catalog/data?filters='.urlencode(json_encode(['owner' => 'everyone'])))->assertOk()->assertSee('Everyone');
        $rule = DB::table('laragento_catalog')->where('owner', 'everyone')->value('id');
        $this->get("/manage/customer-catalog/{$rule}")->assertOk()->assertSee('Gear');
        $this->delete("/manage/customer-catalog/{$rule}")->assertRedirect();
        // with its catalog
        app(Companies::class)->remove($this->company);
        $this->assertSame(2, DB::table('laragento_catalog')->count());
    }

    public function test_files(): void
    {
        $this->admin();
        $send = fn (string $list, string $text, array $fields = []) => $this->post("/manage/{$list}/import", $fields + ['file' => UploadedFile::fake()->createWithContent('list.csv', $text)]);
        $file = fn (string $list) => $this->get("/manage/{$list}/export")->assertOk()->streamedContent();
        $bags = $this->category('gear/bags.html');

        $send('customer-catalog', "name,sku,category,show\n*,,Gear/Bags,no\nACME,,{$bags},yes\n".self::EMAIL.",24-mb01,,0\n")->assertSessionHasNoErrors();
        $text = $file('customer-catalog');
        $this->assertStringContainsString('*,,"Default Category / Gear / Bags",no,', $text);
        $this->assertStringContainsString(self::EMAIL.',24-MB01,,no,', $text);
        // the exported file is right for an import
        $send('customer-catalog', $text)->assertSessionHasNoErrors();
        $this->assertSame($text, $file('customer-catalog'));
        $send('customer-catalog', "sku;category;show\n24-MB04;;no\n24-MB01;;\n", ['owner' => 'customer', 'owner_id' => $this->customer])->assertSessionHasNoErrors();
        $this->assertSame([$this->id('24-MB04')], DB::table('laragento_catalog')->where('owner', 'customer')->pluck('target_id')->map(fn ($id) => (int) $id)->all());
        $send('customer-catalog', "name,sku,category,show\nNobody,24-MB01,,no\n*,none,,no\n*,,Nothing,no\n*,24-MB01,Gear,no\n*,24-MB01,,maybe\n")->assertSessionHasErrors('file');
        $this->assertCount(5, session('errors')->get('file'));

        $send('baskets', "basket,sku,category,remove\nTwo,24-MB01,,\nTwo,24-MB04,,\nTwo,,Gear / Bags,\n")->assertSessionHasNoErrors();
        $send('baskets', "basket,sku,category,remove\nTwo,24-MB04,,yes\n")->assertSessionHasNoErrors();
        $this->assertSame("basket,sku,category,remove\nTwo,24-MB01,,\nTwo,,\"Default Category / Gear / Bags\",\n", $file('baskets'));
        $send('baskets', "basket,sku,category\nThree,24-MB01,\nThree,none,\n")->assertSessionHasErrors('file');
        $this->assertSame(1, DB::table('laragento_basket')->count());

        $send('companies', "company,email\nGlobex,".self::EMAIL."\nEmpty,\n")->assertSessionHasNoErrors();
        $this->assertSame("company,email,role\nACME,,\nEmpty,,\nGlobex,".self::EMAIL.",buyer\n", $file('companies'));
        $send('companies', "company,email\n,".self::EMAIL."\n")->assertSessionHasNoErrors();
        $this->assertNull(app(Companies::class)->ofCustomer($this->customer));
        $send('companies', "company,email,role\nGlobex,".self::EMAIL.",supervisor\n")->assertSessionHasNoErrors();
        $this->assertStringContainsString('Globex,'.self::EMAIL.",supervisor\n", $file('companies'));
        // without the column nothing changes, and in another company it is over
        $send('companies', "company,email\nGlobex,".self::EMAIL."\n");
        $this->assertStringContainsString(self::EMAIL.',supervisor', $file('companies'));
        $send('companies', "company,email\nACME,".self::EMAIL."\n");
        $this->assertStringNotContainsString('supervisor', $file('companies'));
        $send('companies', "company,email,role\nACME,".self::EMAIL.",maybe\n")->assertSessionHasErrors('file');

        // other capitals are the same company, as in MySQL
        $this->assertSame($this->company, app(Companies::class)->idOf('acme'));
        $this->assertSame(1, DB::table('laragento_company')->whereRaw('lower(name) = ?', ['acme'])->count());
        // a name that Excel would count as a formula comes back as it was
        app(Companies::class)->create('=Formula');
        $this->assertStringContainsString("'=Formula,,", $file('companies'));
        $send('companies', $file('companies'))->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('laragento_company')->where('name', '=Formula')->count());
        // a file in the letters of Windows says so, and is not an error of the database
        $send('companies', "company,email\nM\xFCller,\n")->assertSessionHasErrors();
        $this->assertStringContainsString('UTF-8', implode(' ', session('errors')->all()));
        $send('companies', "company,email\nNew,nobody@example.com\n")->assertSessionHasErrors('file');
        $this->assertNull(app(Companies::class)->idOf('New'));

        file_put_contents($path = tempnam(sys_get_temp_dir(), 'csv'), "name,category,show\n*,Gear,no\n");
        $this->artisan('laragento:import', ['list' => 'customer-catalog', 'file' => $path])->assertSuccessful();
        $this->artisan('laragento:import', ['list' => 'orders', 'file' => $path])->assertFailed();
        unlink($path);
    }

    public function test_an_admin_without_the_right(): void
    {
        $this->admin('Magento_Sales::sales_order');
        $this->post('/manage/customer-catalog', ['what' => '24-MB01', 'show' => 0])->assertForbidden();
        foreach (['customer-catalog', 'baskets', 'companies', 'customer-prices'] as $list) {
            $this->get("/manage/{$list}/export")->assertForbidden();
            $this->post("/manage/{$list}/import")->assertForbidden();
        }
    }

    public function test_only_products_and_categories(): void
    {
        $this->expectException(ModuleException::class);
        $this->rule('company', 'page', 1, false);
    }

    private function rule(string $owner, string $scope, int $target, ?bool $isShown): void
    {
        app(CustomerCatalog::class)->save($owner, ['everyone' => 0, 'company' => $this->company, 'customer' => $this->customer][$owner], $scope, $target, $isShown);
    }

    private function category(string $path): int
    {
        return (int) DB::table('url_rewrite')->where('entity_type', 'category')->where('request_path', $path)->where('store_id', 1)->value('entity_id');
    }

    private function bag()
    {
        return $this->get('/joust-duffle-bag.html');
    }

    private function login(): void
    {
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertSessionHasNoErrors();
    }
}
