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
        Cache::using(null);
        parent::tearDown();
    }

    public function test_nothing_is_kept_until_it_is_switched_on(): void
    {
        $calls = 0;
        $make = function () use (&$calls) {
            return ++$calls;
        };
        $this->assertSame([1, 2, 3], [Cache::remember(Cache::DATA, 'a', $make), Cache::remember(Cache::DATA, 'a', $make), Cache::once('a', $make)]);
        Cache::clear();
        $this->assertNull(Cache::get(Cache::FPC, 'a'));
    }

    public function test_it_is_kept_until_its_tag_is_cleared(): void
    {
        $this->on();
        $calls = 0;
        $read = function (bool $isNew = true) use (&$calls) {
            $isNew && Cache::newRequest();

            return Cache::remember(Cache::DATA, 'outside', function () use (&$calls) {
                return Cache::remember(Cache::DATA, 'inside', function () use (&$calls) {
                    return ++$calls;
                }, ['cat_p_1']);
            }, ['cat_c_2']);
        };
        $this->assertSame([1, 1, 1], [$read(), $read(), $read(false)]);
        $this->assertEqualsCanonicalizing(['cat_p_1', 'cat_p', 'cat_c_2', 'cat_c'], Cache::tags());
        Cache::clearTags(['cat_p_11', 'cat_c_1']);
        $this->assertSame(1, $read());
        // a tag of the part inside, all of one kind, and everything
        foreach ([['cat_p_1'], ['cat_p'], null] as $i => $tags) {
            $tags ? Cache::clearTags($tags) : Cache::clear();
            $this->assertSame($i + 2, $read());
        }
        Cache::clearTags([]);
        $this->assertSame(4, $read());
    }

    public function test_a_change_while_it_is_being_made(): void
    {
        $this->on();
        $started = microtime(true);
        Cache::clearTags(['cat_p_1']);
        Cache::put(Cache::FPC, 'page', 'old', ['cat_p_1'], $started);
        $this->assertNull(Cache::get(Cache::FPC, 'page'));
        Cache::put(Cache::FPC, 'page', 'new', ['cat_p_1'], microtime(true));
        $this->assertSame('new', Cache::get(Cache::FPC, 'page')['value']);
    }

    public function test_the_list_of_cleared_tags_is_lost_or_too_long(): void
    {
        $this->on();
        Cache::put(Cache::FPC, 'page', 'text', ['cat_p_1'], microtime(true));
        $this->assertNotNull(Cache::get(Cache::FPC, 'page'));
        Cache::clearTags(array_map(fn ($id) => "cat_p_{$id}", range(10, 4000)));
        $this->assertNull(Cache::get(Cache::FPC, 'page'));

        Cache::put(Cache::FPC, 'page', 'text', [], microtime(true));
        cache()->store('array')->forget('laragento.cleared');
        Cache::newRequest();
        $this->assertNull(Cache::get(Cache::FPC, 'page'));
    }

    public function test_types_are_cleared_and_switched_off_alone(): void
    {
        $this->on();
        $put = function () {
            foreach (Cache::TYPES as $type) {
                Cache::put($type, 'a', $type, ['cat_p_1'], microtime(true));
            }
        };
        $kept = fn () => array_values(array_filter(Cache::TYPES, fn ($type) => Cache::get($type, 'a') !== null));
        $put();
        $this->assertSame(['config', 'data', 'FPC'], $kept());
        Cache::clearType('fpc');
        $this->assertSame(['config', 'data'], $kept());
        $put();
        Cache::clearType('config');
        Cache::clearType('data');
        Cache::newRequest();
        $this->assertSame(['FPC'], $kept());
        // only one type with this tag
        $put();
        Cache::clearType('FPC', ['cat_p_2']);
        Cache::clearType('FPC', []);
        $this->assertSame(['config', 'data', 'FPC'], $kept());
        Cache::clearType('FPC', ['cat_p_1']);
        $this->assertSame(['config', 'data'], $kept());
        $put();
        Cache::clearTags(['cat_p_1']);
        $this->assertSame([], $kept());

        Cache::using(cache()->store('array'), 60, ['config', 'data']);
        $put();
        $this->assertSame(['config', 'data'], $kept());
        $this->assertFalse(Cache::isOn('FPC'));
        $this->assertTrue(Cache::isOn('Config'));
        $this->expectExceptionMessage('There is no cache type "pages", only config, data, FPC');
        Cache::clearType('pages');
    }

    public function test_the_answers_are_the_same_with_it(): void
    {
        $read = fn () => [
            Products::get('MH01'), Products::configurations('MH01'), Products::related('24-MB01'), Categories::tree(), Categories::get(14),
            Categories::products(14, ['color' => 49]), Stores::views(), Stores::first(), Settings::many(['currency/options/allow', 'general/locale/code'], 1),
        ];
        $without = $read();
        $this->on();
        foreach (['first', 'kept'] as $time) {
            Cache::newRequest();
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
            Cache::newRequest();
            $count = 0;
            Products::get('MH01');
            Products::configurations('MH01');
            Categories::tree();
            Stores::views();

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
        $this->assertSame('en_US', Settings::get($path));
        foreach (['uk_UA', 'de_DE'] as $value) {
            DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
            Cache::newRequest();
            $this->assertSame($value, Settings::get($path));
        }
        DB::table('core_config_data')->where(['scope' => 'default', 'path' => $path])->delete();
        Cache::newRequest();
        $this->assertSame('en_US', Settings::get($path));
    }

    private function on(): void
    {
        Cache::using(cache()->store('array'));
        Cache::clear();
        // the clock goes on after the clearing
        usleep(1000);
    }
}
