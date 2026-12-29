<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laragento\Fields;
use Laragento\Modules\Categories;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Products;
use Laragento\Modules\Search;
use Tests\TestCase;

/** Only the fields that were asked for, and only the queries that they need */
class FieldsTest extends TestCase
{
    use DatabaseTransactions;

    private const JACKETS = 14;

    public function test_choice(): void
    {
        $data = ['name' => 'a', 'price' => 5, 'photos' => [['file' => 'x', 'label' => null], ['file' => 'y', 'label' => 'z']], 'byId' => [7 => ['a' => 1, 'b' => 2]], 'none' => []];
        $this->assertSame($data, Fields::of(null)->pick($data));
        $this->assertSame($data, Fields::of(' , ')->pick($data));
        $this->assertSame(['price' => 5], Fields::of('price')->pick($data));
        $this->assertSame(['name' => 'a', 'photos' => [['file' => 'x'], ['file' => 'y']]], Fields::of('photos.file, name')->pick($data));
        $this->assertSame(['photos' => $data['photos']], Fields::of('photos.file,photos')->pick($data));
        $this->assertSame(['byId' => [7 => ['b' => 2]], 'none' => []], Fields::of(['byId.b', 'none.any'])->pick($data));
        foreach (['nothing', 'photos.nothing', 'name.first'] as $wrong) {
            $this->assertRefused(fn () => Fields::of($wrong)->pick($data));
        }
    }

    /** Every field alone is the same as in the whole answer: no field needs data that was not read */
    public function test_every_field_of_a_product_alone(): void
    {
        foreach (['MH01', '24-MB01', '24-WG085_Group'] as $sku) {
            $whole = Products::make()->full($sku);
            $this->assertNotNull($whole, $sku);
            foreach ($whole as $field => $value) {
                $this->assertSame([$field => $value], Products::make()->get($sku, fields: [$field]), "{$sku} {$field}");
            }
        }
        $this->assertSame(Arr::only($whole, ['name', 'gallery']), Products::make()->get($sku, with: ['gallery'], fields: 'name'));
        $this->assertRefused(fn () => Products::make()->get('MH01', fields: ['nothing']));
        $this->assertNull(Products::make()->get('nothing', fields: ['price']));
    }

    public function test_every_field_of_a_list_alone(): void
    {
        $whole = Categories::make()->products(self::JACKETS, ['color' => [49]], '-price', 1, 5);
        foreach ($whole as $field => $value) {
            $this->assertSame([$field => $value], Categories::make()->products(self::JACKETS, ['color' => [49]], '-price', 1, 5, fields: [$field]), $field);
        }
        foreach (Products::CARD as $field) {
            $this->assertSame(['items' => array_map(fn ($card) => [$field => $card[$field]], $whole['items'])],
                Categories::make()->products(self::JACKETS, ['color' => [49]], '-price', 1, 5, fields: ["items.{$field}"]), $field);
        }
        $found = Search::make()->products('hoodie', perPage: 3);
        $this->assertSame(['items' => array_map(fn ($card) => ['sku' => $card['sku']], $found['items']), 'total' => $found['total']],
            Search::make()->products('hoodie', perPage: 3, fields: 'total,items.sku'));
    }

    public function test_less_is_read_from_the_database(): void
    {
        $product = $this->queries(fn () => Products::make()->full('MH01'));
        $this->assertLessThan($product / 2, $this->queries(fn () => Products::make()->get('MH01', fields: ['price'])));
        $this->assertLessThanOrEqual(5, $this->queries(fn () => Products::make()->get('MH01', fields: ['name', 'sku'])));
        $list = $this->queries(fn () => Categories::make()->products(self::JACKETS));
        $this->assertLessThan($list, $this->queries(fn () => Categories::make()->products(self::JACKETS, fields: ['items.name', 'items.price'])));
    }

    public function test_api(): void
    {
        $this->getJson('/api/products/sku/MH01?fields=price')->assertOk()->assertExactJson(['price' => Products::make()->get('MH01')['price']]);
        $this->getJson('/api/products/sku/MH01?fields=nothing')->assertStatus(422);
        $this->assertSame(['name', 'gallery'], array_keys($this->getJson('/api/products/sku/MH01?include=gallery&fields=name')->json()));
        $this->assertSame(['name', 'products'], array_keys($this->getJson('/api/categories/14?include=products&fields=name')->json()));
        $this->assertSame(['name', 'related'], array_keys($this->getJson('/api/page/chaz-kangeroo-hoodie.html?include=related&fields=content.name')->json('content')));
        $this->getJson('/api/page/chaz-kangeroo-hoodie.html?fields=type,content.sku')->assertExactJson(['type' => 'product', 'content' => ['sku' => 'MH01']]);
        $this->getJson('/api/stores?fields=code,locale')->assertJsonPath('0', ['code' => 'default', 'locale' => 'en_US']);
        // something was changed, the whole answer comes back
        $this->postJson('/api/carts?fields=nothing')->assertCreated()->assertJsonStructure(['id', 'items']);
    }

    /** The names that Laravel projects use, and the older ones */
    public function test_words_of_the_address(): void
    {
        $new = $this->getJson('/api/categories/14/products?filter[color]=49&filter[price]=40-60&sort=-price')->assertOk()->json();
        $this->assertGreaterThan(0, $new['total']);
        $this->assertSame($new, $this->getJson('/api/categories/14/products?color=49&price=40-60&sort=-price')->json());
        $this->assertSame($new, $this->getJson('/api/categories/14/products?filter[color][]=49&filter[price]=40-60&sort=-price')->json());
        $this->assertSame($this->getJson('/api/products/sku/MH01?with=gallery')->json(), $this->getJson('/api/products/sku/MH01?include=gallery')->json());
        $this->getJson('/api/categories/14/products?filter=49')->assertStatus(422);
        $this->getJson('/api/categories/14/filters?filter=49')->assertStatus(422);
        $this->getJson('/api/categories/14/products?filter[nothing]=49')->assertStatus(422);
    }

    private function queries(\Closure $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function assertRefused(\Closure $callback): void
    {
        try {
            $callback();
        } catch (ModuleException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('It was accepted');
    }
}
