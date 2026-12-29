<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/** The place for the code of your own shop. It is the last provider, so what is written here wins. Classes are replaced in config/overrides.php */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // \Illuminate\Support\Facades\Event::listen(fn (\Laragento\Events\OrderPaid $event) => ...);
        // $this->app->make(\App\Slots::class)->add('product.price', 'my-package::payments');
    }
}
