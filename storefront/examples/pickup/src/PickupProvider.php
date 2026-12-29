<?php

namespace MyShop\Pickup;

use App\Slots;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laragento\Events\DeliveryFound;
use Laragento\Events\OrderPlaced;

/** All that a module may have: settings, a page, templates, translations, a place on the page of a product, and listeners */
class PickupProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/pickup.php', 'pickup');
    }

    public function boot(Slots $slots): void
    {
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../views', 'pickup');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        $slots->add('product.price', 'pickup::note');
        Event::listen(DeliveryFound::class, AddPickup::class);
        Event::listen(OrderPlaced::class, TellTheShop::class);
    }
}
