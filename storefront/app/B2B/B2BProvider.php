<?php

namespace App\B2B;

use App\B2B\Admin\AccountRequestGrid;
use App\B2B\Admin\BasketGrid;
use App\B2B\Admin\CompanyGrid;
use App\B2B\Admin\CustomerCatalogGrid;
use App\B2B\Admin\CustomerPriceGrid;
use App\B2B\Admin\QuoteRequestGrid;
use App\Slots;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laragento\Events\AddressesFound;
use Laragento\Events\CatalogFound;
use Laragento\Events\CustomerRegistering;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\PaymentsFound;
use Laragento\Events\TiersFound;

/**
 * B2B is a module of its own: companies with supervisors, prices and the catalog of customers, a store only for customers, accounts by request,
 * quick order, rules of companies for orders, requests for prices.
 * All of it is in app/B2B, its templates in views/b2b and views/admin. The store does not know about it: the module listens to events, fills slots, and has
 * one line in each of bootstrap/providers.php, bootstrap/app.php (Entrance) and routes/web.php. What is off in STORE_ENTERPRISE does nothing.
 */
class B2BProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([Buyer::class, CustomerPrices::class, CustomerCatalog::class, AccountRequests::class] as $class) {
            $this->app->scoped($class);
        }
        if ($this->isOn('payment-terms')) {
            config(['payments.on' => [...config('payments.on'), PurchaseOrder::CODE], 'payments.methods.'.PurchaseOrder::CODE => ['class' => PurchaseOrder::class, 'title' => 'Pay later by invoice']]);
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        if ($this->isOn('customer-prices')) {
            Event::listen(TiersFound::class, fn (TiersFound $found) => app(CustomerPrices::class)->found($found));
            $this->grids(['companies' => CompanyGrid::class, 'baskets' => BasketGrid::class, 'customer-prices' => CustomerPriceGrid::class]);
        }
        if ($this->isOn('customer-catalog')) {
            Event::listen(CatalogFound::class, fn (CatalogFound $found) => app(CustomerCatalog::class)->found($found));
            $this->grids(['companies' => CompanyGrid::class, 'customer-catalog' => CustomerCatalogGrid::class]);
        }
        $slots = $this->app->make(Slots::class);
        if ($this->isOn('customer-prices', 'customer-catalog')) {
            $slots->add('admin.product', 'b2b.product');
        }
        if ($this->isOn(...Companies::FEATURES)) {
            $this->grids(['companies' => CompanyGrid::class]);
            $slots->add('account.menu', 'b2b.company-menu');
            $slots->add('admin.customer', 'b2b.customer');
            $this->commands([ImportList::class]);
        }
        if ($this->isOn('quick-order')) {
            $slots->add('account.menu', 'b2b.quick-order-menu');
        }
        if ($this->isOn('min-order')) {
            Event::listen(OrderPlacing::class, fn (OrderPlacing $placing) => app(MinimumOrder::class)->placing($placing));
            $slots->add('cart.totals', 'b2b.min-order');
        }
        if ($this->isOn('company-addresses')) {
            Event::listen(AddressesFound::class, fn (AddressesFound $found) => app(CompanyAddresses::class)->found($found));
        }
        if ($this->isOn('payment-terms')) {
            Event::listen(PaymentsFound::class, fn (PaymentsFound $found) => app(PaymentTerms::class)->found($found));
            Event::listen(OrderPlacing::class, fn (OrderPlacing $placing) => app(PaymentTerms::class)->placing($placing));
            $slots->add('account.order', 'b2b.due');
            $slots->add('admin.order', 'b2b.admin-due');
        }
        if ($this->isOn('order-approval')) {
            Event::listen(OrderPlacing::class, fn (OrderPlacing $placing) => app(OrderApprovals::class)->placing($placing));
            Event::listen(OrderPlaced::class, fn (OrderPlaced $placed) => app(OrderApprovals::class)->placed($placed));
            $slots->add('checkout.button', 'b2b.approval-note');
            $slots->add('account.order', 'b2b.approval');
            $slots->add('admin.order', 'b2b.approval');
        }
        if ($this->isOn('quote-requests')) {
            $this->grids(['quote-requests' => QuoteRequestGrid::class]);
            $slots->add('account.menu', 'b2b.quotes-menu');
            $slots->add('cart.bottom', 'b2b.ask');
        }
        if ($this->isOn('login-only')) {
            Event::listen(CatalogFound::class, fn (CatalogFound $found) => app(LoginOnly::class)->found($found));
        }
        if ($this->isOn('approval')) {
            Event::listen(CustomerRegistering::class, fn (CustomerRegistering $registering) => app(AccountRequests::class)->registering($registering));
            $this->grids(['account-requests' => AccountRequestGrid::class]);
        }
    }

    protected function isOn(string ...$features): bool
    {
        return (bool) array_intersect($features, config('enterprise.on'));
    }

    protected function grids(array $grids): void
    {
        config(['admin.grids' => config('admin.grids') + $grids]);
    }
}
