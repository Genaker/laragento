<?php

namespace App\Providers;

use App\Admin\BalanceGrid;
use App\Admin\GiftCardGrid;
use App\Enterprise\Credits;
use App\Features;
use App\Slots;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laragento\Events\OrderCanceled;
use Laragento\Events\OrderPaid;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\TotalsCounted;

/** Gift cards, store credit and points: STORE_ENTERPRISE in .env; B2B is the module modules/b2b. What is off is not here at all: no listeners, no pages, no queries */
class EnterpriseProvider extends ServiceProvider
{
    public function boot(): void
    {
        $on = $this->app->make(Features::class)->all();
        if (array_intersect(['gift-cards', 'store-credit', 'points'], $on)) {
            $this->balances($on);
        }
    }

    protected function balances(array $on): void
    {
        foreach ([TotalsCounted::class => 'counted', OrderPlacing::class => 'placing', OrderPlaced::class => 'placed', OrderCanceled::class => 'canceled', OrderPaid::class => 'paid'] as $event => $method) {
            Event::listen($event, fn ($happened) => app(Credits::class)->$method($happened));
        }
        $slots = $this->app->make(Slots::class);
        $slots->add('checkout.summary', 'enterprise.checkout');
        $slots->add('account.menu', 'enterprise.menu');
        $this->grids((in_array('gift-cards', $on, true) ? ['gift-cards' => GiftCardGrid::class] : [])
            + (array_intersect(['store-credit', 'points'], $on) ? ['balances' => BalanceGrid::class] : []));
    }

    protected function grids(array $grids): void
    {
        config(['admin.grids' => config('admin.grids') + $grids]);
    }
}
