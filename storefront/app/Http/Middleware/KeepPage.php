<?php

namespace App\Http\Middleware;

use App\EarlyPage;
use App\Listing;
use App\MagentoCache;
use App\Theme;
use Closure;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Laragento\Modules\Cache;
use Laragento\Modules\Settings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the finished page of App\Http\Middleware\PageCache into the cache once more, with its headers and compressed, for App\EarlyPage,
 * which answers with it before Laravel starts. STORE_CACHE_EARLY=false switches it off.
 *
 * It works with a cache in files and in Redis with the PHP extension redis; with another one Laravel answers, as without it.
 */
class KeepPage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $file = storage_path(EarlyPage::FILE);
        if (! config('store.cache_early') || ! Cache::make()->isOn(Cache::FPC)) {
            is_file($file) && @unlink($file);
        } elseif ($request->attributes->has('shared') && $response->getStatusCode() === 200 && is_string($html = $response->getContent())) {
            $this->keep($request, $response, $html, $file);
        }

        return $response;
    }

    protected function keep(Request $request, Response $response, string $html, string $file): void
    {
        // the settings are changed right now, so nobody knows yet of which ones this page is
        $setup = Settings::make()->isSettled() ? $this->setup() : null;
        if (! $setup) {
            is_file($file) && @unlink($file);

            return;
        }
        $this->write($file, json_encode($setup, JSON_THROW_ON_ERROR));
        $name = (new EarlyPage(storage_path(), $request->server->all(), $request->cookies->all(), $request->query->all()))->name($setup);
        if ($name === null) {
            return;
        }
        $headers = array_diff_key($response->headers->allPreserveCaseWithoutCookies(), array_flip(['Date', 'Content-Length', 'X-Laragento-Cache']));
        $isGzip = config('store.gzip') && strlen($html) > 1024;
        if ($isGzip) {
            $headers['Vary'] = array_values(array_unique([...$response->getVary(), 'Accept-Encoding']));
        }
        [$tags, $at] = $request->attributes->get('shared');
        Cache::make()->put(Cache::FPC, $name, ['body' => $isGzip ? gzencode($html, 6) : $html, 'gzip' => $isGzip, 'headers' => $headers], $tags, $at);
    }

    /** @return array|null what App\EarlyPage needs; null when it cannot read this cache */
    protected function setup(): ?array
    {
        $place = $this->place(Cache::make()->store());

        return $place === null ? null : $place + [
            'watched' => [],
            'seconds' => (int) config('store.cache_seconds'),
            'session' => config('session.cookie'),
            'version' => Settings::make()->version(),
            'theme' => app(Theme::class)->name(),
            'proxies' => config('store.proxies'),
            'campaign' => Listing::CAMPAIGN,
        ];
    }

    protected function place(mixed $cache): ?array
    {
        $page = Cache::make()->key(Cache::FPC.'.HASH');
        $cleared = Cache::make()->key('cleared');
        if ($cache instanceof MagentoCache) {
            $redis = $this->redis($cache->connection(), $cache->field());

            $name = fn (string $key) => $cache->connection()->client()->_prefix($cache->name($key));

            return $redis ? ['redis' => $redis, 'page' => $name($page), 'cleared' => $name($cleared), 'watched' => array_map($name, $cache->watched())] : null;
        }
        $store = $cache instanceof Repository ? $cache->getStore() : null;
        if ($store instanceof FileStore) {
            return ['folder' => $store->getDirectory(), 'page' => $page, 'cleared' => $cleared];
        }
        $redis = $store instanceof RedisStore ? $this->redis($store->connection()) : null;
        $prefix = $redis ? $store->connection()->client()->_prefix($store->getPrefix()) : '';

        return $redis ? ['redis' => $redis, 'page' => $prefix.$page, 'cleared' => $prefix.$cleared] : null;
    }

    /** @param string|null $field of a hash, for the older format of Magento */
    protected function redis(Connection $connection, ?string $field = null): ?array
    {
        $redis = $connection instanceof PhpRedisConnection ? $connection->client() : null;
        if (! $redis instanceof \Redis || $connection->serialized() || $connection->compressed()) {
            return null;
        }

        return [
            'host' => $redis->getHost(), 'port' => $redis->getPort(), 'auth' => $redis->getAuth() ?: null, 'database' => $redis->getDbNum(), 'field' => $field,
        ];
    }

    /** At once, so nobody reads a half of it; only for the user of the web server, because the password of Redis can be in it */
    protected function write(string $file, string $text): void
    {
        if (is_file($file) && file_get_contents($file) === $text) {
            touch($file);
        } elseif (is_dir(dirname($file)) && ($new = tempnam(dirname($file), 'store-pages'))) {
            file_put_contents($new, $text);
            rename($new, $file);
        }
    }
}
