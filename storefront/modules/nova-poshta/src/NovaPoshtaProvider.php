<?php

namespace Laragento\NovaPoshta;

use App\Features;
use App\Slots;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\Events\DeliveryFound;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;

/**
 * "nova-poshta" in STORE_ENTERPRISE: the delivery to a branch of Nova Poshta that is chosen in the checkout. "cash-on-delivery": the way to pay
 * "Cash On Delivery" of Magento. Each works without the other. The Composer package genaker/laragento-nova-poshta. What is off does nothing.
 */
class NovaPoshtaProvider extends ServiceProvider
{
    public const DELIVERY = 'nova-poshta';

    public const PAYMENT = 'cash-on-delivery';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nova-poshta.php', 'nova_poshta');
        $this->app->scoped(NovaPoshta::class);
        config([
            'enterprise.features' => array_values(array_unique([...config('enterprise.features'), self::DELIVERY, self::PAYMENT])),
            'store.module_namespaces' => array_values(array_unique([...config('store.module_namespaces', []), 'Laragento\\NovaPoshta\\', 'Laragento\\NovaPoshta\\Http\\'])),
        ]);
        if ($this->app->make(Features::class)->isOn(self::PAYMENT)) {
            config(['payments.on' => array_values(array_unique([...config('payments.on'), CashOnDelivery::CODE])), 'payments.methods.'.CashOnDelivery::CODE => ['class' => CashOnDelivery::class]]);
        }
    }

    public function boot(Slots $slots, Features $features): void
    {
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        View::addLocation(__DIR__.'/../views');
        if ($features->isOn(self::PAYMENT)) {
            Event::listen(OrderPlacing::class, fn (OrderPlacing $placing) => (new CashOnDelivery)->check($placing->payment, $placing->delivery));
        }
        if (! $features->isOn(self::DELIVERY)) {
            return;
        }
        foreach ([DeliveryFound::class => 'found', OrderPlacing::class => 'placing', OrderPlaced::class => 'placed'] as $event => $method) {
            Event::listen($event, fn ($happened) => $this->app->make(NovaPoshta::class)->$method($happened));
        }
        $slots->add('checkout.delivery', 'nova-poshta.checkout');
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
