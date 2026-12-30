<?php

namespace Laragento\Modules;

use Illuminate\Contracts\Cache\LockProvider;
use Psr\SimpleCache\CacheInterface;

/**
 * Remembers what rarely changes. Without Cache::using() nothing is kept.
 *
 *   Cache::make()->using(cache()->store('file'));   // or any other cache with the PSR-16 interface
 *
 * As in Magento, it has types, and each of them can be switched off or cleared alone:
 *
 *   config   settings, websites and store views, currencies
 *   data     the menu, the attributes for the filters, the texts of pages, blocks and widgets (with the products in them after Content::keepProducts()),
 *            the lines of a cart until the cart changes
 *   FPC      whole pages; the library does not make pages, the application puts them here
 *
 * And everything has the tags of Magento: cat_p_12 is a product, cat_c_4 a category, cms_p_2 a page, cms_b_3 a block.
 *
 *   Cache::make()->clearTags(['cat_p_12']);   // of all types, whatever has this product in it
 *   Cache::make()->clearType('FPC');                 // all pages
 *   Cache::make()->clearType('FPC', ['cat_p_12']);   // only the pages with this product
 *   Cache::make()->clear();
 *
 * The cart, the stock and the prices of an order are never taken from here.
 */
class Cache extends Module
{
    public const CONFIG = 'config';

    public const DATA = 'data';

    public const FPC = 'FPC';

    public const TYPES = [self::CONFIG, self::DATA, self::FPC];

    private const PREFIX = 'laragento.';

    /** So many cleared tags are remembered; with more of them everything is cleared, which is cheaper than a long list */
    private const TAGS = 3000;

    private const NOTHING = ['all' => 0.0, 'types' => [], 'tags' => []];

    private bool $live = false;

    private ?CacheInterface $store = null;

    private int $seconds = 3600;

    /** @var string[] the types that are on */
    private array $types = [];

    /** @var array<string, array> what this request has read already */
    private array $memory = [];

    private array $once = [];

    /** @var array<string, mixed> what this batch has read already */
    private array $batch = [];

    /** How many batches are open, one inside another */
    private int $depth = 0;

    /** @var array{all: float, types: array<string, float>, tags: array<string, float>}|null when something was cleared */
    private ?array $cleared = null;

    /** @var array<string, true> tags of everything that this request has shown */
    private array $tags = [];

    /**
     * @param  CacheInterface|null  $store  null switches everything off
     * @param  int  $seconds  what nobody has cleared is read again after this time
     * @param  string[]  $types  only these types are on
     */
    public function using(?CacheInterface $store, int $seconds = 3600, array $types = self::TYPES): void
    {
        $types = array_map($this->type(...), $types);
        $this->store = $store;
        $this->seconds = $seconds;
        $this->types = $store ? $types : [];
        $this->newRequest();
    }

    /**
     * Until the end of this request only the type "config" is used, as for an admin panel that shows what is in the database: the settings, websites
     * and currencies are checked for a change anyway, and they make the panel quick. Nothing else is taken from the cache or put there.
     * Clearing still works, so a change made there is seen by the pages that are kept.
     */
    public function live(): void
    {
        $this->live = true;
        $this->memory = [];
    }

    public function store(): ?CacheInterface
    {
        return $this->store;
    }

    public function isOn(string $type): bool
    {
        return ! ($this->live && $this->type($type) !== self::CONFIG) && in_array($this->type($type), $this->types, true);
    }

    /** For applications that serve many requests in one process, such as Octane, and for tests */
    public function newRequest(): void
    {
        $this->memory = $this->once = $this->batch = $this->tags = [];
        $this->cleared = null;
        $this->live = false;
    }

    // clearing

    /** Whatever was made with these products, categories or pages, of all types. @param string[] $tags */
    /** The tags that Magento clears when a website, a store or a store view is saved */
    private const OF_STORES = ['website', 'store_group', 'store'];

    public function clearTags(array $tags): void
    {
        $this->forget($this->withMenu($tags));
    }

    /**
     * Everything of this type: clearType('FPC'), or only what has these tags: clearType('FPC', ['cat_p_12'])
     *
     * @param  string[]|null  $tags  an empty list clears nothing
     */
    public function clearType(string $type, ?array $tags = null): void
    {
        $type = $this->type($type);
        if ($tags === null) {
            $this->change(fn (array $cleared, float $now) => ['types' => [$type => $now] + $cleared['types']] + $cleared);
        } else {
            $this->forget(array_map(fn ($tag) => "{$type}:{$tag}", $this->withMenu($tags)));
        }
    }

    /** Everything */
    public function clear(): void
    {
        $this->change(fn (array $cleared, float $now) => ['all' => $now] + self::NOTHING);
    }

    // loading together

    /**
     * Whatever is read inside is read once, also when the cache is off: Cache::make()->batch(fn () => ...)
     *
     * It is for reading only, such as one page: a product that is needed in ten places is loaded with one query, and all of
     * them see the same stock and price. Everything is forgotten at the end.
     */
    public function batch(\Closure $read): mixed
    {
        $this->depth++;
        try {
            return $read();
        } finally {
            if (--$this->depth === 0) {
                $this->batch = [];
            }
        }
    }

    public function inBatch(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Loads data of many things with one query, and only of those that are not loaded yet
     *
     * @param  int[]  $ids
     * @param  \Closure  $load  gets the IDs that are missing and returns ID => data
     * @param  bool  $isLive  stock and prices: only for the batch, never for the whole request
     * @return array ID => data, without those that $load has not found
     */
    public function each(string $name, array $ids, \Closure $load, bool $isLive = false): array
    {
        $ids = array_values(array_unique($ids));
        if ($isLive || ! $this->types) {
            if (! $this->depth) {
                return $ids ? $load($ids) : [];
            }
            $memory = &$this->batch;
        } else {
            $memory = &$this->once;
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
    public function know(string $name, array $found): void
    {
        if ($this->types) {
            $this->once["each.{$name}"] = $found + ($this->once["each.{$name}"] ?? []);
        } elseif ($this->depth) {
            $this->batch["each.{$name}"] = $found + ($this->batch["each.{$name}"] ?? []);
        }
    }

    // keeping

    /**
     * The answer of $make, from the cache when it is there
     *
     * @param  \Closure|null  $version  a short answer of the database that changes together with the data
     */
    public function remember(string $type, string $key, \Closure $make, array $tags = [], ?\Closure $version = null): mixed
    {
        $type = $this->type($type);
        if (! $this->isOn($type)) {
            if (! $this->depth) {
                $this->tag(...$tags);

                return $make();
            }
            [$value, $found] = $this->batch["{$type}.{$key}"] ??= $this->made($make, $tags);
            $this->tag(...$found);

            return $value;
        }
        $name = "{$type}.{$key}";
        if (! array_key_exists($name, $this->memory)) {
            $now = $version ? $version() : null;
            $entry = $this->get($type, $key);
            if (! $entry || $entry['value'][0] !== $now) {
                $started = microtime(true);
                [$value, $found] = $this->made($make, $tags);
                $entry = ['value' => [$now, $value], 'tags' => $found];
                $this->put($type, $key, $entry['value'], $found, $started);
            }
            $this->memory[$name] = $entry;
        }
        $this->tag(...$this->memory[$name]['tags']);

        return $this->memory[$name]['value'][1];
    }

    /**
     * Many things of one kind, each kept alone and all read from the store with one request (MGET of Redis):
     *
     * $cards = Cache::make()->many(Cache::DATA, 'card.1', [5 => '2026-01-02 10:00:00', 8 => '...'], fn (array $ids) => $this->read($ids), 'cat_p_');
     *
     * @param  array<int, string|null>  $versions  ID => a short answer of the database that changes together with the thing
     * @param  \Closure  $load  gets the IDs that are not kept or have another version and returns ID => data; what it does not return is kept as null
     * @param  string|null  $tag  "cat_p_" gives the entry of the ID 5 the tag "cat_p_5"
     * @return array ID => data, in the order of $versions
     */
    public function many(string $type, string $name, array $versions, \Closure $load, ?string $tag = null): array
    {
        $type = $this->type($type);
        if (! $versions) {
            return [];
        }
        if (! $this->isOn($type)) {
            return $load(array_keys($versions)) + array_fill_keys(array_keys($versions), null);
        }
        $keys = [];
        foreach ($versions as $id => $version) {
            $keys[$id] = $this->key("{$type}.{$name}.{$id}");
        }
        $cleared = $this->cleared();
        $entries = [];
        foreach ($this->store->getMultiple(array_values($keys)) as $key => $entry) {
            $entries[$key] = $entry;
        }
        $found = $missing = [];
        foreach ($versions as $id => $version) {
            $entry = $entries[$keys[$id]] ?? null;
            $since = max($cleared['all'], $cleared['types'][$type] ?? 0, $tag === null ? 0 : max($cleared['tags'][$tag.$id] ?? 0, $cleared['tags']["{$type}:{$tag}{$id}"] ?? 0));
            if (is_array($entry) && isset($entry['at']) && $entry['at'] > $since && $entry['value'][0] === (string) $version) {
                $found[$id] = $entry['value'][1];
            } else {
                $missing[] = $id;
            }
        }
        if ($missing) {
            $started = microtime(true);
            $loaded = $load($missing) + array_fill_keys($missing, null);
            $new = [];
            foreach ($missing as $id) {
                $found[$id] = $loaded[$id];
                $new[$keys[$id]] = ['at' => $started, 'tags' => $tag === null ? [] : [$tag.$id], 'value' => [(string) $versions[$id], $loaded[$id]]];
            }
            $this->store->setMultiple($new, $this->seconds);
        }

        return array_replace(array_intersect_key($versions, $found), $found);
    }

    /** @return array{mixed, string[]} the answer and its tags: those of what is inside belong to it too */
    protected function made(\Closure $make, array $tags): array
    {
        [$before, $this->tags] = [$this->tags, []];
        $this->tag(...$tags);
        try {
            $value = $make();

            return [$value, $this->tags()];
        } finally {
            $this->tags = $before;
        }
    }

    /** Only for this request or batch, for what the parts of one page ask again and again */
    public function once(string $key, \Closure $make): mixed
    {
        if (! $this->types && ! $this->depth) {
            return $make();
        }
        if ($this->types) {
            $memory = &$this->once;
        } else {
            $memory = &$this->batch;
        }
        if (! array_key_exists("once.{$key}", $memory)) {
            $value = $make();
            $memory["once.{$key}"] = $value;
        }

        return $memory["once.{$key}"];
    }

    /** @return array{value: mixed, tags: string[], at: float}|null null when it is not there or something in it has changed */
    public function get(string $type, string $key): ?array
    {
        $type = $this->type($type);
        $entry = $this->isOn($type) ? $this->store->get($this->key("{$type}.{$key}")) : null;
        if (! is_array($entry) || ! isset($entry['at'], $entry['tags'])) {
            return null;
        }
        $cleared = $this->cleared();
        // "cat_p_12" is cleared in all types, "FPC:cat_p_12" only in one
        $tags = [...$entry['tags'], ...array_map(fn ($tag) => "{$type}:{$tag}", $entry['tags'])];
        $times = array_intersect_key($cleared['tags'], array_flip($tags));

        return $entry['at'] <= max($cleared['all'], $cleared['types'][$type] ?? 0, ...array_values($times))
            ? null : ['value' => $entry['value'], 'tags' => $entry['tags'], 'at' => $entry['at']];
    }

    /** @param float $started when the reading of the data began: a change after this moment makes the entry old */
    public function put(string $type, string $key, mixed $value, array $tags, float $started): void
    {
        $type = $this->type($type);
        if ($this->isOn($type)) {
            // the list of what is cleared has to be there before the first entry
            $this->cleared();
            $this->store->set($this->key("{$type}.{$key}"), ['at' => $started, 'tags' => $tags, 'value' => $value], $this->seconds);
        }
    }

    /** What is shown now has these things in it */
    public function tag(string ...$tags): void
    {
        foreach ($tags as $tag) {
            $this->tags[$tag] = true;
        }
    }

    /** @return string[] tags of everything that this request has shown, with the names of their kinds: cat_p_12 is also cat_p */
    public function tags(): array
    {
        $tags = $this->tags;
        foreach (array_keys($this->tags) as $tag) {
            if (preg_match('/^(cat_c_p|cat_p|cat_c|cms_p|cms_b)_./', (string) $tag, $found)) {
                $tags[$found[1]] = true;
            }
        }

        return array_map('strval', array_keys($tags));
    }

    /** The menu has all categories in it; "stores" is whatever depends on the websites, stores and store views, such as the root category */
    protected function withMenu(array $tags): array
    {
        $tags = preg_grep('/^cat_c(_\d+)?$/', $tags) ? [...$tags, 'menu'] : $tags;

        return array_intersect($tags, self::OF_STORES) ? [...$tags, 'stores'] : $tags;
    }

    protected function forget(array $tags): void
    {
        $tags && $this->change(fn (array $cleared, float $now) => ['tags' => array_fill_keys($tags, $now) + $cleared['tags']] + $cleared);
    }

    protected function change(\Closure $change): void
    {
        $this->batch = [];
        if (! $this->types) {
            return;
        }
        $save = function () use ($change) {
            $this->cleared = null;
            $now = microtime(true);
            $cleared = $change($this->cleared(), $now);
            // entries that are older than this are gone by themselves
            $cleared['tags'] = array_filter($cleared['tags'], fn ($at) => $at > $now - $this->seconds);
            if (count($cleared['tags']) > self::TAGS) {
                $cleared = ['all' => $now] + self::NOTHING;
            }
            $this->store->set($this->key('cleared'), $cleared);
            $this->cleared = $cleared;
            $this->memory = $this->once = [];
        };
        // two changes at once must not lose each other
        $provider = method_exists($this->store, 'getStore') ? $this->store->getStore() : null;
        $provider instanceof LockProvider ? $provider->lock($this->key('lock'), 10)->block(5, $save) : $save();
    }

    protected function cleared(): array
    {
        if ($this->cleared === null) {
            $cleared = $this->store->get($this->key('cleared'));
            if (! is_array($cleared)) {
                // the list is lost, and nobody knows what is old: everything is
                $cleared = ['all' => microtime(true)] + self::NOTHING;
                $this->store->set($this->key('cleared'), $cleared);
            }
            $this->cleared = $cleared;
        }

        return $this->cleared;
    }

    /** "fpc" is FPC too */
    protected function type(string $type): string
    {
        foreach (self::TYPES as $one) {
            if (strcasecmp($one, $type) === 0) {
                return $one;
            }
        }
        throw new ModuleException("There is no cache type \"{$type}\", only ".implode(', ', self::TYPES));
    }

    /** The name of an entry in the store: key('FPC.home') */
    public function key(string $key): string
    {
        // PSR-16 does not allow some signs in a key
        return self::PREFIX.(preg_match('/^[\w.]{1,40}$/', $key) ? $key : sha1($key));
    }
}
