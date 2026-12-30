<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Prices;
use Laragento\Modules\Products;
use Tests\TestCase;

/** Data for the pages of products and categories, and the JSON API */
class PageDataTest extends TestCase
{
    use DatabaseTransactions;

    private const JACKETS = 14;
    private const BLACK = 49;

    // a product

    public function test_product(): void
    {
        $product = Products::make()->get('MH01');
        $this->assertSame(['MH01', 'configurable', 'Chaz Kangeroo Hoodie', 'chaz-kangeroo-hoodie.html', true],
            [$product['sku'], $product['type'], $product['name'], $product['url'], $product['in_stock']]);
        $this->assertStringEndsWith('.jpg', $product['image']);
        $this->assertNull(Products::make()->get('nothing'));
        $this->assertNull(Products::make()->get('MH01-M-Black'), 'it has no page of its own');
        $this->setAttribute('product', $this->id('MH01'), 'status', 2);
        $this->assertNull(Products::make()->get('MH01'));
    }

    public function test_description_without_directives(): void
    {
        $this->setAttribute('product', $this->id('24-MB01'), 'description', '<img src="{{media url="wysiwyg/a.jpg"}}">{{widget type="x"}}!');
        $this->assertMatchesRegularExpression('~^<img src="[^"{]*/media/wysiwyg/a\.jpg">!$~', Products::make()->get('24-MB01')['description']);
    }

    public function test_configurations(): void
    {
        $data = Products::make()->configurations('MH01');
        $this->assertCount(15, $data['variants']);
        $this->assertSame(['size', 'color'], array_column($data['attributes'], 'code'));
        $this->assertSame(['XS', 'S', 'M', 'L', 'XL'], array_column($data['attributes'][0]['options'], 'label'));
        $black = collect($data['variants'])->firstWhere('sku', 'MH01-M-Black');
        $this->assertSame([self::BLACK, true, Prices::make()->final('MH01-M-Black')], [$black['options']['color'], $black['in_stock'], $black['price']]);
        $this->assertStringContainsString('black', $black['image']);

        DB::table('cataloginventory_stock_item')->where('product_id', $black['id'])->update(['is_in_stock' => 0]);
        $this->setAttribute('product', $black['id'], 'special_price', 1);
        $black = collect(Products::make()->configurations('MH01')['variants'])->firstWhere('sku', 'MH01-M-Black');
        $this->assertSame([false, 1.0, 52.0], [$black['in_stock'], $black['price'], $black['old_price']]);
        $this->assertSame(['attributes' => [], 'variants' => []], Products::make()->configurations('24-MB01'));
    }

    public function test_swatches(): void
    {
        $swatches = Products::make()->swatches('MH01');
        $this->assertSame(['type' => 'color', 'value' => '#000000'], $swatches['color'][self::BLACK]);
        $this->assertContains(['type' => 'text', 'value' => 'M'], $swatches['size']);
        DB::table('eav_attribute_option_swatch')->where('option_id', self::BLACK)->update(['type' => 2, 'value' => '/b/black.png']);
        $this->assertSame('image', Products::make()->swatches('MH01')['color'][self::BLACK]['type']);
        $this->assertStringEndsWith('/media/attribute/swatch/b/black.png', Products::make()->swatches('MH01')['color'][self::BLACK]['value']);
    }

    public function test_gallery(): void
    {
        $gallery = Products::make()->gallery('MH01');
        $this->assertCount(3, $gallery);
        $this->assertSame([true, false, false], array_column($gallery, 'is_main'));
        $ids = DB::table('catalog_product_entity_media_gallery_value')->where('entity_id', $this->id('MH01'))->orderBy('position')->pluck('value_id');
        // hidden only in this store, and another name there
        DB::table('catalog_product_entity_media_gallery_value')->insert([
            ['value_id' => $ids[1], 'store_id' => 1, 'entity_id' => $this->id('MH01'), 'label' => null, 'position' => null, 'disabled' => 1],
            ['value_id' => $ids[0], 'store_id' => 1, 'entity_id' => $this->id('MH01'), 'label' => 'Front', 'position' => 9, 'disabled' => 0],
        ]);
        $gallery = Products::make()->gallery('MH01');
        $this->assertSame(['Front', true], [$gallery[1]['label'], $gallery[1]['is_main']], 'it is the last one now');
        $this->assertCount(2, $gallery);
    }

    public function test_related_products(): void
    {
        $related = Products::make()->related('MH01');
        $this->assertNotEmpty($related);
        $this->assertNotNull($related[0]['price']);
        DB::table('cataloginventory_stock_item')->where('product_id', $related[0]['id'])->update(['is_in_stock' => 0]);
        $this->assertSame(array_slice(array_column($related, 'id'), 1), array_column(Products::make()->related('MH01'), 'id'));
        $this->assertCount(3, Products::make()->grouped('24-WG085_Group'));
        $this->assertContains(['code' => 'material', 'label' => 'Material', 'value' => 'Wool'], Products::make()->attributes('MH01'));
    }

    // a category

    public function test_category_and_menu(): void
    {
        $category = Categories::make()->get(self::JACKETS);
        $this->assertSame(['Jackets', ['Men', 'Tops']], [$category['name'], array_column($category['parents'], 'name')]);
        $this->assertNull(Categories::make()->get(2), 'the root has no page');
        $men = collect(Categories::make()->tree())->firstWhere('name', 'Men');
        $this->assertSame(['Tops', 'Bottoms'], array_column($men['children'], 'name'));
        $this->setAttribute('category', self::JACKETS, 'is_active', 0);
        $this->assertNull(Categories::make()->get(self::JACKETS));
    }

    public function test_products_of_a_category(): void
    {
        $all = Categories::make()->products(self::JACKETS, perPage: 100);
        $this->assertSame([$all['total'], 1], [count($all['items']), $all['pages']]);
        $ids = array_column($all['items'], 'id');
        $pages = [];
        for ($page = 1; $page <= ceil($all['total'] / 4); $page++) {
            array_push($pages, ...array_column(Categories::make()->products(self::JACKETS, page: $page, perPage: 4)['items'], 'id'));
        }
        $this->assertSame($ids, $pages, 'every product is on one page');
        $prices = array_column(Categories::make()->products(self::JACKETS, sort: '-price', perPage: 100)['items'], 'price');
        $sorted = $prices;
        rsort($sorted);
        $this->assertSame($sorted, $prices);
        $this->assertSame([min($prices), max($prices)], [$all['price']['min'], $all['price']['max']]);
        $names = array_column(Categories::make()->products(self::JACKETS, sort: 'name', perPage: 100)['items'], 'name');
        $sorted = $names;
        usort($sorted, 'strcasecmp');
        $this->assertSame([$sorted[0], end($sorted)], [$names[0], end($names)]);
    }

    public function test_numbers_of_the_filters_are_true(): void
    {
        $filters = fn (array $chosen) => Categories::make()->products(self::JACKETS, $chosen, perPage: 100);
        $count = 0;
        foreach ($filters([])['filters'] as $filter) {
            foreach ($filter['options'] as $option) {
                $this->assertSame($option['count'], $filters([$filter['code'] => $option['id']])['total'], "{$filter['label']}: {$option['label']}");
                $count++;
            }
        }
        $this->assertGreaterThan(20, $count);

        $black = $filters(['color' => self::BLACK, 'price' => [40, 60]]);
        foreach ($black['items'] as $item) {
            $this->assertContains(self::BLACK, array_column(Products::make()->configurations($item['id'])['attributes'][1]['options'], 'id'));
            $this->assertTrue($item['price'] >= 40 && $item['price'] <= 60);
        }
        $colors = collect($black['filters'])->firstWhere('code', 'color')['options'];
        $this->assertGreaterThan(1, count($colors), 'other colors can be added');
        $blue = collect($colors)->firstWhere('label', 'Blue');
        $both = $filters(['color' => [self::BLACK, $blue['id']], 'price' => [40, 60]]);
        $this->assertGreaterThanOrEqual(max($black['total'], $blue['count']), $both['total']);
    }

    public function test_products_from_a_search_engine(): void
    {
        $ids = array_map($this->id(...), ['24-MB04', 'MH01', '24-MB01', 'MH01-M-Black']);
        $this->assertSame(['24-MB04', 'MH01', '24-MB01'], array_column(Categories::make()->list($ids)['items'], 'sku'));
        $this->assertSame(['MH01'], array_column(Categories::make()->list($ids, ['color' => self::BLACK])['items'], 'sku'));
        $this->assertSame(0, Categories::make()->list([])['total']);
    }

    public function test_wrong_filter_and_order(): void
    {
        foreach ([fn () => Categories::make()->products(self::JACKETS, ['nothing' => 1]), fn () => Categories::make()->products(self::JACKETS, sort: 'sku; drop')] as $wrong) {
            try {
                $wrong();
                $this->fail('It was accepted');
            } catch (ModuleException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // the API

    public function test_api_of_the_catalog(): void
    {
        $this->getJson('/api/page/chaz-kangeroo-hoodie.html')->assertOk()->assertJsonPath('type', 'product')->assertJsonPath('content.sku', 'MH01');
        $this->getJson('/api/page/men/tops-men/jackets-men.html')->assertOk()->assertJsonPath('content.name', 'Jackets');
        $this->getJson('/api/page/nothing')->assertNotFound();
        $this->getJson('/api/categories')->assertOk();
        $this->getJson('/api/categories/14/products?color=49&price=40-60&sort=-price&per_page=2')->assertOk()->assertJsonCount(2, 'items');
        $this->getJson('/api/categories/14/products?filter[nothing]=1')->assertStatus(422)->assertJsonPath('message', 'There is no filter "nothing"');
        $this->getJson('/api/categories/14/products?utm_source=mail')->assertOk();
        $this->getJson('/api/categories/999999/products')->assertNotFound();
        $id = $this->id('MH01');
        foreach (['', '/configurations', '/swatches', '/gallery', '/related', '/upsell', '/crosssell', '/attributes'] as $part) {
            $this->getJson("/api/products/{$id}{$part}")->assertOk();
        }
        $this->getJson('/api/products/'.$this->id('MH01-M-Black').'/gallery')->assertNotFound();
    }

    public function test_api_gives_a_whole_page_with_one_request(): void
    {
        $id = $this->id('MH01');
        $whole = $this->getJson("/api/products/{$id}?with=all")->assertOk()->json();
        $this->assertSame(array_keys(Products::make()->full('MH01')), array_keys($whole));
        $this->assertSame($whole, $this->getJson('/api/products/sku/MH01?with=all')->json());
        $this->assertSame($whole, $this->getJson('/api/page/chaz-kangeroo-hoodie.html?with=all')->json('content'));
        $this->getJson('/api/products/sku/nothing')->assertNotFound();
        $this->getJson('/api/products/sku/MH01-M-Black')->assertNotFound();
        $this->getJson('/api/products/sku/MH01?with=nothing')->assertStatus(422);

        $chosen = 'color=49&price=40-60&sort=-price&per_page=2';
        $products = $this->getJson("/api/categories/14/products?{$chosen}")->assertJsonCount(2, 'items')->json();
        $category = $this->getJson('/api/categories/14')->assertJsonMissingPath('products')->json();
        $this->assertSame($category + ['products' => $products], $this->getJson("/api/categories/14?with=products&{$chosen}")->assertOk()->json());
        $this->assertSame($category + ['products' => $products], $this->getJson("/api/page/men/tops-men/jackets-men.html?with=products&{$chosen}")->json('content'));
        $this->getJson('/api/categories/14?with=gallery')->assertStatus(422);
    }

    public function test_api_gives_the_filters_alone(): void
    {
        foreach (['', 'color=49&price=40-60'] as $chosen) {
            $all = $this->getJson("/api/categories/14/products?{$chosen}")->json();
            $this->assertGreaterThan(0, $all['total']);
            $this->assertSame(
                ['total' => $all['total'], 'filters' => $all['filters'], 'price' => $all['price']],
                $this->getJson("/api/categories/14/filters?{$chosen}")->assertOk()->json()
            );
        }
        $this->getJson('/api/categories/14/filters?filter[nothing]=1')->assertStatus(422);
        $this->getJson('/api/categories/999999/filters')->assertNotFound();
        $this->getJson('/api/categories/14/products?per_page=0')->assertStatus(422);
    }

    public function test_api_of_a_cart(): void
    {
        $id = $this->postJson('/api/carts')->assertCreated()->json('id');
        $this->postJson("/api/carts/{$id}/items", ['sku' => 'MH01', 'qty' => 2, 'options' => ['size' => 'M', 'color' => 'Black']])
            ->assertOk()->assertJsonPath('items.0.sku', 'MH01-M-Black')->assertJsonPath('subtotal', 104);
        $this->putJson("/api/carts/{$id}/items/MH01-M-Black", ['qty' => 1])->assertOk()->assertJsonPath('qty', 1);
        $this->postJson("/api/carts/{$id}/items", ['sku' => 'MH01'])->assertStatus(422);
        $this->deleteJson("/api/carts/{$id}/items/MH01-M-Black")->assertOk()->assertJsonPath('items', []);
        $this->getJson('/api/carts/nothing')->assertNotFound();
        $customer = Customers::make()->register('laragento-api@example.com', 'Strong-pass-1', 'Anna', 'Bond');
        $this->getJson('/api/carts/'.Carts::make()->maskedId(Carts::make()->create($customer)))->assertNotFound();
    }

    private function id(string $sku): int
    {
        return (int) DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id');
    }
}
