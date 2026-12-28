<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Media\Gallery;
use Laragento\Models\CatalogProductEntity;
use Laragento\Modules\Products;
use Tests\TestCase;

/** The gallery of a product as a collection: Laragento\Media\Gallery */
class GalleryTest extends TestCase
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
            $this->assertSame(Products::gallery($product->entity_id), $product->gallery->toArray());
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
        $all = $product->gallery;
        $this->assertGreaterThan(2, count($all));
        $rows = DB::table('catalog_product_entity_media_gallery_value')->where('entity_id', $product->entity_id)->where('store_id', 0)->orderBy('position')->pluck('value_id');
        $add = fn (int $value, array $row) => DB::table('catalog_product_entity_media_gallery_value')
            ->insert($row + ['value_id' => $value, 'store_id' => 1, 'entity_id' => $product->entity_id, 'disabled' => 0]);
        $add($rows[0], ['label' => 'Last', 'position' => 99]);
        $add($rows[1], ['label' => null, 'position' => 1, 'disabled' => 1]);
        $ofStore = CatalogProductEntity::with(['gallery' => fn ($gallery) => $gallery->forStore(1)])->find($product->entity_id)->gallery;
        $this->assertSame('Last', $ofStore->last()['label']);
        $this->assertSame($all[0]['image'], $ofStore->last()['image']);
        $this->assertNotContains($all[1]['image'], $ofStore->pluck('image'));
        $this->assertEquals($all, $product->fresh()->gallery);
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
}
