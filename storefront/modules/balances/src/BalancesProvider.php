<?php

namespace Laragento\Balances;

use App\Features;
use App\Slots;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\Balances\Admin\BalanceGrid;
use Laragento\Balances\Admin\GiftCardGrid;
use Laragento\Events\OrderCanceled;
use Laragento\Events\OrderPaid;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\TotalsCounted;

/**
 * Gift cards, store credit and points: "gift-cards", "store-credit" and "points" in STORE_ENTERPRISE. The Composer package genaker/laragento-balances.
 * What is off is not here at all: no listeners, no pages, no queries.
 */
class BalancesProvider extends ServiceProvider
{
    public const FEATURES = ['gift-cards', 'store-credit', 'points'];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/balances.php', 'balances');
        config([
            'enterprise.features' => array_values(array_unique([...config('enterprise.features'), ...self::FEATURES])),
            'store.module_namespaces' => array_values(array_unique([...config('store.module_namespaces', []), 'Laragento\\Balances\\', 'Laragento\\Balances\\Http\\'])),
        ]);
        $this->app->scoped(Credits::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../migrations');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        View::addLocation(__DIR__.'/../views');
        $features = $this->app->make(Features::class);
        if (! $features->isOn(...self::FEATURES)) {
            return;
        }
        foreach ([TotalsCounted::class => 'counted', OrderPlacing::class => 'placing', OrderPlaced::class => 'placed', OrderCanceled::class => 'canceled', OrderPaid::class => 'paid'] as $event => $method) {
            Event::listen($event, fn ($happened) => $this->app->make(Credits::class)->$method($happened));
        }
        $slots = $this->app->make(Slots::class);
        $slots->add('checkout.summary', 'enterprise.checkout');
        $slots->add('account.menu', 'enterprise.menu');
        $slots->add('admin.customer', 'enterprise.customer');
        config(['admin.grids' => config('admin.grids') + ($features->isOn('gift-cards') ? ['gift-cards' => GiftCardGrid::class] : [])
            + ($features->isOn('store-credit', 'points') ? ['balances' => BalanceGrid::class] : [])]);
        $this->commands([SettleBalances::class]);
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('laragento:balances:settle')->everyFiveMinutes()->withoutOverlapping());
        // after the routes of the store
        $this->app->booted(function () {
            if (! $this->app->routesAreCached()) {
                Route::middleware('web')->group(__DIR__.'/../routes.php');
                Route::getRoutes()->refreshNameLookups();
                Route::getRoutes()->refreshActionLookups();
            }
        });
    }
}
