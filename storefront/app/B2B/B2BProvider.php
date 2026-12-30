<?php

namespace App\B2B;

use App\B2B\Admin\AccountRequestGrid;
use App\B2B\Admin\BasketGrid;
use App\B2B\Admin\CompanyGrid;
use App\B2B\Admin\CustomerCatalogGrid;
use App\B2B\Admin\CustomerPriceGrid;
use App\B2B\Admin\QuoteRequestGrid;
use App\B2B\Admin\UnitGrid;
use App\B2B\Http\CountInUnits;
use App\Features;
use App\ShoppingLists\SharingAsked;
use App\Slots;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laragento\Events\AddressesFound;
use Laragento\Events\CatalogFound;
use Laragento\Events\CustomerRegistering;
use Laragento\Events\DeliveryFound;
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
            Event::listen(OrderPlacing::class, fn (OrderPlacing $placing) => app(Companies::class)->placing($placing));
            Event::listen(OrderPlaced::class, fn (OrderPlaced $placed) => app(Companies::class)->placed($placed));
        }
        // before the other listeners of a new order: what they do must not let an order go without approval
        if ($this->isOn('order-approval')) {
            Event::listen(OrderPlaced::class, fn (OrderPlaced $placed) => app(OrderApprovals::class)->placed($placed));
        }
        if ($this->isOn('quick-order')) {
            $slots->add('account.menu', 'b2b.quick-order-menu');
        }
        if ($this->isOn('units', ...Companies::FEATURES)) {
            $this->commands([ImportList::class]);
        }
        if ($this->isOn('units')) {
            $this->callAfterResolving(Kernel::class, fn (Kernel $kernel) => $kernel->appendMiddlewareToGroup('web', CountInUnits::class));
            Event::listen(TiersFound::class, fn (TiersFound $found) => app(Units::class)->found($found));
            Event::listen(OrderPlaced::class, fn (OrderPlaced $placed) => app(Units::class)->placed($placed));
            $this->grids(['units' => UnitGrid::class]);
            $slots->add('product.form', 'b2b.unit');
            $slots->add('cart.item', 'b2b.cart-unit');
            $slots->add('admin.product', 'b2b.units');
        }
        if ($this->isOn('shared-lists')) {
            Event::listen(SharingAsked::class, fn (SharingAsked $asked) => app(Companies::class)->sharing($asked));
        }
        if ($this->isOn('matrix')) {
            $slots->add('product.buttons', 'b2b.matrix');
        }
        if ($this->isOn('po-number', 'delivery-date')) {
            Event::listen(OrderPlacing::class, fn (OrderPlacing $placing) => app(OrderDetails::class)->placing($placing));
            Event::listen(OrderPlaced::class, fn (OrderPlaced $placed) => app(OrderDetails::class)->placed($placed));
            $slots->add('checkout.payment', 'b2b.order-details-form');
            $slots->add('account.order', 'b2b.order-details');
            $slots->add('admin.order', 'b2b.order-details');
        }
        if ($this->isOn('company-methods')) {
            Event::listen(PaymentsFound::class, fn (PaymentsFound $found) => app(CompanyMethods::class)->paymentsFound($found));
            Event::listen(DeliveryFound::class, fn (DeliveryFound $found) => app(CompanyMethods::class)->deliveryFound($found));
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
            Event::listen(OrderPlaced::class, fn (OrderPlaced $placed) => app(PaymentTerms::class)->placed($placed));
            $slots->add('account.order', 'b2b.due');
            $slots->add('admin.order', 'b2b.admin-due');
        }
        if ($this->isOn('order-approval')) {
            Event::listen(OrderPlacing::class, fn (OrderPlacing $placing) => app(OrderApprovals::class)->placing($placing));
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
        return $this->app->make(Features::class)->isOn(...$features);
    }

    protected function grids(array $grids): void
    {
        config(['admin.grids' => config('admin.grids') + $grids]);
    }
}
