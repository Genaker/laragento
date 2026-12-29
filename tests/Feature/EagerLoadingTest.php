<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Cache;
use Laragento\Modules\Carts;
use Laragento\Modules\Catalog;
use Laragento\Modules\Categories;
use Laragento\Modules\Prices;
use Laragento\Modules\Products;
use Laragento\Modules\Stock;
use Laragento\Modules\Stores;
use Tests\TestCase;

/** More products must not need more queries. The cache is off here: it would hide them. */
class EagerLoadingTest extends TestCase
{
    use DatabaseTransactions;

    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::make()->using(null);
        DB::listen(function () {
            $this->queries++;
        });
    }

    protected function tearDown(): void
    {
        Cache::make()->using(null);
        parent::tearDown();
    }

    public function test_a_longer_list_needs_no_more_queries(): void
    {
        $ids = $this->ids('configurable', 20);
        foreach ([
            'cards' => fn ($some) => Products::make()->cards($some),
            'prices' => fn ($some) => Prices::make()->many($some),
            'regular prices' => fn ($some) => Prices::make()->regular($some),
            'stock' => fn ($some) => Stock::make()->sellable($some),
            'pictures' => fn ($some) => Products::make()->images($some),
        ] as $name => $read) {
            $few = $this->queriesOf(fn () => $read(array_slice($ids, 0, 2)));
            $this->assertSame($few, $this->queriesOf(fn () => $read($ids)), $name);
            $this->assertLessThan(30, $few, $name);
        }
        $few = $this->queriesOf(fn () => Categories::make()->products(12, perPage: 2));
        $this->assertSame($few, $this->queriesOf(fn () => Categories::make()->products(12, perPage: 30)));
    }

    public function test_a_gallery_and_choices(): void
    {
        $id = $this->ids('configurable', 1)[0];
        $before = $this->queriesOf(fn () => Products::make()->configurations($id));
        $gallery = $this->queriesOf(fn () => Products::make()->gallery($id));
        $this->assertGreaterThan(5, count(Products::make()->configurations($id)['variants']));
        $this->assertLessThan(30, $before);
        $this->assertLessThan(12, $gallery);
    }

    public function test_more_is_loaded_for_all_products_of_a_page(): void
    {
        $parts = Products::PARTS;
        $items = [...Products::make()->cards($this->ids('configurable', 20)), ...Products::make()->cards($this->ids('simple', 3)), ...Products::make()->cards($this->ids('grouped', 3))];
        // one product of each type, and then all
        $few = array_values(array_column($items, null, 'type'));
        $two = $this->queriesOf(fn () => Products::make()->load($few, $parts));
        // a related product of one more type needs one more query, but it never depends on the number of products
        $this->assertGreaterThan(20, count($items));
        $this->assertEqualsWithDelta($two, $this->queriesOf(fn () => Products::make()->load($items, $parts)), 5);
        $this->assertLessThan(45, $two);
        foreach (Products::make()->load($items, $parts) as $place => $item) {
            $this->assertSame($items[$place], array_diff_key($item, array_flip($parts)));
            foreach ($parts as $part) {
                $this->assertSame(Products::make()->$part($item['id']), $item[$part], "{$item['id']} {$part}");
            }
        }
        $this->assertSame([], Products::make()->load([], $parts));
        $this->expectExceptionMessage('A product has no part "galery"');
        Products::make()->load($items, ['galery']);
    }

    public function test_a_product_and_its_related_ones_are_read_together(): void
    {
        $id = $this->ids('configurable', 1)[0];
        $page = fn () => [Products::make()->get($id), Products::make()->gallery($id), Products::make()->related($id), Products::make()->upsell($id), Products::make()->crosssell($id)];
        $prepared = function () use ($id, $page) {
            Products::make()->prepare($id);

            return $page();
        };
        $this->assertNotEmpty($page()[2]);
        $this->assertSame($page(), Cache::make()->batch($prepared));
        $this->assertLessThan($this->queriesOf(fn () => Cache::make()->batch($page)) - 6, $this->queriesOf(fn () => Cache::make()->batch($prepared)));
    }

    public function test_prices_for_quantities(): void
    {
        $id = $this->ids('simple', 1)[0];
        $this->setAttribute('product', $id, 'price', 100);
        $add = fn (int $qty, float $price) => DB::table('catalog_product_entity_tier_price')->insert([
            'entity_id' => $id, 'all_groups' => 1, 'customer_group_id' => 0, 'qty' => $qty, 'value' => $price, 'website_id' => 0,
        ]);
        $add(5, 9);
        $one = $this->queriesOf(fn () => Prices::make()->tiers($id));
        foreach ([10 => 8, 20 => 7, 30 => 6, 40 => 5] as $qty => $price) {
            $add($qty, $price);
        }
        $this->assertSame($one, $this->queriesOf(fn () => Prices::make()->tiers($id)));
        $this->assertSame([5 => 9.0, 10 => 8.0, 20 => 7.0, 30 => 6.0, 40 => 5.0], Prices::make()->tiers($id));
    }

    public function test_store_views(): void
    {
        $group = DB::table('store')->where('store_id', 1)->first();
        $few = $this->queriesOf(fn () => Stores::make()->views());
        foreach (range(1, 4) as $number) {
            DB::table('store')->insert(['code' => "eager{$number}", 'website_id' => $group->website_id, 'group_id' => $group->group_id, 'name' => 'x', 'sort_order' => 9, 'is_active' => 1]);
        }
        $this->assertSame($few, $this->queriesOf(fn () => Stores::make()->views()));
        $this->assertArrayHasKey('eager4', Stores::make()->views());
    }

    public function test_a_cart(): void
    {
        $cart = Carts::make()->create();
        $ids = $this->ids('simple', 6);
        DB::table('cataloginventory_stock_item')->whereIn('product_id', $ids)->update(['qty' => 10, 'is_in_stock' => 1]);
        Carts::make()->add($cart, $ids[0]);
        $one = $this->queriesOf(fn () => Carts::make()->items($cart));
        foreach (array_slice($ids, 1) as $id) {
            Carts::make()->add($cart, $id);
        }
        $this->assertCount(6, Carts::make()->items($cart));
        $this->assertSame($one, $this->queriesOf(fn () => Carts::make()->items($cart)));
    }

    public function test_the_choices_stay_after_a_login(): void
    {
        $variants = array_slice(Catalog::make()->variants('MH01'), 0, 3);
        DB::table('cataloginventory_stock_item')->whereIn('product_id', array_column($variants, 'id'))->update(['qty' => 10, 'is_in_stock' => 1]);
        $cart = Carts::make()->create();
        foreach ($variants as $variant) {
            Carts::make()->add($cart, 'MH01', 1, array_map(fn ($option) => $option['value'], $variant['choice']));
        }
        $attributes = 0;
        DB::listen(function ($query) use (&$attributes) {
            $attributes += (int) preg_match('/^select .attribute_code., .attribute_id. from .eav_attribute./', $query->sql);
        });
        $own = Carts::make()->giveTo($cart, CustomerEntity::firstOrFail());
        $this->assertSame(1, $attributes);
        $skus = array_column(Carts::make()->items($own), 'sku');
        $this->assertEmpty(array_diff(array_column(Carts::make()->items($cart), 'sku'), $skus));
    }

    public function test_a_batch_gives_the_same_answers(): void
    {
        $ids = [...$this->ids('configurable', 10), ...$this->ids('simple', 10), ...$this->ids('grouped', 1), ...$this->ids('bundle', 1), 999999999];
        $read = fn () => [Products::make()->cards($ids), Prices::make()->many($ids), Prices::make()->regular($ids), Stock::make()->sellable($ids), Catalog::make()->children($ids)];
        $alone = $read();
        $this->assertSame($alone, Cache::make()->batch($read));
        // the second time, and in another order, from what is loaded already
        [$again, $reversed] = Cache::make()->batch(fn () => [$read() ? $read() : [], Products::make()->cards(array_reverse($ids))]);
        $this->assertSame($alone, $again);
        $this->assertSame(array_reverse($alone[0]), $reversed);
    }

    public function test_only_what_is_missing_is_loaded_and_the_end_forgets_it(): void
    {
        $asked = [];
        $load = function (array $ids) use (&$asked) {
            $asked[] = $ids;

            return array_diff_key(array_combine($ids, $ids), [3 => 1]);
        };
        Cache::make()->batch(function () use ($load) {
            $this->assertSame([1 => 1, 2 => 2], Cache::make()->each('test', [1, 2, 2, 3], $load));
            // a batch inside a batch is the same one
            $this->assertSame([2 => 2, 4 => 4], Cache::make()->batch(fn () => array_replace([2 => 0, 4 => 0], Cache::make()->each('test', [2, 3, 4], $load))));
            $this->assertSame([], Cache::make()->each('test', [3], $load));
        });
        $this->assertSame([[1, 2, 3], [4]], $asked);
        Cache::make()->each('test', [1], $load);
        Cache::make()->each('test', [1], $load);
        $this->assertCount(4, $asked);
        try {
            Cache::make()->batch(fn () => throw new \LogicException);
        } catch (\LogicException) {
        }
        $this->assertFalse(Cache::make()->inBatch());
    }

    public function test_stock_and_prices_are_never_kept_after_a_batch(): void
    {
        $id = $this->ids('simple', 1)[0];
        foreach ([null, cache()->store('array')] as $store) {
            Cache::make()->using($store);
            foreach ([10.0, 20.0] as $price) {
                $this->setAttribute('product', $id, 'price', $price);
                DB::table('cataloginventory_stock_item')->where('product_id', $id)->update(['qty' => $price, 'is_in_stock' => 1]);
                $this->assertSame($price, Prices::make()->regular([$id])[$id]);
                $this->assertSame($price, Cache::make()->batch(fn () => Stock::make()->available($id)));
                $this->assertSame($price, Stock::make()->available($id));
            }
        }
    }

    private function queriesOf(\Closure $read): int
    {
        // the attributes are remembered by the connection, so the first call is only a warm-up
        $read();
        $this->queries = 0;
        $read();

        return $this->queries;
    }

    /** @return int[] visible products that are in stock */
    private function ids(string $type, int $limit): array
    {
        $ids = DB::table('catalog_product_entity')->where('type_id', $type)->where('required_options', $type === 'simple' ? 0 : 1)->orderBy('entity_id')->pluck('entity_id');
        $ids = $ids->isEmpty() ? DB::table('catalog_product_entity')->where('type_id', $type)->orderBy('entity_id')->pluck('entity_id') : $ids;

        return array_slice(array_column(Products::make()->cards($ids->take(400)->all()), 'id'), 0, $limit);
    }
}
