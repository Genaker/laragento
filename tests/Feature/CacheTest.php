<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\Content;
use Laragento\Modules\Products;
use Laragento\Modules\Reviews;
use Laragento\Modules\Settings;
use Laragento\Modules\Stores;
use Tests\TestCase;

class CacheTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('core_config_data')->update(['updated_at' => '2020-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        Cache::make()->using(null);
        parent::tearDown();
    }

    public function test_nothing_is_kept_until_it_is_switched_on(): void
    {
        $calls = 0;
        $make = function () use (&$calls) {
            return ++$calls;
        };
        $this->assertSame([1, 2, 3], [Cache::make()->remember(Cache::DATA, 'a', $make), Cache::make()->remember(Cache::DATA, 'a', $make), Cache::make()->once('a', $make)]);
        Cache::make()->clear();
        $this->assertNull(Cache::make()->get(Cache::FPC, 'a'));
    }

    public function test_it_is_kept_until_its_tag_is_cleared(): void
    {
        $this->on();
        $calls = 0;
        $read = function (bool $isNew = true) use (&$calls) {
            $isNew && Cache::make()->newRequest();

            return Cache::make()->remember(Cache::DATA, 'outside', function () use (&$calls) {
                return Cache::make()->remember(Cache::DATA, 'inside', function () use (&$calls) {
                    return ++$calls;
                }, ['cat_p_1']);
            }, ['cat_c_2']);
        };
        $this->assertSame([1, 1, 1], [$read(), $read(), $read(false)]);
        $this->assertEqualsCanonicalizing(['cat_p_1', 'cat_p', 'cat_c_2', 'cat_c'], Cache::make()->tags());
        Cache::make()->clearTags(['cat_p_11', 'cat_c_1']);
        $this->assertSame(1, $read());
        // a tag of the part inside, all of one kind, and everything
        foreach ([['cat_p_1'], ['cat_p'], null] as $i => $tags) {
            $tags ? Cache::make()->clearTags($tags) : Cache::make()->clear();
            $this->assertSame($i + 2, $read());
        }
        Cache::make()->clearTags([]);
        $this->assertSame(4, $read());
    }

    public function test_a_change_while_it_is_being_made(): void
    {
        $this->on();
        $started = microtime(true);
        Cache::make()->clearTags(['cat_p_1']);
        Cache::make()->put(Cache::FPC, 'page', 'old', ['cat_p_1'], $started);
        $this->assertNull(Cache::make()->get(Cache::FPC, 'page'));
        Cache::make()->put(Cache::FPC, 'page', 'new', ['cat_p_1'], microtime(true));
        $this->assertSame('new', Cache::make()->get(Cache::FPC, 'page')['value']);
    }

    public function test_a_rating_or_a_store_saved_in_magento_clears_what_depends_on_it(): void
    {
        $this->on();
        $ratings = fn () => [Cache::make()->newRequest(), array_column(Reviews::make()->ratings(1), 'code')][1];
        $before = $ratings();
        DB::table('rating')->where('rating_code', $before[0])->update(['rating_code' => 'Renamed']);
        $this->assertSame($before, $ratings());
        Cache::make()->clearTags(['cat_p_1']);
        $this->assertSame($before, $ratings());
        Cache::make()->clearTags(['review_block']);
        $this->assertContains('Renamed', $ratings());

        // the root category of a store: Magento says "store_group" when a store is saved
        $menu = fn () => [Cache::make()->newRequest(), array_column(Categories::make()->tree(1), 'id')][1];
        $before = $menu();
        $this->assertNotEmpty($before);
        DB::table('store_group')->update(['root_category_id' => $before[0]]);
        $this->assertSame($before, $menu());
        Cache::make()->clearTags(['store_group']);
        $this->assertNotSame($before, $menu());
        $this->assertNotContains($before[0], $menu());
    }

    public function test_the_list_of_cleared_tags_is_lost_or_too_long(): void
    {
        $this->on();
        Cache::make()->put(Cache::FPC, 'page', 'text', ['cat_p_1'], microtime(true));
        $this->assertNotNull(Cache::make()->get(Cache::FPC, 'page'));
        Cache::make()->clearTags(array_map(fn ($id) => "cat_p_{$id}", range(10, 4000)));
        $this->assertNull(Cache::make()->get(Cache::FPC, 'page'));

        Cache::make()->put(Cache::FPC, 'page', 'text', [], microtime(true));
        cache()->store('array')->forget('laragento.cleared');
        Cache::make()->newRequest();
        $this->assertNull(Cache::make()->get(Cache::FPC, 'page'));
    }

    public function test_types_are_cleared_and_switched_off_alone(): void
    {
        $this->on();
        $put = function () {
            foreach (Cache::TYPES as $type) {
                Cache::make()->put($type, 'a', $type, ['cat_p_1'], microtime(true));
            }
        };
        $kept = fn () => array_values(array_filter(Cache::TYPES, fn ($type) => Cache::make()->get($type, 'a') !== null));
        $put();
        $this->assertSame(['config', 'data', 'FPC'], $kept());
        Cache::make()->clearType('fpc');
        $this->assertSame(['config', 'data'], $kept());
        $put();
        Cache::make()->clearType('config');
        Cache::make()->clearType('data');
        Cache::make()->newRequest();
        $this->assertSame(['FPC'], $kept());
        // only one type with this tag
        $put();
        Cache::make()->clearType('FPC', ['cat_p_2']);
        Cache::make()->clearType('FPC', []);
        $this->assertSame(['config', 'data', 'FPC'], $kept());
        Cache::make()->clearType('FPC', ['cat_p_1']);
        $this->assertSame(['config', 'data'], $kept());
        $put();
        Cache::make()->clearTags(['cat_p_1']);
        $this->assertSame([], $kept());

        Cache::make()->using(cache()->store('array'), 60, ['config', 'data']);
        $put();
        $this->assertSame(['config', 'data'], $kept());
        $this->assertFalse(Cache::make()->isOn('FPC'));
        $this->assertTrue(Cache::make()->isOn('Config'));
        $this->expectExceptionMessage('There is no cache type "pages", only config, data, FPC');
        Cache::make()->clearType('pages');
    }

    public function test_the_answers_are_the_same_with_it(): void
    {
        $read = fn () => [
            Products::make()->get('MH01'), Products::make()->configurations('MH01'), Products::make()->related('24-MB01'), Categories::make()->tree(), Categories::make()->get(14),
            Categories::make()->products(14, ['color' => 49]), Stores::make()->views(), Stores::make()->first(), Settings::make()->many(['currency/options/allow', 'general/locale/code'], 1),
        ];
        $without = $read();
        $this->on();
        foreach (['first', 'kept'] as $time) {
            Cache::make()->newRequest();
            $this->assertEquals($without, $read(), $time);
        }
    }

    public function test_a_page_asks_much_less(): void
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $read = function () use (&$count) {
            Cache::make()->newRequest();
            $count = 0;
            Products::make()->get('MH01');
            Products::make()->configurations('MH01');
            Categories::make()->tree();
            Stores::make()->views();

            return $count;
        };
        $without = $read();
        $this->on();
        $read();
        $this->assertLessThan($without * 0.6, $read());
    }

    public function test_texts_of_the_admin_panel_are_remembered_and_their_products_are_not(): void
    {
        $asked = [];
        DB::listen(function ($query) use (&$asked) {
            $asked[] = $query->sql;
        });
        $read = function () use (&$asked) {
            Cache::make()->newRequest();
            $asked = [];

            return Content::make()->home();
        };
        $about = function (string $table) use (&$asked) {
            return count(array_filter($asked, fn ($sql) => str_contains($sql, $table)));
        };
        $without = $read();
        $this->assertContains('products', array_column($without['parts'], 'type'));
        $this->assertGreaterThan(0, $about('cms_page') + $about('layout_update'));

        $this->on();
        $this->assertEquals($without, $read());
        $this->assertEquals($without, $read());
        // the text, its blocks and widgets are not read again; the prices and the stock of the products are
        $this->assertSame([0, 0, 0, 0], [$about('cms_page_store'), $about('cms_block_store'), $about('layout_link as'), $about('catalog_category_product')]);
        $this->assertGreaterThan(0, $about('catalog_product_index_price'));

        // the products of the widgets are kept too when the application says so, until their tag is cleared; not for a visitor with own prices
        Content::make()->keepProducts(fn () => true);
        $this->assertEquals($without, $read());
        $this->assertEquals($without, $read());
        $this->assertSame(0, $about('catalog_product_index_price') + $about('cataloginventory_stock'));
        $product = array_values(array_filter($without['parts'], fn ($part) => $part['type'] === 'products'))[0]['items'][0]['id'];
        Cache::make()->clearTags(["cat_p_{$product}"]);
        $read();
        $this->assertGreaterThan(0, $about('catalog_product_index_price'));
        // a visitor with own prices takes what is kept and puts nothing there
        Content::make()->keepProducts(fn () => false);
        $this->assertEquals($without, $read());
        $this->assertSame(0, $about('catalog_product_index_price'));
        Cache::make()->clearTags(["cat_p_{$product}"]);
        $read();
        $read();
        $this->assertGreaterThan(0, $about('catalog_product_index_price'));
        Content::make()->keepProducts(null);

        // saved in the admin panel of Magento: the new text is there at once
        DB::table('cms_page')->where('page_id', $without['id'])->update(['title' => 'Another title', 'update_time' => '2031-01-01 00:00:00']);
        $this->assertSame('Another title', $read()['title']);
        $this->assertGreaterThan(0, $about('cms_page_store'));
        $read();
        $this->assertSame(0, $about('cms_page_store'));
    }

    public function test_an_admin_panel_reads_nothing_from_it_and_still_clears_it(): void
    {
        $this->on();
        $calls = 0;
        $read = function (bool $isNew = true) use (&$calls) {
            $isNew && Cache::make()->newRequest();

            return Cache::make()->remember(Cache::DATA, 'for-admins', function () use (&$calls) {
                return ++$calls;
            }, ['cat_p_1']);
        };
        $this->assertSame([1, 1], [$read(), $read()]);
        Cache::make()->live();
        $this->assertSame([true, false, false], array_map(Cache::make()->isOn(...), [Cache::CONFIG, Cache::DATA, Cache::FPC]));
        $this->assertSame([2, 3], [$read(false), $read(false)]);
        // the next request, of a visitor: what was kept is still there, until the admin clears it
        $this->assertSame(1, $read());
        Cache::make()->live();
        Cache::make()->clearTags(['cat_p_1']);
        $this->assertSame([4, 4], [$read(), $read()]);
    }

    public function test_the_lines_of_a_cart_are_kept_until_the_cart_changes(): void
    {
        $asked = [];
        DB::listen(function ($query) use (&$asked) {
            $asked[] = $query->sql;
        });
        $read = function ($cart) use (&$asked) {
            Cache::make()->newRequest();
            $asked = [];

            return Carts::make()->items($cart);
        };
        $this->on();
        $cart = Carts::make()->add(Carts::make()->create(), '24-MB01', 2);
        $lines = $read($cart);
        $this->assertSame([['24-MB01', 2.0]], array_map(fn ($line) => [$line['sku'], $line['qty']], $lines));
        $this->assertNotEmpty($asked);
        $this->assertSame($lines, $read($cart));
        $this->assertSame([], $asked);

        // one more product, another quantity, a removed line: each is seen at once
        $cart = Carts::make()->add($cart, '24-MB04');
        $this->assertSame(['24-MB01', '24-MB04'], array_column($read($cart), 'sku'));
        $cart = Carts::make()->update($cart, $lines[0]['id'], 5);
        $this->assertSame(5.0, $read($cart)[0]['qty']);
        $cart = Carts::make()->remove($cart, $lines[0]['id']);
        $this->assertSame(['24-MB04'], array_column($read($cart), 'sku'));
        // and a change that Magento makes
        DB::table('quote_item')->where('quote_id', $cart->entity_id)->update(['qty' => 3]);
        DB::table('quote')->where('entity_id', $cart->entity_id)->update(['items_qty' => 3, 'updated_at' => '2031-01-01 00:00:00']);
        $this->assertSame(3.0, $read(Carts::make()->restore((int) $cart->entity_id) ?? $cart->fresh())[0]['qty']);
    }

    public function test_a_product_is_kept_while_nothing_of_it_has_changed(): void
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $read = function (string $sku = 'MH01') use (&$count) {
            Cache::make()->newRequest();
            $count = 0;

            return Products::make()->get($sku, with: Products::PARTS);
        };
        $this->on();
        $without = $read();
        $all = $count;
        $bag = $read('24-MB01');
        Products::make()->keep(fn () => true);
        try {
            $this->assertEquals($without, $read());
            $this->assertEquals($without, $read());
            // the question "has something changed?", and the prices and the stock
            $few = $count;
            $this->assertLessThan($all / 2, $few);
            $child = (int) DB::table('catalog_product_super_link')->where('parent_id', $without['id'])->value('product_id');

            // prices and stock are never kept
            $this->assertEquals($bag, $read('24-MB01'));
            DB::table('catalog_product_entity_tier_price')->insert(['entity_id' => $bag['id'], 'all_groups' => 1, 'customer_group_id' => 0, 'qty' => 1,
                'value' => 9, 'website_id' => 0]);
            $cheap = $read('24-MB01');
            $this->assertEquals([9, 34], [$cheap['price'], $cheap['old_price']]);
            $this->assertLessThan($all / 2, $count);
            DB::table('cataloginventory_stock_item')->where('product_id', $child)->update(['is_in_stock' => 0, 'qty' => 0]);
            DB::table('cataloginventory_stock_status')->where('product_id', $child)->update(['stock_status' => 0, 'qty' => 0]);
            $sold = array_column($read()['configurations']['variants'], 'in_stock', 'id');
            $this->assertFalse($sold[$child]);
            $this->assertLessThanOrEqual($few + 2, $count);

            $changes = [
                'a product inside is saved' => fn () => DB::table('catalog_product_entity')->where('entity_id', $child)->update(['updated_at' => '2031-01-01 00:00:00']),
                'the product is saved' => fn () => DB::table('catalog_product_entity')->where('entity_id', $without['id'])->update(['updated_at' => '2031-01-02 00:00:00']),
                'a review is approved' => fn () => DB::table('review_entity_summary')->updateOrInsert(['entity_pk_value' => $without['id'], 'store_id' => 1,
                    'entity_type' => DB::table('review_entity')->where('entity_code', 'product')->value('entity_id')], ['reviews_count' => 41, 'rating_summary' => 77]),
            ];
            foreach ($changes as $what => $change) {
                $change();
                $read();
                $this->assertGreaterThan($few + 5, $count, $what);
                $read();
                $this->assertLessThanOrEqual($few + 2, $count, $what);
            }
            // a visitor who sees other products
            Products::make()->keep(fn () => false);
            $read();
            $this->assertGreaterThan($few + 5, $count);
        } finally {
            Products::make()->keep(null);
        }
    }

    public function test_cards_are_kept_one_by_one(): void
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $ids = DB::table('catalog_product_entity')->whereIn('sku', ['24-MB01', '24-MB04', 'MH01', 'MH02', '24-WG080'])->orderBy('entity_id')->pluck('entity_id')->all();
        $read = function (array $ids) use (&$count) {
            Cache::make()->newRequest();
            $count = 0;

            return Products::make()->cards($ids);
        };
        $this->on();
        $without = $read($ids);
        $all = $count;
        Products::make()->keep(fn () => true);
        try {
            $this->assertEquals($without, $read($ids));
            $first = $count;
            $this->assertEquals($without, $read($ids));
            $kept = $count;
            $this->assertLessThan($first, $kept);
            // another page with some of the same products, in another order: nothing of the products is read
            $this->assertEquals([$without[2], $without[0]], $read([$ids[2], $ids[0]]));
            $this->assertLessThanOrEqual($kept, $count);
            // a price of now
            DB::table('catalog_product_entity_tier_price')->insert(['entity_id' => $ids[0], 'all_groups' => 1, 'customer_group_id' => 0, 'qty' => 1,
                'value' => 9, 'website_id' => 0]);
            $this->assertEquals(9, $read($ids)[0]['price']);
            $this->assertLessThanOrEqual($kept, $count);
            // one product is saved: only it is read again
            $name = DB::table('eav_attribute')->where(['attribute_code' => 'name', 'entity_type_id' => 4])->value('attribute_id');
            DB::table('catalog_product_entity_varchar')->where(['entity_id' => $ids[1], 'attribute_id' => $name])->update(['value' => 'Another name']);
            $this->assertSame($without[1]['name'], $read($ids)[1]['name']);
            DB::table('catalog_product_entity')->where('entity_id', $ids[1])->update(['updated_at' => '2031-01-01 00:00:00']);
            $this->assertSame('Another name', $read($ids)[1]['name']);
            $this->assertGreaterThan($kept, $count);
            $read($ids);
            $this->assertLessThanOrEqual($kept, $count);
            // the rating is kept, and a new one is there at once
            $summary = ['entity_pk_value' => $ids[2], 'entity_type' => DB::table('review_entity')->where('entity_code', 'product')->value('entity_id'), 'store_id' => 1];
            DB::table('review_entity_summary')->updateOrInsert($summary, ['reviews_count' => 41, 'rating_summary' => 77]);
            $this->assertSame([41, 77], [$read($ids)[2]['reviews'], $read($ids)[2]['rating']]);
            $this->assertLessThanOrEqual($kept, $count);
            // what is switched off is not shown, and is not asked for again
            $status = DB::table('eav_attribute')->where(['attribute_code' => 'status', 'entity_type_id' => 4])->value('attribute_id');
            DB::table('catalog_product_entity_int')->where(['entity_id' => $ids[1], 'attribute_id' => $status])->update(['value' => 2]);
            DB::table('catalog_product_entity')->where('entity_id', $ids[1])->update(['updated_at' => '2031-01-02 00:00:00']);
            $this->assertSame([$ids[0], $ids[2], $ids[3], $ids[4]], array_column($read($ids), 'id'));
            $read($ids);
            $this->assertLessThanOrEqual($kept, $count);
            Cache::make()->clearTags(["cat_p_{$ids[0]}"]);
            $read($ids);
            $this->assertGreaterThan($kept, $count);
        } finally {
            Products::make()->keep(null);
        }
    }

    public function test_the_names_of_the_filters_are_kept(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $read = function () use (&$queries) {
            Cache::make()->newRequest();
            $queries = [];

            return Categories::make()->filters(21)['filters'];
        };
        $this->on();
        $first = $read();
        $this->assertSame($first, $read());
        $this->assertSame([], array_filter($queries, fn ($sql) => str_contains($sql, 'eav_attribute')), 'only the values of the products are read');
        // the attribute is saved in Magento
        $option = $first[0]['options'][0];
        DB::table('eav_attribute_option_value')->where('option_id', $option['id'])->update(['value' => 'Another name']);
        $this->assertSame($first, $read());
        Cache::make()->clearTags(['eav']);
        $this->assertSame('Another name', collect($read()[0]['options'])->firstWhere('id', $option['id'])['label']);
    }

    public function test_settings_are_new_at_once(): void
    {
        $this->on();
        $path = 'general/locale/code';
        $this->assertSame('en_US', Settings::make()->get($path));
        foreach (['uk_UA', 'de_DE'] as $value) {
            DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
            Cache::make()->newRequest();
            $this->assertSame($value, Settings::make()->get($path));
        }
        DB::table('core_config_data')->where(['scope' => 'default', 'path' => $path])->delete();
        Cache::make()->newRequest();
        $this->assertSame('en_US', Settings::make()->get($path));
    }

    private function on(): void
    {
        Cache::make()->using(cache()->store('array'));
        Cache::make()->clear();
        // the clock goes on after the clearing
        usleep(1000);
    }
}
