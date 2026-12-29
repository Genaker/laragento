<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/** The place for the code of your own shop. It is the last provider, so what is written here wins */
class AppServiceProvider extends ServiceProvider
{
    /** Your classes instead of the ones of the store: the class of the store => your class, which extends it */
    public array $bindings = [
        // \App\Http\Controllers\ProductController::class => \App\Custom\ProductController::class,
    ];

    public function register(): void
    {
        // Shop and Widgets are made once for a request:
        // $this->app->scoped(\App\Shop::class, \App\Custom\Shop::class);
    }

    public function boot(): void
    {
        // \Illuminate\Support\Facades\Event::listen(fn (\Laragento\Events\OrderPaid $event) => ...);
    }
}
