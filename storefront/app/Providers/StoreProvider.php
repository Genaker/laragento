<?php

namespace App\Providers;

use App\Admin\Panel;
use App\Format;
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
        Cache::make()->using($types ? $this->app->make('cache')->store() : null, config('store.cache_seconds'), $types);
    }
}
