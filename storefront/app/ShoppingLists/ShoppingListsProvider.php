<?php

namespace App\ShoppingLists;

use App\Features;
use App\Slots;
use Illuminate\Support\ServiceProvider;

/** "shopping-lists" in STORE_ENTERPRISE. A module of its own: the store has only this provider in bootstrap/providers.php */
class ShoppingListsProvider extends ServiceProvider
{
    public function boot(Slots $slots): void
    {
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        if (! $this->app->make(Features::class)->isOn('shopping-lists')) {
            return;
        }
        $this->loadRoutesFrom(__DIR__.'/routes.php');
        $slots->add('account.menu', 'lists.menu');
        $slots->add('product.buttons', 'lists.product');
        $slots->add('cart.bottom', 'lists.cart');
    }
}
