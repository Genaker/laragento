<?php

namespace Tests\Feature;

use App\MagentoCache;
use Illuminate\Redis\Connections\Connection;
use Laragento\Modules\Cache;
use Tests\TestCase;

/** STORE_CACHE_SHARED: the cache of the store in the Redis cache of Magento, where Magento deletes what it has changed */
class MagentoCacheTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::make()->using(null);
        parent::tearDown();
    }

    /**
     * What Magento does in Redis when it clears a tag: it takes the entries that have this tag and its own ones, and deletes them.
     * Its general cache asks for MAGE, its cache of pages for MAGE and FPC
     */
    protected function magentoClears(Connection $redis, string $format, string $tag): void
    {
        if ($format === MagentoCache::ZEND) {
            $ids = array_intersect($redis->smembers("zc:ti:m1_{$tag}"), $redis->smembers('zc:ti:m1_MAGE'), $redis->smembers('zc:ti:m1_FPC'));
            $ids && $redis->del(array_map(fn ($id) => "zc:k:{$id}", $ids));
        } else {
            $ids = array_intersect($redis->smembers("cache:tags:m1_{$tag}"), $redis->smembers('cache:tags:m1_MAGE'), $redis->smembers('cache:tags:m1_FPC'));
            $ids && $redis->del(array_map(fn ($id) => "m1_:{$id}", $ids));
        }
    }

    public function test_magento_deletes_what_has_the_tag_it_clears_in_both_formats()
    {
        foreach ([MagentoCache::SYMFONY, MagentoCache::ZEND] as $format) {
            $redis = $this->redis();
            Cache::make()->using(new MagentoCache($redis, 'm1_', $format), 600, ['data']);
            // the list of what is cleared is made first; what is older than it is not used
            Cache::make()->clearTags(['nothing']);
            $made = 0;
            $read = function (int $product) use (&$made) {
                Cache::make()->newRequest();

                return Cache::make()->remember(Cache::DATA, "product.{$product}", function () use ($product, &$made) {
                    return "{$product} made ".++$made;
                }, ["cat_p_{$product}"]);
            };
            $this->assertSame(['12 made 1', '13 made 2', '12 made 1', '13 made 2'], [$read(12), $read(13), $read(12), $read(13)], $format);
            $this->magentoClears($redis, $format, 'CAT_P_12');
            $this->assertSame(['12 made 3', '13 made 2'], [$read(12), $read(13)], $format);
            // the store clears its own way too, and the list of that has times under "tags"
            Cache::make()->clearTags(['cat_p_13']);
            $this->assertSame(['12 made 3', '13 made 4'], [$read(12), $read(13)], $format);
            // all cards of a list with one request
            $cards = function () use (&$made) {
                Cache::make()->newRequest();

                return Cache::make()->many(Cache::DATA, 'card', [5 => 'v1', 6 => 'v1'], function ($ids) use (&$made) {
                    return array_fill_keys($ids, 'card '.++$made);
                }, 'cat_p_');
            };
            $this->assertSame([5 => 'card 5', 6 => 'card 5'], $cards(), $format);
            $this->magentoClears($redis, $format, 'CAT_P_6');
            $this->assertSame([5 => 'card 5', 6 => 'card 6'], $cards(), $format);
        }
    }

    public function test_a_saved_store_and_the_entries_of_magento_itself()
    {
        $redis = $this->redis();
        $redis->setex('m1_:CONFIG_OF_MAGENTO', 600, 'its own');
        $store = new MagentoCache($redis, 'm1_');
        $store->set('laragento.root', ['at' => 1.0, 'tags' => ['stores'], 'value' => 2], 600);
        $this->assertSame(2, $store->get('laragento.root')['value']);
        // "stores" is not a tag of Magento: it says store_group
        $this->magentoClears($redis, MagentoCache::SYMFONY, 'STORE_GROUP');
        $this->assertNull($store->get('laragento.root'));
        // clearing the store leaves what Magento keeps
        $store->set('laragento.a', ['at' => 1.0, 'tags' => [], 'value' => 1], 600);
        $store->clear();
        $this->assertFalse($store->has('laragento.a'));
        $this->assertSame('its own', $redis->get('m1_:CONFIG_OF_MAGENTO'));
    }

    public function test_one_entry_stands_for_a_tag_that_is_on_every_page()
    {
        $redis = $this->redis();
        $store = new MagentoCache($redis, 'm1_');
        $store->watch('menu', fn () => ['cat_c_3', 'cat_c_4']);
        // it was not there yet: the menu may be old
        $this->assertSame(['menu'], $store->lost());
        $this->assertSame([], $store->lost());
        $this->magentoClears($redis, MagentoCache::SYMFONY, 'CAT_C_9');
        $this->assertSame([], $store->lost());
        $this->magentoClears($redis, MagentoCache::SYMFONY, 'CAT_C_4');
        $this->assertSame(['menu'], $store->lost());
        $this->assertSame([], $store->lost());
    }

    /** As much of Redis as the cache needs */
    protected function redis(): Connection
    {
        return new class extends Connection
        {
            public array $data = [];

            public function createSubscription($channels, \Closure $callback, $method = 'subscribe') {}

            /** @var array|null the answers of the commands of a pipeline */
            public ?array $answers = null;

            public function pipeline(callable $commands): array
            {
                $this->answers = [];
                $commands($this);
                [$answers, $this->answers] = [$this->answers, null];

                return $answers;
            }

            public function command($method, array $parameters = [])
            {
                $answer = $this->run($method, $parameters);
                if ($this->answers !== null) {
                    $this->answers[] = $answer;
                }

                return $answer;
            }

            protected function run(string $method, array $parameters)
            {
                [$key, $rest] = [$parameters[0] ?? null, array_slice($parameters, 1)];

                return match (strtolower($method)) {
                    'get' => $this->data[$key] ?? false,
                    'mget' => array_map(fn ($one) => $this->data[$one] ?? false, $key),
                    'setex' => $this->data[$key] = $rest[1],
                    'hmset' => $this->data[$key] = $rest[0],
                    'hget' => $this->data[$key][$rest[0]] ?? false,
                    'sadd' => $this->data[$key] = array_values(array_unique([...$this->data[$key] ?? [], ...$rest])),
                    'smembers' => $this->data[$key] ?? [],
                    'exists' => (int) isset($this->data[$key]),
                    'expire' => true,
                    'del' => $this->data = array_diff_key($this->data, array_flip((array) $key)),
                    'scan' => [0, array_values(array_filter(array_keys($this->data), fn ($one) => fnmatch($rest[0]['match'], $one)))],
                };
            }
        };
    }
}
