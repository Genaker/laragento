<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Media\Gallery;
use Laragento\Models\CatalogProductEntity;
use Laragento\Modules\Products;
use Laragento\Modules\Stock;
use Tests\TestCase;

/** A product with its gallery, variants, prices and stock: as a model with relations and as an array */
class ProductPartsTest extends TestCase
{
    use DatabaseTransactions;

    private function products(int $limit): Collection
    {
        return CatalogProductEntity::where('type_id', 'configurable')->orderBy('entity_id')->limit($limit)->get();
    }

    private function queriesOf(\Closure $do): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $do();

        return count(DB::getQueryLog());
    }

    public function test_the_same_as_the_module_gives(): void
    {
        $products = $this->products(20)->load('gallery');
        foreach ($products as $product) {
            $this->assertInstanceOf(Gallery::class, $product->gallery);
            $this->assertNotEmpty($product->gallery);
            $this->assertSame(Products::make()->gallery($product->entity_id), $product->gallery->toArray());
            $this->assertTrue($product->gallery->main()['is_main']);
            $this->assertSame($product->gallery->toArray(), $product->toArray()['gallery']);
        }
        $this->assertEquals($products[0]->gallery, $products[0]->fresh()->gallery);
    }

    public function test_as_many_queries_for_two_products_as_for_twenty(): void
    {
        [$two, $twenty] = [$this->products(2), $this->products(20)];
        $this->queriesOf(fn () => $two->load('gallery'));
        $this->assertSame($this->queriesOf(fn () => $two->load('gallery')), $count = $this->queriesOf(fn () => $twenty->load('gallery')));
        // the pictures, the main ones, and the store and its settings for the addresses
        $this->assertSame(4, $count);
        $this->assertSame(0, $this->queriesOf(fn () => $twenty->each(fn ($one) => $one->gallery->main()['image'])));
    }

    public function test_a_store_has_its_own_labels_order_and_hidden_pictures(): void
    {
        $product = $this->products(1)[0];
        $of = fn (int $store) => CatalogProductEntity::with(['gallery' => fn ($gallery) => $gallery->forStore($store)])->find($product->entity_id)->gallery;
        $all = $of(0);
        $this->assertGreaterThan(2, count($all));
        $rows = DB::table('catalog_product_entity_media_gallery_value')->where('entity_id', $product->entity_id)->where('store_id', 0)->orderBy('position')->pluck('value_id');
        $add = fn (int $value, array $row) => DB::table('catalog_product_entity_media_gallery_value')
            ->insert($row + ['value_id' => $value, 'store_id' => 1, 'entity_id' => $product->entity_id, 'disabled' => 0]);
        $add($rows[0], ['label' => 'Last', 'position' => 99]);
        $add($rows[1], ['label' => null, 'position' => 1, 'disabled' => 1]);
        $ofStore = $of(1);
        $this->assertSame('Last', $ofStore->last()['label']);
        $this->assertSame($all[0]['image'], $ofStore->last()['image']);
        $this->assertNotContains($all[1]['image'], $ofStore->pluck('image'));
        $this->assertEquals($all, $of(0));
        $this->assertEquals($ofStore, $product->fresh()->gallery, 'the main store view');
    }

    public function test_a_video(): void
    {
        $product = $this->products(1)[0];
        $value = DB::table('catalog_product_entity_media_gallery_value_to_entity')->where('entity_id', $product->entity_id)->max('value_id');
        DB::table('catalog_product_entity_media_gallery')->where('value_id', $value)->update(['media_type' => 'external-video']);
        DB::table('catalog_product_entity_media_gallery_value_video')->insert(['value_id' => $value, 'store_id' => 0, 'url' => 'https://vimeo.com/1']);
        $this->assertSame(['https://vimeo.com/1'], $product->gallery->videos()->pluck('video')->all());
        $this->assertCount(count($product->gallery) - 1, $product->gallery->photos());
    }

    public function test_a_product_without_pictures(): void
    {
        $id = $this->products(1)[0]->entity_id;
        DB::table('catalog_product_entity_media_gallery_value_to_entity')->where('entity_id', $id)->delete();
        $gallery = CatalogProductEntity::with('gallery')->find($id)->gallery;
        $this->assertCount(0, $gallery);
        $this->assertNull($gallery->main());
        $this->assertCount(0, (new CatalogProductEntity())->gallery);
        $this->assertFalse(CatalogProductEntity::whereKey($id)->has('gallery')->exists());
        $other = $this->products(2)[1];
        $this->assertTrue(CatalogProductEntity::whereKey($other->entity_id)->has('gallery')->exists());
        $this->assertCount(CatalogProductEntity::withCount('gallery')->find($other->entity_id)->gallery_count, $other->gallery);
    }

    public function test_models_and_arrays_give_the_same(): void
    {
        $names = ['gallery', 'configurations', 'variants', 'prices', 'stock', 'related', 'upsell', 'crosssell'];
        $ids = [];
        foreach (['simple', 'configurable', 'grouped', 'bundle', 'virtual', 'downloadable'] as $type) {
            array_push($ids, ...CatalogProductEntity::where('type_id', $type)->orderBy('entity_id')->limit(4)->pluck('entity_id'));
        }
        $products = CatalogProductEntity::whereIn('entity_id', $ids)->with($names)->get();
        foreach ($products as $product) {
            $full = Products::make()->full($product->entity_id);
            $card = Products::make()->cards([$product->entity_id])[0] ?? null;
            foreach (['gallery', 'configurations', 'related', 'upsell', 'crosssell'] as $name) {
                $this->assertSame(Products::make()->$name($product->entity_id), $product->$name->toArray(), $name);
                $full && $this->assertSame($full[$name], $product->$name->toArray(), $name);
            }
            $this->assertSame($product->configurations['variants'], $product->variants->all());
            if ($card) {
                $this->assertSame(array_intersect_key($card, $product->prices->all()), array_replace(array_intersect_key($card, $product->prices->all()), $product->prices->all()));
                $this->assertSame($card['in_stock'], $product->stock['in_stock']);
            }
            // without with() it is read when it is asked for
            $alone = CatalogProductEntity::find($product->entity_id);
            foreach ($names as $name) {
                $this->assertEquals($product->$name, $alone->$name, $name);
                $this->assertSame($product->$name->toArray(), $product->toArray()[$name]);
            }
        }
        $simple = $products->firstWhere('type_id', 'simple');
        $this->assertSame(Stock::make()->available($simple->entity_id), $simple->stock['qty']);
        $this->assertNull($products->firstWhere('type_id', 'configurable')->stock['qty']);
    }

    public function test_prices_of_a_group(): void
    {
        $id = CatalogProductEntity::where('type_id', 'simple')->orderBy('entity_id')->value('entity_id');
        DB::table('catalog_product_entity_tier_price')->insert([
            'entity_id' => $id, 'all_groups' => 0, 'customer_group_id' => 2, 'qty' => 1, 'value' => 1.5, 'website_id' => 0,
        ]);
        $of = fn (int $group) => CatalogProductEntity::with(['prices' => fn ($prices) => $prices->forStore(1)->forGroup($group)])->find($id)->prices;
        $this->assertSame(1.5, $of(2)['price']);
        $this->assertGreaterThan(1.5, $of(0)['price']);
        $this->assertSame($of(0)['price'], $of(2)['old_price']);
    }

    public function test_a_list_of_models_needs_no_more_queries(): void
    {
        $with = ['gallery', 'variants', 'prices', 'stock', 'related'];
        $this->queriesOf(fn () => $this->products(2)->load($with));
        $this->assertSame($this->queriesOf(fn () => $this->products(2)->load($with)), $this->queriesOf(fn () => $this->products(20)->load($with)));
    }

    public function test_get_with_parts(): void
    {
        $id = $this->products(1)[0]->entity_id;
        $main = Products::make()->get($id);
        $this->assertSame($main + ['gallery' => Products::make()->gallery($id), 'related' => Products::make()->related($id)], Products::make()->get($id, with: ['gallery', 'related']));
        $this->assertSame([...array_keys($main), ...Products::PARTS], array_keys(Products::make()->full($id)));
        $this->assertNull(Products::make()->full('no such product'));
        $this->assertLessThan(
            $this->queriesOf(fn () => array_map(fn ($part) => Products::make()->$part($id), Products::PARTS)) / 2, $this->queriesOf(fn () => Products::make()->full($id))
        );
        $this->assertTrue(CatalogProductEntity::whereKey($id)->has('variants')->exists());
        $this->expectException(\LogicException::class);
        CatalogProductEntity::has('prices')->first();
    }

    public function test_the_ids_of_what_is_linked_for_many_products_at_once(): void
    {
        $id = fn (string $sku) => (int) \Illuminate\Support\Facades\DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id');
        $ids = [$id('24-MB01'), $id('24-UG06')];
        foreach (['related', 'upsell', 'crosssell'] as $type) {
            $linked = Products::make()->linkedTo($ids, $type, null);
            foreach ($ids as $one) {
                $this->assertEqualsCanonicalizing(array_column(Products::make()->$type($one), 'id'), $linked[$one] ?? []);
            }
        }
    }

    public function test_the_reviews_of_many_products_are_the_same_as_of_each(): void
    {
        $reviews = \Laragento\Modules\Reviews::make();
        $ids = \Illuminate\Support\Facades\DB::table('review_entity_summary')->where('store_id', 1)->orderByDesc('reviews_count')->orderBy('entity_pk_value')->limit(5)
            ->pluck('entity_pk_value')->map(fn ($id) => (int) $id)->all();
        // and one without reviews
        $ids[] = (int) \Illuminate\Support\Facades\DB::table('catalog_product_entity')->where('sku', '24-UG06')->value('entity_id');
        foreach ([1, 2, 99] as $page) {
            $all = $reviews->lists($ids, $page, 2, 1);
            foreach ($ids as $id) {
                $this->assertSame($reviews->list($id, $page, 2, 1), $all[$id]);
            }
        }
        $this->assertNotEmpty($reviews->lists($ids, store: 1)[$ids[0]]['items']);
    }
}
