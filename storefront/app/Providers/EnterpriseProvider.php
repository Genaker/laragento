<?php

namespace App\Providers;

use App\Admin\BalanceGrid;
use App\Admin\CompanyGrid;
use App\Admin\CustomerPriceGrid;
use App\Admin\GiftCardGrid;
use App\Enterprise\Credits;
use App\Enterprise\CustomerPrices;
use App\Slots;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laragento\Events\OrderCanceled;
use Laragento\Events\OrderPaid;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\TiersFound;
use Laragento\Events\TotalsCounted;

/** Gift cards, store credit, points and prices for customers and companies: STORE_ENTERPRISE in .env. What is off is not here at all: no listeners, no pages, no queries */
class EnterpriseProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(CustomerPrices::class);
    }

    public function boot(): void
    {
        $on = config('enterprise.on');
        if (in_array('customer-prices', $on, true)) {
            Event::listen(TiersFound::class, fn (TiersFound $found) => app(CustomerPrices::class)->found($found));
            config(['admin.grids' => config('admin.grids') + ['companies' => CompanyGrid::class, 'customer-prices' => CustomerPriceGrid::class]]);
        }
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
        config(['admin.grids' => config('admin.grids')
            + (in_array('gift-cards', $on, true) ? ['gift-cards' => GiftCardGrid::class] : [])
            + (array_intersect(['store-credit', 'points'], $on) ? ['balances' => BalanceGrid::class] : [])]);
    }
}
