<?php

namespace Tests\Feature;

use App\Support\Catalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CatalogProductEntity;
use Tests\TestCase;

/** A visitor sees the same products, categories and prices as in Magento */
class StorefrontRulesTest extends TestCase
{
    use DatabaseTransactions;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Catalog::largestCategoryId() ?? $this->markTestSkipped('No category has products.');
    }

    public function test_pages_of_a_category_have_every_visible_product_once(): void
    {
        $seen = [];
        $page = 0;
        do {
            $view = $this->get("/category/{$this->category}?page=".++$page)->assertOk();
            array_push($seen, ...$view->viewData('products')->pluck('entity_id'));
        } while ($page < $view->viewData('totalPages'));

        $this->assertCount($view->viewData('totalProducts'), $seen);
        $this->assertSame($seen, array_unique($seen));
        $this->assertEqualsCanonicalizing(Catalog::productsOfCategory($this->category)->pluck('product_id')->all(), $seen);
    }

    public function test_product_that_is_switched_off(): void
    {
        $product = $this->firstProduct();
        $total = Catalog::productsOfCategory($this->category)->count();
        $this->get("/product/{$product}")->assertOk();

        $this->setAttribute('product', $product, 'status', 2);

        $this->get("/product/{$product}")->assertNotFound();
        $this->assertSame($total - 1, Catalog::productsOfCategory($this->category)->count());
        $this->assertNotSame($product, $this->firstProduct());
    }

    public function test_product_that_is_not_visible_alone(): void
    {
        $product = $this->firstProduct();

        $this->setAttribute('product', $product, 'visibility', 1);
        $this->get("/product/{$product}")->assertNotFound();
        $this->assertNotSame($product, $this->firstProduct());

        // "Search" only: it has a page, but it is not in the lists
        $this->setAttribute('product', $product, 'visibility', 3);
        $this->get("/product/{$product}")->assertOk();
        $this->assertNotSame($product, $this->firstProduct());
    }

    public function test_category_that_is_switched_off(): void
    {
        $this->setAttribute('category', $this->category, 'is_active', 0);

        $this->get("/category/{$this->category}")->assertNotFound();
        $other = $this->get('/')->assertOk()->viewData('featuredCategoryId');
        $this->assertNotSame($this->category, $other);
        $this->get("/category/{$other}")->assertOk();
    }

    public function test_configurable_product_has_the_price_of_its_cheapest_part(): void
    {
        $product = CatalogProductEntity::where('type_id', 'configurable')
            ->whereIn('entity_id', DB::table('catalog_product_index_price')->select('entity_id'))
            ->firstOrFail()->entity_id;
        $lowest = DB::table('catalog_product_index_price')
            ->where('entity_id', $product)->where('customer_group_id', 0)->min('min_price');

        $view = $this->get("/product/{$product}")->assertOk()->assertDontSee('Price not set');

        $this->assertEquals($lowest, $view->viewData('price'));
        $this->assertGreaterThan(0, $lowest);
    }

    public function test_description_is_html_and_the_rest_is_text(): void
    {
        $product = $this->firstProduct();
        $this->setAttribute('product', $product, 'description', '<p>Soft <b>wool</b></p>{{widget type="A"}}');
        $this->setAttribute('product', $product, 'name', 'Sweater <script>alert(1)</script>');

        $this->get("/product/{$product}")->assertOk()
            ->assertSee('<p>Soft <b>wool</b></p>', false)
            ->assertDontSee('{{widget', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_every_link_of_the_breadcrumbs_opens(): void
    {
        $crumbs = $this->get('/product/'.$this->firstProduct())->assertOk()->viewData('breadcrumbs');

        $this->assertNotEmpty($crumbs);
        foreach ($crumbs as $crumb) {
            $this->get("/category/{$crumb['id']}")->assertOk()->assertSee($crumb['name']);
        }
    }

    public function test_strange_addresses_are_not_errors(): void
    {
        foreach (['/category/99999999999999999999', '/product/99999999999', '/product/-1', '/product/1x'] as $address) {
            $this->get($address)->assertNotFound();
        }
        foreach (['-5', '0', 'abc', '999999'] as $page) {
            $this->get("/category/{$this->category}?page={$page}")->assertOk();
        }
    }

    private function firstProduct(): int
    {
        return $this->get("/category/{$this->category}")->assertOk()->viewData('products')[0]['entity_id'];
    }
}
