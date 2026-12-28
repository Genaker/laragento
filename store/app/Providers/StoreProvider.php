<?php

namespace App\Providers;

use App\Shop;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\DB;
use Laragento\Modules\Cache;
use Laragento\Modules\Categories;
use Laragento\Modules\Tokens;

class StoreProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Shop::class);
        $root = config('store.root');
        if ($root && $this->app->runningInConsole() && ! is_file("{$root}/app/etc/env.php")) {
            // "php artisan key:generate" works before the folder of Magento is set
            $root = null;
        }
        if ($root) {
            // the same database as Magento has in app/etc/env.php
            config(['database.default' => 'magento', 'database.connections.magento' => DB::paramsOfMagento($root)
                + ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']]);
            if (config('database.connections.magento.driver') === 'pgsql') {
                config(['database.connections.magento.charset' => 'utf8']);
            }
        }
        $key = config('store.key') ?: ($root ? (DB::getMageConfig("{$root}/app/etc/env.php")['crypt']['key'] ?? null) : null);
        if ($key) {
            Tokens::useKey($key);
        }
    }

    public function boot(): void
    {
        $types = config('store.cache');
        Cache::using($types ? $this->app->make('cache')->store() : null, config('store.cache_seconds'), $types);
        View::composer('layout', fn ($view) => $view->with(['shop' => $shop = $this->app->make(Shop::class), 'menu' => Categories::tree($shop->store())]));
        // a part of the page that is different for every visitor, see App\Http\Middleware\PageCache
        Blade::directive('live', fn ($name) => "<?php echo App\Http\Middleware\PageCache::live({$name}); ?>");
        Blade::directive('money', fn ($price) => "<?php echo e(app(App\Shop::class)->money({$price})); ?>");
    }
}
