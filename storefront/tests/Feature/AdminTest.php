<?php

namespace Tests\Feature;

use App\Admin\OrderGrid;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\MagentoPassword;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminTest extends TestCase
{
    private const NAME = 'laragento-admin';

    private const PASSWORD = 'Strong-pass-1';

    private const GRIDS = ['orders' => 'sales_order_grid', 'invoices' => 'sales_invoice_grid', 'customers' => 'customer_entity', 'products' => 'catalog_product_entity'];

    public function test_only_an_admin_comes_in(): void
    {
        $this->admin();
        $this->get('/manage/orders')->assertRedirect('/manage/login');
        $this->getJson('/manage/orders/data')->assertUnauthorized();
        $this->get('/manage/login')->assertOk()->assertHeader('X-Frame-Options', 'DENY');
        $this->from('/manage/login')->post('/manage/login', ['username' => self::NAME, 'password' => 'wrong'])->assertRedirect('/manage/login')->assertSessionHasErrors();
        $this->get('/manage/orders')->assertRedirect('/manage/login');
        $this->enter()->assertRedirect('/manage/orders');
        $this->get('/')->assertOk();
        $this->assertTrue(Cache::make()->isOn(Cache::DATA));
        $this->assertStringContainsString('no-store', $this->get('/manage/orders')->assertOk()->headers->get('Cache-Control'));
        // the cache is for the storefront; the panel keeps only the settings
        $this->assertSame([true, false, false], array_map(Cache::make()->isOn(...), [Cache::CONFIG, Cache::DATA, Cache::FPC]));
        $this->post('/manage/logout')->assertRedirect('/manage/login');
        $this->get('/manage/orders')->assertRedirect('/manage/login');
    }

    public function test_a_new_password_ends_the_visit(): void
    {
        $id = $this->admin();
        $this->enter();
        $this->get('/manage/orders')->assertOk();
        DB::table('admin_user')->where('user_id', $id)->update(['password' => MagentoPassword::make()->hash('Another-pass-1')]);
        $this->app->forgetScopedInstances();
        $this->get('/manage/orders')->assertRedirect('/manage/login');
    }

    public function test_a_long_pause_ends_the_visit(): void
    {
        $this->admin();
        $this->enter();
        $this->app->forgetScopedInstances();
        $this->withSession(['admin' => ['seen' => 0] + session('admin')])->get('/manage/orders')->assertRedirect('/manage/login');
    }

    public function test_the_role_of_magento(): void
    {
        $this->admin('Magento_Sales::sales_order');
        $this->enter();
        $this->get('/manage/orders')->assertOk()->assertDontSee('/manage/customers');
        $this->get('/manage/customers')->assertForbidden();
        $this->getJson('/manage/customers/data')->assertForbidden();
        // the list is allowed, one order is another resource
        $this->get('/manage/orders/'.DB::table('sales_order_grid')->max('entity_id'))->assertForbidden();
        $this->get('/manage/nothing')->assertNotFound();
    }

    #[DataProvider('grids')]
    public function test_a_table_and_a_page(string $name, string $table): void
    {
        $this->admin();
        $this->enter();
        $this->get("/manage/{$name}")->assertOk()->assertSee('data-role="table"', false);
        $page = $this->getJson("/manage/{$name}/data?pageSize=5")->assertOk()->json();
        $this->assertSame(DB::table($table)->count(), $page['total']);
        $this->assertNotEmpty($page['data']);
        $ids = array_column($page['data'], 'id');
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids, 'The newest are first');
        foreach ($ids as $id) {
            $this->get("/manage/{$name}/{$id}")->assertOk();
        }
        $this->get("/manage/{$name}/999999999")->assertNotFound();
        // every column can be sorted
        foreach (array_keys($page['data'][0]) as $field) {
            $this->getJson("/manage/{$name}/data?pageSize=2&sortField={$field}&sortOrder=desc")->assertOk();
        }
    }

    public static function grids(): array
    {
        return array_map(fn ($name, $table) => [$name, $table], array_keys(self::GRIDS), self::GRIDS);
    }

    public function test_the_attributes_of_a_product(): void
    {
        $this->admin();
        $this->enter();
        $page = $this->get('/manage/products/'.$this->id('MH01'))->assertOk()->assertSee('Chaz Kangeroo Hoodie')->getContent();
        $text = preg_replace('/\s+/', ' ', strip_tags(str_replace('</dt>', ':', $page)));
        $this->assertStringContainsString('Tax Class:Taxable Goods', $text);
        $this->assertStringContainsString('Erin Recommends:', $text);
        // the numbers of the statuses are not the numbers of the options
        $this->assertStringNotContainsString('Enable Product', $text);
    }

    public function test_a_small_picture_of_a_product(): void
    {
        $this->admin();
        $this->enter();
        $url = '/manage/products/data?filter[sku]=MH01';
        $row = fn () => collect($this->getJson($url)->assertOk()->json('data'))->firstWhere('sku', 'MH01');
        $this->assertMatchesRegularExpression('~^/img/160/catalog/product/.+\.webp$~', $row()['thumbnail']);
        DB::table('catalog_product_entity_varchar')->where('entity_id', $this->id('MH01'))
            ->where('attribute_id', DB::table('eav_attribute')->where('attribute_code', 'thumbnail')->value('attribute_id'))->update(['value' => 'no_selection']);
        $this->assertSame('', $row()['thumbnail']);
    }

    public function test_an_order_leads_to_its_customer_and_products(): void
    {
        $this->admin();
        $this->enter();
        $product = $this->id('24-MB01');
        $customer = DB::table('customer_entity')->max('entity_id');
        [$order] = $this->orderWith($product);
        DB::table('sales_order')->where('entity_id', $order)->update(['customer_id' => $customer, 'customer_is_guest' => 0]);
        $page = $this->get("/manage/orders/{$order}")->assertOk();
        foreach (["/manage/customers/{$customer}", "/manage/products/{$product}"] as $address) {
            $page->assertSee($address.'"', false);
            $this->get($address)->assertOk();
        }
        // and back
        $this->get("/manage/customers/{$customer}")->assertSee("/manage/orders/{$order}\"", false);
    }

    public function test_an_order_shows_what_magento_shows(): void
    {
        $this->admin();
        $this->enter();
        [$order, $item] = $this->orderWith($this->id('24-MB01'));
        $payment = DB::table('sales_order_payment')->where('parent_id', $order)->value('entity_id');
        DB::table('sales_order')->where('entity_id', $order)->update(['remote_ip' => '203.0.113.7', 'total_due' => 12.34, 'store_name' => "Main\nStore"]);
        DB::table('sales_payment_transaction')->insert(['order_id' => $order, 'payment_id' => $payment, 'txn_id' => 'txn-of-a-test', 'txn_type' => 'capture', 'is_closed' => 1]);
        $page = fn () => $this->get("/manage/orders/{$order}")->assertOk();
        $page()->assertSee(['203.0.113.7', '$12.34', 'Main / Store', 'txn-of-a-test', 'Capture', 'Total Due']);
        $this->setting('sales/general/hide_customer_ip', 1);
        $page()->assertDontSee('203.0.113.7');

        $status = function (array $qty) use ($order, $item) {
            DB::table('sales_order_item')->where('item_id', $item)->update($qty + ['qty_ordered' => 2, 'qty_invoiced' => 0, 'qty_shipped' => 0, 'qty_refunded' => 0, 'qty_canceled' => 0, 'qty_backordered' => 0]);

            return app(OrderGrid::class)->find($order)['statuses'][$item][0];
        };
        $this->assertSame('Ordered', $status([]));
        $this->assertSame('Invoiced', $status(['qty_invoiced' => 2]));
        $this->assertSame('Shipped', $status(['qty_invoiced' => 2, 'qty_shipped' => 2]));
        $this->assertSame('Partial', $status(['qty_invoiced' => 1]));
        $this->assertSame('Refunded', $status(['qty_invoiced' => 2, 'qty_refunded' => 2]));
        $this->assertSame('Canceled', $status(['qty_canceled' => 2]));
        $this->assertSame('Backordered', $status(['qty_backordered' => 2]));
    }

    public function test_the_colors_of_the_statuses(): void
    {
        DB::table('sales_order_status')->insert(['status' => 'packing', 'label' => 'Packing']);
        DB::table('sales_order_status_state')->insert(['status' => 'packing', 'state' => 'processing', 'is_default' => 0, 'visible_on_front' => 1]);
        $tones = app(OrderGrid::class)->tonesOf('status');
        $this->assertSame(['wait', 'work', 'good', 'gray', 'bad', 'stop', 'stop', 'work'], array_map(fn ($label) => $tones[$label],
            ['Pending', 'Processing', 'Complete', 'Closed', 'Canceled', 'On Hold', 'Suspected Fraud', 'Packing']));
        $this->admin();
        $this->enter();
        $order = DB::table('sales_order_grid')->max('entity_id');
        DB::table('sales_order')->where('entity_id', $order)->update(['state' => 'canceled', 'status' => 'canceled']);
        $this->get("/manage/orders/{$order}")->assertOk()->assertSee('status-bad');
    }

    public function test_a_name_with_html_letters(): void
    {
        $this->admin();
        $this->enter();
        $id = $this->id('24-MB01');
        DB::table('catalog_product_entity_varchar')->where('entity_id', $id)
            ->where('attribute_id', DB::table('eav_attribute')->where('attribute_code', 'name')->where('entity_type_id', 4)->value('attribute_id'))->update(['value' => 'Tech&trade; <b>']);
        $this->assertSame('Tech™ <b>', $this->getJson("/manage/products/data?filter[entity_id]={$id}")->json('data.0.name'));
        $this->get("/manage/products/{$id}")->assertOk()->assertSee('Tech™ &lt;b&gt;', false);
        [$order] = $this->orderWith($id);
        DB::table('sales_order_item')->where('order_id', $order)->update(['name' => 'Tech&trade; <b>']);
        $this->get("/manage/orders/{$order}")->assertOk()->assertSee('Tech™ &lt;b&gt;', false);
    }

    public function test_filters(): void
    {
        $this->admin();
        $this->enter();
        $total = fn (string $grid, array $filter) => $this->getJson("/manage/{$grid}/data?".http_build_query(['filter' => $filter]))->assertOk()->json('total');
        $product = DB::table('catalog_product_entity')->orderBy('entity_id')->first();
        $this->assertGreaterThan(0, $total('products', ['sku' => strtolower(substr($product->sku, 0, 4))]));
        $this->assertGreaterThan(0, $total('products', ['sku' => '%'.substr($product->sku, 2)]));
        $this->assertSame(1, $total('products', ['entity_id' => (string) $product->entity_id]));
        $this->assertSame(1, $total('products', ['entity_id' => "..{$product->entity_id}"]));
        $all = DB::table('catalog_product_entity')->count();
        $this->assertSame($all - 1, $total('products', ['entity_id' => ">{$product->entity_id}"]));
        $this->assertSame(0, $total('products', ['entity_id' => '1.5']));
        $this->assertSame(0, $total('products', ['sku' => 'no\\such']));
        $this->assertSame($all, $total('products', ['unknown' => 'x', 'sku' => '']));
        $this->assertSame(DB::table('catalog_product_entity')->where('type_id', 'configurable')->count(), $total('products', ['type_id' => ['configurable']]));
        $this->assertSame(0, $total('products', ['type_id' => ['wrong']]));
        $this->assertSame(DB::table('sales_order_grid')->count(), $total('orders', ['created_at' => '2000..2100']));
        $this->assertSame(0, $total('orders', ['created_at' => '<2000-01-01']));
        foreach (['entity_id' => '1 or 1=1', 'price' => 'abc'] as $field => $wrong) {
            $this->getJson('/manage/products/data?'.http_build_query(['filter' => [$field => $wrong]]))->assertStatus(422)->assertJsonStructure(['message']);
        }
        $this->getJson('/manage/orders/data?filter[created_at]=2026-13')->assertStatus(422);
    }

    /**
     * The first order of the demo store: it is in every copy of its database
     *
     * @return int[] ID of the order and of its item with this product
     */
    private function orderWith(int $product): array
    {
        $item = DB::table('sales_order_item')->whereNull('parent_item_id')->orderBy('item_id')->first(['item_id', 'order_id']);
        DB::table('sales_order_item')->where('item_id', $item->item_id)->update(['product_id' => $product]);

        return [(int) $item->order_id, (int) $item->item_id];
    }

    private function enter()
    {
        return $this->post('/manage/login', ['username' => self::NAME, 'password' => self::PASSWORD]);
    }

    private function admin(string $resource = 'Magento_Backend::all'): int
    {
        $id = (int) DB::table('admin_user')->insertGetId([
            'username' => self::NAME, 'email' => 'laragento-admin@example.com', 'firstname' => 'Anna', 'lastname' => 'Bond', 'is_active' => 1,
            'password' => MagentoPassword::make()->hash(self::PASSWORD),
        ], 'user_id');
        $role = fn (int $parent, string $type, int $user) => (int) DB::table('authorization_role')->insertGetId([
            'parent_id' => $parent, 'tree_level' => $parent ? 2 : 1, 'sort_order' => 0, 'role_type' => $type, 'user_id' => $user, 'user_type' => '2', 'role_name' => self::NAME,
        ], 'role_id');
        $group = $role(0, 'G', 0);
        $role($group, 'U', $id);
        DB::table('authorization_rule')->insert(['role_id' => $group, 'resource_id' => $resource, 'permission' => 'allow']);

        return $id;
    }
}
