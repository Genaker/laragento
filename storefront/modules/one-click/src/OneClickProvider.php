<?php

namespace Laragento\OneClick;

use App\Features;
use App\Slots;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\Events\PaymentsFound;

/**
 * "one-click" in STORE_ENTERPRISE: the button "Buy in one click", a short form and an order that says "call the customer".
 * The Composer package genaker/laragento-one-click. What is off does nothing.
 */
class OneClickProvider extends ServiceProvider
{
    public const FEATURE = 'one-click';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/one-click.php', 'one_click');
        $this->app->scoped(OneClick::class);
        config([
            'enterprise.features' => array_values(array_unique([...config('enterprise.features'), self::FEATURE])),
            'store.module_namespaces' => array_values(array_unique([...config('store.module_namespaces', []), 'Laragento\\OneClick\\', 'Laragento\\OneClick\\Http\\'])),
        ]);
        // the own way to pay, only when it is chosen in place of a usual one of Magento
        if ($this->app->make(Features::class)->isOn(self::FEATURE) && config('one_click.payment') === CallToOrder::CODE) {
            config(['payments.on' => array_values(array_unique([...config('payments.on'), CallToOrder::CODE])), 'payments.methods.'.CallToOrder::CODE => ['class' => CallToOrder::class]]);
        }
    }

    public function boot(Slots $slots): void
    {
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        View::addLocation(__DIR__.'/../views');
        if (! $this->app->make(Features::class)->isOn(self::FEATURE)) {
            return;
        }
        Event::listen(PaymentsFound::class, fn (PaymentsFound $found) => $this->app->make(OneClick::class)->found($found));
        $slots->add('product.buttons', 'one-click.product');
        $slots->add('cart.bottom', 'one-click.cart');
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
