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

    /** What listens to the events of the store: features (one of them is enough), the event, the class, its method. Listeners are called in this order */
    protected const LISTENERS = [
        [['customer-prices'], TiersFound::class, CustomerPrices::class, 'found'],
        [['customer-catalog'], CatalogFound::class, CustomerCatalog::class, 'found'],
        [Companies::FEATURES, OrderPlacing::class, Companies::class, 'placing'],
        [Companies::FEATURES, OrderPlaced::class, Companies::class, 'placed'],
        // before the other listeners of a new order: what they do must not let an order go without approval
        [['order-approval'], OrderPlaced::class, OrderApprovals::class, 'placed'],
        [['units'], TiersFound::class, Units::class, 'found'],
        [['units'], OrderPlaced::class, Units::class, 'placed'],
        [['shared-lists'], SharingAsked::class, Companies::class, 'sharing'],
        [['po-number', 'delivery-date'], OrderPlacing::class, OrderDetails::class, 'placing'],
        [['po-number', 'delivery-date'], OrderPlaced::class, OrderDetails::class, 'placed'],
        [['company-methods'], PaymentsFound::class, CompanyMethods::class, 'paymentsFound'],
        [['company-methods'], DeliveryFound::class, CompanyMethods::class, 'deliveryFound'],
        [['min-order'], OrderPlacing::class, MinimumOrder::class, 'placing'],
        [['company-addresses'], AddressesFound::class, CompanyAddresses::class, 'found'],
        [['payment-terms'], PaymentsFound::class, PaymentTerms::class, 'found'],
        [['payment-terms'], OrderPlacing::class, PaymentTerms::class, 'placing'],
        [['payment-terms'], OrderPlaced::class, PaymentTerms::class, 'placed'],
        [['order-approval'], OrderPlacing::class, OrderApprovals::class, 'placing'],
        [['login-only'], CatalogFound::class, LoginOnly::class, 'found'],
        [['approval'], CustomerRegistering::class, AccountRequests::class, 'registering'],
    ];

    /** What is put into the slots of the pages: features, the slot, the template */
    protected const SLOTS = [
        [['customer-prices', 'customer-catalog'], 'admin.product', 'b2b.product'],
        [Companies::FEATURES, 'account.menu', 'b2b.company-menu'],
        [Companies::FEATURES, 'admin.customer', 'b2b.customer'],
        [['quick-order'], 'account.menu', 'b2b.quick-order-menu'],
        [['units'], 'product.form', 'b2b.unit'],
        [['units'], 'cart.item', 'b2b.cart-unit'],
        [['units'], 'admin.product', 'b2b.units'],
        [['matrix'], 'product.buttons', 'b2b.matrix'],
        [['po-number', 'delivery-date'], 'checkout.payment', 'b2b.order-details-form'],
        [['po-number', 'delivery-date'], 'account.order', 'b2b.order-details'],
        [['po-number', 'delivery-date'], 'admin.order', 'b2b.order-details'],
        [['min-order'], 'cart.totals', 'b2b.min-order'],
        [['payment-terms'], 'account.order', 'b2b.due'],
        [['payment-terms'], 'admin.order', 'b2b.admin-due'],
        [['order-approval'], 'checkout.button', 'b2b.approval-note'],
        [['order-approval'], 'account.order', 'b2b.approval'],
        [['order-approval'], 'admin.order', 'b2b.approval'],
        [['quote-requests'], 'account.menu', 'b2b.quotes-menu'],
        [['quote-requests'], 'cart.bottom', 'b2b.ask'],
    ];

    /** The tables of the admin panel: features, the tables */
    protected const GRIDS = [
        [['customer-prices'], ['companies' => CompanyGrid::class, 'baskets' => BasketGrid::class, 'customer-prices' => CustomerPriceGrid::class]],
        [['customer-catalog'], ['companies' => CompanyGrid::class, 'customer-catalog' => CustomerCatalogGrid::class]],
        [Companies::FEATURES, ['companies' => CompanyGrid::class]],
        [['units'], ['units' => UnitGrid::class]],
        [['quote-requests'], ['quote-requests' => QuoteRequestGrid::class]],
        [['approval'], ['account-requests' => AccountRequestGrid::class]],
    ];

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/migrations');
        foreach (self::LISTENERS as [$features, $event, $class, $method]) {
            $this->isOn(...$features) && Event::listen($event, fn ($happened) => $this->app->make($class)->$method($happened));
        }
        $slots = $this->app->make(Slots::class);
        foreach (self::SLOTS as [$features, $slot, $view]) {
            $this->isOn(...$features) && $slots->add($slot, $view);
        }
        foreach (self::GRIDS as [$features, $grids]) {
            $this->isOn(...$features) && config(['admin.grids' => config('admin.grids') + $grids]);
        }
        if ($this->isOn('units', ...Companies::FEATURES)) {
            $this->commands([ImportList::class]);
        }
        if ($this->isOn('units')) {
            $this->callAfterResolving(Kernel::class, fn (Kernel $kernel) => $kernel->appendMiddlewareToGroup('web', CountInUnits::class));
        }
    }

    protected function isOn(string ...$features): bool
    {
        return $this->app->make(Features::class)->isOn(...$features);
    }
}
