<?php

namespace App;

use Illuminate\Redis\Connections\Connection;
use Psr\SimpleCache\CacheInterface;

/**
 * The cache of the store inside the Redis cache of Magento, see STORE_CACHE_SHARED. Every entry is written there the way Magento writes its
 * own, under the same tags, so when Magento clears a tag (a product is saved: CAT_P_12) it deletes the entries of the store too. Magento
 * needs no module and no Varnish for it; the store has to use the same Redis, the same database of it and the prefix of Magento.
 *
 * Magento never reads these entries, it only deletes them. It has two formats: "symfony" in new versions, "zend" in older ones.
 */
class MagentoCache implements CacheInterface
{
    public const SYMFONY = 'symfony';

    public const ZEND = 'zend';

    /**
     * Magento looks for what has the tag it clears and its own general tags, which all its entries have: MAGE in the general cache,
     * MAGE and FPC in its cache of pages
     */
    private const OF_MAGENTO = ['MAGE', 'FPC'];

    /** Tags of the store that Magento does not know => the tags that Magento clears then: a saved store, a new category */
    private const ALSO = ['stores' => ['website', 'store_group', 'store']];

    /** @var array<string, \Closure> tag of the store => the tags of Magento that make it old, see watch() */
    protected array $watched = [];

    /** Seconds that the list of the tags of an entry lives longer than the entry, as in Magento */
    private const LONGER = 3600;

    /** @param string $prefix "id_prefix" of the cache of Magento in app/etc/env.php */
    public function __construct(protected Connection $redis, protected string $prefix, protected string $format = self::SYMFONY) {}

    /**
     * A tag of the store that is on too many entries to list each of them under many tags of Magento, such as "menu" under every category.
     * One small entry is listed there in their place; when Magento deletes it, lost() says that the tag is old.
     *
     * @param  \Closure  $tags  gives the tags of Magento: ['cat_c_3', 'cat_c_4']
     */
    public function watch(string $tag, \Closure $tags): void
    {
        $this->watched[$tag] = $tags;
    }

    /** @return string[] the watched tags that Magento has cleared since the last call; the caller clears them in the cache of the store */
    public function lost(): array
    {
        if (! $this->watched) {
            return [];
        }
        $lost = array_keys(array_filter($this->getMultiple($this->watched()), fn ($value) => $value === null));
        foreach ($lost as $key) {
            $this->set($key, ['tags' => ($this->watched[substr($key, 6)])()]);
        }

        return array_map(fn ($key) => substr($key, 6), $lost);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->getMultiple([$key], $default)[$key];
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $keys = [...$keys];
        if (! $keys) {
            return [];
        }
        $names = array_map($this->name(...), $keys);
        $found = $this->format === self::ZEND
            ? $this->redis->pipeline(fn ($redis) => array_map(fn ($name) => $redis->hget($name, 'd'), $names))
            : $this->redis->mget($names);
        $values = [];
        foreach ($keys as $place => $key) {
            $value = $found[$place] ?? null;
            $values[$key] = is_string($value) ? unserialize($value) : $default;
        }

        return $values;
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        return $this->setMultiple([$key => $value], $ttl);
    }

    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        $seconds = $this->seconds($ttl);
        $this->redis->pipeline(function ($redis) use ($values, $seconds) {
            foreach ($values as $key => $value) {
                // an entry of Laragento\Modules\Cache says what it was made of
                // the list of what was cleared has "tags" too, with times in it
                $tags = is_array($value) && is_array($value['tags'] ?? null) && array_is_list($value['tags']) ? array_filter($value['tags'], 'is_string') : [];
                $tags = array_map($this->tag(...), [...$tags, ...array_merge([], ...array_values(array_intersect_key(self::ALSO, array_flip($tags))))]);
                $this->write($redis, (string) $key, serialize($value), array_values(array_unique([...$tags, ...array_map(fn ($tag) => $this->prefix.$tag, self::OF_MAGENTO)])), $seconds);
            }
        });

        return true;
    }

    protected function write($redis, string $key, string $value, array $tags, int $seconds): void
    {
        $id = $this->id($key);
        if ($this->format === self::ZEND) {
            // the ID and the tags have the prefix in them
            $redis->hmset($this->name($key), ['d' => $value, 't' => implode(',', $tags), 'm' => time(), 'i' => 0]);
            $redis->expire($this->name($key), $seconds);
            $redis->sadd('zc:tags', ...$tags);
            foreach ($tags as $tag) {
                $redis->sadd("zc:ti:{$tag}", $this->prefix.$id);
            }

            return;
        }
        $redis->setex($this->name($key), $seconds, $value);
        foreach ($tags as $tag) {
            $redis->sadd("cache:tags:{$tag}", $id);
        }
        // with this Magento takes a deleted entry out of the lists of its other tags
        $redis->sadd("cache:id_tags:{$this->prefix}{$id}", ...array_map(fn ($tag) => substr($tag, strlen($this->prefix)), $tags));
        $redis->expire("cache:id_tags:{$this->prefix}{$id}", $seconds + self::LONGER);
    }

    public function delete(string $key): bool
    {
        return $this->deleteMultiple([$key]);
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $names = array_map($this->name(...), [...$keys]);
        $names && $this->redis->del($names);

        return true;
    }

    /** Only the entries of the store: the rest belongs to Magento */
    public function clear(): bool
    {
        $pattern = $this->name('*');
        $cursor = null;
        do {
            [$cursor, $names] = $this->redis->scan($cursor ?? 0, ['match' => $pattern, 'count' => 1000]) ?: [0, []];
            $names && $this->redis->del($names);
        } while ((int) $cursor !== 0);

        return true;
    }

    public function has(string $key): bool
    {
        return (bool) $this->redis->exists($this->name($key));
    }

    /** As Magento makes an ID. The case stays: Magento deletes an entry by the name that is in the list of the tag */
    protected function id(string $key): string
    {
        return 'LARAGENTO_'.preg_replace('/[^a-zA-Z0-9_*]/', '_', str_replace('.', '__', $key));
    }

    public function connection(): Connection
    {
        return $this->redis;
    }

    /** @return string|null the field of a hash that has the value; null when the value is the entry itself */
    public function field(): ?string
    {
        return $this->format === self::ZEND ? 'd' : null;
    }

    /** @return string[] keys of the entries that have to be there, see watch() */
    public function watched(): array
    {
        return array_map(fn ($tag) => "watch.{$tag}", array_keys($this->watched));
    }

    /** The name of the entry in Redis */
    public function name(string $key): string
    {
        return ($this->format === self::ZEND ? "zc:k:{$this->prefix}" : "{$this->prefix}:").$this->id($key);
    }

    /** cat_p_12 is CAT_P_12 in Magento */
    protected function tag(string $tag): string
    {
        return $this->prefix.preg_replace('/[^a-zA-Z0-9_]/', '_', str_replace('.', '__', strtoupper($tag)));
    }

    protected function seconds(null|int|\DateInterval $ttl): int
    {
        if ($ttl instanceof \DateInterval) {
            $ttl = (new \DateTimeImmutable('@0'))->add($ttl)->getTimestamp();
        }

        // Magento keeps what has no end for 30 days at most
        return max(1, min($ttl ?? 2592000, 2592000));
    }
}
