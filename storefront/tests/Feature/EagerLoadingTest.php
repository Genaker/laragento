<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Cache;
use Laragento\Modules\Customers;
use Laragento\Modules\Wishlists;
use Tests\TestCase;

/** A page with more products must not send more queries. The cache is off, it would hide them. */
class EagerLoadingTest extends TestCase
{
    private const SKUS = ['24-MB01', '24-MB04', '24-MB03', '24-MB05', '24-MB06'];

    private int $queries = 0;

    /** @var string[] */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::make()->using(null);
        DB::table('cataloginventory_stock_item')->whereIn('product_id', array_map($this->id(...), self::SKUS))->update(['qty' => 10, 'is_in_stock' => 1]);
        DB::listen(function ($query) {
            $this->queries++;
            $this->asked[] = $query->sql.' '.json_encode($query->bindings);
        });
    }

    public function test_the_cart_and_the_checkout(): void
    {
        $pages = ['/checkout/cart', '/checkout', '/'];
        // these two have different tax classes, and there is one query for each class
        $this->add(self::SKUS[0])->assertOk();
        $this->add(self::SKUS[1])->assertOk();
        $two = array_map($this->queriesOf(...), $pages);
        foreach (array_slice(self::SKUS, 2) as $sku) {
            $this->add($sku)->assertOk();
        }
        $this->assertSame(array_combine($pages, $two), array_combine($pages, array_map($this->queriesOf(...), $pages)));
        $this->assertLessThan(120, max($two));
    }

    public function test_the_wish_list(): void
    {
        Customers::make()->register('eager@example.com', 'Secret-123', 'Anna', 'Bond');
        $this->post('/customer/login', ['email' => 'eager@example.com', 'password' => 'Secret-123']);
        $customer = CustomerEntity::where('email', 'eager@example.com')->firstOrFail();
        Wishlists::make()->add($customer, self::SKUS[0]);
        $one = $this->queriesOf('/wishlist');
        foreach (array_slice(self::SKUS, 1) as $sku) {
            Wishlists::make()->add($customer, $sku);
        }
        $this->assertSame($one, $this->queriesOf('/wishlist'));
        $this->get('/wishlist')->assertSee('Strive Shoulder Pack');
    }

    public function test_the_comparison(): void
    {
        $this->post('/compare/'.$this->id(self::SKUS[0]));
        $this->post('/compare/'.$this->id(self::SKUS[1]));
        $two = $this->queriesOf('/catalog/product_compare');
        foreach (array_slice(self::SKUS, 2) as $sku) {
            $this->post('/compare/'.$this->id($sku));
        }
        $this->assertSame($two, $this->queriesOf('/catalog/product_compare'));
    }

    public function test_a_product_and_a_category(): void
    {
        $this->assertLessThan(100, $this->queriesOf('/chaz-kangeroo-hoodie.html'));
        $this->assertLessThan(70, $this->queriesOf('/men/tops-men.html'));
        $this->assertLessThan(60, $this->queriesOf('/'));
    }

    public function test_the_colors_in_a_category(): void
    {
        $ids = DB::table('catalog_product_entity')->where('type_id', 'configurable')->orderBy('entity_id')->limit(36)->pluck('entity_id');
        $two = $this->queriesOf('/swatches?ids='.$ids->take(2)->implode(','));
        $this->assertSame($two, $this->queriesOf('/swatches?ids='.$ids->implode(',')));
        $this->assertGreaterThan(30, count($this->get('/swatches?ids='.$ids->implode(','))->json()));
    }

    public function test_no_page_asks_the_same_twice(): void
    {
        Cache::make()->using(cache()->store('array'), types: [Cache::CONFIG, Cache::DATA]);
        $pages = ['/', '/men/tops-men.html', '/chaz-kangeroo-hoodie.html', '/fusion-backpack.html', '/set-of-sprite-yoga-straps.html', '/catalogsearch/result?q=bag',
            '/swatches?ids='.$this->id('MH01'), '/api/products/'.$this->id('MH01').'?include=all', '/catalog/product_compare', '/checkout/cart', '/checkout'];
        Customers::make()->register('once@example.com', 'Secret-123', 'Anna', 'Bond');
        $this->add(self::SKUS[0])->assertOk();
        $this->add(self::SKUS[1])->assertOk();
        array_map($this->assertAskedOnce(...), $pages);
        $this->post('/customer/login', ['email' => 'once@example.com', 'password' => 'Secret-123']);
        $this->post('/compare/'.$this->id(self::SKUS[0]));
        array_map($this->assertAskedOnce(...), [...$pages, '/customer/account', '/customer/orders', '/customer/addresses', '/wishlist', '/customer/alerts']);
    }

    private function assertAskedOnce(string $page): void
    {
        $this->get($page)->assertOk();
        $this->asked = [];
        $this->get($page)->assertOk();
        $this->assertSame([], array_keys(array_filter(array_count_values($this->asked), fn ($times) => $times > 1)), $page);
    }

    private function queriesOf(string $page): int
    {
        // the attributes are remembered by the connection, so the first visit is only a warm-up
        $this->get($page)->assertOk();
        $this->queries = 0;
        $this->get($page);

        return $this->queries;
    }
}
