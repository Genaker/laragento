<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Categories;
use Laragento\Modules\Products;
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
