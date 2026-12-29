<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Collection as Models;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Cart;
use Laragento\Category;
use Laragento\Creditmemo;
use Laragento\Customer;
use Laragento\Invoice;
use Laragento\Media\Gallery;
use Laragento\Modules\Categories;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Products;
use Laragento\Modules\Stock;
use Laragento\Order;
use Laragento\Product;
use Laragento\Relations\Part;
use Laragento\Shipment;
use Tests\SecondStoreView;
use Tests\TestCase;

/** The parts of the models behave as any other collection and relation of Eloquent */
class CollectionsTest extends TestCase
{
    use DatabaseTransactions;
    use SecondStoreView;

    private const PARTS = ['gallery', 'variants', 'configurations', 'prices', 'stock', 'related', 'upsell', 'crosssell'];

    private function id(string $type = 'configurable'): int
    {
        return (int) Product::where('type_id', $type)->orderBy('entity_id')->value('entity_id');
    }

    private function queriesOf(\Closure $do): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $do();

        return count(DB::getQueryLog());
    }

    public function test_a_gallery_is_a_collection(): void
    {
        $picture = fn (string $image, bool $isMain = false, ?string $video = null) => ['image' => $image, 'label' => null, 'is_main' => $isMain, 'video' => $video];
        $gallery = new Gallery([$picture('a'), $picture('b', true), $picture('c', video: 'https://vimeo.com/1')]);
        $this->assertSame('b', $gallery->main()['image']);
        $this->assertSame(['a', 'b'], $gallery->photos()->pluck('image')->all());
        $this->assertSame(['c'], $gallery->videos()->pluck('image')->all());
        $this->assertInstanceOf(Gallery::class, $gallery->photos());
        $this->assertInstanceOf(Gallery::class, $gallery->reverse()->take(2));
        $this->assertSame(0, $gallery->videos()->keys()->first());
        // no photo is chosen as the main one
        $this->assertSame('a', (new Gallery([$picture('a'), $picture('c')]))->main()['image']);
        $this->assertNull((new Gallery())->main());
        $this->assertSame([], Gallery::ofProducts([]));
        $this->assertJsonStringEqualsJsonString(json_encode($gallery->all()), $gallery->toJson());
    }

    public function test_every_part_is_a_collection_also_when_it_is_empty(): void
    {
        foreach ([Product::full()->find($this->id()), Product::full()->find($this->id('simple')), new Product()] as $product) {
            foreach (self::PARTS as $part) {
                $this->assertInstanceOf(Part::class, $product->$part());
                $this->assertInstanceOf(Collection::class, $product->$part, $part);
            }
        }
        $simple = Product::full()->find($this->id('simple'));
        $this->assertCount(0, $simple->variants);
        $this->assertSame(['attributes' => [], 'variants' => []], $simple->configurations->all());
        $this->assertCount(0, (new Category())->parents);
    }

    public function test_a_list_without_products(): void
    {
        $none = Product::full()->whereRaw('1 = 0')->get();
        $this->assertCount(0, $none);
        $this->assertCount(0, (new Models())->load(self::PARTS));
        foreach (Products::make()->parts([], Products::PARTS) as $part => $found) {
            $this->assertSame([], $found, $part);
        }
        $this->assertSame([], Products::make()->prices([]));
        $this->assertSame([], Stock::make()->many([]));
        $this->assertSame([], Categories::make()->parentsOf([]));
        $this->assertSame([], Categories::make()->childrenOf([]));
    }

    public function test_the_same_product_twice_in_a_list(): void
    {
        $id = $this->id();
        $twice = (new Models([Product::find($id), Product::find($id)]))->load('gallery', 'prices');
        $this->assertNotEmpty($twice[0]->gallery);
        $this->assertEquals($twice[0]->gallery, $twice[1]->gallery);
        $this->assertEquals($twice[0]->prices, $twice[1]->prices);
    }

    public function test_what_is_loaded_is_not_read_again(): void
    {
        $products = Product::with(self::PARTS)->where('type_id', 'configurable')->limit(5)->get();
        $this->assertSame(0, $this->queriesOf(fn () => $products->each(fn ($one) => array_map(fn ($part) => $one->$part->count(), self::PARTS))));
        $this->assertSame(0, $this->queriesOf(fn () => $products->loadMissing(self::PARTS)));
        $this->assertTrue($products[0]->relationLoaded('gallery'));
        $this->assertFalse(Product::find($this->id())->relationLoaded('gallery'));
    }

    public function test_parts_through_other_relations(): void
    {
        $link = DB::table('catalog_category_product')->whereIn('product_id', Product::has('gallery')->select('entity_id'))->first();
        $category = Category::with('products.gallery', 'products.prices')->find($link->category_id);
        $product = $category->products->firstWhere('entity_id', $link->product_id);
        $this->assertTrue($product->relationLoaded('gallery'));
        $this->assertSame(Products::make()->gallery((int) $link->product_id), $product->gallery->all());
        $this->assertNotNull($product->prices['price']);
    }

    public function test_together_with_attributes_and_conditions(): void
    {
        $products = Product::selectAttributes(['name'])->whereAttribute('price', '>', 30)->has('gallery')->with('gallery', 'prices')
            ->where('type_id', 'simple')->orderBy('entity_id')->limit(5)->get();
        $this->assertCount(5, $products);
        foreach ($products as $product) {
            $this->assertNotEmpty($product->name);
            $this->assertNotEmpty($product->gallery);
            $json = json_decode($product->toJson(), true);
            $this->assertSame($product->gallery->all(), $json['gallery']);
            $this->assertEquals($product->prices->all(), $json['prices']);
        }
    }

    public function test_how_many_there_are(): void
    {
        $products = Product::withCount('variants', 'gallery')->with('gallery')->whereIn('entity_id', [$this->id(), $this->id('simple')])->get()->keyBy('type_id');
        $this->assertSame(DB::table('catalog_product_super_link')->where('parent_id', $this->id())->count(), $products['configurable']->variants_count);
        $this->assertSame(0, $products['simple']->variants_count);
        $this->assertCount($products['simple']->gallery_count, $products['simple']->gallery);
        $this->assertSame(Product::where('type_id', 'configurable')->count(), Product::has('variants')->where('type_id', 'configurable')->count());
        $this->assertSame(0, Product::doesntHave('variants')->where('type_id', 'configurable')->count());
    }

    public function test_a_change_is_seen_after_a_new_load(): void
    {
        $product = Product::with('stock', 'prices')->find($this->id('simple'));
        $this->assertTrue($product->stock['in_stock']);
        DB::table('cataloginventory_stock_item')->where('product_id', $product->entity_id)->update(['is_in_stock' => 0]);
        $this->assertTrue($product->stock['in_stock'], 'the loaded one stays as it was');
        $this->assertFalse($product->load('stock')->stock['in_stock']);
        $this->assertSame(0.0, $product->stock['qty']);
    }

    public function test_stock_of_all_types(): void
    {
        $ids = array_map(fn ($type) => $this->id($type), ['simple', 'downloadable', 'configurable', 'grouped', 'bundle']);
        $many = Stock::make()->many($ids);
        $sellable = Stock::make()->sellable($ids);
        foreach ($ids as $place => $id) {
            $this->assertSame(in_array($id, $sellable, true), $many[$id]['in_stock']);
            $place < 2 ? $this->assertSame(Stock::make()->available($id), $many[$id]['qty']) : $this->assertNull($many[$id]['qty']);
        }
        $this->assertSame(['in_stock' => false, 'qty' => 0.0], Stock::make()->many([99999999])[99999999]);
    }

    public function test_unknown_parts(): void
    {
        foreach ([fn () => Products::make()->get('MH01', with: ['x']), fn () => Products::make()->parts([1], ['x'])] as $call) {
            try {
                $call();
                $this->fail('There is no part "x"');
            } catch (ModuleException $e) {
                $this->assertStringContainsString('gallery, configurations', $e->getMessage());
            }
        }
    }

    public function test_categories_in_another_store_view(): void
    {
        $store = $this->secondStoreView();
        $category = Category::where('level', 3)->where('children_count', '>', 0)->orderBy('entity_id')->first()
            ?? Category::where('level', 2)->where('children_count', '>', 0)->orderBy('entity_id')->first();
        $child = $category->children->first()['id'];
        $name = \Laragento\Eav\Attribute::find($category, 'name');
        DB::table($name->table)->insert(['attribute_id' => $name->id, 'store_id' => $store, 'entity_id' => $child, 'value' => 'Одяг']);
        $names = fn (?int $of) => ($of === null ? Category::with('children') : Category::with(['children' => fn ($part) => $part->forStore($of)]))
            ->find($category->entity_id)->children->pluck('name', 'id');
        $this->assertSame('Одяг', $names($store)[$child]);
        $this->assertNotSame('Одяг', $names(null)[$child]);
        // the switched off ones are not here
        $active = \Laragento\Eav\Attribute::find($category, 'is_active');
        DB::table($active->table)->where('attribute_id', $active->id)->where('entity_id', $child)->update(['value' => 0]);
        $this->assertArrayNotHasKey($child, $names(null)->all());
    }

    public function test_full_loads_everything_of_every_model(): void
    {
        \Laragento\Modules\Carts::make()->create();
        foreach ([Product::class, Category::class, Customer::class, Order::class, Invoice::class, Shipment::class, Creditmemo::class, Cart::class] as $class) {
            $model = $class::full()->firstOrFail();
            $names = (new \ReflectionProperty($model, 'full'))->getValue($model);
            $this->assertNotEmpty($names);
            foreach ($names as $name) {
                $this->assertTrue($model->relationLoaded(explode('.', $name)[0]), "{$class} {$name}");
            }
        }
    }

    public function test_full_works_with_conditions_and_pages(): void
    {
        $page = Order::full()->where('grand_total', '>', 0)->orderByDesc('entity_id')->paginate(2);
        $this->assertCount(2, $page);
        foreach ($page as $order) {
            $this->assertNotEmpty($order->items);
            $this->assertSame($order->entity_id, $order->items[0]->order_id);
        }
    }

    public function test_parts_of_a_customer(): void
    {
        $customer = Customer::orderBy('entity_id')->first();
        $this->assertSame(['is_subscribed'], array_keys(array_diff_key(Customers::make()->get($customer, ['is_subscribed']), Customers::make()->get($customer))));
        \Laragento\Modules\Newsletter::make()->subscribe($customer);
        $this->assertTrue(Customers::make()->get($customer, ['is_subscribed'])['is_subscribed']);
        \Laragento\Modules\Wishlists::make()->add($customer, '24-MB01');
        $this->assertContains('24-MB01', array_column(Customers::make()->get($customer, ['wishlist'])['wishlist'], 'sku'));
    }
}
