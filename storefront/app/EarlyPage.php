<?php

namespace App;

/**
 * Answers with a kept page before Laravel starts, see public/index.php: two entries are read from the cache, nothing else is loaded.
 * So this file uses no other class. App\Http\Middleware\KeepPage puts the pages there and writes down for this class where they are.
 *
 * It works as FastFPC does for Magento (github.com/Genaker/FastFPC): the first lines of index.php, and its own connection to Redis.
 *
 * It knows only the pages that are the same for many visitors. On any doubt it does nothing, and Laravel answers as always.
 */
class EarlyPage
{
    /** In the folder of framework files: where the cache is and what the names of the pages depend on */
    public const FILE = '/framework/store-pages.json';

    /** Once in so many seconds one request goes to Laravel, which looks whether the settings are still the same */
    public const CHECK = 60;

    /** What makes the address of the store; the pages have whole links in them */
    private const ADDRESS = ['HTTP_HOST', 'HTTPS', 'REQUEST_SCHEME', 'SCRIPT_NAME'];

    /** The same from a proxy, which only counts when the proxy is trusted */
    private const PROXY = ['HTTP_FORWARDED', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PORT', 'HTTP_X_FORWARDED_PREFIX'];

    public function __construct(protected string $storage, protected array $server, protected array $cookies, protected array $query) {}

    /** @return bool false when Laravel has to answer */
    public function answer(): bool
    {
        $started = microtime(true);
        try {
            $page = $this->find();
        } catch (\Throwable) {
            return false;
        }
        if ($page === null) {
            return false;
        }
        $body = $page['body'];
        if ($page['gzip'] && preg_match('/\bgzip\b(?!\s*;\s*q=0(\.0*)?\s*(,|$))/', $this->server['HTTP_ACCEPT_ENCODING'] ?? '')) {
            header('Content-Encoding: gzip');
        } elseif ($page['gzip']) {
            $body = gzdecode($body);
        }
        foreach ($page['headers'] as $name => $values) {
            foreach ($values as $value) {
                header("{$name}: {$value}", false);
            }
        }
        header('X-Laragento-Cache: HIT early');
        header('Server-Timing: fpc;dur='.round((microtime(true) - $started) * 1000, 2));
        header('Content-Length: '.strlen($body));
        echo $body;

        return true;
    }

    /** @return array{body: string, gzip: bool, headers: array<string, string[]>}|null */
    public function find(): ?array
    {
        $file = $this->storage.self::FILE;
        $setup = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($setup) || ($name = $this->name($setup)) === null) {
            return null;
        }
        if (time() - filemtime($file) > self::CHECK) {
            // only this request goes to Laravel, the next ones have a new minute
            touch($file);

            return null;
        }
        [$page, $cleared, $watched] = $this->read($setup, str_replace('HASH', $name, $setup['page']));

        return $watched && is_array($page) && is_array($cleared) && $this->isCurrent($page, $cleared, $setup['seconds']) ? $page['value'] : null;
    }

    /** @return string|null the name of the page that this visitor sees; null when it is not a page for many */
    public function name(array $setup): ?string
    {
        if (($this->server['REQUEST_METHOD'] ?? '') !== 'GET' || ! isset($this->server['HTTP_HOST'], $this->server['REQUEST_URI'])
            || isset($this->query['___store'])) {
            return null;
        }
        $visitor = $this->visitor($setup);
        $query = array_filter($this->query, fn ($name) => ! preg_match($setup['campaign'], (string) $name), ARRAY_FILTER_USE_KEY);
        if ($visitor === null || array_diff_key($query, ['p' => 1, 'sort' => 1]) || $query !== array_filter($query, 'is_string')) {
            return null;
        }
        ksort($query);
        $address = array_intersect_key($this->server, array_flip(self::ADDRESS));
        if ($setup['proxies']) {
            $address += array_intersect_key($this->server, array_flip(self::PROXY));
            // which proxies are trusted is known to Laravel, so what it has answered to one address is only for this address
            $address += $setup['proxies'] === '*' ? [] : ['REMOTE_ADDR' => $this->server['REMOTE_ADDR'] ?? ''];
        }
        ksort($address);

        return substr(hash('sha256', serialize([$address, explode('?', $this->server['REQUEST_URI'], 2)[0], $query, $visitor, $setup['version'], $setup['theme']])), 0, 36);
    }

    /** @return string|null '' is a guest, a signature is a customer group, another store view or currency; null has pages of his own */
    protected function visitor(array $setup): ?string
    {
        $vary = $this->cookies['X-Magento-Vary'] ?? '';
        if (! isset($this->cookies[$setup['session']])) {
            return $vary === '' ? '' : null;
        }

        return match ($this->cookies['store_visitor'] ?? '') {
            'guest' => $vary === '' ? '' : null,
            'own' => is_string($vary) && $vary !== '' ? $vary : null,
            default => null,
        };
    }

    /** The same rule as in Laragento\Modules\Cache::get(): nothing in the page was cleared after it was made */
    protected function isCurrent(array $page, array $cleared, int $seconds): bool
    {
        $since = max($cleared['all'], $cleared['types']['FPC'] ?? 0, microtime(true) - $seconds);
        foreach ($page['tags'] as $tag) {
            $since = max($since, $cleared['tags'][$tag] ?? 0, $cleared['tags']["FPC:{$tag}"] ?? 0);
        }

        return $page['at'] > $since;
    }

    /** @return array{mixed, mixed, bool} the page, the list of what was cleared, and whether nothing that is watched is lost, see MagentoCache::watch() */
    protected function read(array $setup, string $page): array
    {
        $names = [$page, $setup['cleared'], ...$setup['watched']];
        $found = isset($setup['folder']) ? array_map(fn ($name) => $this->file($setup['folder'], $name), $names) : $this->redis($setup['redis'], $names);
        $found = array_map(fn ($value) => is_string($value) ? unserialize($value, ['allowed_classes' => false]) : null, $found);

        return [$found[0], $found[1], ! in_array(null, array_slice($found, 2), true)];
    }

    /** As Illuminate\Cache\FileStore writes it: ten digits say until when, the value follows */
    protected function file(string $folder, string $name): ?string
    {
        $hash = sha1($name);
        $file = "{$folder}/".substr($hash, 0, 2).'/'.substr($hash, 2, 2)."/{$hash}";
        $text = is_file($file) ? (string) file_get_contents($file) : '';

        return strlen($text) > 10 && time() < (int) substr($text, 0, 10) ? substr($text, 10) : null;
    }

    protected function redis(array $setup, array $names): array
    {
        $redis = new \Redis;
        // a connection of its own, which stays open for the next pages; everything is asked for with one request
        $redis->pconnect($setup['host'], $setup['port'], 1.0, 'FPC');
        $setup['auth'] && $redis->auth($setup['auth']);
        $redis->pipeline();
        $redis->select($setup['database']);
        foreach ($names as $name) {
            $setup['field'] ? $redis->hGet($name, $setup['field']) : $redis->get($name);
        }

        return array_slice($redis->exec(), 1);
    }
}
