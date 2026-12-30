<?php

namespace Laragento\ShoppingLists;

use App\Features;
use App\Slots;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/** Named shopping lists of a customer: "shopping-lists" in STORE_ENTERPRISE. The Composer package genaker/laragento-shopping-lists */
class ShoppingListsProvider extends ServiceProvider
{
    public function register(): void
    {
        config([
            'enterprise.features' => array_values(array_unique([...config('enterprise.features'), 'shopping-lists'])),
            'store.module_namespaces' => array_values(array_unique([...config('store.module_namespaces', []), 'Laragento\\ShoppingLists\\'])),
        ]);
    }

    public function boot(Slots $slots): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../migrations');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        View::addLocation(__DIR__.'/../views');
        if (! $this->app->make(Features::class)->isOn('shopping-lists')) {
            return;
        }
        $slots->add('account.menu', 'lists.menu');
        $slots->add('product.buttons', 'lists.product');
        $slots->add('cart.bottom', 'lists.cart');
        // after the routes of the store
        $this->app->booted(function () {
            if (! $this->app->routesAreCached()) {
                Route::group([], __DIR__.'/../routes.php');
                Route::getRoutes()->refreshNameLookups();
                Route::getRoutes()->refreshActionLookups();
            }
        });
    }
}
