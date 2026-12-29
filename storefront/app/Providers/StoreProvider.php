<?php

namespace App\Providers;

use App\Jobs\SendOrderEmail;
use App\Shop;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\DB;
use Laragento\Events\OrderPaid;
use Laragento\Events\OrderPlaced;
use Laragento\Modules\Cache;
use Laragento\Modules\Categories;
use Laragento\Modules\Emails;
use Laragento\Modules\Payments;
use Laragento\Modules\Tokens;
use PDO;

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
        $connection = 'database.connections.'.config('database.default');
        if (self::isPersistent((string) config("{$connection}.driver"), config('store.persistent'))) {
            config(["{$connection}.options" => [PDO::ATTR_PERSISTENT => true] + (config("{$connection}.options") ?? [])]);
        }
        $key = config('store.key') ?: ($root ? (DB::getMageConfig("{$root}/app/etc/env.php")['crypt']['key'] ?? null) : null);
        if ($key) {
            Tokens::useKey($key);
        }
    }

    /**
     * PostgreSQL starts a process for every new connection, so there it is kept for the next request. In MySQL a new one costs almost nothing.
     * PHP itself takes back a transaction that a broken request has left open.
     */
    public static function isPersistent(string $driver, mixed $wanted): bool
    {
        return $wanted === null || $wanted === '' ? $driver === 'pgsql' : filter_var($wanted, FILTER_VALIDATE_BOOL);
    }

    public function boot(): void
    {
        // after the answer, so that nobody waits for the mail server; the settings are in Stores > Configuration > Sales Emails
        // An order that waits for the money has its e-mail when it is paid: before that sendOrder() does nothing
        $send = function (OrderPlaced|OrderPaid $order) {
            $url = url('/');
            $this->app->terminating(fn () => rescue(
                fn () => Emails::sendOrder($order->number, $url),
                // the mail server has not taken it: with a queue it is sent again later
                fn () => config('queue.default') === 'sync' ? null : rescue(fn () => SendOrderEmail::dispatch($order->number, $url)->delay(60)),
            ));
        };
        Event::listen(OrderPlaced::class, $send);
        Event::listen(OrderPaid::class, $send);
        Payments::waitFor(config('payments.minutes'));
        Payments::using(...array_map(
            fn (array $method) => new $method['class']($method),
            // in the order of the setting
            array_values(array_intersect_key(array_replace(array_flip(config('payments.on')), config('payments.methods')), array_flip(config('payments.on'))))
        ));
        $types = config('store.cache');
        Cache::using($types ? $this->app->make('cache')->store() : null, config('store.cache_seconds'), $types);
        View::composer('layout', fn ($view) => $view->with(['shop' => $shop = $this->app->make(Shop::class), 'menu' => Categories::tree($shop->store())]));
        // a part of the page that is different for every visitor, see App\Http\Middleware\PageCache
        Blade::directive('live', fn ($name) => "<?php echo App\Http\Middleware\PageCache::live({$name}); ?>");
        Blade::directive('money', fn ($price) => "<?php echo e(app(App\Shop::class)->money({$price})); ?>");
    }
}
