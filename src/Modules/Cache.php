<?php

namespace Laragento\Modules;

use Illuminate\Contracts\Cache\LockProvider;
use Psr\SimpleCache\CacheInterface;

/**
 * Remembers what rarely changes. Without Cache::using() nothing is kept.
 *
 *   Cache::using(cache()->store('file'));   // or any other cache with the PSR-16 interface
 *
 * As in Magento, it has types, and each of them can be switched off or cleared alone:
 *
 *   config   settings, websites and store views, currencies
 *   data     the menu and the attributes for the filters
 *   FPC      whole pages; the library does not make pages, the application puts them here
 *
 * And everything has the tags of Magento: cat_p_12 is a product, cat_c_4 a category, cms_p_2 a page, cms_b_3 a block.
 *
 *   Cache::clearTags(['cat_p_12']);   // of all types, whatever has this product in it
 *   Cache::clearType('FPC');                 // all pages
 *   Cache::clearType('FPC', ['cat_p_12']);   // only the pages with this product
 *   Cache::clear();
 *
 * The cart, the stock and the prices of an order are never taken from here.
 */
final class Cache
{
    public const CONFIG = 'config';

    public const DATA = 'data';

    public const FPC = 'FPC';

    public const TYPES = [self::CONFIG, self::DATA, self::FPC];

    private const PREFIX = 'laragento.';

    /** So many cleared tags are remembered; with more of them everything is cleared, which is cheaper than a long list */
    private const TAGS = 3000;

    private const NOTHING = ['all' => 0.0, 'types' => [], 'tags' => []];

    private static ?CacheInterface $store = null;

    private static int $seconds = 3600;

    /** @var string[] the types that are on */
    private static array $types = [];

    /** @var array<string, array> what this request has read already */
    private static array $memory = [];

    private static array $once = [];

    /** @var array<string, mixed> what this batch has read already */
    private static array $batch = [];

    /** How many batches are open, one inside another */
    private static int $depth = 0;

    /** @var array{all: float, types: array<string, float>, tags: array<string, float>}|null when something was cleared */
    private static ?array $cleared = null;

    /** @var array<string, true> tags of everything that this request has shown */
    private static array $tags = [];

    /**
     * @param  CacheInterface|null  $store  null switches everything off
     * @param  int  $seconds  what nobody has cleared is read again after this time
     * @param  string[]  $types  only these types are on
     */
    public static function using(?CacheInterface $store, int $seconds = 3600, array $types = self::TYPES): void
    {
        $types = array_map(self::type(...), $types);
        self::$store = $store;
        self::$seconds = $seconds;
        self::$types = $store ? $types : [];
        self::newRequest();
    }

    public static function isOn(string $type): bool
    {
        return in_array(self::type($type), self::$types, true);
    }

    /** For applications that serve many requests in one process, such as Octane, and for tests */
    public static function newRequest(): void
    {
        self::$memory = self::$once = self::$batch = self::$tags = [];
        self::$cleared = null;
    }

    // clearing

    /** Whatever was made with these products, categories or pages, of all types. @param string[] $tags */
    public static function clearTags(array $tags): void
    {
        self::forget(self::withMenu($tags));
    }

    /**
     * Everything of this type: clearType('FPC'), or only what has these tags: clearType('FPC', ['cat_p_12'])
     *
     * @param  string[]|null  $tags  an empty list clears nothing
     */
    public static function clearType(string $type, ?array $tags = null): void
    {
        $type = self::type($type);
        if ($tags === null) {
            self::change(fn (array $cleared, float $now) => ['types' => [$type => $now] + $cleared['types']] + $cleared);
        } else {
            self::forget(array_map(fn ($tag) => "{$type}:{$tag}", self::withMenu($tags)));
        }
    }

    /** Everything */
    public static function clear(): void
    {
        self::change(fn (array $cleared, float $now) => ['all' => $now] + self::NOTHING);
    }

    // loading together

    /**
     * Whatever is read inside is read once, also when the cache is off: Cache::batch(fn () => ...)
     *
     * It is for reading only, such as one page: a product that is needed in ten places is loaded with one query, and all of
     * them see the same stock and price. Everything is forgotten at the end.
     */
    public static function batch(\Closure $read): mixed
    {
        self::$depth++;
        try {
            return $read();
        } finally {
            if (--self::$depth === 0) {
                self::$batch = [];
            }
        }
    }

    public static function inBatch(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Loads data of many things with one query, and only of those that are not loaded yet
     *
     * @param  int[]  $ids
     * @param  \Closure  $load  gets the IDs that are missing and returns ID => data
     * @param  bool  $isLive  stock and prices: only for the batch, never for the whole request
     * @return array ID => data, without those that $load has not found
     */
    public static function each(string $name, array $ids, \Closure $load, bool $isLive = false): array
    {
        $ids = array_values(array_unique($ids));
        if ($isLive || ! self::$types) {
            if (! self::$depth) {
                return $ids ? $load($ids) : [];
            }
            $memory = &self::$batch;
        } else {
            $memory = &self::$once;
        }
        $loaded = $memory["each.{$name}"] ?? [];
        if ($missing = array_values(array_filter($ids, fn ($id) => ! array_key_exists($id, $loaded)))) {
            // what does not exist is remembered too
            $loaded = $load($missing) + $loaded + array_fill_keys($missing, null);
            $memory["each.{$name}"] = $loaded;
        }

        return array_filter(array_intersect_key($loaded, array_flip($ids)), fn ($one) => $one !== null);
    }

    /** What a query for something else has read too, so each() does not ask for it. @param array $found ID => data */
    public static function know(string $name, array $found): void
    {
        if (self::$types) {
            self::$once["each.{$name}"] = $found + (self::$once["each.{$name}"] ?? []);
        } elseif (self::$depth) {
            self::$batch["each.{$name}"] = $found + (self::$batch["each.{$name}"] ?? []);
        }
    }

    // keeping

    /**
     * The answer of $make, from the cache when it is there
     *
     * @param  \Closure|null  $version  a short answer of the database that changes together with the data
     */
    public static function remember(string $type, string $key, \Closure $make, array $tags = [], ?\Closure $version = null): mixed
    {
        $type = self::type($type);
        if (! self::isOn($type)) {
            if (! self::$depth) {
                self::tag(...$tags);

                return $make();
            }
            [$value, $found] = self::$batch["{$type}.{$key}"] ??= self::made($make, $tags);
            self::tag(...$found);

            return $value;
        }
        $name = "{$type}.{$key}";
        if (! array_key_exists($name, self::$memory)) {
            $now = $version ? $version() : null;
            $entry = self::get($type, $key);
            if (! $entry || $entry['value'][0] !== $now) {
                $started = microtime(true);
                [$value, $found] = self::made($make, $tags);
                $entry = ['value' => [$now, $value], 'tags' => $found];
                self::put($type, $key, $entry['value'], $found, $started);
            }
            self::$memory[$name] = $entry;
        }
        self::tag(...self::$memory[$name]['tags']);

        return self::$memory[$name]['value'][1];
    }

    /** @return array{mixed, string[]} the answer and its tags: those of what is inside belong to it too */
    private static function made(\Closure $make, array $tags): array
    {
        [$before, self::$tags] = [self::$tags, []];
        self::tag(...$tags);
        try {
            $value = $make();

            return [$value, self::tags()];
        } finally {
            self::$tags = $before;
        }
    }

    /** Only for this request or batch, for what the parts of one page ask again and again */
    public static function once(string $key, \Closure $make): mixed
    {
        if (! self::$types && ! self::$depth) {
            return $make();
        }
        if (self::$types) {
            $memory = &self::$once;
        } else {
            $memory = &self::$batch;
        }
        if (! array_key_exists("once.{$key}", $memory)) {
            $value = $make();
            $memory["once.{$key}"] = $value;
        }

        return $memory["once.{$key}"];
    }

    /** @return array{value: mixed, tags: string[]}|null null when it is not there or something in it has changed */
    public static function get(string $type, string $key): ?array
    {
        $type = self::type($type);
        $entry = self::isOn($type) ? self::$store->get(self::key("{$type}.{$key}")) : null;
        if (! is_array($entry) || ! isset($entry['at'], $entry['tags'])) {
            return null;
        }
        $cleared = self::cleared();
        // "cat_p_12" is cleared in all types, "FPC:cat_p_12" only in one
        $tags = [...$entry['tags'], ...array_map(fn ($tag) => "{$type}:{$tag}", $entry['tags'])];
        $times = array_intersect_key($cleared['tags'], array_flip($tags));

        return $entry['at'] <= max($cleared['all'], $cleared['types'][$type] ?? 0, ...array_values($times))
            ? null : ['value' => $entry['value'], 'tags' => $entry['tags']];
    }

    /** @param float $started when the reading of the data began: a change after this moment makes the entry old */
    public static function put(string $type, string $key, mixed $value, array $tags, float $started): void
    {
        $type = self::type($type);
        if (self::isOn($type)) {
            // the list of what is cleared has to be there before the first entry
            self::cleared();
            self::$store->set(self::key("{$type}.{$key}"), ['at' => $started, 'tags' => $tags, 'value' => $value], self::$seconds);
        }
    }

    /** What is shown now has these things in it */
    public static function tag(string ...$tags): void
    {
        foreach ($tags as $tag) {
            self::$tags[$tag] = true;
        }
    }

    /** @return string[] tags of everything that this request has shown, with the names of their kinds: cat_p_12 is also cat_p */
    public static function tags(): array
    {
        $tags = self::$tags;
        foreach (array_keys(self::$tags) as $tag) {
            if (preg_match('/^(cat_c_p|cat_p|cat_c|cms_p|cms_b)_./', (string) $tag, $found)) {
                $tags[$found[1]] = true;
            }
        }

        return array_map('strval', array_keys($tags));
    }

    /** The menu has all categories in it */
    private static function withMenu(array $tags): array
    {
        return preg_grep('/^cat_c(_\d+)?$/', $tags) ? [...$tags, 'menu'] : $tags;
    }

    private static function forget(array $tags): void
    {
        $tags && self::change(fn (array $cleared, float $now) => ['tags' => array_fill_keys($tags, $now) + $cleared['tags']] + $cleared);
    }

    private static function change(\Closure $change): void
    {
        self::$batch = [];
        if (! self::$types) {
            return;
        }
        $save = function () use ($change) {
            self::$cleared = null;
            $now = microtime(true);
            $cleared = $change(self::cleared(), $now);
            // entries that are older than this are gone by themselves
            $cleared['tags'] = array_filter($cleared['tags'], fn ($at) => $at > $now - self::$seconds);
            if (count($cleared['tags']) > self::TAGS) {
                $cleared = ['all' => $now] + self::NOTHING;
            }
            self::$store->set(self::key('cleared'), $cleared);
            self::$cleared = $cleared;
            self::$memory = self::$once = [];
        };
        // two changes at once must not lose each other
        $provider = method_exists(self::$store, 'getStore') ? self::$store->getStore() : null;
        $provider instanceof LockProvider ? $provider->lock(self::key('lock'), 10)->block(5, $save) : $save();
    }

    private static function cleared(): array
    {
        if (self::$cleared === null) {
            $cleared = self::$store->get(self::key('cleared'));
            if (! is_array($cleared)) {
                // the list is lost, and nobody knows what is old: everything is
                $cleared = ['all' => microtime(true)] + self::NOTHING;
                self::$store->set(self::key('cleared'), $cleared);
            }
            self::$cleared = $cleared;
        }

        return self::$cleared;
    }

    /** "fpc" is FPC too */
    private static function type(string $type): string
    {
        foreach (self::TYPES as $one) {
            if (strcasecmp($one, $type) === 0) {
                return $one;
            }
        }
        throw new ModuleException("There is no cache type \"{$type}\", only ".implode(', ', self::TYPES));
    }

    private static function key(string $key): string
    {
        // PSR-16 does not allow some signs in a key
        return self::PREFIX.(preg_match('/^[\w.]{1,40}$/', $key) ? $key : sha1($key));
    }
}
