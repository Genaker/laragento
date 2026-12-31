<?php

namespace App\Providers;

use App\Admin\Panel;
use App\Format;
use App\MagentoCache;
use App\Overrides;
use App\Saved;
use App\Shop;
use App\Slots;
use App\Widgets;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Categories;
use Laragento\Modules\Content;
use Laragento\Modules\Documents;
use Laragento\Modules\Inventory;
use Laragento\Modules\Payments;
use Laragento\Modules\Products;
use Laragento\Modules\Search;
use Laragento\Modules\Tokens;
use Laragento\Search\DatabaseEngine;
use Laragento\Search\ElasticEngine;
use Laragento\Search\ElasticListing;
use Laragento\Search\ElasticServer;
use PDO;

class StoreProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Shop::class);
        $this->app->scoped(Saved::class);
        $this->app->scoped(Widgets::class);
        $this->app->scoped(Panel::class);
        $this->app->singleton(Slots::class);
        (new Overrides)->bind($this->app);
        $root = $this->magento();
        if ($root) {
            $this->useDatabaseOf($root);
        }
        // next to the tables of Magento, so the name says whose it is
        config(['database.migrations' => ['table' => 'laragento_migrations', 'update_date_on_publish' => false]]);
        $this->useInventory($root);
        $this->useUtc();
        $this->keepConnection();
        // the cache, and the sessions and the queue when they are in Redis too: not in the databases of Magento
        config(['database.redis.cache.database' => config('store.redis.cache'), 'database.redis.default.database' => config('store.redis.default')]);
        $key = config('store.key') ?: ($root ? (DB::getMageConfig("{$root}/app/etc/env.php")['crypt']['key'] ?? null) : null);
        if ($key) {
            Tokens::make()->useKey($key);
        }
    }

    /** The folder of Magento, when it is on this computer */
    protected function magento(): ?string
    {
        $root = config('store.root');
        if ($root && $this->app->runningInConsole() && ! is_file("{$root}/app/etc/env.php")) {
            // "php artisan key:generate" works before the folder of Magento is set
            return null;
        }

        return $root ?: null;
    }

    /** The same database as Magento has in app/etc/env.php */
    protected function useDatabaseOf(string $root): void
    {
        $params = DB::paramsOfMagento($root) + ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
        if ($params['driver'] === 'pgsql') {
            $params['charset'] = 'utf8';
        }
        config(['database.default' => 'magento', 'database.connections.magento' => $params]);
    }

    /** The tables of the modules Magento_Inventory* stay when the modules are switched off, so the tables alone do not tell */
    protected function useInventory(?string $root): void
    {
        Inventory::make()->use($this->isWanted(config('store.msi')) ?? $this->hasModule($root, 'Magento_InventorySales') ?? true);
    }

    protected function isWanted(mixed $setting): ?bool
    {
        return $setting === null || $setting === '' ? null : filter_var($setting, FILTER_VALIDATE_BOOL);
    }

    /** Is the module of Magento on? null when nobody knows */
    protected function hasModule(?string $root, string $name): ?bool
    {
        $config = $root ? "{$root}/app/etc/config.php" : '';

        return is_file($config) ? (bool) (DB::getMageConfig($config)['modules'][$name] ?? false) : null;
    }

    /** As Magento does it: MySQL changes the times of its columns "timestamp" to the time zone of the connection, which is the one of the server otherwise */
    protected function useUtc(): void
    {
        $connection = 'database.connections.'.config('database.default');
        if (in_array(config("{$connection}.driver"), ['mysql', 'mariadb'], true) && ! config("{$connection}.timezone")) {
            config(["{$connection}.timezone" => '+00:00']);
        }
    }

    protected function keepConnection(): void
    {
        $connection = 'database.connections.'.config('database.default');
        if ($this->isPersistent((string) config("{$connection}.driver"), config('store.persistent'))) {
            config(["{$connection}.options" => [PDO::ATTR_PERSISTENT => true] + (config("{$connection}.options") ?? [])]);
        }
    }

    /**
     * PostgreSQL starts a process for every new connection, so there it is kept for the next request. In MySQL a new one costs almost nothing.
     * PHP itself takes back a transaction that a broken request has left open.
     */
    public function isPersistent(string $driver, mixed $wanted): bool
    {
        return $wanted === null || $wanted === '' ? $driver === 'pgsql' : filter_var($wanted, FILTER_VALIDATE_BOOL);
    }

    public function boot(): void
    {
        config('store.proxies') && TrustProxies::at(config('store.proxies'));
        $this->bootPayments();
        $this->bootCache();
        $this->bootSearch();
        // a queue worker lives long: every job reads the settings of now, as every request does
        Queue::before(fn () => Cache::make()->newRequest());
        View::share('format', $this->app->make(Format::class));
        View::composer('layout', fn ($view) => $view->with(['shop' => $shop = $this->app->make(Shop::class), 'menu' => Categories::make()->tree($shop->store())]));
        // a part of the page that is different for every visitor, see App\Http\Middleware\PageCache
        Blade::directive('live', fn ($name) => "<?php echo app(App\Http\Middleware\PageCache::class)->live({$name}); ?>");
        // a place for your own content, with the variables that the template has
        Blade::directive('slots', fn ($name) => "<?php echo app(App\Slots::class)->show({$name}, array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1])); ?>");
        Blade::directive('money', fn ($price) => "<?php echo e(app(App\Shop::class)->money({$price})); ?>");
    }

    protected function bootPayments(): void
    {
        Payments::make()->waitFor(config('payments.minutes'));
        // in the order of the setting
        $methods = array_filter(array_map(fn (string $code) => config("payments.methods.{$code}"), config('payments.on')));
        Payments::make()->using(...array_map(fn (array $method) => new $method['class']($method), array_values($methods)));
    }

    protected function bootSearch(): void
    {
        // the first engine that is ready answers: this one is ready only when Magento itself searches in Elasticsearch or OpenSearch
        ElasticServer::make()->at(config('store.search_address'));
        Search::make()->using(config('store.search') === 'database' ? new DatabaseEngine : new ElasticEngine);
    }

    protected function bootCache(): void
    {
        $types = config('store.cache');
        // the products in the widgets of a CMS page or block, see STORE_CACHE_CMS_PRODUCTS
        $isPersonal = fn () => (bool) $this->app->make('request')->attributes->get('personal');
        Content::make()->keepProducts(match (config('store.cache_cms_products')) {
            // one copy for all; own prices are on the page of a product, and a customer who has them never fills the copy of the others
            'all' => fn () => ! $isPersonal(),
            // a customer with own prices or an own catalog gets them read each time
            'not-personal' => fn () => $isPersonal() ? null : true,
            default => null,
        });
        Categories::make()->using(config('store.lists') === 'search' ? new ElasticListing : null);
        Documents::make()->using(config('store.product_data') === 'json', forFilters: config('store.lists') === 'json');
        // products, see STORE_CACHE_PRODUCTS: nothing of a customer is kept, prices and stock are read each time
        Products::make()->keep(config('store.cache_products') === 'version' ? fn () => true : null);
        $store = $types ? (config('store.cache_shared.on') ? $this->sharedCache() : $this->app->make('cache')->store()) : null;
        Cache::make()->using($store, config('store.cache_seconds'), $types);
        if ($store instanceof MagentoCache) {
            // Magento clears the tag of the category that was saved, and the menu has all of them; "cat_c" is a new or a deleted one
            $store->watch('menu', fn () => ['cat_c', ...$this->app->make('db')->table('catalog_category_entity')->pluck('entity_id')->map(fn ($id) => "cat_c_{$id}")->all()]);
            ($lost = $store->lost()) && Cache::make()->clearTags($lost);
        }
    }

    /** The cache in the Redis of Magento, in its format: Magento deletes there what it has changed */
    protected function sharedCache(): MagentoCache
    {
        $root = $this->magento();
        $env = $root ? DB::getMageConfig("{$root}/app/etc/env.php") : [];
        // Its cache of pages hears about everything that is saved, also a review and a rating; the general cache only about a part of it
        $pages = $env['cache']['frontend']['page_cache'] ?? [];
        $hasPages = ($env['cache_types']['full_page'] ?? 0) && stripos((string) ($pages['backend'] ?? ''), 'redis') !== false;
        $ofMagento = $hasPages ? $pages : ($env['cache']['frontend']['default'] ?? []);
        $options = $ofMagento['backend_options'] ?? [];
        $prefix = config('store.cache_shared.prefix') ?? $ofMagento['id_prefix'] ?? null;
        if ($prefix === null || $prefix === '') {
            throw new \RuntimeException('STORE_CACHE_SHARED needs the prefix of the cache of Magento: STORE_CACHE_SHARED_PREFIX, or "id_prefix" in app/etc/env.php of MAGENTO_ROOT');
        }
        // no prefix of Laravel: the names are the ones that Magento deletes
        config(['database.redis.magento' => ['prefix' => '', 'database' => (int) (config('store.cache_shared.database') ?? $options['database'] ?? 0)]
            + array_filter(['host' => $options['server'] ?? null, 'port' => $options['port'] ?? null, 'password' => $options['password'] ?? null])
            + config('database.redis.cache')]);
        $redis = $this->app->make('redis')->connection('magento');
        $isNew = fn (string $root) => (bool) array_filter(array_map(
            fn ($framework) => is_dir("{$root}/{$framework}/Cache/Frontend/Adapter/SymfonyAdapters"),
            ['lib/internal/Magento/Framework', 'vendor/magento/framework', 'vendor/mage-os/framework']
        ));
        // without the folder of Magento its own entries say it: old versions keep the list "zc:tags"
        $format = config('store.cache_shared.format')
            ?? ($root ? ($isNew($root) ? MagentoCache::SYMFONY : MagentoCache::ZEND) : ($redis->exists('zc:tags') ? MagentoCache::ZEND : MagentoCache::SYMFONY));

        return new MagentoCache($redis, $prefix, $format);
    }
}
